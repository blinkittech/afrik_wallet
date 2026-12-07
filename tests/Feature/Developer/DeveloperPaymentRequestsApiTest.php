<?php

namespace Tests\Feature\Developer;

use App\Models\BitcoinTransaction;
use App\Models\DeveloperAccount;
use App\Models\DeveloperApiKey;
use App\Models\DeveloperPaymentRequest;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletAddress;
use App\Services\Activity\ActivityLogger;
use App\Services\Bitcoin\DeveloperPaymentRequestAddressService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class DeveloperPaymentRequestsApiTest extends TestCase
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
        array $scopes = [
            'payment_requests:read',
            'payment_requests:write',
        ],
        ?string $network = null
    ): array {
        $prefix = 'afrik_test_' . strtoupper(bin2hex(random_bytes(6)));
        $secret = bin2hex(random_bytes(32));

        $key = DeveloperApiKey::query()->create([
            'user_id' => $user->getKey(),
            'name' => 'Payment request test key',
            'key_prefix' => $prefix,
            'secret_hash' => hash('sha256', $secret),
            'network' => $network ?? config('bitcoin.network', 'testnet4'),
            'scopes' => $scopes,
            'expires_at' => now()->addDays(90),
        ]);

        return [$key, $prefix . '.' . $secret];
    }

   
private function createWalletAddress(
    User $user,
    ?string $network = null
): WalletAddress {
    $network ??= config('bitcoin.network', 'testnet4');

    $wallet = Wallet::query()->firstOrCreate(
        [
            'user_id' => $user->getKey(),
            'asset' => 'BTC',
            'network' => $network,
        ],
        [
            'status' => 'active',
        ]
    );

    return WalletAddress::query()->create([
        'wallet_id' => $wallet->id,
        'address' => 'tb1q' . strtolower(Str::random(38)),
        'network' => $network,
        'address_type' => 'bech32',
        'label' => 'Payment request API test address',
        'script_pub_key' => '0014' . str_repeat('a', 40),
        'status' => 'active',
        'is_used' => false,
    ]);
}


    private function createPaymentRequest(
        User $user,
        WalletAddress $address,
        array $overrides = []
    ): DeveloperPaymentRequest {
        $account = DeveloperAccount::query()
            ->where('user_id', $user->getKey())
            ->firstOrFail();

        return DeveloperPaymentRequest::query()->create(array_merge([
            'uuid' => (string) Str::uuid(),
            'developer_account_id' => $account->id,
            'user_id' => $user->getKey(),
            'wallet_id' => $address->wallet_id,
            'wallet_address_id' => $address->id,
            'network' => $address->network,
            'amount_sats' => 200000,
            'reference' => 'ORDER-' . strtoupper(Str::random(8)),
            'description' => 'API feature test payment',
            'status' => DeveloperPaymentRequest::STATUS_PENDING,
            'idempotency_key' => null,
            'request_hash' => null,
            'expires_at' => now()->addMinutes(30),
        ], $overrides));
    }

    private function createDeposit(
        User $user,
        WalletAddress $address,
        int $amountSats,
        string $status,
        bool $credited = false
    ): BitcoinTransaction {
        return BitcoinTransaction::query()->create([
            'wallet_id' => $address->wallet_id,
            'wallet_address_id' => $address->id,
            'user_id' => $user->getKey(),
            'network' => $address->network,
            'txid' => hash('sha256', (string) Str::uuid()),
            'vout' => 0,
            'amount_sats' => $amountSats,
            'confirmations' => $credited ? 6 : 1,
            'block_hash' => str_repeat('b', 64),
            'block_height' => 157040,
            'status' => $status,
            'detected_at' => now(),
            'confirmed_at' => $credited ? now() : null,
            'credited_at' => $credited ? now() : null,
            'last_seen_at' => now(),
            'metadata' => [],
        ]);
    }

    public function test_api_rejects_missing_and_invalid_credentials(): void
    {
        $this->postJson('/api/v1/payment-requests', [
            'amount_sats' => 100000,
        ], [
            'Idempotency-Key' => 'payment-key-001',
        ])
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'invalid_api_key');

        $this->withToken('invalid-token')
            ->getJson('/api/v1/payment-requests')
            ->assertUnauthorized();
    }

    public function test_create_payment_request_returns_exact_btc_amount_and_unique_address(): void
    {
        $user = $this->readyUser();

        [, $token] = $this->createKey($user);

        $address = $this->createWalletAddress($user);

        $this->mock(
            DeveloperPaymentRequestAddressService::class,
            function ($mock) use ($address) {
                $mock->shouldReceive('createFor')
                    ->once()
                    ->andReturn($address);
            }
        );

        $this->mock(ActivityLogger::class, function ($mock) {
            $mock->shouldReceive('log')->once();
        });

        $response = $this->withToken($token)->postJson(
            '/api/v1/payment-requests',
            [
                'amount_sats' => 125000,
                'reference' => 'ORDER-1001',
                'description' => 'Customer order 1001',
                'expires_in_minutes' => 30,
            ],
            [
                'Idempotency-Key' => 'order-1001-key',
            ]
        );

        $response
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.amount_sats', 125000)
            ->assertJsonPath('data.amount_btc', '0.00125000')
            ->assertJsonPath('data.credited_amount_sats', 0)
            ->assertJsonPath('data.pending_amount_sats', 0)
            ->assertJsonPath('data.reference', 'ORDER-1001')
            ->assertJsonPath('data.description', 'Customer order 1001')
            ->assertJsonPath('data.address', $address->address)
            ->assertJsonPath('data.network', $address->network)
            ->assertJsonPath('data.status', 'pending');

        $this->assertDatabaseHas('developer_payment_requests', [
            'user_id' => $user->getKey(),
            'wallet_address_id' => $address->id,
            'amount_sats' => 125000,
            'reference' => 'ORDER-1001',
            'idempotency_key' => 'order-1001-key',
        ]);

        $this->assertDatabaseCount('developer_payment_requests', 1);
    }

    public function test_same_idempotency_key_and_payload_returns_existing_request(): void
    {
        $user = $this->readyUser();

        [, $token] = $this->createKey($user);

        $address = $this->createWalletAddress($user);

        $this->mock(
            DeveloperPaymentRequestAddressService::class,
            function ($mock) use ($address) {
                $mock->shouldReceive('createFor')
                    ->once()
                    ->andReturn($address);
            }
        );

        $this->mock(ActivityLogger::class, function ($mock) {
            $mock->shouldReceive('log')->once();
        });

        $payload = [
            'amount_sats' => 150000,
            'reference' => 'IDEMPOTENT-001',
            'description' => 'Idempotency test',
            'expires_in_minutes' => 30,
        ];

        $first = $this->withToken($token)->postJson(
            '/api/v1/payment-requests',
            $payload,
            ['Idempotency-Key' => 'same-request-key']
        );

        $first->assertCreated();

        $firstId = $first->json('data.id');

        $second = $this->withToken($token)->postJson(
            '/api/v1/payment-requests',
            $payload,
            ['Idempotency-Key' => 'same-request-key']
        );

        $second
            ->assertOk()
            ->assertJsonPath('data.id', $firstId)
            ->assertJsonPath('data.address', $address->address);

        $this->assertDatabaseCount('developer_payment_requests', 1);
    }

    public function test_reusing_idempotency_key_with_different_payload_returns_conflict(): void
    {
        $user = $this->readyUser();

        [, $token] = $this->createKey($user);

        $address = $this->createWalletAddress($user);

        $this->mock(
            DeveloperPaymentRequestAddressService::class,
            function ($mock) use ($address) {
                $mock->shouldReceive('createFor')
                    ->once()
                    ->andReturn($address);
            }
        );

        $this->mock(ActivityLogger::class, function ($mock) {
            $mock->shouldReceive('log')->once();
        });

        $this->withToken($token)->postJson(
            '/api/v1/payment-requests',
            [
                'amount_sats' => 100000,
                'reference' => 'CONFLICT-001',
            ],
            ['Idempotency-Key' => 'conflict-test-key']
        )->assertCreated();

        $this->withToken($token)->postJson(
            '/api/v1/payment-requests',
            [
                'amount_sats' => 200000,
                'reference' => 'CONFLICT-001',
            ],
            ['Idempotency-Key' => 'conflict-test-key']
        )
            ->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'payment_request_conflict');

        $this->assertDatabaseCount('developer_payment_requests', 1);
    }

    public function test_invalid_idempotency_key_is_rejected(): void
    {
        $user = $this->readyUser();

        [, $token] = $this->createKey($user);

        $this->withToken($token)->postJson(
            '/api/v1/payment-requests',
            ['amount_sats' => 100000],
            ['Idempotency-Key' => 'short']
        )
            ->assertBadRequest()
            ->assertJsonPath('error.code', 'invalid_idempotency_key');
    }

    public function test_invalid_payment_request_amount_and_expiry_are_rejected(): void
    {
        $user = $this->readyUser();

        [, $token] = $this->createKey($user);

        $this->withToken($token)->postJson(
            '/api/v1/payment-requests',
            [
                'amount_sats' => 0,
                'expires_in_minutes' => 2,
            ],
            ['Idempotency-Key' => 'invalid-request-001']
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'amount_sats',
                'expires_in_minutes',
            ]);
    }

    public function test_write_scope_is_required_to_create_payment_requests(): void
    {
        $user = $this->readyUser();

        [, $token] = $this->createKey(
            $user,
            ['payment_requests:read']
        );

        $this->withToken($token)->postJson(
            '/api/v1/payment-requests',
            ['amount_sats' => 100000],
            ['Idempotency-Key' => 'scope-test-001']
        )
            ->assertForbidden()
            ->assertJsonPath('error.code', 'insufficient_scope')
            ->assertJsonPath(
                'error.required_scope',
                'payment_requests:write'
            );
    }

    public function test_read_scope_is_required_to_list_payment_requests(): void
    {
        $user = $this->readyUser();

        [, $token] = $this->createKey(
            $user,
            ['payment_requests:write']
        );

        $this->withToken($token)
            ->getJson('/api/v1/payment-requests')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'insufficient_scope')
            ->assertJsonPath(
                'error.required_scope',
                'payment_requests:read'
            );
    }

    public function test_list_only_returns_payment_requests_belonging_to_the_api_user_and_network(): void
    {
        $user = $this->readyUser();

        [, $token] = $this->createKey($user);

        $ownAddress = $this->createWalletAddress($user);

        $ownRequest = $this->createPaymentRequest(
            $user,
            $ownAddress,
            ['reference' => 'OWN-REQUEST']
        );

        $otherUser = $this->readyUser();
        $otherAddress = $this->createWalletAddress($otherUser);

        $this->createPaymentRequest(
            $otherUser,
            $otherAddress,
            ['reference' => 'OTHER-USER-REQUEST']
        );

        $otherNetworkAddress = $this->createWalletAddress($user, 'main');

        $this->createPaymentRequest(
            $user,
            $otherNetworkAddress,
            [
                'reference' => 'OTHER-NETWORK-REQUEST',
                'network' => 'main',
            ]
        );

        $this->withToken($token)
            ->getJson('/api/v1/payment-requests?per_page=10')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $ownRequest->uuid)
            ->assertJsonPath('data.0.reference', 'OWN-REQUEST');
    }

    public function test_list_supports_status_reference_and_pagination_filters(): void
    {
        $user = $this->readyUser();

        [, $token] = $this->createKey($user);

        $firstAddress = $this->createWalletAddress($user);
        $secondAddress = $this->createWalletAddress($user);

        $first = $this->createPaymentRequest(
            $user,
            $firstAddress,
            [
                'reference' => 'FILTER-PAID',
                'status' => DeveloperPaymentRequest::STATUS_COMPLETED,
            ]
        );

        $this->createPaymentRequest(
            $user,
            $secondAddress,
            [
                'reference' => 'FILTER-PENDING',
                'status' => DeveloperPaymentRequest::STATUS_PENDING,
            ]
        );

        $this->withToken($token)
            ->getJson(
                '/api/v1/payment-requests?status=completed&reference=FILTER-PAID&per_page=1'
            )
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('data.0.id', $first->uuid);
    }

    public function test_show_returns_payment_request_and_its_deposit_history(): void
{
    $user = $this->readyUser();

    [, $token] = $this->createKey($user);

    $address = $this->createWalletAddress($user);

    $paymentRequest = $this->createPaymentRequest(
        $user,
        $address,
        ['amount_sats' => 200000]
    );

    $this->createDeposit(
        $user,
        $address,
        100000,
        'credited',
        true
    );

    $this->createDeposit(
        $user,
        $address,
        25000,
        'confirming',
        false
    );

    $response = $this->withToken($token)
        ->getJson('/api/v1/payment-requests/' . $paymentRequest->uuid);

    if (!$response->isOk()) {
        $this->fail(
            'Payment request detail endpoint returned HTTP '
            . $response->status()
            . PHP_EOL
            . 'Response: '
            . $response->getContent()
        );
    }

    $response
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.id', $paymentRequest->uuid)
        ->assertJsonPath('data.amount_sats', 200000)
        ->assertJsonPath('data.amount_btc', '0.00200000')
        ->assertJsonPath('data.credited_amount_sats', 100000)
        ->assertJsonPath('data.credited_amount_btc', '0.00100000')
        ->assertJsonPath('data.pending_amount_sats', 25000)
        ->assertJsonPath('data.pending_amount_btc', '0.00025000')
        ->assertJsonPath('data.total_observed_amount_sats', 125000)
        ->assertJsonCount(2, 'data.deposits');
}
    
    public function test_user_cannot_view_another_users_payment_request(): void
    {
        $user = $this->readyUser();

        [, $token] = $this->createKey($user);

        $otherUser = $this->readyUser();
        $otherAddress = $this->createWalletAddress($otherUser);

        $otherRequest = $this->createPaymentRequest(
            $otherUser,
            $otherAddress
        );

        $this->withToken($token)
            ->getJson(
                '/api/v1/payment-requests/' . $otherRequest->uuid
            )
            ->assertNotFound()
            ->assertJsonPath(
                'error.code',
                'payment_request_not_found'
            );
    }

    public function test_unknown_payment_request_returns_not_found(): void
    {
        $user = $this->readyUser();

        [, $token] = $this->createKey($user);

        $this->withToken($token)
            ->getJson(
                '/api/v1/payment-requests/' . (string) Str::uuid()
            )
            ->assertNotFound();
    }

    public function test_malformed_payment_request_uuid_does_not_match_route(): void
    {
        $user = $this->readyUser();

        [, $token] = $this->createKey($user);

        $this->withToken($token)
            ->getJson('/api/v1/payment-requests/not-a-uuid')
            ->assertNotFound();
    }
}
