<?php

namespace Tests\Feature\Admin;

use App\Middleware\Operations\Health\SystemHealthService;
use App\Middleware\Providers\Registry\PayoutProviderRegistry;
use App\Services\Bitcoin\BitcoinRpcClient;
use App\Services\Lightning\LndRestClient;
use App\Middleware\Providers\Adapters\Lnd\LndNodeAdapter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class SystemHealthDiagnosticsTest extends TestCase
{
    private function healthService(array $bitcoinInfo = []): SystemHealthService
    {
        DB::shouldReceive('select')->once()->with('select 1 as health_check')->andReturn([(object) ['health_check' => 1]]);
        Cache::shouldReceive('get')->once()->with('afrik:ops:last-scheduler-heartbeat')->andReturn(now()->toISOString());

        $bitcoin = Mockery::mock(BitcoinRpcClient::class);
        if ($bitcoinInfo !== []) {
            $bitcoin->shouldReceive('withNetwork')->once()->with('main', Mockery::type('Closure'))
                ->andReturnUsing(fn (string $network, callable $callback) => $callback());
            $bitcoin->shouldReceive('getBlockchainInfo')->once()->andReturn($bitcoinInfo);
        } else {
            $bitcoin->shouldNotReceive('getBlockchainInfo');
        }

        $lnd = Mockery::mock(LndRestClient::class);
        $lnd->shouldNotReceive('getInfo');

        $providers = Mockery::mock(PayoutProviderRegistry::class);
        $providers->shouldReceive('diagnostics')->once()->andReturn([
            [
                'identifier' => 'campay',
                'enabled' => (bool) config('services.campay.enabled', false),
                'credentials_configured' => trim((string) config('services.campay.token', '')) !== '',
                'webhook_verification_configured' => trim((string) config('services.campay.webhook_key', '')) !== '',
                'provider_reachability_verified' => false,
                'countries' => ['CM'],
                'currencies' => ['XAF'],
                'operators' => ['MTN', 'ORANGE'],
            ],
        ]);

        $profiles = Mockery::mock(LndNodeAdapter::class);
        $profiles->shouldNotReceive('withNetwork');

        return new SystemHealthService($bitcoin, $lnd, $providers, $profiles);
    }


    public function test_health_diagnostics_probe_mainnet_and_testnet4_lnd_profiles_independently(): void
    {
        $mainnetMacaroon = tempnam(sys_get_temp_dir(), 'afrik-main-mac-');
        $mainnetTls = tempnam(sys_get_temp_dir(), 'afrik-main-tls-');
        $testnetMacaroon = tempnam(sys_get_temp_dir(), 'afrik-test-mac-');
        $testnetTls = tempnam(sys_get_temp_dir(), 'afrik-test-tls-');
        foreach ([$mainnetMacaroon, $mainnetTls, $testnetMacaroon, $testnetTls] as $path) {
            file_put_contents($path, 'test');
        }

        config([
            'bitcoin.enabled' => false,
            'bitcoin.networks.main.enabled' => false,
            'bitcoin.lightning.enabled' => false,
            'bitcoin.lightning_profiles.mainnet.enabled' => true,
            'bitcoin.lightning_profiles.mainnet.network' => 'mainnet',
            'bitcoin.lightning_profiles.mainnet.rest_host' => '127.0.0.1',
            'bitcoin.lightning_profiles.mainnet.macaroon_path' => $mainnetMacaroon,
            'bitcoin.lightning_profiles.mainnet.tls_cert_path' => $mainnetTls,
            'bitcoin.lightning_profiles.testnet4.enabled' => true,
            'bitcoin.lightning_profiles.testnet4.network' => 'testnet4',
            'bitcoin.lightning_profiles.testnet4.rest_host' => '127.0.0.1',
            'bitcoin.lightning_profiles.testnet4.macaroon_path' => $testnetMacaroon,
            'bitcoin.lightning_profiles.testnet4.tls_cert_path' => $testnetTls,
            'queue.default' => 'sync',
            'queue.connections.sync.driver' => 'sync',
        ]);

        DB::shouldReceive('select')->once()->with('select 1 as health_check')->andReturn([(object) ['health_check' => 1]]);
        Cache::shouldReceive('get')->once()->with('afrik:ops:last-scheduler-heartbeat')->andReturn(now()->toISOString());

        $bitcoin = Mockery::mock(BitcoinRpcClient::class);
        $bitcoin->shouldNotReceive('getBlockchainInfo');
        $lnd = Mockery::mock(LndRestClient::class);
        $lnd->shouldNotReceive('getInfo');
        $providers = Mockery::mock(PayoutProviderRegistry::class);
        $providers->shouldReceive('diagnostics')->once()->andReturn([]);

        $profiles = Mockery::mock(LndNodeAdapter::class);
        $profiles->shouldReceive('withNetwork')->twice()->andReturnUsing(function (string $network, callable $callback) {
            $previous = config('bitcoin.lightning');
            config(['bitcoin.lightning' => config('bitcoin.lightning_profiles.' . $network)]);
            try {
                return $callback();
            } finally {
                config(['bitcoin.lightning' => $previous]);
            }
        });
        $profiles->shouldReceive('getInfo')->twice()->andReturnUsing(fn () => [
            'chains' => [['chain' => 'bitcoin', 'network' => config('bitcoin.lightning.network')]],
            'synced_to_chain' => true,
            'synced_to_graph' => true,
            'block_height' => 123,
            'num_peers' => 3,
            'num_active_channels' => 1,
        ]);

        $service = new SystemHealthService($bitcoin, $lnd, $providers, $profiles);
        $report = $service->report(true);

        $this->assertSame('healthy', $report['checks']['lightning_profiles']['status']);
        $this->assertSame('mainnet', $report['checks']['lightning_profiles']['profiles']['mainnet']['network']);
        $this->assertSame('testnet4', $report['checks']['lightning_profiles']['profiles']['testnet4']['network']);
        $this->assertSame(3, $report['checks']['lightning_profiles']['profiles']['testnet4']['peer_count']);
        $this->assertSame('mainnet', config('bitcoin.lightning.network'));

        foreach ([$mainnetMacaroon, $mainnetTls, $testnetMacaroon, $testnetTls] as $path) {
            @unlink($path);
        }
    }

    public function test_health_report_does_not_expose_provider_secrets(): void
    {
        config([
            'bitcoin.enabled' => false,
            'bitcoin.networks.main.enabled' => false,
            'bitcoin.lightning.enabled' => false,
            'bitcoin.lightning_profiles.mainnet.enabled' => false,
            'bitcoin.lightning_profiles.testnet4.enabled' => false,
            'queue.default' => 'sync',
            'queue.connections.sync.driver' => 'sync',
            'services.campay.enabled' => true,
            'services.campay.token' => 'secret-token-that-must-not-appear',
            'services.campay.webhook_key' => 'secret-webhook-that-must-not-appear',
        ]);

        $report = $this->healthService()->report(false);
        $encoded = json_encode($report, JSON_THROW_ON_ERROR);

        $this->assertSame('healthy', $report['checks']['database']['status']);
        $this->assertSame('healthy', $report['checks']['scheduler']['status']);
        $this->assertSame('not_configured', $report['checks']['bitcoin']['status']);
        $this->assertStringNotContainsString('secret-token-that-must-not-appear', $encoded);
        $this->assertStringNotContainsString('secret-webhook-that-must-not-appear', $encoded);
        $this->assertTrue($report['safety']['diagnostics_are_read_only']);
    }

    public function test_bitcoin_diagnostic_rejects_a_network_mismatch(): void
    {
        config([
            'bitcoin.enabled' => true,
            'bitcoin.network' => 'main',
            'bitcoin.networks.main' => [
                'enabled' => true,
                'url' => 'http://127.0.0.1:8332',
                'username' => 'rpc-user',
                'password' => 'rpc-password',
                'wallet' => 'custody_mainnet',
            ],
            'bitcoin.lightning.enabled' => false,
            'queue.default' => 'sync',
            'queue.connections.sync.driver' => 'sync',
            'services.campay.enabled' => false,
            'services.campay.token' => 'campay-token',
            'services.campay.webhook_key' => 'campay-webhook',
        ]);

        $report = $this->healthService(['chain' => 'testnet4', 'blocks' => 100, 'initialblockdownload' => false])->report(true);

        $this->assertSame('unhealthy', $report['checks']['bitcoin']['status']);
        $this->assertFalse($report['checks']['bitcoin']['network_matches']);
        $this->assertStringNotContainsString('rpc-password', json_encode($report, JSON_THROW_ON_ERROR));
    }

    public function test_lnd_remote_rest_host_is_rejected_before_any_network_request(): void
    {
        config([
            'bitcoin.enabled' => false,
            'bitcoin.networks.main.enabled' => false,
            'bitcoin.lightning.enabled' => true,
            'bitcoin.lightning.rest_host' => '0.0.0.0',
            'bitcoin.lightning.macaroon_path' => '/missing/macaroon',
            'bitcoin.lightning.tls_cert_path' => '/missing/tls.cert',
            'queue.default' => 'sync',
            'queue.connections.sync.driver' => 'sync',
            'services.campay.enabled' => false,
            'services.campay.token' => 'campay-token',
            'services.campay.webhook_key' => 'campay-webhook',
        ]);

        $report = $this->healthService()->report(true);

        $this->assertSame('unhealthy', $report['checks']['lightning']['status']);
        $this->assertFalse($report['checks']['lightning']['loopback_only']);
    }
}
