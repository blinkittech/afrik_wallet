<?php

namespace App\Services\Bitcoin;

use App\Models\BtcMobileMoneyPayout;
use App\Models\BitcoinPayout;
use App\Models\LedgerAccount;
use App\Models\LightningPayment;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Activity\ActivityLogger;
use App\Services\Providers\FiatPayoutProvider;
use App\Services\Providers\FiatPayoutResultNormalizer;
use App\Services\Providers\FiatPayoutProviderRegistry;
use App\Services\Security\TwoFactorService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class BtcMobileMoneyTransferService
{
    public function __construct(
        private readonly BitcoinUserBalanceService $userBalance,
        private readonly TwoFactorService $twoFactor,
        private readonly FiatPayoutProvider $provider,
        private readonly BtcMobileMoneySettlementService $settlement,
        private readonly ActivityLogger $activityLogger,
        private readonly BtcMobileMoneyPayoutDispatchService $dispatch,
        private readonly ?FiatPayoutProviderRegistry $providerRegistry = null,
    ) {}

    public function authorizeAndSubmit(User $user, int $id, string $code, ?Request $request = null): BtcMobileMoneyPayout
    {
        if (! config('services.btc_mobile_money.enabled') || ! \App\Services\Providers\FiatPayoutProviderRegistry::defaultEnabled()) {
            throw ValidationException::withMessages(['code' => 'BTC to Mobile Money payouts are currently disabled.']);
        }

        $expired = false;
        $payout = DB::transaction(function () use ($user, $id, $code, $request, &$expired) {
            $lockedUser = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $payout = BtcMobileMoneyPayout::query()
                ->where('user_id', $lockedUser->getKey())->whereKey($id)
                ->lockForUpdate()->firstOrFail();

            $compliance = app(\App\Middleware\Compliance\Policies\CustomerKycEligibilityService::class)
                ->assertEligible($lockedUser, $payout);
            if (($compliance['risk_status'] ?? null) === 'pending_review') {
                return $payout->fresh();
            }

            if ($payout->status !== BtcMobileMoneyPayout::STATUS_PENDING_2FA) {
                throw ValidationException::withMessages(['code' => 'This transfer is no longer awaiting authorization.']);
            }
            if (! $payout->quote_expires_at || $payout->quote_expires_at->isPast()
                || ! $payout->challenge_expires_at || $payout->challenge_expires_at->isPast()) {
                $payout->update(['status' => BtcMobileMoneyPayout::STATUS_EXPIRED]);
                $expired = true;
                return null;
            }
            if ($payout->challenge_attempts >= 5) {
                throw ValidationException::withMessages(['code' => 'Too many attempts. Please request a new quote.']);
            }
            if (! $lockedUser->hasTwoFactorEnabled() || ! $lockedUser->two_factor_secret) {
                throw ValidationException::withMessages(['code' => 'Google Authenticator must be enabled to authorize this transfer.']);
            }

            $expectedNetwork = $payout->wallet_source === 'lightning'
                ? (string) config('bitcoin.lightning.network')
                : (string) config('bitcoin.network');

            if (! in_array($payout->wallet_source, ['onchain', 'lightning'], true)
                || $payout->funding_source !== 'internal'
                || ($payout->wallet_source === 'lightning' && ! config('bitcoin.lightning.enabled'))
                || $expectedNetwork === ''
                || $payout->network !== $expectedNetwork) {
                throw ValidationException::withMessages(['code' => 'The selected wallet source is not configured for this transfer.']);
            }

            $wallet = Wallet::query()->whereKey($payout->wallet_id)->lockForUpdate()->first();
            if (! $wallet || (string) $wallet->user_id !== (string) $lockedUser->getKey()
                || $wallet->asset !== 'BTC' || $wallet->network !== $payout->network
                || $wallet->status !== 'active') {
                throw ValidationException::withMessages(['code' => 'The Bitcoin wallet for this transfer is not valid.']);
            }

            $codeAccount = sprintf('BTC:USER:%s:%s', $lockedUser->getKey(), $payout->network);
            $account = LedgerAccount::query()->where('code', $codeAccount)
                ->where('user_id', $lockedUser->getKey())->where('wallet_id', $wallet->id)
                ->where('account_type', 'liability')->where('asset', 'BTC')
                ->where('network', $payout->network)->where('status', 'active')
                ->lockForUpdate()->first();

            if (! $account) {
                throw ValidationException::withMessages(['code' => 'Your BTC ledger account is not available.']);
            }

            $posted = $this->userBalance->getPostedBalanceForAccount($account);
            $bitcoinReserved = (int) BitcoinPayout::query()
                ->where('user_id', $lockedUser->getKey())->where('network', $payout->network)
                ->reservingBalance()->sum('total_debit_sats');
            $fiatReserved = (int) BtcMobileMoneyPayout::query()
                ->where('user_id', $lockedUser->getKey())->where('network', $payout->network)
                ->whereKeyNot($payout->id)->reservingBalance()->sum('amount_sats');
            $lightningReserved = (int) \App\Models\LightningPayment::query()
                ->where('user_id', $lockedUser->getKey())->where('network', $payout->network)
                ->reservingBalance()->sum('total_debit_sats');
            $available = max(0, $posted - $bitcoinReserved - $fiatReserved - $lightningReserved);

            if ((int) $payout->amount_sats > $available) {
                throw ValidationException::withMessages(['code' => 'Insufficient available BTC balance for this transfer.']);
            }

            $timeStep = $this->twoFactor->verifyCodeAndGetTimeStep($lockedUser->two_factor_secret, $code);
            if ($timeStep === null) {
                throw ValidationException::withMessages(['code' => 'The authenticator code is invalid.']);
            }
            if ($lockedUser->two_factor_last_used_at_step !== null
                && $timeStep <= (int) $lockedUser->two_factor_last_used_at_step) {
                throw ValidationException::withMessages(['code' => 'This authenticator code has already been used. Wait for a new code.']);
            }

            $now = now();
            $lockedUser->forceFill(['two_factor_last_used_at_step' => $timeStep])->save();
            $payout->forceFill([
                'status' => BtcMobileMoneyPayout::STATUS_PROCESSING,
                'authorized_totp_time_step' => $timeStep,
                'authorized_at' => $now,
                'reserved_at' => $now,
                'reservation_released_at' => null,
            ])->save();

            // Post the user debit in this same transaction. Once this
            // commits, the amount is no longer available for another spend.
            $this->settlement->debitForDispatch($payout->fresh());

            $this->activityLogger->log('bitcoin.mobile_money.authorized', $lockedUser,
                'BTC to Mobile Money transfer authorized; the user BTC ledger was debited before provider dispatch.',
                [
                    'transfer_reference' => $payout->reference,
                    'wallet_source' => $payout->wallet_source,
                    'funding_source' => $payout->funding_source,
                    'amount_sats' => (int) $payout->amount_sats,
                    'payout_xaf' => (int) $payout->payout_xaf,
                    'operator' => $payout->operator,
                    'available_before_debit_sats' => $available,
                ], $request);

            return $payout->fresh();
        }, 3);

        if ($expired || ! $payout) {
            throw ValidationException::withMessages(['code' => 'This quote has expired. Please request a new quote.']);
        }

        // The debit transaction has committed. Submit to the selected provider immediately
        // in this request so the caller receives the provider's latest known
        // status instead of depending on a queue worker to start the payout.
        // dispatch() claims submission_started_at under a row lock, so a
        // concurrent recovery job or duplicate request cannot submit twice.
        if ($payout->status === BtcMobileMoneyPayout::STATUS_COMPLIANCE_REVIEW) {
            return $payout;
        }

        $this->dispatch->dispatch((int) $payout->id);

        return BtcMobileMoneyPayout::query()->findOrFail($payout->id);
    }

    public function reconcile(BtcMobileMoneyPayout $payout): void
    {
        if (! $payout->provider_reference
            || ! in_array($payout->status, [
                BtcMobileMoneyPayout::STATUS_PROCESSING,
                BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN,
                BtcMobileMoneyPayout::STATUS_AMOUNT_MISMATCH,
            ], true)) {
            return;
        }

        $provider = $this->providerRegistry && $payout->provider
            ? $this->providerRegistry->get((string) $payout->provider, false)
            : $this->provider;
        $rawResult = $provider->status($payout->provider_reference);
        $result = $provider instanceof FiatPayoutResultNormalizer
            ? $provider->normalizeResult($rawResult)
            : $rawResult;
        $rawStatus = $result['status'] ?? null;
        if (! is_string($rawStatus) || trim($rawStatus) === '') {
            throw new RuntimeException('Provider status response did not include a valid transaction status.');
        }
        $status = strtoupper(trim($rawStatus));
        if (! in_array($status, ['PENDING', 'PROCESSING', 'SUCCESSFUL', 'FAILED'], true)) {
            throw new RuntimeException('Provider returned an unsupported transaction status.');
        }
        $fresh = DB::transaction(function () use ($payout, $result, $status): ?BtcMobileMoneyPayout {
            $locked = BtcMobileMoneyPayout::query()->whereKey($payout->id)->lockForUpdate()->first();
            if (! $locked || in_array($locked->status, [
                BtcMobileMoneyPayout::STATUS_SETTLED,
                BtcMobileMoneyPayout::STATUS_FAILED,
            ], true) || $locked->reservation_released_at !== null) {
                return null;
            }
            if ($locked->provider_reference !== null
                && ! hash_equals((string) $locked->provider_reference, (string) $payout->provider_reference)) {
                throw new RuntimeException('Provider reconciliation reference changed during status lookup.');
            }

            // Do not let a stale PENDING/PROCESSING lookup overwrite a newer
            // verified SUCCESSFUL callback already received from the provider.
            if ($locked->provider_status === 'SUCCESSFUL' && $status !== 'SUCCESSFUL') {
                return null;
            }

            $updates = [
                'provider_status' => $status,
                'provider_checked_at' => now(),
                'provider_response' => $this->safeResponse($result),
            ];
            if (in_array($status, ['PENDING', 'PROCESSING'], true)
                && $locked->status === BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN) {
                $updates['status'] = BtcMobileMoneyPayout::STATUS_PROCESSING;
            }
            $locked->forceFill($updates)->save();
            return $locked->fresh();
        }, 3);

        if (! $fresh) {
            return;
        }

        if ($status === 'SUCCESSFUL') {
            $this->settlement->settle($fresh, $result);
        } elseif ($status === 'FAILED') {
            $this->settlement->fail($fresh, $result);
        }
    }

    private function safeResponse(array $response): array
    {
        unset($response['token'], $response['password'], $response['authorization']);
        return $response;
    }
}
