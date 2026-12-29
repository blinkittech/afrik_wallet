<?php

namespace Tests\Feature\Customer;

use App\Models\TransactionLimitPolicy;
use App\Models\TransactionLimitReservation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class CustomerTransactionLimitsSettingsApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_can_read_applicable_limits_and_remaining_usage_without_reserving_funds(): void
    {
        // Keep this API snapshot deterministic even when the developer's
        // local or VPS .env enables operational payout switches.
        config([
            'middleware.market.currency_by_country' => ['CM' => 'XAF'],
            'bitcoin.payouts.enabled' => false,
            'bitcoin.lightning.enabled' => false,
            'services.fiat_payouts.enabled' => false,
        ]);
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(),
        ]);
        $user->profile()->create(['country_code' => 'CM', 'city' => 'Douala', 'address_line_1' => 'Customer Road']);

        foreach ([
            ['btc_layer1_send', 'SAT'],
            ['lightning_send', 'SAT'],
            ['btc_fiat_payout', 'XAF'],
        ] as [$type, $denomination]) {
            TransactionLimitPolicy::query()->create([
                'transaction_type' => $type,
                'country_code' => 'CM',
                'kyc_status' => 'unverified',
                'denomination' => $denomination,
                'single_limit' => 1000,
                'daily_limit' => 2000,
                'monthly_limit' => 5000,
                'is_enabled' => true,
            ]);
        }

        TransactionLimitReservation::query()->create([
            'user_id' => $user->getKey(),
            'transaction_type' => 'btc_layer1_send',
            'transaction_reference' => 'existing-reservation',
            'country_code' => 'CM',
            'kyc_status' => 'unverified',
            'denomination' => 'SAT',
            'amount' => 500,
            'status' => TransactionLimitReservation::RESERVED,
            'reserved_at' => now(),
        ]);

        $token = $this->issueToken($user);
        $this->withToken($token)->getJson('/api/settings/transaction-limits')
            ->assertOk()
            ->assertJsonPath('data.country_code', 'CM')
            ->assertJsonPath('data.transaction_limits.0.eligible', true)
            ->assertJsonPath('data.transaction_limits.0.operational_availability.enabled', false)
            ->assertJsonPath('data.transaction_limits.0.operational_availability.can_prepare', false)
            ->assertJsonPath('data.transaction_limits.1.operational_availability.enabled', false)
            ->assertJsonPath('data.transaction_limits.1.operational_availability.blocked_reason', 'lightning_disabled')
            ->assertJsonPath('data.transaction_limits.0.limits.daily', 2000)
            ->assertJsonPath('data.transaction_limits.0.usage.daily', 500)
            ->assertJsonPath('data.transaction_limits.0.remaining.daily', 1500)
            ->assertJsonPath('data.transaction_limits.2.denomination', 'XAF')
            ->assertJsonPath('data.transaction_limits.2.kyc_status', 'unverified')
            ->assertJsonPath('data.transaction_limits.2.kyc_policy.required', true)
            ->assertJsonPath('data.transaction_limits.2.eligible', true)
            ->assertJsonPath('data.transaction_limits.2.limits.single', 1000);

        $this->assertDatabaseCount('transaction_limit_reservations', 1);
    }

    public function test_customer_snapshot_marks_an_exhausted_daily_allowance_as_ineligible(): void
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(),
        ]);
        $user->profile()->create(['country_code' => 'CM', 'city' => 'Douala', 'address_line_1' => 'Customer Road']);
        TransactionLimitPolicy::query()->create([
            'transaction_type' => 'btc_layer1_send',
            'country_code' => 'CM',
            'kyc_status' => 'unverified',
            'denomination' => 'SAT',
            'single_limit' => 100,
            'daily_limit' => 100,
            'monthly_limit' => 500,
            'is_enabled' => true,
        ]);
        TransactionLimitReservation::query()->create([
            'user_id' => $user->getKey(),
            'transaction_type' => 'btc_layer1_send',
            'transaction_reference' => 'daily-cap-reservation',
            'country_code' => 'CM',
            'kyc_status' => 'unverified',
            'denomination' => 'SAT',
            'amount' => 100,
            'status' => TransactionLimitReservation::RESERVED,
            'reserved_at' => now(),
        ]);

        $this->withToken($this->issueToken($user))->getJson('/api/settings/transaction-limits')
            ->assertOk()
            ->assertJsonPath('data.transaction_limits.0.eligible', false)
            ->assertJsonPath('data.transaction_limits.0.blocked_reason', 'daily_limit_reached')
            ->assertJsonPath('data.transaction_limits.0.remaining.single', 0);
    }

    public function test_customer_cannot_read_another_users_limit_data_without_authentication(): void
    {
        $this->getJson('/api/settings/transaction-limits')->assertUnauthorized();
    }

    public function test_deployment_mandatory_kyc_still_blocks_unverified_fiat_snapshot(): void
    {
        config([
            'middleware.market.currency_by_country' => ['CM' => 'XAF'],
            'customer_kyc.payout_policy.mandatory_countries' => ['CM'],
            'services.fiat_payouts.enabled' => false,
        ]);
        $user = User::factory()->create([
            'email_verified_at' => now(), 'profile_completed_at' => now(), 'two_factor_enabled_at' => now(),
        ]);
        $user->profile()->create(['country_code' => 'CM', 'city' => 'Douala', 'address_line_1' => 'Customer Road']);
        TransactionLimitPolicy::query()->create([
            'transaction_type' => 'btc_fiat_payout', 'country_code' => 'CM',
            'kyc_status' => 'unverified', 'denomination' => 'XAF',
            'single_limit' => 50000, 'daily_limit' => 100000, 'monthly_limit' => 300000,
            'is_enabled' => true,
        ]);

        $this->withToken($this->issueToken($user))->getJson('/api/settings/transaction-limits')
            ->assertOk()
            ->assertJsonPath('data.transaction_limits.2.eligible', false)
            ->assertJsonPath('data.transaction_limits.2.blocked_reason', 'kyc_verification_required');
    }

    public function test_optional_kyc_fiat_snapshot_uses_shared_limits_without_legacy_country_limit_fields(): void
    {
        config([
            'middleware.market.currency_by_country' => ['CM' => 'XAF'],
            'services.fiat_payouts.enabled' => false,
        ]);
        $user = User::factory()->create([
            'email_verified_at' => now(), 'profile_completed_at' => now(), 'two_factor_enabled_at' => now(),
        ]);
        $user->profile()->create(['country_code' => 'CM', 'city' => 'Douala', 'address_line_1' => 'Customer Road']);
        \App\Models\CountryPayoutCompliancePolicy::query()->create([
            'country_code' => 'CM', 'currency_code' => 'XAF', 'kyc_required' => false,
        ]);
        TransactionLimitPolicy::query()->create([
            'transaction_type' => 'btc_fiat_payout', 'country_code' => 'CM',
            'kyc_status' => 'unverified', 'denomination' => 'XAF',
            'single_limit' => 50000, 'daily_limit' => 100000, 'monthly_limit' => 300000,
            'is_enabled' => true,
        ]);

        $this->withToken($this->issueToken($user))->getJson('/api/settings/transaction-limits')
            ->assertOk()
            ->assertJsonPath('data.transaction_limits.2.eligible', true)
            ->assertJsonPath('data.transaction_limits.2.limits.single', 50000)
            ->assertJsonPath('data.transaction_limits.2.kyc_policy.required', false);

        $this->assertDatabaseCount('transaction_limit_reservations', 0);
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
}
