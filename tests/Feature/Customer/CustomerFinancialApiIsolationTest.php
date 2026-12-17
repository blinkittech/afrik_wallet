<?php

namespace Tests\Feature\Customer;

use App\Models\BitcoinPayout;
use App\Models\BtcMobileMoneyPayout;
use App\Models\LightningPayment;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class CustomerFinancialApiIsolationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['bitcoin.payouts.enabled' => true, 'bitcoin.network' => 'testnet4']);
    }

    public function test_customer_cannot_read_another_users_bitcoin_withdrawal(): void
    {
        $owner = $this->customer();
        $other = $this->customer();
        $payout = $this->bitcoinPayout($owner);

        $this->withToken($this->token($other))
            ->getJson('/api/bitcoin/payouts/'.$payout->getKey())
            ->assertNotFound();
    }

    public function test_customer_cannot_read_another_users_lightning_payment(): void
    {
        $owner = $this->customer();
        $other = $this->customer();
        $payment = $this->lightningPayment($owner);

        $this->withToken($this->token($other))
            ->getJson('/api/lightning/payments/'.$payment->getKey())
            ->assertNotFound();
    }

    public function test_customer_cannot_read_another_users_mobile_money_payout(): void
    {
        $owner = $this->customer();
        $other = $this->customer();
        $payout = $this->mobileMoneyPayout($owner);

        $this->withToken($this->token($other))
            ->getJson('/api/mobile-money/payouts/'.$payout->getKey())
            ->assertNotFound();
    }

    public function test_bitcoin_withdrawal_history_contains_only_the_authenticated_users_records(): void
    {
        $owner = $this->customer();
        $other = $this->customer();
        $owned = $this->bitcoinPayout($owner);
        $this->bitcoinPayout($other);

        $response = $this->withToken($this->token($owner))->getJson('/api/bitcoin/payouts');

        $response->assertOk()
            ->assertJsonPath('data.data.0.id', $owned->getKey());
        $this->assertCount(1, $response->json('data.data'));
    }

    public function test_lightning_payment_history_contains_only_the_authenticated_users_records(): void
    {
        $owner = $this->customer();
        $other = $this->customer();
        $owned = $this->lightningPayment($owner);
        $this->lightningPayment($other);

        $response = $this->withToken($this->token($owner))->getJson('/api/lightning/payments');

        $response->assertOk()
            ->assertJsonPath('data.data.0.id', $owned->getKey());
        $this->assertCount(1, $response->json('data.data'));
    }

    public function test_mobile_money_history_contains_only_the_authenticated_users_records(): void
    {
        $owner = $this->customer();
        $other = $this->customer();
        $owned = $this->mobileMoneyPayout($owner);
        $this->mobileMoneyPayout($other);

        $response = $this->withToken($this->token($owner))->getJson('/api/mobile-money/payouts');

        $response->assertOk()
            ->assertJsonPath('data.data.0.id', $owned->getKey())
            ->assertJsonMissingPath('data.data.0.provider_reference')
            ->assertJsonMissingPath('data.data.0.provider_status')
            ->assertJsonMissingPath('data.data.0.provider_response');
        $this->assertCount(1, $response->json('data.data'));
    }

    public function test_bitcoin_withdrawal_creation_requires_an_idempotency_key(): void
    {
        $owner = $this->customer();

        $this->withToken($this->token($owner))
            ->postJson('/api/bitcoin/payouts', [
                'recipient_address' => 'tb1qexamplecustomerwithdrawaladdress0000000000',
                'amount_btc' => '0.00125000',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['idempotency_key']);

        $this->assertSame(0, BitcoinPayout::query()->count());
    }

    public function test_bitcoin_withdrawal_creation_rejects_short_or_malformed_idempotency_keys(): void
    {
        $owner = $this->customer();

        foreach (['short', 'invalid key with spaces'] as $key) {
            $this->withToken($this->token($owner))
                ->withHeader('Idempotency-Key', $key)
                ->postJson('/api/bitcoin/payouts', [
                    'recipient_address' => 'tb1qexamplecustomerwithdrawaladdress0000000000',
                    'amount_btc' => '0.00125000',
                ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['idempotency_key']);
        }

        $this->assertSame(0, BitcoinPayout::query()->count());
    }

    public function test_bitcoin_withdrawal_idempotency_replays_the_existing_request_for_the_owner(): void
    {
        $owner = $this->customer();
        $payout = $this->bitcoinPayout($owner, [
            'idempotency_key' => 'customer-btc-withdrawal-001',
            'recipient_address' => 'tb1qexamplecustomerwithdrawaladdress0000000000',
            'amount_sats' => 125000,
            'fee_sats' => 500,
            'total_debit_sats' => 125500,
        ]);

        $this->withToken($this->token($owner))
            ->postJson('/api/bitcoin/payouts', [
                'recipient_address' => $payout->recipient_address,
                'amount_btc' => '0.00125000',
            ], ['Idempotency-Key' => 'customer-btc-withdrawal-001'])
            ->assertOk()
            ->assertJsonPath('data.id', $payout->getKey());

        $this->assertSame(1, BitcoinPayout::query()->where('idempotency_key', 'customer-btc-withdrawal-001')->count());
    }

    public function test_bitcoin_withdrawal_idempotency_rejects_a_different_payload(): void
    {
        $owner = $this->customer();
        $payout = $this->bitcoinPayout($owner, [
            'idempotency_key' => 'customer-btc-withdrawal-002',
            'recipient_address' => 'tb1qexamplecustomerwithdrawaladdress0000000000',
            'amount_sats' => 125000,
            'fee_sats' => 500,
            'total_debit_sats' => 125500,
        ]);

        $this->withToken($this->token($owner))
            ->postJson('/api/bitcoin/payouts', [
                'recipient_address' => $payout->recipient_address,
                'amount_btc' => '0.00250000',
            ], ['Idempotency-Key' => 'customer-btc-withdrawal-002'])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'idempotency_payload_mismatch');

        $this->assertSame(1, BitcoinPayout::query()->where('idempotency_key', 'customer-btc-withdrawal-002')->count());
    }

    public function test_bitcoin_withdrawal_idempotency_key_cannot_be_replayed_by_another_customer(): void
    {
        $owner = $this->customer();
        $other = $this->customer();
        $payout = $this->bitcoinPayout($owner, [
            'idempotency_key' => 'customer-btc-withdrawal-003',
            'recipient_address' => 'tb1qexamplecustomerwithdrawaladdress0000000000',
            'amount_sats' => 125000,
            'fee_sats' => 500,
            'total_debit_sats' => 125500,
        ]);

        $this->withToken($this->token($other))
            ->postJson('/api/bitcoin/payouts', [
                'recipient_address' => $payout->recipient_address,
                'amount_btc' => '0.00125000',
            ], ['Idempotency-Key' => 'customer-btc-withdrawal-003'])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'idempotency_conflict');

        $this->assertSame(1, BitcoinPayout::query()->where('idempotency_key', 'customer-btc-withdrawal-003')->count());
    }

    public function test_customer_financial_endpoints_require_a_user_api_token(): void
    {
        $this->getJson('/api/bitcoin/payouts')->assertUnauthorized();
        $this->getJson('/api/lightning/payments')->assertUnauthorized();
        $this->getJson('/api/mobile-money/payouts')->assertUnauthorized();
    }

    public function test_active_reservations_are_counted_across_all_three_customer_payment_rails(): void
    {
        $user = $this->customer();
        $wallet = $this->wallet($user, 'mainnet');

        $bitcoin = $this->bitcoinPayout($user, [
            'network' => 'mainnet',
            'wallet_id' => $wallet->getKey(),
            'status' => BitcoinPayout::STATUS_AUTHORIZED,
            'reserved_at' => now(),
            'total_debit_sats' => 2000,
        ]);
        $lightning = $this->lightningPayment($user);
        $lightning->forceFill([
            'network' => 'mainnet',
            'status' => LightningPayment::STATUS_UNKNOWN,
            'reserved_at' => now(),
            'total_debit_sats' => 3000,
        ])->save();
        $mobileMoney = $this->mobileMoneyPayout($user, [
            'wallet_id' => $wallet->getKey(),
            'network' => 'mainnet',
            'status' => BtcMobileMoneyPayout::STATUS_PROCESSING,
            'reserved_at' => now(),
            'amount_sats' => 4000,
        ]);

        $reserved = (int) BitcoinPayout::query()->where('user_id', $user->getKey())->where('network', 'mainnet')->reservingBalance()->sum('total_debit_sats')
            + (int) LightningPayment::query()->where('user_id', $user->getKey())->where('network', 'mainnet')->reservingBalance()->sum('total_debit_sats')
            + (int) BtcMobileMoneyPayout::query()->where('user_id', $user->getKey())->where('network', 'mainnet')->reservingBalance()->sum('amount_sats');

        $this->assertSame(9000, $reserved);

        $lightning->forceFill(['reservation_released_at' => now()])->save();
        $mobileMoney->forceFill(['ledger_posted_at' => now()])->save();

        $remaining = (int) BitcoinPayout::query()->where('user_id', $user->getKey())->where('network', 'mainnet')->reservingBalance()->sum('total_debit_sats')
            + (int) LightningPayment::query()->where('user_id', $user->getKey())->where('network', 'mainnet')->reservingBalance()->sum('total_debit_sats')
            + (int) BtcMobileMoneyPayout::query()->where('user_id', $user->getKey())->where('network', 'mainnet')->reservingBalance()->sum('amount_sats');

        $this->assertSame(2000, $remaining);
    }


    public function test_customer_can_cancel_a_bitcoin_withdrawal_before_authorization(): void
    {
        $owner = $this->customer();
        $payout = $this->bitcoinPayout($owner);

        $this->withToken($this->token($owner))
            ->postJson('/api/bitcoin/payouts/'.$payout->getKey().'/cancel')
            ->assertOk()
            ->assertJsonPath('data.status', BitcoinPayout::STATUS_CANCELLED);

        $this->assertSame(BitcoinPayout::STATUS_CANCELLED, $payout->fresh()->status);
    }

    public function test_customer_cannot_cancel_a_bitcoin_withdrawal_after_authorization(): void
    {
        $owner = $this->customer();
        $payout = $this->bitcoinPayout($owner, [
            'status' => BitcoinPayout::STATUS_AUTHORIZED,
            'authorized_at' => now(),
            'reserved_at' => now(),
        ]);

        $this->withToken($this->token($owner))
            ->postJson('/api/bitcoin/payouts/'.$payout->getKey().'/cancel')
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'payout_not_cancellable');

        $this->assertSame(BitcoinPayout::STATUS_AUTHORIZED, $payout->fresh()->status);
    }

    public function test_customer_cannot_cancel_another_users_bitcoin_withdrawal(): void
    {
        $owner = $this->customer();
        $other = $this->customer();
        $payout = $this->bitcoinPayout($owner);

        $this->withToken($this->token($other))
            ->postJson('/api/bitcoin/payouts/'.$payout->getKey().'/cancel')
            ->assertNotFound();

        $this->assertSame(BitcoinPayout::STATUS_PENDING_2FA, $payout->fresh()->status);
    }

    public function test_bitcoin_withdrawal_cannot_be_cancelled_twice(): void
    {
        $owner = $this->customer();
        $payout = $this->bitcoinPayout($owner);
        $token = $this->token($owner);

        $this->withToken($token)
            ->postJson('/api/bitcoin/payouts/'.$payout->getKey().'/cancel')
            ->assertOk();

        $this->withToken($token)
            ->postJson('/api/bitcoin/payouts/'.$payout->getKey().'/cancel')
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'payout_not_cancellable');

        $this->assertSame(BitcoinPayout::STATUS_CANCELLED, $payout->fresh()->status);
    }

    private function customer(): User
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(),
            'two_factor_secret' => 'TESTTWOFACTORSECRET',
        ]);
        $user->profile()->create([
            'phone_e164' => '+237'.fake()->unique()->numerify('6########'),
            'country_code' => 'CM',
            'city' => 'Douala',
            'address_line_1' => 'Customer Test Road',
        ]);

        return $user;
    }

    private function token(User $user): string
    {
        $token = Str::random(80);
        $user->forceFill([
            'api_token_hash' => hash('sha256', $token),
            'api_token_expires_at' => now()->addDay(),
        ])->save();

        return $token;
    }

    private function wallet(User $user, string $network = 'testnet4'): Wallet
    {
        return Wallet::query()->firstOrCreate([
            'user_id' => $user->getKey(),
            'asset' => 'BTC',
            'network' => $network,
        ], ['status' => 'active']);
    }

    private function bitcoinPayout(User $user, array $overrides = []): BitcoinPayout
    {
        $wallet = $this->wallet($user);
        static $sequence = 0;
        $sequence++;

        return BitcoinPayout::query()->create(array_merge([
            'user_id' => $user->getKey(),
            'wallet_id' => $wallet->getKey(),
            'reference' => 'BTC-CUSTOMER-'.str_pad((string) $sequence, 5, '0', STR_PAD_LEFT),
            'idempotency_key' => 'customer-btc-key-'.$sequence,
            'network' => 'testnet4',
            'recipient_address' => 'tb1qexamplecustomerwithdrawaladdress0000000000',
            'amount_sats' => 100000,
            'fee_sats' => 500,
            'total_debit_sats' => 100500,
            'fee_rate_sat_vbyte' => 2,
            'estimated_vbytes' => 250,
            'status' => BitcoinPayout::STATUS_PENDING_2FA,
            'challenge_expires_at' => now()->addMinutes(5),
            'metadata' => ['test' => true],
        ], $overrides));
    }

    private function lightningPayment(User $user): LightningPayment
    {
        $wallet = $this->wallet($user, 'mainnet');
        static $sequence = 0;
        $sequence++;

        return LightningPayment::query()->create([
            'user_id' => $user->getKey(),
            'wallet_id' => $wallet->getKey(),
            'reference' => 'LN-CUSTOMER-'.str_pad((string) $sequence, 5, '0', STR_PAD_LEFT),
            'idempotency_key' => (string) Str::uuid(),
            'network' => 'mainnet',
            'direction' => LightningPayment::DIRECTION_OUTGOING,
            'payment_hash' => str_pad(dechex($sequence), 64, '0', STR_PAD_LEFT),
            'payment_request' => 'lntb-customer-test-'.$sequence,
            'amount_sats' => 10000,
            'amount_msat' => 10000000,
            'fee_limit_sats' => 100,
            'fee_sats' => 0,
            'total_debit_sats' => 0,
            'status' => LightningPayment::STATUS_PENDING_2FA,
            'expires_at' => now()->addMinutes(30),
            'challenge_expires_at' => now()->addMinutes(5),
            'metadata' => ['test' => true],
        ]);
    }

    private function mobileMoneyPayout(User $user, array $overrides = []): BtcMobileMoneyPayout
    {
        $wallet = $this->wallet($user);
        static $sequence = 0;
        $sequence++;

        return BtcMobileMoneyPayout::query()->create(array_merge([
            'user_id' => $user->getKey(),
            'wallet_id' => $wallet->getKey(),
            'reference' => 'MM-CUSTOMER-'.str_pad((string) $sequence, 5, '0', STR_PAD_LEFT),
            'idempotency_key' => (string) Str::uuid(),
            'network' => 'testnet4',
            'country_code' => 'CM',
            'wallet_source' => 'onchain',
            'funding_source' => 'internal',
            'operator' => 'MTN',
            'recipient_phone' => '237670000000',
            'input_mode' => 'BTC',
            'amount_sats' => 100000,
            'btc_usd_cents' => 100000000,
            'usd_xaf_milli' => 600000,
            'xaf_per_btc' => 60000000,
            'gross_xaf' => 60000,
            'provider_fee_xaf' => 600,
            'platform_fee_xaf' => 0,
            'payout_xaf' => 59400,
            'btc_price_source' => 'test',
            'fx_rate_source' => 'test',
            'quote_expires_at' => now()->addMinutes(5),
            'status' => BtcMobileMoneyPayout::STATUS_PENDING_2FA,
            'provider' => 'campay',
            'provider_reference' => 'PRIVATE-PROVIDER-REFERENCE-'.$sequence,
            'provider_status' => 'PENDING',
            'provider_response' => ['secret' => 'internal-only'],
        ], $overrides));
    }
}
