<?php

namespace Tests\Feature\Developer;

use App\Models\BitcoinPayout;
use App\Models\DeveloperAccount;
use App\Models\DeveloperApiKey;
use App\Models\User;
use App\Models\TransactionLimitPolicy;
use App\Models\Wallet;
use App\Services\Activity\ActivityLogger;
use App\Services\Bitcoin\BitcoinPayoutReservationService;
use App\Services\Bitcoin\BitcoinRpcClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class DeveloperPayoutsApiTest extends TestCase
{
    use RefreshDatabase;

    private function readyUser(): User
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(),
        ]);

        DeveloperAccount::query()->create([
            'user_id' => $user->getKey(),
            'status' => DeveloperAccount::STATUS_ACTIVE,
            'activated_at' => now(),
            'live_access_status' => DeveloperAccount::LIVE_NOT_REQUESTED,
        ]);

        return $user;
    }

    private function createKey(
        User $user,
        array $scopes = ['payouts:read', 'payouts:write'],
        ?string $network = null
    ): array {
        $prefix = 'afrik_test_' . strtoupper(bin2hex(random_bytes(6)));
        $secret = bin2hex(random_bytes(32));

        $key = DeveloperApiKey::query()->create([
            'user_id' => $user->getKey(),
            'name' => 'Payout API test key',
            'key_prefix' => $prefix,
            'secret_hash' => hash('sha256', $secret),
            'network' => $network ?? config('bitcoin.network', 'testnet4'),
            'scopes' => $scopes,
            'expires_at' => now()->addDays(90),
        ]);

        return [$key, $prefix . '.' . $secret];
    }

    private function walletFor(User $user, ?string $network = null): Wallet
    {
        return Wallet::query()->firstOrCreate(
            [
                'user_id' => $user->getKey(),
                'asset' => 'BTC',
                'network' => $network ?? config('bitcoin.network', 'testnet4'),
            ],
            [
                'status' => 'active',
            ]
        );
    }

    private function createPayout(
        User $user,
        array $overrides = []
    ): BitcoinPayout {
        $network = $overrides['network']
            ?? config('bitcoin.network', 'testnet4');

        $wallet = $this->walletFor($user, $network);

        return BitcoinPayout::query()->create(array_merge([
            'user_id' => $user->getKey(),
            'wallet_id' => $wallet->id,
            'reference' => 'BTC-API-' . Str::upper(Str::random(16)),
            'idempotency_key' => hash('sha256', Str::uuid()->toString()),
            'network' => $network,
            'recipient_address' => 'tb1q' . str_repeat('a', 38),
            'amount_sats' => 100000,
            'fee_sats' => 250,
            'total_debit_sats' => 100250,
            'fee_rate_sat_vbyte' => 1,
            'estimated_vbytes' => 250,
            'status' => BitcoinPayout::STATUS_PENDING_2FA,
            'challenge_expires_at' => now()->addMinutes(5),
            'challenge_attempts' => 0,
            'metadata' => [
                'developer_api' => [
                    'request_hash' => hash('sha256', 'test-payload'),
                ],
            ],
        ], $overrides));
    }

    private function mockSuccessfulBitcoinRpc(string $address): void
    {
        $this->mock(BitcoinRpcClient::class, function ($mock) use ($address) {
            $mock->shouldReceive('call')
                ->once()
                ->with('validateaddress', [$address], true)
                ->andReturn([
                    'isvalid' => true,
                ]);

            $mock->shouldReceive('call')
                ->once()
                ->with('estimatesmartfee', [6])
                ->andReturn([
                    'feerate' => 0.00001000,
                ]);
        });
    }

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'bitcoin.payouts.enabled' => true,
            'bitcoin.payouts.max_fee_sats' => 50000,
        ]);

        // Developer payout creation is subject to the shared fail-closed
        // policy. This test fixture represents an unverified customer using
        // the SAT-denominated Layer 1 payout policy.
        TransactionLimitPolicy::query()->create([
            'transaction_type' => 'btc_layer1_send',
            'country_code' => null,
            'kyc_status' => 'unverified',
            'denomination' => 'SAT',
            'single_limit' => 10_000_000,
            'daily_limit' => 50_000_000,
            'monthly_limit' => 200_000_000,
            'is_enabled' => true,
        ]);
    }

    public function test_missing_or_invalid_api_key_is_rejected(): void
    {
        $this->postJson('/api/v1/payouts', [
            'recipient_address' => 'tb1q' . str_repeat('a', 38),
            'amount_sats' => 100000,
        ], [
            'Idempotency-Key' => 'payout-test-001',
        ])
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'invalid_api_key');

        $this->withToken('invalid-token')
            ->getJson('/api/v1/payouts')
            ->assertUnauthorized();
    }

    public function test_payout_creation_requires_write_scope(): void
    {
        $user = $this->readyUser();

        [, $token] = $this->createKey($user, ['payouts:read']);

        $this->withToken($token)
            ->postJson('/api/v1/payouts', [
                'recipient_address' => 'tb1q' . str_repeat('a', 38),
                'amount_sats' => 100000,
            ], [
                'Idempotency-Key' => 'payout-test-002',
            ])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'insufficient_scope');
    }

    public function test_payout_creation_validates_address_and_returns_exact_satoshis(): void
    {
        $user = $this->readyUser();

        [, $token] = $this->createKey($user);

        $address = 'tb1q' . str_repeat('b', 38);

        $this->walletFor($user);
        $this->mockSuccessfulBitcoinRpc($address);

        // A successful payout creation records both the shared limit
        // reservation and the payout-created audit event.
        $this->mock(ActivityLogger::class, function ($mock) {
            $mock->shouldReceive('log')->twice();
        });

        $this->withToken($token)
            ->postJson('/api/v1/payouts', [
                'recipient_address' => $address,
                'amount_sats' => 100000,
            ], [
                'Idempotency-Key' => 'payout-test-003',
            ])
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.amount_sats', 100000)
            ->assertJsonPath('data.amount_btc', '0.00100000')
            ->assertJsonPath('data.estimated_fee_sats', 250)
            ->assertJsonPath('data.estimated_fee_btc', '0.00000250')
            ->assertJsonPath('data.total_debit_sats', 100250)
            ->assertJsonPath('data.total_debit_btc', '0.00100250')
            ->assertJsonPath('data.status', BitcoinPayout::STATUS_PENDING_2FA);

        $this->assertDatabaseCount('bitcoin_payouts', 1);

        $this->assertDatabaseHas('bitcoin_payouts', [
            'user_id' => $user->getKey(),
            'amount_sats' => 100000,
            'fee_sats' => 250,
            'total_debit_sats' => 100250,
            'status' => BitcoinPayout::STATUS_PENDING_2FA,
        ]);
    }

    public function test_invalid_bitcoin_address_is_rejected(): void
    {
        $user = $this->readyUser();

        [, $token] = $this->createKey($user);

        $address = 'tb1q' . str_repeat('c', 38);

        $this->walletFor($user);

        $this->mock(BitcoinRpcClient::class, function ($mock) use ($address) {
            $mock->shouldReceive('call')
                ->once()
                ->with('validateaddress', [$address], true)
                ->andReturn(['isvalid' => false]);
        });

        $this->withToken($token)
            ->postJson('/api/v1/payouts', [
                'recipient_address' => $address,
                'amount_sats' => 100000,
            ], [
                'Idempotency-Key' => 'payout-invalid-address',
            ])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'validation_failed');

        $this->assertDatabaseCount('bitcoin_payouts', 0);
    }

    public function test_same_idempotency_key_and_payload_returns_existing_payout(): void
    {
        $user = $this->readyUser();

        [, $token] = $this->createKey($user);

        $address = 'tb1q' . str_repeat('d', 38);

        $this->walletFor($user);
        $this->mockSuccessfulBitcoinRpc($address);

        // A successful payout creation records both the shared limit
        // reservation and the payout-created audit event.
        $this->mock(ActivityLogger::class, function ($mock) {
            $mock->shouldReceive('log')->twice();
        });

        $payload = [
            'recipient_address' => $address,
            'amount_sats' => 200000,
        ];

        $first = $this->withToken($token)->postJson(
            '/api/v1/payouts',
            $payload,
            ['Idempotency-Key' => 'payout-idempotent-001']
        );

        $first->assertCreated();

        $firstId = $first->json('data.id');

        $second = $this->withToken($token)->postJson(
            '/api/v1/payouts',
            $payload,
            ['Idempotency-Key' => 'payout-idempotent-001']
        );

        $second
            ->assertOk()
            ->assertJsonPath('data.id', $firstId);

        $this->assertDatabaseCount('bitcoin_payouts', 1);
    }

    public function test_reusing_idempotency_key_with_different_payload_returns_conflict(): void
    {
        $user = $this->readyUser();

        [, $token] = $this->createKey($user);

        $address = 'tb1q' . str_repeat('e', 38);

        $this->walletFor($user);
        $this->mockSuccessfulBitcoinRpc($address);

        // A successful payout creation records both the shared limit
        // reservation and the payout-created audit event.
        // The initial creation records two audit events. The conflicting
        // idempotent retry must not create another payout or audit event.
        $this->mock(ActivityLogger::class, function ($mock) {
            $mock->shouldReceive('log')->twice();
        });

        $headers = ['Idempotency-Key' => 'payout-idempotent-002'];

        $this->withToken($token)->postJson('/api/v1/payouts', [
            'recipient_address' => $address,
            'amount_sats' => 200000,
        ], $headers)->assertCreated();

        $this->withToken($token)->postJson('/api/v1/payouts', [
            'recipient_address' => $address,
            'amount_sats' => 300000,
        ], $headers)
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'idempotency_conflict');

        $this->assertDatabaseCount('bitcoin_payouts', 1);
    }

    public function test_payout_list_requires_read_scope(): void
    {
        $user = $this->readyUser();

        [, $token] = $this->createKey($user, ['payouts:write']);

        $this->withToken($token)
            ->getJson('/api/v1/payouts')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'insufficient_scope');
    }

    public function test_payout_list_and_detail_are_scoped_to_authenticated_user_and_network(): void
    {
        $user = $this->readyUser();
        $otherUser = $this->readyUser();

        [, $token] = $this->createKey($user);

        $ownPayout = $this->createPayout($user);
        $otherPayout = $this->createPayout($otherUser);

        $this->withToken($token)
            ->getJson('/api/v1/payouts')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $ownPayout->id);

        $this->withToken($token)
            ->getJson('/api/v1/payouts/' . $ownPayout->id)
            ->assertOk()
            ->assertJsonPath('data.id', $ownPayout->id);

        $this->withToken($token)
            ->getJson('/api/v1/payouts/' . $otherPayout->id)
            ->assertNotFound()
            ->assertJsonPath('error.code', 'payout_not_found');
    }

    public function test_payout_can_be_authorized_through_existing_reservation_service(): void
    {
        $user = $this->readyUser();

        [$apiKey, $token] = $this->createKey($user);

        $payout = $this->createPayout($user);

        $this->mock(BitcoinPayoutReservationService::class, function ($mock) use (
            $user,
            $payout
        ) {
            $mock->shouldReceive('authorize')
                ->once()
                ->withArgs(function ($actualUser, $payoutId, $code, $request) use ($payout) {
                    return $actualUser instanceof User
                        && (string) $actualUser->getKey() === (string) $payout->user_id
                        && (int) $payoutId === (int) $payout->id
                        && $code === '123456'
                        && $request instanceof Request;
                })
                ->andReturnUsing(function () use ($payout) {
                    $payout->update([
                        'status' => BitcoinPayout::STATUS_AUTHORIZED,
                        'authorized_at' => now(),
                        'reserved_at' => now(),
                    ]);

                    return $payout->fresh();
                });
        });

        $this->withToken($token)
            ->postJson('/api/v1/payouts/' . $payout->id . '/authorize', [
                'code' => '123456',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', BitcoinPayout::STATUS_AUTHORIZED);

        $this->assertDatabaseHas('bitcoin_payouts', [
            'id' => $payout->id,
            'status' => BitcoinPayout::STATUS_AUTHORIZED,
        ]);
    }

    public function test_failed_authorization_increments_challenge_attempts(): void
    {
        $user = $this->readyUser();

        [, $token] = $this->createKey($user);

        $payout = $this->createPayout($user);

        $this->mock(BitcoinPayoutReservationService::class, function ($mock) {
            $mock->shouldReceive('authorize')
                ->once()
                ->andThrow(ValidationException::withMessages([
                    'code' => 'The authenticator code is invalid.',
                ]));
        });

        $this->mock(ActivityLogger::class, function ($mock) {
            $mock->shouldReceive('log')->once();
        });

        $this->withToken($token)
            ->postJson('/api/v1/payouts/' . $payout->id . '/authorize', [
                'code' => '111111',
            ])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'payout_authorization_rejected');

        $this->assertDatabaseHas('bitcoin_payouts', [
            'id' => $payout->id,
            'challenge_attempts' => 1,
            'status' => BitcoinPayout::STATUS_PENDING_2FA,
        ]);
    }

    public function test_expired_challenge_is_marked_expired_after_failed_authorization(): void
    {
        $user = $this->readyUser();

        [, $token] = $this->createKey($user);

        $payout = $this->createPayout($user, [
            'challenge_expires_at' => now()->subMinute(),
        ]);

        $this->mock(BitcoinPayoutReservationService::class, function ($mock) {
            $mock->shouldReceive('authorize')
                ->once()
                ->andThrow(ValidationException::withMessages([
                    'code' => 'This payout authorization has expired.',
                ]));
        });


        $this->withToken($token)
            ->postJson('/api/v1/payouts/' . $payout->id . '/authorize', [
                'code' => '111111',
            ])
            ->assertUnprocessable();

        $this->assertDatabaseHas('bitcoin_payouts', [
            'id' => $payout->id,
            'status' => BitcoinPayout::STATUS_EXPIRED,
        ]);
    }

    public function test_fifth_failed_authorization_attempt_is_persisted_and_rate_limited(): void
    {
        $user = $this->readyUser();

        [$apiKey, $token] = $this->createKey($user);

        $payout = $this->createPayout($user);

        RateLimiter::clear(
            'developer-payout-2fa:' . $apiKey->id . ':' . $payout->id
        );

        $this->mock(BitcoinPayoutReservationService::class, function ($mock) {
            $mock->shouldReceive('authorize')
                ->times(5)
                ->andThrow(ValidationException::withMessages([
                    'code' => 'The authenticator code is invalid.',
                ]));
        });

        $this->mock(ActivityLogger::class, function ($mock) {
            $mock->shouldReceive('log')->times(5);
        });

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->withToken($token)
                ->postJson('/api/v1/payouts/' . $payout->id . '/authorize', [
                    'code' => '111111',
                ])
                ->assertUnprocessable();
        }

        $this->assertDatabaseHas('bitcoin_payouts', [
            'id' => $payout->id,
            'challenge_attempts' => 5,
        ]);

        $this->withToken($token)
            ->postJson('/api/v1/payouts/' . $payout->id . '/authorize', [
                'code' => '111111',
            ])
            ->assertTooManyRequests();
    }

    public function test_api_does_not_expose_a_direct_broadcast_endpoint(): void
    {
        $user = $this->readyUser();

        [, $token] = $this->createKey($user);

        $payout = $this->createPayout($user);

        $this->withToken($token)
            ->postJson('/api/v1/payouts/' . $payout->id . '/broadcast')
            ->assertNotFound();

        $this->assertDatabaseHas('bitcoin_payouts', [
            'id' => $payout->id,
            'status' => BitcoinPayout::STATUS_PENDING_2FA,
        ]);
    }
}
