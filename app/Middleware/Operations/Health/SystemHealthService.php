<?php

namespace App\Middleware\Operations\Health;

use App\Middleware\Providers\Registry\PayoutProviderRegistry;
use App\Middleware\Contracts\Nodes\BitcoinNode;
use App\Middleware\Contracts\Nodes\LightningNode;
use App\Middleware\Providers\Adapters\Lnd\LndNodeAdapter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Read-only operational readiness and integration diagnostics. */
class SystemHealthService
{
    public function __construct(
        private readonly BitcoinNode $bitcoin,
        private readonly LightningNode $lnd,
        private readonly PayoutProviderRegistry $providers,
        private readonly LndNodeAdapter $lndProfiles,
    ) {
    }

    public function report(bool $probeExternal = false): array
    {
        $checks = [
            'database' => $this->databaseCheck(),
            'scheduler' => $this->schedulerCheck(),
            'queue' => $this->queueCheck(),
            'bitcoin' => $this->bitcoinCheck($probeExternal),
            'lightning' => $this->lightningCheck($probeExternal),
            'mobile_money' => $this->mobileMoneyCheck(),
        ];
        $checks['lightning_profiles'] = $this->lightningProfilesCheck($probeExternal);

        $blocking = collect($checks)->contains(fn (array $check): bool => ($check['status'] ?? null) === 'unhealthy');
        $degraded = collect($checks)->contains(fn (array $check): bool => in_array($check['status'] ?? null, ['degraded', 'not_configured', 'not_checked'], true));

        return [
            'status' => $blocking ? 'unhealthy' : ($degraded ? 'degraded' : 'healthy'),
            'generated_at' => now()->toISOString(),
            'checks' => $checks,
            'safety' => [
                'diagnostics_are_read_only' => true,
                'no_provider_payouts_submitted' => true,
                'no_wallet_transactions_created' => true,
            ],
        ];
    }

    private function databaseCheck(): array
    {
        try {
            DB::select('select 1 as health_check');
            return ['status' => 'healthy', 'message' => 'Database connection succeeded.'];
        } catch (Throwable) {
            return ['status' => 'unhealthy', 'message' => 'Database connection failed.'];
        }
    }

    private function schedulerCheck(): array
    {
        $heartbeat = Cache::get('afrik:ops:last-scheduler-heartbeat');
        if (! $heartbeat) {
            return ['status' => 'degraded', 'message' => 'No scheduler heartbeat has been recorded yet.'];
        }

        try {
            $at = CarbonImmutable::parse($heartbeat);
            $age = max(0, $at->diffInSeconds(now()));
            return [
                'status' => $age <= 180 ? 'healthy' : 'degraded',
                'message' => $age <= 180 ? 'Scheduler heartbeat is recent.' : 'Scheduler heartbeat is stale.',
                'last_seen_at' => $at->toISOString(),
                'age_seconds' => $age,
            ];
        } catch (Throwable) {
            return ['status' => 'degraded', 'message' => 'Scheduler heartbeat is invalid.'];
        }
    }

    private function queueCheck(): array
    {
        $connection = (string) config('queue.default', 'database');
        $driver = (string) config("queue.connections.{$connection}.driver", 'unknown');
        $configured = $driver !== 'unknown' && $driver !== '';

        return [
            'status' => $configured ? 'degraded' : 'unhealthy',
            'message' => $configured
                ? 'Queue connection is configured. Worker liveness must be verified by the process supervisor.'
                : 'Queue connection is not configured.',
            'connection' => $connection,
            'driver' => $driver,
            'worker_liveness_verified' => false,
        ];
    }

    private function bitcoinCheck(bool $probe): array
    {
        // The platform node is Mainnet. Testnet4 is selected only by
        // developer sandbox API keys and never becomes the customer default.
        $profile = (array) config('bitcoin.networks.main', []);
        $enabled = (bool) ($profile['enabled'] ?? false);
        $configured = trim((string) ($profile['username'] ?? '')) !== ''
            && trim((string) ($profile['password'] ?? '')) !== ''
            && trim((string) ($profile['url'] ?? '')) !== '';

        if (! $enabled) {
            return ['status' => 'not_configured', 'message' => 'Bitcoin Mainnet RPC integration is disabled.', 'enabled' => false, 'network' => 'main'];
        }
        if (! $configured) {
            return ['status' => 'unhealthy', 'message' => 'Bitcoin Mainnet RPC credentials or endpoint are missing.', 'enabled' => true, 'network' => 'main'];
        }
        if (! $probe) {
            return ['status' => 'not_checked', 'message' => 'Mainnet configuration is present. Run read-only diagnostics to verify RPC connectivity.', 'enabled' => true, 'network' => 'main'];
        }

        try {
            $read = fn (): array => $this->bitcoin->getBlockchainInfo();
            $info = method_exists($this->bitcoin, 'withNetwork')
                ? $this->bitcoin->withNetwork('main', $read)
                : $read();
            $actual = strtolower((string) ($info['chain'] ?? ''));
            $networkMatches = $actual === 'main';
            if (! $networkMatches) {
                return [
                    'status' => 'unhealthy',
                    'message' => 'Bitcoin RPC responded, but it is not connected to the required Mainnet chain.',
                    'enabled' => true,
                    'network' => $actual !== '' ? $actual : null,
                    'configured_network' => 'main',
                    'network_matches' => false,
                ];
            }

            $synced = empty($info['initialblockdownload']);
            return [
                'status' => $synced ? 'healthy' : 'degraded',
                'message' => $synced ? 'Bitcoin Core Mainnet RPC is reachable and synchronized.' : 'Bitcoin Core Mainnet is reachable but still synchronizing.',
                'enabled' => true,
                'network' => $actual,
                'configured_network' => 'main',
                'network_matches' => true,
                'block_height' => isset($info['blocks']) ? (int) $info['blocks'] : null,
                'header_height' => isset($info['headers']) ? (int) $info['headers'] : null,
                'initial_block_download' => (bool) ($info['initialblockdownload'] ?? false),
            ];
        } catch (Throwable) {
            return ['status' => 'unhealthy', 'message' => 'Bitcoin Core Mainnet RPC diagnostic failed. Check the local Mainnet service and credentials.', 'enabled' => true, 'network' => 'main'];
        }
    }

    private function lightningCheck(bool $probe): array
    {
        $enabled = (bool) config('bitcoin.lightning.enabled', false);
        if (! $enabled) {
            return ['status' => 'not_configured', 'message' => 'Lightning integration is disabled.', 'enabled' => false];
        }

        $host = (string) config('bitcoin.lightning.rest_host', '127.0.0.1');
        $macaroon = (string) config('bitcoin.lightning.macaroon_path', '');
        $tls = (string) config('bitcoin.lightning.tls_cert_path', '');
        $localHost = in_array($host, ['127.0.0.1', '::1', 'localhost'], true);
        $filesReadable = $macaroon !== '' && is_readable($macaroon) && $tls !== '' && is_readable($tls);

        if (! $localHost || ! $filesReadable) {
            return ['status' => 'unhealthy', 'message' => 'LND must use a loopback REST host with readable TLS and macaroon files.', 'enabled' => true, 'loopback_only' => $localHost, 'credentials_readable' => $filesReadable];
        }
        if (! $probe) {
            return ['status' => 'not_checked', 'message' => 'LND configuration is present. Run read-only diagnostics to verify connectivity.', 'enabled' => true];
        }

        try {
            $info = $this->lnd->getInfo();
            $chains = is_array($info['chains'] ?? null) ? $info['chains'] : [];
            $network = null;
            foreach ($chains as $chain) {
                if (is_array($chain) && strtolower((string) ($chain['chain'] ?? '')) === 'bitcoin') {
                    $network = strtolower((string) ($chain['network'] ?? ''));
                    break;
                }
            }
            $expected = strtolower((string) config('bitcoin.lightning.network', ''));
            if ($network === null || $network !== $expected) {
                return ['status' => 'unhealthy', 'message' => 'LND responded, but the configured Bitcoin network does not match.', 'enabled' => true, 'network_matches' => false];
            }

            $synced = (bool) ($info['synced_to_chain'] ?? false);
            return [
                'status' => $synced ? 'healthy' : 'degraded',
                'message' => $synced ? 'LND is reachable and synchronized to chain.' : 'LND is reachable but not synchronized to chain.',
                'enabled' => true,
                'network' => $network,
                'synced_to_chain' => $synced,
                'block_height' => isset($info['block_height']) ? (int) $info['block_height'] : null,
            ];
        } catch (Throwable) {
            return ['status' => 'unhealthy', 'message' => 'LND read-only diagnostic failed. Check the local service and credentials.', 'enabled' => true];
        }
    }

    /** Read-only diagnostics for the independently configured Mainnet and Testnet4 LND daemons. */
    private function lightningProfilesCheck(bool $probe): array
    {
        $profiles = [];
        foreach (['mainnet', 'testnet4'] as $network) {
            $profile = config('bitcoin.lightning_profiles.' . $network);
            if (! is_array($profile) || ! (bool) ($profile['enabled'] ?? false)) {
                $profiles[$network] = ['status' => 'not_configured', 'enabled' => false];
                continue;
            }

            $host = (string) ($profile['rest_host'] ?? '127.0.0.1');
            $macaroon = (string) ($profile['macaroon_path'] ?? '');
            $tls = (string) ($profile['tls_cert_path'] ?? '');
            $localHost = in_array($host, ['127.0.0.1', '::1', 'localhost'], true);
            $credentialsReadable = $macaroon !== '' && is_readable($macaroon)
                && $tls !== '' && is_readable($tls);

            if (! $localHost || ! $credentialsReadable) {
                $profiles[$network] = [
                    'status' => 'unhealthy',
                    'enabled' => true,
                    'network' => $network,
                    'loopback_only' => $localHost,
                    'credentials_readable' => $credentialsReadable,
                ];
                continue;
            }
            if (! $probe) {
                $profiles[$network] = [
                    'status' => 'not_checked',
                    'enabled' => true,
                    'network' => $network,
                    'loopback_only' => true,
                    'credentials_readable' => true,
                ];
                continue;
            }

            try {
                $profiles[$network] = $this->lndProfiles->withNetwork($network, function () use ($network): array {
                    $info = $this->lndProfiles->getInfo();
                    $chains = is_array($info['chains'] ?? null) ? $info['chains'] : [];
                    $actual = null;
                    foreach ($chains as $chain) {
                        if (is_array($chain) && strtolower((string) ($chain['chain'] ?? '')) === 'bitcoin') {
                            $actual = strtolower((string) ($chain['network'] ?? ''));
                            break;
                        }
                    }
                    $matches = $actual === $network;
                    $synced = (bool) ($info['synced_to_chain'] ?? false);

                    return [
                        'status' => ! $matches ? 'unhealthy' : ($synced ? 'healthy' : 'degraded'),
                        'enabled' => true,
                        'network' => $actual,
                        'configured_network' => $network,
                        'network_matches' => $matches,
                        'synced_to_chain' => $synced,
                        'synced_to_graph' => (bool) ($info['synced_to_graph'] ?? false),
                        'block_height' => isset($info['block_height']) ? (int) $info['block_height'] : null,
                        'peer_count' => isset($info['num_peers']) ? (int) $info['num_peers'] : null,
                        'active_channel_count' => isset($info['num_active_channels']) ? (int) $info['num_active_channels'] : null,
                    ];
                });
            } catch (Throwable) {
                $profiles[$network] = [
                    'status' => 'unhealthy',
                    'enabled' => true,
                    'network' => $network,
                    'message' => 'The configured local LND profile could not be queried.',
                ];
            }
        }

        $statuses = array_column($profiles, 'status');
        $status = in_array('unhealthy', $statuses, true)
            ? 'unhealthy'
            : (array_intersect($statuses, ['degraded', 'not_checked']) !== []
                ? 'degraded'
                : (in_array('healthy', $statuses, true) ? 'healthy' : 'not_configured'));

        return [
            'status' => $status,
            'message' => 'Read-only diagnostics for each independently configured Lightning network.',
            'profiles' => $profiles,
        ];
    }

    private function mobileMoneyCheck(): array
    {
        $providers = $this->providers->diagnostics();
        if ($providers === []) {
            return [
                'status' => 'not_configured',
                'message' => 'No payout provider adapters are registered.',
                'providers' => [],
                'provider_reachability_verified' => false,
            ];
        }

        $enabled = array_values(array_filter($providers, static fn (array $provider): bool => (bool) ($provider['enabled'] ?? false)));
        $misconfigured = array_values(array_filter($enabled, static fn (array $provider): bool =>
            ! (bool) ($provider['credentials_configured'] ?? false)
            || ! (bool) ($provider['webhook_verification_configured'] ?? false)
        ));

        if ($enabled === []) {
            $status = 'not_configured';
            $message = 'Registered payout providers are currently disabled.';
        } elseif ($misconfigured !== []) {
            $status = 'unhealthy';
            $message = 'One or more enabled payout providers are missing required credentials or webhook verification configuration.';
        } else {
            $status = 'degraded';
            $message = 'Enabled payout provider configuration is present. Provider network reachability has not been verified.';
        }

        return [
            'status' => $status,
            'message' => $message,
            'providers' => $providers,
            'registered_provider_count' => count($providers),
            'enabled_provider_count' => count($enabled),
            'provider_reachability_verified' => false,
        ];
    }
}
