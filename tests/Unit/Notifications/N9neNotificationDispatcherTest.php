<?php

namespace Tests\Unit\Middleware\Notifications;

use App\Middleware\Notifications\N9neNotificationDispatcher;
use App\Models\BitcoinNotificationEvent;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class N9neNotificationDispatcherTest extends TestCase
{
    public function test_it_sends_a_signed_canonical_event_to_the_single_n9ne_endpoint(): void
    {
        config([
            'services.n9ne.url' => 'https://n9ne.example',
            'services.n9ne.notification_secret' => 'test-shared-secret',
            'services.n9ne.notification_timeout' => 12,
        ]);

        Http::fake([
            'https://n9ne.example/api/internal/notifications/dispatch' => Http::response([
                'accepted' => true,
            ], 202),
        ]);

        $user = (new User())->forceFill([
            'uuid' => '11111111-1111-4111-8111-111111111111',
            'email' => 'verified@example.test',
            'email_verified_at' => now(),
        ]);

        $event = (new BitcoinNotificationEvent())->forceFill([
            'event_key' => 'bitcoin-deposit-credited:123',
            'event_type' => 'deposit_credited',
            'subject_type' => 'App\\Models\\BitcoinTransaction',
            'subject_id' => '123',
            'payload' => ['txid' => 'abc123', 'amount_sats' => 25000],
            'created_at' => now(),
        ]);
        $event->setRelation('user', $user);

        app(N9neNotificationDispatcher::class)->dispatch($event);

        Http::assertSent(function (Request $request): bool {
            $data = $request->data();
            $timestamp = $request->header('X-AFRIK-Timestamp')[0] ?? '';
            $signature = $request->header('X-AFRIK-Signature')[0] ?? '';
            $expected = 'sha256=' . hash_hmac(
                'sha256',
                $timestamp . '.' . $request->body(),
                'test-shared-secret',
            );

            return $request->url() === 'https://n9ne.example/api/internal/notifications/dispatch'
                && $request->method() === 'POST'
                && ($data['event_type'] ?? null) === 'btc.deposit.credited'
                && ($data['event_id'] ?? null) === 'bitcoin-deposit-credited:123'
                && ($data['recipient']['email'] ?? null) === 'verified@example.test'
                && ($data['recipient']['email_verified'] ?? false) === true
                && $request->header('Idempotency-Key')[0] === 'bitcoin-deposit-credited:123'
                && hash_equals($expected, $signature);
        });
    }

    public function test_it_refuses_to_dispatch_without_the_shared_secret(): void
    {
        config([
            'services.n9ne.url' => 'https://n9ne.example',
            'services.n9ne.notification_secret' => null,
        ]);

        $user = (new User())->forceFill([
            'uuid' => '11111111-1111-4111-8111-111111111111',
            'email' => 'verified@example.test',
            'email_verified_at' => now(),
        ]);

        $event = (new BitcoinNotificationEvent())->forceFill([
            'event_key' => 'lightning-payment:1',
            'event_type' => 'lightning.payment.received',
            'payload' => [],
        ]);
        $event->setRelation('user', $user);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('N9NE notification dispatch URL or shared secret is not configured.');

        app(N9neNotificationDispatcher::class)->dispatch($event);
    }

    public function test_it_treats_non_successful_n9ne_responses_as_retryable_failures(): void
    {
        config([
            'services.n9ne.url' => 'https://n9ne.example',
            'services.n9ne.notification_secret' => 'test-shared-secret',
        ]);

        Http::fake([
            'https://n9ne.example/api/internal/notifications/dispatch' => Http::response([], 503),
        ]);

        $user = (new User())->forceFill([
            'uuid' => '11111111-1111-4111-8111-111111111111',
            'email' => 'verified@example.test',
            'email_verified_at' => now(),
        ]);

        $event = (new BitcoinNotificationEvent())->forceFill([
            'event_key' => 'lightning-payment:1',
            'event_type' => 'lightning.payment.received',
            'payload' => [],
        ]);
        $event->setRelation('user', $user);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('N9NE notification dispatch was not acknowledged. HTTP 503.');

        app(N9neNotificationDispatcher::class)->dispatch($event);
    }

    public function test_it_retries_a_success_status_that_does_not_acknowledge_acceptance(): void
    {
        config([
            'services.n9ne.url' => 'https://n9ne.example',
            'services.n9ne.notification_secret' => 'test-shared-secret',
        ]);

        Http::fake([
            'https://n9ne.example/api/internal/notifications/dispatch' => Http::response([
                'accepted' => false,
                'error' => 'notification_dispatch_not_configured',
            ], 200),
        ]);

        $user = (new User())->forceFill([
            'uuid' => '11111111-1111-4111-8111-111111111111',
            'email' => 'verified@example.test',
            'email_verified_at' => now(),
        ]);

        $event = (new BitcoinNotificationEvent())->forceFill([
            'event_key' => 'lightning-payment-unaccepted:1',
            'event_type' => 'lightning.payment.received',
            'payload' => [],
        ]);
        $event->setRelation('user', $user);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('N9NE notification dispatch was not acknowledged. HTTP 200 (notification_dispatch_not_configured).');

        app(N9neNotificationDispatcher::class)->dispatch($event);
    }

}
