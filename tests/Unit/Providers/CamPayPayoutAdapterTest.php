<?php

namespace Tests\Unit\Providers;

use App\Middleware\Providers\Adapters\CamPay\CamPayPayoutAdapter;
use App\Middleware\Providers\Registry\PayoutProviderRegistry;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Models\PayoutProviderConfiguration;
use RuntimeException;
use Tests\TestCase;

class CamPayPayoutAdapterTest extends TestCase
{
    use RefreshDatabase;
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config([
            'services.campay.enabled' => true,
            'services.campay.base_url' => 'https://www.campay.net/',
            'services.campay.timeout' => 15,
            'services.campay.token' => '',
            'services.campay.username' => '',
            'services.campay.password' => '',
        ]);
    }

    public function test_adapter_exposes_cameroon_capabilities(): void
    {
        $provider = app(CamPayPayoutAdapter::class);

        $this->assertSame('campay', $provider->identifier());
        $this->assertSame(['CM'], $provider->countries());
        $this->assertSame(['XAF'], $provider->currencies());
        $this->assertSame(['MTN', 'ORANGE'], $provider->operators());
        $this->assertSame(['phone'], array_keys($provider->recipientFields('CM', 'XAF', 'mobile_money')));
        $this->assertSame([], $provider->recipientFields('NG', 'NGN', 'nip_bank_transfer'));
    }

    public function test_direct_configured_token_is_used_without_token_exchange(): void
    {
        config(['services.campay.token' => 'configured-token']);
        Http::fake([
            'www.campay.net/api/withdraw/' => Http::response(['reference' => 'CP-1', 'status' => 'PENDING']),
        ]);

        $result = app(CamPayPayoutAdapter::class)->submit([
            'amount' => 1000,
            'currency' => 'XAF',
            'recipient' => '237670000000',
            'description' => 'Test payout',
            'external_reference' => 'AFRIK-1',
        ]);

        $this->assertSame('CP-1', $result['reference']);
        Http::assertSent(fn ($request) => $request->url() === 'https://www.campay.net/api/withdraw/'
            && $request->hasHeader('Authorization', 'Token configured-token'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/api/token/'));
    }

    public function test_username_and_password_are_exchanged_for_a_cached_token(): void
    {
        config([
            'services.campay.username' => 'merchant-user',
            'services.campay.password' => 'merchant-password',
        ]);
        Http::fake([
            'www.campay.net/api/token/' => Http::response(['token' => 'issued-token']),
            'www.campay.net/api/transaction/CP-2/' => Http::response(['status' => 'SUCCESSFUL']),
        ]);

        $result = app(CamPayPayoutAdapter::class)->status('CP-2');

        $this->assertSame('SUCCESSFUL', $result['status']);
        Http::assertSent(fn ($request) => $request->url() === 'https://www.campay.net/api/token/'
            && $request['username'] === 'merchant-user'
            && $request['password'] === 'merchant-password');
        Http::assertSent(fn ($request) => $request->url() === 'https://www.campay.net/api/transaction/CP-2/'
            && $request->hasHeader('Authorization', 'Token issued-token'));
    }

    public function test_missing_authentication_configuration_fails_safely(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('CAMPAY_TOKEN or both CAMPAY_USERNAME and CAMPAY_PASSWORD');

        app(CamPayPayoutAdapter::class)->status('CP-3');
    }

    public function test_default_provider_feature_gate_requires_global_and_provider_enablement(): void
    {
        config([
            'services.fiat_payouts.enabled' => true,
            'services.fiat_payouts.default_provider' => 'campay',
            'services.campay.enabled' => true,
        ]);

        PayoutProviderConfiguration::query()->where('identifier', 'campay')->update(['enabled' => true, 'is_default' => true]);
        $this->assertTrue(PayoutProviderRegistry::defaultEnabled());

        PayoutProviderConfiguration::query()->where('identifier', 'campay')->update(['enabled' => false]);
        $this->assertFalse(PayoutProviderRegistry::defaultEnabled());

        PayoutProviderConfiguration::query()->where('identifier', 'campay')->update(['enabled' => true]);
        config([
            'services.campay.enabled' => true,
            'services.fiat_payouts.enabled' => false,
        ]);
        $this->assertFalse(PayoutProviderRegistry::defaultEnabled());
    }

    public function test_registry_resolves_enabled_default_provider(): void
    {
        config(['services.campay.enabled' => true]);
        $registry = new PayoutProviderRegistry();
        $provider = app(CamPayPayoutAdapter::class);
        $registry->register($provider);
        PayoutProviderConfiguration::query()->where('identifier', 'campay')->update(['enabled' => true, 'is_default' => true]);

        config(['middleware.market.default_provider' => 'campay']);

        $this->assertSame($provider, $registry->get('campay'));
        $this->assertSame('campay', $registry->capabilities()[0]['identifier']);
    }

    public function test_registry_rejects_disabled_provider(): void
    {
        config(['services.fiat_payouts.disabled_providers' => ['campay']]);
        PayoutProviderConfiguration::query()->where('identifier', 'campay')->update(['enabled' => false]);
        $registry = new PayoutProviderRegistry();
        $registry->register(app(CamPayPayoutAdapter::class));

        $this->expectException(RuntimeException::class);
        $registry->get('campay');
    }
}
