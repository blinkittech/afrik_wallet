<?php

namespace Tests\Feature;

use App\Models\DeveloperAccount;
use App\Models\DeveloperWebhook;
use App\Models\DeveloperWebhookDelivery;
use App\Models\User;
use App\Services\Developer\DeveloperWebhookDeliveryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class DeveloperWebhookDeliveryServiceTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_URL = 'https://hooks.example.com/afrik';

    private const TEST_SECRET = 'whsec_test_example_secret';

    /**
     * A successful HTTP response marks the delivery as delivered.
     */
    public function test_successful_delivery_records_response_and_timestamp(): void
    {
        ['delivery' => $delivery, 'webhook' => $webhook] =
            $this->createDelivery();

        Http::fake([
            '*' => Http::response('accepted', 200),
        ]);

        $this->deliveryService()->deliver($delivery, 1);

        $delivery->refresh();
        $webhook->refresh();

        $this->assertSame(
            DeveloperWebhookDelivery::STATUS_DELIVERED,
            $delivery->status
        );

        $this->assertSame(1, $delivery->attempts);
        $this->assertSame(200, $delivery->last_http_status);
        $this->assertSame('accepted', $delivery->last_response_body);
        $this->assertNull($delivery->last_error);
        $this->assertNotNull($delivery->delivered_at);
        $this->assertNotNull($webhook->last_delivered_at);
        $this->assertNull($delivery->next_attempt_at);

        Http::assertSentCount(1);
    }

    /**
     * The outgoing request must contain a valid HMAC-SHA256 signature.
     */
    public function test_delivery_contains_a_valid_hmac_signature(): void
    {
        ['delivery' => $delivery] = $this->createDelivery();

        Http::fake([
            '*' => Http::response('accepted', 200),
        ]);

        $this->deliveryService()->deliver($delivery, 1);

        Http::assertSent(function (Request $request) use ($delivery): bool {
            $timestamp = $request->header(
                'AFRIK-Webhook-Timestamp'
            )[0] ?? null;

            $signature = $request->header(
                'AFRIK-Webhook-Signature'
            )[0] ?? null;

            if (! is_string($timestamp) || ! is_string($signature)) {
                return false;
            }

            $expectedSignature = 'v1=' . hash_hmac(
                'sha256',
                $timestamp . '.' . $request->body(),
                self::TEST_SECRET
            );

            return $request->method() === 'POST'
                && $request->url() === self::TEST_URL
                && $request->hasHeader('AFRIK-Webhook-ID')
                && $request->hasHeader('AFRIK-Webhook-Type')
                && $request->hasHeader('AFRIK-Webhook-Network')
                && $request->hasHeader('Content-Type')
                && hash_equals($expectedSignature, $signature);
        });
    }

    /**
     * A failed HTTP response schedules another attempt.
     */
    public function test_failed_http_response_schedules_a_retry(): void
    {
        ['delivery' => $delivery] = $this->createDelivery();

        Http::fake([
            '*' => Http::response('temporarily unavailable', 503),
        ]);

        $before = now();

        try {
            $this->deliveryService()->deliver($delivery, 1);

            $this->fail('Expected the failed HTTP response to throw.');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'Webhook endpoint returned HTTP 503',
                $exception->getMessage()
            );
        }

        $delivery->refresh();

        $this->assertSame(
            DeveloperWebhookDelivery::STATUS_PENDING,
            $delivery->status
        );

        $this->assertSame(1, $delivery->attempts);
        $this->assertNull($delivery->last_http_status);
        $this->assertNotNull($delivery->last_error);
        $this->assertNotNull($delivery->next_attempt_at);

        $this->assertTrue(
            $delivery->next_attempt_at->greaterThan($before)
        );

        Http::assertSentCount(1);
    }

    /**
     * Exhausted deliveries are permanently marked as failed.
     */
    public function test_delivery_is_failed_after_maximum_attempts(): void
    {
        ['delivery' => $delivery] = $this->createDelivery([
            'attempts' => 4,
            'max_attempts' => 5,
        ]);

        Http::fake([
            '*' => Http::response('server error', 500),
        ]);

        // The fifth attempt must not throw another retry exception.
        $this->deliveryService()->deliver($delivery, 5);

        $delivery->refresh();

        $this->assertSame(
            DeveloperWebhookDelivery::STATUS_FAILED,
            $delivery->status
        );

        $this->assertSame(5, $delivery->attempts);
        $this->assertNotNull($delivery->last_error);
        $this->assertNull($delivery->next_attempt_at);

        Http::assertSentCount(1);
    }

    /**
     * Disabled webhook endpoints must never receive deliveries.
     */
    public function test_disabled_webhook_is_permanently_rejected(): void
    {
        [
            'delivery' => $delivery,
        ] = $this->createDelivery(
            [],
            ['is_active' => false]
        );

        Http::fake();

        $this->deliveryService()->deliver($delivery, 1);

        $delivery->refresh();

        $this->assertSame(
            DeveloperWebhookDelivery::STATUS_FAILED,
            $delivery->status
        );

        $this->assertStringContainsString(
            'disabled',
            strtolower($delivery->last_error)
        );

        Http::assertNothingSent();
    }

    /**
     * Suspended developer accounts must not receive webhook deliveries.
     */
    public function test_suspended_developer_account_is_rejected(): void
    {
        [
            'delivery' => $delivery,
        ] = $this->createDelivery(
            [],
            [],
            ['status' => DeveloperAccount::STATUS_SUSPENDED]
        );

        Http::fake();

        $this->deliveryService()->deliver($delivery, 1);

        $delivery->refresh();

        $this->assertSame(
            DeveloperWebhookDelivery::STATUS_FAILED,
            $delivery->status
        );

        $this->assertStringContainsString(
            'not active',
            strtolower($delivery->last_error)
        );

        Http::assertNothingSent();
    }

    /**
     * A delivery cannot use a different network from its endpoint.
     */
    public function test_network_mismatch_is_permanently_rejected(): void
    {
        [
            'delivery' => $delivery,
        ] = $this->createDelivery([
            'network' => DeveloperWebhook::NETWORK_LIVE,
        ]);

        Http::fake();

        $this->deliveryService()->deliver($delivery, 1);

        $delivery->refresh();

        $this->assertSame(
            DeveloperWebhookDelivery::STATUS_FAILED,
            $delivery->status
        );

        $this->assertStringContainsString(
            'network does not match',
            strtolower($delivery->last_error)
        );

        Http::assertNothingSent();
    }

    /**
     * Live webhook delivery requires approved live access.
     */
    public function test_unapproved_live_webhook_is_rejected(): void
    {
        [
            'delivery' => $delivery,
        ] = $this->createDelivery(
            ['network' => DeveloperWebhook::NETWORK_LIVE],
            ['network' => DeveloperWebhook::NETWORK_LIVE],
            ['live_access_status' => 'not_requested']
        );

        Http::fake();

        $this->deliveryService()->deliver($delivery, 1);

        $delivery->refresh();

        $this->assertSame(
            DeveloperWebhookDelivery::STATUS_FAILED,
            $delivery->status
        );

        $this->assertStringContainsString(
            'no longer approved',
            strtolower($delivery->last_error)
        );

        Http::assertNothingSent();
    }

    /**
     * Unsafe destination URLs must be rejected before an HTTP request.
     */
    public function test_unsafe_destination_urls_are_rejected(): void
    {
        $unsafeUrls = [
            'http://hooks.example.com/afrik',
            'https://127.0.0.1/afrik',
            'https://hooks.localhost/afrik',
            'https://hooks.example.com:8443/afrik',
            'https://user:password@hooks.example.com/afrik',
        ];

        Http::fake();

        foreach ($unsafeUrls as $url) {
            ['delivery' => $delivery] = $this->createDelivery(
                ['webhook_url' => $url]
            );

            // Use the real resolver for URL validation.
            app(DeveloperWebhookDeliveryService::class)
                ->deliver($delivery, 1);

            $delivery->refresh();

            $this->assertSame(
                DeveloperWebhookDelivery::STATUS_FAILED,
                $delivery->status,
                'Unsafe URL was not rejected: ' . $url
            );
        }

        Http::assertNothingSent();
    }

    /**
     * Repeated execution must not resend a completed delivery.
     */
    public function test_already_delivered_event_is_not_sent_again(): void
    {
        [
            'delivery' => $delivery,
        ] = $this->createDelivery([
            'status' => DeveloperWebhookDelivery::STATUS_DELIVERED,
            'attempts' => 1,
            'delivered_at' => now(),
        ]);

        Http::fake();

        $this->deliveryService()->deliver($delivery, 2);

        $delivery->refresh();

        $this->assertSame(
            DeveloperWebhookDelivery::STATUS_DELIVERED,
            $delivery->status
        );

        $this->assertSame(1, $delivery->attempts);

        Http::assertNothingSent();
    }

    /**
     * A currently processing delivery must not be claimed twice.
     */
    public function test_recently_processing_delivery_is_not_claimed_again(): void
    {
        [
            'delivery' => $delivery,
        ] = $this->createDelivery([
            'status' => 'processing',
            'attempts' => 1,
            'last_attempt_at' => now(),
        ]);

        Http::fake();

        $this->deliveryService()->deliver($delivery, 2);

        $delivery->refresh();

        $this->assertSame('processing', $delivery->status);
        $this->assertSame(1, $delivery->attempts);

        Http::assertNothingSent();
    }

    /**
     * An abandoned processing delivery can be reclaimed after the stale
     * processing threshold.
     */
    public function test_stale_processing_delivery_can_be_reclaimed(): void
    {
        [
            'delivery' => $delivery,
        ] = $this->createDelivery([
            'status' => 'processing',
            'attempts' => 1,
            'last_attempt_at' => now()->subMinutes(2),
        ]);

        Http::fake([
            '*' => Http::response('accepted', 200),
        ]);

        $this->deliveryService()->deliver($delivery, 2);

        $delivery->refresh();

        $this->assertSame(
            DeveloperWebhookDelivery::STATUS_DELIVERED,
            $delivery->status
        );

        $this->assertSame(2, $delivery->attempts);

        Http::assertSentCount(1);
    }

    /**
     * Create a developer account, webhook endpoint and delivery.
     */
    private function createDelivery(
        array $deliveryOverrides = [],
        array $webhookOverrides = [],
        array $accountOverrides = []
    ): array {
        $user = User::factory()->create();

        $account = DeveloperAccount::create(array_merge([
            'user_id' => $user->getKey(),
            'status' => DeveloperAccount::STATUS_ACTIVE,
            'activated_at' => now(),
            'live_access_status' => 'not_requested',
        ], $accountOverrides));

        $webhook = DeveloperWebhook::create(array_merge([
            'developer_account_id' => $account->id,
            'name' => 'Webhook delivery test',
            'url' => self::TEST_URL,
            'network' => DeveloperWebhook::NETWORK_TEST,
            'signing_secret' => self::TEST_SECRET,
            'events' => [
                'wallet.deposit.confirmed',
            ],
            'is_active' => true,
        ], $webhookOverrides));

        $delivery = DeveloperWebhookDelivery::create(array_merge([
            'webhook_id' => $webhook->id,
            'event_type' => 'wallet.deposit.confirmed',
            'network' => $webhook->network,
            'webhook_url' => $webhook->url,
            'payload' => [
                'id' => 'test-event-' . uniqid(),
                'type' => 'wallet.deposit.confirmed',
                'created_at' => now()->toIso8601String(),
                'livemode' => $webhook->network === 'main',
                'data' => [
                    'object' => [
                        'id' => '123',
                        'txid' => str_repeat('a', 64),
                        'vout' => 0,
                        'amount_sats' => 150000,
                        'network' => 'testnet4',
                        'confirmations' => 6,
                        'credited_at' => now()->toIso8601String(),
                    ],
                ],
            ],
            'status' => DeveloperWebhookDelivery::STATUS_PENDING,
            'attempts' => 0,
            'max_attempts' => 5,
        ], $deliveryOverrides));

        return compact(
            'user',
            'account',
            'webhook',
            'delivery'
        );
    }

    /**
     * Use a controlled public destination in HTTP delivery tests.
     *
     * Laravel's HTTP fake intercepts the request, so no outbound
     * HTTP connection is made.
     */
    private function deliveryService(): DeveloperWebhookDeliveryService
    {
        return new class extends DeveloperWebhookDeliveryService {
            protected function resolvePublicDestination(string $url): array
            {
                return [
                    'host' => (string) parse_url($url, PHP_URL_HOST),
                    'ip' => '93.184.216.34',
                ];
            }
        };
    }
}
