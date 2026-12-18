<?php

namespace Tests\Feature\Providers;

use App\Models\BtcMobileMoneyPayout;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerTransaction;
use App\Models\PayoutTransaction;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Bitcoin\BitcoinUserBalanceService;
use App\Middleware\Payments\Payouts\BtcMobileMoneySettlementService;
use App\Middleware\Contracts\Providers\PayoutProvider;
use App\Middleware\Contracts\Providers\PayoutWebhookHandler;
use App\Middleware\Providers\Registry\PayoutProviderRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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
        $this->assignProviderReference($payout, 'CAMPAY-LIFECYCLE-SUCCESS-1');

        $this->registerCamPayEvent($this->event($payout, 'SUCCESSFUL', 'CAMPAY-LIFECYCLE-SUCCESS-1'));

        $first = $this->postJson('/api/webhooks/campay/btc-mobile-money', ['signature' => 'valid']);
        $first->assertOk()->assertJsonPath('ok', true)->assertJsonPath('processed', true);

        $second = $this->postJson('/api/webhooks/campay/btc-mobile-money', ['signature' => 'valid']);
        $second->assertOk()->assertJsonPath('ok', true)->assertJsonPath('processed', false);

        $this->assertSame(BtcMobileMoneyPayout::STATUS_SETTLED, $payout->fresh()->status);
        $canonical = PayoutTransaction::query()->where('reference', $payout->reference)->firstOrFail();
        $this->assertSame(PayoutTransaction::STATUS_SETTLED, $canonical->status);
        $this->assertNotNull($canonical->settled_at);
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
        $this->assignProviderReference($payout, 'CAMPAY-LIFECYCLE-FAILED-1');

        $this->registerCamPayEvent($this->event($payout, 'FAILED', 'CAMPAY-LIFECYCLE-FAILED-1'));

        $first = $this->postJson('/api/webhooks/campay/btc-mobile-money', ['signature' => 'valid']);
        $first->assertOk()->assertJsonPath('ok', true)->assertJsonPath('processed', true);

        $second = $this->postJson('/api/webhooks/campay/btc-mobile-money', ['signature' => 'valid']);
        $second->assertOk()->assertJsonPath('ok', true)->assertJsonPath('processed', false);

        $fresh = $payout->fresh();
        $this->assertSame(BtcMobileMoneyPayout::STATUS_FAILED, $fresh->status);
        $canonical = PayoutTransaction::query()->where('reference', $payout->reference)->firstOrFail();
        $this->assertSame(PayoutTransaction::STATUS_FAILED, $canonical->status);
        $this->assertNotNull($canonical->refunded_at);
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

    public function test_canonical_webhook_settlement_is_not_blocked_by_legacy_projection_mismatch(): void
    {
        [$payout] = $this->createInternalPayout();
        app(BtcMobileMoneySettlementService::class)->debitForDispatch($payout);
        $this->assignProviderReference($payout, 'CAMPAY-CANONICAL-MISMATCH-1');
        // Simulate out-of-band database corruption while respecting the model's
        // application-level immutability guard.
        DB::table('btc_mobile_money_payouts')
            ->where('id', $payout->id)
            ->update(['recipient_phone' => '237699999999']);

        $this->registerCamPayEvent($this->event($payout, 'SUCCESSFUL', 'CAMPAY-CANONICAL-MISMATCH-1'));
        $this->postJson('/api/webhooks/campay/btc-mobile-money', ['signature' => 'valid'])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('processed', true);

        $this->assertSame(BtcMobileMoneyPayout::STATUS_SETTLED, $payout->fresh()->status);
        $this->assertNotNull($payout->fresh()->settled_at);
        $this->assertSame(0, LedgerTransaction::query()->where('type', 'btc_mobile_money_refund')->count());
        $canonical = PayoutTransaction::query()->where('reference', $payout->reference)->firstOrFail();
        $this->assertSame(PayoutTransaction::STATUS_SETTLED, $canonical->status);
        $this->assertSame('CAMPAY-CANONICAL-MISMATCH-1', $canonical->provider_reference);
    }

    public function test_failure_callback_after_success_cannot_reverse_settled_payout(): void
    {
        [$payout] = $this->createInternalPayout();
        $settlement = app(BtcMobileMoneySettlementService::class);
        $settlement->debitForDispatch($payout);
        $this->assignProviderReference($payout, 'CAMPAY-LIFECYCLE-ORDERED-1');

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

    public function test_callback_status_must_match_independently_queried_provider_status(): void
    {
        [$payout] = $this->createInternalPayout();
        app(BtcMobileMoneySettlementService::class)->debitForDispatch($payout);
        $providerReference = 'CAMPAY-AUTHORITATIVE-STATUS-1';
        $this->assignProviderReference($payout, $providerReference);

        $callback = $this->event($payout, 'FAILED', $providerReference);
        $providerStatus = $this->event($payout, 'SUCCESSFUL', $providerReference);
        $this->registerCamPayEvent($callback, $providerStatus);

        $this->postJson('/api/webhooks/campay/btc-mobile-money', ['signature' => 'valid'])
            ->assertStatus(409)
            ->assertJsonPath('ok', false);

        $canonical = PayoutTransaction::query()->where('reference', $payout->reference)->firstOrFail();
        $this->assertSame(PayoutTransaction::STATUS_PROCESSING, $canonical->status);
        $this->assertSame(0, LedgerTransaction::query()->where('type', 'btc_mobile_money_refund')->count());
        $this->assertSame(1, LedgerTransaction::query()->where('type', 'btc_mobile_money_payout')->count());
    }

    public function test_callback_amount_must_match_independently_queried_provider_amount(): void
    {
        [$payout] = $this->createInternalPayout();
        app(BtcMobileMoneySettlementService::class)->debitForDispatch($payout);
        $providerReference = 'CAMPAY-AUTHORITATIVE-AMOUNT-1';
        $this->assignProviderReference($payout, $providerReference);

        $callback = $this->event($payout, 'SUCCESSFUL', $providerReference);
        $callback['amount'] = '1';
        $providerStatus = $this->event($payout, 'SUCCESSFUL', $providerReference);
        $this->registerCamPayEvent($callback, $providerStatus);

        $this->postJson('/api/webhooks/campay/btc-mobile-money', ['signature' => 'valid'])
            ->assertStatus(409)
            ->assertJsonPath('ok', false);

        $canonical = PayoutTransaction::query()->where('reference', $payout->reference)->firstOrFail();
        $this->assertSame(PayoutTransaction::STATUS_PROCESSING, $canonical->status);
        $this->assertSame(0, LedgerTransaction::query()->where('type', 'btc_mobile_money_refund')->count());
        $this->assertSame(1, LedgerTransaction::query()->where('type', 'btc_mobile_money_payout')->count());
    }

    public function test_provider_status_lookup_failure_does_not_advance_payout(): void
    {
        [$payout] = $this->createInternalPayout();
        app(BtcMobileMoneySettlementService::class)->debitForDispatch($payout);
        $providerReference = 'CAMPAY-STATUS-UNAVAILABLE-1';
        $this->assignProviderReference($payout, $providerReference);
        $this->registerCamPayEvent(
            $this->event($payout, 'SUCCESSFUL', $providerReference),
            null,
            true
        );

        $this->postJson('/api/webhooks/campay/btc-mobile-money', ['signature' => 'valid'])
            ->assertStatus(503)
            ->assertJsonPath('ok', false);

        $canonical = PayoutTransaction::query()->where('reference', $payout->reference)->firstOrFail();
        $this->assertSame(PayoutTransaction::STATUS_PROCESSING, $canonical->status);
        $this->assertNull($canonical->settled_at);
        $this->assertSame(0, LedgerTransaction::query()->where('type', 'btc_mobile_money_refund')->count());
    }

    public function test_callback_cannot_attach_an_unconfirmed_provider_reference(): void
    {
        [$payout] = $this->createInternalPayout();
        app(BtcMobileMoneySettlementService::class)->debitForDispatch($payout);
        $payout->forceFill(['provider' => 'campay'])->save();

        $providerReference = 'CAMPAY-UNCONFIRMED-REFERENCE';
        $this->registerCamPayEvent($this->event($payout, 'SUCCESSFUL', $providerReference));

        $this->postJson('/api/webhooks/campay/btc-mobile-money', ['signature' => 'valid'])
            ->assertStatus(409)
            ->assertJsonPath('ok', false);

        $canonical = PayoutTransaction::query()->where('reference', $payout->reference)->firstOrFail();
        $this->assertNull($canonical->provider_reference);
        $this->assertSame(PayoutTransaction::STATUS_PROCESSING, $canonical->status);
        $this->assertSame(0, LedgerTransaction::query()->where('type', 'btc_mobile_money_refund')->count());
    }

    private function registerCamPayEvent(array $event, ?array $verifiedStatus = null, bool $statusUnavailable = false): void
    {
        $provider = Mockery::mock(PayoutProvider::class . ', ' . PayoutWebhookHandler::class);
        $provider->shouldReceive('identifier')->andReturn('campay');
        $provider->shouldReceive('verifyWebhook')->andReturn(true);
        $provider->shouldReceive('normalizeWebhook')->andReturn($event);
        if ($statusUnavailable) {
            $provider->shouldReceive('status')->andThrow(new \RuntimeException('Provider status lookup unavailable.'));
        } else {
            $provider->shouldReceive('status')->andReturn($verifiedStatus ?? $event);
        }
        $provider->shouldReceive('countries')->andReturn(['CM']);
        $provider->shouldReceive('currencies')->andReturn(['XAF']);
        $provider->shouldReceive('operators')->andReturn(['MTN', 'ORANGE']);

        app(PayoutProviderRegistry::class)->register($provider, replace: true);
    }

    private function assignProviderReference(BtcMobileMoneyPayout $payout, string $providerReference): void
    {
        $payout->forceFill([
            'provider' => 'campay',
            'provider_reference' => $providerReference,
        ])->save();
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
            'idempotency_key' => (string) fake()->uuid(), 'network' => 'main', 'country_code' => 'CM', 'wallet_source' => 'onchain',
            'funding_source' => 'internal', 'operator' => 'MTN', 'recipient_phone' => '237670000000',
            'input_mode' => 'BTC', 'amount_sats' => 100_000, 'btc_usd_cents' => 100_000_000,
            'usd_xaf_milli' => 600_000, 'xaf_per_btc' => 60_000_000, 'gross_xaf' => 60_000,
            'provider_fee_xaf' => 600, 'platform_fee_xaf' => 0, 'payout_xaf' => 59_400,
            'btc_price_source' => 'test', 'fx_rate_source' => 'test', 'quote_expires_at' => now()->addMinutes(5),
            'status' => BtcMobileMoneyPayout::STATUS_PROCESSING, 'authorized_at' => now(),
            'reserved_at' => now(), 'funding_status' => 'not_required',
        ]);

        PayoutTransaction::query()->create([
            'legacy_btc_mobile_money_payout_id' => $payout->id,
            'user_id' => $payout->user_id,
            'wallet_id' => $payout->wallet_id,
            'reference' => $payout->reference,
            'idempotency_key' => $payout->idempotency_key,
            'network' => $payout->network,
            'country_code' => $payout->country_code,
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
