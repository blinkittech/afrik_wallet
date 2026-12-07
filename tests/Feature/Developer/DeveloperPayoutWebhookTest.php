<?php

namespace Tests\Feature\Developer;

use App\Jobs\DeliverDeveloperWebhookJob;
use App\Models\BitcoinPayout;
use App\Models\DeveloperAccount;
use App\Models\DeveloperApiKey;
use App\Models\DeveloperWebhook;
use App\Models\DeveloperWebhookDelivery;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Developer\DeveloperWebhookEventDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class DeveloperPayoutWebhookTest extends TestCase
{
    use RefreshDatabase;

    private function createDeveloperContext(): array
    {
        $user = User::factory()->create();

        $account = DeveloperAccount::create([
            'user_id' => $user->getKey(),
            'status' => DeveloperAccount::STATUS_ACTIVE,
            'activated_at' => now(),
            'live_access_status' => DeveloperAccount::LIVE_NOT_REQUESTED,
        ]);

        $secret = bin2hex(random_bytes(32));

        $apiKey = DeveloperApiKey::create([
            'user_id' => $user->getKey(),
            'name' => 'Payout webhook test key',
            'key_prefix' => 'afrik_test_' . strtoupper(Str::random(12)),
            'secret_hash' => hash('sha256', $secret),
            'network' => 'testnet4',
            'scopes' => ['payouts:read', 'payouts:write'],
            'expires_at' => now()->addDays(90),
        ]);

        $webhook = DeveloperWebhook::create([
            'developer_account_id' => $account->id,
            'name' => 'Payout lifecycle webhook',
            'url' => 'https://hooks.example.com/afrik',
            'network' => DeveloperWebhook::NETWORK_TEST,
            'signing_secret' => 'whsec_test_example_secret',
            'events' => [
                'payout.authorized',
                'payout.broadcast',
                'payout.confirmed',
                'payout.failed',
            ],
            'is_active' => true,
        ]);

        return compact('user', 'account', 'apiKey', 'webhook');
    }

    private function createPayout(
        array $context,
        array $overrides = []
    ): BitcoinPayout {
        $user = $context['user'];
        $account = $context['account'];
        $apiKey = $context['apiKey'];

        $wallet = Wallet::query()->firstOrCreate(
            [
                'user_id' => $user->getKey(),
                'asset' => 'BTC',
                'network' => 'testnet4',
            ],
            [
                'status' => 'active',
            ]
        );

        return BitcoinPayout::create(array_merge([
            'user_id' => $user->getKey(),
            'wallet_id' => $wallet->id,
            'reference' => 'BTC-API-' . Str::upper(Str::random(16)),
            'idempotency_key' => hash('sha256', Str::uuid()->toString()),
            'network' => 'testnet4',
            'recipient_address' => 'tb1q' . str_repeat('a', 38),
            'amount_sats' => 100000,
            'fee_sats' => 250,
            'total_debit_sats' => 100250,
            'fee_rate_sat_vbyte' => 1,
            'estimated_vbytes' => 250,
            'status' => BitcoinPayout::STATUS_PENDING_2FA,
            'challenge_expires_at' => now()->addMinutes(5),
            'challenge_attempts' => 0,
            'metadata' => [
                'developer_api' => [
                    'developer_account_id' => $account->id,
                    'api_key_id' => $apiKey->id,
                    'request_hash' => hash('sha256', 'test-payout-payload'),
                ],
            ],
        ], $overrides));
    }

    private function deliveryCount(
        DeveloperWebhook $webhook,
        string $eventType
    ): int {
        return DeveloperWebhookDelivery::query()
            ->where('webhook_id', $webhook->id)
            ->where('event_type', $eventType)
            ->count();
    }

    public function test_authorized_payout_creates_one_webhook_delivery(): void
    {
        Queue::fake();

        $context = $this->createDeveloperContext();

        $payout = $this->createPayout($context, [
            'status' => BitcoinPayout::STATUS_AUTHORIZED,
            'authorized_at' => now(),
            'reserved_at' => now(),
        ]);

        $dispatched = app(DeveloperWebhookEventDispatcher::class)
            ->dispatchBitcoinPayoutAuthorized($payout);

        $this->assertSame(1, $dispatched);

        $this->assertSame(
            1,
            $this->deliveryCount(
                $context['webhook'],
                'payout.authorized'
            )
        );

        $delivery = DeveloperWebhookDelivery::query()
            ->where('webhook_id', $context['webhook']->id)
            ->where('event_type', 'payout.authorized')
            ->firstOrFail();

        $this->assertSame(
            'payout.authorized',
            $delivery->payload['type']
        );

        $this->assertSame(
            $delivery->event_id,
            $delivery->payload['id']
        );

        $this->assertSame(
            (string) $payout->id,
            $delivery->payload['data']['object']['id']
        );

        $this->assertFalse($delivery->payload['livemode']);

        $this->assertSame(
            'bitcoin-payout:' . $payout->id . ':payout.authorized',
            $delivery->source_event_key
        );

        Queue::assertPushed(
            DeliverDeveloperWebhookJob::class,
            fn (DeliverDeveloperWebhookJob $job): bool =>
                $job->deliveryId === $delivery->id
        );

        Queue::assertPushedTimes(DeliverDeveloperWebhookJob::class, 1);
    }

    public function test_broadcast_payout_creates_one_webhook_delivery(): void
    {
        Queue::fake();

        $context = $this->createDeveloperContext();

        $payout = $this->createPayout($context, [
            'status' => BitcoinPayout::STATUS_BROADCAST,
            'authorized_at' => now()->subMinutes(2),
            'broadcast_at' => now(),
            'txid' => str_repeat('b', 64),
        ]);

        $dispatched = app(DeveloperWebhookEventDispatcher::class)
            ->dispatchBitcoinPayoutBroadcast($payout);

        $this->assertSame(1, $dispatched);

        $delivery = DeveloperWebhookDelivery::query()
            ->where('webhook_id', $context['webhook']->id)
            ->where('event_type', 'payout.broadcast')
            ->firstOrFail();

        $object = $delivery->payload['data']['object'];

        $this->assertSame(str_repeat('b', 64), $object['txid']);
        $this->assertSame(
            BitcoinPayout::STATUS_BROADCAST,
            $object['status']
        );

        $this->assertArrayNotHasKey('recipient_address', $object);
        $this->assertArrayNotHasKey('signed_transaction', $object);

        Queue::assertPushedTimes(DeliverDeveloperWebhookJob::class, 1);
    }

    public function test_confirmed_payout_creates_one_webhook_delivery(): void
    {
        Queue::fake();

        $context = $this->createDeveloperContext();

        $payout = $this->createPayout($context, [
            'status' => BitcoinPayout::STATUS_CONFIRMED,
            'authorized_at' => now()->subMinutes(5),
            'broadcast_at' => now()->subMinutes(3),
            'confirmed_at' => now(),
            'txid' => str_repeat('c', 64),
            'confirmations' => 6,
        ]);

        $dispatched = app(DeveloperWebhookEventDispatcher::class)
            ->dispatchBitcoinPayoutConfirmed($payout);

        $this->assertSame(1, $dispatched);

        $delivery = DeveloperWebhookDelivery::query()
            ->where('webhook_id', $context['webhook']->id)
            ->where('event_type', 'payout.confirmed')
            ->firstOrFail();

        $this->assertSame(
            str_repeat('c', 64),
            $delivery->payload['data']['object']['txid']
        );

        $this->assertSame(
            BitcoinPayout::STATUS_CONFIRMED,
            $delivery->payload['data']['object']['status']
        );

        Queue::assertPushedTimes(DeliverDeveloperWebhookJob::class, 1);
    }

    public function test_failed_payout_creates_one_webhook_delivery(): void
    {
        Queue::fake();

        $context = $this->createDeveloperContext();

        $payout = $this->createPayout($context, [
            'status' => BitcoinPayout::STATUS_FAILED,
            'authorized_at' => now()->subMinutes(5),
            'failure_reason' => 'Transaction could not be broadcast.',
        ]);

        $dispatched = app(DeveloperWebhookEventDispatcher::class)
            ->dispatchBitcoinPayoutFailed($payout);

        $this->assertSame(1, $dispatched);

        $delivery = DeveloperWebhookDelivery::query()
            ->where('webhook_id', $context['webhook']->id)
            ->where('event_type', 'payout.failed')
            ->firstOrFail();

        $this->assertSame(
            BitcoinPayout::STATUS_FAILED,
            $delivery->payload['data']['object']['status']
        );

        Queue::assertPushedTimes(DeliverDeveloperWebhookJob::class, 1);
    }

    public function test_repeated_lifecycle_dispatch_does_not_duplicate_delivery(): void
    {
        Queue::fake();

        $context = $this->createDeveloperContext();

        $payout = $this->createPayout($context, [
            'status' => BitcoinPayout::STATUS_AUTHORIZED,
            'authorized_at' => now(),
            'reserved_at' => now(),
        ]);

        $dispatcher = app(DeveloperWebhookEventDispatcher::class);

        $first = $dispatcher->dispatchBitcoinPayoutAuthorized($payout);
        $second = $dispatcher->dispatchBitcoinPayoutAuthorized($payout);

        $this->assertSame(1, $first);
        $this->assertSame(0, $second);

        $this->assertSame(
            1,
            $this->deliveryCount(
                $context['webhook'],
                'payout.authorized'
            )
        );

        Queue::assertPushedTimes(DeliverDeveloperWebhookJob::class, 1);
    }

    public function test_manual_payout_does_not_create_developer_webhook_delivery(): void
    {
        Queue::fake();

        $context = $this->createDeveloperContext();

        $payout = $this->createPayout($context, [
            'status' => BitcoinPayout::STATUS_AUTHORIZED,
            'authorized_at' => now(),
            'reserved_at' => now(),
            'metadata' => [],
        ]);

        $dispatched = app(DeveloperWebhookEventDispatcher::class)
            ->dispatchBitcoinPayoutAuthorized($payout);

        $this->assertSame(0, $dispatched);

        $this->assertSame(
            0,
            DeveloperWebhookDelivery::query()->count()
        );

        Queue::assertNothingPushed();
    }

    public function test_confirmed_payout_discovered_during_reconciliation_emits_broadcast_and_confirmed_events(): void
    {
        Queue::fake();

        $context = $this->createDeveloperContext();

        // Reconciliation can first discover a payout after it is already
        // confirmed. Both lifecycle events must still be emitted.
        $payout = $this->createPayout($context, [
            'status' => BitcoinPayout::STATUS_CONFIRMED,
            'authorized_at' => now()->subMinutes(5),
            'broadcast_at' => now()->subMinutes(3),
            'confirmed_at' => now(),
            'txid' => str_repeat('d', 64),
            'confirmations' => 6,
        ]);

        $dispatcher = app(DeveloperWebhookEventDispatcher::class);

        $broadcastCount = $dispatcher
            ->dispatchBitcoinPayoutBroadcast($payout);

        $confirmedCount = $dispatcher
            ->dispatchBitcoinPayoutConfirmed($payout);

        $this->assertSame(1, $broadcastCount);
        $this->assertSame(1, $confirmedCount);

        $this->assertSame(
            1,
            $this->deliveryCount(
                $context['webhook'],
                'payout.broadcast'
            )
        );

        $this->assertSame(
            1,
            $this->deliveryCount(
                $context['webhook'],
                'payout.confirmed'
            )
        );

        Queue::assertPushedTimes(DeliverDeveloperWebhookJob::class, 2);
    }
}
