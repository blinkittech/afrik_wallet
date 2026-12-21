<?php

namespace Tests\Feature\Payouts;

use App\Middleware\Providers\Registry\PayoutProviderRegistry;
use App\Middleware\Contracts\Providers\PayoutProvider;
use App\Middleware\Contracts\Providers\PayoutRailCapabilities;
use App\Models\PayoutProviderConfiguration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class CustomerPayoutCorridorCatalogueTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_only_receives_enabled_supported_corridors_when_admin_rate_is_configured(): void
    {
        config([
            'services.fiat_payouts.enabled' => true,
            'services.usd_xaf.rate_milli' => 625000,
        ]);

        $provider = new class implements PayoutProvider, PayoutRailCapabilities {
            public function identifier(): string { return 'campay'; }
            public function countries(): array { return ['CM']; }
            public function currencies(): array { return ['XAF']; }
            public function operators(): array { return ['MTN', 'ORANGE']; }
            public function rails(): array { return ['mobile_money']; }
            public function submit(array $transfer): array { return []; }
            public function status(string $providerReference): array { return []; }
        };
        $registry = new PayoutProviderRegistry();
        $registry->register($provider);
        $this->app->instance(PayoutProviderRegistry::class, $registry);
        PayoutProviderConfiguration::query()->where('identifier', 'campay')->update([
            'enabled' => true,
            'is_default' => true,
        ]);
        config(['services.campay.enabled' => true]);

        $user = User::factory()->create([
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(),
        ]);
        $token = Str::random(80);
        $user->forceFill([
            'api_token_hash' => hash('sha256', $token),
            'api_token_expires_at' => now()->addDay(),
        ])->save();

        $this->withToken($token)->getJson('/api/payout-corridors')
            ->assertOk()
            ->assertJsonPath('data.available', true)
            ->assertJsonPath('data.corridors.0.country_code', 'CM')
            ->assertJsonPath('data.corridors.0.currency_code', 'XAF')
            ->assertJsonPath('data.corridors.0.operators.0', 'MTN')
            ->assertJsonPath('data.corridors.0.recipient_reference_field', 'phone');
    }

    public function test_customer_corridor_catalogue_fails_closed_without_admin_rate(): void
    {
        config([
            'services.fiat_payouts.enabled' => true,
            'services.usd_xaf.rate_milli' => null,
        ]);

        $registry = Mockery::mock(PayoutProviderRegistry::class);
        $registry->shouldNotReceive('supporting');
        $this->app->instance(PayoutProviderRegistry::class, $registry);

        $user = User::factory()->create([
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(),
        ]);
        $token = Str::random(80);
        $user->forceFill([
            'api_token_hash' => hash('sha256', $token),
            'api_token_expires_at' => now()->addDay(),
        ])->save();

        $this->withToken($token)->getJson('/api/payout-corridors')
            ->assertOk()
            ->assertJsonPath('data.available', false)
            ->assertJsonCount(0, 'data.corridors');
    }
}
