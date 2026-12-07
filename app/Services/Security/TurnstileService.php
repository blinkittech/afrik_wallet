<?php

namespace App\Services\Security;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

class TurnstileService
{
    /**
     * Verify a Cloudflare Turnstile token for a specific authentication action.
     *
     * Tokens are single-use and expire after five minutes. Do not retry a
     * failed/ambiguous Siteverify request with the same token.
     */
    public function verify(?string $token, string $expectedAction, ?string $remoteIp = null): bool
    {
        $secret = (string) config('services.turnstile.secret_key');
        $siteKey = (string) config('services.turnstile.site_key');

        if ($secret === '' || $siteKey === '' || ! is_string($token) || trim($token) === '') {
            return false;
        }

        $payload = [
            'secret' => $secret,
            'response' => $token,
            'idempotency_key' => (string) Str::uuid(),
        ];

        if ($remoteIp) {
            $payload['remoteip'] = $remoteIp;
        }

        try {
            $response = Http::asForm()
                ->acceptJson()
                ->timeout((int) config('services.turnstile.timeout', 8))
                ->post('https://challenges.cloudflare.com/turnstile/v0/siteverify', $payload);

            if (! $response->successful()) {
                return false;
            }

            $result = $response->json();

            if (! is_array($result) || ($result['success'] ?? false) !== true) {
                return false;
            }

            $hostname = strtolower((string) ($result['hostname'] ?? ''));
            $action = (string) ($result['action'] ?? '');

            $allowedHostnames = config('services.turnstile.allowed_hostnames', []);

            if (! is_array($allowedHostnames) || $allowedHostnames === []) {
                return false;
            }

            $allowedHostnames = array_map(
                static fn ($host) => strtolower(trim((string) $host)),
                $allowedHostnames
            );

            return $hostname !== ''
                && in_array($hostname, $allowedHostnames, true)
                && hash_equals($expectedAction, $action);
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }
}
