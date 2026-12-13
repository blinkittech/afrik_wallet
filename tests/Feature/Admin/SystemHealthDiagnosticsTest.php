<?php

namespace Tests\Feature\Admin;

use App\Middleware\Operations\Health\SystemHealthService;
use App\Middleware\Providers\Registry\PayoutProviderRegistry;
use App\Services\Bitcoin\BitcoinRpcClient;
use App\Services\Lightning\LndRestClient;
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

        return new SystemHealthService($bitcoin, $lnd, $providers);
    }

    public function test_health_report_does_not_expose_provider_secrets(): void
    {
        config([
            'bitcoin.enabled' => false,
            'bitcoin.lightning.enabled' => false,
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
            'bitcoin.url' => 'http://127.0.0.1:8332',
            'bitcoin.username' => 'rpc-user',
            'bitcoin.password' => 'rpc-password',
            'bitcoin.network' => 'testnet4',
            'bitcoin.lightning.enabled' => false,
            'queue.default' => 'sync',
            'queue.connections.sync.driver' => 'sync',
            'services.campay.enabled' => false,
            'services.campay.token' => 'campay-token',
            'services.campay.webhook_key' => 'campay-webhook',
        ]);

        $report = $this->healthService(['chain' => 'main', 'blocks' => 100, 'initialblockdownload' => false])->report(true);

        $this->assertSame('unhealthy', $report['checks']['bitcoin']['status']);
        $this->assertFalse($report['checks']['bitcoin']['network_matches']);
        $this->assertStringNotContainsString('rpc-password', json_encode($report, JSON_THROW_ON_ERROR));
    }

    public function test_lnd_remote_rest_host_is_rejected_before_any_network_request(): void
    {
        config([
            'bitcoin.enabled' => false,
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
