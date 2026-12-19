<?php

namespace Tests\Unit\Providers;

use App\Middleware\Providers\Adapters\CamPay\CamPayPayoutAdapter;
use App\Middleware\Providers\Registry\PayoutProviderRegistry;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Models\PayoutProviderConfiguration;

class MiddlewarePayoutProviderRegistryCapabilitiesTest extends TestCase
{
    use RefreshDatabase;
    public function test_capability_catalogue_exposes_only_enabled_provider_capabilities(): void
    {
        config(['services.campay.enabled' => true]);
        $registry = new PayoutProviderRegistry();
        $registry->register(app(CamPayPayoutAdapter::class));
        PayoutProviderConfiguration::query()->where('identifier', 'campay')->update(['enabled' => true, 'is_default' => true]);

        $this->assertSame([[
            'identifier' => 'campay',
            'enabled' => true,
            'is_default' => true,
            'countries' => ['CM'],
            'currencies' => ['XAF'],
            'operators' => ['MTN', 'ORANGE'],
            'supported_countries' => ['CM'],
            'supported_currencies' => ['XAF'],
            'supported_operators' => ['MTN', 'ORANGE'],
            'rails' => ['mobile_money'],
        ]], $registry->capabilities());

        config(['services.fiat_payouts.disabled_providers' => ['campay']]);
        PayoutProviderConfiguration::query()->where('identifier', 'campay')->update(['enabled' => false]);
        $this->assertSame([], $registry->capabilities());
        $this->assertCount(1, $registry->capabilities(false));
    }

    public function test_supporting_filters_by_country_currency_operator_and_enablement(): void
    {
        $registry = new PayoutProviderRegistry();
        $registry->register(app(CamPayPayoutAdapter::class));
        PayoutProviderConfiguration::query()->where('identifier', 'campay')->update(['enabled' => true, 'is_default' => true]);

        config(['services.campay.enabled' => true]);
        $this->assertCount(1, $registry->supporting('cm', 'xaf', 'mtn'));
        $this->assertCount(1, $registry->supporting('CM', 'XAF', 'ORANGE'));
        $this->assertCount(0, $registry->supporting('NG', 'NGN', 'MTN'));

        config(['services.fiat_payouts.disabled_providers' => ['campay']]);
        PayoutProviderConfiguration::query()->where('identifier', 'campay')->update(['enabled' => false]);
        $this->assertCount(0, $registry->supporting('CM', 'XAF', 'MTN'));
        $this->assertCount(1, $registry->supporting('CM', 'XAF', 'MTN', false));
    }
    public function test_duplicate_adapter_registration_is_rejected(): void
    {
        $registry = new PayoutProviderRegistry();
        $adapter = app(CamPayPayoutAdapter::class);
        $registry->register($adapter);

        $this->expectException(\InvalidArgumentException::class);
        $registry->register($adapter);
    }

}
