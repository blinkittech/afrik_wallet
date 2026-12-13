<?php

namespace Tests\Unit\Providers;

use App\Services\Providers\CamPayProvider;
use App\Services\Providers\FiatPayoutProviderRegistry;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class CamPayProviderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config([
            'services.campay.enabled' => true,
            'services.campay.base_url' => 'https://campay.net/',
            'services.campay.timeout' => 15,
            'services.campay.token' => '',
            'services.campay.username' => '',
            'services.campay.password' => '',
        ]);
    }

    public function test_adapter_exposes_cameroon_capabilities(): void
    {
        $provider = new CamPayProvider();

        $this->assertSame('campay', $provider->identifier());
        $this->assertSame(['CM'], $provider->countries());
        $this->assertSame(['XAF'], $provider->currencies());
        $this->assertSame(['MTN', 'ORANGE'], $provider->operators());
    }

    public function test_direct_configured_token_is_used_without_token_exchange(): void
    {
        config(['services.campay.token' => 'configured-token']);
        Http::fake([
            'campay.net/withdraw/' => Http::response(['reference' => 'CP-1', 'status' => 'PENDING']),
        ]);

        $result = app(CamPayProvider::class)->submit([
            'amount' => 1000,
            'currency' => 'XAF',
            'recipient' => '237670000000',
            'description' => 'Test payout',
            'external_reference' => 'AFRIK-1',
        ]);

        $this->assertSame('CP-1', $result['reference']);
        Http::assertSent(fn ($request) => $request->url() === 'https://campay.net/withdraw/'
            && $request->hasHeader('Authorization', 'Token configured-token'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/token/'));
    }

    public function test_username_and_password_are_exchanged_for_a_cached_token(): void
    {
        config([
            'services.campay.username' => 'merchant-user',
            'services.campay.password' => 'merchant-password',
        ]);
        Http::fake([
            'campay.net/token/' => Http::response(['token' => 'issued-token']),
            'campay.net/transaction/CP-2/' => Http::response(['status' => 'SUCCESSFUL']),
        ]);

        $result = app(CamPayProvider::class)->status('CP-2');

        $this->assertSame('SUCCESSFUL', $result['status']);
        Http::assertSent(fn ($request) => $request->url() === 'https://campay.net/token/'
            && $request['username'] === 'merchant-user'
            && $request['password'] === 'merchant-password');
        Http::assertSent(fn ($request) => $request->url() === 'https://campay.net/transaction/CP-2/'
            && $request->hasHeader('Authorization', 'Token issued-token'));
    }

    public function test_missing_authentication_configuration_fails_safely(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('CAMPAY_TOKEN or both CAMPAY_USERNAME and CAMPAY_PASSWORD');

        app(CamPayProvider::class)->status('CP-3');
    }

    public function test_default_provider_feature_gate_requires_global_and_provider_enablement(): void
    {
        config([
            'services.fiat_payouts.enabled' => true,
            'services.fiat_payouts.default_provider' => 'campay',
            'services.campay.enabled' => true,
        ]);

        $this->assertTrue(FiatPayoutProviderRegistry::defaultEnabled());

        config(['services.campay.enabled' => false]);
        $this->assertFalse(FiatPayoutProviderRegistry::defaultEnabled());

        config([
            'services.campay.enabled' => true,
            'services.fiat_payouts.enabled' => false,
        ]);
        $this->assertFalse(FiatPayoutProviderRegistry::defaultEnabled());
    }

    public function test_registry_resolves_enabled_default_provider(): void
    {
        $registry = new FiatPayoutProviderRegistry();
        $provider = new CamPayProvider();
        $registry->register($provider);

        config(['services.fiat_payouts.default_provider' => 'campay']);

        $this->assertSame($provider, $registry->default());
        $this->assertSame('campay', $registry->available()[0]['identifier']);
    }

    public function test_registry_rejects_disabled_provider(): void
    {
        config(['services.campay.enabled' => false]);
        $registry = new FiatPayoutProviderRegistry();
        $registry->register(new CamPayProvider());

        $this->expectException(RuntimeException::class);
        $registry->get('campay');
    }
}
