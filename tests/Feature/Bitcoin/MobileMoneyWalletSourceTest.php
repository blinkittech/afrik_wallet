<?php

namespace Tests\Feature\Bitcoin;

use App\Models\BtcMobileMoneyPayout;
use App\Models\CustomerKycProfile;
use App\Models\LedgerAccount;
use App\Models\LedgerTransaction;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Bitcoin\BitcoinMarketPriceService;
use App\Services\Activity\ActivityLogger;
use App\Services\Bitcoin\BitcoinUserBalanceService;
use App\Services\Bitcoin\BtcMobileMoneyQuoteService;
use App\Services\Bitcoin\BtcMobileMoneySettlementService;
use App\Services\Bitcoin\BtcMobileMoneyTransferService;
use App\Services\Security\TwoFactorService;
// use App\Services\Lightning\LndRestClient;
use App\Services\Lightning\LightningNode;
use App\Services\Lightning\LightningMobileMoneyFundingService;
use App\Services\Ledger\LedgerService;
use App\Services\Bitcoin\BtcMobileMoneyExternalFundingService;
use App\Services\Fiat\UsdXafRateService;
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

        $market = Mockery::mock(BitcoinMarketPriceService::class);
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

        $quotes = new BtcMobileMoneyQuoteService($market, $fx);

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

        $market = Mockery::mock(BitcoinMarketPriceService::class);
        $fx = Mockery::mock(UsdXafRateService::class);
        $quotes = new BtcMobileMoneyQuoteService($market, $fx);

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
        $dispatch = Mockery::mock(\App\Services\Bitcoin\BtcMobileMoneyPayoutDispatchService::class);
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

        $paymentHashBytes = str_repeat("\x01", 32);
        $lnd = Mockery::mock(LightningNode::class);
        $lnd->shouldReceive('createInvoice')->once()->with(
            100_000,
            'AFRIK BTC-MoMo ' . $payout->reference,
            Mockery::type('int')
        )->andReturn([
            'payment_request' => 'lnbc1000n1afrik-test-invoice',
            'r_hash' => base64_encode($paymentHashBytes),
        ]);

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

}
