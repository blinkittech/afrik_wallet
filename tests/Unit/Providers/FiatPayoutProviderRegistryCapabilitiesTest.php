<?php

namespace Tests\Unit\Providers;

use App\Services\Providers\CamPayProvider;
use App\Services\Providers\FiatPayoutProviderRegistry;
use Tests\TestCase;

class FiatPayoutProviderRegistryCapabilitiesTest extends TestCase
{
    public function test_capability_catalogue_exposes_only_enabled_provider_capabilities(): void
    {
        config(['services.campay.enabled' => true]);
        $registry = new FiatPayoutProviderRegistry();
        $registry->register(new CamPayProvider());

        $this->assertSame([[
            'identifier' => 'campay',
            'enabled' => true,
            'countries' => ['CM'],
            'currencies' => ['XAF'],
            'operators' => ['MTN', 'ORANGE'],
        ]], $registry->capabilities());

        config(['services.campay.enabled' => false]);
        $this->assertSame([], $registry->capabilities());
        $this->assertCount(1, $registry->capabilities(false));
    }

    public function test_supporting_filters_by_country_currency_operator_and_enablement(): void
    {
        $registry = new FiatPayoutProviderRegistry();
        $registry->register(new CamPayProvider());

        config(['services.campay.enabled' => true]);
        $this->assertCount(1, $registry->supporting('cm', 'xaf', 'mtn'));
        $this->assertCount(1, $registry->supporting('CM', 'XAF', 'ORANGE'));
        $this->assertCount(0, $registry->supporting('NG', 'NGN', 'MTN'));

        config(['services.campay.enabled' => false]);
        $this->assertCount(0, $registry->supporting('CM', 'XAF', 'MTN'));
        $this->assertCount(1, $registry->supporting('CM', 'XAF', 'MTN', false));
    }
}
