<?php

namespace Tests\Feature\Admin;

use App\Middleware\Payments\Payouts\PayoutExecutionOrchestrator;
use App\Models\BtcMobileMoneyPayout;
use App\Models\BitcoinPayout;
use App\Models\LightningPayment;
use App\Models\TransactionLimitReservation;
use App\Models\PayoutTransaction;
use App\Models\PayoutRiskAssessment;
use App\Models\PayoutLimitReservation;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class AdminPayoutTransactionOperationsApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_link_a_verified_provider_reference_to_an_uncertain_canonical_payout(): void
    {
        $admin = $this->admin();
        [$legacy, $canonical] = $this->payout([
            'status' => BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN,
            'submission_started_at' => now()->subMinutes(20),
            'ledger_posted_at' => now()->subMinutes(19),
        ], [
            'status' => PayoutTransaction::STATUS_PROVIDER_UNKNOWN,
            'provider_submission_claimed_at' => now()->subMinutes(20),
            'ledger_posted_at' => now()->subMinutes(19),
        ]);

        $this->withToken($this->issueToken($admin))
            ->postJson('/api/admin/payout-transactions/' . $canonical->id . '/provider-reference', [
                'provider_reference' => 'CAMPAY-MANUAL-REF-001',
                'provider_verified' => true,
                'reason' => 'Verified against the assigned provider transaction history.',
            ])
            ->assertOk()
            ->assertJsonPath('data.provider_reference', 'CAMPAY-MANUAL-REF-001')
            ->assertJsonPath('data.status', 'processing');

        $this->assertSame('CAMPAY-MANUAL-REF-001', $legacy->fresh()->provider_reference);
        $this->assertSame('CAMPAY-MANUAL-REF-001', $canonical->fresh()->provider_reference);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->getKey(),
            'event' => 'bitcoin.payout.provider_reference_linked',
        ]);
    }

    public function test_admin_cannot_link_provider_reference_without_explicit_verification(): void
    {
        $admin = $this->admin();
        [, $canonical] = $this->payout([
            'status' => BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN,
            'submission_started_at' => now()->subMinutes(20),
            'ledger_posted_at' => now()->subMinutes(19),
        ], [
            'status' => PayoutTransaction::STATUS_PROVIDER_UNKNOWN,
            'provider_submission_claimed_at' => now()->subMinutes(20),
            'ledger_posted_at' => now()->subMinutes(19),
        ]);

        $this->withToken($this->issueToken($admin))
            ->postJson('/api/admin/payout-transactions/' . $canonical->id . '/provider-reference', [
                'provider_reference' => 'CAMPAY-MANUAL-REF-002',
                'reason' => 'Provider details were reviewed.',
            ])
            ->assertUnprocessable();

        $this->assertNull($canonical->fresh()->provider_reference);
    }

    public function test_admin_can_release_only_a_stale_unknown_payout_after_confirming_provider_absence(): void
    {
        $admin = $this->admin();
        [$legacy, $canonical] = $this->payout([
            'status' => BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN,
            'submission_started_at' => now()->subMinutes(20),
        ], [
            'status' => PayoutTransaction::STATUS_PROVIDER_UNKNOWN,
            'provider_submission_claimed_at' => now()->subMinutes(20),
        ]);
        $limitReservation = PayoutLimitReservation::query()->create([
            'payout_id' => $legacy->id,
            'payout_transaction_id' => $canonical->id,
            'user_id' => $legacy->user_id,
            'country_code' => 'CM',
            'currency_code' => 'XAF',
            'amount_minor' => 59400,
            'status' => PayoutLimitReservation::STATUS_RESERVED,
            'reserved_at' => now()->subMinutes(20),
        ]);

        $this->withToken($this->issueToken($admin))
            ->postJson('/api/admin/payout-transactions/' . $canonical->id . '/release-unknown-reservation', [
                'provider_absence_verified' => true,
                'reason' => 'Provider transaction history confirms no accepted disbursement exists.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.provider_status', 'NOT_FOUND_VERIFIED');

        $this->assertNotNull($legacy->fresh()->reservation_released_at);
        $this->assertNotNull($canonical->fresh()->reservation_released_at);
        $this->assertSame(PayoutLimitReservation::STATUS_RELEASED, $limitReservation->fresh()->status);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->getKey(),
            'event' => 'bitcoin.payout.unknown_reservation_released',
        ]);
    }

    public function test_admin_cannot_release_unknown_reservation_before_the_fifteen_minute_review_window(): void
    {
        $admin = $this->admin();
        [, $canonical] = $this->payout([
            'status' => BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN,
            'submission_started_at' => now()->subMinutes(5),
        ], [
            'status' => PayoutTransaction::STATUS_PROVIDER_UNKNOWN,
            'provider_submission_claimed_at' => now()->subMinutes(5),
        ]);

        $this->withToken($this->issueToken($admin))
            ->postJson('/api/admin/payout-transactions/' . $canonical->id . '/release-unknown-reservation', [
                'provider_absence_verified' => true,
                'reason' => 'Provider transaction history confirms no accepted disbursement exists.',
            ])
            ->assertStatus(409);

        $this->assertNull($canonical->fresh()->reservation_released_at);
    }

    public function test_admin_cannot_release_unknown_reservation_when_provider_status_indicates_success(): void
    {
        $admin = $this->admin();
        [, $canonical] = $this->payout([
            'status' => BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN,
            'submission_started_at' => now()->subMinutes(20),
            'provider_status' => 'SUCCESSFUL',
        ], [
            'status' => PayoutTransaction::STATUS_PROVIDER_UNKNOWN,
            'provider_submission_claimed_at' => now()->subMinutes(20),
            'provider_status' => 'SUCCESSFUL',
        ]);

        $this->withToken($this->issueToken($admin))
            ->postJson('/api/admin/payout-transactions/' . $canonical->id . '/release-unknown-reservation', [
                'provider_absence_verified' => true,
                'reason' => 'Provider transaction history confirms no accepted disbursement exists.',
            ])
            ->assertStatus(409);

        $this->assertNull($canonical->fresh()->reservation_released_at);
    }

    public function test_admin_reconciliation_calls_status_reconciliation_for_linked_payout_only(): void
    {
        $admin = $this->admin();
        [$legacy, $canonical] = $this->payout([
            'status' => BtcMobileMoneyPayout::STATUS_PROCESSING,
            'provider_reference' => 'CAMPAY-REF-RECON-001',
            'submission_started_at' => now()->subMinutes(3),
        ], [
            'status' => PayoutTransaction::STATUS_PROCESSING,
            'provider_reference' => 'CAMPAY-REF-RECON-001',
            'provider_submission_claimed_at' => now()->subMinutes(3),
        ]);

        $orchestrator = Mockery::mock(PayoutExecutionOrchestrator::class);
        $orchestrator->shouldReceive('reconcile')->once()->with(Mockery::on(
            fn ($candidate): bool => $candidate instanceof BtcMobileMoneyPayout && $candidate->is($legacy)
        ));
        $this->app->instance(PayoutExecutionOrchestrator::class, $orchestrator);

        $this->withToken($this->issueToken($admin))
            ->postJson('/api/admin/payout-transactions/' . $canonical->id . '/reconcile', [
                'reason' => 'Manually requested provider status verification.',
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Provider status reconciliation completed. No payout was submitted.');

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->getKey(),
            'event' => 'bitcoin.payout.reconciliation_requested',
        ]);
    }

    public function test_admin_can_reconcile_canonical_only_payout_without_legacy_projection(): void
    {
        $admin = $this->admin();
        $user = User::factory()->create();
        $wallet = Wallet::query()->create([
            'user_id' => $user->getKey(), 'asset' => 'BTC', 'network' => 'main', 'status' => 'active',
        ]);
        $canonical = PayoutTransaction::query()->create([
            'legacy_btc_mobile_money_payout_id' => null,
            'user_id' => $user->getKey(), 'wallet_id' => $wallet->id,
            'reference' => 'AFRIK-ADMIN-CANONICAL-RECON-' . strtoupper(Str::random(8)),
            'idempotency_key' => (string) Str::uuid(),
            'network' => 'main', 'country_code' => 'CM', 'currency_code' => 'XAF',
            'payout_rail' => 'mobile_money', 'operator' => 'MTN',
            'recipient_reference' => '237670000000', 'recipient_details' => ['phone' => '237670000000'],
            'wallet_source' => 'onchain', 'funding_source' => 'internal', 'funding_status' => 'not_required',
            'amount_sats' => 100000, 'gross_amount_minor' => 60000, 'recipient_amount_minor' => 59400,
            'provider_fee_minor' => 600, 'platform_fee_minor' => 0, 'quote_snapshot' => ['test' => true],
            'quote_expires_at' => now()->addMinutes(5), 'status' => PayoutTransaction::STATUS_PROVIDER_UNKNOWN,
            'provider' => 'campay', 'provider_reference' => 'CAMPAY-CANONICAL-RECON-001',
            'provider_submission_claimed_at' => now()->subMinutes(10),
            'ledger_posted_at' => now()->subMinutes(10),
        ]);

        $execution = Mockery::mock(PayoutExecutionOrchestrator::class);
        $execution->shouldReceive('reconcileCanonical')->once()->with(Mockery::on(
            fn ($candidate): bool => $candidate instanceof PayoutTransaction
                && $candidate->is($canonical)
                && $candidate->legacy_btc_mobile_money_payout_id === null
        ));
        $execution->shouldNotReceive('reconcile');
        $this->app->instance(PayoutExecutionOrchestrator::class, $execution);

        $this->withToken($this->issueToken($admin))
            ->postJson('/api/admin/payout-transactions/' . $canonical->id . '/reconcile', [
                'reason' => 'Verify the provider status for this canonical-only payout.',
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Provider status reconciliation completed. No payout was submitted.');

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->getKey(),
            'event' => 'bitcoin.payout.reconciliation_requested',
        ]);
    }

    public function test_risk_assessment_detail_does_not_expose_raw_provider_response(): void
    {
        $admin = $this->admin();
        [$legacy] = $this->payout(['provider_response' => ['authorization' => 'private-provider-secret']]);
        $assessment = PayoutRiskAssessment::query()->create([
            'payout_id' => $legacy->id,
            'user_id' => $legacy->user_id,
            'country_code' => 'CM',
            'currency_code' => 'XAF',
            'amount_minor' => 59400,
            'risk_score' => 75,
            'decision' => 'review',
            'status' => PayoutRiskAssessment::STATUS_PENDING,
            'reasons' => ['manual_review_required'],
        ]);

        $response = $this->withToken($this->issueToken($admin))
            ->getJson('/api/admin/compliance/payout-risk-assessments/' . $assessment->id)
            ->assertOk()
            ->assertJsonPath('data.payout.reference', $legacy->reference);

        $this->assertStringNotContainsString('private-provider-secret', $response->getContent());
        $this->assertArrayNotHasKey('provider_response', $response->json('data.payout'));
    }

    public function test_admin_can_block_a_pending_payout_risk_assessment_with_audited_reason(): void
    {
        $admin = $this->admin();
        [$legacy] = $this->payout();
        $assessment = PayoutRiskAssessment::query()->create([
            'payout_id' => $legacy->id,
            'user_id' => $legacy->user_id,
            'country_code' => 'CM',
            'currency_code' => 'XAF',
            'amount_minor' => 59400,
            'risk_score' => 90,
            'decision' => 'review',
            'status' => PayoutRiskAssessment::STATUS_PENDING,
            'reasons' => ['manual_review_required'],
        ]);

        $this->withToken($this->issueToken($admin))
            ->postJson('/api/admin/compliance/payout-risk-assessments/' . $assessment->id . '/decision', [
                'decision' => 'block',
                'reason' => 'Recipient and transaction details did not satisfy payout risk policy.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', PayoutRiskAssessment::STATUS_BLOCKED)
            ->assertJsonPath('data.reviewed_by', $admin->getKey());

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->getKey(),
            'event' => 'payout_risk.reviewed',
        ]);
    }

    public function test_admin_clear_of_canonical_risk_review_returns_live_quote_to_pending_authorization(): void
    {
        $admin = $this->admin();
        $customer = User::factory()->create();
        $wallet = Wallet::query()->create([
            'user_id' => $customer->getKey(), 'asset' => 'BTC', 'network' => 'main', 'status' => 'active',
        ]);
        $canonical = PayoutTransaction::query()->create([
            'legacy_btc_mobile_money_payout_id' => null,
            'user_id' => $customer->getKey(), 'wallet_id' => $wallet->id,
            'reference' => 'AFRIK-CANONICAL-REVIEW-' . Str::upper(Str::random(8)),
            'idempotency_key' => (string) Str::uuid(), 'network' => 'main',
            'country_code' => 'CM', 'currency_code' => 'XAF', 'payout_rail' => 'mobile_money',
            'operator' => 'MTN', 'recipient_reference' => '237670000000',
            'recipient_details' => ['phone' => '237670000000'], 'wallet_source' => 'onchain',
            'funding_source' => 'internal', 'funding_status' => 'not_required',
            'amount_sats' => 100000, 'gross_amount_minor' => 60000,
            'recipient_amount_minor' => 59400, 'provider_fee_minor' => 600, 'platform_fee_minor' => 0,
            'quote_snapshot' => ['test' => true], 'quote_expires_at' => now()->addMinutes(5),
            'challenge_expires_at' => now()->addMinutes(5),
            'status' => PayoutTransaction::STATUS_COMPLIANCE_REVIEW,
        ]);
        $assessment = PayoutRiskAssessment::query()->create([
            'payout_id' => null, 'payout_transaction_id' => $canonical->id,
            'user_id' => $customer->getKey(), 'country_code' => 'CM', 'currency_code' => 'XAF',
            'amount_minor' => 59400, 'risk_score' => 75, 'decision' => 'review',
            'status' => PayoutRiskAssessment::STATUS_PENDING,
            'reasons' => ['manual_review_required'],
        ]);

        $this->withToken($this->issueToken($admin))
            ->postJson('/api/admin/compliance/payout-risk-assessments/' . $assessment->id . '/decision', [
                'decision' => 'clear',
                'reason' => 'Customer payout review completed and approved for renewed authorization.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', PayoutRiskAssessment::STATUS_CLEARED);

        $this->assertSame(PayoutTransaction::STATUS_PENDING_2FA, $canonical->fresh()->status);
        $this->assertNull($canonical->fresh()->ledger_posted_at);
        $this->assertNull($canonical->fresh()->provider_submission_claimed_at);
    }

    public function test_admin_clear_of_bitcoin_layer_one_risk_review_restores_authorization_and_keeps_limit_reserved(): void
    {
        $admin = $this->admin();
        $customer = User::factory()->create();
        $wallet = Wallet::query()->create([
            'user_id' => $customer->getKey(), 'asset' => 'BTC', 'network' => 'main', 'status' => 'active',
        ]);
        $payout = BitcoinPayout::query()->create([
            'user_id' => $customer->getKey(), 'wallet_id' => $wallet->id,
            'reference' => 'BTC-REVIEW-' . Str::upper(Str::random(8)),
            'idempotency_key' => (string) Str::uuid(), 'network' => 'main',
            'recipient_address' => 'bc1qexampleaddress000000000000000000000000',
            'amount_sats' => 100000, 'fee_sats' => 1000, 'total_debit_sats' => 101000,
            'status' => BitcoinPayout::STATUS_COMPLIANCE_REVIEW,
            'challenge_expires_at' => now()->addMinutes(5),
        ]);
        $reservation = TransactionLimitReservation::query()->create([
            'user_id' => $customer->getKey(), 'transaction_type' => 'btc_layer1_send',
            'transaction_reference' => $payout->reference, 'country_code' => 'CM',
            'kyc_status' => 'unverified', 'denomination' => 'SAT', 'amount' => 101000,
            'status' => TransactionLimitReservation::RESERVED, 'reserved_at' => now(),
        ]);
        $assessment = PayoutRiskAssessment::query()->create([
            'bitcoin_payout_id' => $payout->id, 'user_id' => $customer->getKey(),
            'country_code' => 'CM', 'currency_code' => 'SAT', 'amount_minor' => 101000,
            'risk_score' => 50, 'decision' => 'manual_review', 'status' => PayoutRiskAssessment::STATUS_PENDING,
            'reasons' => [['code' => 'high_value_bitcoin_send']],
        ]);

        $this->withToken($this->issueToken($admin))
            ->postJson('/api/admin/compliance/risk-assessments/' . $assessment->id . '/decision', [
                'decision' => 'clear',
                'reason' => 'Bitcoin withdrawal risk review completed and approved for customer authorization.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', PayoutRiskAssessment::STATUS_CLEARED);

        $this->assertSame(BitcoinPayout::STATUS_PENDING_2FA, $payout->fresh()->status);
        $this->assertSame(TransactionLimitReservation::RESERVED, $reservation->fresh()->status);
    }

    public function test_admin_block_of_lightning_risk_review_fails_payment_and_releases_limit(): void
    {
        $admin = $this->admin();
        $customer = User::factory()->create();
        $wallet = Wallet::query()->create([
            'user_id' => $customer->getKey(), 'asset' => 'BTC', 'network' => 'main', 'status' => 'active',
        ]);
        $payment = LightningPayment::query()->create([
            'user_id' => $customer->getKey(), 'wallet_id' => $wallet->id,
            'reference' => 'LN-REVIEW-' . Str::upper(Str::random(8)), 'network' => 'main',
            'direction' => LightningPayment::DIRECTION_OUTGOING,
            'payment_hash' => hash('sha256', Str::uuid()->toString()), 'payment_request' => 'lnbc-test-risk-review',
            'amount_sats' => 50000, 'amount_msat' => 50000000, 'fee_limit_sats' => 1000,
            'status' => LightningPayment::STATUS_COMPLIANCE_REVIEW,
            'challenge_expires_at' => now()->addMinutes(5), 'expires_at' => now()->addMinutes(10),
        ]);
        $reservation = TransactionLimitReservation::query()->create([
            'user_id' => $customer->getKey(), 'transaction_type' => 'lightning_send',
            'transaction_reference' => $payment->reference, 'country_code' => 'CM',
            'kyc_status' => 'unverified', 'denomination' => 'SAT', 'amount' => 51000,
            'status' => TransactionLimitReservation::RESERVED, 'reserved_at' => now(),
        ]);
        $assessment = PayoutRiskAssessment::query()->create([
            'lightning_payment_id' => $payment->id, 'user_id' => $customer->getKey(),
            'country_code' => 'CM', 'currency_code' => 'SAT', 'amount_minor' => 51000,
            'risk_score' => 80, 'decision' => 'manual_review', 'status' => PayoutRiskAssessment::STATUS_PENDING,
            'reasons' => [['code' => 'high_value_bitcoin_send']],
        ]);

        $this->withToken($this->issueToken($admin))
            ->postJson('/api/admin/compliance/risk-assessments/' . $assessment->id . '/decision', [
                'decision' => 'block',
                'reason' => 'Lightning payment risk review did not satisfy the approved compliance policy.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', PayoutRiskAssessment::STATUS_BLOCKED);

        $this->assertSame(LightningPayment::STATUS_FAILED, $payment->fresh()->status);
        $this->assertSame(TransactionLimitReservation::RELEASED, $reservation->fresh()->status);
    }

    private function payout(array $legacyOverrides = [], array $canonicalOverrides = []): array
    {
        $user = User::factory()->create();
        $wallet = Wallet::query()->firstOrCreate([
            'user_id' => $user->getKey(), 'asset' => 'BTC', 'network' => 'main',
        ], ['status' => 'active']);
        $reference = 'AFRIK-ADMIN-OPS-' . strtoupper(Str::random(10));
        $idempotency = (string) Str::uuid();
        $legacy = BtcMobileMoneyPayout::query()->create(array_merge([
            'user_id' => $user->getKey(), 'wallet_id' => $wallet->id,
            'reference' => $reference, 'idempotency_key' => $idempotency,
            'network' => 'main', 'wallet_source' => 'onchain', 'funding_source' => 'internal',
            'funding_status' => 'not_required', 'operator' => 'MTN', 'recipient_phone' => '237670000000',
            'input_mode' => 'BTC', 'amount_sats' => 100000, 'btc_usd_cents' => 100000000,
            'usd_xaf_milli' => 600000, 'xaf_per_btc' => 60000000, 'gross_xaf' => 60000,
            'provider_fee_xaf' => 600, 'platform_fee_xaf' => 0, 'payout_xaf' => 59400,
            'btc_price_source' => 'test', 'fx_rate_source' => 'test',
            'quote_expires_at' => now()->addMinutes(5), 'status' => BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN,
            'authorized_at' => now(), 'reserved_at' => now(), 'provider' => 'campay',
        ], $legacyOverrides));

        $canonical = PayoutTransaction::query()->create(array_merge([
            'legacy_btc_mobile_money_payout_id' => $legacy->id,
            'user_id' => $user->getKey(), 'wallet_id' => $wallet->id,
            'reference' => $reference, 'idempotency_key' => $idempotency,
            'network' => 'main', 'country_code' => 'CM', 'currency_code' => 'XAF',
            'payout_rail' => 'mobile_money', 'operator' => 'MTN',
            'recipient_reference' => '237670000000', 'recipient_details' => ['phone' => '237670000000'],
            'wallet_source' => 'onchain', 'funding_source' => 'internal', 'funding_status' => 'not_required',
            'amount_sats' => 100000, 'gross_amount_minor' => 60000, 'recipient_amount_minor' => 59400,
            'provider_fee_minor' => 600, 'platform_fee_minor' => 0, 'quote_snapshot' => ['test' => true],
            'quote_expires_at' => now()->addMinutes(5), 'status' => PayoutTransaction::STATUS_PROVIDER_UNKNOWN,
            'provider' => 'campay', 'authorized_at' => now(), 'reserved_at' => now(),
        ], $canonicalOverrides));

        return [$legacy, $canonical];
    }

    private function admin(): User
    {
        return User::factory()->create([
            'email_verified_at' => now(), 'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(), 'is_admin' => true,
        ]);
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
