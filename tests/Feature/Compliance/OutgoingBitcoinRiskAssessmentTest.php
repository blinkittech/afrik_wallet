<?php

namespace Tests\Feature\Compliance;

use App\Middleware\Compliance\Risk\PayoutRiskAssessmentService;
use App\Models\BitcoinPayout;
use App\Models\LightningPayment;
use App\Models\PayoutRiskAssessment;
use App\Models\TransactionLimitReservation;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OutgoingBitcoinRiskAssessmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_high_value_bitcoin_layer_one_send_enters_manual_review(): void
    {
        config(['customer_kyc.risk.manual_review_thresholds.CM.SAT' => 100000]);
        $user = User::factory()->create();
        $wallet = $this->wallet($user);
        $payout = BitcoinPayout::query()->create([
            'user_id' => $user->getKey(), 'wallet_id' => $wallet->id,
            'reference' => 'BTC-RISK-'.strtoupper(fake()->lexify('??????')),
            'idempotency_key' => (string) fake()->uuid(), 'network' => 'main',
            'recipient_address' => 'bc1qexampleaddress000000000000000000000000',
            'amount_sats' => 100000, 'fee_sats' => 1000, 'total_debit_sats' => 101000,
            'status' => BitcoinPayout::STATUS_PENDING_2FA, 'challenge_expires_at' => now()->addMinutes(5),
        ]);

        $result = app(PayoutRiskAssessmentService::class)->assessBitcoinOutgoing($user, $payout, 'btc_layer1_send');

        $this->assertSame('pending_review', $result['status']);
        $this->assertDatabaseHas('payout_risk_assessments', [
            'bitcoin_payout_id' => $payout->id, 'lightning_payment_id' => null,
            'currency_code' => 'SAT', 'amount_minor' => 101000,
            'status' => PayoutRiskAssessment::STATUS_PENDING,
        ]);
    }

    public function test_high_value_lightning_send_enters_the_same_manual_review_queue(): void
    {
        config(['customer_kyc.risk.manual_review_thresholds.CM.SAT' => 50000]);
        $user = User::factory()->create();
        $wallet = $this->wallet($user);
        $payment = LightningPayment::query()->create([
            'user_id' => $user->getKey(), 'wallet_id' => $wallet->id,
            'reference' => 'LN-RISK-'.strtoupper(fake()->lexify('??????')),
            'network' => 'main', 'direction' => LightningPayment::DIRECTION_OUTGOING,
            'payment_hash' => hash('sha256', fake()->uuid()), 'payment_request' => 'lnbc-test-risk-invoice',
            'amount_sats' => 50000, 'amount_msat' => 50000000, 'fee_limit_sats' => 1000,
            'status' => LightningPayment::STATUS_PENDING_2FA,
            'challenge_expires_at' => now()->addMinutes(5), 'expires_at' => now()->addMinutes(10),
        ]);

        $result = app(PayoutRiskAssessmentService::class)->assessBitcoinOutgoing($user, $payment, 'lightning_send');

        $this->assertSame('pending_review', $result['status']);
        $this->assertDatabaseHas('payout_risk_assessments', [
            'bitcoin_payout_id' => null, 'lightning_payment_id' => $payment->id,
            'currency_code' => 'SAT', 'amount_minor' => 51000,
            'status' => PayoutRiskAssessment::STATUS_PENDING,
        ]);
    }

    public function test_hourly_velocity_threshold_creates_manual_review(): void
    {
        config(['customer_kyc.risk.velocity_limits.CM.SAT' => [
            'max_transactions_per_hour' => 1,
            'max_amount_per_hour' => 0,
        ]]);
        $user = User::factory()->create();
        $wallet = $this->wallet($user);
        TransactionLimitReservation::query()->create([
            'user_id' => $user->getKey(), 'transaction_type' => 'btc_layer1_send',
            'transaction_reference' => 'BTC-VELOCITY-PRIOR', 'country_code' => 'CM',
            'kyc_status' => 'unverified', 'denomination' => 'SAT', 'amount' => 100,
            'status' => TransactionLimitReservation::RESERVED, 'reserved_at' => now(),
        ]);
        $payout = BitcoinPayout::query()->create([
            'user_id' => $user->getKey(), 'wallet_id' => $wallet->id,
            'reference' => 'BTC-VELOCITY-'.strtoupper(fake()->lexify('??????')),
            'idempotency_key' => (string) fake()->uuid(), 'network' => 'main',
            'recipient_address' => 'bc1qexampleaddress000000000000000000000000',
            'amount_sats' => 100, 'fee_sats' => 1, 'total_debit_sats' => 101,
            'status' => BitcoinPayout::STATUS_PENDING_2FA, 'challenge_expires_at' => now()->addMinutes(5),
        ]);
        TransactionLimitReservation::query()->create([
            'user_id' => $user->getKey(), 'transaction_type' => 'btc_layer1_send',
            'transaction_reference' => $payout->reference, 'country_code' => 'CM',
            'kyc_status' => 'unverified', 'denomination' => 'SAT', 'amount' => 101,
            'status' => TransactionLimitReservation::RESERVED, 'reserved_at' => now(),
        ]);

        $result = app(PayoutRiskAssessmentService::class)->assessBitcoinOutgoing($user, $payout, 'btc_layer1_send');

        $this->assertSame('pending_review', $result['status']);
        $this->assertContains('outgoing_velocity_count', array_column($result['reasons'], 'code'));
    }

    private function wallet(User $user): Wallet
    {
        return Wallet::query()->create([
            'user_id' => $user->getKey(), 'asset' => 'BTC', 'network' => 'main', 'status' => 'active',
        ]);
    }
}
