<?php

namespace Tests\Feature\Bitcoin;

use App\Models\BtcMobileMoneyPayout;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerTransaction;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Activity\ActivityLogger;
use App\Services\Bitcoin\BitcoinUserBalanceService;
use App\Services\Bitcoin\BtcMobileMoneyPayoutDispatchService;
use App\Services\Bitcoin\BtcMobileMoneySettlementService;
use App\Services\Providers\FiatPayoutProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class BtcMobileMoneyDebitAndIdempotencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_is_debited_once_before_provider_dispatch(): void
    {
        [$payout, $userAccount] = $this->createInternalPayout();
        $settlement = app(BtcMobileMoneySettlementService::class);

        $this->assertTrue($settlement->debitForDispatch($payout));
        $this->assertTrue($settlement->debitForDispatch($payout->fresh()));

        $fresh = $payout->fresh();
        $this->assertNotNull($fresh->ledger_posted_at);
        $this->assertDatabaseCount('ledger_transactions', 1);
        $this->assertDatabaseCount('ledger_entries', 2);
        $this->assertSame(-100_000, app(BitcoinUserBalanceService::class)->getPostedBalanceForAccount($userAccount));
    }

    public function test_duplicate_success_callback_does_not_post_a_second_debit(): void
    {
        [$payout] = $this->createInternalPayout();
        $settlement = app(BtcMobileMoneySettlementService::class);
        $settlement->debitForDispatch($payout);
        $payout->forceFill(['provider_reference' => 'CAMPAY-SUCCESS-001'])->save();

        $success = [
            'reference' => 'CAMPAY-SUCCESS-001',
            'external_reference' => $payout->reference,
            'status' => 'SUCCESSFUL',
            'currency' => 'XAF',
            'amount' => (string) $payout->payout_xaf,
        ];

        $this->assertTrue($settlement->settle($payout->fresh(), $success));
        $this->assertFalse($settlement->settle($payout->fresh(), $success));

        $this->assertSame(BtcMobileMoneyPayout::STATUS_SETTLED, $payout->fresh()->status);
        $this->assertSame(1, LedgerTransaction::query()->where('type', 'btc_mobile_money_payout')->count());
        $this->assertSame(2, LedgerEntry::query()->count());
    }

    public function test_confirmed_provider_failure_posts_one_compensating_refund(): void
    {
        [$payout, $userAccount] = $this->createInternalPayout();
        $settlement = app(BtcMobileMoneySettlementService::class);
        $settlement->debitForDispatch($payout);

        $payout->forceFill(['provider_reference' => 'CAMPAY-FAIL-001'])->save();
        $failure = [
            'reference' => 'CAMPAY-FAIL-001',
            'external_reference' => $payout->reference,
            'status' => 'FAILED',
            'currency' => 'XAF',
            'amount' => (string) $payout->payout_xaf,
        ];

        $settlement->fail($payout->fresh(), $failure);
        $settlement->fail($payout->fresh(), $failure);

        $fresh = $payout->fresh();
        $this->assertSame(BtcMobileMoneyPayout::STATUS_FAILED, $fresh->status);
        $this->assertNotNull($fresh->refunded_at);
        $this->assertDatabaseHas('ledger_transactions', [
            'reference' => 'btc-mobile-money:' . $payout->reference,
            'type' => 'btc_mobile_money_payout',
        ]);
        $this->assertDatabaseHas('ledger_transactions', [
            'reference' => 'btc-mobile-money-refund:' . $payout->reference,
            'type' => 'btc_mobile_money_refund',
        ]);
        $this->assertSame(2, LedgerTransaction::query()->count());
        $this->assertSame(4, LedgerEntry::query()->count());
        $this->assertSame(0, app(BitcoinUserBalanceService::class)->getPostedBalanceForAccount($userAccount));
    }

    public function test_duplicate_dispatch_cannot_submit_to_campay_twice(): void
    {
        [$payout] = $this->createInternalPayout();
        $settlement = app(BtcMobileMoneySettlementService::class);
        $settlement->debitForDispatch($payout);

        $provider = Mockery::mock(FiatPayoutProvider::class);
        $provider->shouldReceive('identifier')->andReturn('campay');
        $provider->shouldReceive('submit')->once()->with(Mockery::on(
            fn (array $request) => $request['external_reference'] === $payout->reference
                && $request['amount'] === (int) $payout->gross_xaf
        ))->andReturn([
            'status' => 'PENDING',
        ]);

        $dispatch = new BtcMobileMoneyPayoutDispatchService(
            $provider,
            $settlement,
            app(ActivityLogger::class)
        );

        $this->assertTrue($dispatch->dispatch((int) $payout->id));
        $this->assertFalse($dispatch->dispatch((int) $payout->id));
        $this->assertNull($payout->fresh()->provider_reference);
        $this->assertSame('PENDING', $payout->fresh()->provider_status);
        $this->assertNotNull($payout->fresh()->submission_started_at);
    }

    public function test_successful_provider_status_with_wrong_recipient_amount_is_not_settled(): void
    {
        [$payout] = $this->createInternalPayout();
        $settlement = app(BtcMobileMoneySettlementService::class);
        $settlement->debitForDispatch($payout);

        $provider = Mockery::mock(FiatPayoutProvider::class);
        $provider->shouldReceive('identifier')->andReturn('campay');
        $provider->shouldReceive('submit')->once()->andReturn([
            'reference' => 'CAMPAY-AMOUNT-MISMATCH-001',
            'external_reference' => $payout->reference,
            'status' => 'SUCCESSFUL',
            'currency' => 'XAF',
            'amount' => (string) ((int) $payout->payout_xaf - 1),
            'app_amount' => (string) $payout->gross_xaf,
            'operator' => $payout->operator,
        ]);

        $dispatch = new BtcMobileMoneyPayoutDispatchService(
            $provider,
            $settlement,
            app(ActivityLogger::class)
        );

        $this->assertTrue($dispatch->dispatch((int) $payout->id));

        $fresh = $payout->fresh();
        $this->assertSame(BtcMobileMoneyPayout::STATUS_AMOUNT_MISMATCH, $fresh->status);
        $this->assertSame('SUCCESSFUL', $fresh->provider_status);
        $this->assertSame('CAMPAY-AMOUNT-MISMATCH-001', $fresh->provider_reference);
        $this->assertNull($fresh->reservation_released_at);
        $this->assertNotNull($fresh->ledger_posted_at);
        $this->assertNull($fresh->settled_at);
        $this->assertSame(1, LedgerTransaction::query()->where('type', 'btc_mobile_money_payout')->count());
        $this->assertSame(0, LedgerTransaction::query()->where('type', 'btc_mobile_money_refund')->count());
    }


    public function test_successful_submission_can_settle_without_waiting_for_provider_reference(): void
    {
        [$payout] = $this->createInternalPayout();
        $settlement = app(BtcMobileMoneySettlementService::class);
        $settlement->debitForDispatch($payout);

        $provider = Mockery::mock(FiatPayoutProvider::class);
        $provider->shouldReceive('identifier')->andReturn('campay');
        $provider->shouldReceive('submit')->once()->andReturn([
            'external_reference' => $payout->reference,
            'status' => 'SUCCESSFUL',
            'currency' => 'XAF',
            'amount' => (string) $payout->payout_xaf,
            'app_amount' => (string) $payout->gross_xaf,
            'operator' => $payout->operator,
        ]);

        $dispatch = new BtcMobileMoneyPayoutDispatchService(
            $provider,
            $settlement,
            app(ActivityLogger::class)
        );

        $this->assertTrue($dispatch->dispatch((int) $payout->id));
        $fresh = $payout->fresh();
        $this->assertSame(BtcMobileMoneyPayout::STATUS_SETTLED, $fresh->status);
        $this->assertNull($fresh->provider_reference);
        $this->assertNotNull($fresh->settled_at);
        $this->assertSame(1, LedgerTransaction::query()->where('type', 'btc_mobile_money_payout')->count());
        $this->assertSame(0, LedgerTransaction::query()->where('type', 'btc_mobile_money_refund')->count());
    }

    public function test_campay_success_with_app_amount_equal_to_net_payout_is_recorded_without_staying_pending(): void
    {
        [$payout] = $this->createInternalPayout();
        $settlement = app(BtcMobileMoneySettlementService::class);
        $settlement->debitForDispatch($payout);

        $provider = Mockery::mock(FiatPayoutProvider::class);
        $provider->shouldReceive('identifier')->andReturn('campay');
        $provider->shouldReceive('submit')->once()->andReturn([
            'reference' => 'CAMPAY-REAL-WORLD-001',
            'external_reference' => $payout->reference,
            'status' => 'SUCCESSFUL',
            'currency' => 'XAF',
            'amount' => (string) ((int) $payout->payout_xaf - 11),
            'app_amount' => (string) $payout->payout_xaf,
            'operator' => $payout->operator,
        ]);

        $dispatch = new BtcMobileMoneyPayoutDispatchService(
            $provider,
            $settlement,
            app(ActivityLogger::class)
        );

        $this->assertTrue($dispatch->dispatch((int) $payout->id));
        $fresh = $payout->fresh();
        $this->assertSame(BtcMobileMoneyPayout::STATUS_AMOUNT_MISMATCH, $fresh->status);
        $this->assertSame('SUCCESSFUL', $fresh->provider_status);
        $this->assertNotNull($fresh->provider_reference);
        $this->assertNotNull($fresh->ledger_posted_at);
        $this->assertNull($fresh->settled_at);
        $this->assertNull($fresh->reservation_released_at);
        $this->assertSame(1, LedgerTransaction::query()->where('type', 'btc_mobile_money_payout')->count());
        $this->assertSame(0, LedgerTransaction::query()->where('type', 'btc_mobile_money_refund')->count());
    }

    private function createInternalPayout(): array
    {
        $user = User::factory()->create();
        $wallet = Wallet::query()->create([
            'user_id' => $user->getKey(),
            'asset' => 'BTC',
            'network' => 'main',
            'status' => 'active',
        ]);
        $userAccount = LedgerAccount::query()->create([
            'code' => 'BTC:USER:' . $user->getKey() . ':main',
            'user_id' => $user->getKey(),
            'wallet_id' => $wallet->id,
            'name' => 'User BTC Liability',
            'account_type' => 'liability',
            'asset' => 'BTC',
            'network' => 'main',
            'status' => 'active',
        ]);
        LedgerAccount::query()->create([
            'code' => 'BTC:CUSTODY:main',
            'name' => 'Bitcoin Custody Asset',
            'account_type' => 'asset',
            'asset' => 'BTC',
            'network' => 'main',
            'status' => 'active',
        ]);

        $payout = BtcMobileMoneyPayout::query()->create([
            'user_id' => $user->getKey(),
            'wallet_id' => $wallet->id,
            'reference' => 'AFM-IDEMP-' . strtoupper(fake()->unique()->lexify('????????')),
            'idempotency_key' => (string) fake()->uuid(),
            'network' => 'main',
            'wallet_source' => 'onchain',
            'funding_source' => 'internal',
            'operator' => 'MTN',
            'recipient_phone' => '237670000000',
            'input_mode' => 'BTC',
            'amount_sats' => 100_000,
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
            'status' => BtcMobileMoneyPayout::STATUS_PROCESSING,
            'authorized_at' => now(),
            'reserved_at' => now(),
            'funding_status' => 'not_required',
        ]);

        return [$payout, $userAccount];
    }
}
