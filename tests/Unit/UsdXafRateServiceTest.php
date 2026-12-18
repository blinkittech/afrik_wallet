<?php

namespace Tests\Unit;

use App\Middleware\Pricing\UsdXafRateService;
use RuntimeException;
use Tests\TestCase;

class UsdXafRateServiceTest extends TestCase
{
    public function test_it_uses_the_admin_configured_rate_without_a_market_feed_fallback(): void
    {
        config(['services.usd_xaf.rate_milli' => 625000]);

        $rate = app(UsdXafRateService::class)->getRate();

        $this->assertSame('625.000', $rate['rate']);
        $this->assertSame(625000, $rate['rate_milli']);
        $this->assertSame('admin_configured', $rate['source']);
        $this->assertFalse($rate['is_stale']);
    }

    public function test_it_fails_closed_when_the_admin_has_not_configured_a_rate(): void
    {
        config(['services.usd_xaf.rate_milli' => null]);

        $this->expectException(RuntimeException::class);
        app(UsdXafRateService::class)->getRate();
    }

    public function test_it_rejects_invalid_admin_rates(): void
    {
        config(['services.usd_xaf.rate_milli' => 0]);

        $this->expectException(RuntimeException::class);
        app(UsdXafRateService::class)->getRate();
    }
}
