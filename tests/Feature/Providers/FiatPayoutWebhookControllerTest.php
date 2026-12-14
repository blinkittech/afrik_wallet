<?php

namespace Tests\Feature\Providers;

use App\Models\BtcMobileMoneyPayout;
use App\Models\PayoutTransaction;
use App\Models\User;
use App\Models\Wallet;
use App\Middleware\Contracts\Providers\PayoutProvider;
use App\Middleware\Contracts\Providers\PayoutWebhookHandler;
use App\Middleware\Providers\Registry\PayoutProviderRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class FiatPayoutWebhookControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_invalid_provider_signature_is_rejected_before_event_normalization(): void
    {
        $provider = $this->registerProvider([
            'external_reference' => 'AFR-UNKNOWN',
            'status' => 'SUCCESSFUL',
            'currency' => 'XAF',
            'operator' => 'MTN',
        ], false);
        $provider->shouldNotReceive('normalizeWebhook');

        $this->postJson('/api/webhooks/campay/btc-mobile-money', ['signature' => 'invalid'])
            ->assertUnauthorized()
            ->assertJsonPath('ok', false);
    }

    public function test_unknown_transfer_reference_is_not_processed(): void
    {
        $this->registerProvider([
            'provider' => 'campay',
            'external_reference' => 'AFR-NOT-FOUND',
            'reference' => 'CP-100',
            'status' => 'SUCCESSFUL',
            'currency' => 'XAF',
            'operator' => 'MTN',
        ]);

        $this->postJson('/api/webhooks/campay/btc-mobile-money', ['event' => 'callback'])
            ->assertNotFound()
            ->assertJsonPath('ok', false);
    }

    public function test_legacy_payout_without_canonical_record_is_rejected_fail_closed(): void
    {
        $user = User::factory()->create();
        $wallet = Wallet::query()->create([
            'user_id' => $user->getKey(), 'asset' => 'BTC', 'network' => 'main', 'status' => 'active',
        ]);
        $payout = BtcMobileMoneyPayout::query()->create([
            'user_id' => $user->getKey(), 'wallet_id' => $wallet->id,
            'reference' => 'AFR-LEGACY-WITHOUT-CANONICAL',
            'idempotency_key' => (string) fake()->uuid(), 'network' => 'main', 'wallet_source' => 'onchain',
            'funding_source' => 'internal', 'operator' => 'MTN', 'recipient_phone' => '237670000000',
            'input_mode' => 'BTC', 'amount_sats' => 100_000, 'btc_usd_cents' => 100_000_000,
            'usd_xaf_milli' => 600_000, 'xaf_per_btc' => 60_000_000, 'gross_xaf' => 60_000,
            'provider_fee_xaf' => 600, 'platform_fee_xaf' => 0, 'payout_xaf' => 59_400,
            'btc_price_source' => 'test', 'fx_rate_source' => 'test', 'quote_expires_at' => now()->addMinutes(5),
            'status' => BtcMobileMoneyPayout::STATUS_PROCESSING, 'authorized_at' => now(),
            'reserved_at' => now(), 'funding_status' => 'not_required', 'provider' => 'campay',
        ]);

        $this->registerProvider([
            'provider' => 'campay',
            'external_reference' => $payout->reference,
            'reference' => 'CP-LEGACY-NO-CANONICAL',
            'status' => 'SUCCESSFUL',
            'currency' => 'XAF',
            'operator' => 'MTN',
        ]);

        $this->postJson('/api/webhooks/campay/btc-mobile-money', ['event' => 'callback'])
            ->assertStatus(409)
            ->assertJsonPath('ok', false);

        $this->assertDatabaseMissing('payout_transactions', ['reference' => $payout->reference]);
        $this->assertSame(BtcMobileMoneyPayout::STATUS_PROCESSING, $payout->fresh()->status);
    }

    public function test_callback_provider_identity_must_match_normalized_provider(): void
    {
        $this->registerProvider([
            'provider' => 'another-provider',
            'external_reference' => 'AFR-UNKNOWN',
            'status' => 'SUCCESSFUL',
            'currency' => 'XAF',
            'operator' => 'MTN',
        ]);

        $this->postJson('/api/webhooks/campay/btc-mobile-money', ['event' => 'callback'])
            ->assertStatus(409)
            ->assertJsonPath('ok', false);
    }

    public function test_callback_currency_and_operator_must_be_supported_by_campay(): void
    {
        $this->registerProvider([
            'provider' => 'campay',
            'external_reference' => 'AFR-UNKNOWN',
            'status' => 'SUCCESSFUL',
            'currency' => 'NGN',
            'operator' => 'MTN',
        ]);

        $this->postJson('/api/webhooks/campay/btc-mobile-money', ['event' => 'callback'])
            ->assertUnprocessable()
            ->assertJsonPath('ok', false);
    }

    public function test_callback_status_must_be_in_the_supported_lifecycle_vocabulary(): void
    {
        $this->registerProvider([
            'provider' => 'campay',
            'external_reference' => 'AFR-UNKNOWN',
            'status' => 'REVERSED',
            'currency' => 'XAF',
            'operator' => 'MTN',
        ]);

        $this->postJson('/api/webhooks/campay/btc-mobile-money', ['event' => 'callback'])
            ->assertUnprocessable()
            ->assertJsonPath('ok', false);
    }

    private function registerProvider(array $event, bool $verified = true): Mockery\MockInterface
    {
        $provider = Mockery::mock(PayoutProvider::class . ', ' . PayoutWebhookHandler::class);
        $provider->shouldReceive('identifier')->andReturn('campay');
        $provider->shouldReceive('countries')->andReturn(['CM']);
        $provider->shouldReceive('currencies')->andReturn(['XAF']);
        $provider->shouldReceive('operators')->andReturn(['MTN', 'ORANGE']);
        $provider->shouldReceive('verifyWebhook')->andReturn($verified);
        if ($verified) {
            $provider->shouldReceive('normalizeWebhook')->andReturn($event);
        }

        app(PayoutProviderRegistry::class)->register($provider, replace: true);

        return $provider;
    }
}
