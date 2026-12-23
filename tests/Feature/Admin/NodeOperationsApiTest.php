<?php

namespace Tests\Feature\Admin;

use App\Middleware\Contracts\Nodes\BitcoinNode;
use App\Middleware\Providers\Adapters\BitcoinCore\BitcoinCoreNodeAdapter;
use App\Services\Bitcoin\BitcoinRpcClient;
use App\Middleware\Contracts\Nodes\LightningNode;
use App\Middleware\Providers\Adapters\Lnd\LndNodeAdapter;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class NodeOperationsApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_bitcoin_operations_api_returns_safe_read_only_node_snapshot(): void
    {
        config(['bitcoin.enabled' => true, 'bitcoin.network' => 'main', 'bitcoin.networks.main' => ['enabled' => true, 'url' => 'http://127.0.0.1:8332', 'username' => 'rpc-user', 'password' => 'rpc-password', 'wallet' => 'custody_mainnet']]);
        $node = Mockery::mock(BitcoinNode::class);
        $node->shouldReceive('getBlockchainInfo')->once()->andReturn(['chain' => 'main', 'blocks' => 123, 'headers' => 123, 'verificationprogress' => 1, 'initialblockdownload' => false, 'warnings' => '']);
        $node->shouldReceive('getNetworkInfo')->once()->andReturn(['version' => 280000, 'subversion' => '/Satoshi:28.0.0/', 'connections' => 8, 'relayfee' => 0.00001]);
        $node->shouldReceive('getWalletInfo')->once()->andReturn(['balance' => 0.5, 'unconfirmed_balance' => 0.01, 'immature_balance' => 0, 'txcount' => 7, 'keypoolsize' => 100, 'hdseed' => 'must-not-leak']);
        $this->app->instance(BitcoinNode::class, $node);

        $response = $this->withToken($this->issueToken($this->readyAdmin()))->getJson('/api/admin/operations/bitcoin')->assertOk();
        $response->assertJsonPath('data.network', 'main')->assertJsonPath('data.configured_network', 'main')->assertJsonPath('data.network_matches', true)->assertJsonPath('data.block_height', 123)
            ->assertJsonPath('data.wallet.balance_btc', '0.50000000')->assertJsonPath('data.safety.read_only', true)->assertJsonStructure(['data' => ['last_checked_at']]);
        $this->assertStringNotContainsString('must-not-leak', $response->getContent());
    }


    public function test_live_bitcoin_operations_selects_the_explicit_mainnet_profile(): void
    {
        config(['bitcoin.networks.main' => [
            'enabled' => true, 'url' => 'http://127.0.0.1:8332', 'username' => 'main-user',
            'password' => 'main-password', 'wallet' => 'custody_mainnet',
        ]]);

        $rpc = Mockery::mock(BitcoinRpcClient::class);
        $rpc->shouldReceive('withNetwork')->once()->with('main', Mockery::type('Closure'))
            ->andReturnUsing(fn (string $network, callable $callback) => $callback());
        $rpc->shouldReceive('getBlockchainInfo')->once()->andReturn([
            'chain' => 'main', 'blocks' => 900000, 'headers' => 900000,
            'verificationprogress' => 1, 'initialblockdownload' => false,
        ]);
        $rpc->shouldReceive('getNetworkInfo')->once()->andReturn(['version' => 280000, 'connections' => 12]);
        $rpc->shouldReceive('getWalletInfo')->once()->andReturn(['balance' => 0.25, 'txcount' => 2]);

        $this->app->instance(BitcoinNode::class, new BitcoinCoreNodeAdapter($rpc));

        $this->withToken($this->issueToken($this->readyAdmin()))
            ->getJson('/api/admin/operations/bitcoin')
            ->assertOk()
            ->assertJsonPath('data.network', 'main')
            ->assertJsonPath('data.status', 'online')
            ->assertJsonPath('data.block_height', 900000);
    }

    public function test_bitcoin_operations_never_reports_testnet_as_the_live_customer_node(): void
    {
        config(['bitcoin.networks.main' => [
            'enabled' => true, 'url' => 'http://127.0.0.1:8332', 'username' => 'main-user',
            'password' => 'main-password', 'wallet' => 'custody_mainnet',
        ]]);
        $node = Mockery::mock(BitcoinNode::class);
        $node->shouldReceive('getBlockchainInfo')->once()->andReturn([
            'chain' => 'testnet4', 'blocks' => 500, 'headers' => 500, 'initialblockdownload' => false,
        ]);
        $node->shouldNotReceive('getNetworkInfo');
        $node->shouldNotReceive('getWalletInfo');
        $this->app->instance(BitcoinNode::class, $node);

        $this->withToken($this->issueToken($this->readyAdmin()))
            ->getJson('/api/admin/operations/bitcoin')
            ->assertOk()
            ->assertJsonPath('data.status', 'network_mismatch')
            ->assertJsonPath('data.network', 'testnet4')
            ->assertJsonPath('data.configured_network', 'main')
            ->assertJsonPath('data.network_matches', false);
    }

    public function test_lightning_operations_api_returns_channel_and_balance_snapshot(): void
    {
        config(['bitcoin.lightning.enabled' => true, 'bitcoin.lightning.network' => 'regtest']);
        $node = Mockery::mock(LightningNode::class);
        $node->shouldReceive('getInfo')->once()->andReturn(['identity_pubkey' => '02abc', 'alias' => 'AFRIK', 'synced_to_chain' => true, 'synced_to_graph' => true, 'block_height' => 123, 'chains' => [['chain' => 'bitcoin', 'network' => 'regtest']]]);
        $node->shouldReceive('getWalletBalance')->once()->andReturn(['confirmed_balance' => '5000', 'unconfirmed_balance' => '10']);
        $node->shouldReceive('getChannelBalance')->once()->andReturn(['balance' => '3000', 'pending_open_balance' => '200']);
        $node->shouldReceive('listChannels')->once()->andReturn(['channels' => [['channel_point' => 'tx:0', 'remote_pubkey' => '02def', 'capacity' => '10000', 'local_balance' => '3000', 'remote_balance' => '7000', 'active' => true, 'private' => false]]]);
        $node->shouldReceive('getPendingChannels')->once()->andReturn(['pending_open_channels' => []]);
        $this->app->instance(LightningNode::class, $node);

        $response = $this->withToken($this->issueToken($this->readyAdmin()))->getJson('/api/admin/operations/lightning')->assertOk();
        $response->assertJsonPath('data.network_matches', true)->assertJsonPath('data.wallet_balance.confirmed_balance_sat', 5000)
            ->assertJsonPath('data.channel_balance.balance_sat', 3000)->assertJsonPath('data.active_channel_count', 1)
            ->assertJsonPath('data.safety.payments_submitted', false);
    }


    public function test_lightning_operations_api_reports_mainnet_and_testnet4_profiles_separately(): void
    {
        config([
            'bitcoin.lightning_profiles.mainnet.enabled' => true,
            'bitcoin.lightning_profiles.mainnet.network' => 'mainnet',
            'bitcoin.lightning_profiles.testnet4.enabled' => true,
            'bitcoin.lightning_profiles.testnet4.network' => 'testnet4',
        ]);

        $node = Mockery::mock(LndNodeAdapter::class);
        $node->shouldReceive('withNetwork')->twice()->andReturnUsing(function (string $network, callable $callback) {
            $previous = config('bitcoin.lightning');
            config(['bitcoin.lightning' => config('bitcoin.lightning_profiles.' . $network)]);
            try {
                return $callback();
            } finally {
                config(['bitcoin.lightning' => $previous]);
            }
        });
        $node->shouldReceive('getInfo')->twice()->andReturnUsing(fn () => [
            'identity_pubkey' => '02abc',
            'alias' => 'AFRIK',
            'synced_to_chain' => true,
            'synced_to_graph' => true,
            'block_height' => 123,
            'num_peers' => 2,
            'chains' => [['chain' => 'bitcoin', 'network' => config('bitcoin.lightning.network')]],
        ]);
        $node->shouldReceive('getWalletBalance')->twice()->andReturn(['confirmed_balance' => '5000', 'unconfirmed_balance' => '10']);
        $node->shouldReceive('getChannelBalance')->twice()->andReturn(['balance' => '3000', 'pending_open_balance' => '200']);
        $node->shouldReceive('listChannels')->twice()->andReturn(['channels' => [['channel_point' => 'tx:0', 'remote_pubkey' => '02def', 'capacity' => '10000', 'local_balance' => '3000', 'remote_balance' => '7000', 'active' => true, 'private' => false]]]);
        $node->shouldReceive('getPendingChannels')->twice()->andReturn(['pending_open_channels' => []]);
        $this->app->instance(LightningNode::class, $node);

        $response = $this->withToken($this->issueToken($this->readyAdmin()))
            ->getJson('/api/admin/operations/lightning')->assertOk();

        $response->assertJsonPath('data.network', 'mainnet')
            ->assertJsonPath('data.profiles.mainnet.network', 'mainnet')
            ->assertJsonPath('data.profiles.testnet4.network', 'testnet4')
            ->assertJsonPath('data.profiles.testnet4.peer_count', 2)
            ->assertJsonPath('data.profiles.testnet4.safety.payments_submitted', false);
        $this->assertSame('mainnet', config('bitcoin.lightning.network'));
    }

    public function test_lightning_operations_never_substitutes_testnet4_for_the_live_mainnet_node(): void
    {
        config([
            'bitcoin.lightning_profiles.mainnet.enabled' => false,
            'bitcoin.lightning_profiles.testnet4.enabled' => true,
            'bitcoin.lightning_profiles.testnet4.network' => 'testnet4',
        ]);

        $node = Mockery::mock(LndNodeAdapter::class);
        $node->shouldReceive('withNetwork')->once()->with('testnet4', Mockery::type('Closure'))
            ->andReturnUsing(function (string $network, callable $callback) {
                $previous = config('bitcoin.lightning');
                config(['bitcoin.lightning' => config('bitcoin.lightning_profiles.testnet4')]);
                try {
                    return $callback();
                } finally {
                    config(['bitcoin.lightning' => $previous]);
                }
            });
        $node->shouldReceive('getInfo')->once()->andReturn([
            'identity_pubkey' => '02sandbox',
            'alias' => 'AFRIK Sandbox',
            'synced_to_chain' => true,
            'synced_to_graph' => true,
            'block_height' => 500,
            'num_peers' => 2,
            'chains' => [['chain' => 'bitcoin', 'network' => 'testnet4']],
        ]);
        $node->shouldReceive('getWalletBalance')->once()->andReturn(['confirmed_balance' => '0', 'unconfirmed_balance' => '0']);
        $node->shouldReceive('getChannelBalance')->once()->andReturn(['balance' => '0', 'pending_open_balance' => '0']);
        $node->shouldReceive('listChannels')->once()->andReturn(['channels' => []]);
        $node->shouldReceive('getPendingChannels')->once()->andReturn(['pending_open_channels' => []]);
        $this->app->instance(LightningNode::class, $node);

        $this->withToken($this->issueToken($this->readyAdmin()))
            ->getJson('/api/admin/operations/lightning')
            ->assertOk()
            ->assertJsonPath('data.status', 'not_configured')
            ->assertJsonPath('data.configured_network', 'mainnet')
            ->assertJsonPath('data.profiles.testnet4.status', 'online')
            ->assertJsonPath('data.profiles.testnet4.network', 'testnet4');
    }

    private function readyAdmin(): User
    {
        return User::factory()->create(['email_verified_at' => now(), 'profile_completed_at' => now(), 'two_factor_enabled_at' => now(), 'is_admin' => true]);
    }

    private function issueToken(User $user): string
    {
        $token = Str::random(80);
        $user->forceFill(['api_token_hash' => hash('sha256', $token), 'api_token_expires_at' => now()->addDay()])->save();
        return $token;
    }
}
