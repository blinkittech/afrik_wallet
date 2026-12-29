<?php

namespace App\Middleware\Notifications;

use App\Models\BitcoinNotificationEvent;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class N9neNotificationDispatcher
{
    /**
     * Send one signed, idempotent notification event to N9NE.
     *
     * AFRIK retains ownership of the durable outbox and retries. N9NE owns
     * presentation and delivery through its single internal dispatch endpoint.
     */
    public function dispatch(BitcoinNotificationEvent $event): void
    {
        $baseUrl = rtrim((string) config('services.n9ne.url'), '/');
        $path = '/api/internal/notifications/dispatch';
        $secret = (string) config('services.n9ne.notification_secret');

        if ($baseUrl === '' || $secret === '') {
            throw new RuntimeException('N9NE notification dispatch URL or shared secret is not configured.');
        }

        $urlParts = parse_url($baseUrl);
        if (! is_array($urlParts)) {
            throw new RuntimeException('N9NE notification dispatch URL is invalid.');
        }

        $host = strtolower((string) ($urlParts['host'] ?? ''));
        $isLoopback = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
        if (! $isLoopback && strtolower((string) ($urlParts['scheme'] ?? '')) !== 'https') {
            throw new RuntimeException('N9NE notification dispatch must use HTTPS outside loopback development.');
        }

        $user = $event->user;
        if (! $user || ! $user->email || ! $user->email_verified_at) {
            throw new RuntimeException('Notification recipient has no verified email address.');
        }

        $body = [
            'event_id' => (string) $event->event_key,
            'event_type' => $this->canonicalEventType((string) $event->event_type),
            'source' => 'afrik',
            'occurred_at' => optional($event->created_at)->toIso8601String() ?? now()->toIso8601String(),
            'recipient' => [
                'user_id' => (string) $user->uuid,
                'email' => (string) $user->email,
                'email_verified' => true,
            ],
            'subject' => [
                'type' => $event->subject_type,
                'id' => $event->subject_id,
            ],
            'data' => $event->payload ?? [],
        ];

        $json = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $timestamp = (string) now()->timestamp;
        $signature = hash_hmac('sha256', $timestamp . '.' . $json, $secret);

        $response = Http::connectTimeout(5)
            ->timeout((int) config('services.n9ne.notification_timeout', 15))
            ->withHeaders([
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
                'X-AFRIK-Timestamp' => $timestamp,
                'X-AFRIK-Signature' => 'sha256=' . $signature,
                'Idempotency-Key' => (string) $event->event_key,
            ])
            ->withBody($json, 'application/json')
            ->post($baseUrl . $path);

        $acknowledged = $response->json('accepted');
        if (! $response->successful() || $acknowledged !== true) {
            $remoteError = $response->json('error');
            $remoteError = is_string($remoteError) && preg_match('/^[a-z0-9_]{1,80}$/', $remoteError)
                ? ' (' . $remoteError . ')'
                : '';

            throw new RuntimeException(
                'N9NE notification dispatch was not acknowledged. HTTP ' . $response->status() . $remoteError . '.'
            );
        }
    }

    private function canonicalEventType(string $eventType): string
    {
        return match ($eventType) {
            'deposit_credited' => 'btc.deposit.credited',
            'payout_broadcast' => 'btc.payout.broadcast',
            'payout_confirmed' => 'btc.payout.confirmed',
            'payout_failed' => 'btc.payout.failed',
            default => $eventType,
        };
    }
}
