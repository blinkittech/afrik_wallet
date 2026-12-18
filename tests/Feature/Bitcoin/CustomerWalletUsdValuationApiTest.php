<?php

namespace Tests\Feature\Bitcoin;

use App\Middleware\Pricing\BitcoinUsdMarketPriceService;
use App\Models\User;
use App\Services\Bitcoin\BitcoinBalanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class CustomerWalletUsdValuationApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_wallet_balance_keeps_ledger_values_and_adds_indicative_usd_valuation(): void
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(),
        ]);
        $plainToken = Str::random(80);
        $user->forceFill([
            'api_token_hash' => hash('sha256', $plainToken),
            'api_token_expires_at' => now()->addDay(),
        ])->save();

        $balances = Mockery::mock(BitcoinBalanceService::class);
        $balances->shouldReceive('getSummary')->once()->andReturn([
            'asset' => 'BTC',
            'total_balance_sats' => 250000,
            'total_balance_btc' => '0.00250000',
            'available_balance_sats' => 200000,
            'available_balance_btc' => '0.00200000',
            'reserved_balance_sats' => 50000,
            'reserved_balance_btc' => '0.00050000',
            'pending_deposits_sats' => 10000,
            'pending_deposits_btc' => '0.00010000',
        ]);
        $market = Mockery::mock(BitcoinUsdMarketPriceService::class);
        $market->shouldReceive('getBtcUsd')->once()->andReturn([
            'rate' => 100000,
            'retrieved_at' => now()->toIso8601String(),
            'is_stale' => false,
        ]);
        $this->app->instance(BitcoinBalanceService::class, $balances);
        $this->app->instance(BitcoinUsdMarketPriceService::class, $market);

        $this->withToken($plainToken)->getJson('/api/wallet/balance')
            ->assertOk()
            ->assertJsonPath('data.total_balance_sats', 250000)
            ->assertJsonPath('data.total_balance_btc', '0.00250000')
            ->assertJsonPath('data.fiat_valuation.currency', 'USD')
            ->assertJsonPath('data.fiat_valuation.total_balance_minor', 25000)
            ->assertJsonPath('data.fiat_valuation.available_balance_minor', 20000)
            ->assertJsonPath('data.fiat_valuation.reserved_balance_minor', 5000);
    }
}
