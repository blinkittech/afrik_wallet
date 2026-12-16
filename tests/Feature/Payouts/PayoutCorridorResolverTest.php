<?php

namespace Tests\Feature\Payouts;

use App\Middleware\Contracts\Providers\PayoutProvider;
use App\Middleware\Contracts\Providers\PayoutRailCapabilities;
use App\Middleware\Payments\Payouts\PayoutCorridorResolver;
use App\Middleware\Providers\Registry\PayoutProviderRegistry;
use App\Models\PayoutProviderConfiguration;
use App\Models\PayoutTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class PayoutCorridorResolverTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.fiat_payouts.enabled' => true]);
        config(['services.campay.enabled' => true]);
    }

    public function test_resolves_provider_from_country_currency_rail_and_operator(): void
    {
        $registry = new PayoutProviderRegistry();
        $provider = new class implements PayoutProvider, PayoutRailCapabilities {
            public function identifier(): string { return 'campay'; }
            public function countries(): array { return ['CM']; }
            public function currencies(): array { return ['XAF']; }
            public function operators(): array { return ['MTN', 'ORANGE']; }
            public function rails(): array { return ['mobile_money']; }
            public function submit(array $transfer): array { return []; }
            public function status(string $providerReference): array { return []; }
        };
        $registry->register($provider);
        PayoutProviderConfiguration::query()->where('identifier', 'campay')->update([
            'enabled' => true,
            'is_default' => true,
        ]);

        $transaction = new PayoutTransaction([
            'country_code' => 'CM',
            'currency_code' => 'XAF',
            'payout_rail' => 'mobile_money',
            'operator' => 'MTN',
        ]);

        $this->assertSame($provider, app(PayoutCorridorResolver::class, ['providers' => $registry])->resolve($transaction));
    }

    public function test_database_routing_configuration_can_only_narrow_adapter_capabilities(): void
    {
        $registry = new PayoutProviderRegistry();
        $provider = new class implements PayoutProvider, PayoutRailCapabilities {
            public function identifier(): string { return 'campay'; }
            public function countries(): array { return ['CM']; }
            public function currencies(): array { return ['XAF']; }
            public function operators(): array { return ['MTN', 'ORANGE']; }
            public function rails(): array { return ['mobile_money']; }
            public function submit(array $transfer): array { return []; }
            public function status(string $providerReference): array { return []; }
        };
        $registry->register($provider);
        PayoutProviderConfiguration::query()->where('identifier', 'campay')->firstOrFail()->forceFill([
            'enabled' => true,
            'is_default' => true,
            'operators' => ['MTN'],
        ])->save();

        $this->assertSame([$provider], $registry->supporting('CM', 'XAF', 'MTN'));
        $this->assertSame([], $registry->supporting('CM', 'XAF', 'ORANGE'));
        $this->assertSame([], $registry->supporting('NG', 'XAF', 'MTN'));
    }

    public function test_rejects_unsupported_rail_even_when_provider_supports_market_and_operator(): void
    {
        $registry = new PayoutProviderRegistry();
        $provider = new class implements PayoutProvider, PayoutRailCapabilities {
            public function identifier(): string { return 'campay'; }
            public function countries(): array { return ['CM']; }
            public function currencies(): array { return ['XAF']; }
            public function operators(): array { return ['MTN']; }
            public function rails(): array { return ['mobile_money']; }
            public function submit(array $transfer): array { return []; }
            public function status(string $providerReference): array { return []; }
        };
        $registry->register($provider);
        PayoutProviderConfiguration::query()->where('identifier', 'campay')->update(['enabled' => true]);

        $transaction = new PayoutTransaction([
            'country_code' => 'CM',
            'currency_code' => 'XAF',
            'payout_rail' => 'bank_transfer',
            'operator' => 'MTN',
        ]);

        $this->expectException(RuntimeException::class);
        app(PayoutCorridorResolver::class, ['providers' => $registry])->resolve($transaction);
    }

    public function test_global_payout_kill_switch_blocks_corridor_resolution(): void
    {
        config(['services.fiat_payouts.enabled' => false]);
        $transaction = new PayoutTransaction([
            'country_code' => 'CM',
            'currency_code' => 'XAF',
            'payout_rail' => 'mobile_money',
            'operator' => 'MTN',
        ]);

        $this->expectException(RuntimeException::class);
        app(PayoutCorridorResolver::class)->resolve($transaction);
    }
}
