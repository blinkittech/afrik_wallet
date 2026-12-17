<?php

namespace Tests\Unit\Middleware;

use App\Middleware\Providers\Adapters\BitcoinCore\BitcoinCoreNodeAdapter;
use App\Middleware\Providers\Adapters\Lnd\LndNodeAdapter;
use App\Middleware\Contracts\Nodes\BitcoinNode;
use App\Middleware\Contracts\Nodes\LightningNode;
use App\Services\Bitcoin\BitcoinRpcClient;
use App\Services\Lightning\LndRestClient;
use Mockery;
use Tests\TestCase;

class NodeAdapterTest extends TestCase
{
    public function test_container_registers_middleware_adapters_for_both_node_contracts(): void
    {
        $this->assertInstanceOf(BitcoinCoreNodeAdapter::class, app(BitcoinNode::class));
        $this->assertInstanceOf(LndNodeAdapter::class, app(LightningNode::class));
    }

    public function test_bitcoin_core_adapter_delegates_only_through_the_middleware_contract(): void
    {
        $rpc = Mockery::mock(BitcoinRpcClient::class);
        $rpc->shouldReceive('getBlockchainInfo')->once()->andReturn(['chain' => 'testnet4', 'blocks' => 123]);

        $adapter = new BitcoinCoreNodeAdapter($rpc);

        $this->assertSame(['chain' => 'testnet4', 'blocks' => 123], $adapter->getBlockchainInfo());
    }

    public function test_lnd_adapter_delegates_payment_fee_estimation_to_the_local_node_client(): void
    {
        $lnd = Mockery::mock(LndRestClient::class);
        $lnd->shouldReceive('estimatePaymentFee')->once()->with('lnbc-estimate-invoice', 10)
            ->andReturn(['routing_fee_msat' => '1200']);

        $adapter = new LndNodeAdapter($lnd);

        $this->assertSame(
            ['routing_fee_msat' => '1200'],
            $adapter->estimatePaymentFee('lnbc-estimate-invoice', 10)
        );
    }

    public function test_lnd_adapter_delegates_invoice_tracking_to_the_local_node_client(): void
    {
        $lnd = Mockery::mock(LndRestClient::class);
        $lnd->shouldReceive('trackPayment')->once()->with(str_repeat('a', 64))->andReturn(['status' => 'SUCCEEDED']);

        $adapter = new LndNodeAdapter($lnd);

        $this->assertSame(['status' => 'SUCCEEDED'], $adapter->trackPayment(str_repeat('a', 64)));
    }
}
