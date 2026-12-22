<?php

namespace App\Services\Bitcoin;

use App\Models\BitcoinPayout;
use App\Models\BtcMobileMoneyPayout;
use App\Models\LedgerAccount;
use App\Models\LightningPayment;
use App\Models\User;
use App\Services\Activity\ActivityLogger;
use App\Services\Developer\DeveloperWebhookEventDispatcher;
use App\Services\Security\TwoFactorService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;


class BitcoinPayoutReservationService
{
    public function __construct(
        private TwoFactorService $twoFactorService,
        private ActivityLogger $activityLogger,
        private BitcoinUserBalanceService $userBalance,
        private DeveloperWebhookEventDispatcher $webhookDispatcher
    ) {
    }

    public function authorize(
        User $user,
        int $payoutId,
        string $code,
        Request $request
    ): BitcoinPayout {
        return DB::transaction(function () use (
            $user,
            $payoutId,
            $code,
            $request
        ) {
            $lockedUser = User::query()
                ->whereKey($user->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (
                ! $lockedUser->hasTwoFactorEnabled()
                || ! $lockedUser->two_factor_secret
            ) {
                throw ValidationException::withMessages([
                    'code' => 'Enable Google Authenticator before sending Bitcoin.',
                ]);
            }

            $payout = BitcoinPayout::query()
                ->where('user_id', $lockedUser->getKey())
                ->whereKey($payoutId)
                ->lockForUpdate()
                ->firstOrFail();

            app(\App\Middleware\Compliance\Limits\SharedTransactionLimitService::class)
                ->reserve($lockedUser, 'btc_layer1_send', $payout->reference, (int) $payout->total_debit_sats, 'SAT');

            if ($payout->status !== BitcoinPayout::STATUS_PENDING_2FA) {
                throw ValidationException::withMessages([
                    'code' => 'This payout is no longer awaiting authorization.',
                ]);
            }

            if (
                ! $payout->challenge_expires_at
                || $payout->challenge_expires_at->isPast()
            ) {
                throw ValidationException::withMessages([
                    'code' => 'This payout authorization has expired. Please start again.',
                ]);
            }

            if ($payout->challenge_attempts >= 5) {
                throw ValidationException::withMessages([
                    'code' => 'Too many attempts. Please start a new payout.',
                ]);
            }

            if (
                $payout->amount_sats <= 0
                || $payout->fee_sats < 0
                || $payout->total_debit_sats <= 0
                || $payout->amount_sats > PHP_INT_MAX - $payout->fee_sats
                || $payout->total_debit_sats !== (
                    $payout->amount_sats + $payout->fee_sats
                )
            ) {
                throw ValidationException::withMessages([
                    'code' => 'This payout contains invalid accounting values.',
                ]);
            }

            $configuredNetwork = (string) $payout->network;

            if (
                ! in_array($configuredNetwork, ['testnet4', 'main'], true)
                || (! (bool) config('bitcoin.networks.' . $configuredNetwork . '.enabled', false)
                    && ! ($configuredNetwork === (string) config('bitcoin.network', '') && (bool) config('bitcoin.enabled', false)))
            ) {
                throw ValidationException::withMessages([
                    'code' => 'This payout does not match the configured Bitcoin network.',
                ]);
            }

            $accountCode = sprintf(
                'BTC:USER:%s:%s',
                $lockedUser->getKey(),
                $payout->network
            );

            $account = LedgerAccount::query()
                ->where('code', $accountCode)
                ->where('user_id', $lockedUser->getKey())
                ->where('wallet_id', $payout->wallet_id)
                ->where('account_type', 'liability')
                ->where('asset', 'BTC')
                ->where('network', $payout->network)
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();

            if (! $account) {
                throw ValidationException::withMessages([
                    'code' => 'Your Bitcoin account is not ready for withdrawals.',
                ]);
            }

            $walletMatches = DB::table('wallets')
                ->where('id', $payout->wallet_id)
                ->where('user_id', $lockedUser->getKey())
                ->where('asset', 'BTC')
                ->where('network', $payout->network)
                ->where('status', 'active')
                ->exists();

            if (! $walletMatches) {
                throw ValidationException::withMessages([
                    'code' => 'The Bitcoin wallet linked to this payout is invalid.',
                ]);
            }

            $postedBalance = $this->userBalance
                ->getPostedBalanceForAccount($account);

            $reservedBalance = (int) BitcoinPayout::query()
                ->where('user_id', $lockedUser->getKey())
                ->where('network', $payout->network)
                ->whereKeyNot($payout->id)
                ->reservingBalance()
                ->sum('total_debit_sats');

            $mobileMoneyReserved = (int) BtcMobileMoneyPayout::query()
                ->where('user_id', $lockedUser->getKey())
                ->where('network', $payout->network)
                ->reservingBalance()
                ->sum('amount_sats');

            $reservedBalance += $mobileMoneyReserved;
            $reservedBalance += (int) LightningPayment::query()
                ->where('user_id', $lockedUser->getKey())
                ->where('network', $payout->network)
                ->reservingBalance()
                ->sum('total_debit_sats');

            $availableBalance = max(
                0,
                $postedBalance - $reservedBalance
            );

            if ($payout->total_debit_sats > $availableBalance) {
                throw ValidationException::withMessages([
                    'code' => 'Insufficient verified Bitcoin balance for this payout and its network fee.',
                ]);
            }

            $timeStep = $this->twoFactorService->verifyCodeAndGetTimeStep(
                $lockedUser->two_factor_secret,
                trim($code)
            );

            if ($timeStep === null) {
                throw ValidationException::withMessages([
                    'code' => 'The authenticator code is invalid.',
                ]);
            }

            $lastUsedStep = $lockedUser->two_factor_last_used_at_step;

            if (
                $lastUsedStep !== null
                && $timeStep <= (int) $lastUsedStep
            ) {
                throw ValidationException::withMessages([
                    'code' => 'This authenticator code has already been used. Wait for a new code.',
                ]);
            }

            $now = now();

            $lockedUser->forceFill([
                'two_factor_last_used_at_step' => $timeStep,
            ])->save();

            $payout->forceFill([
                'status' => BitcoinPayout::STATUS_AUTHORIZED,
                'authorized_at' => $now,
                'authorized_totp_time_step' => $timeStep,
                'reserved_at' => $now,
                'reservation_released_at' => null,
            ])->save();

            $this->activityLogger->log(
                'bitcoin.payout_authorized',
                $lockedUser,
                'A Bitcoin payout was authorized and its balance was reserved.',
                [
                    'payout_reference' => $payout->reference,
                    'network' => $payout->network,
                    'amount_sats' => $payout->amount_sats,
                    'fee_sats' => $payout->fee_sats,
                    'total_debit_sats' => $payout->total_debit_sats,
                    'verified_balance_before_reservation_sats' => $postedBalance,
                    'other_active_reservations_sats' => $reservedBalance,
                    'available_balance_before_reservation_sats' => $availableBalance,
                ],
                $request
            );

            

            $authorizedPayout = $payout->fresh();

            $this->webhookDispatcher->dispatchBitcoinPayoutAuthorized(
                $authorizedPayout
            );

            return $authorizedPayout;
        }, 3);
    }
}