<?php

namespace App\Services\Lightning;

use App\Models\BtcMobileMoneyPayout;
use App\Models\LedgerAccount;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Activity\ActivityLogger;
use App\Services\Bitcoin\BitcoinUserBalanceService;
use App\Services\Bitcoin\BtcMobileMoneyExternalFundingService;
use App\Services\Bitcoin\BtcMobileMoneySettlementService;
use App\Services\Ledger\LedgerService;
use App\Services\Security\TwoFactorService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Lightning funding for the existing BTC-to-Mobile-Money payout.
 * LND invoice settlement is verified independently before any ledger or CamPay action.
 */
class LightningMobileMoneyFundingService
{
    public function __construct(
        private readonly LndRestClient $lnd,
        private readonly TwoFactorService $twoFactor,
        private readonly LedgerService $ledger,
        private readonly BitcoinUserBalanceService $userBalance,
        private readonly BtcMobileMoneyExternalFundingService $externalFunding,
        private readonly BtcMobileMoneySettlementService $settlement,
        private readonly ActivityLogger $activityLogger,
    ) {}

    public function authorizeAndCreateInvoice(User $user, int $payoutId, string $code): BtcMobileMoneyPayout
    {
        if (! config('services.btc_mobile_money.enabled') || ! \App\Services\Providers\FiatPayoutProviderRegistry::defaultEnabled()
            || ! config('bitcoin.lightning.enabled')) {
            throw ValidationException::withMessages(['code' => 'Lightning BTC to Mobile Money is currently unavailable.']);
        }

        return DB::transaction(function () use ($user, $payoutId, $code) {
            $lockedUser = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $payout = BtcMobileMoneyPayout::query()->where('user_id', $lockedUser->getKey())
                ->whereKey($payoutId)->lockForUpdate()->firstOrFail();

            $compliance = app(\App\Middleware\Compliance\Policies\CustomerKycEligibilityService::class)
                ->assertEligible($lockedUser, $payout);
            if (($compliance['risk_status'] ?? null) === 'pending_review') {
                return $payout->fresh();
            }

            if ($payout->wallet_source !== 'lightning' || $payout->funding_source !== 'external' || $payout->status !== BtcMobileMoneyPayout::STATUS_PENDING_2FA) {
                throw ValidationException::withMessages(['code' => 'This Lightning transfer is no longer awaiting authorization.']);
            }
            if (! $payout->quote_expires_at || $payout->quote_expires_at->isPast()
                || ! $payout->challenge_expires_at || $payout->challenge_expires_at->isPast()) {
                $payout->forceFill(['status' => BtcMobileMoneyPayout::STATUS_EXPIRED, 'funding_status' => 'quote_expired'])->save();
                throw ValidationException::withMessages(['code' => 'This quote has expired. Please request a new quote.']);
            }
            if ((int) $payout->challenge_attempts >= 5 || ! $lockedUser->hasTwoFactorEnabled() || ! $lockedUser->two_factor_secret) {
                throw ValidationException::withMessages(['code' => 'Google Authenticator authorization is unavailable.']);
            }
            if ($payout->lightning_payment_hash || $payout->lightning_payment_request) {
                throw ValidationException::withMessages(['code' => 'An invoice has already been created for this payout.']);
            }

            $wallet = Wallet::query()->whereKey($payout->wallet_id)->lockForUpdate()->first();
            if (! $wallet || (string) $wallet->user_id !== (string) $lockedUser->getKey() || $wallet->asset !== 'BTC'
                || $wallet->network !== $payout->network || $wallet->status !== 'active'
                || $payout->network !== config('bitcoin.lightning.network')) {
                throw ValidationException::withMessages(['code' => 'The Bitcoin wallet or Lightning network does not match this quote.']);
            }

            $timeStep = $this->twoFactor->verifyCodeAndGetTimeStep($lockedUser->two_factor_secret, $code);
            if ($timeStep === null || ($lockedUser->two_factor_last_used_at_step !== null
                && $timeStep <= (int) $lockedUser->two_factor_last_used_at_step)) {
                throw ValidationException::withMessages(['code' => 'The authenticator code is invalid or has already been used.']);
            }

            // Consume the TOTP step before the external LND call. A failed invoice request
            // requires a fresh TOTP code and cannot replay the same authorization.
            $lockedUser->forceFill(['two_factor_last_used_at_step' => $timeStep])->save();
            $payout->forceFill([
                'status' => BtcMobileMoneyPayout::STATUS_PROCESSING,
                'funding_status' => 'lightning_invoice_creating',
                'authorized_totp_time_step' => $timeStep,
                'authorized_at' => now(),
            ])->save();

            try {
                $expiry = max(300, min(7200, (int) config('bitcoin.lightning.invoice_expiry_seconds', 1800)));
                $invoice = $this->lnd->createInvoice(
                    (int) $payout->amount_sats,
                    'AFRIK BTC-MoMo ' . $payout->reference,
                    $expiry
                );
                $paymentRequest = (string) ($invoice['payment_request'] ?? '');
                $rHash = (string) ($invoice['r_hash'] ?? '');
                $hashBytes = base64_decode(strtr($rHash, '-_', '+/'), true);
                if ($paymentRequest === '' || $hashBytes === false || strlen($hashBytes) !== 32) {
                    throw new RuntimeException('LND returned an incomplete invoice identity.');
                }
                $paymentHash = bin2hex($hashBytes);
                $expiresAt = now()->addSeconds($expiry);

                $payout->forceFill([
                    'lightning_payment_hash' => $paymentHash,
                    'lightning_payment_request' => $paymentRequest,
                    'lightning_amount_msat' => (int) $payout->amount_sats * 1000,
                    'lightning_invoice_state' => 'OPEN',
                    'lightning_expires_at' => $expiresAt,
                    'payment_expires_at' => $expiresAt,
                    'status' => BtcMobileMoneyPayout::STATUS_AWAITING_PAYMENT,
                    'funding_status' => 'awaiting_lightning_payment',
                ])->save();
            } catch (Throwable $exception) {
                report($exception);
                $payout->forceFill([
                    'status' => BtcMobileMoneyPayout::STATUS_FUNDING_REVIEW,
                    'funding_status' => 'invoice_creation_review',
                    'lightning_failure_reason' => 'Invoice creation could not be confirmed. Contact support before retrying.',
                ])->save();
                // Return the review state so the transaction commits. Throwing here would
                // roll back the TOTP consumption and the safety state transition.
                return $payout->fresh();
            }

            $this->activityLogger->log('bitcoin.mobile_money.lightning_invoice_created', $lockedUser,
                'A fixed-value Lightning invoice was created for a BTC to Mobile Money payout.', [
                    'transfer_reference' => $payout->reference,
                    'wallet_source' => $payout->wallet_source,
                    'funding_source' => $payout->funding_source,
                    'payment_hash' => $paymentHash,
                    'amount_sats' => (int) $payout->amount_sats,
                    'expires_at' => $expiresAt->toIso8601String(),
                ]);

            return $payout->fresh();
        }, 3);
    }

    /** Reconcile pending Lightning invoices. Returns count of verified payments handed off. */
    public function reconcilePending(int $limit = 50): int
    {
        if (! config('bitcoin.lightning.enabled')) {
            return 0;
        }

        // A process may stop after the reservation commits but before the provider
        // response is persisted. Never resubmit that uncertain withdrawal.
        BtcMobileMoneyPayout::query()
            ->where('wallet_source', 'lightning')->where('funding_source', 'external')
            ->where('status', BtcMobileMoneyPayout::STATUS_PROCESSING)
            ->whereNotNull('lightning_settled_at')
            ->whereNotNull('reserved_at')
            ->whereNotNull('submission_started_at')
            ->where('submission_started_at', '<=', now()->subMinutes(5))
            ->whereNull('provider_reference')
            ->update([
                'status' => BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN,
                'failure_reason' => 'No provider feedback was received within five minutes for this Lightning-funded payout. The BTC debit remains reserved until CamPay confirms the outcome. AFRIK will not submit it again.',
                'updated_at' => now(),
            ]);

        $payouts = BtcMobileMoneyPayout::query()
            ->where('wallet_source', 'lightning')->where('funding_source', 'external')
            ->whereNotNull('lightning_payment_hash')
            ->whereIn('status', [BtcMobileMoneyPayout::STATUS_AWAITING_PAYMENT, BtcMobileMoneyPayout::STATUS_EXPIRED])
            ->where(function ($query) {
                $query->whereNull('lightning_invoice_state')
                    ->orWhereNotIn('lightning_invoice_state', ['CANCELED', 'EXPIRED']);
            })
            ->orderBy('id')->limit(max(1, min(200, $limit)))->get();

        $handedOff = 0;
        foreach ($payouts as $payout) {
            try {
                $invoice = $this->lnd->lookupInvoice((string) $payout->lightning_payment_hash);
                $state = strtoupper((string) ($invoice['state'] ?? 'UNKNOWN'));
                if ($state === 'SETTLED') {
                    if ($this->acceptSettledInvoice($payout->id, $invoice)) {
                        $handedOff++;
                    }
                } elseif (in_array($state, ['CANCELED', 'EXPIRED'], true)) {
                    $updated = BtcMobileMoneyPayout::query()->whereKey($payout->id)
                        ->whereNull('lightning_settled_at')
                        ->whereIn('status', [BtcMobileMoneyPayout::STATUS_AWAITING_PAYMENT, BtcMobileMoneyPayout::STATUS_EXPIRED])
                        ->update([
                            'lightning_invoice_state' => $state,
                            'status' => BtcMobileMoneyPayout::STATUS_EXPIRED,
                            'funding_status' => 'lightning_invoice_expired',
                            'updated_at' => now(),
                        ]);
                    if ($updated > 0) {
                        $expiredPayout = BtcMobileMoneyPayout::query()->find($payout->id);
                        if ($expiredPayout) {
                            app(\App\Middleware\Compliance\Limits\PayoutLimitReservationService::class)
                                ->release($expiredPayout, 'Lightning invoice was confirmed cancelled or expired.');
                        }
                    }
                } else {
                    BtcMobileMoneyPayout::query()->whereKey($payout->id)
                        ->whereIn('status', [BtcMobileMoneyPayout::STATUS_AWAITING_PAYMENT, BtcMobileMoneyPayout::STATUS_EXPIRED])
                        ->update(['lightning_invoice_state' => $state, 'updated_at' => now()]);
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $handedOff;
    }

    private function acceptSettledInvoice(int $payoutId, array $invoice): bool
    {
        $paymentHash = strtolower((string) ($invoice['r_hash'] ?? ''));
        if ($paymentHash !== '' && strlen($paymentHash) !== 64) {
            $decoded = base64_decode(strtr($paymentHash, '-_', '+/'), true);
            $paymentHash = $decoded !== false ? bin2hex($decoded) : '';
        }

        $settledMsat = isset($invoice['amt_paid_msat'])
            ? (int) $invoice['amt_paid_msat']
            : (isset($invoice['amt_paid_sat']) ? (int) $invoice['amt_paid_sat'] * 1000 : 0);
        $payout = DB::transaction(function () use ($payoutId, $invoice, $paymentHash, $settledMsat) {
            $payout = BtcMobileMoneyPayout::query()->whereKey($payoutId)->lockForUpdate()->first();
            if (! $payout || $payout->wallet_source !== 'lightning' || $payout->funding_source !== 'external') {
                return null;
            }
            if ($payout->lightning_settled_at !== null) {
                // Another reconciliation worker already claimed and processed this
                // invoice. Never hand the same payout to CamPay a second time.
                return null;
            }
            if (! hash_equals((string) $payout->lightning_payment_hash, $paymentHash)
                || $settledMsat !== (int) $payout->amount_sats * 1000) {
                $payout->forceFill([
                    'status' => BtcMobileMoneyPayout::STATUS_AMOUNT_MISMATCH,
                    'funding_status' => 'lightning_amount_or_hash_mismatch',
                    'lightning_invoice_state' => 'SETTLED_REVIEW',
                    'lightning_failure_reason' => 'LND reported a settled invoice whose payment hash or exact amount did not match the payout quote. No CamPay payout was submitted.',
                    'failure_reason' => 'Lightning payment requires manual review. No Mobile Money payout was submitted.',
                ])->save();
                $this->activityLogger->log('bitcoin.mobile_money.lightning_payment_mismatch', $payout->user,
                    'Lightning invoice settlement did not match the saved payout identity or amount.', [
                        'transfer_reference' => $payout->reference,
                        'expected_amount_msat' => (int) $payout->amount_sats * 1000,
                        'reported_amount_msat' => $settledMsat,
                    ]);
                return null;
            }

            $settleDate = (int) ($invoice['settle_date'] ?? 0);
            $settledAt = $settleDate > 0 ? now()->setTimestamp($settleDate) : now();
            $payout->forceFill([
                'lightning_invoice_state' => 'SETTLED',
                'lightning_settled_at' => $settledAt,
                'received_amount_sats' => (int) $payout->amount_sats,
                'payment_credited_at' => $settledAt,
                'funding_status' => ($payout->lightning_expires_at && $settledAt->gt($payout->lightning_expires_at))
                    ? 'late_lightning_payment_review' : 'lightning_payment_verified',
            ])->save();

            // Post the verified receipt even if it arrived late. Late funds belong
            // to the user's BTC liability, but must not trigger the MoMo payout.
            $this->ledger->creditLightningMobileMoneyFunding($payout);

            if ($payout->lightning_expires_at && $settledAt->gt($payout->lightning_expires_at)) {
                $payout->forceFill([
                    'status' => BtcMobileMoneyPayout::STATUS_FUNDING_REVIEW,
                    'lightning_failure_reason' => 'The Lightning invoice was settled after its expiry. Funds were credited to the user BTC ledger, but no CamPay payout was submitted.',
                ])->save();
                return null;
            }

            $wallet = Wallet::query()->whereKey($payout->wallet_id)->lockForUpdate()->first();
            $accountCode = sprintf('BTC:USER:%s:%s', $payout->user_id, $payout->network);
            $account = LedgerAccount::query()->where('code', $accountCode)
                ->where('user_id', $payout->user_id)->where('wallet_id', $payout->wallet_id)
                ->where('account_type', 'liability')->where('asset', 'BTC')
                ->where('network', $payout->network)->where('status', 'active')->lockForUpdate()->first();

            if (! $wallet || $wallet->status !== 'active' || ! $account) {
                $payout->forceFill(['status' => BtcMobileMoneyPayout::STATUS_FUNDING_REVIEW,
                    'funding_status' => 'lightning_ledger_account_review'])->save();
                return null;
            }

            $posted = $this->userBalance->getPostedBalanceForAccount($account);
            $bitcoinReserved = (int) \App\Models\BitcoinPayout::query()
                ->where('user_id', $payout->user_id)->where('network', $payout->network)
                ->reservingBalance()->sum('total_debit_sats');
            $otherFiatReserved = (int) BtcMobileMoneyPayout::query()
                ->where('user_id', $payout->user_id)->where('network', $payout->network)
                ->whereKeyNot($payout->id)->reservingBalance()->sum('amount_sats');
            $lightningReserved = (int) \App\Models\LightningPayment::query()
                ->where('user_id', $payout->user_id)->where('network', $payout->network)
                ->reservingBalance()->sum('total_debit_sats');
            $available = max(0, $posted - $bitcoinReserved - $otherFiatReserved - $lightningReserved);
            if ((int) $payout->amount_sats > $available) {
                $payout->forceFill(['status' => BtcMobileMoneyPayout::STATUS_FUNDING_REVIEW,
                    'funding_status' => 'lightning_insufficient_available_balance',
                    'lightning_failure_reason' => 'Verified Lightning funds were credited, but the payout reservation could not be safely completed.'])->save();
                return null;
            }

            $payout->forceFill([
                'status' => BtcMobileMoneyPayout::STATUS_PROCESSING,
                'funding_status' => 'lightning_credited_and_reserved',
                'reserved_at' => now(),
                'reservation_released_at' => null,
            ])->save();

            // The Lightning invoice has been independently settled and its
            // receipt credited. Debit the same BTC liability before dispatch.
            $this->settlement->debitForDispatch($payout->fresh());

            $this->activityLogger->log('bitcoin.mobile_money.lightning_payment_credited', $payout->user,
                'Verified Lightning payment was posted and debited from the user BTC ledger before CamPay dispatch.', [
                    'transfer_reference' => $payout->reference,
                    'payment_hash' => $payout->lightning_payment_hash,
                    'amount_sats' => (int) $payout->amount_sats,
                    'available_before_debit_sats' => $available,
                ]);

            return $payout->fresh();
        }, 3);

        if (! $payout || $payout->status !== BtcMobileMoneyPayout::STATUS_PROCESSING
            || ! $payout->reserved_at || ! $payout->lightning_settled_at) {
            return false;
        }

        // Provider call is deliberately outside the database transaction.
        $this->externalFunding->submitVerifiedLightningPayout($payout);
        return true;
    }
}
