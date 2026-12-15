<?php

namespace Tests\Feature\Compliance;

use App\Middleware\Compliance\Limits\PayoutLimitReservationService;
use App\Models\BtcMobileMoneyPayout;
use App\Models\PayoutLimitReservation;
use App\Models\PayoutTransaction;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PayoutLimitReservationTest extends TestCase
{
    use RefreshDatabase;

    public function test_reservation_is_created_once_and_consumption_is_idempotent(): void
    {
        [$user, $payout] = $this->makePayout();
        $service = app(PayoutLimitReservationService::class);

        $first = $service->reserve($user, $payout, 'CM', 'XAF', 30000, 35000, 50000, 100000);
        $again = $service->reserve($user, $payout, 'CM', 'XAF', 30000, 35000, 50000, 100000);

        $this->assertSame($first->id, $again->id);
        $this->assertDatabaseCount('payout_limit_reservations', 1);

        $canonical = PayoutTransaction::query()->where('legacy_btc_mobile_money_payout_id', $payout->id)->firstOrFail();
        $this->assertSame($canonical->id, $first->payout_transaction_id);
        $service->consume($canonical);
        $service->consume($canonical);

        $this->assertDatabaseHas('payout_limit_reservations', [
            'payout_transaction_id' => $canonical->id,
            'status' => PayoutLimitReservation::STATUS_CONSUMED,
        ]);
    }

    public function test_reserved_and_consumed_allowance_counts_toward_daily_limit(): void
    {
        [$user, $first] = $this->makePayout();
        [, $second] = $this->makePayout($user);
        $service = app(PayoutLimitReservationService::class);

        $service->reserve($user, $first, 'CM', 'XAF', 30000, 35000, 50000, 100000);

        $this->expectException(ValidationException::class);
        $service->reserve($user, $second, 'CM', 'XAF', 30000, 35000, 50000, 100000);
    }

    public function test_released_allowance_is_no_longer_counted_and_cannot_be_reused_for_same_payout(): void
    {
        [$user, $payout] = $this->makePayout();
        $service = app(PayoutLimitReservationService::class);
        $service->reserve($user, $payout, 'CM', 'XAF', 30000, 35000, 50000, 100000);
        $canonical = PayoutTransaction::query()->where('legacy_btc_mobile_money_payout_id', $payout->id)->firstOrFail();
        $service->release($canonical, 'Confirmed expiry');

        $this->assertDatabaseHas('payout_limit_reservations', [
            'payout_id' => $payout->id,
            'status' => PayoutLimitReservation::STATUS_RELEASED,
        ]);

        $this->expectException(ValidationException::class);
        $service->reserve($user, $payout, 'CM', 'XAF', 30000, 35000, 50000, 100000);
    }

    public function test_canonical_only_payout_can_reserve_unverified_country_allowance(): void
    {
        $user = User::factory()->create();
        $wallet = Wallet::query()->create([
            'user_id' => $user->getKey(), 'asset' => 'BTC', 'network' => 'main', 'status' => 'active',
        ]);
        $payout = PayoutTransaction::query()->create([
            'legacy_btc_mobile_money_payout_id' => null, 'user_id' => $user->getKey(), 'wallet_id' => $wallet->id,
            'reference' => 'AFRIK-CANONICAL-LIMIT-' . strtoupper(fake()->unique()->lexify('??????')),
            'idempotency_key' => (string) fake()->uuid(), 'network' => 'main',
            'country_code' => 'CM', 'currency_code' => 'XAF', 'payout_rail' => 'mobile_money',
            'operator' => 'MTN', 'recipient_reference' => '237670000000',
            'recipient_details' => ['phone' => '237670000000'], 'wallet_source' => 'onchain',
            'funding_source' => 'internal', 'amount_sats' => 100000, 'gross_amount_minor' => 30000,
            'recipient_amount_minor' => 30000, 'status' => PayoutTransaction::STATUS_PENDING_2FA,
        ]);

        $reservation = app(PayoutLimitReservationService::class)->reserve(
            $user, $payout, 'CM', 'XAF', 30000, 50000, 100000, 200000
        );

        $this->assertNull($reservation->payout_id);
        $this->assertSame($payout->id, $reservation->payout_transaction_id);
        $this->assertDatabaseHas('payout_limit_reservations', [
            'payout_id' => null, 'payout_transaction_id' => $payout->id,
            'status' => PayoutLimitReservation::STATUS_RESERVED,
        ]);
    }

    private function makePayout(?User $user = null): array
    {
        $user ??= User::factory()->create();
        // A user has one BTC wallet per network. Reuse it when creating
        // multiple payout fixtures for the same customer.
        $wallet = Wallet::query()->firstOrCreate(
            [
                'user_id' => $user->getKey(),
                'asset' => 'BTC',
                'network' => 'main',
            ],
            ['status' => 'active'],
        );
        $payout = BtcMobileMoneyPayout::query()->create([
            'user_id' => $user->getKey(), 'wallet_id' => $wallet->id,
            'reference' => 'AFM-LIMIT-' . strtoupper(fake()->unique()->lexify('????????')),
            'idempotency_key' => (string) fake()->uuid(), 'network' => 'main',
            'country_code' => 'CM', 'wallet_source' => 'onchain', 'funding_source' => 'external',
            'operator' => 'MTN', 'recipient_phone' => '237670000000', 'input_mode' => 'BTC',
            'amount_sats' => 100000, 'btc_usd_cents' => 100000000, 'usd_xaf_milli' => 600000,
            'xaf_per_btc' => 60000000, 'gross_xaf' => 30000, 'provider_fee_xaf' => 0,
            'platform_fee_xaf' => 0, 'payout_xaf' => 30000, 'btc_price_source' => 'test',
            'fx_rate_source' => 'test', 'quote_expires_at' => now()->addMinutes(5),
            'status' => BtcMobileMoneyPayout::STATUS_PENDING_2FA,
        ]);
        PayoutTransaction::query()->create([
            'legacy_btc_mobile_money_payout_id' => $payout->id,
            'user_id' => $user->getKey(), 'wallet_id' => $wallet->id,
            'reference' => $payout->reference, 'idempotency_key' => $payout->idempotency_key,
            'network' => 'main', 'country_code' => 'CM', 'currency_code' => 'XAF',
            'payout_rail' => 'mobile_money', 'operator' => 'MTN',
            'recipient_reference' => '237670000000', 'recipient_details' => ['phone' => '237670000000'],
            'wallet_source' => 'onchain', 'funding_source' => 'external', 'funding_status' => 'not_required',
            'amount_sats' => 100000, 'gross_amount_minor' => 30000, 'recipient_amount_minor' => 30000,
            'provider_fee_minor' => 0, 'platform_fee_minor' => 0, 'status' => PayoutTransaction::STATUS_PENDING_2FA,
        ]);

        return [$user, $payout];
    }
}
