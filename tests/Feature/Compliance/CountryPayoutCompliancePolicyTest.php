<?php

namespace Tests\Feature\Compliance;

use App\Models\User;
use App\Models\Wallet;
use App\Models\PayoutTransaction;
use App\Models\TransactionLimitPolicy;
use App\Models\TransactionLimitReservation;
use App\Models\PayoutMarketRiskPolicy;
use App\Middleware\Compliance\Policies\CustomerKycEligibilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use Tests\TestCase;

class CountryPayoutCompliancePolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_enable_optional_kyc_with_currency_scoped_minor_unit_limits(): void
    {
        Config::set('middleware.market.currency_by_country', ['CM' => 'XAF', 'NG' => 'NGN']);
        $admin = $this->admin();
        $this->withToken($this->issueToken($admin))->putJson('/api/admin/compliance/countries/CM/payout-policy', [
            'currency_code' => 'XAF', 'kyc_required' => false,
            'unverified_single_limit_minor' => 25000,
            'unverified_daily_limit_minor' => 100000,
            'unverified_monthly_limit_minor' => 500000,
            'reason' => 'Enable limited low-value payouts to support Bitcoin adoption.',
        ])->assertOk()->assertJsonPath('data.currency_code', 'XAF')
            ->assertJsonPath('data.unverified_single_limit_minor', 25000);

        $this->assertDatabaseHas('country_payout_compliance_policies', [
            'country_code' => 'CM', 'currency_code' => 'XAF', 'kyc_required' => false,
            'unverified_single_limit_minor' => 25000,
            'unverified_daily_limit_minor' => 100000,
            'unverified_monthly_limit_minor' => 500000,
            'updated_by' => $admin->getKey(),
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->getKey(),
            'event' => 'compliance.country_payout_policy_updated',
        ]);
        $audit = \App\Models\ActivityLog::query()->where('event', 'compliance.country_payout_policy_updated')->latest('id')->firstOrFail();
        $this->assertTrue((bool) $audit->metadata['before']['kyc_required']);
        $this->assertFalse((bool) $audit->metadata['after']['kyc_required']);
        $this->assertSame(25000, $audit->metadata['after']['unverified_single_limit_minor']);
    }

    public function test_policy_rejects_currency_not_configured_for_country(): void
    {
        Config::set('middleware.market.currency_by_country', ['CM' => 'XAF', 'NG' => 'NGN']);
        $admin = $this->admin();
        $this->withToken($this->issueToken($admin))->putJson('/api/admin/compliance/countries/NG/payout-policy', [
            'currency_code' => 'XAF', 'kyc_required' => true,
            'reason' => 'Reject incorrect country currency configuration.',
        ])->assertUnprocessable();
    }

    public function test_optional_kyc_country_policy_uses_the_shared_transaction_limit_engine(): void
    {
        Config::set('middleware.market.currency_by_country', ['CM' => 'XAF']);
        $admin = $this->admin();
        $this->withToken($this->issueToken($admin))->putJson('/api/admin/compliance/countries/CM/payout-policy', [
            'currency_code' => 'XAF', 'kyc_required' => false,
            'reason' => 'Allow unverified customers subject to shared transaction limits.',
        ])->assertOk()->assertJsonPath('data.kyc_mode', 'optional');

        $this->assertDatabaseHas('country_payout_compliance_policies', [
            'country_code' => 'CM', 'currency_code' => 'XAF', 'kyc_required' => false,
            'unverified_single_limit_minor' => null,
            'unverified_daily_limit_minor' => null,
            'unverified_monthly_limit_minor' => null,
        ]);
    }

    public function test_deployment_can_make_kyc_mandatory_for_a_country(): void
    {
        Config::set('customer_kyc.payout_policy.mandatory_countries', ['CM']);
        Config::set('middleware.market.currency_by_country', ['CM' => 'XAF']);
        $admin = $this->admin();
        $this->withToken($this->issueToken($admin))->putJson('/api/admin/compliance/countries/CM/payout-policy', [
            'currency_code' => 'XAF', 'kyc_required' => false,
            'unverified_single_limit_minor' => 25000,
            'unverified_daily_limit_minor' => 100000,
            'unverified_monthly_limit_minor' => 500000,
            'reason' => 'Attempt to disable mandatory identity verification.',
        ])->assertStatus(422);
        $this->assertDatabaseMissing('country_payout_compliance_policies', ['country_code' => 'CM']);
    }

    public function test_country_kyc_required_flag_does_not_override_unverified_shared_limit_policy(): void
    {
        Config::set('middleware.market.currency_by_country', ['CM' => 'XAF']);
        Config::set('customer_kyc.payout_policy.kyc_required', true);
        $user = User::factory()->create();
        $wallet = Wallet::query()->create([
            'user_id' => $user->getKey(), 'asset' => 'BTC', 'network' => 'main', 'status' => 'active',
        ]);
        \App\Models\CountryPayoutCompliancePolicy::query()->create([
            'country_code' => 'CM', 'currency_code' => 'XAF', 'kyc_required' => true,
        ]);
        TransactionLimitPolicy::query()->create([
            'transaction_type' => 'btc_fiat_payout', 'country_code' => 'CM',
            'kyc_status' => 'unverified', 'denomination' => 'XAF',
            'single_limit' => 50000, 'daily_limit' => 100000, 'monthly_limit' => 300000,
            'is_enabled' => true,
        ]);
        $payout = PayoutTransaction::query()->create([
            'legacy_btc_mobile_money_payout_id' => null, 'user_id' => $user->getKey(),
            'wallet_id' => $wallet->id, 'reference' => 'AFRIK-KYC-LIMIT-'.strtoupper(fake()->unique()->lexify('??????')),
            'idempotency_key' => (string) fake()->uuid(), 'network' => 'main',
            'country_code' => 'CM', 'currency_code' => 'XAF', 'payout_rail' => 'mobile_money',
            'operator' => 'MTN', 'recipient_reference' => '237670000000',
            'recipient_details' => ['phone' => '237670000000'], 'wallet_source' => 'onchain',
            'funding_source' => 'internal', 'amount_sats' => 100000,
            'gross_amount_minor' => 30000, 'recipient_amount_minor' => 30000,
            'provider_fee_minor' => 0, 'platform_fee_minor' => 0,
            'status' => PayoutTransaction::STATUS_PENDING_2FA,
        ]);

        $result = app(CustomerKycEligibilityService::class)->assertEligible($user, $payout);

        $this->assertTrue($result['unverified']);
        $this->assertTrue($result['kyc_required']);
        $this->assertDatabaseHas('transaction_limit_reservations', [
            'transaction_type' => 'btc_fiat_payout', 'transaction_reference' => $payout->reference,
            'status' => TransactionLimitReservation::RESERVED, 'denomination' => 'XAF',
        ]);
        $this->assertDatabaseMissing('payout_limit_reservations', [
            'payout_transaction_id' => $payout->id,
        ]);
    }

    public function test_fiat_manual_review_reserves_allowance_before_waiting_for_compliance_decision(): void
    {
        Config::set('middleware.market.currency_by_country', ['CM' => 'XAF']);
        Config::set('customer_kyc.payout_policy.kyc_required', false);
        Config::set('customer_kyc.risk.manual_review_thresholds.CM.XAF', 10000);
        PayoutMarketRiskPolicy::query()->updateOrCreate(
            ['country_code' => 'CM', 'currency_code' => 'XAF'],
            ['manual_review_threshold_minor' => 10000, 'enabled' => true],
        );
        $user = User::factory()->create();
        $wallet = Wallet::query()->create([
            'user_id' => $user->getKey(), 'asset' => 'BTC', 'network' => 'main', 'status' => 'active',
        ]);
        \App\Models\CountryPayoutCompliancePolicy::query()->create([
            'country_code' => 'CM', 'currency_code' => 'XAF', 'kyc_required' => false,
        ]);
        TransactionLimitPolicy::query()->create([
            'transaction_type' => 'btc_fiat_payout', 'country_code' => 'CM',
            'kyc_status' => 'unverified', 'denomination' => 'XAF',
            'single_limit' => 50000, 'daily_limit' => 100000, 'monthly_limit' => 300000,
            'is_enabled' => true,
        ]);
        $payout = PayoutTransaction::query()->create([
            'legacy_btc_mobile_money_payout_id' => null, 'user_id' => $user->getKey(),
            'wallet_id' => $wallet->id, 'reference' => 'AFRIK-KYC-RISK-'.strtoupper(fake()->unique()->lexify('??????')),
            'idempotency_key' => (string) fake()->uuid(), 'network' => 'main',
            'country_code' => 'CM', 'currency_code' => 'XAF', 'payout_rail' => 'mobile_money',
            'operator' => 'MTN', 'recipient_reference' => '237670000000',
            'recipient_details' => ['phone' => '237670000000'], 'wallet_source' => 'onchain',
            'funding_source' => 'internal', 'amount_sats' => 100000,
            'gross_amount_minor' => 30000, 'recipient_amount_minor' => 30000,
            'provider_fee_minor' => 0, 'platform_fee_minor' => 0,
            'quote_expires_at' => now()->addMinutes(5), 'challenge_expires_at' => now()->addMinutes(5),
            'status' => PayoutTransaction::STATUS_PENDING_2FA,
        ]);

        $result = app(CustomerKycEligibilityService::class)->assertEligible($user, $payout);

        $this->assertSame('pending_review', $result['risk_status']);
        $this->assertSame(PayoutTransaction::STATUS_COMPLIANCE_REVIEW, $payout->fresh()->status);
        $this->assertDatabaseHas('transaction_limit_reservations', [
            'transaction_type' => 'btc_fiat_payout', 'transaction_reference' => $payout->reference,
            'status' => TransactionLimitReservation::RESERVED, 'amount' => 30000,
        ]);
        $this->assertDatabaseHas('payout_risk_assessments', [
            'payout_transaction_id' => $payout->id, 'status' => \App\Models\PayoutRiskAssessment::STATUS_PENDING,
        ]);
    }

    public function test_optional_kyc_payout_fails_closed_without_a_shared_transaction_limit_policy(): void
    {
        Config::set('middleware.market.currency_by_country', ['CM' => 'XAF']);
        $user = User::factory()->create();
        $wallet = Wallet::query()->create([
            'user_id' => $user->getKey(), 'asset' => 'BTC', 'network' => 'main', 'status' => 'active',
        ]);
        \App\Models\CountryPayoutCompliancePolicy::query()->create([
            'country_code' => 'CM', 'currency_code' => 'XAF', 'kyc_required' => false,
        ]);
        $payout = PayoutTransaction::query()->create([
            'legacy_btc_mobile_money_payout_id' => null, 'user_id' => $user->getKey(),
            'wallet_id' => $wallet->id, 'reference' => 'AFRIK-KYC-NO-POLICY-'.strtoupper(fake()->unique()->lexify('??????')),
            'idempotency_key' => (string) fake()->uuid(), 'network' => 'main',
            'country_code' => 'CM', 'currency_code' => 'XAF', 'payout_rail' => 'mobile_money',
            'operator' => 'MTN', 'recipient_reference' => '237670000000',
            'recipient_details' => ['phone' => '237670000000'], 'wallet_source' => 'onchain',
            'funding_source' => 'internal', 'amount_sats' => 100000,
            'gross_amount_minor' => 30000, 'recipient_amount_minor' => 30000,
            'provider_fee_minor' => 0, 'platform_fee_minor' => 0,
            'status' => PayoutTransaction::STATUS_PENDING_2FA,
        ]);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(CustomerKycEligibilityService::class)->assertEligible($user, $payout);
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['email_verified_at' => now(), 'profile_completed_at' => now(), 'two_factor_enabled_at' => now(), 'is_admin' => true]);
        $admin->profile()->create(['phone_e164' => '+237670000333', 'country_code' => 'CM', 'city' => 'Douala', 'address_line_1' => 'Admin Road']);
        return $admin;
    }

    private function issueToken(User $user): string
    {
        $token = Str::random(80);
        $user->forceFill(['api_token_hash' => hash('sha256', $token), 'api_token_expires_at' => now()->addDay()])->save();
        return $token;
    }
}
