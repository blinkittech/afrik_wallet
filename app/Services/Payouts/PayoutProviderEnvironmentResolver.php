<?php

namespace App\Services\Payouts;

use App\Models\PayoutProviderEnvironment;
use RuntimeException;

/** Resolves an explicitly selected, server-side provider environment. */
final class PayoutProviderEnvironmentResolver
{
    public function resolve(string $provider, ?string $environment = null): array
    {
        $provider = strtolower(trim($provider));
        if ($environment === null || trim($environment) === '') {
            $active = PayoutProviderEnvironment::query()->where('provider_identifier', $provider)
                ->where('enabled', true)->where('active', true)->value('environment');
            $environment = is_string($active) && $active !== '' ? $active : 'sandbox';
        }
        $environment = strtolower(trim($environment));
        if (! in_array($environment, ['sandbox', 'production'], true)) {
            throw new RuntimeException('Unsupported payout provider environment.');
        }
        $record = PayoutProviderEnvironment::query()
            ->where('provider_identifier', $provider)->where('environment', $environment)
            ->where('enabled', true)->first();
        if (! $record) throw new RuntimeException("The {$provider} {$environment} environment is not enabled or configured.");
        $settings = is_array($record->settings) ? $record->settings : [];
        return ['provider' => $provider, 'environment' => $environment, 'base_url' => $record->base_url, 'settings' => $settings];
    }
}
