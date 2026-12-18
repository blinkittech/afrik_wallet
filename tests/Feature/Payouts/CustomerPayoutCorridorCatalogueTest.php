<?php

namespace Tests\Feature\Payouts;

use App\Middleware\Providers\Registry\PayoutProviderRegistry;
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

        $registry = Mockery::mock(PayoutProviderRegistry::class);
        $registry->shouldReceive('capabilities')->once()->with(true)->andReturn([[
            'identifier' => 'campay',
            'countries' => ['CM'],
            'currencies' => ['XAF'],
            'operators' => ['MTN', 'ORANGE'],
            'rails' => ['mobile_money'],
        ]]);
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
            ->assertJsonPath('data.available', true)
            ->assertJsonPath('data.corridors.0.country_code', 'CM')
            ->assertJsonPath('data.corridors.0.currency_code', 'XAF')
            ->assertJsonPath('data.corridors.0.operators.0', 'MTN');
    }

    public function test_customer_corridor_catalogue_fails_closed_without_admin_rate(): void
    {
        config([
            'services.fiat_payouts.enabled' => true,
            'services.usd_xaf.rate_milli' => null,
        ]);

        $registry = Mockery::mock(PayoutProviderRegistry::class);
        $registry->shouldNotReceive('capabilities');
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
