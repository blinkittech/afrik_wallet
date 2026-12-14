<?php

namespace App\Services\Lightning;

use App\Middleware\Contracts\Nodes\LightningNode;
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
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Lightning funding for the existing BTC-to-Mobile-Money payout.
 * LND invoice settlement is verified independently before any ledger or payout-provider action.
 */
class LightningMobileMoneyFundingService
{
    public function __construct(
        private readonly LightningNode $lnd,
        private readonly TwoFactorService $twoFactor,
        private readonly LedgerService $ledger,
        private readonly BitcoinUserBalanceService $userBalance,
        private readonly BtcMobileMoneyExternalFundingService $externalFunding,
        private readonly BtcMobileMoneySettlementService $settlement,
        private readonly ActivityLogger $activityLogger,
    ) {}

    public function authorizeAndCreateInvoice(User $user, int $payoutId, string $code): BtcMobileMoneyPayout
    {
        if (! config('services.btc_mobile_money.enabled') || ! \App\Middleware\Providers\Registry\PayoutProviderRegistry::defaultEnabled()
            || ! config('bitcoin.lightning.enabled')) {
            throw ValidationException::withMessages(['code' => 'Lightning BTC to Mobile Money is currently unavailable.']);
        }

        $this->assertLndNetworkReady();
        $expiry = max(300, min(7200, (int) config('bitcoin.lightning.invoice_expiry_seconds', 1800)));
        $memo = null;
        $preimage = random_bytes(32);
        $paymentHash = hash('sha256', $preimage);

        // Persist the exact invoice identity and encrypted preimage before calling LND.
        // The external call is deliberately outside this transaction so a process crash
        // cannot roll back the recovery information after LND has accepted the invoice.
        $payout = DB::transaction(function () use ($user, $payoutId, $code, $expiry, $preimage, $paymentHash, &$memo) {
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

            $memo = 'AFRIK BTC-MoMo ' . $payout->reference;
            $metadata = (array) $payout->metadata;
            $metadata['lightning_invoice_recovery'] = [
                'preimage_encrypted' => Crypt::encryptString(bin2hex($preimage)),
                'memo' => $memo,
                'expiry_seconds' => $expiry,
                'claimed_at' => now()->toIso8601String(),
            ];

            // Consume the TOTP step and durably claim the payment hash before LND.
            $lockedUser->forceFill(['two_factor_last_used_at_step' => $timeStep])->save();
            $payout->forceFill([
                'status' => BtcMobileMoneyPayout::STATUS_PROCESSING,
                'funding_status' => 'lightning_invoice_creating',
                'authorized_totp_time_step' => $timeStep,
                'authorized_at' => now(),
                'lightning_payment_hash' => $paymentHash,
                'lightning_amount_msat' => (int) $payout->amount_sats * 1000,
                'lightning_invoice_state' => 'CREATING',
                'metadata' => $metadata,
            ])->save();

            return $payout->fresh();
        }, 3);

        if ($payout->funding_status !== 'lightning_invoice_creating'
            || ! $payout->lightning_payment_hash
            || $payout->lightning_payment_request) {
            return $payout;
        }

        try {
            $invoice = $this->lnd->createInvoiceWithPreimage(
                (int) $payout->amount_sats,
                (string) $memo,
                $expiry,
                $preimage
            );

            return $this->completeFundingInvoiceClaim($payout, $invoice, false);
        } catch (Throwable $exception) {
            $latest = $payout->fresh();
            // If the invoice identity was already finalized, never downgrade it due
            // to a later logging or response error.
            if ($latest->lightning_payment_request) {
                report($exception);
                return $latest;
            }

            $latest->forceFill([
                'status' => BtcMobileMoneyPayout::STATUS_FUNDING_REVIEW,
                'funding_status' => 'invoice_creation_review',
                'lightning_failure_reason' => 'Invoice creation could not be confirmed. The original invoice identity is retained for safe reconciliation. Do not authorize or create another invoice for this payout.',
            ])->save();
            $this->activityLogger->log(
                'bitcoin.mobile_money.lightning_invoice_creation_unknown',
                $latest->user,
                'Lightning invoice creation could not be confirmed and requires reconciliation.',
                [
                    'transfer_reference' => $latest->reference,
                    'payment_hash' => $latest->lightning_payment_hash,
                    'exception_class' => $exception::class,
                ]
            );
            report($exception);
            return $latest->fresh();
        }
    }

    private function assertLndNetworkReady(): void
    {
        if (! config('bitcoin.lightning.enabled')) {
            throw ValidationException::withMessages(['lightning' => 'Lightning integration is disabled.']);
        }

        $expectedNetwork = (string) config('bitcoin.lightning.network');
        $info = $this->lnd->getInfo();
        $actualNetwork = (string) ($info['chains'][0]['network'] ?? '');
        if ($expectedNetwork === '' || $actualNetwork !== $expectedNetwork
            || ! (bool) ($info['synced_to_chain'] ?? false)) {
            throw ValidationException::withMessages([
                'lightning' => 'The connected LND node is not fully synchronized on AFRIK configured Lightning network. No invoice operation was started.',
            ]);
        }
    }

    /** Finalize the saved Mobile Money invoice claim after verifying LND's response. */
    private function completeFundingInvoiceClaim(BtcMobileMoneyPayout $payout, array $invoice, bool $recovered): BtcMobileMoneyPayout
    {
        $paymentRequest = (string) ($invoice['payment_request'] ?? '');
        $reportedHash = $this->decodeInvoiceHash((string) ($invoice['r_hash'] ?? ''));
        $reportedAmountMsat = isset($invoice['value_msat'])
            ? (int) $invoice['value_msat']
            : (isset($invoice['value']) ? (int) $invoice['value'] * 1000 : null);
        $expectedPrefix = match ((string) $payout->network) {
            'main', 'mainnet' => 'lnbc',
            'testnet', 'testnet3', 'testnet4' => 'lntb',
            'regtest' => 'lnbcrt',
            default => null,
        };

        if (
            $paymentRequest === ''
            || $reportedHash === ''
            || ! hash_equals(strtolower((string) $payout->lightning_payment_hash), $reportedHash)
            || $expectedPrefix === null
            || ! str_starts_with(strtolower($paymentRequest), $expectedPrefix)
            || ($recovered && $reportedAmountMsat === null)
            || ($reportedAmountMsat !== null && $reportedAmountMsat !== (int) $payout->amount_sats * 1000)
        ) {
            throw new RuntimeException('LND invoice identity, network, or amount did not match the saved BTC-to-Mobile-Money payout.');
        }

        $expirySeconds = max(300, min(7200, (int) ($invoice['expiry'] ?? data_get($payout->metadata, 'lightning_invoice_recovery.expiry_seconds', 1800))));
        $creationDate = (int) ($invoice['creation_date'] ?? 0);
        $expiresAt = $creationDate > 0
            ? now()->setTimestamp($creationDate)->addSeconds($expirySeconds)
            : now()->addSeconds($expirySeconds);
        $state = strtoupper((string) ($invoice['state'] ?? 'OPEN'));

        $updated = DB::transaction(function () use ($payout, $paymentRequest, $expiresAt, $state): BtcMobileMoneyPayout {
            $record = BtcMobileMoneyPayout::query()->whereKey($payout->id)->lockForUpdate()->firstOrFail();
            if ($record->lightning_payment_request !== null) {
                if (! hash_equals((string) $record->lightning_payment_request, $paymentRequest)
                    || ! hash_equals((string) $record->lightning_payment_hash, (string) $payout->lightning_payment_hash)) {
                    throw new RuntimeException('The BTC-to-Mobile-Money invoice identity changed during reconciliation.');
                }
                return $record->fresh();
            }
            if (! hash_equals((string) $record->lightning_payment_hash, (string) $payout->lightning_payment_hash)) {
                throw new RuntimeException('The BTC-to-Mobile-Money invoice claim changed during reconciliation.');
            }

            $metadata = (array) $record->metadata;
            $recovery = (array) ($metadata['lightning_invoice_recovery'] ?? []);
            unset($recovery['preimage_encrypted']);
            $recovery['invoice_finalized_at'] = now()->toIso8601String();
            $metadata['lightning_invoice_recovery'] = $recovery;

            $record->forceFill([
                'lightning_payment_request' => $paymentRequest,
                'lightning_invoice_state' => $state,
                'lightning_expires_at' => $expiresAt,
                'payment_expires_at' => $expiresAt,
                'status' => BtcMobileMoneyPayout::STATUS_AWAITING_PAYMENT,
                'funding_status' => 'awaiting_lightning_payment',
                'lightning_failure_reason' => null,
                'metadata' => $metadata,
            ])->save();

            return $record->fresh();
        }, 3);

        $this->activityLogger->log(
            $recovered ? 'bitcoin.mobile_money.lightning_invoice_recovered' : 'bitcoin.mobile_money.lightning_invoice_created',
            $updated->user,
            $recovered ? 'A previously uncertain BTC-to-Mobile-Money Lightning invoice was recovered from LND.' : 'A fixed-value Lightning invoice was created for a BTC-to-Mobile-Money payout.',
            [
                'transfer_reference' => $updated->reference,
                'payment_hash' => $updated->lightning_payment_hash,
                'amount_sats' => (int) $updated->amount_sats,
                'expires_at' => $updated->lightning_expires_at?->toIso8601String(),
            ]
        );

        return $updated;
    }

    private function decodeInvoiceHash(string $encoded): string
    {
        if (preg_match('/^[a-f0-9]{64}$/i', $encoded)) {
            return strtolower($encoded);
        }
        $base64 = strtr($encoded, '-_', '+/');
        $base64 .= str_repeat('=', (4 - strlen($base64) % 4) % 4);
        $decoded = base64_decode($base64, true);
        return is_string($decoded) && strlen($decoded) === 32 ? bin2hex($decoded) : '';
    }

    /** Reconcile pending Lightning invoices. Returns count of verified payments handed off. */
    public function reconcilePending(int $limit = 50): int
    {
        if (! config('bitcoin.lightning.enabled')) {
            return 0;
        }
        $this->assertLndNetworkReady();

        $limit = max(1, min(200, $limit));
        $handedOff = 0;
        $claims = BtcMobileMoneyPayout::query()
            ->where('wallet_source', 'lightning')
            ->where('funding_source', 'external')
            ->whereNotNull('lightning_payment_hash')
            ->whereNull('lightning_payment_request')
            ->whereNotNull('metadata->lightning_invoice_recovery->preimage_encrypted')
            ->where(function ($query) {
                $query->where('funding_status', 'invoice_creation_review')
                    ->orWhere(function ($stale) {
                        $stale->where('funding_status', 'lightning_invoice_creating')
                            ->where('updated_at', '<=', now()->subMinutes(5));
                    });
            })
            ->orderBy('id')->limit($limit)->get();

        foreach ($claims as $claim) {
            try {
                $preimageHex = Crypt::decryptString((string) data_get($claim->metadata, 'lightning_invoice_recovery.preimage_encrypted', ''));
                $preimage = hex2bin($preimageHex);
                if ($preimage === false || strlen($preimage) !== 32
                    || ! hash_equals((string) $claim->lightning_payment_hash, hash('sha256', $preimage))) {
                    throw new RuntimeException('The encrypted BTC-to-Mobile-Money invoice recovery secret failed integrity verification.');
                }

                $invoiceWasLookedUp = true;
                try {
                    $invoice = $this->lnd->lookupInvoice((string) $claim->lightning_payment_hash);
                } catch (LndInvoiceNotFoundException) {
                    try {
                        $invoice = $this->lnd->createInvoiceWithPreimage(
                            (int) $claim->amount_sats,
                            (string) data_get($claim->metadata, 'lightning_invoice_recovery.memo', 'AFRIK BTC-MoMo ' . $claim->reference),
                            (int) data_get($claim->metadata, 'lightning_invoice_recovery.expiry_seconds', 1800),
                            $preimage
                        );
                        $invoiceWasLookedUp = false;
                    } catch (Throwable $creationException) {
                        try {
                            $invoice = $this->lnd->lookupInvoice((string) $claim->lightning_payment_hash);
                            $invoiceWasLookedUp = true;
                        } catch (Throwable) {
                            throw $creationException;
                        }
                    }
                }

                $completed = $this->completeFundingInvoiceClaim($claim, $invoice, $invoiceWasLookedUp);
                $state = strtoupper((string) ($invoice['state'] ?? 'OPEN'));
                if ($state === 'SETTLED') {
                    if ($this->acceptSettledInvoice($completed->id, $invoice)) {
                        $handedOff++;
                    }
                } elseif (in_array($state, ['CANCELED', 'EXPIRED'], true)) {
                    $completed->forceFill([
                        'status' => BtcMobileMoneyPayout::STATUS_EXPIRED,
                        'funding_status' => 'lightning_invoice_expired',
                        'lightning_invoice_state' => $state,
                    ])->save();
                    app(\App\Middleware\Compliance\Limits\PayoutLimitReservationService::class)
                        ->release($completed->fresh(), 'Lightning invoice was confirmed cancelled or expired.');
                }
            } catch (Throwable $exception) {
                $latest = $claim->fresh();
                if ($latest && ! $latest->lightning_payment_request) {
                    $latest->forceFill([
                        'status' => BtcMobileMoneyPayout::STATUS_FUNDING_REVIEW,
                        'funding_status' => 'invoice_creation_review',
                        'lightning_failure_reason' => 'Invoice recovery is still unresolved. The original payment hash is retained and no new invoice identity was created.',
                    ])->save();
                }
                report($exception);
            }
        }

        $payouts = BtcMobileMoneyPayout::query()
            ->where('wallet_source', 'lightning')->where('funding_source', 'external')
            ->whereNotNull('lightning_payment_hash')
            ->whereNotNull('lightning_payment_request')
            ->whereIn('status', [BtcMobileMoneyPayout::STATUS_AWAITING_PAYMENT, BtcMobileMoneyPayout::STATUS_EXPIRED])
            ->where(function ($query) {
                $query->whereNull('lightning_invoice_state')
                    ->orWhereNotIn('lightning_invoice_state', ['CANCELED', 'EXPIRED']);
            })
            ->orderBy('id')->limit($limit)->get();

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
                    $updates = ['lightning_invoice_state' => $state, 'updated_at' => now()];
                    $expiredByTime = $state === 'OPEN'
                        && $payout->lightning_expires_at
                        && $payout->lightning_expires_at->lte(now());
                    if ($expiredByTime && $payout->status !== BtcMobileMoneyPayout::STATUS_EXPIRED) {
                        $updates['status'] = BtcMobileMoneyPayout::STATUS_EXPIRED;
                        $updates['funding_status'] = 'lightning_invoice_expired';
                    }
                    BtcMobileMoneyPayout::query()->whereKey($payout->id)
                        ->whereIn('status', [BtcMobileMoneyPayout::STATUS_AWAITING_PAYMENT, BtcMobileMoneyPayout::STATUS_EXPIRED])
                        ->update($updates);
                    if ($expiredByTime) {
                        $expiredPayout = BtcMobileMoneyPayout::query()->find($payout->id);
                        if ($expiredPayout) {
                            // release() is idempotent, so repeat it until the reservation is released.
                            app(\App\Middleware\Compliance\Limits\PayoutLimitReservationService::class)
                                ->release($expiredPayout, 'Lightning invoice reached its expiry time without a settled payment.');
                        }
                    }
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $handedOff;
    }

    private function acceptSettledInvoice(int $payoutId, array $invoice): bool
    {
        // Base64 is case-sensitive. Decode the original LND value before
        // normalizing the resulting hexadecimal payment hash.
        $paymentHash = $this->decodeInvoiceHash((string) ($invoice['r_hash'] ?? ''));

        $settledMsat = isset($invoice['amt_paid_msat'])
            ? (int) $invoice['amt_paid_msat']
            : (isset($invoice['amt_paid_sat']) ? (int) $invoice['amt_paid_sat'] * 1000 : 0);
        $invoiceValueMsat = isset($invoice['value_msat'])
            ? (int) $invoice['value_msat']
            : (isset($invoice['value']) ? (int) $invoice['value'] * 1000 : null);
        $payout = DB::transaction(function () use ($payoutId, $invoice, $paymentHash, $settledMsat, $invoiceValueMsat) {
            $payout = BtcMobileMoneyPayout::query()->whereKey($payoutId)->lockForUpdate()->first();
            if (! $payout || $payout->wallet_source !== 'lightning' || $payout->funding_source !== 'external') {
                return null;
            }
            if ($payout->lightning_settled_at !== null) {
                // Another reconciliation worker already claimed and processed this
                // invoice. Never hand the same payout to a provider a second time.
                return null;
            }
            if (! hash_equals((string) $payout->lightning_payment_hash, $paymentHash)
                || $settledMsat !== (int) $payout->amount_sats * 1000
                || ($invoiceValueMsat !== null && $invoiceValueMsat !== (int) $payout->amount_sats * 1000)) {
                $payout->forceFill([
                    'status' => BtcMobileMoneyPayout::STATUS_AMOUNT_MISMATCH,
                    'funding_status' => 'lightning_amount_or_hash_mismatch',
                    'lightning_invoice_state' => 'SETTLED_REVIEW',
                    'lightning_failure_reason' => 'LND reported a settled invoice whose payment hash or exact amount did not match the payout quote. No provider payout was submitted.',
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
                    'lightning_failure_reason' => 'The Lightning invoice was settled after its expiry. Funds were credited to the user BTC ledger, but no provider payout was submitted.',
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
                'Verified Lightning payment was posted and debited from the user BTC ledger before provider dispatch.', [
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
