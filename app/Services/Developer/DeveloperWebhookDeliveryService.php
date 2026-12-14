<?php

namespace App\Services\Developer;

use App\Models\DeveloperWebhook;
use App\Models\DeveloperWebhookDelivery;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class DeveloperWebhookDeliveryService
{
    private const MAX_RESPONSE_LENGTH = 5000;

    private const RETRY_DELAYS = [
        30,
        120,
        300,
        900,
    ];

    private const STALE_PROCESSING_SECONDS = 90;

    public function deliver(
        DeveloperWebhookDelivery $delivery,
        int $jobAttempt
    ): void {
        $claimedDelivery = DB::transaction(function () use ($delivery) {
            $locked = DeveloperWebhookDelivery::query()
                ->lockForUpdate()
                ->find($delivery->id);

            if (! $locked || $locked->isDelivered() || $locked->isFailed()) {
                return null;
            }

            if ($locked->isProcessing()) {
                $stale = $locked->last_attempt_at
                    && $locked->last_attempt_at->lt(
                        now()->subSeconds(self::STALE_PROCESSING_SECONDS)
                    );

                if (! $stale) {
                    return null;
                }
            }

            if ($locked->attempts >= $locked->max_attempts) {
                $locked->update([
                    'status' => DeveloperWebhookDelivery::STATUS_FAILED,
                    'next_attempt_at' => null,
                    'last_error' => 'Webhook delivery exhausted its retry attempts.',
                ]);

                return null;
            }

            $locked->update([
                'status' => DeveloperWebhookDelivery::STATUS_PROCESSING,
                'attempts' => $locked->attempts + 1,
                'last_attempt_at' => now(),
                'next_attempt_at' => null,
                'last_http_status' => null,
                'last_response_body' => null,
                'last_error' => null,
            ]);

            return $locked;
        });

        if (! $claimedDelivery) {
            return;
        }

        $delivery = $claimedDelivery->fresh()->load(['webhook.developerAccount', 'webhook.app']);

        $webhook = $delivery->webhook;

        if (! $webhook) {
            $this->failPermanently(
                $delivery,
                'The webhook endpoint no longer exists.'
            );

            return;
        }

        $account = $webhook->developerAccount;

        if (! $webhook->isActive()) {
            $this->failPermanently($delivery, 'The webhook endpoint is disabled.');
            return;
        }

        if ($webhook->developer_app_id !== null && (! $webhook->app || ! $webhook->app->isUsable())) {
            $this->failPermanently($delivery, 'The application associated with this webhook is inactive.');
            return;
        }

        if (! $account || ! $account->isActive()) {
            $this->failPermanently($delivery, 'The developer account is not active.');
            return;
        }

        if ($delivery->network !== $webhook->network) {
            $this->failPermanently(
                $delivery,
                'Webhook delivery network does not match the endpoint network.'
            );

            return;
        }

        if (! $webhook->subscribesTo($delivery->event_type)) {
            $this->failPermanently(
                $delivery,
                'The webhook endpoint is not subscribed to this event.'
            );

            return;
        }

        if ($webhook->isLive() && ! $account->canUseLiveApi()) {
            $this->failPermanently(
                $delivery,
                'Live webhook access is no longer approved.'
            );

            return;
        }

        try {
            $destinationUrl = $delivery->webhook_url ?: $webhook->url;

            $destination = $this->resolvePublicDestination($destinationUrl);

            $timestamp = (string) now()->timestamp;

            $payload = json_encode(
                $delivery->payload,
                JSON_UNESCAPED_SLASHES
                    | JSON_UNESCAPED_UNICODE
                    | JSON_THROW_ON_ERROR
            );

            $signature = hash_hmac(
                'sha256',
                $timestamp . '.' . $payload,
                $webhook->signing_secret
            );

            $resolvedIp = str_contains($destination['ip'], ':')
                ? '[' . $destination['ip'] . ']'
                : $destination['ip'];

            $resolveEntry = sprintf(
                '%s:443:%s',
                $destination['host'],
                $resolvedIp
            );

            $response = Http::withOptions([
                'allow_redirects' => false,
                'verify' => true,
                'curl' => [
                    CURLOPT_RESOLVE => [$resolveEntry],
                    CURLOPT_PROXY => '',
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_MAXREDIRS => 0,
                ],
            ])
                ->connectTimeout(5)
                ->timeout(15)
                ->withHeaders([
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                    'User-Agent' => 'AFRIK-Webhooks/1.0',
                    'AFRIK-Webhook-ID' => $delivery->event_id,
                    'AFRIK-Webhook-Type' => $delivery->event_type,
                    'AFRIK-Webhook-Network' => $delivery->network,
                    'AFRIK-Webhook-Timestamp' => $timestamp,
                    'AFRIK-Webhook-Signature' => 'v1=' . $signature,
                ])
                ->withBody($payload, 'application/json')
                ->post($destinationUrl);

            if ($response->successful()) {
                $this->recordSuccessfulResponse(
                    $delivery,
                    $webhook,
                    $response
                );

                return;
            }

            throw new RuntimeException(
                'Webhook endpoint returned HTTP ' . $response->status()
            );
        } catch (InvalidArgumentException $exception) {
            $this->failPermanently(
                $delivery,
                $exception->getMessage()
            );

            return;
        } catch (Throwable $exception) {
            $this->handleRetryOrFailure($delivery, $exception);

            if ($delivery->attempts < $delivery->max_attempts) {
                throw $exception;
            }
        }
    }

    protected function resolvePublicDestination(string $url): array
    {
        if (! extension_loaded('curl')) {
            throw new RuntimeException(
                'The PHP cURL extension is required for secure webhook delivery.'
            );
        }

        if (! filter_var($url, FILTER_VALIDATE_URL)) {
            throw new InvalidArgumentException('Invalid webhook destination URL.');
        }

        $parts = parse_url($url);

        if (! is_array($parts)) {
            throw new InvalidArgumentException('Invalid webhook destination URL.');
        }

        $host = strtolower(rtrim((string) ($parts['host'] ?? ''), '.'));

        if (
            strtolower($parts['scheme'] ?? '') !== 'https'
            || $host === ''
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['fragment'])
        ) {
            throw new InvalidArgumentException(
                'Webhook destinations must use valid HTTPS URLs without embedded credentials or fragments.'
            );
        }

        if (isset($parts['port']) && $parts['port'] !== 443) {
            throw new InvalidArgumentException(
                'Webhook destinations must use HTTPS port 443.'
            );
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            throw new InvalidArgumentException(
                'Webhook destinations must use public domain names, not literal IP addresses.'
            );
        }

        if (
            ! preg_match(
                '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\.(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?))*$/',
                $host
            )
        ) {
            throw new InvalidArgumentException(
                'Webhook destination must use a valid ASCII domain name.'
            );
        }

        $blockedHosts = [
            'localhost',
            'localhost.localdomain',
            'metadata.google.internal',
        ];

        if (
            in_array($host, $blockedHosts, true)
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal')
            || str_ends_with($host, '.test')
            || str_ends_with($host, '.invalid')
            || str_ends_with($host, '.example')
        ) {
            throw new InvalidArgumentException(
                'Private and reserved hostnames are not allowed.'
            );
        }

        $records = @dns_get_record($host, DNS_A | DNS_AAAA);

        if (! is_array($records) || empty($records)) {
            throw new RuntimeException(
                'Unable to resolve the webhook destination hostname.'
            );
        }

        $addresses = [];

        foreach ($records as $record) {
            $ip = $record['ip'] ?? $record['ipv6'] ?? null;

            if (! is_string($ip)) {
                continue;
            }

            if (
                filter_var(
                    $ip,
                    FILTER_VALIDATE_IP,
                    FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
                ) === false
            ) {
                throw new InvalidArgumentException(
                    'Webhook hostname resolves to a private or reserved IP address.'
                );
            }

            $addresses[] = $ip;
        }

        $addresses = array_values(array_unique($addresses));

        if (empty($addresses)) {
            throw new RuntimeException(
                'No usable public IP address was found for the webhook hostname.'
            );
        }

        return [
            'host' => $host,
            'ip' => $addresses[0],
        ];
    }

    private function recordSuccessfulResponse(
        DeveloperWebhookDelivery $delivery,
        DeveloperWebhook $webhook,
        Response $response
    ): void {
        DB::transaction(function () use (
            $delivery,
            $webhook,
            $response
        ): void {
            $lockedDelivery = DeveloperWebhookDelivery::query()
                ->lockForUpdate()
                ->find($delivery->id);

            if (! $lockedDelivery || $lockedDelivery->isDelivered()) {
                return;
            }

            $lockedDelivery->update([
                'status' => DeveloperWebhookDelivery::STATUS_DELIVERED,
                'last_http_status' => $response->status(),
                'last_response_body' => mb_substr(
                    $response->body(),
                    0,
                    self::MAX_RESPONSE_LENGTH
                ),
                'last_error' => null,
                'delivered_at' => now(),
                'next_attempt_at' => null,
            ]);

            $webhook->update([
                'last_delivered_at' => now(),
            ]);
        });
    }

    private function handleRetryOrFailure(
        DeveloperWebhookDelivery $delivery,
        Throwable $exception
    ): void {
        $attempt = (int) $delivery->attempts;
        $maxAttempts = (int) $delivery->max_attempts;

        $exhausted = $attempt >= $maxAttempts;

        $delay = self::RETRY_DELAYS[
            min(max($attempt - 1, 0), count(self::RETRY_DELAYS) - 1)
        ];

        $delivery->update([
            'status' => $exhausted
                ? DeveloperWebhookDelivery::STATUS_FAILED
                : DeveloperWebhookDelivery::STATUS_PENDING,
            'last_error' => mb_substr(
                $exception->getMessage(),
                0,
                2000
            ),
            'next_attempt_at' => $exhausted
                ? null
                : now()->addSeconds($delay),
        ]);
    }

    private function failPermanently(
        DeveloperWebhookDelivery $delivery,
        string $reason
    ): void {
        $delivery->update([
            'status' => DeveloperWebhookDelivery::STATUS_FAILED,
            'last_error' => mb_substr($reason, 0, 2000),
            'next_attempt_at' => null,
        ]);
    }
}
