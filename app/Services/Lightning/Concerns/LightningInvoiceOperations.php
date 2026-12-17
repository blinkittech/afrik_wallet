<?php

namespace App\Services\Lightning\Concerns;

use App\Services\Lightning\LndInvoiceNotFoundException;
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

trait LightningInvoiceOperations
{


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
