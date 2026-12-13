<?php

namespace Tests\Unit\Middleware;

use App\Core\Contracts\Payments\PayoutSettlementGateway;
use App\Core\Payments\Adapters\CorePayoutSettlementAdapter;
use App\Middleware\Capabilities\CameroonPayoutCapabilities;
use App\Middleware\Contracts\Payments\PayoutSettlement;
use App\Middleware\Contracts\Providers\PayoutProvider;
use App\Services\Providers\FiatPayoutProvider;
use App\Middleware\Providers\Registry\PayoutProviderRegistry;
use Tests\TestCase;

class MiddlewareFoundationTest extends TestCase
{
    public function test_cameroon_market_capabilities_are_explicit(): void
    {
        $this->assertSame([
            'country' => 'CM',
            'currency' => 'XAF',
            'payout_operators' => ['MTN', 'ORANGE'],
            'default_provider' => 'campay',
        ], CameroonPayoutCapabilities::catalogue());
    }

    public function test_legacy_campay_implementation_is_exposed_through_middleware_contract_and_registry(): void
    {
        config(['services.campay.enabled' => true]);

        $registry = app(PayoutProviderRegistry::class);

        $provider = $registry->get('campay');

        $this->assertInstanceOf(PayoutProvider::class, $provider);
        $this->assertSame('campay', $provider->identifier());
        $this->assertSame(['CM'], $provider->countries());
        $this->assertSame(['XAF'], $provider->currencies());
        $this->assertSame(['MTN', 'ORANGE'], $provider->operators());
        $this->assertCount(1, $registry->supporting('CM', 'XAF', 'MTN'));
    }

    public function test_middleware_provider_contract_is_independent_of_the_legacy_provider_contract(): void
    {
        $this->assertSame([], (new \ReflectionClass(PayoutProvider::class))->getInterfaceNames());
        $this->assertNotSame(PayoutProvider::class, FiatPayoutProvider::class);
    }

    public function test_core_settlement_contracts_resolve_to_existing_settlement_adapter(): void
    {
        $this->assertInstanceOf(CorePayoutSettlementAdapter::class, app(PayoutSettlementGateway::class));
        $this->assertInstanceOf(CorePayoutSettlementAdapter::class, app(PayoutSettlement::class));
        $this->assertInstanceOf(CorePayoutSettlementAdapter::class, app(CorePayoutSettlementAdapter::class));
    }
}
