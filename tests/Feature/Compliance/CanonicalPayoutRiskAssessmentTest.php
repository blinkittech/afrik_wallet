<?php

namespace Tests\Feature\Compliance;

use App\Middleware\Compliance\Risk\PayoutRiskAssessmentService;
use App\Models\PayoutRiskAssessment;
use App\Models\PayoutTransaction;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CanonicalPayoutRiskAssessmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_high_value_canonical_payout_creates_risk_assessment_without_legacy_row(): void
    {
        config(['customer_kyc.risk.manual_review_thresholds.CM.XAF' => 10000]);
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
