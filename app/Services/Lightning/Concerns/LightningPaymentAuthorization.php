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
}
