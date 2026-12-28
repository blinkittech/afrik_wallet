<?php

namespace Tests\Feature\Bitcoin;

use App\Middleware\Contracts\Nodes\BitcoinNode;
use App\Models\User;
use App\Services\Bitcoin\BitcoinBalanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class BitcoinPayoutFeeEstimateApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_fee_preview_returns_maximum_send_amount_after_estimated_network_fee(): void
    {
        config([
            'bitcoin.enabled' => true,
            'bitcoin.network' => 'main',
            'bitcoin.payouts.enabled' => true,
            'bitcoin.payouts.max_fee_sats' => 50000,
        ]);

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

        $node = Mockery::mock(BitcoinNode::class);
        $node->shouldReceive('call')
            ->once()
            ->with('estimatesmartfee', [6])
            ->andReturn(['errors' => ['Insufficient data']]);
        $node->shouldReceive('call')
            ->once()
            ->with('estimatesmartfee', [3])
            ->andReturn(['feerate' => 0.00001]);

        $balances = Mockery::mock(BitcoinBalanceService::class);
        $balances->shouldReceive('getSummary')
            ->once()
            ->with(Mockery::on(fn ($candidate) => $candidate->is($user)), 'main')
            ->andReturn(['available_balance_sats' => 50000]);

        $this->app->instance(BitcoinNode::class, $node);
        $this->app->instance(BitcoinBalanceService::class, $balances);

        $this->withToken($plainToken)
            ->getJson('/api/bitcoin/payouts/fee-estimate')
            ->assertOk()
            ->assertJsonPath('data.network', 'main')
            ->assertJsonPath('data.target_blocks', 3)
            ->assertJsonPath('data.estimated_fee_sats', 250)
            ->assertJsonPath('data.available_balance_sats', 50000)
            ->assertJsonPath('data.max_send_amount_sats', 49750)
            ->assertJsonPath('data.max_send_amount_btc', '0.00049750')
            ->assertJsonPath('data.estimated_total_debit_sats', 50000);
    }

    public function test_customer_fee_preview_fails_closed_when_all_fee_targets_are_unavailable(): void
    {
        config([
            'bitcoin.enabled' => true,
            'bitcoin.network' => 'main',
            'bitcoin.payouts.enabled' => true,
        ]);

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

        $node = Mockery::mock(BitcoinNode::class);
        foreach ([6, 3, 2, 1] as $target) {
            $node->shouldReceive('call')
                ->once()
                ->with('estimatesmartfee', [$target])
                ->andReturn(['errors' => ['Insufficient data']]);
        }
        $this->app->instance(BitcoinNode::class, $node);

        $this->withToken($plainToken)
            ->getJson('/api/bitcoin/payouts/fee-estimate')
            ->assertStatus(503)
            ->assertJsonPath('error.code', 'fee_estimate_unavailable');
    }

    public function test_customer_fee_preview_fails_closed_when_payouts_are_disabled(): void
    {
        config(['bitcoin.payouts.enabled' => false]);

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

        $node = Mockery::mock(BitcoinNode::class);
        $node->shouldNotReceive('call');
        $this->app->instance(BitcoinNode::class, $node);

        $this->withToken($plainToken)
            ->getJson('/api/bitcoin/payouts/fee-estimate')
            ->assertStatus(503)
            ->assertJsonPath('error.code', 'bitcoin_payouts_disabled');
    }
}
