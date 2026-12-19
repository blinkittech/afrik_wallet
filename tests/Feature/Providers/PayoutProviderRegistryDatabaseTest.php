<?php

namespace Tests\Feature\Providers;

use App\Middleware\Providers\Registry\PayoutProviderRegistry;
use App\Models\PayoutProviderConfiguration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class PayoutProviderRegistryDatabaseTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_configuration_controls_provider_enablement_and_default_routing(): void
    {
        config(['services.fiat_payouts.enabled' => true, 'services.campay.enabled' => true]);
        $configuration = PayoutProviderConfiguration::query()->where('identifier', 'campay')->firstOrFail();
        $configuration->forceFill(['enabled' => false, 'is_default' => true])->save();

        $registry = app(PayoutProviderRegistry::class);
        $this->assertSame('campay', PayoutProviderRegistry::defaultIdentifier());
        $this->assertFalse(PayoutProviderRegistry::defaultEnabled());
        $this->expectException(RuntimeException::class);
        $registry->get('campay');
    }

    public function test_enabled_database_provider_is_resolvable_when_global_kill_switch_is_on(): void
    {
        config(['services.fiat_payouts.enabled' => true, 'services.campay.enabled' => true]);
        PayoutProviderConfiguration::query()->where('identifier', 'campay')->update([
            'enabled' => true,
            'is_default' => true,
        ]);

        $registry = app(PayoutProviderRegistry::class);
        $this->assertTrue(PayoutProviderRegistry::defaultEnabled());
        $this->assertSame('campay', $registry->get('campay')->identifier());
    }

    public function test_explicit_provider_kill_switch_is_a_hard_ceiling_over_database_enablement(): void
    {
        config(['services.fiat_payouts.enabled' => true, 'services.fiat_payouts.disabled_providers' => ['campay']]);
        PayoutProviderConfiguration::query()->where('identifier', 'campay')->update([
            'enabled' => true,
            'is_default' => true,
        ]);

        $registry = app(PayoutProviderRegistry::class);

        $this->assertFalse($registry->isEnabled('campay'));
        $this->assertFalse(PayoutProviderRegistry::defaultEnabled());
        $this->assertSame('campay', $registry->get('campay', false)->identifier());

        $this->expectException(RuntimeException::class);
        $registry->get('campay');
    }

    public function test_global_deployment_kill_switch_overrides_database_enablement(): void
    {
        config(['services.fiat_payouts.enabled' => false]);
        PayoutProviderConfiguration::query()->where('identifier', 'campay')->update([
            'enabled' => true,
            'is_default' => true,
        ]);

        $this->assertFalse(PayoutProviderRegistry::defaultEnabled());
    }
}
