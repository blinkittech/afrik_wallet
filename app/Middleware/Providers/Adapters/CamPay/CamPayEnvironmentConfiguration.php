<?php

namespace App\Middleware\Providers\Adapters\CamPay;

use App\Models\PayoutProviderEnvironment;
use RuntimeException;

/** Resolves the effective CamPay settings, preferring the encrypted admin environment record. */
final class CamPayEnvironmentConfiguration
{
    /** @return array{base_url:string,settings:array<string,string>} */
    public static function resolve(PayoutProviderEnvironment $record): array
    {
        $storedSettings = is_array($record->settings) ? $record->settings : [];

        // Keep Sandbox strictly database-scoped. Production deployment fallbacks
        // must never leak into the developer/test environment.
        if (strtolower((string) $record->environment) !== 'production') {
            return [
                'base_url' => rtrim(trim((string) $record->base_url), '/'),
                'settings' => array_map(
                    static fn ($value): string => trim((string) $value),
                    array_intersect_key($storedSettings, array_flip(['token', 'username', 'password', 'webhook_key'])),
                ),
            ];
        }
        $baseUrl = trim((string) ($record->base_url ?? ''));

        // The admin-managed encrypted environment is the primary source of truth.
        // Deployment configuration is retained only as a migration fallback for
        // installations whose environment record has not yet stored a value.
        if ($baseUrl === '') {
            $baseUrl = trim((string) config('services.campay.base_url', ''));
        }

        $settings = [];
        foreach (['token', 'username', 'password', 'webhook_key'] as $key) {
            $value = trim((string) ($storedSettings[$key] ?? ''));
            if ($value === '') {
                $value = trim((string) config('services.campay.'.$key, ''));
            }
            $settings[$key] = $value;
        }

        if ($baseUrl === '' || ! str_starts_with(strtolower($baseUrl), 'https://')) {
            throw new RuntimeException('CamPay production API base URL must be configured as an HTTPS endpoint.');
        }
        if ($settings['token'] === '' && ($settings['username'] === '' || $settings['password'] === '')) {
            throw new RuntimeException('CamPay requires an API token or both API username and password.');
        }

        return [
            'base_url' => rtrim($baseUrl, '/'),
            'settings' => $settings,
        ];
    }

    public static function fingerprint(PayoutProviderEnvironment $record): string
    {
        $resolved = self::resolve($record);

        return hash('sha256', json_encode([
            'base_url' => $resolved['base_url'],
            'settings' => $resolved['settings'],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
}
