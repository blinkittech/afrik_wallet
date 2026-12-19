<?php

namespace Tests\Feature\Compliance;

use Illuminate\Support\Str;

use App\Middleware\Compliance\Risk\PayoutRiskAssessmentService;
use App\Models\PayoutRiskAssessment;
use App\Models\PayoutTransaction;
use App\Models\PayoutMarketRiskPolicy;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CanonicalPayoutRiskAssessmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_cannot_decide_a_risk_assessment_for_their_own_transaction(): void
    {
        $admin = User::factory()->create([
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(),
            'is_admin' => true,
        ]);
        $token = Str::random(80);
        $admin->forceFill([
            'api_token_hash' => hash('sha256', $token),
            'api_token_expires_at' => now()->addDay(),
        ])->save();

        $assessment = PayoutRiskAssessment::query()->create([
            'payout_id' => null,
            'payout_transaction_id' => null,
            'bitcoin_payout_id' => null,
            'lightning_payment_id' => null,
            'user_id' => $admin->getKey(),
            'country_code' => 'CM',
            'currency_code' => 'XAF',
            'amount_minor' => 1000,
            'risk_score' => 90,
            'decision' => 'manual_review',
            'status' => PayoutRiskAssessment::STATUS_PENDING,
            'reasons' => ['self-review regression test'],
        ]);

        $this->withToken($token)
            ->postJson("/api/admin/compliance/payout-risk-assessments/{$assessment->id}/decision", [
                'decision' => 'clear',
                'reason' => 'Attempt to clear a risk assessment belonging to the reviewer.',
            ])
            ->assertForbidden();

        $this->assertSame(PayoutRiskAssessment::STATUS_PENDING, $assessment->fresh()->status);
        $this->assertNull($assessment->fresh()->reviewed_by);
    }

    public function test_database_market_risk_policy_takes_precedence_over_legacy_environment_threshold(): void
    {
        config(['customer_kyc.risk.manual_review_thresholds.CM.XAF' => 100000]);
        PayoutMarketRiskPolicy::query()->updateOrCreate(
            ['country_code' => 'CM', 'currency_code' => 'XAF'],
            ['manual_review_threshold_minor' => 10000, 'enabled' => true],
        );
        $user = User::factory()->create();
        $wallet = Wallet::query()->create([
            'user_id' => $user->getKey(), 'asset' => 'BTC', 'network' => 'main', 'status' => 'active',
        ]);
        $payout = PayoutTransaction::query()->create([
            'legacy_btc_mobile_money_payout_id' => null, 'user_id' => $user->getKey(),
            'wallet_id' => $wallet->id, 'reference' => 'AFRIK-RISK-DB-' . strtoupper(fake()->unique()->lexify('??????')),
            'idempotency_key' => (string) fake()->uuid(), 'network' => 'main',
            'country_code' => 'CM', 'currency_code' => 'XAF', 'payout_rail' => 'mobile_money',
            'operator' => 'MTN', 'recipient_reference' => '237670000000',
            'recipient_details' => ['phone' => '237670000000'], 'wallet_source' => 'onchain',
            'funding_source' => 'internal', 'amount_sats' => 100000,
            'gross_amount_minor' => 20000, 'recipient_amount_minor' => 19000,
            'provider_fee_minor' => 1000, 'platform_fee_minor' => 0,
            'status' => PayoutTransaction::STATUS_PENDING_2FA,
        ]);

        $result = app(PayoutRiskAssessmentService::class)->assess($user, $payout);

        $this->assertSame('pending_review', $result['status']);
        $this->assertSame(10000, $result['reasons'][0]['threshold_amount_minor']);
    }

    public function test_high_value_canonical_payout_creates_risk_assessment_without_legacy_row(): void
    {
        config(['customer_kyc.risk.manual_review_thresholds.CM.XAF' => 10000]);
        PayoutMarketRiskPolicy::query()->updateOrCreate(
            ['country_code' => 'CM', 'currency_code' => 'XAF'],
            ['manual_review_threshold_minor' => 10000, 'enabled' => true],
        );
        $user = User::factory()->create();
        $wallet = Wallet::query()->create([
            'user_id' => $user->getKey(), 'asset' => 'BTC', 'network' => 'main', 'status' => 'active',
        ]);
        $payout = PayoutTransaction::query()->create([
            'legacy_btc_mobile_money_payout_id' => null, 'user_id' => $user->getKey(),
            'wallet_id' => $wallet->id, 'reference' => 'AFRIK-RISK-' . strtoupper(fake()->unique()->lexify('??????')),
            'idempotency_key' => (string) fake()->uuid(), 'network' => 'main',
            'country_code' => 'CM', 'currency_code' => 'XAF', 'payout_rail' => 'mobile_money',
            'operator' => 'MTN', 'recipient_reference' => '237670000000',
            'recipient_details' => ['phone' => '237670000000'], 'wallet_source' => 'onchain',
            'funding_source' => 'internal', 'amount_sats' => 100000,
            'gross_amount_minor' => 20000, 'recipient_amount_minor' => 19000,
            'provider_fee_minor' => 1000, 'platform_fee_minor' => 0,
            'status' => PayoutTransaction::STATUS_PENDING_2FA,
        ]);

        $result = app(PayoutRiskAssessmentService::class)->assess($user, $payout);

        $this->assertSame('pending_review', $result['status']);
        $this->assertDatabaseHas('payout_risk_assessments', [
            'payout_id' => null,
            'payout_transaction_id' => $payout->id,
            'user_id' => $user->getKey(),
            'status' => PayoutRiskAssessment::STATUS_PENDING,
            'amount_minor' => 19000,
        ]);
    }
}
