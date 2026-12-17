<?php

namespace Tests\Unit\Bitcoin;

use App\Middleware\Contracts\Nodes\BitcoinNode;
use App\Models\BitcoinPayout;
use App\Services\Bitcoin\BitcoinFinalizedTransactionVerifier;
use App\Services\Bitcoin\BitcoinPayoutTransactionBuilder;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

class BitcoinPayoutTransactionBuilderTest extends TestCase
{
    private const TXID = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const RECIPIENT = 'tb1qbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    #[Test]
    public function it_builds_signs_and_verifies_a_payout_without_broadcasting_it(): void
    {
        config(['bitcoin.payouts.max_fee_sats' => 50000]);

        $rpc = Mockery::mock(BitcoinNode::class);
        $rpc->shouldReceive('call')->once()->with('validateaddress', [self::RECIPIENT], true)
            ->andReturn(['isvalid' => true]);
        $rpc->shouldReceive('call')->once()->with('walletcreatefundedpsbt', Mockery::type('array'), true)
            ->andReturn(['psbt' => 'funded-psbt', 'fee' => '0.00001000']);
        $rpc->shouldReceive('call')->once()->with('walletprocesspsbt', ['funded-psbt', true, 'ALL', true], true)
            ->andReturn(['psbt' => 'signed-psbt', 'complete' => true]);
        $rpc->shouldReceive('call')->once()->with('finalizepsbt', ['signed-psbt', true], true)
            ->andReturn(['complete' => true, 'hex' => '0102']);
        $rpc->shouldReceive('call')->once()->with('decoderawtransaction', ['0102'])
            ->andReturn([
                'txid' => self::TXID,
                'vout' => [[
                    'value' => '0.00100000',
                    'scriptPubKey' => ['address' => self::RECIPIENT],
                ]],
            ]);
        $rpc->shouldNotReceive('sendrawtransaction');

        $builder = new BitcoinPayoutTransactionBuilder(
            $rpc,
            new BitcoinFinalizedTransactionVerifier($rpc)
        );

        $result = $builder->build($this->payout());

        $this->assertSame([
            'hex' => '0102',
            'txid' => self::TXID,
            'fee_sats' => 1000,
        ], $result);
    }

    #[Test]
    public function it_rejects_a_fee_above_the_approved_amount_before_signing(): void
    {
        config(['bitcoin.payouts.max_fee_sats' => 50000]);

        $rpc = Mockery::mock(BitcoinNode::class);
        $rpc->shouldReceive('call')->once()->with('validateaddress', [self::RECIPIENT], true)
            ->andReturn(['isvalid' => true]);
        $rpc->shouldReceive('call')->once()->with('walletcreatefundedpsbt', Mockery::type('array'), true)
            ->andReturn(['psbt' => 'funded-psbt', 'fee' => '0.00002000']);
        $rpc->shouldNotReceive('walletprocesspsbt');

        $builder = new BitcoinPayoutTransactionBuilder(
            $rpc,
            new BitcoinFinalizedTransactionVerifier($rpc)
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('exceeds the approved payout fee');
        $builder->build($this->payout());
    }

    private function payout(): BitcoinPayout
    {
        return new BitcoinPayout([
            'recipient_address' => self::RECIPIENT,
            'amount_sats' => 100000,
            'fee_sats' => 1000,
            'fee_rate_sat_vbyte' => 2.0,
        ]);
    }
}
