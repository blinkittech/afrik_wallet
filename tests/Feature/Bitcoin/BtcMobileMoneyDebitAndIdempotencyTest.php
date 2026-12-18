<?php

namespace Tests\Feature\Bitcoin;

use App\Models\BtcMobileMoneyPayout;
use App\Models\PayoutTransaction;
use App\Middleware\Payments\ValueObjects\PayoutExecutionOutcome;
use App\Middleware\Payments\ValueObjects\PayoutExecutionStatus;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerTransaction;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Bitcoin\BitcoinUserBalanceService;
use App\Middleware\Payments\Payouts\BtcMobileMoneyPayoutDispatchService;
use App\Middleware\Payments\Payouts\BtcMobileMoneySettlementService;
use App\Middleware\Operations\Payouts\PayoutOperatorService;
use App\Middleware\Contracts\Providers\PayoutProvider;
use App\Middleware\Contracts\Providers\PayoutRailCapabilities;
use App\Middleware\Providers\Registry\PayoutProviderRegistry;
use App\Models\PayoutProviderConfiguration;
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

    public function test_legacy_lifecycle_updates_are_mirrored_to_the_canonical_payout(): void
    {
        [$payout] = $this->createInternalPayout();

        $payout->forceFill([
            'provider' => 'campay',
            'provider_status' => 'SUBMITTING',
            'submission_started_at' => now(),
            'status' => BtcMobileMoneyPayout::STATUS_PROCESSING,
        ])->save();

        $canonical = PayoutTransaction::query()
            ->where('legacy_btc_mobile_money_payout_id', $payout->id)
            ->firstOrFail();

        $this->assertSame('campay', $canonical->provider);
        $this->assertSame('SUBMITTING', $canonical->provider_status);
        $this->assertNotNull($canonical->provider_submission_claimed_at);
        $this->assertSame(BtcMobileMoneyPayout::STATUS_PROCESSING, $canonical->status);

        $payout->forceFill([
            'provider_reference' => 'CAMPAY-TEST-REFERENCE',
            'provider_status' => 'SUCCESSFUL',
            'provider_checked_at' => now(),
            'status' => BtcMobileMoneyPayout::STATUS_SETTLED,
            'settled_at' => now(),
            'ledger_posted_at' => now(),
            'reservation_released_at' => now(),
        ])->save();

        $canonical->refresh();
        $this->assertSame('CAMPAY-TEST-REFERENCE', $canonical->provider_reference);
        $this->assertSame('SUCCESSFUL', $canonical->provider_status);
        $this->assertSame(BtcMobileMoneyPayout::STATUS_SETTLED, $canonical->status);
        $this->assertNotNull($canonical->settled_at);
        $this->assertNotNull($canonical->ledger_posted_at);
        $this->assertNotNull($canonical->reservation_released_at);
    }

    public function test_canonical_sync_does_not_create_a_missing_transaction(): void
    {
        [$payout] = $this->createInternalPayout();
        PayoutTransaction::query()
            ->where('legacy_btc_mobile_money_payout_id', $payout->id)
            ->delete();

        $payout->forceFill(['status' => BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN])->save();

        $this->assertDatabaseMissing('payout_transactions', [
            'legacy_btc_mobile_money_payout_id' => $payout->id,
        ]);
    }

    public function test_duplicate_success_callback_does_not_post_a_second_debit(): void
    {
        [$payout] = $this->createInternalPayout();
        $settlement = app(BtcMobileMoneySettlementService::class);
        $settlement->debitForDispatch($payout);
        $outcome = new PayoutExecutionOutcome($payout->reference, PayoutExecutionStatus::SUCCESSFUL, 'XAF', (int) $payout->payout_xaf, null, null);
        $this->assertTrue($settlement->settle($payout->fresh(), $outcome));
        $this->assertFalse($settlement->settle($payout->fresh(), $outcome));

        $this->assertSame(BtcMobileMoneyPayout::STATUS_SETTLED, $payout->fresh()->status);
        $this->assertSame(1, LedgerTransaction::query()->where('type', 'btc_mobile_money_payout')->count());
        $this->assertSame(2, LedgerEntry::query()->count());
    }

    public function test_confirmed_provider_failure_posts_one_compensating_refund(): void
    {
        [$payout, $userAccount] = $this->createInternalPayout();
        $settlement = app(BtcMobileMoneySettlementService::class);
        $settlement->debitForDispatch($payout);

        $outcome = new PayoutExecutionOutcome($payout->reference, PayoutExecutionStatus::FAILED, 'XAF', null, null, null);
        $settlement->fail($payout->fresh(), $outcome);
        $settlement->fail($payout->fresh(), $outcome);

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

        $provider = Mockery::mock(PayoutProvider::class, PayoutRailCapabilities::class);
        $provider->shouldReceive('identifier')->andReturn('campay');
        $provider->shouldReceive('submit')->once()->with(Mockery::on(
            fn (array $request) => $request['external_reference'] === $payout->reference
                && $request['amount'] === (int) $payout->payout_xaf
        ))->andReturn([
            'status' => 'PENDING',
        ]);

        $this->registerProvider($provider);
        $dispatch = app(BtcMobileMoneyPayoutDispatchService::class);

        $this->assertTrue($dispatch->dispatch((int) $payout->id));
        $this->assertFalse($dispatch->dispatch((int) $payout->id));
        $this->assertNull($payout->fresh()->provider_reference);
        $this->assertSame('PENDING', $payout->fresh()->provider_status);
        $this->assertNotNull($payout->fresh()->submission_started_at);

        $canonical = PayoutTransaction::query()
            ->where('legacy_btc_mobile_money_payout_id', $payout->id)
            ->firstOrFail();
        $this->assertSame('campay', $canonical->provider);
        $this->assertSame('PENDING', $canonical->provider_status);
        $this->assertNotNull($canonical->provider_submission_claimed_at);
    }

    public function test_provider_submission_uses_canonical_amount_and_recipient(): void
    {
        [$payout] = $this->createInternalPayout();
        app(BtcMobileMoneySettlementService::class)->debitForDispatch($payout);

        // Deliberately corrupt the legacy projection through the query builder.
        // Provider submission must still use the immutable canonical quote.
        BtcMobileMoneyPayout::query()->whereKey($payout->id)->update([
            'gross_xaf' => 99999,
            'recipient_phone' => '237699999999',
        ]);

        $provider = Mockery::mock(PayoutProvider::class, PayoutRailCapabilities::class);
        $provider->shouldReceive('identifier')->andReturn('campay');
        $provider->shouldReceive('submit')->once()->with(Mockery::on(
            fn (array $request) => $request['external_reference'] === $payout->reference
                && $request['amount'] === 59400
                && $request['currency'] === 'XAF'
                && $request['recipient'] === '237670000000'
        ))->andReturn(['status' => 'PENDING']);

        $this->registerProvider($provider);
        $this->assertTrue(app(BtcMobileMoneyPayoutDispatchService::class)->dispatch((int) $payout->id));

        $canonical = PayoutTransaction::query()
            ->where('legacy_btc_mobile_money_payout_id', $payout->id)
            ->firstOrFail();
        $this->assertSame(60000, $canonical->gross_amount_minor);
        $this->assertSame('237670000000', $canonical->recipient_reference);
        $this->assertNotNull($canonical->provider_submission_claimed_at);
    }

    public function test_successful_provider_status_with_wrong_recipient_amount_is_not_settled(): void
    {
        [$payout] = $this->createInternalPayout();
        $settlement = app(BtcMobileMoneySettlementService::class);
        $settlement->debitForDispatch($payout);

        $provider = Mockery::mock(PayoutProvider::class, PayoutRailCapabilities::class);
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

        $this->registerProvider($provider);
        $dispatch = app(BtcMobileMoneyPayoutDispatchService::class);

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

        $provider = Mockery::mock(PayoutProvider::class, PayoutRailCapabilities::class);
        $provider->shouldReceive('identifier')->andReturn('campay');
        $provider->shouldReceive('submit')->once()->andReturn([
            'external_reference' => $payout->reference,
            'status' => 'SUCCESSFUL',
            'currency' => 'XAF',
            'amount' => (string) $payout->payout_xaf,
            'app_amount' => (string) $payout->gross_xaf,
            'operator' => $payout->operator,
        ]);

        $this->registerProvider($provider);
        $dispatch = app(BtcMobileMoneyPayoutDispatchService::class);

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

        $provider = Mockery::mock(PayoutProvider::class, PayoutRailCapabilities::class);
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

        $this->registerProvider($provider);
        $dispatch = app(BtcMobileMoneyPayoutDispatchService::class);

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

    public function test_operator_can_link_a_verified_provider_reference_only_after_dispatch_claim(): void
    {
        [$payout] = $this->createInternalPayout();
        app(BtcMobileMoneySettlementService::class)->debitForDispatch($payout);
        // debitForDispatch locks and updates a separately loaded model. Refresh
        // this fixture before changing lifecycle fields so a stale null
        // ledger_posted_at value cannot overwrite the posted debit timestamp.
        $payout->refresh();
        $payout->forceFill([
            'provider' => 'campay',
            'status' => BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN,
            'submission_started_at' => now()->subMinutes(20),
        ])->save();

        $this->assertTrue(app(PayoutOperatorService::class)->linkProviderReference(
            $payout->reference,
            'PROVIDER-REF-OPERATOR-001'
        ));

        $this->assertSame('PROVIDER-REF-OPERATOR-001', $payout->fresh()->provider_reference);
        $this->assertSame(BtcMobileMoneyPayout::STATUS_PROCESSING, $payout->fresh()->status);
    }

    public function test_operator_cannot_link_a_provider_reference_already_assigned_to_another_payout(): void
    {
        [$first] = $this->createInternalPayout();
        [$second] = $this->createInternalPayout();
        $settlement = app(BtcMobileMoneySettlementService::class);
        $settlement->debitForDispatch($first);
        $settlement->debitForDispatch($second);

        // The settlement service updates locked model instances, not these
        // original fixture objects. Refresh both before changing their state.
        $first->refresh();
        $second->refresh();

        foreach ([$first, $second] as $payout) {
            $payout->forceFill([
                'provider' => 'campay',
                'status' => BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN,
                'submission_started_at' => now()->subMinutes(20),
            ])->save();
        }

        $operator = app(PayoutOperatorService::class);
        $this->assertTrue($operator->linkProviderReference($first->reference, 'PROVIDER-REF-UNIQUE-001'));
        $this->assertFalse($operator->linkProviderReference($second->reference, 'PROVIDER-REF-UNIQUE-001'));
        $this->assertNull($second->fresh()->provider_reference);
    }

    public function test_operator_cannot_release_an_uncertain_payout_before_the_review_window(): void
    {
        [$payout] = $this->createInternalPayout();
        $payout->forceFill([
            'provider' => 'campay',
            'status' => BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN,
            'submission_started_at' => now()->subMinutes(5),
        ])->save();

        $this->assertFalse(app(PayoutOperatorService::class)->releaseUnknownReservation($payout->reference));
        $this->assertSame(BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN, $payout->fresh()->status);
        $this->assertNull($payout->fresh()->reservation_released_at);
    }

    public function test_operator_can_release_only_a_stale_unsubmitted_debit_reservation_after_verification(): void
    {
        [$payout] = $this->createInternalPayout();
        $payout->forceFill([
            'provider' => 'campay',
            'status' => BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN,
            'submission_started_at' => now()->subMinutes(20),
        ])->save();

        $this->assertTrue(app(PayoutOperatorService::class)->releaseUnknownReservation($payout->reference));
        $this->assertSame(BtcMobileMoneyPayout::STATUS_FAILED, $payout->fresh()->status);
        $this->assertNotNull($payout->fresh()->reservation_released_at);
        $this->assertNull($payout->fresh()->ledger_posted_at);
    }


    public function test_webhook_success_during_provider_submission_is_not_regressed_by_late_pending_response(): void
    {
        [$payout] = $this->createInternalPayout();
        $settlement = app(BtcMobileMoneySettlementService::class);
        $settlement->debitForDispatch($payout);

        $provider = Mockery::mock(PayoutProvider::class, PayoutRailCapabilities::class);
        $provider->shouldReceive('identifier')->andReturn('campay');
        $provider->shouldReceive('submit')->once()->andReturnUsing(function () use ($payout, $settlement): array {
            $payout->fresh()->forceFill([
                'provider_reference' => 'CAMPAY-LATE-PENDING-001',
                'provider_status' => 'SUCCESSFUL',
            ])->save();
            $outcome = new PayoutExecutionOutcome(
                $payout->reference,
                PayoutExecutionStatus::SUCCESSFUL,
                'XAF',
                (int) $payout->payout_xaf,
                null,
                null,
            );
            $settlement->settle($payout->fresh(), $outcome);

            // Simulate the HTTP response arriving after a webhook already settled.
            return [
                'reference' => 'CAMPAY-LATE-PENDING-001',
                'external_reference' => $payout->reference,
                'status' => 'PENDING',
                'currency' => 'XAF',
                'amount' => (string) $payout->payout_xaf,
                'operator' => $payout->operator,
            ];
        });

        $this->registerProvider($provider);
        $this->assertTrue(app(BtcMobileMoneyPayoutDispatchService::class)->dispatch((int) $payout->id));

        $fresh = $payout->fresh();
        $this->assertSame(BtcMobileMoneyPayout::STATUS_SETTLED, $fresh->status);
        $this->assertSame('SUCCESSFUL', $fresh->provider_status);
        $this->assertNotNull($fresh->settled_at);
        $this->assertSame(1, LedgerTransaction::query()->where('type', 'btc_mobile_money_payout')->count());
        $this->assertSame(0, LedgerTransaction::query()->where('type', 'btc_mobile_money_refund')->count());
    }

    public function test_webhook_failure_during_provider_submission_is_not_regressed_by_late_pending_response(): void
    {
        [$payout] = $this->createInternalPayout();
        $settlement = app(BtcMobileMoneySettlementService::class);
        $settlement->debitForDispatch($payout);

        $provider = Mockery::mock(PayoutProvider::class, PayoutRailCapabilities::class);
        $provider->shouldReceive('identifier')->andReturn('campay');
        $provider->shouldReceive('submit')->once()->andReturnUsing(function () use ($payout, $settlement): array {
            $payout->fresh()->forceFill([
                'provider_reference' => 'CAMPAY-LATE-FAILED-001',
                'provider_status' => 'FAILED',
            ])->save();
            $outcome = new PayoutExecutionOutcome(
                $payout->reference,
                PayoutExecutionStatus::FAILED,
                'XAF',
                null,
                null,
                null,
            );
            $settlement->fail($payout->fresh(), $outcome);

            return [
                'reference' => 'CAMPAY-LATE-FAILED-001',
                'external_reference' => $payout->reference,
                'status' => 'PENDING',
                'currency' => 'XAF',
                'amount' => (string) $payout->payout_xaf,
                'operator' => $payout->operator,
            ];
        });

        $this->registerProvider($provider);
        $this->assertTrue(app(BtcMobileMoneyPayoutDispatchService::class)->dispatch((int) $payout->id));

        $fresh = $payout->fresh();
        $this->assertSame(BtcMobileMoneyPayout::STATUS_FAILED, $fresh->status);
        $this->assertNotNull($fresh->refunded_at);
        $this->assertSame(1, LedgerTransaction::query()->where('type', 'btc_mobile_money_payout')->count());
        $this->assertSame(1, LedgerTransaction::query()->where('type', 'btc_mobile_money_refund')->count());
    }

    public function test_uncertain_provider_submission_keeps_debit_posted_and_blocks_resubmission(): void
    {
        [$payout] = $this->createInternalPayout();
        app(BtcMobileMoneySettlementService::class)->debitForDispatch($payout);

        $provider = Mockery::mock(PayoutProvider::class, PayoutRailCapabilities::class);
        $provider->shouldReceive('identifier')->andReturn('campay');
        $provider->shouldReceive('submit')->once()->andThrow(new \RuntimeException('Connection timed out after request write.'));

        $this->registerProvider($provider);
        $dispatch = app(BtcMobileMoneyPayoutDispatchService::class);

        $this->assertFalse($dispatch->dispatch((int) $payout->id));
        $this->assertFalse($dispatch->dispatch((int) $payout->id));

        $fresh = $payout->fresh();
        $this->assertSame(BtcMobileMoneyPayout::STATUS_PROCESSING, $fresh->status);
        $this->assertNotNull($fresh->submission_started_at);
        $this->assertNotNull($fresh->ledger_posted_at);
        $this->assertNull($fresh->reservation_released_at);
        $this->assertSame(1, LedgerTransaction::query()->where('type', 'btc_mobile_money_payout')->count());
        $this->assertSame(0, LedgerTransaction::query()->where('type', 'btc_mobile_money_refund')->count());
    }

    public function test_provider_success_with_wrong_afrik_reference_is_never_settled_or_refunded(): void
    {
        [$payout] = $this->createInternalPayout();
        app(BtcMobileMoneySettlementService::class)->debitForDispatch($payout);

        $provider = Mockery::mock(PayoutProvider::class, PayoutRailCapabilities::class);
        $provider->shouldReceive('identifier')->andReturn('campay');
        $provider->shouldReceive('submit')->once()->andReturn([
            'reference' => 'CAMPAY-WRONG-AFRIK-REF-001',
            'external_reference' => 'AFM-ANOTHER-PAYOUT',
            'status' => 'SUCCESSFUL',
            'currency' => 'XAF',
            'amount' => (string) $payout->payout_xaf,
            'operator' => $payout->operator,
        ]);

        $this->registerProvider($provider);
        $this->assertFalse(app(BtcMobileMoneyPayoutDispatchService::class)->dispatch((int) $payout->id));

        $fresh = $payout->fresh();
        $this->assertSame(BtcMobileMoneyPayout::STATUS_PROCESSING, $fresh->status);
        $this->assertSame('SUCCESSFUL', $fresh->provider_status);
        $this->assertNotNull($fresh->ledger_posted_at);
        $this->assertNull($fresh->reservation_released_at);
        $this->assertNull($fresh->settled_at);
        $this->assertSame(1, LedgerTransaction::query()->where('type', 'btc_mobile_money_payout')->count());
        $this->assertSame(0, LedgerTransaction::query()->where('type', 'btc_mobile_money_refund')->count());
    }

    private function registerProvider(PayoutProvider $provider): void
    {
        config([
            'middleware.market.default_provider' => 'campay',
            'services.fiat_payouts.enabled' => true,
            'services.campay.enabled' => true,
        ]);
        PayoutProviderConfiguration::query()->updateOrCreate(
            ['identifier' => 'campay'],
            ['enabled' => true, 'is_default' => true, 'countries' => ['CM'], 'currencies' => ['XAF'], 'operators' => ['MTN', 'ORANGE']]
        );
        $provider->shouldReceive('countries')->andReturn(['CM']);
        $provider->shouldReceive('currencies')->andReturn(['XAF']);
        $provider->shouldReceive('operators')->andReturn(['MTN', 'ORANGE']);
        $provider->shouldReceive('rails')->andReturn(['mobile_money']);
        app(PayoutProviderRegistry::class)->register($provider, replace: true);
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
        LedgerAccount::query()->firstOrCreate(
            ['code' => 'BTC:CUSTODY:main'],
            [
                'name' => 'Bitcoin Custody Asset',
                'account_type' => 'asset',
                'asset' => 'BTC',
                'network' => 'main',
                'status' => 'active',
            ]
        );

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

        PayoutTransaction::query()->create([
            'legacy_btc_mobile_money_payout_id' => $payout->id,
            'user_id' => $payout->user_id,
            'wallet_id' => $payout->wallet_id,
            'reference' => $payout->reference,
            'idempotency_key' => $payout->idempotency_key,
            'network' => $payout->network,
            'country_code' => 'CM',
            'currency_code' => 'XAF',
            'payout_rail' => 'mobile_money',
            'operator' => $payout->operator,
            'recipient_reference' => $payout->recipient_phone,
            'recipient_details' => ['phone' => $payout->recipient_phone],
            'wallet_source' => $payout->wallet_source,
            'funding_source' => $payout->funding_source,
            'funding_status' => $payout->funding_status,
            'amount_sats' => $payout->amount_sats,
            'gross_amount_minor' => $payout->gross_xaf,
            'recipient_amount_minor' => $payout->payout_xaf,
            'provider_fee_minor' => $payout->provider_fee_xaf,
            'platform_fee_minor' => $payout->platform_fee_xaf,
            'quote_snapshot' => ['test_fixture' => true],
            'quote_expires_at' => $payout->quote_expires_at,
            'status' => $payout->status,
            'authorized_at' => $payout->authorized_at,
            'reserved_at' => $payout->reserved_at,
        ]);

        return [$payout, $userAccount];
    }
}
