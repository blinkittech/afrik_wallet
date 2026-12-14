<?php

namespace App\Services\Lightning;

use App\Middleware\Contracts\Nodes\LightningNode;

use App\Models\BitcoinPayout;
use App\Models\BtcMobileMoneyPayout;
use App\Models\LedgerAccount;
use App\Models\LightningPayment;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Activity\ActivityLogger;
use App\Services\Bitcoin\BitcoinUserBalanceService;
use App\Middleware\Contracts\Nodes\BitcoinNode;
use App\Services\Ledger\LedgerService;
use App\Services\Security\TwoFactorService;
use App\Services\Developer\DeveloperWebhookEventDispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class LightningWalletService
{
    public function __construct(
        private readonly LightningNode $lnd,
        private readonly LedgerService $ledger,
        private readonly BitcoinUserBalanceService $userBalance,
        private readonly BitcoinNode $bitcoinRpc,
        private readonly TwoFactorService $twoFactor,
        private readonly ActivityLogger $activityLogger,
        private readonly ?DeveloperWebhookEventDispatcher $developerWebhooks = null,
    ) {}

    public function isReady(): bool
    {
        try {
            $this->assertNetworkReady();
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public function createReceiveInvoice(
        User $user,
        int $amountSats,
        string $memo = '',
        array $sourceMetadata = [],
        ?string $idempotencyKey = null
    ): LightningPayment {
        $this->assertNetworkReady();
        if ($amountSats < 1 || $amountSats > (int) config('bitcoin.lightning.max_invoice_sats', 100000000)) {
            throw ValidationException::withMessages(['amount_sats' => 'Enter a valid Lightning invoice amount.']);
        }

        $network = (string) config('bitcoin.lightning.network');
        $memo = trim($memo);
        $effectiveMemo = $memo !== '' ? $memo : 'AFRIK Bitcoin wallet deposit';
        // Internal callers also receive a durable local claim. API callers pass
        // their UUID key so retries return the same claim.
        $idempotencyKey ??= (string) Str::uuid();
        $requestHash = hash('sha256', json_encode([
            'amount_sats' => $amountSats,
            'memo' => $effectiveMemo,
            'network' => $network,
            'source' => (string) ($sourceMetadata['source'] ?? 'user_wallet_receive'),
        ], JSON_THROW_ON_ERROR));
        $preimage = random_bytes(32);
        $paymentHash = hash('sha256', $preimage);

        $claim = DB::transaction(function () use (
            $user, $amountSats, $effectiveMemo, $network, $idempotencyKey,
            $requestHash, $sourceMetadata, $preimage, $paymentHash
        ): array {
            $lockedUser = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $existing = LightningPayment::query()->where('idempotency_key', $idempotencyKey)->first();

            if ($existing) {
                if ((string) $existing->user_id !== (string) $lockedUser->getKey()) {
                    throw ValidationException::withMessages(['idempotency_key' => 'This idempotency key has already been used.']);
                }
                $existingHash = $existing->metadata['invoice_creation']['request_hash']
                    ?? $existing->metadata['user_api']['request_hash']
                    ?? null;
                if ($existingHash !== $requestHash) {
                    throw ValidationException::withMessages(['idempotency_key' => 'This idempotency key was already used with a different Lightning invoice request.']);
                }
                return ['payment' => $existing, 'created' => false];
            }

            $wallet = Wallet::query()->firstOrCreate([
                'user_id' => $lockedUser->getKey(), 'asset' => 'BTC', 'network' => $network,
            ], ['status' => 'active']);
            if ($wallet->status !== 'active') {
                throw ValidationException::withMessages(['amount_sats' => 'Your BTC wallet is not available on this network.']);
            }

            $metadata = array_merge([
                'source' => 'user_wallet_receive',
                'lightning_network' => $network,
                'memo' => $effectiveMemo,
                'invoice_creation' => [
                    'request_hash' => $requestHash,
                    'preimage_encrypted' => Crypt::encryptString(bin2hex($preimage)),
                    'expiry_seconds' => 3600,
                    'claimed_at' => now()->toIso8601String(),
                ],
                'user_api' => [
                    'request_hash' => $requestHash,
                    'invoice_creation_pending' => true,
                ],
            ], $sourceMetadata);

            $payment = LightningPayment::query()->create([
                'user_id' => $lockedUser->getKey(),
                'wallet_id' => $wallet->getKey(),
                'reference' => 'LN-IN-'.Str::upper(Str::random(18)),
                'idempotency_key' => $idempotencyKey,
                'network' => $network,
                'direction' => LightningPayment::DIRECTION_INCOMING,
                'payment_hash' => $paymentHash,
                'payment_request' => 'pending://afrik-lightning-invoice/'.$idempotencyKey,
                'amount_sats' => $amountSats,
                'amount_msat' => $amountSats * 1000,
                'fee_limit_sats' => 0,
                'fee_sats' => 0,
                'total_debit_sats' => 0,
                'status' => LightningPayment::STATUS_CREATING,
                'expires_at' => now()->addSeconds(3600),
                'metadata' => $metadata,
            ]);

            return ['payment' => $payment, 'created' => true];
        }, 3);

        /** @var LightningPayment $payment */
        $payment = $claim['payment'];
        if (! $claim['created']) {
            return $payment;
        }

        try {
            $invoice = $this->lnd->createInvoiceWithPreimage($amountSats, $effectiveMemo, 3600, $preimage);
            return $this->completeIncomingInvoiceClaim($payment, $invoice, false);
        } catch (Throwable $exception) {
            $latest = $payment->fresh();
            // Once the invoice request is persisted, failures in later logging or
            // settlement work must not downgrade it to an unresolvable claim.
            if (! str_starts_with((string) $latest->payment_request, 'pending://')) {
                report($exception);
                return $latest;
            }

            $metadata = (array) $latest->metadata;
            $userApi = (array) ($metadata['user_api'] ?? []);
            unset($userApi['invoice_creation_pending']);
            $userApi['invoice_creation_unknown'] = true;
            $metadata['user_api'] = $userApi;
            $payment->forceFill([
                'status' => LightningPayment::STATUS_UNKNOWN,
                'failure_reason' => 'The LND invoice creation result is uncertain. The original invoice identity is retained for safe reconciliation.',
                'metadata' => $metadata,
            ])->save();

            $this->activityLogger->log('lightning.wallet.invoice_creation_unknown', $user,
                'The LND invoice creation result is uncertain and requires reconciliation.', [
                    'reference' => $payment->reference,
                    'payment_hash' => $payment->payment_hash,
                    'network' => $network,
                    'exception_class' => $exception::class,
                ]);
            report($exception);
            return $payment->fresh();
        }
    }

    /** Finalize a locally claimed invoice after verifying LND's returned identity. */
    private function completeIncomingInvoiceClaim(
        LightningPayment $payment,
        array $invoice,
        bool $recovered
    ): LightningPayment {
        $paymentRequest = (string) ($invoice['payment_request'] ?? '');
        $reportedHash = $this->decodeHash((string) ($invoice['r_hash'] ?? ''));
        $expectedPrefix = $this->invoicePrefixForNetwork((string) $payment->network);
        $reportedAmountMsat = isset($invoice['value_msat'])
            ? (int) $invoice['value_msat']
            : (isset($invoice['value']) ? (int) $invoice['value'] * 1000 : null);

        if (
            $paymentRequest === ''
            || $reportedHash === ''
            || ! hash_equals(strtolower((string) $payment->payment_hash), $reportedHash)
            || $expectedPrefix === null
            || ! str_starts_with(strtolower($paymentRequest), $expectedPrefix)
            || ($recovered && $reportedAmountMsat === null)
            || ($reportedAmountMsat !== null && $reportedAmountMsat !== (int) $payment->amount_msat)
        ) {
            throw new RuntimeException('LND invoice identity, network, or amount did not match the durable AFRIK invoice claim.');
        }

        $expirySeconds = max(60, min(7200, (int) ($invoice['expiry'] ?? data_get($payment->metadata, 'invoice_creation.expiry_seconds', 3600))));
        $creationDate = (int) ($invoice['creation_date'] ?? 0);
        $expiresAt = $creationDate > 0
            ? now()->setTimestamp($creationDate)->addSeconds($expirySeconds)
            : $payment->created_at->copy()->addSeconds($expirySeconds);

        $locked = DB::transaction(function () use ($payment, $paymentRequest, $expiresAt, $invoice): LightningPayment {
            $record = LightningPayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if (! str_starts_with((string) $record->payment_request, 'pending://')) {
                if (! hash_equals((string) $record->payment_hash, $this->decodeHash((string) ($invoice['r_hash'] ?? '')))
                    || ! hash_equals((string) $record->payment_request, $paymentRequest)) {
                    throw new RuntimeException('The local Lightning invoice identity changed during reconciliation.');
                }
                return $record->fresh();
            }
            if ($record->ledger_posted_at || $record->status === LightningPayment::STATUS_SUCCEEDED) {
                return $record->fresh();
            }

            $metadata = (array) $record->metadata;
            $creation = (array) ($metadata['invoice_creation'] ?? []);
            unset($creation['preimage_encrypted']);
            $creation['node_invoice_created_at'] = now()->toIso8601String();
            if (isset($invoice['add_index'])) {
                $creation['add_index'] = (string) $invoice['add_index'];
            }
            $metadata['invoice_creation'] = $creation;
            $userApi = (array) ($metadata['user_api'] ?? []);
            unset($userApi['invoice_creation_pending'], $userApi['invoice_creation_unknown']);
            $metadata['user_api'] = $userApi;

            $record->forceFill([
                'payment_request' => $paymentRequest,
                'status' => LightningPayment::STATUS_PENDING,
                'expires_at' => $expiresAt,
                'failure_reason' => null,
                'metadata' => $metadata,
            ])->save();
            return $record->fresh();
        }, 3);

        $this->activityLogger->log(
            $recovered ? 'lightning.wallet.invoice_recovered' : 'lightning.wallet.invoice_created',
            $locked->user,
            $recovered ? 'A previously uncertain Lightning receive invoice was recovered from LND.' : 'A Lightning receive invoice was created.',
            [
                'reference' => $locked->reference,
                'payment_hash' => $locked->payment_hash,
                'amount_sats' => $locked->amount_sats,
                'network' => $locked->network,
            ]
        );

        if (isset($invoice['state'])) {
            return $this->applyIncomingInvoiceUpdate($locked, $invoice);
        }
        return $locked;
    }

    /** Recover invoice claims whose LND create response was lost. */
    private function reconcileIncomingInvoiceClaims(string $network, int $limit): int
    {
        $claims = LightningPayment::query()
            ->where('network', $network)
            ->where('direction', LightningPayment::DIRECTION_INCOMING)
            ->where('status', LightningPayment::STATUS_UNKNOWN)
            ->where('payment_request', 'like', 'pending://%')
            ->whereNotNull('metadata->invoice_creation->preimage_encrypted')
            ->orderBy('id')
            ->limit(max(1, min($limit, 250)))
            ->get();

        $processed = 0;
        foreach ($claims as $claim) {
            try {
                $encrypted = (string) data_get($claim->metadata, 'invoice_creation.preimage_encrypted', '');
                $preimageHex = Crypt::decryptString($encrypted);
                $preimage = hex2bin($preimageHex);
                if ($preimage === false || strlen($preimage) !== 32
                    || ! hash_equals((string) $claim->payment_hash, hash('sha256', $preimage))) {
                    throw new RuntimeException('The encrypted Lightning invoice recovery secret failed integrity verification.');
                }

                $invoiceWasLookedUp = true;
                try {
                    $invoice = $this->lnd->lookupInvoice((string) $claim->payment_hash);
                } catch (LndInvoiceNotFoundException) {
                    try {
                        $invoice = $this->lnd->createInvoiceWithPreimage(
                            (int) $claim->amount_sats,
                            (string) data_get($claim->metadata, 'memo', 'AFRIK Bitcoin wallet deposit'),
                            (int) data_get($claim->metadata, 'invoice_creation.expiry_seconds', 3600),
                            $preimage
                        );
                        $invoiceWasLookedUp = false;
                    } catch (Throwable $creationException) {
                        // The create may itself have succeeded while its response was lost.
                        // A second lookup distinguishes that case without changing identity.
                        try {
                            $invoice = $this->lnd->lookupInvoice((string) $claim->payment_hash);
                            $invoiceWasLookedUp = true;
                        } catch (Throwable) {
                            throw $creationException;
                        }
                    }
                }

                $this->completeIncomingInvoiceClaim($claim, $invoice, $invoiceWasLookedUp);
                $processed++;
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $processed;
    }

    public function prepareOutgoing(
        User $user,
        string $paymentRequest,
        array $sourceMetadata = [],
        ?string $idempotencyKey = null
    ): LightningPayment {
        $this->assertNetworkReady();
        $paymentRequest = trim($paymentRequest);
        $requestHash = hash('sha256', $paymentRequest);

        if ($idempotencyKey !== null) {
            $existing = LightningPayment::query()
                ->where('user_id', $user->getKey())
                ->where('idempotency_key', $idempotencyKey)
                ->first();
            if ($existing) {
                if (($existing->metadata['user_api']['request_hash'] ?? null) !== $requestHash) {
                    throw ValidationException::withMessages(['idempotency_key' => 'This idempotency key was already used with a different Lightning payment request.']);
                }
                return $existing;
            }
        }

        $decoded = $this->lnd->decodePaymentRequest($paymentRequest);
        $hash = strtolower((string) ($decoded['payment_hash'] ?? ''));
        $amountMsatRaw = $decoded['num_msat'] ?? null;
        if ($amountMsatRaw === null) {
            $satoshisRaw = $decoded['num_satoshis'] ?? 0;
            $amountMsatRaw = is_numeric($satoshisRaw) ? ((int) $satoshisRaw * 1000) : 0;
        }
        if (! is_numeric($amountMsatRaw) || (float) $amountMsatRaw > PHP_INT_MAX) {
            throw ValidationException::withMessages(['payment_request' => 'The Lightning invoice amount is invalid or too large.']);
        }
        $amountMsat = (int) $amountMsatRaw;
        $createdAt = (int) ($decoded['timestamp'] ?? 0);
        $expirySeconds = (int) ($decoded['expiry'] ?? 0);

        if (! preg_match('/^[a-f0-9]{64}$/', $hash) || $amountMsat <= 0 || $amountMsat % 1000 !== 0) {
            throw ValidationException::withMessages(['payment_request' => 'Use a valid fixed-amount Lightning invoice denominated in whole satoshis. Amountless and fractional-satoshi invoices are not supported.']);
        }
        if ($createdAt <= 0 || $expirySeconds <= 0 || now()->timestamp >= $createdAt + $expirySeconds) {
            throw ValidationException::withMessages(['payment_request' => 'This Lightning invoice has expired.']);
        }

        $lightningNetwork = (string) config('bitcoin.lightning.network');
        $expectedPrefix = $this->invoicePrefixForNetwork($lightningNetwork);
        if ($expectedPrefix === null || ! str_starts_with(strtolower($paymentRequest), $expectedPrefix)) {
            throw ValidationException::withMessages(['payment_request' => 'This Lightning invoice does not belong to the configured LND network.']);
        }

        $network = $lightningNetwork;
        $amountSats = intdiv($amountMsat, 1000);
        if ($amountSats > (int) config('bitcoin.lightning.max_payment_sats', 100000000)) {
            throw ValidationException::withMessages(['payment_request' => 'The Lightning invoice exceeds AFRIK maximum payment amount.']);
        }
        $feeLimit = max(1, (int) config('bitcoin.lightning.max_payment_fee_sats', 5000));
        if ($amountSats > PHP_INT_MAX - $feeLimit) {
            throw ValidationException::withMessages(['payment_request' => 'The invoice amount is too large.']);
        }

        $payment = DB::transaction(function () use ($user, $paymentRequest, $hash, $amountMsat, $createdAt, $expirySeconds, $network, $amountSats, $feeLimit, $sourceMetadata, $idempotencyKey, $requestHash): LightningPayment {
            $lockedUser = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            if ($idempotencyKey !== null) {
                $existing = LightningPayment::query()->where('idempotency_key', $idempotencyKey)->first();
                if ($existing) {
                    if ((string) $existing->user_id !== (string) $lockedUser->getKey()) {
                        throw ValidationException::withMessages(['idempotency_key' => 'This idempotency key has already been used.']);
                    }
                    if (($existing->metadata['user_api']['request_hash'] ?? null) !== $requestHash) {
                        throw ValidationException::withMessages(['idempotency_key' => 'This idempotency key was already used with a different Lightning payment request.']);
                    }
                    return $existing;
                }
            }

            if (LightningPayment::query()->where('payment_hash', $hash)->exists()) {
                throw ValidationException::withMessages(['payment_request' => 'This Lightning invoice has already been used or submitted.']);
            }

            $wallet = Wallet::query()->firstOrCreate([
                'user_id' => $lockedUser->getKey(), 'asset' => 'BTC', 'network' => $network,
            ], ['status' => 'active']);
            if ($wallet->status !== 'active') {
                throw ValidationException::withMessages(['payment_request' => 'Your BTC wallet is not available on this network.']);
            }

            $metadata = array_merge([
                'source' => 'user_wallet_send',
                'lightning_network' => $network,
            ], $sourceMetadata);
            if ($idempotencyKey !== null) {
                $metadata['user_api'] = ['request_hash' => $requestHash];
            }

            $payment = LightningPayment::query()->create([
                'user_id' => $lockedUser->getKey(),
                'wallet_id' => $wallet->getKey(),
                'reference' => 'LN-OUT-'.Str::upper(Str::random(18)),
                'idempotency_key' => $idempotencyKey,
                'network' => $network,
                'direction' => LightningPayment::DIRECTION_OUTGOING,
                'payment_hash' => $hash,
                'payment_request' => $paymentRequest,
                'amount_sats' => $amountSats,
                'amount_msat' => $amountMsat,
                'fee_limit_sats' => $feeLimit,
                'fee_sats' => 0,
                'total_debit_sats' => 0,
                'status' => LightningPayment::STATUS_PENDING_2FA,
                'expires_at' => now()->setTimestamp($createdAt + $expirySeconds),
                'challenge_expires_at' => now()->addMinutes(5),
                'metadata' => $metadata,
            ]);
            app(\App\Middleware\Compliance\Limits\SharedTransactionLimitService::class)
                ->reserve($lockedUser, 'lightning_send', $payment->reference, $amountSats + $feeLimit, 'SAT');
            return $payment;
        }, 3);

        $this->activityLogger->log('lightning.wallet.payment_review_created', $user,
            'A Lightning payment was prepared for authorization.', [
                'reference' => $payment->reference,
                'payment_hash' => $payment->payment_hash,
                'amount_sats' => $amountSats,
                'fee_limit_sats' => $feeLimit,
                'network' => $network,
            ]);

        return $payment;
    }

    public function authorizeAndSend(User $user, int $paymentId, string $code, Request $request): LightningPayment
    {
        $this->assertNetworkReady();
        $payment = DB::transaction(function () use ($user, $paymentId, $code, $request) {
            $lockedUser = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $record = LightningPayment::query()->where('user_id', $lockedUser->getKey())
                ->whereKey($paymentId)->lockForUpdate()->firstOrFail();

            if ($record->direction === LightningPayment::DIRECTION_OUTGOING) {
                app(\App\Middleware\Compliance\Limits\SharedTransactionLimitService::class)
                    ->reserve($lockedUser, 'lightning_send', $record->reference, (int) $record->amount_sats + (int) $record->fee_limit_sats, 'SAT');
            }

            if ($record->direction !== 'outgoing'
                || $record->network !== (string) config('bitcoin.lightning.network')
                || $record->status !== LightningPayment::STATUS_PENDING_2FA
                || ! $record->challenge_expires_at || $record->challenge_expires_at->isPast()
                || $record->expires_at?->isPast()) {
                throw ValidationException::withMessages(['code' => 'This Lightning payment is no longer awaiting authorization.']);
            }
            if (! $lockedUser->hasTwoFactorEnabled() || ! $lockedUser->two_factor_secret) {
                throw ValidationException::withMessages(['code' => 'Enable Google Authenticator before sending Lightning payments.']);
            }

            $timeStep = $this->twoFactor->verifyCodeAndGetTimeStep($lockedUser->two_factor_secret, trim($code));
            if ($timeStep === null || ($lockedUser->two_factor_last_used_at_step !== null
                && $timeStep <= (int) $lockedUser->two_factor_last_used_at_step)) {
                throw ValidationException::withMessages(['code' => 'The authenticator code is invalid or has already been used.']);
            }

            $account = LedgerAccount::query()->where('user_id', $lockedUser->getKey())
                ->where('wallet_id', $record->wallet_id)->where('network', $record->network)
                ->where('asset', 'BTC')->where('account_type', 'liability')->where('status', 'active')
                ->lockForUpdate()->first();
            if (! $account) {
                throw ValidationException::withMessages(['code' => 'Your BTC ledger account is not ready for Lightning payments.']);
            }

            $posted = $this->userBalance->getPostedBalanceForAccount($account);
            $reserved = (int) BitcoinPayout::query()->where('user_id', $lockedUser->getKey())->where('network', $record->network)->reservingBalance()->sum('total_debit_sats');
            $reserved += (int) BtcMobileMoneyPayout::query()->where('user_id', $lockedUser->getKey())->where('network', $record->network)->reservingBalance()->sum('amount_sats');
            $reserved += (int) LightningPayment::query()->where('user_id', $lockedUser->getKey())->where('network', $record->network)->whereKeyNot($record->id)->reservingBalance()->sum('total_debit_sats');
            $required = (int) $record->amount_sats + (int) $record->fee_limit_sats;
            if ($required > max(0, $posted - $reserved)) {
                throw ValidationException::withMessages(['code' => 'Insufficient available BTC balance for this Lightning payment and its fee limit.']);
            }

            $lockedUser->forceFill(['two_factor_last_used_at_step' => $timeStep])->save();
            $record->forceFill([
                'status' => LightningPayment::STATUS_IN_FLIGHT,
                'authorized_at' => now(),
                'authorized_totp_time_step' => $timeStep,
                'reserved_at' => now(),
                'reservation_released_at' => null,
                'total_debit_sats' => $required,
            ])->save();

            $this->activityLogger->log('lightning.wallet.payment_authorized', $lockedUser,
                'A Lightning payment was authorized and its maximum debit reserved.', [
                    'reference' => $record->reference,
                    'amount_sats' => $record->amount_sats,
                    'fee_limit_sats' => $record->fee_limit_sats,
                    'reserved_sats' => $required,
                    'network' => $record->network,
                ], $request);

            return $record->fresh();
        }, 3);

        try {
            $result = $this->lnd->sendPayment(
                $payment->payment_request,
                (int) $payment->fee_limit_sats,
                (int) config('bitcoin.lightning.payment_timeout_seconds', 60)
            );
            return $this->applyOutgoingUpdate($payment, $result, $user);
        } catch (Throwable $exception) {
            // The request may have reached LND. Never downgrade a confirmed success
            // or a posted ledger journal because another reconciler may have won the race.
            $latest = DB::transaction(function () use ($payment) {
                $record = LightningPayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
                if ($record->status === LightningPayment::STATUS_IN_FLIGHT && ! $record->ledger_posted_at) {
                    $record->forceFill([
                        'status' => LightningPayment::STATUS_UNKNOWN,
                        'failure_reason' => 'Payment result is being reconciled with the Lightning node.',
                    ])->save();
                }
                return $record->fresh();
            }, 3);

            if ($latest->ledger_posted_at || in_array($latest->status, [LightningPayment::STATUS_FAILED, LightningPayment::STATUS_EXPIRED], true)) {
                report($exception);
                return $latest;
            }

            $event = $latest->status === LightningPayment::STATUS_SUCCEEDED
                ? 'lightning.wallet.ledger_posting_pending'
                : 'lightning.wallet.payment_result_unknown';
            $description = $latest->status === LightningPayment::STATUS_SUCCEEDED
                ? 'LND confirmed the payment, but its ledger posting remains pending reconciliation.'
                : 'The Lightning payment result is uncertain and remains reserved for reconciliation.';
            $this->activityLogger->log($event, $user, $description, [
                'reference' => $latest->reference,
                'payment_hash' => $latest->payment_hash,
                'exception_class' => get_class($exception),
            ], $request);
            report($exception);
            return $latest;
        }
    }

    /**
     * Refresh one user's incoming invoice against LND.
     * Settlement is always verified and posted through the existing ledger service.
     */
    public function refreshIncomingInvoice(User $user, int $paymentId): LightningPayment
    {
        $payment = LightningPayment::query()
            ->where('user_id', $user->getKey())
            ->where('network', (string) config('bitcoin.lightning.network'))
            ->where('direction', LightningPayment::DIRECTION_INCOMING)
            ->whereKey($paymentId)
            ->firstOrFail();

        if (str_starts_with((string) $payment->payment_request, 'pending://')) {
            return $payment;
        }

        $invoice = $this->lnd->lookupInvoice($payment->payment_hash);

        return $this->applyIncomingInvoiceUpdate($payment, $invoice);
    }

    /**
     * Cancel an incoming invoice at LND. A settled invoice is never cancelled
     * or downgraded, even if settlement races with the cancellation request.
     */
    public function cancelReceiveInvoice(User $user, int $paymentId, Request $request): LightningPayment
    {
        // Cancellation should remain available even if Bitcoin Core is temporarily
        // unavailable. LndRestClient still enforces the enabled flag, loopback host,
        // TLS certificate, and macaroon checks before contacting LND.
        $payment = LightningPayment::query()
            ->where('user_id', $user->getKey())
            ->where('network', (string) config('bitcoin.lightning.network'))
            ->where('direction', LightningPayment::DIRECTION_INCOMING)
            ->whereKey($paymentId)
            ->firstOrFail();

        if (str_starts_with((string) $payment->payment_request, 'pending://')) {
            return $payment;
        }

        $invoice = $this->lnd->lookupInvoice($payment->payment_hash);
        $payment = $this->applyIncomingInvoiceUpdate($payment, $invoice);

        if ($payment->status === LightningPayment::STATUS_SUCCEEDED || $payment->ledger_posted_at) {
            return $payment;
        }

        $state = strtoupper((string) ($invoice['state'] ?? ''));
        if (in_array($state, ['CANCELED', 'EXPIRED'], true)) {
            return $payment;
        }
        if ($state !== 'OPEN') {
            throw ValidationException::withMessages([
                'lightning' => 'This invoice is not open and cannot be cancelled.',
            ]);
        }

        // Record intent before the remote call. If the process is interrupted
        // after LND cancels the invoice, reconciliation can still label it correctly.
        $metadata = (array) $payment->metadata;
        $metadata['cancel_requested_at'] = now()->toIso8601String();
        $metadata['cancelled_by_user_id'] = $user->getKey();
        $payment->forceFill(['metadata' => $metadata])->save();

        try {
            $this->lnd->cancelInvoice($payment->payment_hash);
        } catch (Throwable $exception) {
            // LND rejects cancellation if settlement won the race. Always look up
            // the invoice again before deciding what happened.
            try {
                $invoice = $this->lnd->lookupInvoice($payment->payment_hash);
                $payment = $this->applyIncomingInvoiceUpdate($payment->fresh(), $invoice);

                if (
                    $payment->status === LightningPayment::STATUS_SUCCEEDED
                    || $payment->ledger_posted_at
                    || in_array(strtoupper((string) ($invoice['state'] ?? '')), ['CANCELED', 'EXPIRED'], true)
                ) {
                    return $payment;
                }
            } catch (Throwable $lookupException) {
                report($lookupException);
            }

            $latest = $payment->fresh();
            $metadata = (array) $latest->metadata;
            unset($metadata['cancel_requested_at'], $metadata['cancelled_by_user_id']);
            $latest->forceFill(['metadata' => $metadata])->save();

            report($exception);
            throw ValidationException::withMessages([
                'lightning' => 'LND could not cancel this invoice. Refresh its status and try again.',
            ]);
        }

        $invoice = $this->lnd->lookupInvoice($payment->payment_hash);
        $payment = $this->applyIncomingInvoiceUpdate($payment->fresh(), $invoice);
        $finalState = strtoupper((string) ($invoice['state'] ?? ''));

        if (
            $payment->status === LightningPayment::STATUS_SUCCEEDED
            || $payment->ledger_posted_at
        ) {
            return $payment;
        }

        if (! in_array($finalState, ['CANCELED', 'EXPIRED'], true)) {
            throw ValidationException::withMessages([
                'lightning' => 'LND has not confirmed cancellation yet. Refresh the invoice status before retrying.',
            ]);
        }

        if ($finalState === 'CANCELED') {
            $this->activityLogger->log(
                'lightning.wallet.invoice_cancelled',
                $user,
                'A Lightning receive invoice was cancelled.',
                [
                    'reference' => $payment->reference,
                    'payment_hash' => $payment->payment_hash,
                    'network' => $payment->network,
                ],
                $request
            );
        }

        return $payment->fresh();
    }

    /**
     * Apply an LND invoice state to the local record. The settled branch verifies
     * hash and exact millisatoshi amount before crediting the user ledger.
     */
    private function applyIncomingInvoiceUpdate(
        LightningPayment $payment,
        array $invoice
        ): LightningPayment {
        $state = strtoupper((string) ($invoice['state'] ?? ''));

        if ($state === 'SETTLED') {
            $paidMsat = isset($invoice['amt_paid_msat'])
                ? (int) $invoice['amt_paid_msat']
                : (isset($invoice['amt_paid_sat']) ? (int) $invoice['amt_paid_sat'] * 1000 : 0);
            $invoiceHash = $this->decodeHash((string) ($invoice['r_hash'] ?? ''));
            $invoiceValueMsat = (int) ($invoice['value_msat'] ?? $payment->amount_msat);

            if (
                $invoiceHash !== strtolower($payment->payment_hash)
                || $invoiceValueMsat !== (int) $payment->amount_msat
                || $paidMsat !== (int) $payment->amount_msat
            ) {
                $locked = DB::transaction(function () use ($payment) {
                    $record = LightningPayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
                    if (! $record->ledger_posted_at && $record->status !== LightningPayment::STATUS_SUCCEEDED) {
                        $record->forceFill([
                            'status' => LightningPayment::STATUS_UNKNOWN,
                            'failure_reason' => 'Settled invoice amount or payment hash did not match the recorded invoice.',
                        ])->save();
                    }
                    return $record->fresh();
                }, 3);

                $this->activityLogger->log(
                    'lightning.wallet.deposit_review_required',
                    $payment->user,
                    'A settled Lightning invoice did not match its recorded payment details and was not credited.',
                    [
                        'reference' => $payment->reference,
                        'payment_hash' => $payment->payment_hash,
                        'expected_amount_msat' => $payment->amount_msat,
                        'reported_amount_msat' => $paidMsat,
                        'reported_payment_hash' => $invoiceHash,
                        'network' => $payment->network,
                    ]
                );

                return $locked;
            }

            $settleDate = (int) ($invoice['settle_date'] ?? 0);
            $settledAt = $settleDate > 0 ? now()->setTimestamp($settleDate) : now();

            $locked = DB::transaction(function () use ($payment, $settledAt) {
                $record = LightningPayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();

                if (! $record->ledger_posted_at) {
                    $record->forceFill([
                        'status' => LightningPayment::STATUS_SUCCEEDED,
                        'settled_at' => $record->settled_at ?? $settledAt,
                        'failure_reason' => null,
                    ])->save();
                }

                return $record->fresh();
            }, 3);

            if (! $locked->ledger_posted_at) {
                $posted = $this->ledger->creditLightningWalletReceive($locked);
                if ($posted) {
                    $this->activityLogger->log(
                        'lightning.wallet.deposit_settled',
                        $locked->user,
                        'A Lightning receive invoice settled and was credited to the BTC ledger.',
                        [
                            'reference' => $locked->reference,
                            'payment_hash' => $locked->payment_hash,
                            'amount_sats' => $locked->amount_sats,
                            'network' => $locked->network,
                        ]
                    );
                }
            }

            return $locked->fresh();
        }

        if (in_array($state, ['CANCELED', 'EXPIRED'], true)) {
            return DB::transaction(function () use ($payment, $state) {
                $record = LightningPayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();

                // Never replace a successful/posted deposit with a cancellation.
                if ($record->status === LightningPayment::STATUS_SUCCEEDED || $record->ledger_posted_at) {
                    return $record->fresh();
                }

                $metadata = (array) $record->metadata;
                $wasUserCancelled = $state === 'CANCELED'
                    && ! empty($metadata['cancel_requested_at']);

                $record->forceFill([
                    'status' => $wasUserCancelled
                        ? LightningPayment::STATUS_CANCELLED
                        : LightningPayment::STATUS_EXPIRED,
                    'failure_reason' => null,
                    'metadata' => $wasUserCancelled
                        ? array_merge($metadata, ['cancelled_at' => now()->toIso8601String()])
                        : $metadata,
                ])->save();

                return $record->fresh();
            }, 3);
        }

        // LND can continue reporting OPEN after the locally recorded
        // invoice expiry time has passed. Enforce local expiry as a fallback.
        if (
                $state === 'OPEN'
                && $payment->expires_at !== null
                && $payment->expires_at->lte(now())
            ) {
                $expiryResult = DB::transaction(function () use ($payment) {
                    $record = LightningPayment::query()
                        ->whereKey($payment->id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    // Never expire a settled or already credited deposit.
                    if (
                        $record->status === LightningPayment::STATUS_SUCCEEDED
                        || $record->ledger_posted_at
                        || $record->status === LightningPayment::STATUS_CANCELLED
                    ) {
                        return [
                            'payment' => $record->fresh(),
                            'changed' => false,
                        ];
                    }

                    // Recheck expiry using the latest locked database record.
                    if (
                        $record->expires_at === null
                        || $record->expires_at->gt(now())
                    ) {
                        return [
                            'payment' => $record->fresh(),
                            'changed' => false,
                        ];
                    }

                    if ($record->status === LightningPayment::STATUS_EXPIRED) {
                        return [
                            'payment' => $record->fresh(),
                            'changed' => false,
                        ];
                    }

                    $record->forceFill([
                        'status' => LightningPayment::STATUS_EXPIRED,
                        'failure_reason' => 'Lightning invoice expired before payment was settled.',
                    ])->save();

                    return [
                        'payment' => $record->fresh(),
                        'changed' => true,
                    ];
                }, 3);

                // Log the expiry only once, when the status actually changes.
                if ($expiryResult['changed']) {
                    $this->activityLogger->log(
                        'lightning.wallet.deposit_expired',
                        $expiryResult['payment']->user,
                        'A Lightning receive invoice expired without being settled.',
                        [
                            'reference' => $expiryResult['payment']->reference,
                            'payment_hash' => $expiryResult['payment']->payment_hash,
                            'amount_sats' => $expiryResult['payment']->amount_sats,
                            'network' => $expiryResult['payment']->network,
                            'expires_at' => $expiryResult['payment']->expires_at,
                        ]
                    );
                }

                return $expiryResult['payment'];
            }

        return $payment->fresh();
    }

    /** Refresh one outgoing Lightning payment directly from LND. */
    public function refreshOutgoingPayment(User $user, int $paymentId): LightningPayment
    {
        $this->assertNetworkReady();
        $payment = LightningPayment::query()
            ->where('user_id', $user->getKey())
            ->where('network', (string) config('bitcoin.lightning.network'))
            ->where('direction', LightningPayment::DIRECTION_OUTGOING)
            ->whereKey($paymentId)
            ->firstOrFail();

        if (! in_array($payment->status, [
            LightningPayment::STATUS_IN_FLIGHT,
            LightningPayment::STATUS_UNKNOWN,
            LightningPayment::STATUS_SUCCEEDED,
        ], true)) {
            return $payment;
        }

        $result = $this->lnd->trackPayment($payment->payment_hash);
        return $this->applyOutgoingUpdate($payment, $result, $user);
    }

    public function reconcile(int $limit = 50): int
    {
        if (! config('bitcoin.lightning.enabled')) {
            return 0;
        }
        $this->assertNetworkReady();
        $network = (string) config('bitcoin.lightning.network');
        $staleInvoiceClaims = LightningPayment::query()
            ->where('network', $network)
            ->where('direction', LightningPayment::DIRECTION_INCOMING)
            ->where('status', LightningPayment::STATUS_CREATING)
            ->where('payment_request', 'like', 'pending://%')
            ->where('created_at', '<=', now()->subMinutes(5))
            ->update([
                'status' => LightningPayment::STATUS_UNKNOWN,
                'failure_reason' => 'Invoice creation was interrupted before the LND result was recorded. Do not retry with a new idempotency key.',
                'updated_at' => now(),
            ]);

        // Expiration must use the same user -> payment lock order as TOTP
        // authorization. A bulk UPDATE here could otherwise wait for an
        // authorization transaction and then overwrite its newly in-flight
        // state with EXPIRED after the external LND send has started.
        $processed = $staleInvoiceClaims + $this->expirePendingOutgoingAuthorizations($network, $limit);
        $processed += $this->reconcileIncomingInvoiceClaims($network, $limit);

        $incoming = LightningPayment::query()->where('network', $network)
            ->where('direction', LightningPayment::DIRECTION_INCOMING)
            ->whereIn('status', [
                LightningPayment::STATUS_PENDING,
                LightningPayment::STATUS_SUCCEEDED,
                LightningPayment::STATUS_EXPIRED,
                LightningPayment::STATUS_CANCELLED,
            ])
            ->where('payment_request', 'not like', 'pending://%')
            ->whereNull('ledger_posted_at')->orderBy('id')->limit(max(1, min($limit, 250)))->get();

        foreach ($incoming as $payment) {
            try {
                $invoice = $this->lnd->lookupInvoice($payment->payment_hash);
                $beforeStatus = $payment->status;
                $beforePostedAt = $payment->ledger_posted_at;
                $updated = $this->applyIncomingInvoiceUpdate($payment, $invoice);

                if ($updated->status !== $beforeStatus || $updated->ledger_posted_at !== $beforePostedAt) {
                    $processed++;
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        $outgoing = LightningPayment::query()->where('network', $network)
            ->where('direction', 'outgoing')
            ->whereIn('status', [LightningPayment::STATUS_IN_FLIGHT, LightningPayment::STATUS_UNKNOWN, LightningPayment::STATUS_SUCCEEDED])
            ->whereNull('ledger_posted_at')->orderBy('id')->limit(max(1, min($limit, 250)))->get();
        foreach ($outgoing as $payment) {
            try {
                $result = $this->lnd->trackPayment($payment->payment_hash);
                $this->applyOutgoingUpdate($payment, $result, $payment->user);
                $processed++;
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $processed;
    }

    /**
     * Expire unapproved outgoing payments without racing TOTP authorization.
     * The lock order intentionally matches authorizeAndSend(): user first,
     * then the user's Lightning payment.
     */
    private function expirePendingOutgoingAuthorizations(string $network, int $limit): int
    {
        $candidates = LightningPayment::query()
            ->where('network', $network)
            ->where('direction', LightningPayment::DIRECTION_OUTGOING)
            ->where('status', LightningPayment::STATUS_PENDING_2FA)
            ->where(function ($query) {
                $query->where('challenge_expires_at', '<=', now())
                    ->orWhere('expires_at', '<=', now());
            })
            ->orderBy('id')
            ->limit(max(1, min($limit, 250)))
            ->get(['id', 'user_id']);

        $expired = 0;

        foreach ($candidates as $candidate) {
            $didExpire = DB::transaction(function () use ($candidate, $network): bool {
                $lockedUser = User::query()
                    ->whereKey($candidate->user_id)
                    ->lockForUpdate()
                    ->first();

                if (! $lockedUser) {
                    return false;
                }

                $record = LightningPayment::query()
                    ->where('user_id', $lockedUser->getKey())
                    ->whereKey($candidate->getKey())
                    ->lockForUpdate()
                    ->first();

                if (! $record
                    || $record->network !== $network
                    || $record->direction !== LightningPayment::DIRECTION_OUTGOING
                    || $record->status !== LightningPayment::STATUS_PENDING_2FA
                    || ((! $record->challenge_expires_at || $record->challenge_expires_at->isFuture())
                        && (! $record->expires_at || $record->expires_at->isFuture()))) {
                    return false;
                }

                $record->forceFill([
                    'status' => LightningPayment::STATUS_EXPIRED,
                    'failure_reason' => 'The authorization challenge or Lightning invoice expired before authorization.',
                ])->save();

                return true;
            }, 3);

            if ($didExpire) {
                $expiredRecord = LightningPayment::query()->find($candidate->getKey());
                if ($expiredRecord) {
                    app(\App\Middleware\Compliance\Limits\SharedTransactionLimitService::class)
                        ->release('lightning_send', $expiredRecord->reference, 'Authorization or invoice expired before the Lightning payment was sent.');
                }
                $expired++;
            }
        }

        return $expired;
    }

    private function applyOutgoingUpdate(LightningPayment $payment, array $result, ?User $user): LightningPayment
    {
        $state = strtoupper((string) ($result['status'] ?? ''));
        $lockedPayment = DB::transaction(function () use ($payment, $result, $state) {
            $record = LightningPayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();

            // Terminal states must never be overwritten by a stale in-flight update.
            if (in_array($record->status, [LightningPayment::STATUS_FAILED, LightningPayment::STATUS_EXPIRED], true)) {
                return $record;
            }

            $reportedHash = strtolower((string) ($result['payment_hash'] ?? ''));
            if ($reportedHash === '' || $reportedHash !== strtolower($record->payment_hash)) {
                if ($record->status !== LightningPayment::STATUS_SUCCEEDED) {
                    $record->forceFill([
                        'status' => LightningPayment::STATUS_UNKNOWN,
                        'failure_reason' => 'LND returned a payment hash that does not match the authorized invoice.',
                    ])->save();
                }
                return $record->fresh();
            }

            if ($record->status === LightningPayment::STATUS_SUCCEEDED) {
                return $record;
            }

            if ($state === 'SUCCEEDED') {
                if (! array_key_exists('value_sat', $result) || ! array_key_exists('fee_sat', $result)) {
                    $record->forceFill([
                        'status' => LightningPayment::STATUS_UNKNOWN,
                        'failure_reason' => 'LND omitted the settled amount or actual fee. Manual reconciliation is required.',
                    ])->save();
                    return $record->fresh();
                }

                $paidSats = (int) $result['value_sat'];
                $feeSats = (int) $result['fee_sat'];
                if ($paidSats !== (int) $record->amount_sats || $feeSats < 0
                    || $feeSats > (int) $record->fee_limit_sats
                    || $paidSats > PHP_INT_MAX - $feeSats) {
                    $record->forceFill([
                        'status' => LightningPayment::STATUS_UNKNOWN,
                        'failure_reason' => 'LND reported a successful payment with values outside the authorized limits. Manual reconciliation is required.',
                    ])->save();
                    return $record->fresh();
                }

                $record->forceFill([
                    'status' => LightningPayment::STATUS_SUCCEEDED,
                    'fee_sats' => $feeSats,
                    'total_debit_sats' => $paidSats + $feeSats,
                    'settled_at' => now(),
                    'failure_reason' => null,
                ])->save();
                return $record->fresh();
            }

            if ($state === 'FAILED') {
                $record->forceFill([
                    'status' => LightningPayment::STATUS_FAILED,
                    'reservation_released_at' => now(),
                    'failure_reason' => 'LND reported that the Lightning payment failed.',
                ])->save();
                $failed = $record->fresh();
                $this->developerWebhooks?->dispatchLightningPaymentFailed($failed);
                return $failed;
            }

            if ($state === 'IN_FLIGHT' || $state === '') {
                $record->forceFill(['status' => LightningPayment::STATUS_IN_FLIGHT])->save();
            }

            return $record->fresh();
        }, 3);

        // A process may have stopped after LND confirmed success but before the ledger
        // journal was posted. Successful records remain reserved until this succeeds.
        if ($lockedPayment->status === LightningPayment::STATUS_SUCCEEDED && ! $lockedPayment->ledger_posted_at) {
            // If posting fails, keep status=succeeded and ledger_posted_at=null.
            // reservingBalance() retains the reservation, and the reconciler retries
            // only the ledger step after checking LND again.
            $posted = $this->ledger->debitLightningWalletPayment($lockedPayment);
            if ($posted) {
                app(\App\Middleware\Compliance\Limits\SharedTransactionLimitService::class)
                    ->consume('lightning_send', $lockedPayment->reference);
                $this->activityLogger->log('lightning.wallet.payment_settled', $user,
                    'An outgoing Lightning payment settled and was posted to the BTC ledger.', [
                        'reference' => $lockedPayment->reference,
                        'payment_hash' => $lockedPayment->payment_hash,
                        'amount_sats' => $lockedPayment->amount_sats,
                        'fee_sats' => $lockedPayment->fee_sats,
                        'network' => $lockedPayment->network,
                    ]);
            }
        } elseif ($lockedPayment->status === LightningPayment::STATUS_FAILED) {
            app(\App\Middleware\Compliance\Limits\SharedTransactionLimitService::class)
                ->release('lightning_send', $lockedPayment->reference, 'LND confirmed the outgoing payment failed.');
            $this->activityLogger->log('lightning.wallet.payment_failed', $user,
                'An outgoing Lightning payment failed and its reservation was released.', [
                    'reference' => $lockedPayment->reference,
                    'payment_hash' => $lockedPayment->payment_hash,
                    'network' => $lockedPayment->network,
                ]);
        }

        return $lockedPayment->fresh();
    }



private function assertNetworkReady(): void
{
    if (! config('bitcoin.lightning.enabled')) {
        throw ValidationException::withMessages([
            'lightning' => 'Lightning payments are currently disabled.',
        ]);
    }

    $bitcoinNetwork = (string) config('bitcoin.network');
    $configuredLndNetwork = (string) config('bitcoin.lightning.network');

    if ($bitcoinNetwork === '' || $configuredLndNetwork === '') {
        throw ValidationException::withMessages([
            'lightning' => 'Bitcoin Core and LND network configurations must both be set.',
        ]);
    }

    // Bitcoin Core and LND are validated independently.
    // "main" is Bitcoin Core's canonical chain name.
    $expectedBitcoinCoreChain = match ($bitcoinNetwork) {
        'main', 'mainnet' => 'main',
        'testnet3' => 'test',
        'testnet4' => 'testnet4',
        'regtest' => 'regtest',
        default => null,
    };

    if ($expectedBitcoinCoreChain === null || ! config('bitcoin.enabled')) {
        throw ValidationException::withMessages([
            'lightning' => 'Bitcoin Core RPC must be enabled and AFRIK must use a supported network before Lightning operations can start.',
        ]);
    }

    $bitcoinInfo = $this->bitcoinRpc->getBlockchainInfo();

    if (
        (string) ($bitcoinInfo['chain'] ?? '') !== $expectedBitcoinCoreChain
        || (bool) ($bitcoinInfo['initialblockdownload'] ?? true)
    ) {
        throw ValidationException::withMessages([
            'lightning' => 'The connected Bitcoin Core node is not fully synchronized on AFRIK configured network. No Lightning operation was started.',
        ]);
    }

    $info = $this->lnd->getInfo();

    $actualNetwork = (string) ($info['chains'][0]['network'] ?? '');

    if (
        $actualNetwork !== $configuredLndNetwork
        || ! (bool) ($info['synced_to_chain'] ?? false)
    ) {
        throw ValidationException::withMessages([
            'lightning' => 'The connected LND node is not fully synchronized on its configured Lightning network. No Lightning operation was started.',
        ]);
    }
}



    private function invoicePrefixForNetwork(string $network): ?string
    {
        return match ($network) {
            'mainnet' => 'lnbc',
            'testnet', 'testnet3', 'testnet4' => 'lntb',
            'regtest' => 'lnbcrt',
            default => null,
        };
    }

    private function decodeHash(string $encoded): string
    {
        if (preg_match('/^[a-f0-9]{64}$/i', $encoded)) {
            return strtolower($encoded);
        }
        $base64 = strtr($encoded, '-_', '+/');
        $base64 .= str_repeat('=', (4 - strlen($base64) % 4) % 4);
        $decoded = base64_decode($base64, true);
        return is_string($decoded) && strlen($decoded) === 32 ? bin2hex($decoded) : '';
    }
}
