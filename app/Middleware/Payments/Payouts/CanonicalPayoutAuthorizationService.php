<?php

namespace App\Middleware\Payments\Payouts;

use App\Middleware\Payments\Payouts\PayoutCorridorResolver;
use App\Models\BitcoinPayout;
use App\Models\BtcMobileMoneyPayout;
use App\Models\LedgerAccount;
use App\Models\LightningPayment;
use App\Models\PayoutTransaction;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Activity\ActivityLogger;
use App\Services\Bitcoin\BitcoinUserBalanceService;
use App\Services\Security\TwoFactorService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** Authorizes and funds canonical provider-neutral payout transactions. */
final class CanonicalPayoutAuthorizationService
{
    public function __construct(
        private readonly TwoFactorService $twoFactor,
        private readonly PayoutSettlementService $settlement,
        private readonly BtcMobileMoneyPayoutDispatchService $dispatch,
        private readonly PayoutCorridorResolver $corridors,
        private readonly ActivityLogger $activity,
    ) {
    }

    public function authorize(User $user, int $id, string $code): PayoutTransaction
    {
        $expired = false;
        $transaction = DB::transaction(function () use ($user, $id, $code, &$expired): ?PayoutTransaction {
            $lockedUser = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $payout = PayoutTransaction::query()->where('user_id', $lockedUser->getKey())
                ->whereNull('legacy_btc_mobile_money_payout_id')->whereKey($id)
                ->lockForUpdate()->firstOrFail();

            if ($payout->status !== PayoutTransaction::STATUS_PENDING_2FA) {
                throw ValidationException::withMessages(['code' => 'This payout is no longer awaiting authorization.']);
            }
            if (! $payout->quote_expires_at || $payout->quote_expires_at->isPast()
                || ! $payout->challenge_expires_at || $payout->challenge_expires_at->isPast()) {
                $payout->forceFill(['status' => PayoutTransaction::STATUS_EXPIRED])->save();
                $expired = true;
                return null;
            }
            if ((int) $payout->challenge_attempts >= 5) {
                throw ValidationException::withMessages(['code' => 'Too many attempts. Request a new payout quote.']);
            }
            if (! $lockedUser->hasTwoFactorEnabled() || ! $lockedUser->two_factor_secret) {
                throw ValidationException::withMessages(['code' => 'Google Authenticator must be enabled to authorize this payout.']);
            }
            if ($payout->funding_source !== 'internal'
                || ! in_array($payout->wallet_source, ['onchain', 'lightning'], true)) {
                throw ValidationException::withMessages(['code' => 'This canonical payout funding mode is not supported.']);
            }

            $step = $this->twoFactor->verifyCodeAndGetTimeStep($lockedUser->two_factor_secret, $code);
            if ($step === null) {
                throw ValidationException::withMessages(['code' => 'The authenticator code is invalid.']);
            }
            if ($lockedUser->two_factor_last_used_at_step !== null
                && $step <= (int) $lockedUser->two_factor_last_used_at_step) {
                throw ValidationException::withMessages(['code' => 'This authenticator code has already been used. Wait for a new code.']);
            }

            $expectedNetwork = $payout->wallet_source === 'lightning'
                ? (string) config('bitcoin.lightning.network') : (string) config('bitcoin.network');
            if ($expectedNetwork === '' || $expectedNetwork !== $payout->network
                || ($payout->wallet_source === 'lightning' && ! config('bitcoin.lightning.enabled'))) {
                throw ValidationException::withMessages(['code' => 'The selected Bitcoin wallet network is not configured.']);
            }

            // Resolve the exact corridor before any irreversible ledger posting.
            $this->corridors->resolve($payout);
            $wallet = Wallet::query()->whereKey($payout->wallet_id)->lockForUpdate()->first();
            if (! $wallet || (string) $wallet->user_id !== (string) $lockedUser->getKey()
                || $wallet->asset !== 'BTC' || $wallet->network !== $payout->network || $wallet->status !== 'active') {
                throw ValidationException::withMessages(['code' => 'The Bitcoin wallet for this payout is not valid.']);
            }
            $account = LedgerAccount::query()->where('code', sprintf('BTC:USER:%s:%s', $lockedUser->getKey(), $payout->network))
                ->where('user_id', $lockedUser->getKey())->where('wallet_id', $wallet->id)
                ->where('account_type', 'liability')->where('asset', 'BTC')->where('network', $payout->network)
                ->where('status', 'active')->lockForUpdate()->first();
            if (! $account) {
                throw ValidationException::withMessages(['code' => 'Insufficient available BTC balance for this payout.']);
            }

            $posted = app(BitcoinUserBalanceService::class)->getPostedBalanceForAccount($account);
            $bitcoinReserved = (int) BitcoinPayout::query()->where('user_id', $lockedUser->getKey())
                ->where('network', $payout->network)->reservingBalance()->sum('total_debit_sats');
            $legacyFiatReserved = (int) BtcMobileMoneyPayout::query()->where('user_id', $lockedUser->getKey())
                ->where('network', $payout->network)->reservingBalance()->sum('amount_sats');
            $canonicalFiatReserved = (int) PayoutTransaction::query()->where('user_id', $lockedUser->getKey())
                ->where('network', $payout->network)->whereNull('legacy_btc_mobile_money_payout_id')
                ->whereKeyNot($payout->getKey())->reservingBalance()->sum('amount_sats');
            $lightningReserved = (int) LightningPayment::query()->where('user_id', $lockedUser->getKey())
                ->where('network', $payout->network)->reservingBalance()->sum('total_debit_sats');
            $available = max(0, $posted - $bitcoinReserved - $legacyFiatReserved - $canonicalFiatReserved - $lightningReserved);
            if ((int) $payout->amount_sats > $available) {
                throw ValidationException::withMessages(['code' => 'Insufficient available BTC balance for this payout.']);
            }

            // Validate TOTP before creating compliance/limit reservations. A
            // failed authorization attempt must not consume a customer's
            // daily payout allowance. The step is committed only after policy
            // clearance and immediately before the ledger debit.
            $compliance = app(\App\Middleware\Compliance\Policies\CustomerKycEligibilityService::class)
                ->assertEligible($lockedUser, $payout);
            if (($compliance['risk_status'] ?? null) === 'pending_review') {
                return $payout->fresh();
            }

            $now = now();
            $lockedUser->forceFill(['two_factor_last_used_at_step' => $step])->save();
            $payout->forceFill([
                'status' => PayoutTransaction::STATUS_PROCESSING,
                'authorized_totp_time_step' => $step,
                'authorized_at' => $now,
                'reserved_at' => $now,
                'reservation_released_at' => null,
            ])->save();
            $this->settlement->debitForDispatch($payout->fresh());
            $this->activity->log('bitcoin.fiat_payout.authorized', $lockedUser,
                'Canonical local-fiat payout authorized with TOTP and debited from the BTC ledger before provider dispatch.', [
                    'payout_reference' => $payout->reference,
                    'payout_transaction_id' => $payout->id,
                    'amount_sats' => (int) $payout->amount_sats,
                    'recipient_amount_minor' => (int) $payout->recipient_amount_minor,
                    'currency_code' => $payout->currency_code,
                    'country_code' => $payout->country_code,
                    'payout_rail' => $payout->payout_rail,
                    'available_before_debit_sats' => $available,
                ]);
            return $payout->fresh();
        }, 3);

        if ($expired || ! $transaction) {
            throw ValidationException::withMessages(['code' => 'This payout quote has expired. Request a new quote.']);
        }
        if ($transaction->status === PayoutTransaction::STATUS_COMPLIANCE_REVIEW) {
            return $transaction;
        }

        // The provider orchestrator owns the at-most-once submission claim.
        $this->dispatch->dispatchCanonical((int) $transaction->id);
        return PayoutTransaction::query()->findOrFail($transaction->id);
    }
}
