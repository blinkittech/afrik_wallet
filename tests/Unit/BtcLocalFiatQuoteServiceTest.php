<?php

namespace Tests\Unit;

use App\Middleware\Pricing\BitcoinUsdMarketPriceService;
use App\Middleware\Payments\Payouts\BtcLocalFiatQuoteService;
use App\Middleware\Pricing\UsdXafRateService;
use Mockery;
use Tests\TestCase;

class BtcLocalFiatQuoteServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.btc_mobile_money.enabled' => true,
            'services.campay.enabled' => true,
            'services.btc_mobile_money.max_amount_sats' => 100_000_000,
            'services.btc_mobile_money.provider_fee_bps' => 100,
            'services.btc_mobile_money.platform_fee_bps' => 0,
            'services.btc_mobile_money.min_payout_xaf' => 500,
        ]);
    }

    public function test_btc_input_returns_live_xaf_valuation_and_fees(): void
    {
        $service = $this->service();
        $quote = $service->preview('BTC', '0.00100000');

        $this->assertSame(100_000, $quote['amount_sats']);
        $this->assertSame(60_000, $quote['gross_xaf']);
        $this->assertSame(600, $quote['provider_fee_xaf']);
        $this->assertSame(59_400, $quote['payout_xaf']);
        $this->assertSame('BTC', $quote['input_mode']);
    }

    public function test_xaf_input_calculates_btc_required_including_fees(): void
    {
        $service = $this->service();
        $quote = $service->preview('XAF', '10000');

        $this->assertGreaterThanOrEqual(10_000, $quote['payout_xaf']);
        $this->assertGreaterThan(0, $quote['amount_sats']);
        $this->assertSame(10_000, $quote['requested_xaf']);
        $this->assertSame('XAF', $quote['input_mode']);
        $this->assertSame(
            $quote['gross_xaf'],
            $quote['payout_xaf'] + $quote['provider_fee_xaf'] + $quote['platform_fee_xaf']
        );
    }

    private function service(): BtcLocalFiatQuoteService
    {
        $market = Mockery::mock(BitcoinUsdMarketPriceService::class);
        $market->shouldReceive('getBtcUsd')->andReturn([
            'rate' => 100000.00,
            'retrieved_at' => now()->toIso8601String(),
            'is_stale' => false,
        ]);

        $fx = Mockery::mock(UsdXafRateService::class);
        $fx->shouldReceive('getRate')->andReturn([
            'rate' => '600.000',
            'source' => 'test-rate-source',
            'retrieved_at' => now()->toIso8601String(),
        ]);

        return new BtcLocalFiatQuoteService($market, $fx);
    }
}
