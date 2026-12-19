<?php

namespace Tests\Feature\Admin;

use App\Models\ActivityLog;
use App\Models\PayoutMarket;
use App\Models\PayoutMarketCurrency;
use App\Models\PayoutMarketRiskPolicy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminPayoutMarketRiskPolicyApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_read_and_update_a_market_risk_policy_with_audit(): void
    {
        $admin = User::factory()->create([
            'email_verified_at' => now(), 'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(), 'is_admin' => true,
        ]);
        $token = $this->issueToken($admin);
        $this->market('NG', 'NGN');
        PayoutMarketRiskPolicy::query()->where('country_code', 'NG')->where('currency_code', 'NGN')->delete();

        $this->withToken($token)->getJson('/api/admin/compliance/markets/NG/NGN/risk-policy')
            ->assertOk()->assertJsonPath('data.configured', false);

        $this->withToken($token)->putJson('/api/admin/compliance/markets/NG/NGN/risk-policy', [
            'manual_review_threshold_minor' => 2500000,
            'max_transactions_per_hour' => 4,
            'max_amount_per_hour' => 5000000,
            'enabled' => true,
            'reason' => 'Set Nigeria NGN payout risk controls after compliance review.',
        ])->assertOk()
            ->assertJsonPath('data.manual_review_threshold_minor', 2500000)
            ->assertJsonPath('data.max_transactions_per_hour', 4)
            ->assertJsonPath('data.enabled', true);

        $this->assertDatabaseHas('payout_market_risk_policies', [
            'country_code' => 'NG', 'currency_code' => 'NGN', 'manual_review_threshold_minor' => 2500000,
        ]);
        $audit = ActivityLog::query()->where('event', 'compliance.payout_market_risk_policy_updated')->latest('id')->firstOrFail();
        $this->assertSame($admin->getKey(), $audit->user_id);
        $this->assertSame('Set Nigeria NGN payout risk controls after compliance review.', $audit->metadata['reason']);
    }

    public function test_admin_cannot_configure_risk_policy_for_unconfigured_market_currency(): void
    {
        $admin = User::factory()->create([
            'email_verified_at' => now(), 'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(), 'is_admin' => true,
        ]);
        $this->market('NG', 'NGN');
        $this->withToken($this->issueToken($admin))->putJson('/api/admin/compliance/markets/NG/USD/risk-policy', [
            'manual_review_threshold_minor' => 1000,
            'reason' => 'Attempt to configure an unregistered market currency.',
        ])->assertStatus(422);
        $this->assertDatabaseMissing('payout_market_risk_policies', [
            'country_code' => 'NG', 'currency_code' => 'USD',
        ]);
    }

    public function test_market_risk_policy_can_be_disabled_without_deleting_its_configuration(): void
    {
        $admin = User::factory()->create([
            'email_verified_at' => now(), 'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(), 'is_admin' => true,
        ]);
        $this->market('NG', 'NGN');
        $policy = PayoutMarketRiskPolicy::query()->updateOrCreate(
            ['country_code' => 'NG', 'currency_code' => 'NGN'],
            ['manual_review_threshold_minor' => 1000, 'enabled' => true],
        );

        $this->withToken($this->issueToken($admin))->putJson('/api/admin/compliance/markets/NG/NGN/risk-policy', [
            'enabled' => false,
            'reason' => 'Disable this market risk rule pending updated compliance guidance.',
        ])->assertOk()->assertJsonPath('data.enabled', false);

        $this->assertSame(1000, $policy->fresh()->manual_review_threshold_minor);
    }

    private function issueToken(User $user): string
    {
        $token = Str::random(80);
        $user->forceFill([
            'api_token_hash' => hash('sha256', $token),
            'api_token_expires_at' => now()->addDay(),
        ])->save();

        return $token;
    }

    private function market(string $country, string $currency): void
    {
        $market = PayoutMarket::query()->create([
            'country_code' => $country, 'country_name' => 'Nigeria', 'enabled' => true,
            'default_adapter' => 'graph',
        ]);
        PayoutMarketCurrency::query()->create([
            'payout_market_id' => $market->id, 'currency_code' => $currency,
            'currency_name' => 'Naira', 'minor_unit_exponent' => 2, 'enabled' => true,
            'adapter_identifier' => 'graph', 'payout_rail' => 'bank_transfer',
            'recipient_schema' => ['account_number' => ['required' => true]],
        ]);
    }
}
