<?php

namespace Tests\Feature\Bitcoin;

use App\Models\BtcMobileMoneyPayout;
use App\Models\CustomerKycProfile;
use App\Models\LedgerAccount;
use App\Models\LedgerTransaction;
use App\Models\User;
use App\Models\TransactionLimitPolicy;
use App\Models\Wallet;
use App\Middleware\Pricing\BitcoinUsdMarketPriceService;
use App\Services\Activity\ActivityLogger;
use App\Services\Bitcoin\BitcoinUserBalanceService;
use App\Middleware\Payments\Payouts\BtcLocalFiatQuoteService;
use App\Middleware\Payments\Payouts\BtcMobileMoneySettlementService;
use App\Middleware\Payments\Payouts\BtcMobileMoneyTransferService;
use App\Services\Security\TwoFactorService;
// use App\Services\Lightning\LndRestClient;
use App\Middleware\Contracts\Nodes\LightningNode;
use App\Middleware\Payments\Payouts\LightningMobileMoneyFundingService;
use App\Services\Ledger\LedgerService;
use App\Middleware\Payments\Payouts\BtcMobileMoneyExternalFundingService;
use App\Middleware\Pricing\UsdXafRateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class MobileMoneyWalletSourceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'bitcoin.network' => 'main',
            'bitcoin.lightning.enabled' => true,
            'bitcoin.lightning.network' => 'mainnet',
            'services.btc_mobile_money.enabled' => true,
            'services.campay.enabled' => true,
            'services.btc_mobile_money.max_amount_sats' => 100_000_000,
            'services.btc_mobile_money.provider_fee_bps' => 100,
            'services.btc_mobile_money.platform_fee_bps' => 0,
            'services.btc_mobile_money.min_payout_xaf' => 500,
        ]);

        // The shared limit service intentionally fails closed when a policy
        // is absent. Provide the Cameroon verified-customer policy required
        // by these integration tests instead of weakening production checks.
        TransactionLimitPolicy::query()->create([
            'transaction_type' => 'btc_fiat_payout',
            'country_code' => 'CM',
            'kyc_status' => 'verified',
            'denomination' => 'XAF',
            'single_limit' => 5_000_000,
            'daily_limit' => 20_000_000,
            'monthly_limit' => 100_000_000,
            'is_enabled' => true,
        ]);
    }

    public function test_quote_persists_all_four_wallet_and_funding_combinations(): void
    {
        $user = User::factory()->create();
        $onchain = Wallet::query()->create([
            'user_id' => $user->getKey(),
            'asset' => 'BTC',
            'network' => 'main',
            'status' => 'active',
        ]);
        $lightning = Wallet::query()->create([
            'user_id' => $user->getKey(),
            'asset' => 'BTC',
            'network' => 'mainnet',
            'status' => 'active',
        ]);

        $market = Mockery::mock(BitcoinUsdMarketPriceService::class);
        $market->shouldReceive('getBtcUsd')->andReturn([
            'rate' => 100000.00,
            'retrieved_at' => now()->toIso8601String(),
            'is_stale' => false,
        ]);
        $fx = Mockery::mock(UsdXafRateService::class);
        $fx->shouldReceive('getRate')->andReturn([
            'rate' => '600.000',
            'source' => 'test-rate-source',
            'retrieved_at' => now()->toIso8601String(),
        ]);

        $quotes = new BtcLocalFiatQuoteService($market, $fx);

        config(['services.btc_mobile_money.quote_ttl_seconds' => 540]);
        $quoteStartedAt = now();

        $cases = [
            ['onchain', 'internal', 'main', $onchain->id],
            ['onchain', 'external', 'main', $onchain->id],
            ['lightning', 'internal', 'mainnet', $lightning->id],
            ['lightning', 'external', 'mainnet', $lightning->id],
        ];

        foreach ($cases as [$walletSource, $fundingSource, $network, $walletId]) {
            $payout = $quotes->create(
                $user,
                'MTN',
                '237670000000',
                'BTC',
                '0.00100000',
                $walletSource,
                $fundingSource
            );

            $this->assertSame($walletSource, $payout->wallet_source);
            $this->assertSame($fundingSource, $payout->funding_source);
            $this->assertSame($network, $payout->network);
            $this->assertSame($walletId, (int) $payout->wallet_id);
            $this->assertEqualsWithDelta(540, $quoteStartedAt->diffInSeconds($payout->quote_expires_at), 2);
            $this->assertEqualsWithDelta(540, $quoteStartedAt->diffInSeconds($payout->challenge_expires_at), 2);
            $this->assertSame(
                $fundingSource === 'external' ? 'awaiting_authorization' : 'not_required',
                $payout->funding_status
            );
        }

        $this->assertDatabaseCount('btc_mobile_money_payouts', 4);
    }

    public function test_lightning_quote_is_rejected_when_lightning_is_disabled(): void
    {
        $user = User::factory()->create();
        config(['bitcoin.lightning.enabled' => false]);

        $market = Mockery::mock(BitcoinUsdMarketPriceService::class);
        $fx = Mockery::mock(UsdXafRateService::class);
        $quotes = new BtcLocalFiatQuoteService($market, $fx);

        $this->expectException(\Illuminate\Validation\ValidationException::class);

        $quotes->create($user, 'MTN', '237670000000', 'BTC', '0.00100000', 'lightning', 'internal');
    }

    public function test_internal_lightning_balance_can_authorize_the_shared_campay_payout(): void
    {
        config(['bitcoin.lightning.enabled' => true]);

        $user = User::factory()->create();
        $user->kycProfile()->create([
            'legal_name' => 'Verified Test Customer',
            'date_of_birth' => '1990-01-01',
            'nationality' => 'CM',
            'residence_country' => 'CM',
            'identity_document_type' => 'national_id',
            'identity_document_number' => 'TEST-' . fake()->unique()->numerify('########'),
            'status' => CustomerKycProfile::STATUS_VERIFIED,
            'submitted_at' => now(),
            'reviewed_at' => now(),
            'verified_at' => now(),
        ]);
        $user->forceFill([
            'two_factor_secret' => 'test-secret',
            'two_factor_enabled_at' => now(),
            'two_factor_last_used_at_step' => null,
        ])->save();

        $wallet = Wallet::query()->create([
            'user_id' => $user->getKey(),
            'asset' => 'BTC',
            'network' => 'mainnet',
            'status' => 'active',
        ]);

        $account = LedgerAccount::query()->create([
            'code' => sprintf('BTC:USER:%s:mainnet', $user->getKey()),
            'user_id' => $user->getKey(),
            'wallet_id' => $wallet->id,
            'name' => 'User Lightning BTC Liability',
            'account_type' => 'liability',
            'asset' => 'BTC',
            'network' => 'mainnet',
            'status' => 'active',
        ]);
        LedgerAccount::query()->create([
            'code' => 'BTC:LIGHTNING:CUSTODY:mainnet',
            'name' => 'Lightning Channel Custody Asset',
            'account_type' => 'asset',
            'asset' => 'BTC',
            'network' => 'mainnet',
            'status' => 'active',
        ]);

        $payout = BtcMobileMoneyPayout::query()->create([
            'user_id' => $user->getKey(),
            'wallet_id' => $wallet->id,
            'reference' => 'AFM-LIGHTNING-INTERNAL-' . fake()->unique()->lexify('????'),
            'idempotency_key' => (string) \Illuminate\Support\Str::uuid(),
            'network' => 'mainnet',
            'wallet_source' => 'lightning',
            'funding_source' => 'internal',
            'operator' => 'MTN',
            'recipient_phone' => '237670000000',
            'amount_sats' => 100_000,
            'btc_usd_cents' => 10_000_000,
            'usd_xaf_milli' => 600_000,
            'xaf_per_btc' => 60_000_000_000,
            'gross_xaf' => 60_000,
            'provider_fee_xaf' => 600,
            'platform_fee_xaf' => 0,
            'payout_xaf' => 59_400,
            'btc_price_source' => 'test',
            'fx_rate_source' => 'test',
            'quote_expires_at' => now()->addMinutes(5),
            'challenge_expires_at' => now()->addMinutes(5),
            'status' => BtcMobileMoneyPayout::STATUS_PENDING_2FA,
            'funding_status' => 'not_required',
        ]);

        $balance = Mockery::mock(BitcoinUserBalanceService::class);
        $balance->shouldReceive('getPostedBalanceForAccount')->once()->with(Mockery::on(
            fn ($candidate) => (int) $candidate->id === (int) $account->id
        ))->andReturn(150_000);

        $twoFactor = Mockery::mock(TwoFactorService::class);
        $twoFactor->shouldReceive('verifyCodeAndGetTimeStep')->once()->andReturn(123456);

        $settlement = app(BtcMobileMoneySettlementService::class);
        $dispatch = Mockery::mock(\App\Middleware\Payments\Payouts\BtcMobileMoneyPayoutDispatchService::class);
        $dispatch->shouldReceive('assertReady')->once()->withNoArgs();
        $dispatch->shouldReceive('assertReady')->once()->with(Mockery::type(BtcMobileMoneyPayout::class));
        $dispatch->shouldReceive('dispatch')->once()->with((int) $payout->id);
        $dispatch->shouldNotReceive('queue');

        $activity = Mockery::mock(ActivityLogger::class);
        $activity->shouldReceive('log')->once();

        $service = new BtcMobileMoneyTransferService(
            $balance,
            $twoFactor,
            $activity,
            $settlement,
            $dispatch
        );

        $result = $service->authorizeAndSubmit($user, $payout->id, '123456');

        $this->assertSame(BtcMobileMoneyPayout::STATUS_PROCESSING, $result->status);
        $this->assertSame('lightning', $result->wallet_source);
        $this->assertSame('internal', $result->funding_source);
        $this->assertSame('mainnet', $result->network);
        $this->assertNotNull($result->reserved_at);
        $this->assertNotNull($result->ledger_posted_at);
        $this->assertDatabaseHas('ledger_transactions', [
            'reference' => 'btc-mobile-money:' . $payout->reference,
            'type' => 'btc_mobile_money_payout',
        ]);
    }


    public function test_external_lightning_invoice_uses_lightning_network_independently_of_onchain_network(): void
    {
        $user = User::factory()->create();
        $user->kycProfile()->create([
            'legal_name' => 'Verified Test Customer',
            'date_of_birth' => '1990-01-01',
            'nationality' => 'CM',
            'residence_country' => 'CM',
            'identity_document_type' => 'national_id',
            'identity_document_number' => 'TEST-' . fake()->unique()->numerify('########'),
            'status' => CustomerKycProfile::STATUS_VERIFIED,
            'submitted_at' => now(),
            'reviewed_at' => now(),
            'verified_at' => now(),
        ]);
        $user->forceFill([
            'two_factor_secret' => 'test-secret',
            'two_factor_enabled_at' => now(),
            'two_factor_last_used_at_step' => null,
        ])->save();

        $wallet = Wallet::query()->create([
            'user_id' => $user->getKey(),
            'asset' => 'BTC',
            'network' => 'mainnet',
            'status' => 'active',
        ]);

        $payout = BtcMobileMoneyPayout::query()->create([
            'user_id' => $user->getKey(),
            'wallet_id' => $wallet->id,
            'reference' => 'AFM-LIGHTNING-EXTERNAL-' . fake()->unique()->lexify('????'),
            'idempotency_key' => (string) \Illuminate\Support\Str::uuid(),
            'network' => 'mainnet',
            'wallet_source' => 'lightning',
            'funding_source' => 'external',
            'operator' => 'MTN',
            'recipient_phone' => '237670000000',
            'amount_sats' => 100_000,
            'btc_usd_cents' => 10_000_000,
            'usd_xaf_milli' => 600_000,
            'xaf_per_btc' => 60_000_000_000,
            'gross_xaf' => 60_000,
            'provider_fee_xaf' => 600,
            'platform_fee_xaf' => 0,
            'payout_xaf' => 59_400,
            'btc_price_source' => 'test',
            'fx_rate_source' => 'test',
            'quote_expires_at' => now()->addMinutes(5),
            'challenge_expires_at' => now()->addMinutes(5),
            'status' => BtcMobileMoneyPayout::STATUS_PENDING_2FA,
            'funding_status' => 'awaiting_authorization',
        ]);

        $lnd = Mockery::mock(LightningNode::class);
        $lnd->shouldReceive('getInfo')->once()->andReturn([
            'chains' => [['network' => 'mainnet']],
            'synced_to_chain' => true,
        ]);
        $paymentHashBytes = null;
        $lnd->shouldReceive('createInvoiceWithPreimage')->once()->withArgs(function ($amount, $memo, $expiry, $preimage) use ($payout, &$paymentHashBytes): bool {
            $paymentHashBytes = hash('sha256', $preimage, true);
            return $amount === 100_000
                && $memo === 'AFRIK BTC-MoMo ' . $payout->reference
                && is_int($expiry)
                && is_string($preimage)
                && strlen($preimage) === 32;
        })->andReturnUsing(function ($amount, $memo, $expiry, $preimage): array {
            return [
                'payment_request' => 'lnbc1000n1afrik-test-invoice',
                'r_hash' => base64_encode(hash('sha256', $preimage, true)),
            ];
        });

        $twoFactor = Mockery::mock(TwoFactorService::class);
        $twoFactor->shouldReceive('verifyCodeAndGetTimeStep')->once()->andReturn(123457);

        $ledger = Mockery::mock(LedgerService::class);
        $balance = Mockery::mock(BitcoinUserBalanceService::class);
        $externalFunding = Mockery::mock(BtcMobileMoneyExternalFundingService::class);
        $activity = Mockery::mock(ActivityLogger::class);
        $activity->shouldReceive('log')->once();

        $service = new LightningMobileMoneyFundingService(
            $lnd,
            $twoFactor,
            $ledger,
            $balance,
            $externalFunding,
            app(BtcMobileMoneySettlementService::class),
            $activity
        );

        $result = $service->authorizeAndCreateInvoice($user, $payout->id, '123456');

        $this->assertSame(BtcMobileMoneyPayout::STATUS_AWAITING_PAYMENT, $result->status);
        $this->assertSame('lightning', $result->wallet_source);
        $this->assertSame('external', $result->funding_source);
        $this->assertSame('mainnet', $result->network);
        $this->assertSame(bin2hex($paymentHashBytes), $result->lightning_payment_hash);
        $this->assertSame('lnbc1000n1afrik-test-invoice', $result->lightning_payment_request);
        $this->assertSame(100_000_000, (int) $result->lightning_amount_msat);
    }


    public function test_external_lightning_invoice_creation_timeout_is_recovered_from_its_durable_hash(): void
    {
        $user = User::factory()->create();
        $user->kycProfile()->create([
            'legal_name' => 'Verified Test Customer',
            'date_of_birth' => '1990-01-01',
            'nationality' => 'CM',
            'residence_country' => 'CM',
            'identity_document_type' => 'national_id',
            'identity_document_number' => 'TEST-' . fake()->unique()->numerify('########'),
            'status' => CustomerKycProfile::STATUS_VERIFIED,
            'submitted_at' => now(),
            'reviewed_at' => now(),
            'verified_at' => now(),
        ]);
        $user->forceFill([
            'two_factor_secret' => 'test-secret',
            'two_factor_enabled_at' => now(),
            'two_factor_last_used_at_step' => null,
        ])->save();

        $wallet = Wallet::query()->create([
            'user_id' => $user->getKey(), 'asset' => 'BTC', 'network' => 'mainnet', 'status' => 'active',
        ]);
        $payout = BtcMobileMoneyPayout::query()->create([
            'user_id' => $user->getKey(),
            'wallet_id' => $wallet->id,
            'reference' => 'AFM-LIGHTNING-RECOVERY-' . fake()->unique()->lexify('????'),
            'idempotency_key' => (string) \Illuminate\Support\Str::uuid(),
            'network' => 'mainnet',
            'wallet_source' => 'lightning',
            'funding_source' => 'external',
            'operator' => 'MTN',
            'recipient_phone' => '237670000000',
            'amount_sats' => 100_000,
            'btc_usd_cents' => 10_000_000,
            'usd_xaf_milli' => 600_000,
            'xaf_per_btc' => 60_000_000_000,
            'gross_xaf' => 60_000,
            'provider_fee_xaf' => 600,
            'platform_fee_xaf' => 0,
            'payout_xaf' => 59_400,
            'btc_price_source' => 'test',
            'fx_rate_source' => 'test',
            'quote_expires_at' => now()->addMinutes(5),
            'challenge_expires_at' => now()->addMinutes(5),
            'status' => BtcMobileMoneyPayout::STATUS_PENDING_2FA,
            'funding_status' => 'awaiting_authorization',
        ]);

        $lnd = Mockery::mock(LightningNode::class);
        $lnd->shouldReceive('getInfo')->twice()->andReturn([
            'chains' => [['network' => 'mainnet']], 'synced_to_chain' => true,
        ]);
        $lnd->shouldReceive('createInvoiceWithPreimage')->once()->andThrow(new \RuntimeException('LND response timed out'));
        $lnd->shouldReceive('lookupInvoice')->twice()->andReturnUsing(function (string $hash): array {
            return [
                'state' => 'OPEN',
                'r_hash' => base64_encode(hex2bin($hash)),
                'payment_request' => 'lnbc1000n1recovered-mobile-money-invoice',
                'value_msat' => '100000000',
                'creation_date' => (string) now()->timestamp,
                'expiry' => '1800',
            ];
        });

        $twoFactor = Mockery::mock(TwoFactorService::class);
        $twoFactor->shouldReceive('verifyCodeAndGetTimeStep')->once()->andReturn(123457);
        $activity = Mockery::mock(ActivityLogger::class);
        $activity->shouldReceive('log')->twice();

        $service = new LightningMobileMoneyFundingService(
            $lnd,
            $twoFactor,
            Mockery::mock(LedgerService::class),
            Mockery::mock(BitcoinUserBalanceService::class),
            Mockery::mock(BtcMobileMoneyExternalFundingService::class),
            app(BtcMobileMoneySettlementService::class),
            $activity,
        );

        $review = $service->authorizeAndCreateInvoice($user, $payout->id, '123456');
        $this->assertSame(BtcMobileMoneyPayout::STATUS_FUNDING_REVIEW, $review->status);
        $this->assertNotEmpty($review->lightning_payment_hash);
        $this->assertNull($review->lightning_payment_request);
        $this->assertNotEmpty(data_get($review->metadata, 'lightning_invoice_recovery.preimage_encrypted'));

        $this->assertSame(0, $service->reconcilePending(50));
        $recovered = $review->fresh();
        $this->assertSame(BtcMobileMoneyPayout::STATUS_AWAITING_PAYMENT, $recovered->status);
        $this->assertSame('lnbc1000n1recovered-mobile-money-invoice', $recovered->lightning_payment_request);
        $this->assertNull(data_get($recovered->metadata, 'lightning_invoice_recovery.preimage_encrypted'));
    }

    public function test_settled_mobile_money_invoice_verifies_base64_hash_and_hands_off_once(): void
    {
        $user = User::factory()->create();
        $wallet = Wallet::query()->create([
            'user_id' => $user->getKey(), 'asset' => 'BTC', 'network' => 'mainnet', 'status' => 'active',
        ]);
        $preimage = str_repeat("\x01", 32);
        $paymentHash = hash('sha256', $preimage);
        $paymentHashBase64 = base64_encode(hex2bin($paymentHash));
        $this->assertMatchesRegularExpression('/[A-Z]/', $paymentHashBase64);
        $this->assertMatchesRegularExpression('/[a-z]/', $paymentHashBase64);

        $payout = BtcMobileMoneyPayout::query()->create([
            'user_id' => $user->getKey(),
            'wallet_id' => $wallet->id,
            'reference' => 'AFM-LIGHTNING-SETTLED-' . fake()->unique()->lexify('????'),
            'idempotency_key' => (string) \Illuminate\Support\Str::uuid(),
            'network' => 'mainnet',
            'wallet_source' => 'lightning',
            'funding_source' => 'external',
            'operator' => 'MTN',
            'recipient_phone' => '237670000000',
            'amount_sats' => 100_000,
            'btc_usd_cents' => 10_000_000,
            'usd_xaf_milli' => 600_000,
            'xaf_per_btc' => 60_000_000_000,
            'gross_xaf' => 60_000,
            'provider_fee_xaf' => 600,
            'platform_fee_xaf' => 0,
            'payout_xaf' => 59_400,
            'btc_price_source' => 'test',
            'fx_rate_source' => 'test',
            'quote_expires_at' => now()->addMinutes(5),
            'challenge_expires_at' => now()->addMinutes(5),
            'status' => BtcMobileMoneyPayout::STATUS_AWAITING_PAYMENT,
            'funding_status' => 'awaiting_lightning_payment',
            'lightning_payment_hash' => $paymentHash,
            'lightning_payment_request' => 'lnbc1000n1settled-invoice',
            'lightning_amount_msat' => 100_000_000,
            'lightning_invoice_state' => 'OPEN',
            'lightning_expires_at' => now()->addMinutes(30),
        ]);

        $lnd = Mockery::mock(LightningNode::class);
        $lnd->shouldReceive('getInfo')->twice()->andReturn([
            'chains' => [['network' => 'mainnet']], 'synced_to_chain' => true,
        ]);
        $lnd->shouldReceive('lookupInvoice')->once()->with($paymentHash)->andReturn([
            'state' => 'SETTLED',
            'r_hash' => $paymentHashBase64,
            'value_msat' => '100000000',
            'amt_paid_msat' => '100000000',
            'settle_date' => (string) now()->timestamp,
        ]);

        $ledger = Mockery::mock(LedgerService::class);
        $ledger->shouldReceive('creditLightningMobileMoneyFunding')->once();
        $balance = Mockery::mock(BitcoinUserBalanceService::class);
        $balance->shouldReceive('getPostedBalanceForAccount')->once()->andReturn(200_000);
        $externalFunding = Mockery::mock(BtcMobileMoneyExternalFundingService::class);
        $externalFunding->shouldReceive('submitVerifiedLightningPayout')->once();
        $settlement = Mockery::mock(BtcMobileMoneySettlementService::class);
        $settlement->shouldReceive('debitForDispatch')->once()->andReturn(true);
        $activity = Mockery::mock(ActivityLogger::class);
        $activity->shouldReceive('log')->once();

        LedgerAccount::query()->create([
            'user_id' => $user->getKey(),
            'wallet_id' => $wallet->id,
            'code' => sprintf('BTC:USER:%s:mainnet', $user->getKey()),
            'name' => 'User BTC liability',
            'account_type' => 'liability',
            'asset' => 'BTC',
            'network' => 'mainnet',
            'status' => 'active',
        ]);

        $service = new LightningMobileMoneyFundingService(
            $lnd,
            Mockery::mock(TwoFactorService::class),
            $ledger,
            $balance,
            $externalFunding,
            $settlement,
            $activity,
        );

        $this->assertSame(1, $service->reconcilePending(50));
        $this->assertSame(0, $service->reconcilePending(50));
        $settled = $payout->fresh();
        $this->assertSame(BtcMobileMoneyPayout::STATUS_PROCESSING, $settled->status);
        $this->assertNotNull($settled->lightning_settled_at);
        $this->assertNotNull($settled->reserved_at);
    }
}
