<?php

namespace Tests\Unit\Lightning;

use App\Services\Activity\ActivityLogger;
use App\Services\Bitcoin\BitcoinCustomerBalanceService;
use App\Services\Bitcoin\BitcoinRpcClient;
use App\Services\Ledger\LedgerService;
use App\Services\Lightning\LightningWalletService;
use App\Services\Lightning\LndRestClient;
use App\Services\Security\TwoFactorService;
use Mockery;
use Tests\TestCase;

class LightningWalletServiceNetworkTest extends TestCase
{
    public function test_bitcoin_core_testnet4_and_lnd_mainnet_can_be_ready_independently(): void
    {
        config([
            'bitcoin.enabled' => true,
            'bitcoin.network' => 'testnet4',
            'bitcoin.lightning.enabled' => true,
            'bitcoin.lightning.network' => 'mainnet',
        ]);

        $bitcoinRpc = Mockery::mock(BitcoinRpcClient::class);
        $bitcoinRpc->shouldReceive('getBlockchainInfo')->once()->andReturn([
            'chain' => 'testnet4',
            'initialblockdownload' => false,
        ]);

        $lnd = Mockery::mock(LndRestClient::class);
        $lnd->shouldReceive('getInfo')->once()->andReturn([
            'chains' => [['network' => 'mainnet']],
            'synced_to_chain' => true,
        ]);

        $service = new LightningWalletService(
            $lnd,
            Mockery::mock(LedgerService::class),
            Mockery::mock(BitcoinCustomerBalanceService::class),
            $bitcoinRpc,
            Mockery::mock(TwoFactorService::class),
            Mockery::mock(ActivityLogger::class),
        );

        $this->assertTrue($service->isReady());
    }

    public function test_lnd_must_still_match_its_own_configured_network(): void
    {
        config([
            'bitcoin.enabled' => true,
            'bitcoin.network' => 'testnet4',
            'bitcoin.lightning.enabled' => true,
            'bitcoin.lightning.network' => 'mainnet',
        ]);

        $bitcoinRpc = Mockery::mock(BitcoinRpcClient::class);
        $bitcoinRpc->shouldReceive('getBlockchainInfo')->once()->andReturn([
            'chain' => 'testnet4',
            'initialblockdownload' => false,
        ]);

        $lnd = Mockery::mock(LndRestClient::class);
        $lnd->shouldReceive('getInfo')->once()->andReturn([
            'chains' => [['network' => 'testnet4']],
            'synced_to_chain' => true,
        ]);

        $service = new LightningWalletService(
            $lnd,
            Mockery::mock(LedgerService::class),
            Mockery::mock(BitcoinCustomerBalanceService::class),
            $bitcoinRpc,
            Mockery::mock(TwoFactorService::class),
            Mockery::mock(ActivityLogger::class),
        );

        $this->assertFalse($service->isReady());
    }
}
