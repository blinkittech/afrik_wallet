<?php

namespace App\Middleware\Providers\Adapters\CamPay;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use App\Models\PayoutProviderConfiguration;
use Throwable;
use RuntimeException;

class CamPayApiClient
{
    public function identifier(): string
    {
        return 'campay';
    }

    public function countries(): array
    {
        return ['CM'];
    }

    public function currencies(): array
    {
        return ['XAF'];
    }

    public function operators(): array
    {
        return ['MTN', 'ORANGE'];
    }


    /**
     * Provider credentials are encrypted in payout_provider_configurations.settings.
     * Deployment environment values remain a backwards-compatible fallback for
     * existing installations and emergency secret-store overrides.
     */
    private function storedCredentials(): array
    {
        try {
            $configuration = PayoutProviderConfiguration::query()
                ->where('identifier', $this->identifier())
                ->first();

            $settings = $configuration?->settings;
            $credentials = is_array($settings) ? ($settings['credentials'] ?? []) : [];

            return is_array($credentials) ? $credentials : [];
        } catch (Throwable) {
            return [];
        }
    }

    private function credential(string $key): string
    {
        $stored = $this->storedCredentials();
        $value = $stored[$key] ?? config('services.campay.'.$key, '');

        return trim((string) $value);
    }

    private function baseUrl(): string
    {
        $url = trim((string) config('services.campay.base_url', 'https://campay.net/'));
        return rtrim($url, '/');
    }

    private function token(): string
    {
        $configuredToken = $this->credential('token');
        if ($configuredToken !== '') {
            return $configuredToken;
        }

        $username = $this->credential('username');
        $password = $this->credential('password');
        if ($username === '' || $password === '') {
            throw new RuntimeException('CamPay requires CAMPAY_TOKEN or both CAMPAY_USERNAME and CAMPAY_PASSWORD.');
        }

        return Cache::remember('campay:api-token:' . sha1($this->baseUrl() . '|' . $username . '|' . hash('sha256', $password)), now()->addMinutes(4), function () use ($username, $password) {
            $response = Http::acceptJson()
                ->asJson()
                ->timeout((int) config('services.campay.timeout', 15))
                ->post($this->baseUrl() . '/token/', [
                    'username' => $username,
                    'password' => $password,
                ]);
            $response->throw();
            $token = $response->json('token');

            if (! is_string($token) || $token === '') {
                throw new RuntimeException('CamPay authentication did not return an access token.');
            }

            return $token;
        });
    }

    private function request()
    {
        return Http::acceptJson()
            ->asJson()
            ->withToken($this->token(), 'Token')
            ->timeout((int) config('services.campay.timeout', 15));
    }

    /** Verify CamPay's HS256 webhook JWT without exposing its secret. */
    public function verifyWebhook(array $payload): bool
    {
        $secret = $this->credential('webhook_key');
        $jwt = $payload['signature'] ?? null;

        if ($secret === '' || ! is_string($jwt) || $jwt === '') {
            return false;
        }

        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return false;
        }

        [$encodedHeader, $encodedPayload, $encodedSignature] = $parts;
        $headerJson = $this->base64UrlDecode($encodedHeader);
        $claimsJson = $this->base64UrlDecode($encodedPayload);
        $signature = $this->base64UrlDecode($encodedSignature);

        if ($headerJson === null || $claimsJson === null || $signature === null) {
            return false;
        }

        $header = json_decode($headerJson, true);
        $claims = json_decode($claimsJson, true);
        if (! is_array($header) || ! is_array($claims) || ($header['alg'] ?? null) !== 'HS256') {
            return false;
        }

        $expected = hash_hmac('sha256', $encodedHeader . '.' . $encodedPayload, $secret, true);
        if (! hash_equals($expected, $signature)) {
            return false;
        }

        $now = time();
        if ((isset($claims['nbf']) && $now < (int) $claims['nbf'])
            || (isset($claims['exp']) && $now >= (int) $claims['exp'])) {
            return false;
        }

        return true;
    }

    private function base64UrlDecode(string $value): ?string
    {
        $value = strtr($value, '-_', '+/');
        $padding = strlen($value) % 4;
        if ($padding !== 0) {
            $value .= str_repeat('=', 4 - $padding);
        }
        $decoded = base64_decode($value, true);
        return $decoded === false ? null : $decoded;
    }


    /**
     * Map CamPay's API response to the stable fields consumed by Afrik.
     * Raw provider keys remain nested for support diagnostics, after sanitization
     * by the calling workflow.
     */
    public function normalizeResult(array $response): array
    {
        return [
            'provider' => $this->identifier(),
            'status' => strtoupper(trim((string) ($response['status'] ?? ''))),
            'currency' => strtoupper(trim((string) ($response['currency'] ?? ''))),
            'external_reference' => (string) ($response['external_reference'] ?? ''),
            'reference' => isset($response['reference']) ? (string) $response['reference'] : null,
            'to' => isset($response['to']) ? (string) $response['to'] : (isset($response['phone_number']) ? (string) $response['phone_number'] : null),
            'operator' => isset($response['operator']) ? strtoupper((string) $response['operator']) : null,
            'amount' => $response['amount'] ?? $response['recipient_amount'] ?? null,
            'raw' => $response,
        ];
    }

    /** Normalize a verified CamPay webhook payload for the shared handler. */
    public function normalizeWebhook(array $payload): array
    {
        $event = $this->normalizeResult($payload);
        unset($event['raw']['signature']);
        return $event;
    }

    /** Configuration-only diagnostics. This method performs no network request. */
    public function diagnostics(): array
    {
        $tokenConfigured = $this->credential('token') !== '';
        $credentialsConfigured = $tokenConfigured || (
            $this->credential('username') !== ''
            && $this->credential('password') !== ''
        );
        $webhookConfigured = $this->credential('webhook_key') !== '';

        return [
            'credentials_configured' => $credentialsConfigured,
            'webhook_verification_configured' => $webhookConfigured,
            'provider_reachability_verified' => false,
            'countries' => $this->countries(),
            'currencies' => $this->currencies(),
            'operators' => $this->operators(),
        ];
    }

    public function submit(array $transfer): array
    {
        $response = $this->request()->post($this->baseUrl() . '/withdraw/', [
            'amount' => (string) $transfer['amount'],
            'currency' => (string) $transfer['currency'],
            'to' => $transfer['recipient'],
            'description' => $transfer['description'],
            'external_reference' => $transfer['external_reference'],
        ]);
        $response->throw();
        return $response->json() ?? [];
    }

    public function status(string $providerReference): array
    {
        $response = $this->request()->get(
            $this->baseUrl() . '/transaction/' . rawurlencode($providerReference) . '/'
        );
        $response->throw();
        return $response->json() ?? [];
    }
}
