<?php

namespace Tests\Unit\Middleware;

use App\Middleware\Contracts\Payments\PayoutSettlementGateway;
use App\Middleware\Payments\Payouts\Adapters\BtcMobileMoneySettlementGatewayAdapter;
use App\Middleware\Capabilities\CameroonPayoutCapabilities;
use App\Middleware\Contracts\Providers\PayoutProvider;
use App\Models\PayoutProviderConfiguration;
use App\Models\PayoutTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Middleware\Providers\Registry\PayoutProviderRegistry;
use Tests\TestCase;

class MiddlewareFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_cameroon_market_capabilities_are_explicit(): void
    {
        $this->assertSame([
            'country' => 'CM',
            'currency' => 'XAF',
            'payout_operators' => ['MTN', 'ORANGE'],
            'default_provider' => 'campay',
        ], CameroonPayoutCapabilities::catalogue());
    }

    public function test_native_middleware_campay_adapter_is_registered_without_legacy_contracts(): void
    {
        config(['services.campay.enabled' => true]);
        PayoutProviderConfiguration::query()->where('identifier', 'campay')->update(['enabled' => true, 'is_default' => true]);

        $registry = app(PayoutProviderRegistry::class);

        $this->assertSame(\App\Middleware\Providers\Adapters\CamPay\CamPayPayoutAdapter::class, config('middleware.payout_providers.campay.adapter'));

        $provider = $registry->get('campay');

        $this->assertInstanceOf(PayoutProvider::class, $provider);
        $this->assertSame('campay', $provider->identifier());
        $this->assertSame(['CM'], $provider->countries());
        $this->assertSame(['XAF'], $provider->currencies());
        $this->assertSame(['MTN', 'ORANGE'], $provider->operators());
        $this->assertCount(1, $registry->supporting('CM', 'XAF', 'MTN'));
    }

    public function test_middleware_provider_contract_is_vendor_neutral(): void
    {
        $methods = array_map(static fn (\ReflectionMethod $method): string => $method->getName(), (new \ReflectionClass(PayoutProvider::class))->getMethods());
        $this->assertContains('submit', $methods);
        $this->assertContains('status', $methods);
        $this->assertContains('identifier', $methods);
        $this->assertNotContains('campay', array_map('strtolower', $methods));
    }


    public function test_provider_diagnostics_are_generic_and_never_expose_credentials(): void
    {
        config([
            'services.campay.enabled' => true,
            'services.campay.token' => 'do-not-return-this-token',
            'services.campay.webhook_key' => 'do-not-return-this-webhook-key',
        ]);
        PayoutProviderConfiguration::query()->where('identifier', 'campay')->update(['enabled' => true, 'is_default' => true]);

        $reports = app(PayoutProviderRegistry::class)->diagnostics();
        $encoded = json_encode($reports, JSON_THROW_ON_ERROR);

        // Graph is now a registered adapter as well. Diagnostics include the
        // complete code-owned adapter catalogue, even while Graph is disabled.
        $this->assertCount(2, $reports);
        $byProvider = collect($reports)->keyBy('identifier');
        $this->assertArrayHasKey('campay', $byProvider);
        $this->assertArrayHasKey('graph', $byProvider);
        $this->assertTrue($byProvider['campay']['credentials_configured']);
        $this->assertTrue($byProvider['campay']['webhook_verification_configured']);
        $this->assertFalse($byProvider['campay']['provider_reachability_verified']);
        $this->assertFalse($byProvider['graph']['enabled']);
        $this->assertStringNotContainsString('do-not-return-this-token', $encoded);
        $this->assertStringNotContainsString('do-not-return-this-webhook-key', $encoded);
    }

    public function test_core_settlement_contracts_resolve_to_existing_settlement_adapter(): void
    {
        $this->assertInstanceOf(BtcMobileMoneySettlementGatewayAdapter::class, app(PayoutSettlementGateway::class));
        $this->assertInstanceOf(BtcMobileMoneySettlementGatewayAdapter::class, app(BtcMobileMoneySettlementGatewayAdapter::class));

        $settle = new \ReflectionMethod(PayoutSettlementGateway::class, 'settle');
        $fail = new \ReflectionMethod(PayoutSettlementGateway::class, 'fail');
        $this->assertSame(PayoutTransaction::class, $settle->getParameters()[0]->getType()->getName());
        $this->assertSame(PayoutTransaction::class, $fail->getParameters()[0]->getType()->getName());
    }
}
