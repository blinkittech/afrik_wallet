<?php

namespace App\Middleware\Providers\Adapters\CamPay;

use App\Models\PayoutProviderEnvironment;
use RuntimeException;

/** Resolves CamPay production settings from deployment environment variables. */
final class CamPayEnvironmentConfiguration
{
    /** @return array{base_url:string,settings:array<string,string>} */
    public static function resolve(PayoutProviderEnvironment $record): array
    {
        if (strtolower($record->environment) !== 'production') {
            return [
                'base_url' => (string) $record->base_url,
                'settings' => is_array($record->settings) ? $record->settings : [],
            ];
        }

        $settings = [];
        foreach (['token', 'username', 'password', 'webhook_key'] as $key) {
            $settings[$key] = trim((string) config('services.campay.'.$key, ''));
        }

        $baseUrl = trim((string) config('services.campay.base_url', ''));
        if ($baseUrl === '' || ! str_starts_with(strtolower($baseUrl), 'https://')) {
            throw new RuntimeException('CAMPAY_BASE_URL must be configured as an HTTPS production endpoint in the application environment.');
        }
        if ($settings['token'] === '' && ($settings['username'] === '' || $settings['password'] === '')) {
            throw new RuntimeException('Configure CAMPAY_TOKEN or both CAMPAY_USERNAME and CAMPAY_PASSWORD in the application environment.');
        }

        return [
            'base_url' => $baseUrl,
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
