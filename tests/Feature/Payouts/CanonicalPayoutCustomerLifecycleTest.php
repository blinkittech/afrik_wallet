<?php

namespace Tests\Feature\Payouts;

use App\Models\PayoutTransaction;
use App\Models\User;
use App\Models\Wallet;
use App\Middleware\Contracts\Providers\PayoutProvider;
use App\Middleware\Contracts\Providers\PayoutRailCapabilities;
use App\Middleware\Payments\Payouts\PayoutCorridorResolver;
use App\Middleware\Providers\Registry\PayoutProviderRegistry;
use App\Middleware\Pricing\BitcoinUsdMarketPriceService;
use App\Middleware\Pricing\UsdXafRateService;
use Mockery;
use App\Middleware\Payments\Payouts\BtcLocalFiatQuoteService;
use App\Middleware\Payments\Payouts\CanonicalPayoutAuthorizationService;
use App\Services\Security\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CanonicalPayoutCustomerLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_quote_api_creates_a_canonical_quote_and_replays_same_idempotent_request(): void
    {
        config(['services.fiat_payouts.enabled' => true]);
        $user = User::factory()->create();
        $user->forceFill(['email_verified_at' => now(), 'profile_completed_at' => now(), 'two_factor_enabled_at' => now(), 'two_factor_secret' => 'test-secret'])->save();
        $wallet = Wallet::query()->create([
            'user_id' => $user->getKey(), 'asset' => 'BTC',
            'network' => config('bitcoin.network'), 'status' => 'active',
        ]);
        $key = (string) Str::uuid();
        $payload = [
            'country_code' => 'CM', 'currency_code' => 'XAF',
            'payout_rail' => 'mobile_money', 'operator' => 'MTN',
            'recipient_details' => ['phone' => '237670000000'],
            'amount_mode' => 'XAF', 'amount' => '10000',
        ];
        $payout = null;

        $normalized = [
            'country_code' => 'CM', 'currency_code' => 'XAF',
            'payout_rail' => 'mobile_money', 'operator' => 'MTN',
            'recipient_reference' => null,
            'recipient_details' => ['phone' => '237670000000'],
            'amount_mode' => 'XAF', 'amount' => '10000', 'wallet_source' => 'onchain',
        ];
        $hash = hash('sha256', json_encode($normalized, JSON_THROW_ON_ERROR));
        $quotes = $this->mock(BtcLocalFiatQuoteService::class);
        $quotes->shouldReceive('createCanonicalForCorridor')->once()->andReturnUsing(
            function ($calledUser, $country, $currency, $rail, $operator, $recipientReference, $recipientDetails, $mode, $amount, $walletSource, $metadata, $idempotency) use ($user, $wallet, $key, $hash, &$payout) {
                $this->assertTrue($calledUser->is($user));
                $this->assertSame('CM', $country);
                $this->assertSame('XAF', $currency);
                $this->assertSame('mobile_money', $rail);
                $this->assertSame('MTN', $operator);
                $this->assertNull($recipientReference);
                $this->assertSame(['phone' => '237670000000'], $recipientDetails);
                $this->assertSame('XAF', $mode);
                $this->assertSame('10000', $amount);
                $this->assertSame('onchain', $walletSource);
                $this->assertSame($key, $idempotency);
                $payout = PayoutTransaction::query()->create([
                    'legacy_btc_mobile_money_payout_id' => null,
                    'user_id' => $user->getKey(), 'wallet_id' => $wallet->id,
                    'reference' => 'AFRIK-QUOTE-' . Str::upper(Str::random(10)),
                    'idempotency_key' => $key, 'network' => config('bitcoin.network'),
                    'country_code' => 'CM', 'currency_code' => 'XAF', 'payout_rail' => 'mobile_money',
                    'operator' => 'MTN', 'recipient_reference' => '237670000000',
                    'recipient_details' => ['phone' => '237670000000'], 'wallet_source' => 'onchain',
                    'funding_source' => 'internal', 'funding_status' => 'not_required',
                    'amount_sats' => 20000, 'gross_amount_minor' => 10000,
                    'recipient_amount_minor' => 9852, 'provider_fee_minor' => 148,
                    'platform_fee_minor' => 0,
                    'quote_snapshot' => [
                        'btc_usd_cents' => 9000000, 'usd_xaf_milli' => 600000,
                        'provider_fee_bps' => 150, 'provider_fee_basis' => 'recipient_amount_minor',
                        'provider_fee_policy' => 'campay_cameroon_xaf_recipient_add_on_v1',
                    ],
                    'quote_expires_at' => now()->addMinutes(5), 'challenge_expires_at' => now()->addMinutes(5),
                    'status' => PayoutTransaction::STATUS_PENDING_2FA,
                    'metadata' => array_merge($metadata, ['user_api' => ['request_hash' => $hash]]),
                ]);
                return $payout;
            }
        );

        $token = $this->issueToken($user);
        $this->withToken($token)->withHeader('Idempotency-Key', $key)
            ->postJson('/api/payouts/quotes', $payload)
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $payout->id)
            ->assertJsonPath('data.recipient_amount_minor', 9852)
            ->assertJsonPath('data.pricing.btc_usd_rate', '90000.00')
            ->assertJsonPath('data.pricing.usd_xaf_rate', '600.000')
            ->assertJsonPath('data.pricing.btc_debit_usd_minor', 1800)
            ->assertJsonPath('data.pricing.gross_usd_minor', 1667)
            ->assertJsonPath('data.pricing.recipient_usd_minor', 1642)
            ->assertJsonPath('data.pricing.provider_fee_usd_minor', 25)
            ->assertJsonPath('data.pricing.platform_fee_usd_minor', 0)
            ->assertJsonPath('data.provider_fee_rate_bps', 150)
            ->assertJsonPath('data.provider_fee_basis', 'recipient_amount_minor')
            ->assertJsonPath('data.fee_breakdown.recipient_receives_minor', 9852)
            ->assertJsonPath('data.fee_breakdown.provider_charge.amount_minor', 148)
            ->assertJsonPath('data.fee_breakdown.provider_charge.label', 'CamPay payout charge (1.5%)')
            ->assertJsonPath('data.fee_breakdown.provider_charge.added_on_top', true)
            ->assertJsonPath('data.fee_breakdown.gross_paid_minor', 10000);

        // The second request is served from the persisted immutable quote, not repriced.
        $this->withToken($token)->withHeader('Idempotency-Key', $key)
            ->postJson('/api/payouts/quotes', $payload)
            ->assertOk()
            ->assertJsonPath('data.id', $payout->id)
            ->assertJsonPath('data.amount_sats', 20000)
            ->assertJsonPath('data.pricing.btc_debit_usd_minor', 1800)
            // Replay must preserve the original immutable quote. The fixture
            // stores 9,852 XAF as the recipient amount, which is 1,642 USD cents
            // at the captured 600 XAF/USD rate.
            ->assertJsonPath('data.recipient_amount_minor', 9852)
            ->assertJsonPath('data.gross_amount_minor', 10000)
            ->assertJsonPath('data.provider_fee_minor', 148)
            ->assertJsonPath('data.pricing.recipient_usd_minor', 1642);

        $this->assertSame(1, PayoutTransaction::query()->where('idempotency_key', $key)->count());
        $this->assertSame(9852, (int) $payout->fresh()->recipient_amount_minor);
        $this->assertSame(20000, (int) $payout->fresh()->amount_sats);
    }

    public function test_customer_quote_api_requires_a_uuid_idempotency_key(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['email_verified_at' => now(), 'profile_completed_at' => now(), 'two_factor_enabled_at' => now(), 'two_factor_secret' => 'test-secret'])->save();
        $this->withToken($this->issueToken($user))
            ->postJson('/api/payouts/quotes', [
                'country_code' => 'CM', 'currency_code' => 'XAF',
                'payout_rail' => 'mobile_money', 'operator' => 'MTN',
                'recipient_details' => ['phone' => '237670000000'],
                'amount_mode' => 'XAF', 'amount' => '10000',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['idempotency_key']);
    }

    public function test_customer_quote_api_rejects_reusing_an_idempotency_key_with_a_different_payload(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['email_verified_at' => now(), 'profile_completed_at' => now(), 'two_factor_enabled_at' => now(), 'two_factor_secret' => 'test-secret'])->save();
        $wallet = Wallet::query()->create([
            'user_id' => $user->getKey(), 'asset' => 'BTC',
            'network' => config('bitcoin.network'), 'status' => 'active',
        ]);
        $key = (string) Str::uuid();
        $payout = PayoutTransaction::query()->create([
            'legacy_btc_mobile_money_payout_id' => null, 'user_id' => $user->getKey(),
            'wallet_id' => $wallet->id, 'reference' => 'AFRIK-IDEMP-' . Str::upper(Str::random(8)),
            'idempotency_key' => $key, 'network' => config('bitcoin.network'),
            'country_code' => 'CM', 'currency_code' => 'XAF', 'payout_rail' => 'mobile_money',
            'operator' => 'MTN', 'recipient_reference' => '237670000000',
            'recipient_details' => ['phone' => '237670000000'], 'wallet_source' => 'onchain',
            'funding_source' => 'internal', 'amount_sats' => 20000, 'gross_amount_minor' => 10000,
            'recipient_amount_minor' => 9900, 'provider_fee_minor' => 100, 'platform_fee_minor' => 0,
            'status' => PayoutTransaction::STATUS_PENDING_2FA,
            'metadata' => ['user_api' => ['request_hash' => hash('sha256', 'different-request')]],
        ]);
        $this->withToken($this->issueToken($user))->withHeader('Idempotency-Key', $key)
            ->postJson('/api/payouts/quotes', [
                'country_code' => 'CM', 'currency_code' => 'XAF', 'payout_rail' => 'mobile_money',
                'operator' => 'MTN', 'recipient_reference' => '237670000000',
                'amount_mode' => 'XAF', 'amount' => '10000',
            ])->assertStatus(409)->assertJsonPath('error.code', 'idempotency_payload_mismatch');

        $this->assertSame(1, PayoutTransaction::query()->where('idempotency_key', $key)->count());
        $this->assertNotNull($payout->fresh());
    }

    public function test_canonical_quote_uses_the_runtime_configured_quote_ttl(): void
    {
        config([
            'services.fiat_payouts.enabled' => true,
            'services.btc_mobile_money.quote_ttl_seconds' => 720,
        ]);

        $user = User::factory()->create();
        $wallet = Wallet::query()->create([
            'user_id' => $user->getKey(),
            'asset' => 'BTC',
            'network' => config('bitcoin.network'),
            'status' => 'active',
        ]);

        $market = Mockery::mock(BitcoinUsdMarketPriceService::class);
        $market->shouldReceive('getBtcUsd')->once()->andReturn([
            'rate' => 100000.00,
            'retrieved_at' => now()->toIso8601String(),
            'is_stale' => false,
        ]);
        $fx = Mockery::mock(UsdXafRateService::class);
        $fx->shouldReceive('getRate')->once()->andReturn([
            'rate' => '600.000',
            'source' => 'test-rate-source',
            'retrieved_at' => now()->toIso8601String(),
        ]);

        config(['services.fiat_payouts.enabled' => true]);

        // Exercise the real, final corridor resolver. Only its provider
        // catalogue is isolated, and the fake provider explicitly declares
        // the mobile_money rail capability required for routing.
        $provider = Mockery::mock(PayoutProvider::class, PayoutRailCapabilities::class);
        $provider->shouldReceive('identifier')->andReturn('campay');
        $provider->shouldReceive('rails')->andReturn(['mobile_money']);

        $registry = Mockery::mock(PayoutProviderRegistry::class);
        $registry->shouldReceive('supporting')
            ->once()
            ->with('CM', 'XAF', 'MTN')
            ->andReturn([$provider]);

        $resolver = new PayoutCorridorResolver($registry);
        $this->app->instance(PayoutCorridorResolver::class, $resolver);

        $startedAt = now();
        $payout = (new BtcLocalFiatQuoteService($market, $fx))->createCanonical(
            $user,
            'MTN',
            '237670000000',
            'BTC',
            '0.00100000',
            'onchain',
            'internal',
            [],
            (string) Str::uuid(),
        );

        $this->assertSame($wallet->id, (int) $payout->wallet_id);
        $this->assertEqualsWithDelta(720, $startedAt->diffInSeconds($payout->quote_expires_at), 2);
        $this->assertEqualsWithDelta(720, $startedAt->diffInSeconds($payout->challenge_expires_at), 2);
    }

    public function test_expired_canonical_quote_cannot_be_authorized(): void
    {
        $user = $this->userWithTwoFactor();
        $payout = $this->canonicalPayout($user, [
            'quote_expires_at' => now()->subSecond(),
            'challenge_expires_at' => now()->addMinutes(5),
        ]);

        try {
            app(CanonicalPayoutAuthorizationService::class)->authorize($user, (int) $payout->id, '123456');
            $this->fail('An expired quote must not be authorized.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('expired', strtolower($exception->getMessage()));
        }

        $this->assertSame(PayoutTransaction::STATUS_EXPIRED, $payout->fresh()->status);
        $this->assertNull($payout->fresh()->ledger_posted_at);
    }

    public function test_canonical_authorization_rejects_a_previously_consumed_totp_time_step(): void
    {
        $user = $this->userWithTwoFactor(['two_factor_last_used_at_step' => 123456]);
        $payout = $this->canonicalPayout($user);
        $twoFactor = $this->mock(TwoFactorService::class);
        $twoFactor->shouldReceive('verifyCodeAndGetTimeStep')->once()->andReturn(123456);

        try {
            app(CanonicalPayoutAuthorizationService::class)->authorize($user, (int) $payout->id, '123456');
            $this->fail('A previously consumed TOTP step must not be replayed.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('already been used', strtolower($exception->getMessage()));
        }

        $this->assertSame(PayoutTransaction::STATUS_PENDING_2FA, $payout->fresh()->status);
        $this->assertNull($payout->fresh()->ledger_posted_at);
    }

    private function userWithTwoFactor(array $overrides = []): User
    {
        $user = User::factory()->create();
        $user->forceFill(array_merge([
            'two_factor_enabled_at' => now(), 'two_factor_secret' => 'test-secret',
        ], $overrides))->save();
        return $user;
    }

    private function canonicalPayout(User $user, array $overrides = []): PayoutTransaction
    {
        $wallet = Wallet::query()->create([
            'user_id' => $user->getKey(), 'asset' => 'BTC',
            'network' => config('bitcoin.network'), 'status' => 'active',
        ]);
        return PayoutTransaction::query()->create(array_merge([
            'legacy_btc_mobile_money_payout_id' => null, 'user_id' => $user->getKey(),
            'wallet_id' => $wallet->id, 'reference' => 'AFRIK-AUTH-' . Str::upper(Str::random(8)),
            'idempotency_key' => (string) Str::uuid(), 'network' => config('bitcoin.network'),
            'country_code' => 'CM', 'currency_code' => 'XAF', 'payout_rail' => 'mobile_money',
            'operator' => 'MTN', 'recipient_reference' => '237670000000',
            'recipient_details' => ['phone' => '237670000000'], 'wallet_source' => 'onchain',
            'funding_source' => 'internal', 'funding_status' => 'not_required',
            'amount_sats' => 20000, 'gross_amount_minor' => 10000,
            'recipient_amount_minor' => 9900, 'provider_fee_minor' => 100,
            'platform_fee_minor' => 0, 'quote_snapshot' => ['fixture' => true],
            'quote_expires_at' => now()->addMinutes(5), 'challenge_expires_at' => now()->addMinutes(5),
            'status' => PayoutTransaction::STATUS_PENDING_2FA, 'challenge_attempts' => 0,
        ], $overrides));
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
}
