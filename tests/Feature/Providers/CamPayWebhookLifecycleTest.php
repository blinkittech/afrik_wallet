<?php

namespace Tests\Feature\Providers;

use App\Models\BtcMobileMoneyPayout;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerTransaction;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Bitcoin\BitcoinUserBalanceService;
use App\Services\Bitcoin\BtcMobileMoneySettlementService;
use App\Services\Providers\FiatPayoutProvider;
use App\Services\Providers\FiatPayoutProviderRegistry;
use App\Services\Providers\FiatPayoutWebhookProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class CamPayWebhookLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_success_callback_settles_payout_and_duplicate_callback_does_not_post_again(): void
    {
        [$payout] = $this->createInternalPayout();
        $settlement = app(BtcMobileMoneySettlementService::class);
        $settlement->debitForDispatch($payout);
        $payout->forceFill(['provider' => 'campay'])->save();

        $this->registerCamPayEvent($this->event($payout, 'SUCCESSFUL', 'CAMPAY-LIFECYCLE-SUCCESS-1'));

        $first = $this->postJson('/api/webhooks/campay/btc-mobile-money', ['signature' => 'valid']);
        $first->assertOk()->assertJsonPath('ok', true)->assertJsonPath('processed', true);

        $second = $this->postJson('/api/webhooks/campay/btc-mobile-money', ['signature' => 'valid']);
        $second->assertOk()->assertJsonPath('ok', true)->assertJsonPath('processed', false);

        $this->assertSame(BtcMobileMoneyPayout::STATUS_SETTLED, $payout->fresh()->status);
        $this->assertNotNull($payout->fresh()->settled_at);
        $this->assertNotNull($payout->fresh()->reservation_released_at);
        $this->assertSame(1, LedgerTransaction::query()->where('type', 'btc_mobile_money_payout')->count());
        $this->assertSame(0, LedgerTransaction::query()->where('type', 'btc_mobile_money_refund')->count());
        $this->assertSame(2, LedgerEntry::query()->count());
    }

    public function test_confirmed_failure_callback_refunds_once_even_when_callback_is_repeated(): void
    {
        [$payout, $userAccount] = $this->createInternalPayout();
        $settlement = app(BtcMobileMoneySettlementService::class);
        $settlement->debitForDispatch($payout);
        $payout->forceFill(['provider' => 'campay'])->save();

        $this->registerCamPayEvent($this->event($payout, 'FAILED', 'CAMPAY-LIFECYCLE-FAILED-1'));

        $first = $this->postJson('/api/webhooks/campay/btc-mobile-money', ['signature' => 'valid']);
        $first->assertOk()->assertJsonPath('ok', true)->assertJsonPath('processed', true);

        $second = $this->postJson('/api/webhooks/campay/btc-mobile-money', ['signature' => 'valid']);
        $second->assertOk()->assertJsonPath('ok', true)->assertJsonPath('processed', false);

        $fresh = $payout->fresh();
        $this->assertSame(BtcMobileMoneyPayout::STATUS_FAILED, $fresh->status);
        $this->assertNotNull($fresh->refunded_at);
        $this->assertNotNull($fresh->reservation_released_at);
        $this->assertSame(1, LedgerTransaction::query()->where('type', 'btc_mobile_money_payout')->count());
        $this->assertSame(1, LedgerTransaction::query()->where('type', 'btc_mobile_money_refund')->count());
        $this->assertSame(4, LedgerEntry::query()->count());
        $this->assertSame(0, app(BitcoinUserBalanceService::class)->getPostedBalanceForAccount($userAccount));
    }

    public function test_provider_reference_conflict_is_rejected_without_changing_payout(): void
    {
        [$payout] = $this->createInternalPayout();
        app(BtcMobileMoneySettlementService::class)->debitForDispatch($payout);
        $payout->forceFill([
            'provider' => 'campay',
            'provider_reference' => 'CAMPAY-EXPECTED-REFERENCE',
        ])->save();

        $event = $this->event($payout, 'SUCCESSFUL', 'CAMPAY-DIFFERENT-REFERENCE');
        $this->registerCamPayEvent($event);

        $response = $this->postJson('/api/webhooks/campay/btc-mobile-money', ['signature' => 'valid']);
        $response->assertStatus(409)->assertJsonPath('ok', false);

        $fresh = $payout->fresh();
        $this->assertSame(BtcMobileMoneyPayout::STATUS_PROCESSING, $fresh->status);
        $this->assertSame('CAMPAY-EXPECTED-REFERENCE', $fresh->provider_reference);
        $this->assertNull($fresh->settled_at);
        $this->assertSame(1, LedgerTransaction::query()->where('type', 'btc_mobile_money_payout')->count());
        $this->assertSame(0, LedgerTransaction::query()->where('type', 'btc_mobile_money_refund')->count());
    }

    public function test_failure_callback_after_success_cannot_reverse_settled_payout(): void
    {
        [$payout] = $this->createInternalPayout();
        $settlement = app(BtcMobileMoneySettlementService::class);
        $settlement->debitForDispatch($payout);
        $payout->forceFill(['provider' => 'campay'])->save();

        $this->registerCamPayEvent($this->event($payout, 'SUCCESSFUL', 'CAMPAY-LIFECYCLE-ORDERED-1'));
        $this->postJson('/api/webhooks/campay/btc-mobile-money', ['signature' => 'valid'])
            ->assertOk()->assertJsonPath('processed', true);

        $this->registerCamPayEvent($this->event($payout, 'FAILED', 'CAMPAY-LIFECYCLE-ORDERED-1'));
        $this->postJson('/api/webhooks/campay/btc-mobile-money', ['signature' => 'valid'])
            ->assertOk()->assertJsonPath('processed', false);

        $fresh = $payout->fresh();
        $this->assertSame(BtcMobileMoneyPayout::STATUS_SETTLED, $fresh->status);
        $this->assertSame('SUCCESSFUL', $fresh->provider_status);
        $this->assertSame(1, LedgerTransaction::query()->where('type', 'btc_mobile_money_payout')->count());
        $this->assertSame(0, LedgerTransaction::query()->where('type', 'btc_mobile_money_refund')->count());
    }

    private function registerCamPayEvent(array $event): void
    {
        $provider = Mockery::mock(FiatPayoutProvider::class . ', ' . FiatPayoutWebhookProvider::class);
        $provider->shouldReceive('identifier')->andReturn('campay');
        $provider->shouldReceive('verifyWebhook')->andReturn(true);
        $provider->shouldReceive('normalizeWebhook')->andReturn($event);
        $provider->shouldReceive('countries')->andReturn(['CM']);
        $provider->shouldReceive('currencies')->andReturn(['XAF']);
        $provider->shouldReceive('operators')->andReturn(['MTN', 'ORANGE']);

        $registry = new FiatPayoutProviderRegistry();
        $registry->register($provider);
        $this->app->instance(FiatPayoutProviderRegistry::class, $registry);
    }

    private function event(BtcMobileMoneyPayout $payout, string $status, string $providerReference): array
    {
        return [
            'provider' => 'campay',
            'reference' => $providerReference,
            'external_reference' => $payout->reference,
            'status' => $status,
            'currency' => 'XAF',
            'operator' => $payout->operator,
            'to' => $payout->recipient_phone,
            'amount' => (string) $payout->payout_xaf,
        ];
    }

    private function createInternalPayout(): array
    {
        $user = User::factory()->create();
        $wallet = Wallet::query()->create([
            'user_id' => $user->getKey(), 'asset' => 'BTC', 'network' => 'main', 'status' => 'active',
        ]);
        $userAccount = LedgerAccount::query()->create([
            'code' => 'BTC:USER:' . $user->getKey() . ':main', 'user_id' => $user->getKey(),
            'wallet_id' => $wallet->id, 'name' => 'User BTC Liability', 'account_type' => 'liability',
            'asset' => 'BTC', 'network' => 'main', 'status' => 'active',
        ]);
        LedgerAccount::query()->create([
            'code' => 'BTC:CUSTODY:main', 'name' => 'Bitcoin Custody Asset', 'account_type' => 'asset',
            'asset' => 'BTC', 'network' => 'main', 'status' => 'active',
        ]);

        $payout = BtcMobileMoneyPayout::query()->create([
            'user_id' => $user->getKey(), 'wallet_id' => $wallet->id,
            'reference' => 'AFM-WEBHOOK-' . strtoupper(fake()->unique()->lexify('????????')),
            'idempotency_key' => (string) fake()->uuid(), 'network' => 'main', 'wallet_source' => 'onchain',
            'funding_source' => 'internal', 'operator' => 'MTN', 'recipient_phone' => '237670000000',
            'input_mode' => 'BTC', 'amount_sats' => 100_000, 'btc_usd_cents' => 100_000_000,
            'usd_xaf_milli' => 600_000, 'xaf_per_btc' => 60_000_000, 'gross_xaf' => 60_000,
            'provider_fee_xaf' => 600, 'platform_fee_xaf' => 0, 'payout_xaf' => 59_400,
            'btc_price_source' => 'test', 'fx_rate_source' => 'test', 'quote_expires_at' => now()->addMinutes(5),
            'status' => BtcMobileMoneyPayout::STATUS_PROCESSING, 'authorized_at' => now(),
            'reserved_at' => now(), 'funding_status' => 'not_required',
        ]);

        return [$payout, $userAccount];
    }
}
