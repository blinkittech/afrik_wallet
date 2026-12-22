<?php

namespace Tests\Feature\Bitcoin;

use App\Models\DeveloperApiKey;
use App\Services\Bitcoin\BitcoinRpcClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class DeveloperBitcoinNetworkRoutingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'bitcoin.network' => 'main',
            'bitcoin.networks.testnet4' => [
                'enabled' => true,
                'url' => 'http://127.0.0.1:48332',
                'username' => 'test-rpc-user',
                'password' => 'test-rpc-password',
                'wallet' => 'afrik_sandbox_testnet4',
                'expected_chain' => 'testnet4',
                'timeout' => 5,
            ],
            'bitcoin.networks.main' => [
                'enabled' => true,
                'url' => 'http://127.0.0.1:8332',
                'username' => 'live-rpc-user',
                'password' => 'live-rpc-password',
                'wallet' => 'afrik_live_mainnet',
                'expected_chain' => 'main',
                'timeout' => 5,
            ],
        ]);
    }

    private function bindDeveloperNetwork(string $network): void
    {
        $key = new DeveloperApiKey();
        $key->network = $network;
        app(\Illuminate\Http\Request::class)->attributes->set('developer_api_key', $key);
    }

    public function test_sandbox_rpc_uses_testnet4_profile_even_when_default_network_is_mainnet(): void
    {
        $this->bindDeveloperNetwork('testnet4');
        Http::fakeSequence()
            ->push(['result' => ['chain' => 'testnet4'], 'error' => null], 200)
            ->push(['result' => 'tb1qexampleaddress', 'error' => null], 200);

        $address = app(BitcoinRpcClient::class)->call('getnewaddress', ['sandbox-label', 'bech32'], true);

        $this->assertSame('tb1qexampleaddress', $address);
        Http::assertSent(fn ($request) => str_starts_with($request->url(), 'http://127.0.0.1:48332/')
            && str_contains($request->url(), '/wallet/afrik_sandbox_testnet4')
            && $request->data()['method'] === 'getnewaddress');
    }

    public function test_live_rpc_uses_mainnet_profile_even_when_default_network_is_testnet4(): void
    {
        config(['bitcoin.network' => 'testnet4']);
        $this->bindDeveloperNetwork('main');
        Http::fakeSequence()
            ->push(['result' => ['chain' => 'main'], 'error' => null], 200)
            ->push(['result' => 'bc1qexamplemainnetaddress', 'error' => null], 200);

        $address = app(BitcoinRpcClient::class)->call('getnewaddress', ['live-label', 'bech32'], true);

        $this->assertSame('bc1qexamplemainnetaddress', $address);
        Http::assertSent(fn ($request) => str_starts_with($request->url(), 'http://127.0.0.1:8332/')
            && str_contains($request->url(), '/wallet/afrik_live_mainnet')
            && $request->data()['method'] === 'getnewaddress');
    }

    public function test_sandbox_rpc_stops_if_testnet4_profile_is_connected_to_mainnet(): void
    {
        $this->bindDeveloperNetwork('testnet4');
        Http::fakeSequence()
            ->push(['result' => ['chain' => 'main'], 'error' => null], 200);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Bitcoin Core chain mismatch');

        app(BitcoinRpcClient::class)->call('getnewaddress', ['sandbox-label', 'bech32'], true);
    }
}
