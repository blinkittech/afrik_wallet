<?php

namespace App\Services\Developer;

use App\Jobs\DeliverDeveloperWebhookJob;
use App\Models\BitcoinPayout;
use App\Models\BitcoinTransaction;
use App\Models\DeveloperAccount;
use App\Models\DeveloperApiKey;
use App\Models\DeveloperPaymentRequest;
use App\Models\BitcoinCollectionSession;
use App\Models\DeveloperMobileMoneyApiRequest;
use App\Models\DeveloperWebhookDelivery;
use App\Models\LightningPayment;
use App\Models\PayoutTransaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DeveloperWebhookEventDispatcher
{
    public function dispatchBitcoinDepositConfirmed(
        BitcoinTransaction $deposit,
        User $user
    ): int {
        if ($deposit->credited_at === null) {
            return 0;
        }

        $environment = $this->environmentForNetwork(
            (string) $deposit->network
        );

        if ($environment === null) {
            return 0;
        }

        $account = DeveloperAccount::query()
            ->where('user_id', $user->getKey())
            ->where('status', DeveloperAccount::STATUS_ACTIVE)
            ->first();

        if (! $account) {
            return 0;
        }

        $appId = $deposit->walletAddress?->developer_app_id;
        $webhooks = $account->webhooks()
            ->where('developer_app_id', $appId)
            ->when($appId !== null, fn ($q) => $q->whereHas('app', fn ($app) => $app->where('status', 'active')))
            ->where('is_active', true)
            ->where('network', $environment)
            ->whereJsonContains('events', 'wallet.deposit.confirmed')
            ->get();

        $dispatched = 0;

        foreach ($webhooks as $webhook) {
            $eventId = (string) Str::uuid();
            $createdAt = now();

            $payload = [
                'id' => $eventId,
                'type' => 'wallet.deposit.confirmed',
                'created_at' => $createdAt->toIso8601String(),
                'livemode' => $environment === 'main',
                'data' => [
                    'object' => [
                        'id' => (string) $deposit->id,
                        'txid' => $deposit->txid,
                        'vout' => (int) $deposit->vout,
                        'amount_sats' => (int) $deposit->amount_sats,
                        'network' => $deposit->network,
                        'confirmations' => (int) $deposit->confirmations,
                        'credited_at' => $deposit->credited_at->toIso8601String(),
                    ],
                ],
            ];

            $sourceEventKey = sprintf('bitcoin-deposit:%s:%s:wallet.deposit.confirmed', $deposit->txid, $deposit->vout);
            $inserted = DB::table('developer_webhook_deliveries')->insertOrIgnore([
                'webhook_id' => $webhook->id,
                'event_id' => $eventId,
                'event_type' => 'wallet.deposit.confirmed',
                'network' => $environment,
                'webhook_url' => $webhook->url,
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'source_event_key' => $sourceEventKey,
                'status' => DeveloperWebhookDelivery::STATUS_PENDING,
                'attempts' => 0,
                'max_attempts' => 5,
                'queued_at' => $createdAt,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);
            if ($inserted !== 1) continue;
            $delivery = DeveloperWebhookDelivery::query()->where('webhook_id', $webhook->id)->where('source_event_key', $sourceEventKey)->first();
            if (! $delivery) continue;
            DeliverDeveloperWebhookJob::dispatch($delivery->id)->afterCommit();
            $dispatched++;
        }

        return $dispatched;
    }

    public function dispatchPaymentReceived(
        DeveloperPaymentRequest $paymentRequest,
        int $creditedAmountSats
    ): int {
        if (
            $paymentRequest->payment_received_at === null
            || $creditedAmountSats < (int) $paymentRequest->amount_sats
        ) {
            return 0;
        }

        $environment = $this->environmentForNetwork(
            (string) $paymentRequest->network
        );

        if ($environment === null) {
            return 0;
        }

        $account = DeveloperAccount::query()
            ->whereKey($paymentRequest->developer_account_id)
            ->where('user_id', $paymentRequest->user_id)
            ->where('status', DeveloperAccount::STATUS_ACTIVE)
            ->first();

        if (! $account) {
            return 0;
        }

        $webhooks = $account->webhooks()
            ->where('developer_app_id', $paymentRequest->developer_app_id)
            ->when($paymentRequest->developer_app_id !== null, fn ($q) => $q->whereHas('app', fn ($app) => $app->where('status', 'active')))
            ->where('is_active', true)
            ->where('network', $environment)
            ->whereJsonContains('events', 'payment.received')
            ->get();

        $paidAfterExpiry = $paymentRequest->first_payment_detected_at !== null
            && $paymentRequest->expires_at !== null
            && $paymentRequest->first_payment_detected_at->greaterThan(
                $paymentRequest->expires_at
            );

        $dispatched = 0;

        foreach ($webhooks as $webhook) {
            $eventId = (string) Str::uuid();
            $createdAt = now();

            $payload = [
                'id' => $eventId,
                'type' => 'payment.received',
                'created_at' => $createdAt->toIso8601String(),
                'livemode' => $environment === 'main',
                'data' => [
                    'object' => [
                        'id' => $paymentRequest->uuid,
                        'reference' => $paymentRequest->reference,
                        'description' => $paymentRequest->description,
                        'network' => $paymentRequest->network,
                        'address' => $paymentRequest->walletAddress?->address,
                        'expected_amount_sats' => (int) $paymentRequest->amount_sats,
                        'received_amount_sats' => $creditedAmountSats,
                        'status' => $paymentRequest->status,
                        'paid_after_expiry' => $paidAfterExpiry,
                        'expires_at' => $paymentRequest->expires_at?->toIso8601String(),
                        'completed_at' => $paymentRequest->completed_at?->toIso8601String(),
                        'payment_received_at' => $paymentRequest->payment_received_at->toIso8601String(),
                    ],
                ],
            ];

            $sourceEventKey = sprintf('payment-request:%s:payment.received', $paymentRequest->uuid);
            $inserted = DB::table('developer_webhook_deliveries')->insertOrIgnore([
                'webhook_id' => $webhook->id,
                'event_id' => $eventId,
                'event_type' => 'payment.received',
                'network' => $environment,
                'webhook_url' => $webhook->url,
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'source_event_key' => $sourceEventKey,
                'status' => DeveloperWebhookDelivery::STATUS_PENDING,
                'attempts' => 0,
                'max_attempts' => 5,
                'queued_at' => $createdAt,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);
            if ($inserted !== 1) continue;
            $delivery = DeveloperWebhookDelivery::query()->where('webhook_id', $webhook->id)->where('source_event_key', $sourceEventKey)->first();
            if (! $delivery) continue;
            DeliverDeveloperWebhookJob::dispatch($delivery->id)->afterCommit();
            $dispatched++;
        }

        return $dispatched;
    }

    /**
     * Dispatch the existing payment.received event for a completed WooCommerce
     * collection session. Personal collections do not have developer webhooks.
     */
    public function dispatchCollectionReceived(
        BitcoinCollectionSession $session,
        int $creditedAmountSats
    ): int {
        if ($session->source !== 'woocommerce' || $session->developer_app_id === null
            || $creditedAmountSats < (int) $session->total_amount_sats) {
            return 0;
        }

        $environment = $this->environmentForNetwork((string) $session->network);
        if ($environment === null) {
            return 0;
        }

        $account = DeveloperAccount::query()
            ->where('user_id', $session->owner_user_id)
            ->where('status', DeveloperAccount::STATUS_ACTIVE)
            ->first();
        if (! $account) {
            return 0;
        }

        $webhooks = $account->webhooks()
            ->where('developer_app_id', $session->developer_app_id)
            ->whereHas('app', fn ($query) => $query->where('status', 'active'))
            ->where('is_active', true)
            ->where('network', $environment)
            ->whereJsonContains('events', 'payment.received')
            ->get();

        $paidAfterExpiry = $session->first_payment_detected_at !== null
            && $session->expires_at !== null
            && $session->first_payment_detected_at->greaterThan($session->expires_at);
        $dispatched = 0;

        foreach ($webhooks as $webhook) {
            $eventId = (string) Str::uuid();
            $createdAt = now();
            $payload = [
                'id' => $eventId,
                'type' => 'payment.received',
                'created_at' => $createdAt->toIso8601String(),
                'livemode' => $environment === 'main',
                'data' => [
                    'object' => [
                        'id' => $session->uuid,
                        'reference' => $session->reference,
                        'description' => $session->description,
                        'network' => $session->network,
                        'address' => $session->walletAddress?->address,
                        'source' => $session->source,
                        'currency' => $session->currency,
                        'requested_amount_minor' => (int) $session->requested_amount_minor,
                        'fee_amount_minor' => (int) $session->fee_amount_minor,
                        'total_amount_minor' => (int) $session->total_amount_minor,
                        'requested_amount_sats' => (int) $session->requested_amount_sats,
                        'fee_amount_sats' => (int) $session->fee_amount_sats,
                        'expected_amount_sats' => (int) $session->total_amount_sats,
                        'received_amount_sats' => $creditedAmountSats,
                        'fee_rate_bps' => (int) $session->fee_rate_bps,
                        'fee_settled_at' => $session->fee_settled_at?->toIso8601String(),
                        'status' => $session->status,
                        'paid_after_expiry' => $paidAfterExpiry,
                        'expires_at' => $session->expires_at?->toIso8601String(),
                        'completed_at' => $session->completed_at?->toIso8601String(),
                        'payment_received_at' => $session->completed_at?->toIso8601String(),
                    ],
                ],
            ];

            $sourceEventKey = 'bitcoin-collection-session:' . $session->uuid . ':payment.received';
            $inserted = DB::table('developer_webhook_deliveries')->insertOrIgnore([
                'webhook_id' => $webhook->id,
                'event_id' => $eventId,
                'event_type' => 'payment.received',
                'network' => $environment,
                'webhook_url' => $webhook->url,
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'source_event_key' => $sourceEventKey,
                'status' => DeveloperWebhookDelivery::STATUS_PENDING,
                'attempts' => 0,
                'max_attempts' => 5,
                'queued_at' => $createdAt,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);
            if ($inserted !== 1) {
                continue;
            }
            $delivery = DeveloperWebhookDelivery::query()
                ->where('webhook_id', $webhook->id)
                ->where('source_event_key', $sourceEventKey)
                ->first();
            if (! $delivery) {
                continue;
            }
            DeliverDeveloperWebhookJob::dispatch($delivery->id)->afterCommit();
            $dispatched++;
        }

        return $dispatched;
    }

    /**
     * Dispatch when a Developer API Bitcoin payout is authorized.
     */
    public function dispatchBitcoinPayoutAuthorized(
        BitcoinPayout $payout
    ): int {
        if ($payout->status !== BitcoinPayout::STATUS_AUTHORIZED) {
            return 0;
        }

        return $this->dispatchPayoutEvent(
            $payout,
            'payout.authorized'
        );
    }

    /**
     * Dispatch when a Developer API Bitcoin payout is broadcast.
     *
     * A payout may already be confirmed when reconciliation first
     * discovers its broadcast state. In that case, the broadcast
     * event is still eligible for dispatch.
     */
    public function dispatchBitcoinPayoutBroadcast(
        BitcoinPayout $payout
    ): int {
        if (
            ! in_array($payout->status, [
                BitcoinPayout::STATUS_BROADCAST,
                BitcoinPayout::STATUS_CONFIRMED,
            ], true)
            || ! is_string($payout->txid)
            || $payout->txid === ''
            || $payout->broadcast_at === null
        ) {
            return 0;
        }

        return $this->dispatchPayoutEvent(
            $payout,
            'payout.broadcast'
        );
    }

    /**
     * Dispatch when a Developer API Bitcoin payout is confirmed.
     */
    public function dispatchBitcoinPayoutConfirmed(
        BitcoinPayout $payout
    ): int {
        if (
            $payout->status !== BitcoinPayout::STATUS_CONFIRMED
            || $payout->confirmed_at === null
            || ! is_string($payout->txid)
            || $payout->txid === ''
        ) {
            return 0;
        }

        return $this->dispatchPayoutEvent(
            $payout,
            'payout.confirmed'
        );
    }

    /**
     * Dispatch when a Developer API Bitcoin payout fails.
     */
    public function dispatchBitcoinPayoutFailed(
        BitcoinPayout $payout
    ): int {
        if ($payout->status !== BitcoinPayout::STATUS_FAILED) {
            return 0;
        }

        return $this->dispatchPayoutEvent(
            $payout,
            'payout.failed'
        );
    }

    /**
     * Dispatch a payout lifecycle event to matching developer webhooks.
     *
     * Only payouts created through the Developer API are eligible.
     * Non-Developer-API payouts are excluded.
     *
     * The source_event_key provides durable deduplication per webhook
     * and payout lifecycle event.
     */
    private function dispatchPayoutEvent(
        BitcoinPayout $payout,
        string $eventType
    ): int {
        $metadata = $payout->metadata ?? [];

        if (! is_array($metadata)) {
            return 0;
        }

        $developerMetadata = $metadata['developer_api'] ?? [];

        if (! is_array($developerMetadata)) {
            return 0;
        }

        $developerAccountId = $developerMetadata['developer_account_id'] ?? null;
        $apiKeyId = $developerMetadata['api_key_id'] ?? null;
        $requestHash = $developerMetadata['request_hash'] ?? null;

        if (
            ! $this->isPositiveInteger($developerAccountId)
            || ! $this->isPositiveInteger($apiKeyId)
            || ! is_string($requestHash)
            || ! preg_match('/^[a-f0-9]{64}$/i', $requestHash)
        ) {
            return 0;
        }

        $environment = $this->environmentForNetwork(
            (string) $payout->network
        );

        if ($environment === null) {
            return 0;
        }

        $account = DeveloperAccount::query()
            ->whereKey((int) $developerAccountId)
            ->where('user_id', $payout->user_id)
            ->where('status', DeveloperAccount::STATUS_ACTIVE)
            ->first();

        if (! $account) {
            return 0;
        }

        $webhooksQuery = $account->webhooks()
            ->where('is_active', true)
            ->where('network', $environment)
            ->whereJsonContains('events', $eventType);
        $this->scopeWebhooksToApiKey($webhooksQuery, (int) $apiKeyId);
        $webhooks = $webhooksQuery->get();

        if ($webhooks->isEmpty()) {
            return 0;
        }

        $dispatched = 0;

        foreach ($webhooks as $webhook) {
            $sourceEventKey = sprintf(
                'bitcoin-payout:%s:%s',
                $payout->id,
                $eventType
            );

            $eventId = (string) Str::uuid();
            $createdAt = now();

            $object = [
                'id' => (string) $payout->id,
                'reference' => $payout->reference,
                'amount_sats' => (int) $payout->amount_sats,
                'fee_sats' => (int) $payout->fee_sats,
                'total_debit_sats' => (int) $payout->total_debit_sats,
                'network' => $payout->network,
                'status' => $eventType === 'payout.broadcast'
                    ? BitcoinPayout::STATUS_BROADCAST
                    : $payout->status,
                'authorized_at' => $payout->authorized_at?->toIso8601String(),
                'broadcast_at' => $payout->broadcast_at?->toIso8601String(),
                'confirmed_at' => $payout->confirmed_at?->toIso8601String(),
            ];

            if (in_array($eventType, [
                'payout.broadcast',
                'payout.confirmed',
            ], true)) {
                $object['txid'] = $payout->txid;
            }

            $payload = [
                'id' => $eventId,
                'type' => $eventType,
                'created_at' => $createdAt->toIso8601String(),
                'livemode' => $environment === 'main',
                'data' => [
                    'object' => $object,
                ],
            ];

            /*
             * insertOrIgnore makes this operation concurrency-safe.
             * The database unique index on (webhook_id, source_event_key)
             * prevents duplicate delivery records.
             */
            $inserted = DB::table('developer_webhook_deliveries')
                ->insertOrIgnore([
                    'webhook_id' => $webhook->id,
                    'event_id' => $eventId,
                    'event_type' => $eventType,
                    'network' => $environment,
                    'webhook_url' => $webhook->url,
                    'payload' => json_encode(
                        $payload,
                        JSON_THROW_ON_ERROR
                    ),
                    'source_event_key' => $sourceEventKey,
                    'status' => DeveloperWebhookDelivery::STATUS_PENDING,
                    'attempts' => 0,
                    'max_attempts' => 5,
                    'queued_at' => $createdAt,
                    'created_at' => $createdAt,
                    'updated_at' => $createdAt,
                ]);

            if ($inserted !== 1) {
                continue;
            }

            $delivery = DeveloperWebhookDelivery::query()
                ->where('webhook_id', $webhook->id)
                ->where('source_event_key', $sourceEventKey)
                ->first();

            if (! $delivery) {
                continue;
            }

            DeliverDeveloperWebhookJob::dispatch($delivery->id)
                ->afterCommit();

            $dispatched++;
        }

        return $dispatched;
    }

    /**
     * Dispatch a finalized Developer API Mobile Money payout lifecycle event.
     * The settlement service calls this inside its database transaction, so
     * the durable delivery row commits atomically with the payout state.
     */
    public function dispatchMobileMoneyPayoutSettled(\App\Models\BtcMobileMoneyPayout $payout): int
    {
        if ($payout->status !== \App\Models\BtcMobileMoneyPayout::STATUS_SETTLED
            || $payout->settled_at === null
            || $payout->ledger_posted_at === null
            || $payout->reservation_released_at === null) {
            return 0;
        }

        return $this->dispatchMobileMoneyPayoutEvent($payout, 'mobile_money.payout.settled');
    }

    public function dispatchMobileMoneyPayoutFailed(\App\Models\BtcMobileMoneyPayout $payout): int
    {
        if ($payout->status !== \App\Models\BtcMobileMoneyPayout::STATUS_FAILED
            || $payout->refunded_at === null
            || $payout->reservation_released_at === null) {
            return 0;
        }

        return $this->dispatchMobileMoneyPayoutEvent($payout, 'mobile_money.payout.failed');
    }

    private function dispatchMobileMoneyPayoutEvent(\App\Models\BtcMobileMoneyPayout $payout, string $eventType): int
    {
        if ($payout->funding_source !== 'internal' || ! is_array($payout->metadata)) {
            return 0;
        }

        $developer = $payout->metadata['developer_api'] ?? null;
        if (! is_array($developer)) {
            return 0;
        }

        $accountId = $developer['developer_account_id'] ?? null;
        $apiKeyId = $developer['api_key_id'] ?? null;
        $requestHash = $developer['request_hash'] ?? null;

        // Older quotes stored only request_reference and api_key_id. Resolve
        // the original idempotency claim for those already-created payouts.
        if ((! $this->isPositiveInteger($accountId)
                || ! $this->isPositiveInteger($apiKeyId)
                || ! is_string($requestHash)
                || ! preg_match('/^[a-f0-9]{64}$/i', $requestHash))
            && is_string($developer['request_reference'] ?? null)) {
            $claim = DeveloperMobileMoneyApiRequest::query()
                ->where('reference', $developer['request_reference'])
                ->where('user_id', $payout->user_id)
                ->where('btc_mobile_money_payout_id', $payout->id)
                ->first();
            if ($claim) {
                $accountId = $claim->developer_account_id;
                $apiKeyId = $claim->api_key_id;
                $requestHash = $claim->request_hash;
            }
        }

        if (! $this->isPositiveInteger($accountId)
            || ! $this->isPositiveInteger($apiKeyId)
            || ! is_string($requestHash)
            || ! preg_match('/^[a-f0-9]{64}$/i', $requestHash)) {
            return 0;
        }

        $environment = $this->environmentForNetwork((string) $payout->network);
        if ($environment === null) {
            return 0;
        }

        $account = DeveloperAccount::query()
            ->whereKey((int) $accountId)
            ->where('user_id', $payout->user_id)
            ->where('status', DeveloperAccount::STATUS_ACTIVE)
            ->first();
        if (! $account) {
            return 0;
        }

        $object = [
            'id' => (string) $payout->id,
            'reference' => $payout->reference,
            'wallet_source' => $payout->wallet_source,
            'network' => $payout->network,
            'operator' => $payout->operator,
            'recipient_phone' => $payout->recipient_phone,
            'amount_sats' => (int) $payout->amount_sats,
            'gross_xaf' => (int) $payout->gross_xaf,
            'payout_xaf' => (int) $payout->payout_xaf,
            'provider_fee_xaf' => (int) $payout->provider_fee_xaf,
            'platform_fee_xaf' => (int) $payout->platform_fee_xaf,
            'status' => $payout->status,
            'settled_at' => $payout->settled_at?->toIso8601String(),
            'refunded_at' => $payout->refunded_at?->toIso8601String(),
            'ledger_posted_at' => $payout->ledger_posted_at?->toIso8601String(),
        ];
        if ($eventType === 'mobile_money.payout.failed') {
            $object['failure_reason'] = $payout->failure_reason;
        }

        $dispatched = 0;
        $webhooksQuery = $account->webhooks()
            ->where('is_active', true)
            ->where('network', $environment)
            ->whereJsonContains('events', $eventType);
        $this->scopeWebhooksToApiKey($webhooksQuery, (int) $apiKeyId);
        $webhooks = $webhooksQuery->get();

        foreach ($webhooks as $webhook) {
            $createdAt = now();
            $eventId = (string) Str::uuid();
            $payload = [
                'id' => $eventId,
                'type' => $eventType,
                'created_at' => $createdAt->toIso8601String(),
                'livemode' => $environment === 'main',
                'data' => ['object' => $object],
            ];
            $sourceEventKey = sprintf('mobile-money-payout:%s:%s', $payout->id, $eventType);
            $inserted = DB::table('developer_webhook_deliveries')->insertOrIgnore([
                'webhook_id' => $webhook->id,
                'event_id' => $eventId,
                'event_type' => $eventType,
                'network' => $environment,
                'webhook_url' => $webhook->url,
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'source_event_key' => $sourceEventKey,
                'status' => DeveloperWebhookDelivery::STATUS_PENDING,
                'attempts' => 0,
                'max_attempts' => 5,
                'queued_at' => $createdAt,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);
            if ($inserted !== 1) {
                continue;
            }

            $delivery = DeveloperWebhookDelivery::query()
                ->where('webhook_id', $webhook->id)
                ->where('source_event_key', $sourceEventKey)
                ->first();
            if ($delivery) {
                DeliverDeveloperWebhookJob::dispatch($delivery->id)->afterCommit();
                $dispatched++;
            }
        }

        return $dispatched;
    }

    /** Dispatch finalized provider-neutral payout events from the canonical record. */
    public function dispatchPayoutTransactionSettled(PayoutTransaction $transaction): int
    {
        if ($transaction->status !== PayoutTransaction::STATUS_SETTLED
            || $transaction->settled_at === null
            || $transaction->ledger_posted_at === null
            || $transaction->reservation_released_at === null) {
            return 0;
        }

        return $this->dispatchPayoutTransactionEvent($transaction, 'mobile_money.payout.settled');
    }

    public function dispatchPayoutTransactionFailed(PayoutTransaction $transaction): int
    {
        if ($transaction->status !== PayoutTransaction::STATUS_FAILED
            || $transaction->refunded_at === null
            || $transaction->reservation_released_at === null) {
            return 0;
        }

        return $this->dispatchPayoutTransactionEvent($transaction, 'mobile_money.payout.failed');
    }

    private function dispatchPayoutTransactionEvent(PayoutTransaction $transaction, string $eventType): int
    {
        if ($transaction->funding_source !== 'internal' || ! is_array($transaction->metadata)) {
            return 0;
        }

        $developer = $transaction->metadata['developer_api'] ?? null;
        if (! is_array($developer)) {
            return 0;
        }

        $accountId = $developer['developer_account_id'] ?? null;
        $apiKeyId = $developer['api_key_id'] ?? null;
        $requestHash = $developer['request_hash'] ?? null;

        // Compatibility lookup for older developer requests that stored only
        // the request reference in metadata. The canonical payout link scopes it.
        if ((! $this->isPositiveInteger($accountId)
                || ! $this->isPositiveInteger($apiKeyId)
                || ! is_string($requestHash)
                || ! preg_match('/^[a-f0-9]{64}$/i', $requestHash))
            && is_string($developer['request_reference'] ?? null)) {
            $claim = DeveloperMobileMoneyApiRequest::query()
                ->where('reference', $developer['request_reference'])
                ->where('user_id', $transaction->user_id)
                ->where('btc_mobile_money_payout_id', $transaction->legacy_btc_mobile_money_payout_id)
                ->first();
            if ($claim) {
                $accountId = $claim->developer_account_id;
                $apiKeyId = $claim->api_key_id;
                $requestHash = $claim->request_hash;
            }
        }

        if (! $this->isPositiveInteger($accountId)
            || ! $this->isPositiveInteger($apiKeyId)
            || ! is_string($requestHash)
            || ! preg_match('/^[a-f0-9]{64}$/i', $requestHash)) {
            return 0;
        }

        $environment = $this->environmentForNetwork((string) $transaction->network);
        if ($environment === null) {
            return 0;
        }

        $account = DeveloperAccount::query()
            ->whereKey((int) $accountId)
            ->where('user_id', $transaction->user_id)
            ->where('status', DeveloperAccount::STATUS_ACTIVE)
            ->first();
        if (! $account) {
            return 0;
        }

        $recipient = is_array($transaction->recipient_details)
            ? ($transaction->recipient_details['phone'] ?? $transaction->recipient_reference)
            : $transaction->recipient_reference;
        $object = [
            'id' => (string) $transaction->id,
            'reference' => $transaction->reference,
            'wallet_source' => $transaction->wallet_source,
            'network' => $transaction->network,
            'country_code' => $transaction->country_code,
            'currency' => $transaction->currency_code,
            'payout_rail' => $transaction->payout_rail,
            'operator' => $transaction->operator,
            'recipient_reference' => $recipient,
            'amount_sats' => (int) $transaction->amount_sats,
            'gross_amount_minor' => (int) $transaction->gross_amount_minor,
            'recipient_amount_minor' => (int) $transaction->recipient_amount_minor,
            'provider_fee_minor' => (int) $transaction->provider_fee_minor,
            'platform_fee_minor' => (int) $transaction->platform_fee_minor,
            'status' => $transaction->status,
            'settled_at' => $transaction->settled_at?->toIso8601String(),
            'refunded_at' => $transaction->refunded_at?->toIso8601String(),
            'ledger_posted_at' => $transaction->ledger_posted_at?->toIso8601String(),
        ];
        if ($eventType === 'mobile_money.payout.failed') {
            $object['failure_reason'] = $transaction->failure_reason;
        }

        $dispatched = 0;
        $webhooksQuery = $account->webhooks()
            ->where('is_active', true)
            ->where('network', $environment)
            ->whereJsonContains('events', $eventType);
        $this->scopeWebhooksToApiKey($webhooksQuery, (int) $apiKeyId);
        $webhooks = $webhooksQuery->get();

        foreach ($webhooks as $webhook) {
            $createdAt = now();
            $eventId = (string) Str::uuid();
            $payload = [
                'id' => $eventId,
                'type' => $eventType,
                'created_at' => $createdAt->toIso8601String(),
                'livemode' => $environment === 'main',
                'data' => ['object' => $object],
            ];
            $sourceEventKey = sprintf('payout-transaction:%s:%s', $transaction->id, $eventType);
            $inserted = DB::table('developer_webhook_deliveries')->insertOrIgnore([
                'webhook_id' => $webhook->id,
                'event_id' => $eventId,
                'event_type' => $eventType,
                'network' => $environment,
                'webhook_url' => $webhook->url,
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'source_event_key' => $sourceEventKey,
                'status' => DeveloperWebhookDelivery::STATUS_PENDING,
                'attempts' => 0,
                'max_attempts' => 5,
                'queued_at' => $createdAt,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);
            if ($inserted !== 1) {
                continue;
            }

            $delivery = DeveloperWebhookDelivery::query()
                ->where('webhook_id', $webhook->id)
                ->where('source_event_key', $sourceEventKey)
                ->first();
            if ($delivery) {
                DeliverDeveloperWebhookJob::dispatch($delivery->id)->afterCommit();
                $dispatched++;
            }
        }

        return $dispatched;
    }

    /** Dispatch a verified Lightning wallet deposit after its ledger journal posts. */
    public function dispatchLightningDepositConfirmed(LightningPayment $payment): int
    {
        if ($payment->direction !== LightningPayment::DIRECTION_INCOMING
            || $payment->status !== LightningPayment::STATUS_SUCCEEDED
            || $payment->ledger_posted_at === null) {
            return 0;
        }

        return $this->dispatchLightningEvent($payment, 'wallet.lightning.deposit.confirmed');
    }

    /** Dispatch a verified outgoing Lightning payment after its ledger journal posts. */
    public function dispatchLightningPaymentSettled(LightningPayment $payment): int
    {
        if ($payment->direction !== LightningPayment::DIRECTION_OUTGOING
            || $payment->status !== LightningPayment::STATUS_SUCCEEDED
            || $payment->ledger_posted_at === null) {
            return 0;
        }

        return $this->dispatchLightningEvent($payment, 'lightning.payment.succeeded');
    }

    /** Dispatch a confirmed failed outgoing Lightning payment. */
    public function dispatchLightningPaymentFailed(LightningPayment $payment): int
    {
        if ($payment->direction !== LightningPayment::DIRECTION_OUTGOING
            || $payment->status !== LightningPayment::STATUS_FAILED
            || $payment->reservation_released_at === null) {
            return 0;
        }

        return $this->dispatchLightningEvent($payment, 'lightning.payment.failed');
    }

    private function dispatchLightningEvent(LightningPayment $payment, string $eventType): int
    {
        $metadata = (array) $payment->metadata;
        $developer = $metadata['developer_api'] ?? null;
        if (! is_array($developer)) {
            return 0;
        }

        $accountId = $developer['developer_account_id'] ?? null;
        $apiKeyId = $developer['api_key_id'] ?? null;
        $requestId = $developer['request_id'] ?? null;
        if (! $this->isPositiveInteger($accountId)
            || ! $this->isPositiveInteger($apiKeyId)
            || ! is_string($requestId) || $requestId === '') {
            return 0;
        }

        $environment = $this->environmentForNetwork((string) $payment->network);
        if ($environment === null) {
            return 0;
        }

        $account = DeveloperAccount::query()
            ->whereKey((int) $accountId)
            ->where('user_id', $payment->user_id)
            ->where('status', DeveloperAccount::STATUS_ACTIVE)
            ->first();
        if (! $account) {
            return 0;
        }

        $webhooksQuery = $account->webhooks()
            ->where('is_active', true)
            ->where('network', $environment)
            ->whereJsonContains('events', $eventType);
        $this->scopeWebhooksToApiKey($webhooksQuery, (int) $apiKeyId);
        $webhooks = $webhooksQuery->get();

        $object = [
            'id' => (string) $payment->id,
            'reference' => $payment->reference,
            'payment_hash' => $payment->payment_hash,
            'direction' => $payment->direction,
            'amount_sats' => (int) $payment->amount_sats,
            'fee_sats' => (int) $payment->fee_sats,
            'total_debit_sats' => (int) $payment->total_debit_sats,
            'network' => $payment->network,
            'status' => $payment->status,
            'settled_at' => $payment->settled_at?->toIso8601String(),
            'ledger_posted_at' => $payment->ledger_posted_at?->toIso8601String(),
        ];
        if ($eventType === 'lightning.payment.failed') {
            $object['failure_reason'] = $payment->failure_reason;
        }

        $dispatched = 0;
        foreach ($webhooks as $webhook) {
            $createdAt = now();
            $eventId = (string) Str::uuid();
            $payload = [
                'id' => $eventId,
                'type' => $eventType,
                'created_at' => $createdAt->toIso8601String(),
                'livemode' => $environment === 'main',
                'data' => ['object' => $object],
            ];
            $sourceEventKey = sprintf('lightning-payment:%s:%s', $payment->id, $eventType);

            $inserted = DB::table('developer_webhook_deliveries')->insertOrIgnore([
                'webhook_id' => $webhook->id,
                'event_id' => $eventId,
                'event_type' => $eventType,
                'network' => $environment,
                'webhook_url' => $webhook->url,
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'source_event_key' => $sourceEventKey,
                'status' => DeveloperWebhookDelivery::STATUS_PENDING,
                'attempts' => 0,
                'max_attempts' => 5,
                'queued_at' => $createdAt,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);

            if ($inserted !== 1) {
                continue;
            }

            $delivery = DeveloperWebhookDelivery::query()
                ->where('webhook_id', $webhook->id)
                ->where('source_event_key', $sourceEventKey)
                ->first();
            if ($delivery) {
                DeliverDeveloperWebhookJob::dispatch($delivery->id)->afterCommit();
                $dispatched++;
            }
        }

        return $dispatched;
    }

    /**
     * Validate positive integer identifiers from payout metadata.
     */
    private function isPositiveInteger(mixed $value): bool
    {
        if (is_int($value)) {
            return $value > 0;
        }

        return is_string($value)
            && ctype_digit($value)
            && (int) $value > 0;
    }

    /**
     * Convert Bitcoin network names to webhook environments.
     */
    /**
     * App-bound API operations may only dispatch to that app's endpoints.
     * Legacy account-level API keys continue to target legacy unassigned hooks.
     */
    private function scopeWebhooksToApiKey($query, int $apiKeyId): void
    {
        $key = DeveloperApiKey::query()->find($apiKeyId);
        if (! $key) {
            $query->whereRaw('1 = 0');
            return;
        }
        if ($key->developer_app_id !== null) {
            $query->where('developer_app_id', $key->developer_app_id)
                ->whereHas('app', fn ($app) => $app->where('status', 'active'));
        } else {
            $query->whereNull('developer_app_id');
        }
    }

    private function environmentForNetwork(string $network): ?string
    {
        return match ($network) {
            'mainnet', 'main' => 'main',
            'testnet4', 'testnet', 'signet', 'regtest' => 'test',
            default => null,
        };
    }
}
