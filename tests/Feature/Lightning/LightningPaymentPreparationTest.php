<?php

namespace Tests\Feature\Lightning;

use App\Models\LightningPayment;
use App\Models\TransactionLimitPolicy;
use App\Models\TransactionLimitReservation;
use App\Models\User;
use App\Services\Activity\ActivityLogger;
use App\Services\Bitcoin\BitcoinRpcClient;
use App\Services\Bitcoin\BitcoinUserBalanceService;
use App\Services\Ledger\LedgerService;
use App\Services\Lightning\LightningWalletService;
use App\Services\Lightning\LndRestClient;
use App\Services\Security\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\TestCase;

class LightningPaymentPreparationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'bitcoin.enabled' => true,
            'bitcoin.network' => 'testnet4',
            'bitcoin.lightning.enabled' => true,
            'bitcoin.lightning.network' => 'testnet4',
            'bitcoin.lightning.max_payment_sats' => 100000,
            'bitcoin.lightning.max_payment_fee_sats' => 500,
            'bitcoin.lightning.payment_fee_estimate_timeout_seconds' => 15,
        ]);
    }

    public function test_preparation_persists_lnd_route_fee_estimate_and_reserves_amount_plus_fee_cap(): void
    {
        $user = User::factory()->create();
        $this->policy();
        $invoice = 'lntb1example-fixed-amount-invoice';
        $lnd = $this->readyLnd($invoice, [
            'payment_hash' => str_repeat('a', 64),
            'num_msat' => '10000000',
            'timestamp' => (string) now()->subMinute()->timestamp,
            'expiry' => '3600',
        ], [
            'routing_fee_msat' => '2501',
            'time_lock_delay' => '40',
            'failure_reason' => 'FAILURE_REASON_NONE',
        ]);
        $service = $this->service($lnd);

        $payment = $service->prepareOutgoing($user, $invoice, ['source' => 'user_api'], (string) Str::uuid());

        $this->assertSame(LightningPayment::STATUS_PENDING_2FA, $payment->status);
        $this->assertSame(3, data_get($payment->metadata, 'fee_estimate.estimated_fee_sats'));
        $this->assertSame(2501, data_get($payment->metadata, 'fee_estimate.estimated_fee_msat'));
        $this->assertSame(40, data_get($payment->metadata, 'fee_estimate.time_lock_delay'));
        $reservation = TransactionLimitReservation::query()
            ->where('transaction_reference', $payment->reference)
            ->firstOrFail();
        $this->assertSame(10500, $reservation->amount);
        $this->assertSame(TransactionLimitReservation::RESERVED, $reservation->status);
    }

    public function test_high_value_lightning_preparation_is_held_for_manual_review_before_authorization(): void
    {
        $user = User::factory()->create();
        $this->policy();
        config(['customer_kyc.risk.manual_review_thresholds.CM.SAT' => 5000]);
        $invoice = 'lntb1example-high-value-risk-review-invoice';
        $lnd = $this->readyLnd($invoice, [
            'payment_hash' => str_repeat('d', 64),
            'num_msat' => '10000000',
            'timestamp' => (string) now()->subMinute()->timestamp,
            'expiry' => '3600',
        ], [
            'routing_fee_msat' => '2500',
            'time_lock_delay' => '40',
            'failure_reason' => 'FAILURE_REASON_NONE',
        ]);

        $payment = $this->service($lnd)->prepareOutgoing($user, $invoice, ['developer_api' => ['operation' => 'send_payment']], (string) Str::uuid());

        $this->assertSame(LightningPayment::STATUS_COMPLIANCE_REVIEW, $payment->status);
        $this->assertDatabaseHas('payout_risk_assessments', [
            'lightning_payment_id' => $payment->id,
            'status' => \App\Models\PayoutRiskAssessment::STATUS_PENDING,
            'currency_code' => 'SAT',
        ]);
        $this->assertDatabaseHas('transaction_limit_reservations', [
            'transaction_type' => 'lightning_send',
            'transaction_reference' => $payment->reference,
            'status' => TransactionLimitReservation::RESERVED,
        ]);
    }

    public function test_preparation_fails_closed_when_route_fee_estimate_exceeds_configured_maximum(): void
    {
        $user = User::factory()->create();
        $this->policy();
        $invoice = 'lntb1example-expensive-route-invoice';
        $lnd = $this->readyLnd($invoice, [
            'payment_hash' => str_repeat('b', 64),
            'num_msat' => '10000000',
            'timestamp' => (string) now()->subMinute()->timestamp,
            'expiry' => '3600',
        ], [
            'routing_fee_msat' => '5001000',
            'time_lock_delay' => '50',
            'failure_reason' => 'FAILURE_REASON_NONE',
        ]);
        $service = $this->service($lnd);

        try {
            $service->prepareOutgoing($user, $invoice, ['source' => 'user_api'], (string) Str::uuid());
            $this->fail('An estimated route fee above the configured maximum must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('payment_request', $exception->errors());
            $this->assertDatabaseCount('lightning_payments', 0);
            $this->assertDatabaseCount('transaction_limit_reservations', 0);
        }
    }

    public function test_preparation_rejects_amountless_invoices(): void
    {
        $user = User::factory()->create();
        $this->policy();
        $invoice = 'lntb1example-amountless-invoice';
        $lnd = $this->readyLnd($invoice, [
            'payment_hash' => str_repeat('e', 64),
            'timestamp' => (string) now()->subMinute()->timestamp,
            'expiry' => '3600',
        ], null, false);

        try {
            $this->service($lnd)->prepareOutgoing($user, $invoice, ['source' => 'user_api'], (string) Str::uuid());
            $this->fail('Amountless invoices must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('payment_request', $exception->errors());
            $this->assertDatabaseCount('lightning_payments', 0);
            $this->assertDatabaseCount('transaction_limit_reservations', 0);
        }
    }

    public function test_preparation_rejects_fractional_or_malformed_millisatoshi_amounts(): void
    {
        $user = User::factory()->create();
        $this->policy();
        $invoice = 'lntb1example-malformed-amount-invoice';
        $lnd = $this->readyLnd($invoice, [
            'payment_hash' => str_repeat('c', 64),
            'num_msat' => '10000000.5',
            'timestamp' => (string) now()->subMinute()->timestamp,
            'expiry' => '3600',
        ], null, false);
        $service = $this->service($lnd);

        try {
            $service->prepareOutgoing($user, $invoice, ['source' => 'user_api'], (string) Str::uuid());
            $this->fail('Malformed millisatoshi values must be rejected without truncation.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('payment_request', $exception->errors());
            $this->assertDatabaseCount('lightning_payments', 0);
        }
    }

    private function policy(): void
    {
        TransactionLimitPolicy::query()->create([
            'transaction_type' => 'lightning_send',
            'country_code' => null,
            'kyc_status' => 'unverified',
            'denomination' => 'SAT',
            'single_limit' => 200000,
            'daily_limit' => 500000,
            'monthly_limit' => 1000000,
            'is_enabled' => true,
        ]);
    }

    private function readyLnd(string $invoice, array $decoded, ?array $estimate, bool $expectEstimate = true): LndRestClient
    {
        $lnd = Mockery::mock(LndRestClient::class);
        $lnd->shouldReceive('getInfo')->once()->andReturn([
            'chains' => [['network' => 'testnet4']],
            'synced_to_chain' => true,
        ]);
        $lnd->shouldReceive('decodePaymentRequest')->once()->with($invoice)->andReturn($decoded);
        if ($expectEstimate) {
            $lnd->shouldReceive('estimatePaymentFee')->once()->with($invoice, 15)->andReturn($estimate);
        } else {
            $lnd->shouldNotReceive('estimatePaymentFee');
        }
        return $lnd;
    }

    private function service(LndRestClient $lnd): LightningWalletService
    {
        $bitcoin = Mockery::mock(BitcoinRpcClient::class);
        $bitcoin->shouldReceive('getBlockchainInfo')->once()->andReturn([
            'chain' => 'testnet4',
            'initialblockdownload' => false,
        ]);

        return new LightningWalletService(
            $lnd,
            Mockery::mock(LedgerService::class),
            Mockery::mock(BitcoinUserBalanceService::class),
            $bitcoin,
            Mockery::mock(TwoFactorService::class),
            app(ActivityLogger::class),
        );
    }
}
