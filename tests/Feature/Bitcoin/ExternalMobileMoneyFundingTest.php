<?php

namespace Tests\Feature\Bitcoin;

use App\Models\BitcoinTransaction;
use App\Models\BtcMobileMoneyPayout;
use App\Models\LedgerAccount;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletAddress;
use App\Services\Bitcoin\BitcoinCustomerBalanceService;
use App\Services\Bitcoin\BitcoinRpcClient;
use App\Services\Bitcoin\BtcMobileMoneyExternalFundingService;
use App\Services\Bitcoin\BtcMobileMoneyPayoutDispatchService;
use App\Services\Providers\FiatPayoutProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class ExternalMobileMoneyFundingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['bitcoin.deposit_confirmations' => 1]);
        config(['services.btc_mobile_money.external_onchain_confirmations' => 5]);
        config(['services.btc_mobile_money.enabled' => true]);
        config(['services.campay.enabled' => true]);
    }

    public function test_cam_pay_is_not_called_before_deposit_ledger_credit(): void
    {
        [$payout, $deposit] = $this->createFundingPair(100_000, 100_000, false);

        $provider = Mockery::mock(FiatPayoutProvider::class);
        $provider->shouldNotReceive('submit');

        $this->app->instance(FiatPayoutProvider::class, $provider);

        app(BtcMobileMoneyExternalFundingService::class)
            ->processConfirmedDeposit($deposit);

        $this->assertSame(
            BtcMobileMoneyPayout::STATUS_AWAITING_PAYMENT,
            $payout->fresh()->status
        );

        $this->assertNull($payout->fresh()->submission_started_at);
    }

    public function test_underpayment_is_credited_to_wallet_but_never_submitted_to_campay(): void
    {
        $this->assertAmountMismatchDoesNotSubmit(100_000, 99_999);
    }

    public function test_overpayment_is_credited_to_wallet_but_never_submitted_to_campay(): void
    {
        $this->assertAmountMismatchDoesNotSubmit(100_000, 100_001);
    }

    public function test_external_onchain_payout_waits_for_five_confirmations(): void
    {
        [$payout, $deposit] = $this->createFundingPair(100_000, 100_000, true);
        $deposit->forceFill(['confirmations' => 4])->save();

        $provider = Mockery::mock(FiatPayoutProvider::class);
        $provider->shouldNotReceive('submit');
        $this->app->instance(FiatPayoutProvider::class, $provider);

        app(BtcMobileMoneyExternalFundingService::class)->processConfirmedDeposit($deposit->fresh());

        $this->assertSame(BtcMobileMoneyPayout::STATUS_AWAITING_PAYMENT, $payout->fresh()->status);
        $this->assertNull($payout->fresh()->ledger_posted_at);
        $this->assertNull($payout->fresh()->submission_started_at);
    }

    public function test_exact_confirmed_and_credited_amount_is_submitted_once(): void
    {
        [$payout, $deposit, $account] = $this->createFundingPair(
            100_000,
            100_000,
            true
        );

        $this->mockBitcoinTransaction($deposit, 100_000);

        $balance = Mockery::mock(BitcoinCustomerBalanceService::class);

        $balance->shouldReceive('getPostedBalanceForAccount')
            ->once()
            ->with(Mockery::on(
                fn ($candidate) => (int) $candidate->id === (int) $account->id
            ))
            ->andReturn(100_000);

        $this->app->instance(BitcoinCustomerBalanceService::class, $balance);

        $provider = Mockery::mock(FiatPayoutProvider::class);
        $provider->shouldNotReceive('submit');
        $this->app->instance(FiatPayoutProvider::class, $provider);

        $dispatch = Mockery::mock(BtcMobileMoneyPayoutDispatchService::class);
        $dispatch->shouldReceive('dispatch')->once()->with((int) $payout->id);
        $dispatch->shouldNotReceive('queue');
        $this->app->instance(BtcMobileMoneyPayoutDispatchService::class, $dispatch);

        $service = app(BtcMobileMoneyExternalFundingService::class);

        $service->processConfirmedDeposit($deposit);
        $service->processConfirmedDeposit($deposit->fresh());

        $fresh = $payout->fresh();

        $this->assertSame(
            BtcMobileMoneyPayout::STATUS_PROCESSING,
            $fresh->status
        );

        $this->assertSame('exact_amount_credited', $fresh->funding_status);
        $this->assertSame(100_000, (int) $fresh->received_amount_sats);

        $this->assertNull($fresh->provider_reference);
        $this->assertNotNull($fresh->reserved_at);
        $this->assertNotNull($fresh->ledger_posted_at);
        $this->assertNull($fresh->submission_started_at);
    }

    private function assertAmountMismatchDoesNotSubmit(
        int $expected,
        int $received
    ): void {
        [$payout, $deposit] = $this->createFundingPair(
            $expected,
            $received,
            true
        );

        $this->mockBitcoinTransaction($deposit, $received);

        $provider = Mockery::mock(FiatPayoutProvider::class);
        $provider->shouldNotReceive('submit');

        $this->app->instance(FiatPayoutProvider::class, $provider);

        app(BtcMobileMoneyExternalFundingService::class)
            ->processConfirmedDeposit($deposit);

        $fresh = $payout->fresh();

        $this->assertSame(
            BtcMobileMoneyPayout::STATUS_AMOUNT_MISMATCH,
            $fresh->status
        );

        $this->assertSame('amount_mismatch', $fresh->funding_status);
        $this->assertSame($received, (int) $fresh->received_amount_sats);
        $this->assertNull($fresh->reserved_at);

        $this->assertDatabaseHas('bitcoin_notification_events', [
            'event_key' => 'btc-mobile-money:mobile_money_funding_mismatch:' . $payout->id,
            'status' => 'pending',
        ]);
    }

    /**
     * Mock Bitcoin Core's wallet transaction response.
     *
     * The production service uses gettransaction to independently verify
     * the complete set of outputs sent to the unique payment address.
     */
    private function mockBitcoinTransaction(
        BitcoinTransaction $deposit,
        int $receivedAmountSats
    ): void {
        $deposit->loadMissing('walletAddress');

        $address = $deposit->walletAddress;

        $this->assertNotNull($address);

        $btcAmount = number_format(
            $receivedAmountSats / 100_000_000,
            8,
            '.',
            ''
        );

        $bitcoin = Mockery::mock(BitcoinRpcClient::class);

        $bitcoin->shouldReceive('call')
            ->once()
            ->with(
                'gettransaction',
                [$deposit->txid, true],
                true
            )
            ->andReturn([
                'details' => [
                    [
                        'category' => 'receive',
                        'address' => $address->address,
                        'vout' => (int) $deposit->vout,
                        'amount' => $btcAmount,
                    ],
                ],
            ]);

        $this->app->instance(BitcoinRpcClient::class, $bitcoin);
    }

    /**
     * @return array{BtcMobileMoneyPayout, BitcoinTransaction, LedgerAccount}
     */
    private function createFundingPair(
        int $expected,
        int $received,
        bool $credited
    ): array {
        $user = User::factory()->create();

        $wallet = Wallet::create([
            'user_id' => $user->getKey(),
            'asset' => 'BTC',
            'network' => 'testnet4',
            'status' => 'active',
        ]);

        $address = WalletAddress::create([
            'wallet_id' => $wallet->id,
            'address' => 'tb1q' . strtolower(
                fake()->unique()->bothify('??????????????????????????????????')
            ),
            'network' => 'testnet4',
            'address_type' => 'bech32',
            'label' => 'afrik-mm-test-' . fake()->unique()->numerify('######'),
            'script_pub_key' => '0014' . str_repeat('a', 40),
            'status' => 'active',
            'is_used' => true,
            'first_seen_at' => now()->subMinute(),
            'last_seen_at' => now(),
        ]);

        $account = LedgerAccount::create([
            'user_id' => $user->getKey(),
            'wallet_id' => $wallet->id,
            'code' => 'BTC:CUSTOMER:' . $user->getKey() . ':testnet4',
            'name' => 'Customer BTC liability',
            'account_type' => 'liability',
            'asset' => 'BTC',
            'network' => 'testnet4',
            'status' => 'active',
        ]);

        LedgerAccount::create([
            'code' => 'BTC:CUSTODY:testnet4',
            'name' => 'Bitcoin custody asset',
            'account_type' => 'asset',
            'asset' => 'BTC',
            'network' => 'testnet4',
            'status' => 'active',
        ]);

        $payout = BtcMobileMoneyPayout::create([
            'user_id' => $user->getKey(),
            'wallet_id' => $wallet->id,
            'reference' => 'AFM-' . strtoupper(
                fake()->unique()->bothify('??????????????????')
            ),
            'idempotency_key' => (string) fake()->uuid(),
            'network' => 'testnet4',
            'operator' => 'MTN',
            'recipient_phone' => '237670000000',
            'input_mode' => 'BTC',
            'amount_sats' => $expected,
            'btc_usd_cents' => 100_000_000,
            'usd_xaf_milli' => 600_000,
            'xaf_per_btc' => 60_000_000,
            'gross_xaf' => 60_000,
            'provider_fee_xaf' => 600,
            'platform_fee_xaf' => 0,
            'payout_xaf' => 59_400,
            'btc_price_source' => 'test',
            'fx_rate_source' => 'test',
            'quote_expires_at' => now()->addMinutes(5),
            'status' => BtcMobileMoneyPayout::STATUS_AWAITING_PAYMENT,
            'funding_source' => 'external',
            'funding_status' => 'awaiting_payment',
            'payment_wallet_address_id' => $address->id,
            'payment_expires_at' => now()->addMinutes(20),
        ]);

        $deposit = BitcoinTransaction::create([
            'wallet_id' => $wallet->id,
            'wallet_address_id' => $address->id,
            'user_id' => $user->getKey(),
            'network' => 'testnet4',
            'txid' => hash('sha256', fake()->unique()->uuid()),
            'vout' => 0,
            'amount_sats' => $received,
            'confirmations' => 5,
            'block_hash' => str_repeat('b', 64),
            'block_height' => 123,
            'status' => $credited ? 'credited' : 'confirmed',
            'detected_at' => now()->subMinute(),
            'confirmed_at' => now(),
            'credited_at' => $credited ? now() : null,
            'last_seen_at' => now(),
            'metadata' => [],
        ]);

        return [$payout, $deposit, $account];
    }
}
