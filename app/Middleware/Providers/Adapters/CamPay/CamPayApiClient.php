<?php

namespace App\Middleware\Providers\Adapters\CamPay;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use App\Models\PayoutProviderConfiguration;
use App\Models\PayoutProviderEnvironment;
use App\Models\PayoutTransaction;
use Illuminate\Support\Facades\DB;
use App\Services\Payouts\PayoutProviderEnvironmentResolver;
use Throwable;
use RuntimeException;

class CamPayApiClient
{
    public function __construct(private readonly PayoutProviderEnvironmentResolver $environments) {}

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
     * Environment-scoped settings are authoritative. Legacy provider-level
     * credentials and deployment secrets remain a migration fallback only.
     */
    private function environmentSettings(?string $environment = null): array
    {
        try {
            $resolved = $this->environments->resolve($this->identifier(), $environment);
            $selectedEnvironment = strtolower((string) ($resolved['environment'] ?? $environment ?? ''));
            if ($selectedEnvironment === 'production') {
                $record = PayoutProviderEnvironment::query()
                    ->where('provider_identifier', $this->identifier())
                    ->where('environment', 'production')
                    ->first();
                if ($record) {
                    $deployment = CamPayEnvironmentConfiguration::resolve($record);
                    return [
                        'provider' => $this->identifier(),
                        'environment' => 'production',
                        'base_url' => $deployment['base_url'],
                        'settings' => $deployment['settings'],
                    ];
                }
            }
            return $resolved;
        } catch (RuntimeException $exception) {
            if ($environment !== null || PayoutProviderEnvironment::query()->where('provider_identifier', $this->identifier())->exists()) {
                throw $exception;
            }
            return [
                'provider' => $this->identifier(),
                'environment' => 'legacy',
                'base_url' => config('services.campay.base_url', 'https://www.campay.net/'),
                'settings' => [],
            ];
        }
    }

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

    private function credential(string $key, ?string $environment = null): string
    {
        $resolved = $this->environmentSettings($environment);
        $settings = is_array($resolved['settings'] ?? null) ? $resolved['settings'] : [];
        if (strtolower((string) ($resolved['environment'] ?? '')) === 'production') {
            return trim((string) ($settings[$key] ?? ''));
        }
        $stored = $this->storedCredentials();
        $value = $settings[$key] ?? $stored[$key] ?? config('services.campay.'.$key, '');
        return trim((string) $value);
    }

    private function baseUrl(?string $environment = null): string
    {
        $resolved = $this->environmentSettings($environment);
        $url = trim((string) ($resolved['base_url'] ?? config('services.campay.base_url', 'https://www.campay.net/')));
        if ($url === '') $url = 'https://www.campay.net/';
        if (! str_starts_with(strtolower($url), 'https://')) {
            throw new RuntimeException('CamPay API endpoint must use HTTPS.');
        }
        return rtrim($url, '/');
    }

    private function token(?string $environment = null): string
    {
        $configuredToken = $this->credential('token', $environment);
        if ($configuredToken !== '') {
            return $configuredToken;
        }

        $username = $this->credential('username', $environment);
        $password = $this->credential('password', $environment);
        if ($username === '' || $password === '') {
            throw new RuntimeException('CamPay requires CAMPAY_TOKEN or both CAMPAY_USERNAME and CAMPAY_PASSWORD.');
        }

        return Cache::remember('campay:api-token:' . sha1($this->baseUrl($environment) . '|' . ($environment ?? 'active') . '|' . $username . '|' . hash('sha256', $password)), now()->addMinutes(4), function () use ($username, $password, $environment) {
            $response = Http::acceptJson()
                ->asJson()
                ->timeout((int) config('services.campay.timeout', 15))
                ->post($this->baseUrl($environment) . '/api/token/', [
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

    private function request(?string $environment = null)
    {
        return Http::acceptJson()
            ->asJson()
            ->withToken($this->token($environment), 'Token')
            ->timeout((int) config('services.campay.timeout', 15));
    }

    /** Verify CamPay's HS256 webhook JWT without exposing its secret. */
    public function verifyWebhook(array $payload, ?string $environment = null): bool
    {
        $secret = $this->credential('webhook_key', $environment);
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
            // Preserve the environment pinned to the canonical payout. The
            // adapter's stable result must not discard this security boundary.
            'environment' => isset($response['environment'])
                ? strtolower(trim((string) $response['environment']))
                : null,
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

    private function activeEnvironment(): ?string
    {
        try {
            return $this->environments->resolve($this->identifier())['environment'];
        } catch (RuntimeException) {
            return null; // Backwards-compatible fallback for pre-environment installations.
        }
    }

    /** Verify selected environment credentials without submitting a payout. */
    public function testEnvironment(string $environment): array
    {
        $environment = strtolower(trim($environment));
        if (! in_array($environment, ['sandbox', 'production'], true)) {
            throw new RuntimeException('Unsupported CamPay environment.');
        }
        // Separate token exchange from balance authorization so a 403 can be
        // diagnosed accurately. This is a read-only request, never a payout.
        try {
            $token = $this->token($environment);
        } catch (\Illuminate\Http\Client\RequestException $exception) {
            throw new CamPayVerificationException('authentication', $exception->response->status(), $exception);
        }

        try {
            Http::acceptJson()
                ->withToken($token, 'Token')
                ->timeout((int) config('services.campay.timeout', 15))
                ->get($this->baseUrl($environment) . '/api/balance/')
                ->throw();
        } catch (\Illuminate\Http\Client\RequestException $exception) {
            throw new CamPayVerificationException('balance_permission', $exception->response->status(), $exception);
        }

        return [
            'connected' => true,
            'authentication' => 'passed',
            'environment' => $environment,
            'webhook_verification_configured' => $this->credential('webhook_key', $environment) !== '',
            'provider_reachability_verified' => true,
        ];
    }

    /** Pin the canonical payout to one environment before any provider request. */
    private function pinPayoutEnvironment(string $externalReference, ?string $environment): void
    {
        if ($environment === null) {
            return;
        }
        DB::transaction(function () use ($externalReference, $environment): void {
            $transaction = PayoutTransaction::query()->where('reference', $externalReference)->lockForUpdate()->first();
            if (! $transaction) {
                return; // Compatibility for direct adapter tests and legacy callers.
            }
            if ($transaction->provider !== null && strtolower((string) $transaction->provider) !== $this->identifier()) {
                throw new RuntimeException('CamPay cannot submit a payout assigned to another provider.');
            }
            $existing = strtolower(trim((string) $transaction->provider_environment));
            if ($existing !== '' && $existing !== $environment) {
                throw new RuntimeException('The CamPay payout is already pinned to a different provider environment.');
            }
            if ($existing === '') {
                $transaction->forceFill(['provider_environment' => $environment])->save();
            }
        }, 3);
    }

    private function payoutEnvironment(string $providerReference): ?string
    {
        $transaction = PayoutTransaction::query()->where('provider', $this->identifier())
            ->where('provider_reference', $providerReference)->first();
        if (! $transaction) {
            return null;
        }
        $environment = strtolower(trim((string) $transaction->provider_environment));
        if (! in_array($environment, ['sandbox', 'production'], true)) {
            throw new RuntimeException('The CamPay payout has no pinned provider environment. Refusing to query the currently active environment.');
        }
        return $environment;
    }

    /** Webhooks must be authenticated with the environment that owns the payout. */
    public function verifyPayoutWebhook(array $payload): bool
    {
        $externalReference = trim((string) ($payload['external_reference'] ?? ''));
        if ($externalReference === '') {
            return false;
        }
        $transaction = PayoutTransaction::query()->where('reference', $externalReference)
            ->where('provider', $this->identifier())->first();
        if (! $transaction) {
            return false;
        }
        $environment = strtolower(trim((string) $transaction->provider_environment));
        if (! in_array($environment, ['sandbox', 'production'], true)) {
            return false;
        }
        return $this->verifyWebhook($payload, $environment);
    }

    public function submit(array $transfer): array
    {
        $environment = $this->activeEnvironment();
        $externalReference = trim((string) ($transfer['external_reference'] ?? ''));
        if ($externalReference === '') {
            throw new RuntimeException('CamPay requires the canonical AFRIK payout reference.');
        }
        $this->pinPayoutEnvironment($externalReference, $environment);
        $response = $this->request($environment)->post($this->baseUrl($environment) . '/api/withdraw/', [
            'amount' => (string) $transfer['amount'],
            'currency' => (string) $transfer['currency'],
            'to' => $transfer['recipient'],
            'description' => $transfer['description'],
            'external_reference' => $externalReference,
        ]);
        $response->throw();
        return ($response->json() ?? []) + ['environment' => $environment];
    }

    public function status(string $providerReference): array
    {
        $environment = $this->payoutEnvironment($providerReference) ?? $this->activeEnvironment();
        $response = $this->request($environment)->get(
            $this->baseUrl($environment) . '/api/transaction/' . rawurlencode($providerReference) . '/' 
        );
        $response->throw();
        return ($response->json() ?? []) + ['environment' => $environment];
    }
}
