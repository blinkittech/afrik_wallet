<?php

namespace Tests\Feature;

use App\Jobs\DeliverDeveloperWebhookJob;
use App\Models\DeveloperAccount;
use App\Models\DeveloperWebhook;
use App\Models\DeveloperWebhookDelivery;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class RecoverDeveloperWebhookDeliveriesTest extends TestCase
{
    use RefreshDatabase;

    private const COMMAND = 'app:recover-developer-webhook-deliveries';

    private const TEST_URL = 'https://hooks.example.com/afrik';

    private const TEST_SECRET = 'whsec_test_example_secret';

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
    }

    /**
     * Create a pending developer webhook delivery for testing.
     */
    private function createDelivery(array $deliveryOverrides = []): DeveloperWebhookDelivery
    {
        $user = User::factory()->create();

        $account = DeveloperAccount::create([
            'user_id' => $user->getKey(),
            'status' => 'active',
            'activated_at' => now(),
            'live_access_status' => 'not_requested',
        ]);

        $webhook = DeveloperWebhook::create([
            'developer_account_id' => $account->id,
            'name' => 'Recovery Test Webhook',
            'url' => self::TEST_URL,
            'network' => 'test',
            'signing_secret' => self::TEST_SECRET,
            'events' => ['wallet.deposit.confirmed'],
            'is_active' => true,
        ]);

        return DeveloperWebhookDelivery::create(array_merge([
            'webhook_id' => $webhook->id,
            'event_type' => 'wallet.deposit.confirmed',
            'network' => 'test',
            'webhook_url' => self::TEST_URL,
            'payload' => [
                'id' => 'evt_recovery_test',
                'type' => 'wallet.deposit.confirmed',
                'data' => [
                    'deposit_id' => 1001,
                    'amount_sats' => 100000,
                ],
            ],
            'status' => 'pending',
            'attempts' => 0,
            'max_attempts' => 5,
            'next_attempt_at' => null,
            'queued_at' => null,
        ], $deliveryOverrides));
    }

    private function runRecoveryCommand(int $limit = 100): void
    {
        $this->artisan(self::COMMAND, [
            '--limit' => $limit,
        ])->assertSuccessful();
    }

    private function assertDeliveryWasQueued(DeveloperWebhookDelivery $delivery): void
    {
        Queue::assertPushed(
            DeliverDeveloperWebhookJob::class,
            fn (DeliverDeveloperWebhookJob $job) =>
                $job->deliveryId === $delivery->id
        );
    }

    private function assertDeliveryWasNotQueued(DeveloperWebhookDelivery $delivery): void
    {
        Queue::assertNotPushed(
            DeliverDeveloperWebhookJob::class,
            fn (DeliverDeveloperWebhookJob $job) =>
                $job->deliveryId === $delivery->id
        );
    }

    public function test_it_recovers_pending_delivery_with_null_queued_at(): void
    {
        $delivery = $this->createDelivery([
            'queued_at' => null,
            'next_attempt_at' => null,
        ]);

        $this->runRecoveryCommand();

        $this->assertDeliveryWasQueued($delivery);

        $this->assertNotNull(
            $delivery->fresh()->queued_at
        );
    }

    public function test_it_recovers_pending_delivery_with_stale_queued_at(): void
    {
        $delivery = $this->createDelivery([
            'queued_at' => now()->subMinutes(16),
            'next_attempt_at' => null,
        ]);

        $this->runRecoveryCommand();

        $this->assertDeliveryWasQueued($delivery);

        $this->assertTrue(
            $delivery->fresh()->queued_at->greaterThan(
                now()->subMinutes(1)
            )
        );
    }

    public function test_it_does_not_recover_delivery_with_recent_queued_at(): void
    {
        $delivery = $this->createDelivery([
            'queued_at' => now()->subMinutes(5),
        ]);

        $this->runRecoveryCommand();

        $this->assertDeliveryWasNotQueued($delivery);

        $this->assertTrue(
            $delivery->fresh()->queued_at->greaterThan(
                now()->subMinutes(15)
            )
        );
    }

    public function test_it_does_not_recover_delivery_with_future_retry_time(): void
    {
        $delivery = $this->createDelivery([
            'queued_at' => null,
            'next_attempt_at' => now()->addMinutes(10),
        ]);

        $this->runRecoveryCommand();

        $this->assertDeliveryWasNotQueued($delivery);
    }

    public function test_it_recovers_delivery_whose_retry_time_is_due(): void
    {
        $delivery = $this->createDelivery([
            'queued_at' => null,
            'next_attempt_at' => now()->subMinute(),
        ]);

        $this->runRecoveryCommand();

        $this->assertDeliveryWasQueued($delivery);
    }

    public function test_it_does_not_recover_delivered_delivery(): void
    {
        $delivery = $this->createDelivery([
            'status' => 'delivered',
            'queued_at' => null,
        ]);

        $this->runRecoveryCommand();

        $this->assertDeliveryWasNotQueued($delivery);
    }

    public function test_it_does_not_recover_failed_delivery(): void
    {
        $delivery = $this->createDelivery([
            'status' => 'failed',
            'queued_at' => null,
        ]);

        $this->runRecoveryCommand();

        $this->assertDeliveryWasNotQueued($delivery);
    }

    public function test_it_does_not_recover_delivery_that_has_reached_maximum_attempts(): void
    {
        $delivery = $this->createDelivery([
            'attempts' => 5,
            'max_attempts' => 5,
            'queued_at' => null,
        ]);

        $this->runRecoveryCommand();

        $this->assertDeliveryWasNotQueued($delivery);
    }

    public function test_it_respects_the_requested_batch_limit(): void
    {
        $deliveries = [
            $this->createDelivery(),
            $this->createDelivery(),
            $this->createDelivery(),
        ];

        $this->runRecoveryCommand(2);

        $queuedCount = collect($deliveries)
            ->filter(fn (DeveloperWebhookDelivery $delivery) =>
                $delivery->fresh()->queued_at !== null
            )
            ->count();

        $this->assertSame(2, $queuedCount);

        Queue::assertPushed(
            DeliverDeveloperWebhookJob::class,
            2
        );
    }

    public function test_it_does_not_queue_the_same_delivery_twice_during_the_recovery_window(): void
    {
        $delivery = $this->createDelivery([
            'queued_at' => null,
        ]);

        $this->runRecoveryCommand();

        $firstQueuedAt = $delivery->fresh()->queued_at;

        $this->assertNotNull($firstQueuedAt);

        $this->runRecoveryCommand();

        $this->assertEquals(
            $firstQueuedAt->toDateTimeString(),
            $delivery->fresh()->queued_at->toDateTimeString()
        );

        Queue::assertPushed(
            DeliverDeveloperWebhookJob::class,
            1
        );
    }

    public function test_it_rejects_a_zero_batch_limit(): void
    {
        $this->artisan(self::COMMAND, [
            '--limit' => 0,
        ])->assertFailed();

        Queue::assertNothingPushed();
    }

    public function test_it_rejects_a_batch_limit_above_one_thousand(): void
    {
        $this->artisan(self::COMMAND, [
            '--limit' => 1001,
        ])->assertFailed();

        Queue::assertNothingPushed();
    }
}
