<?php

namespace App\Middleware\Providers\Adapters\CamPay;

use App\Models\PayoutProviderEnvironment;
use RuntimeException;

/** Resolves CamPay settings consistently for tests, activation and live requests. */
final class CamPayEnvironmentConfiguration
{
    /** @return array{base_url:string,settings:array<string,string>} */
    public static function resolve(PayoutProviderEnvironment $record): array
    {
        $environment = strtolower(trim((string) $record->environment));
        $stored = is_array($record->settings) ? $record->settings : [];
        $settings = [];

        foreach (['token', 'username', 'password', 'webhook_key'] as $key) {
            $storedValue = trim((string) ($stored[$key] ?? ''));
            $fallback = trim((string) config('services.campay.'.$key, ''));
            // Admin-managed encrypted environment values are authoritative.
            // Deployment variables are a migration fallback for older installs.
            $settings[$key] = $storedValue !== '' ? $storedValue : $fallback;
        }

        $storedBaseUrl = trim((string) $record->base_url);
        $fallbackBaseUrl = trim((string) config('services.campay.base_url', ''));
        $baseUrl = $storedBaseUrl !== '' ? $storedBaseUrl : $fallbackBaseUrl;

        if ($environment === 'production') {
            if ($baseUrl === '' || ! str_starts_with(strtolower($baseUrl), 'https://')) {
                throw new RuntimeException('CamPay Production requires an HTTPS API base URL.');
            }
            if ($settings['token'] === '' && ($settings['username'] === '' || $settings['password'] === '')) {
                throw new RuntimeException('Configure a CamPay API token or both API username and password.');
            }
        }

        if ($baseUrl !== '') {
            $baseUrl = self::canonicalBaseUrl($baseUrl);
        }

        return ['base_url' => $baseUrl, 'settings' => $settings];
    }

    /** CamPay's official production SDK uses www.campay.net. */
    private static function canonicalBaseUrl(string $baseUrl): string
    {
        $parts = parse_url($baseUrl);
        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return rtrim($baseUrl, '/');
        }

        $host = strtolower($parts['host']);
        if ($host === 'campay.net') {
            $host = 'www.campay.net';
        }

        $url = strtolower($parts['scheme']).'://'.$host;
        if (isset($parts['port'])) $url .= ':'.$parts['port'];
        if (! empty($parts['path']) && $parts['path'] !== '/') $url .= rtrim($parts['path'], '/');
        return $url;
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
