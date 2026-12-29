<?php

namespace Tests\Unit\Middleware\Collections;

use App\Middleware\Payments\Collections\BitcoinCollectionQuoteService;
use App\Middleware\Pricing\BitcoinUsdMarketPriceService;
use App\Middleware\Pricing\FiatExchangeRateService;
use InvalidArgumentException;
use Mockery;
use Tests\TestCase;

class BitcoinCollectionQuoteServiceTest extends TestCase
{
    public function test_shared_fee_is_added_on_top_and_converted_into_the_total_bitcoin_amount(): void
    {
        config(['services.bitcoin_collections.fee_bps' => 100]);

        $bitcoin = Mockery::mock(BitcoinUsdMarketPriceService::class);
        $bitcoin->shouldReceive('getBtcUsd')->once()->andReturn([
            'rate' => 100000,
            'retrieved_at' => '2026-12-29T12:00:00+00:00',
            'is_stale' => false,
        ]);

        $quote = (new BitcoinCollectionQuoteService($bitcoin, new FiatExchangeRateService()))
            ->quote('100.00', 'USD');

        $this->assertSame(10000, $quote['requested_amount_minor']);
        $this->assertSame(100, $quote['fee_amount_minor']);
        $this->assertSame(10100, $quote['total_amount_minor']);
        $this->assertSame(100000, $quote['requested_amount_sats']);
        $this->assertSame(1000, $quote['fee_amount_sats']);
        $this->assertSame(101000, $quote['total_amount_sats']);
        $this->assertSame(100, $quote['fee_rate_bps']);
    }

    public function test_zero_fee_does_not_add_a_satoshi(): void
    {
        config(['services.bitcoin_collections.fee_bps' => 0]);

        $bitcoin = Mockery::mock(BitcoinUsdMarketPriceService::class);
        $bitcoin->shouldReceive('getBtcUsd')->once()->andReturn(['rate' => 100000, 'is_stale' => false]);

        $quote = (new BitcoinCollectionQuoteService($bitcoin, new FiatExchangeRateService()))
            ->quote('100.00', 'USD');

        $this->assertSame(10000, $quote['requested_amount_minor']);
        $this->assertSame(0, $quote['fee_amount_minor']);
        $this->assertSame($quote['requested_amount_sats'], $quote['total_amount_sats']);
    }

    public function test_rejects_amounts_with_more_decimal_places_than_the_currency_supports(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $service = new BitcoinCollectionQuoteService(
            Mockery::mock(BitcoinUsdMarketPriceService::class),
            new FiatExchangeRateService(),
        );
        $service->normalizeAmount('10.50', 'XAF');
    }

    public function test_zero_decimal_currency_amount_is_stored_in_whole_minor_units(): void
    {
        $service = new BitcoinCollectionQuoteService(
            Mockery::mock(BitcoinUsdMarketPriceService::class),
            new FiatExchangeRateService(),
        );

        $amount = $service->normalizeAmount('100000', 'XAF');
        $this->assertSame(100000, $amount['amount_minor']);
        $this->assertSame(0, $amount['currency_exponent']);
    }
}
