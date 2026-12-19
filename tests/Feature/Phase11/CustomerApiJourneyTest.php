<?php

namespace Tests\Feature\Phase11;

use App\Middleware\Contracts\Nodes\BitcoinNode;
use App\Middleware\Contracts\Providers\PayoutProvider;
use App\Middleware\Contracts\Providers\PayoutRailCapabilities;
use App\Middleware\Payments\Payouts\PayoutCorridorResolver;
use App\Middleware\Providers\Registry\PayoutProviderRegistry;
use App\Models\BitcoinPayout;
use App\Models\BitcoinTransaction;
use App\Models\CustomerKycProfile;
use App\Models\BtcMobileMoneyPayout;
use App\Models\LightningPayment;
use App\Models\PayoutTransaction;
use App\Models\PayoutMarketRiskPolicy;
use App\Models\TransactionLimitPolicy;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletAddress;
use App\Services\Ledger\LedgerService;
use App\Services\Lightning\LightningWalletService;
use App\Services\Security\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class CustomerApiJourneyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'bitcoin.network' => 'testnet4',
            'bitcoin.deposit_confirmations' => 1,
            'bitcoin.deposits.min_confirmations' => 1,
            'bitcoin.payouts.enabled' => true,
            'bitcoin.payouts.max_fee_sats' => 50000,
            'bitcoin.lightning.network' => 'testnet',
        ]);
    }

    public function test_customer_wallet_balance_and_transaction_history_reflect_a_credited_layer_one_deposit(): void
    {
        $user = $this->readyCustomer();
        [$wallet, $deposit] = $this->creditLayerOneDeposit($user, 250000);

        $token = $this->issueToken($user);

        $this->withToken($token)
            ->getJson('/api/wallet')
            ->assertOk()
            ->assertJsonPath('data.network', 'testnet4')
            ->assertJsonPath('data.wallet.id', $wallet->id);

        $this->withToken($token)
            ->getJson('/api/wallet/balance')
            ->assertOk()
            ->assertJsonPath('data.asset', 'BTC')
            ->assertJsonPath('data.total_balance_sats', 250000)
            ->assertJsonPath('data.available_balance_sats', 250000)
            ->assertJsonPath('data.reserved_balance_sats', 0);

        $this->withToken($token)
            ->getJson('/api/transactions?type=deposit')
            ->assertOk()
            ->assertJsonPath('data.data.0.type', 'deposit')
            ->assertJsonPath('data.data.0.reference', $deposit->txid)
            ->assertJsonPath('data.data.0.amount_sats', 250000);
    }

    public function test_customer_wallet_balance_subtracts_active_reservations_across_all_outgoing_rails(): void
    {
        $user = $this->readyCustomer();
        [$wallet] = $this->creditLayerOneDeposit($user, 250000);

        BitcoinPayout::query()->create([
            'user_id' => $user->getKey(), 'wallet_id' => $wallet->id,
            'reference' => 'PH11-BTC-RESERVE-001', 'idempotency_key' => 'ph11-btc-reserve-001',
            'network' => 'testnet4', 'recipient_address' => 'tb1qexamplecustomerwithdrawaladdress0000000000',
            'amount_sats' => 10000, 'fee_sats' => 500, 'total_debit_sats' => 10500,
            'fee_rate_sat_vbyte' => 2, 'estimated_vbytes' => 250,
            'status' => BitcoinPayout::STATUS_AUTHORIZED, 'reserved_at' => now(),
            'challenge_expires_at' => now()->addMinutes(5), 'metadata' => [],
        ]);

        BtcMobileMoneyPayout::query()->create([
            'user_id' => $user->getKey(), 'wallet_id' => $wallet->id,
            'reference' => 'PH11-MM-RESERVE-001', 'idempotency_key' => (string) Str::uuid(),
            'network' => 'testnet4', 'country_code' => 'CM', 'wallet_source' => 'onchain',
            'funding_source' => 'internal', 'operator' => 'MTN', 'recipient_phone' => '237670000000',
            'input_mode' => 'BTC', 'amount_sats' => 20000, 'btc_usd_cents' => 100000000,
            'usd_xaf_milli' => 600000, 'xaf_per_btc' => 60000000, 'gross_xaf' => 12000,
            'provider_fee_xaf' => 120, 'platform_fee_xaf' => 0, 'payout_xaf' => 11880,
            'btc_price_source' => 'test', 'fx_rate_source' => 'test',
            'quote_expires_at' => now()->addMinutes(5), 'status' => BtcMobileMoneyPayout::STATUS_PROCESSING,
            'reserved_at' => now(), 'metadata' => [],
        ]);

        LightningPayment::query()->create([
            'user_id' => $user->getKey(), 'wallet_id' => $wallet->id,
            'reference' => 'PH11-LN-RESERVE-001', 'idempotency_key' => (string) Str::uuid(),
            'network' => 'testnet4', 'direction' => LightningPayment::DIRECTION_OUTGOING,
            'payment_hash' => str_repeat('a', 64), 'payment_request' => 'lntb-phase11-reservation',
            'amount_sats' => 30000, 'amount_msat' => 30000000, 'fee_limit_sats' => 1000,
            'fee_sats' => 0, 'total_debit_sats' => 31000,
            'status' => LightningPayment::STATUS_UNKNOWN, 'reserved_at' => now(),
            'expires_at' => now()->addMinutes(30), 'challenge_expires_at' => now()->addMinutes(5),
            'metadata' => [],
        ]);

        $this->withToken($this->issueToken($user))
            ->getJson('/api/wallet/balance')
            ->assertOk()
            ->assertJsonPath('data.total_balance_sats', 250000)
            ->assertJsonPath('data.reserved_balance_sats', 61500)
            ->assertJsonPath('data.available_balance_sats', 188500);
    }

    public function test_customer_can_prepare_and_authorize_a_layer_one_withdrawal_through_the_api(): void
    {
        $user = $this->readyCustomer();
        $this->creditLayerOneDeposit($user, 500000);
        $this->createLimitPolicy('btc_layer1_send', 'SAT', 1000000);

        $recipient = 'tb1qexamplecustomerwithdrawaladdress0000000000';
        $node = Mockery::mock(BitcoinNode::class);
        $node->shouldReceive('call')->once()->with('validateaddress', [$recipient], true)->andReturn(['isvalid' => true]);
        $node->shouldReceive('call')->once()->with('estimatesmartfee', [6])->andReturn(['feerate' => 0.00001]);
        $this->app->instance(BitcoinNode::class, $node);

        $token = $this->issueToken($user);
        $created = $this->withToken($token)
            ->withHeader('Idempotency-Key', 'phase11-customer-btc-001')
            ->postJson('/api/bitcoin/payouts', [
                'recipient_address' => $recipient,
                'amount_btc' => '0.00100000',
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', BitcoinPayout::STATUS_PENDING_2FA)
            ->assertJsonPath('data.amount_sats', 100000);

        $payoutId = (int) $created->json('data.id');
        $this->mock(TwoFactorService::class, function ($mock): void {
            $mock->shouldReceive('verifyCodeAndGetTimeStep')->once()->with('test-secret', '123456')->andReturn(1000000);
        });

        $this->withToken($token)
            ->postJson('/api/bitcoin/payouts/'.$payoutId.'/authorize', ['code' => '123456'])
            ->assertStatus(202)
            ->assertJsonPath('data.status', BitcoinPayout::STATUS_AUTHORIZED);

        $payout = BitcoinPayout::query()->findOrFail($payoutId);
        $this->assertNotNull($payout->reserved_at);
        $this->assertNull($payout->reservation_released_at);
        $this->assertDatabaseHas('transaction_limit_reservations', [
            'transaction_type' => 'btc_layer1_send',
            'transaction_reference' => $payout->reference,
            'status' => 'reserved',
        ]);
    }

    public function test_customer_can_authorize_a_canonical_local_fiat_payout_through_the_api(): void
    {
        config([
            'services.fiat_payouts.enabled' => true,
            'customer_kyc.risk.manual_review_thresholds' => ['CM' => ['XAF' => 1]],
        ]);

        // Phase 4 imports legacy risk settings into the database. Once a market
        // policy row exists, it is authoritative over runtime config, so make
        // this journey's intended threshold explicit in the DB fixture.
        PayoutMarketRiskPolicy::query()->updateOrCreate(
            ['country_code' => 'CM', 'currency_code' => 'XAF'],
            ['manual_review_threshold_minor' => 1, 'enabled' => true],
        );

        $user = $this->readyCustomer();
        $user->kycProfile()->create([
            'legal_name' => 'Phase Eleven Verified Customer',
            'date_of_birth' => '1990-01-01',
            'nationality' => 'CM',
            'residence_country' => 'CM',
            'identity_document_type' => 'national_id',
            'identity_document_number' => 'PHASE11-VERIFIED-001',
            'status' => CustomerKycProfile::STATUS_VERIFIED,
            'verified_at' => now(),
        ]);
        [$wallet] = $this->creditLayerOneDeposit($user, 100000);

        // Verified Cameroon fiat payouts reserve their allowance in XAF. Keep
        // this explicit fixture aligned with the shared policy engine rather
        // than relying on the unverified SAT policy used by the BTC L1 test.
        TransactionLimitPolicy::query()->create([
            'transaction_type' => 'btc_fiat_payout',
            'country_code' => 'CM',
            'kyc_status' => 'verified',
            'denomination' => 'XAF',
            'single_limit' => 50000,
            'daily_limit' => 100000,
            'monthly_limit' => 300000,
            'is_enabled' => true,
        ]);

        $provider = Mockery::mock(PayoutProvider::class, PayoutRailCapabilities::class);
        $provider->shouldReceive('identifier')->andReturn('campay');
        $provider->shouldReceive('rails')->andReturn(['mobile_money']);

        $registry = Mockery::mock(PayoutProviderRegistry::class);
        $registry->shouldReceive('supporting')->once()->with('CM', 'XAF', 'MTN')->andReturn([$provider]);
        $this->app->instance(PayoutCorridorResolver::class, new PayoutCorridorResolver($registry));

        $payout = PayoutTransaction::query()->create([
            'legacy_btc_mobile_money_payout_id' => null,
            'user_id' => $user->getKey(), 'wallet_id' => $wallet->id,
            'reference' => 'PH11-CANONICAL-PAYOUT-001', 'idempotency_key' => (string) Str::uuid(),
            'network' => 'testnet4', 'country_code' => 'CM', 'currency_code' => 'XAF',
            'payout_rail' => 'mobile_money', 'operator' => 'MTN',
            'recipient_reference' => '237670000123', 'recipient_details' => ['phone' => '237670000123'],
            'wallet_source' => 'onchain', 'funding_source' => 'internal', 'funding_status' => 'not_required',
            'amount_sats' => 20000, 'gross_amount_minor' => 10000, 'recipient_amount_minor' => 9900,
            'provider_fee_minor' => 100, 'platform_fee_minor' => 0,
            'quote_snapshot' => ['phase11' => true], 'quote_expires_at' => now()->addMinutes(5),
            'challenge_expires_at' => now()->addMinutes(5), 'status' => PayoutTransaction::STATUS_PENDING_2FA,
            'metadata' => [],
        ]);

        $this->mock(TwoFactorService::class, function ($mock): void {
            $mock->shouldReceive('verifyCodeAndGetTimeStep')->once()
                ->with('test-secret', '123456')->andReturn(1000000);
        });

        $this->withToken($this->issueToken($user))
            ->postJson('/api/payouts/'.$payout->id.'/authorize', ['code' => '123456'])
            ->assertStatus(202)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $payout->id)
            ->assertJsonPath('data.status', PayoutTransaction::STATUS_COMPLIANCE_REVIEW);

        $this->assertDatabaseHas('payout_risk_assessments', [
            'payout_transaction_id' => $payout->id,
            'status' => 'pending_review',
            'decision' => 'manual_review',
        ]);
        $this->assertNull($payout->fresh()->ledger_posted_at);
    }

    public function test_customer_lightning_invoice_and_outgoing_payment_lifecycle_is_exposed_through_the_api(): void
    {
        $user = $this->readyCustomer();
        $wallet = Wallet::query()->create([
            'user_id' => $user->getKey(), 'asset' => 'BTC', 'network' => 'testnet', 'status' => 'active',
        ]);

        $incoming = LightningPayment::query()->create([
            'user_id' => $user->getKey(), 'wallet_id' => $wallet->id,
            'reference' => 'PH11-LN-IN-001', 'idempotency_key' => (string) Str::uuid(),
            'network' => 'testnet', 'direction' => LightningPayment::DIRECTION_INCOMING,
            'payment_hash' => str_repeat('b', 64), 'payment_request' => 'lnbc100n1phase11invoice',
            'amount_sats' => 10000, 'amount_msat' => 1000000000, 'fee_limit_sats' => 0,
            'fee_sats' => 0, 'total_debit_sats' => 0,
            'status' => LightningPayment::STATUS_PENDING, 'expires_at' => now()->addMinutes(30),
            'metadata' => ['source' => 'user_api'],
        ]);

        $outgoing = LightningPayment::query()->create([
            'user_id' => $user->getKey(), 'wallet_id' => $wallet->id,
            'reference' => 'PH11-LN-OUT-001', 'idempotency_key' => (string) Str::uuid(),
            'network' => 'testnet', 'direction' => LightningPayment::DIRECTION_OUTGOING,
            'payment_hash' => str_repeat('c', 64), 'payment_request' => 'lntb100n1phase11payment',
            'amount_sats' => 1000, 'amount_msat' => 100000000, 'fee_limit_sats' => 50,
            'fee_sats' => 0, 'total_debit_sats' => 0,
            'status' => LightningPayment::STATUS_PENDING_2FA,
            'expires_at' => now()->addMinutes(30), 'challenge_expires_at' => now()->addMinutes(5),
            'metadata' => ['source' => 'user_api'],
        ]);

        $service = Mockery::mock(LightningWalletService::class);
        $service->shouldReceive('createReceiveInvoice')->once()->andReturn($incoming);
        $service->shouldReceive('prepareOutgoing')->once()->andReturn($outgoing);
        $service->shouldReceive('authorizeAndSend')->once()->andReturnUsing(function () use ($outgoing): LightningPayment {
            $outgoing->forceFill([
                'status' => LightningPayment::STATUS_SUCCEEDED,
                'fee_sats' => 5,
                'total_debit_sats' => 1005,
                'reserved_at' => now(),
                'authorized_at' => now(),
                'settled_at' => now(),
                'ledger_posted_at' => now(),
            ])->save();
            return $outgoing->fresh();
        });
        $this->app->instance(LightningWalletService::class, $service);

        $token = $this->issueToken($user);
        $this->withToken($token)
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/lightning/invoices', ['amount_sats' => 10000, 'memo' => 'Phase 11 receive test'])
            ->assertCreated()
            ->assertJsonPath('data.id', $incoming->id)
            ->assertJsonPath('data.direction', LightningPayment::DIRECTION_INCOMING);

        $this->withToken($token)
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/lightning/payments', ['payment_request' => $outgoing->payment_request])
            ->assertCreated()
            ->assertJsonPath('data.id', $outgoing->id)
            ->assertJsonPath('data.direction', LightningPayment::DIRECTION_OUTGOING);

        $this->withToken($token)
            ->postJson('/api/lightning/payments/'.$outgoing->id.'/authorize', ['code' => '123456'])
            ->assertStatus(202)
            ->assertJsonPath('data.status', LightningPayment::STATUS_SUCCEEDED)
            ->assertJsonPath('data.fee_sats', 5);

        $this->withToken($token)
            ->getJson('/api/lightning/payments')
            ->assertOk()
            ->assertJsonCount(2, 'data.data');
    }

    private function readyCustomer(): User
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(),
            'two_factor_secret' => 'test-secret',
        ]);
        $user->profile()->create([
            'phone_e164' => '+237670000123',
            'country_code' => 'CM',
            'city' => 'Douala',
            'address_line_1' => 'Phase 11 Test Road',
        ]);

        return $user;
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

    /** @return array{0: Wallet, 1: BitcoinTransaction} */
    private function creditLayerOneDeposit(User $user, int $amountSats): array
    {
        $wallet = Wallet::query()->create([
            'user_id' => $user->getKey(), 'asset' => 'BTC', 'network' => 'testnet4', 'status' => 'active',
        ]);
        $address = WalletAddress::query()->create([
            'wallet_id' => $wallet->id,
            'address' => 'tb1q'.strtolower(Str::random(38)),
            'network' => 'testnet4', 'address_type' => 'bech32',
            'label' => 'afrik-user-phase11-'.$user->getKey(),
            'script_pub_key' => '0014'.str_repeat('a', 40), 'status' => 'active', 'is_used' => true,
        ]);
        $deposit = BitcoinTransaction::query()->create([
            'wallet_id' => $wallet->id, 'wallet_address_id' => $address->id,
            'user_id' => $user->getKey(), 'network' => 'testnet4',
            'txid' => hash('sha256', 'phase11-deposit-'.$user->getKey()), 'vout' => 0,
            'amount_sats' => $amountSats, 'confirmations' => 6,
            'block_hash' => str_repeat('d', 64), 'block_height' => 200000,
            'status' => 'confirmed', 'detected_at' => now(), 'confirmed_at' => now(),
            'last_seen_at' => now(), 'metadata' => [],
        ]);

        $this->assertTrue(app(LedgerService::class)->creditBitcoinDeposit($deposit));

        return [$wallet, $deposit->fresh()];
    }

    private function createLimitPolicy(string $type, string $denomination, int $singleLimit): void
    {
        TransactionLimitPolicy::query()->create([
            'transaction_type' => $type, 'country_code' => 'CM', 'kyc_status' => 'unverified',
            'denomination' => $denomination, 'single_limit' => $singleLimit,
            'daily_limit' => $singleLimit * 2, 'monthly_limit' => $singleLimit * 10,
            'is_enabled' => true,
        ]);
    }
}
