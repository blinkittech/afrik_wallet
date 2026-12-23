<?php

namespace App\Http\Middleware;

use App\Models\DeveloperApiKey;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class EnsureDeveloperApiKey
{
    private const INVALID_KEY_MAX_ATTEMPTS = 60;

    private const INVALID_KEY_DECAY_SECONDS = 60;

    public function handle(Request $request, Closure $next): Response
    {
        // Stop repeated invalid-key traffic before parsing credentials or querying the key table.
        $invalidKeyRate = $this->invalidKeyRateKey($request);

        if (RateLimiter::tooManyAttempts($invalidKeyRate, self::INVALID_KEY_MAX_ATTEMPTS)) {
            return $this->rateLimitedResponse($invalidKeyRate);
        }

        $plainTextKey = $request->bearerToken();

        if (!is_string($plainTextKey) || !str_contains($plainTextKey, '.')) {
            return $this->unauthenticated($invalidKeyRate);
        }

        [$prefix, $secret] = explode('.', $plainTextKey, 2);

        if ($prefix === '' || $secret === '') {
            return $this->unauthenticated($invalidKeyRate);
        }

        $apiKey = DeveloperApiKey::query()
            ->where('key_prefix', $prefix)
            ->first();

        if (
            !$apiKey
            || !hash_equals($apiKey->secret_hash, hash('sha256', $secret))
            || !$apiKey->isUsable()
        ) {
            return $this->unauthenticated($invalidKeyRate);
        }

        if (! in_array($apiKey->network, ['testnet4', 'main'], true)) {
            return response()->json(['success' => false, 'error' => ['code' => 'unsupported_key_network', 'message' => 'This API key is bound to an unsupported network.']], 403);
        }

        // Lightning credentials must be rejected for a cross-network or
        // unavailable Lightning profile before the generic Bitcoin environment
        // availability gate. Otherwise a disabled sandbox RPC profile can mask
        // a credential authorization failure as a misleading 503.
        if ($this->isDeveloperLightningEndpoint($request)) {
            $lightningAuthorizationFailure = $this->lightningAuthorizationFailure($apiKey);

            if ($lightningAuthorizationFailure !== null) {
                return response()->json([
                    'success' => false,
                    'error' => [
                        'code' => 'lightning_not_permitted',
                        'message' => $lightningAuthorizationFailure,
                    ],
                ], 403);
            }
        }

        $environmentName = $apiKey->network === 'main' ? 'live' : 'sandbox';
        if (! app(\App\Services\Developer\DeveloperEnvironmentConfigurationService::class)->isAvailable($environmentName)) {
            return response()->json(['success' => false, 'error' => [
                'code' => 'developer_environment_unavailable',
                'message' => 'The developer environment assigned to this API key is disabled or its Bitcoin network profile is not ready.',
            ]], 503);
        }

        $user = $apiKey->user;

        if (!$user) {
            return $this->unauthenticated($invalidKeyRate);
        }

        /*
         * Developer Mode entitlement
         *
         * Every API request must belong to an active developer account.
         * This also ensures account suspension immediately blocks existing keys.
         */
        $developerAccount = $user->developerAccount;

        if ($apiKey->developer_app_id !== null) {
            $app = $apiKey->app;
            if (!$app || !$app->isUsable()
                || (int) $app->developer_account_id !== (int) $developerAccount?->getKey()) {
                return response()->json([
                    'success' => false,
                    'error' => ['code' => 'developer_app_inactive', 'message' => 'The application associated with this API key is inactive.'],
                ], 403);
            }
        }

        if (!$developerAccount || !$developerAccount->isActive()) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'developer_access_inactive',
                    'message' => 'Developer Mode is not active for this account.',
                ],
            ], 403);
        }

        /*
         * Live API compliance enforcement
         *
         * Sandbox keys do not require live approval.
         * Mainnet keys require explicit administrator approval.
         */
        if (
            $apiKey->network === 'main'
            && !$developerAccount->canUseLiveApi()
        ) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'live_access_not_approved',
                    'message' => 'Live API access requires an approved compliance application.',
                ],
            ], 403);
        }

        /*
         * Existing account eligibility requirements.
         */
        if (
            !$user->email_verified_at
            || !$user->hasCompletedProfile()
            || !$user->hasTwoFactorEnabled()
        ) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'account_not_ready',
                    'message' => 'The account associated with this API key is not eligible to use the developer API.',
                ],
            ], 403);
        }

        // Make the authenticated developer available to downstream controllers.
        $request->setUserResolver(fn () => $user);
        $request->attributes->set('developer_api_key', $apiKey);
        $request->attributes->set('developer_network', $apiKey->network);
        $request->attributes->set(
            'developer_api_request_id',
            (string) Str::uuid()
        );

        /*
         * Initial fair-use limit: 60 requests per minute per API key.
         */
        $rateKey = 'afrik-developer-api:' . $apiKey->id;
        $maxAttempts = 60;

        if (RateLimiter::tooManyAttempts($rateKey, $maxAttempts)) {
            $retryAfter = RateLimiter::availableIn($rateKey);

            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'rate_limit_exceeded',
                    'message' => 'You have exceeded the API request limit. Please retry shortly.',
                    'retry_after_seconds' => $retryAfter,
                ],
            ], 429)->header('Retry-After', (string) $retryAfter);
        }

        RateLimiter::hit($rateKey, 60);

        // Avoid writing to the database on every request.
        if (
            !$apiKey->last_used_at
            || $apiKey->last_used_at->lt(now()->subMinute())
        ) {
            $apiKey->forceFill([
                'last_used_at' => now(),
            ])->save();
        }

        return $next($request);
    }

    private function isDeveloperLightningEndpoint(Request $request): bool
    {
        return $request->is('api/v1/lightning', 'api/v1/lightning/*');
    }

    /**
     * Return an authorization failure when the API key cannot use the
     * Lightning profile assigned to its Bitcoin network.
     */
    private function lightningAuthorizationFailure(DeveloperApiKey $apiKey): ?string
    {
        $bitcoinNetwork = (string) $apiKey->network;
        $requiredLightningNetwork = match ($bitcoinNetwork) {
            'main' => 'mainnet',
            'testnet4' => 'testnet4',
            default => null,
        };

        if ($requiredLightningNetwork === null) {
            return 'This API key is not authorized for the configured Bitcoin and Lightning network combination.';
        }

        $storedLightningNetwork = trim((string) $apiKey->lightning_network);
        $boundLightningNetwork = $storedLightningNetwork !== ''
            ? $storedLightningNetwork
            : match ($bitcoinNetwork) {
                'main' => 'mainnet',
                'testnet' => 'testnet3',
                default => $bitcoinNetwork,
            };

        if ($boundLightningNetwork !== $requiredLightningNetwork) {
            return 'This API key is not authorized for the configured Bitcoin and Lightning network combination.';
        }

        $profile = config('bitcoin.lightning_profiles.' . $requiredLightningNetwork);
        if (! is_array($profile)
            || ! (bool) ($profile['enabled'] ?? false)
            || (string) ($profile['network'] ?? '') !== $requiredLightningNetwork) {
            return 'The Lightning profile assigned to this API key is disabled or misconfigured.';
        }

        return null;
    }

    private function invalidKeyRateKey(Request $request): string
    {
        // Hash the address so raw client IPs are not stored in cache keys.
        return 'afrik-developer-api-invalid-ip:' . hash('sha256', (string) $request->ip());
    }

    private function unauthenticated(string $rateKey): Response
    {
        RateLimiter::hit($rateKey, self::INVALID_KEY_DECAY_SECONDS);

        return response()->json([
            'success' => false,
            'error' => [
                'code' => 'invalid_api_key',
                'message' => 'A valid AFRIK API key is required.',
            ],
        ], 401);
    }

    private function rateLimitedResponse(string $rateKey): Response
    {
        $retryAfter = RateLimiter::availableIn($rateKey);

        return response()->json([
            'success' => false,
            'error' => [
                'code' => 'rate_limit_exceeded',
                'message' => 'Too many invalid API key attempts. Please retry shortly.',
                'retry_after_seconds' => $retryAfter,
            ],
        ], 429)->header('Retry-After', (string) $retryAfter);
    }
}
