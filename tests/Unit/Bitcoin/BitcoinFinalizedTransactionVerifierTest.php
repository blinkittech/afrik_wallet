<?php

namespace Tests\Unit\Bitcoin;

use App\Middleware\Contracts\Nodes\BitcoinNode;
use App\Models\BitcoinPayout;
use App\Services\Bitcoin\BitcoinFinalizedTransactionVerifier;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

class BitcoinFinalizedTransactionVerifierTest extends TestCase
{
    private const TXID = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const RECIPIENT = 'tb1qbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    #[Test]
    public function it_converts_satoshi_values_to_exact_btc_decimal_strings(): void
    {
        $verifier = new BitcoinFinalizedTransactionVerifier(Mockery::mock(BitcoinNode::class));

        $this->assertSame('0.00000001', $verifier->satoshisToBtc(1));
        $this->assertSame('1.23456789', $verifier->satoshisToBtc(123456789));
        $this->assertSame('21000000.00000000', $verifier->satoshisToBtc(2100000000000000));
    }

    #[Test]
    public function it_converts_bitcoin_core_amounts_to_integer_satoshis(): void
    {
        $verifier = new BitcoinFinalizedTransactionVerifier(Mockery::mock(BitcoinNode::class));

        $this->assertSame(1, $verifier->btcAmountToSatoshis('0.00000001'));
        $this->assertSame(123456789, $verifier->btcAmountToSatoshis('1.23456789'));
        $this->assertSame(100000000, $verifier->btcAmountToSatoshis(1.0));
        $this->assertSame(2100000000000000, $verifier->btcAmountToSatoshis('21000000'));
    }

    #[Test]
    public function it_rejects_malformed_or_out_of_supply_bitcoin_amounts(): void
    {
        $verifier = new BitcoinFinalizedTransactionVerifier(Mockery::mock(BitcoinNode::class));

        foreach (['-1', '01.0', '1.000000001', '21000000.00000001', '1e-8', 'not-a-number'] as $amount) {
            try {
                $verifier->btcAmountToSatoshis($amount);
                $this->fail("The amount {$amount} should have been rejected.");
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('amount', strtolower($exception->getMessage()));
            }
        }
    }

    #[Test]
    public function it_accepts_exactly_one_recipient_output_with_the_approved_amount(): void
    {
        $rpc = Mockery::mock(BitcoinNode::class);
        $rpc->shouldNotReceive('call');
        $verifier = new BitcoinFinalizedTransactionVerifier($rpc);

        $verifier->verifyFinalizedTransaction([
            'txid' => self::TXID,
            'vout' => [[
                'value' => '0.00100000',
                'scriptPubKey' => ['address' => self::RECIPIENT],
            ]],
        ], $this->payout(), 100000);

        $this->assertTrue(true);
    }

    #[Test]
    public function it_rejects_a_recipient_output_with_an_amount_different_from_the_approved_amount(): void
    {
        $rpc = Mockery::mock(BitcoinNode::class);
        $rpc->shouldNotReceive('call');
        $verifier = new BitcoinFinalizedTransactionVerifier($rpc);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('does not match the approved payout');

        $verifier->verifyFinalizedTransaction([
            'txid' => self::TXID,
            'vout' => [[
                'value' => '0.00100001',
                'scriptPubKey' => ['address' => self::RECIPIENT],
            ]],
        ], $this->payout(), 100000);
    }

    #[Test]
    public function it_accepts_change_only_when_the_node_confirms_wallet_ownership(): void
    {
        $rpc = Mockery::mock(BitcoinNode::class);
        $rpc->shouldReceive('call')
            ->once()
            ->with('getaddressinfo', ['tb1qchangeaddress'], true)
            ->andReturn(['ismine' => true]);
        $verifier = new BitcoinFinalizedTransactionVerifier($rpc);

        $verifier->verifyFinalizedTransaction([
            'txid' => self::TXID,
            'vout' => [
                [
                    'value' => '0.00100000',
                    'scriptPubKey' => ['address' => self::RECIPIENT],
                ],
                [
                    'value' => '0.00050000',
                    'scriptPubKey' => ['address' => 'tb1qchangeaddress'],
                ],
            ],
        ], $this->payout(), 100000);

        $this->assertTrue(true);
    }

    #[Test]
    public function it_rejects_change_that_is_not_owned_by_the_custody_wallet(): void
    {
        $rpc = Mockery::mock(BitcoinNode::class);
        $rpc->shouldReceive('call')
            ->once()
            ->with('getaddressinfo', ['tb1qexternaladdress'], true)
            ->andReturn(['ismine' => false]);
        $verifier = new BitcoinFinalizedTransactionVerifier($rpc);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('not owned by the custody wallet');

        $verifier->verifyFinalizedTransaction([
            'txid' => self::TXID,
            'vout' => [
                [
                    'value' => '0.00100000',
                    'scriptPubKey' => ['address' => self::RECIPIENT],
                ],
                [
                    'value' => '0.00050000',
                    'scriptPubKey' => ['address' => 'tb1qexternaladdress'],
                ],
            ],
        ], $this->payout(), 100000);
    }

    #[Test]
    public function it_rejects_transactions_with_duplicate_recipient_outputs(): void
    {
        $rpc = Mockery::mock(BitcoinNode::class);
        $rpc->shouldNotReceive('call');
        $verifier = new BitcoinFinalizedTransactionVerifier($rpc);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('exactly one output');

        $verifier->verifyFinalizedTransaction([
            'txid' => self::TXID,
            'vout' => [
                [
                    'value' => '0.00100000',
                    'scriptPubKey' => ['address' => self::RECIPIENT],
                ],
                [
                    'value' => '0.00100000',
                    'scriptPubKey' => ['address' => self::RECIPIENT],
                ],
            ],
        ], $this->payout(), 100000);
    }

    private function payout(): BitcoinPayout
    {
        return new BitcoinPayout(['recipient_address' => self::RECIPIENT]);
    }
}
