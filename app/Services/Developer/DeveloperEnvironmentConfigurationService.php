<?php

namespace App\Services\Developer;

use App\Models\DeveloperEnvironmentConfiguration;

final class DeveloperEnvironmentConfigurationService
{
    public const ENVIRONMENTS = [
        'sandbox' => ['network' => 'testnet4', 'lightning_network' => 'testnet4'],
        'live' => ['network' => 'main', 'lightning_network' => 'mainnet'],
    ];

    public function status(string $environment): array
    {
        $environment = strtolower(trim($environment));
        $definition = self::ENVIRONMENTS[$environment] ?? null;
        if ($definition === null) throw new \InvalidArgumentException('Unsupported developer environment.');

        $profile = (array) config('bitcoin.networks.'.$definition['network'], []);
        $rpcConfigured = (bool) ($profile['enabled'] ?? false)
            && trim((string) ($profile['url'] ?? '')) !== ''
            && trim((string) ($profile['username'] ?? '')) !== ''
            && trim((string) ($profile['password'] ?? '')) !== '';
        $configurationStoreReady = true;
        try {
            $record = DeveloperEnvironmentConfiguration::query()->where('environment', $environment)->first();
        } catch (\Throwable) {
            $record = null;
            $configurationStoreReady = false;
        }
        // Fail closed if the admin policy table is missing or unavailable.
        // Both supported environment rows are inserted by the required migration.
        $enabled = $configurationStoreReady && (bool) ($record?->enabled ?? false);

        $lightning = (array) config('bitcoin.lightning_profiles.'.$definition['lightning_network'], []);
        $lightningConfigured = (bool) ($lightning['enabled'] ?? false)
            && strtolower((string) ($lightning['network'] ?? '')) === $definition['lightning_network']
            && in_array((string) ($lightning['rest_host'] ?? ''), ['127.0.0.1', '::1', 'localhost'], true)
            && (int) ($lightning['rest_port'] ?? 0) > 0
            && trim((string) ($lightning['tls_cert_path'] ?? '')) !== ''
            && is_readable((string) ($lightning['tls_cert_path'] ?? ''))
            && trim((string) ($lightning['macaroon_path'] ?? '')) !== ''
            && is_readable((string) ($lightning['macaroon_path'] ?? ''));

        return [
            'environment' => $environment,
            'network' => $definition['network'],
            'lightning_network' => $definition['lightning_network'],
            'enabled' => (bool) $enabled,
            'configuration_store_ready' => $configurationStoreReady,
            'rpc_configured' => $rpcConfigured,
            'rpc_enabled_in_deployment' => (bool) ($profile['enabled'] ?? false),
            'lightning_configured' => $lightningConfigured,
            'available' => $configurationStoreReady && (bool) $enabled && $rpcConfigured,
            'api_base_url' => rtrim((string) config('app.url'), '/').'/api/v1',
            'changed_at' => $record?->updated_at?->toISOString(),
            'changed_by' => $record?->changed_by,
            'change_reason' => $record?->change_reason,
        ];
    }

    public function isAvailable(string $environment): bool
    {
        return (bool) ($this->status($environment)['available'] ?? false);
    }
}
