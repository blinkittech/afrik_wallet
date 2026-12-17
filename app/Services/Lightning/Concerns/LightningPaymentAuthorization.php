<?php

namespace App\Services\Lightning\Concerns;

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

trait LightningPaymentAuthorization
{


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
        $satoshisRaw = $decoded['num_satoshis'] ?? null;
        if (! $this->isValidLightningUnsignedInteger($satoshisRaw)
            || (int) $satoshisRaw > intdiv(PHP_INT_MAX, 1000)) {
            throw ValidationException::withMessages(['payment_request' => 'The Lightning invoice amount is invalid or too large.']);
        }
        $amountMsat = (int) $satoshisRaw * 1000;
    } else {
        if (! $this->isValidLightningUnsignedInteger($amountMsatRaw)) {
            throw ValidationException::withMessages(['payment_request' => 'The Lightning invoice amount is invalid or too large.']);
        }
        $amountMsat = (int) $amountMsatRaw;
    }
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

    // Estimate before creating a local payment or reserving allowance. This is
    // a lower-bound route estimate, not a guarantee of the final routing fee.
    $feeEstimate = $this->lnd->estimatePaymentFee(
        $paymentRequest,
        max(1, min(60, (int) config('bitcoin.lightning.payment_fee_estimate_timeout_seconds', 15)))
    );
    $estimatedFeeMsatRaw = $feeEstimate['routing_fee_msat'] ?? null;
    $failureReason = strtoupper((string) ($feeEstimate['failure_reason'] ?? ''));
    if (! $this->isValidLightningUnsignedInteger($estimatedFeeMsatRaw)
        || ! in_array($failureReason, ['', '0', 'FAILURE_REASON_NONE'], true)) {
        throw ValidationException::withMessages(['payment_request' => 'AFRIK could not obtain a valid Lightning route fee estimate for this invoice.']);
    }
    $estimatedFeeMsat = (int) $estimatedFeeMsatRaw;
    $estimatedFeeSats = intdiv($estimatedFeeMsat, 1000) + (($estimatedFeeMsat % 1000) > 0 ? 1 : 0);
    if ($estimatedFeeSats > $feeLimit) {
        throw ValidationException::withMessages(['payment_request' => 'The estimated Lightning routing fee exceeds AFRIK maximum permitted fee.']);
    }

    $payment = DB::transaction(function () use ($user, $paymentRequest, $hash, $amountMsat, $createdAt, $expirySeconds, $network, $amountSats, $feeLimit, $estimatedFeeMsat, $estimatedFeeSats, $feeEstimate, $sourceMetadata, $idempotencyKey, $requestHash): LightningPayment {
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
        $metadata['fee_estimate'] = [
            'source' => 'lnd_estimate_route_fee',
            'estimated_fee_msat' => $estimatedFeeMsat,
            'estimated_fee_sats' => $estimatedFeeSats,
            'time_lock_delay' => isset($feeEstimate['time_lock_delay']) && $this->isValidLightningUnsignedInteger($feeEstimate['time_lock_delay'])
                ? (int) $feeEstimate['time_lock_delay']
                : null,
            'estimated_at' => now()->toIso8601String(),
        ];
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
        $risk = app(\App\Middleware\Compliance\Risk\PayoutRiskAssessmentService::class)
            ->assessBitcoinOutgoing($lockedUser, $payment, 'lightning_send');
        if (($risk['status'] ?? null) === 'pending_review') {
            $payment->forceFill(['status' => LightningPayment::STATUS_COMPLIANCE_REVIEW])->save();
        }
        return $payment->fresh();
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

private function isValidLightningUnsignedInteger(mixed $value): bool
{
    if (is_int($value)) {
        return $value >= 0;
    }
    if (! is_string($value) || ! preg_match('/^(0|[1-9][0-9]*)$/', $value)) {
        return false;
    }

    $maximum = (string) PHP_INT_MAX;
    return strlen($value) < strlen($maximum)
        || (strlen($value) === strlen($maximum) && strcmp($value, $maximum) <= 0);
}
}
