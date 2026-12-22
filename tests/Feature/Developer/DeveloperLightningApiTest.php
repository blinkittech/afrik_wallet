<?php

namespace Tests\Feature\Developer;

use App\Models\DeveloperAccount;
use App\Models\DeveloperApiKey;
use App\Models\DeveloperLightningApiRequest;
use App\Models\LightningPayment;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Activity\ActivityLogger;
use App\Services\Lightning\LightningWalletService;
use App\Services\Developer\DeveloperLightningApiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class DeveloperLightningApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'bitcoin.enabled' => true,
            'bitcoin.network' => 'main',
            'bitcoin.lightning.enabled' => true,
            'bitcoin.lightning.network' => 'mainnet',
            'bitcoin.lightning.max_invoice_sats' => 100000000,
            'bitcoin.lightning.max_payment_sats' => 100000000,
            'bitcoin.lightning.max_payment_fee_sats' => 5000,

            // Developer API operations use immutable, server-selected profiles.
            // Enable only the Mainnet profiles needed by these mocked workflow tests.
            'bitcoin.networks.main.enabled' => true,
            'bitcoin.networks.main.url' => 'http://127.0.0.1:8332',
            'bitcoin.networks.main.username' => 'test-mainnet-rpc',
            'bitcoin.networks.main.password' => 'test-mainnet-rpc-password',
            'bitcoin.networks.main.wallet' => 'custody_mainnet',
            'bitcoin.networks.main.expected_chain' => 'main',
            'bitcoin.lightning_profiles.mainnet.enabled' => true,
            'bitcoin.lightning_profiles.mainnet.network' => 'mainnet',
            'bitcoin.lightning_profiles.mainnet.rest_host' => '127.0.0.1',
            'bitcoin.lightning_profiles.mainnet.rest_port' => 8080,
        ]);
    }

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
            'live_access_status' => DeveloperAccount::LIVE_APPROVED,
            'live_reviewed_at' => now(),
        ]);

        return $user;
    }

    private function createKey(User $user, array $scopes, string $network = 'main', ?string $lightningNetwork = null): array
    {
        $prefix = 'afrik_test_' . strtoupper(bin2hex(random_bytes(6)));
        $secret = bin2hex(random_bytes(32));
        $key = DeveloperApiKey::query()->create([
            'user_id' => $user->getKey(),
            'name' => 'Lightning API test key',
            'key_prefix' => $prefix,
            'secret_hash' => hash('sha256', $secret),
            'network' => $network,
            'lightning_network' => $lightningNetwork,
            'scopes' => $scopes,
            'expires_at' => now()->addDays(90),
        ]);

        return [$key, $prefix . '.' . $secret];
    }

    private function createLightningPayment(User $user, string $direction, string $status, string $network = 'mainnet'): LightningPayment
    {
        $wallet = Wallet::query()->firstOrCreate([
            'user_id' => $user->getKey(),
            'asset' => 'BTC',
            'network' => $network,
        ], ['status' => 'active']);

        return LightningPayment::query()->create([
            'user_id' => $user->getKey(),
            'wallet_id' => $wallet->id,
            'reference' => 'LN-API-' . Str::upper(Str::random(16)),
            'network' => $network,
            'direction' => $direction,
            'payment_hash' => bin2hex(random_bytes(32)),
            'payment_request' => 'lnbc' . str_repeat('a', 45),
            'amount_sats' => 25000,
            'amount_msat' => 25000000,
            'fee_limit_sats' => $direction === 'outgoing' ? 5000 : 0,
            'fee_sats' => 0,
            'total_debit_sats' => 0,
            'status' => $status,
            'expires_at' => now()->addHour(),
            'challenge_expires_at' => $direction === 'outgoing' ? now()->addMinutes(5) : null,
            'metadata' => ['source' => 'test'],
        ]);
    }

    public function test_mainnet_lightning_live_approval_denial_returns_forbidden_not_service_unavailable(): void
    {
        $user = $this->readyUser();
        DeveloperAccount::query()->where('user_id', $user->getKey())->update([
            'live_access_status' => DeveloperAccount::LIVE_NOT_REQUESTED,
            'live_reviewed_at' => null,
        ]);
        [, $token] = $this->createKey($user, ['lightning:receive']);

        $this->withToken($token)->postJson('/api/v1/lightning/invoices', [
            'amount_sats' => 25000,
        ], ['Idempotency-Key' => 'invoice-live-approval-required'])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'live_access_not_approved');

        $this->assertDatabaseCount('lightning_payments', 0);
    }

    public function test_testnet4_api_key_cannot_use_a_mainnet_lightning_node(): void
    {
        config([
            'bitcoin.network' => 'testnet4',
            'bitcoin.lightning.enabled' => true,
            'bitcoin.lightning.network' => 'mainnet',
        ]);
        $user = $this->readyUser();
        [, $token] = $this->createKey($user, ['lightning:read'], 'testnet4', 'mainnet');

        $this->withToken($token)->getJson('/api/v1/lightning/status')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'lightning_not_permitted');
    }



    public function test_testnet4_sandbox_status_uses_its_own_lnd_profile_and_restores_mainnet_config(): void
    {
        config([
            'bitcoin.lightning.network' => 'mainnet',
            'bitcoin.networks.testnet4.enabled' => true,
            'bitcoin.networks.testnet4.expected_chain' => 'testnet4',
            'bitcoin.networks.testnet4.url' => 'http://127.0.0.1:48332',
            'bitcoin.networks.testnet4.username' => 'test-testnet4-rpc',
            'bitcoin.networks.testnet4.password' => 'test-testnet4-rpc-password',
            'bitcoin.networks.testnet4.wallet' => 'custody_testnet4',
            'bitcoin.lightning_profiles.testnet4.enabled' => true,
            'bitcoin.lightning_profiles.testnet4.network' => 'testnet4',
            'bitcoin.lightning_profiles.testnet4.rest_host' => '127.0.0.1',
            'bitcoin.lightning_profiles.testnet4.rest_port' => 18080,
        ]);

        $user = $this->readyUser();
        [, $token] = $this->createKey($user, ['lightning:read'], 'testnet4', 'testnet4');

        $this->mock(LightningWalletService::class, function ($mock) {
            $mock->shouldReceive('isReady')->once()->andReturnUsing(function (): bool {
                $this->assertSame('testnet4', config('bitcoin.lightning.network'));
                $this->assertSame(18080, config('bitcoin.lightning.rest_port'));
                return true;
            });
        });

        $this->withToken($token)->getJson('/api/v1/lightning/status')
            ->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.ready', true)
            ->assertJsonPath('data.network', 'testnet4');

        $this->assertSame('mainnet', config('bitcoin.lightning.network'));
    }

    public function test_mainnet_live_key_remains_bound_to_mainnet_lnd_profile(): void
    {
        config([
            'bitcoin.lightning_profiles.mainnet.enabled' => true,
            'bitcoin.lightning_profiles.mainnet.network' => 'mainnet',
            'bitcoin.lightning_profiles.mainnet.rest_port' => 8080,
            'bitcoin.lightning_profiles.testnet4.enabled' => true,
            'bitcoin.lightning_profiles.testnet4.network' => 'testnet4',
            'bitcoin.lightning_profiles.testnet4.rest_port' => 18080,
        ]);

        $user = $this->readyUser();
        [, $token] = $this->createKey($user, ['lightning:read'], 'main', 'mainnet');

        $this->mock(LightningWalletService::class, function ($mock) {
            $mock->shouldReceive('isReady')->once()->andReturnUsing(function (): bool {
                $this->assertSame('mainnet', config('bitcoin.lightning.network'));
                $this->assertSame(8080, config('bitcoin.lightning.rest_port'));
                return true;
            });
        });

        $this->withToken($token)->getJson('/api/v1/lightning/status')
            ->assertOk()
            ->assertJsonPath('data.network', 'mainnet');

        $this->assertSame('mainnet', config('bitcoin.lightning.network'));
    }

    public function test_testnet4_sandbox_key_history_and_payment_lookup_never_read_mainnet_records(): void
    {
        config([
            'bitcoin.network' => 'main',
            'bitcoin.lightning.network' => 'mainnet',
            'bitcoin.networks.testnet4.enabled' => true,
            'bitcoin.networks.testnet4.expected_chain' => 'testnet4',
            'bitcoin.networks.testnet4.url' => 'http://127.0.0.1:48332',
            'bitcoin.networks.testnet4.username' => 'test-testnet4-rpc',
            'bitcoin.networks.testnet4.password' => 'test-testnet4-rpc-password',
            'bitcoin.networks.testnet4.wallet' => 'custody_testnet4',
            'bitcoin.lightning_profiles.testnet4.enabled' => true,
            'bitcoin.lightning_profiles.testnet4.network' => 'testnet4',
            'bitcoin.lightning_profiles.testnet4.rest_host' => '127.0.0.1',
            'bitcoin.lightning_profiles.testnet4.rest_port' => 18080,
        ]);

        $user = $this->readyUser();
        [, $token] = $this->createKey($user, ['lightning:read'], 'testnet4', 'testnet4');

        $testnetPayment = $this->createLightningPayment(
            $user,
            LightningPayment::DIRECTION_OUTGOING,
            LightningPayment::STATUS_CANCELLED,
            'testnet4'
        );
        $mainnetPayment = $this->createLightningPayment(
            $user,
            LightningPayment::DIRECTION_OUTGOING,
            LightningPayment::STATUS_CANCELLED,
            'mainnet'
        );

        $this->withToken($token)->getJson('/api/v1/lightning/payments')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $testnetPayment->id);

        $this->withToken($token)->getJson('/api/v1/lightning/payments/' . $testnetPayment->id)
            ->assertOk()
            ->assertJsonPath('data.id', $testnetPayment->id);

        $this->withToken($token)->getJson('/api/v1/lightning/payments/' . $mainnetPayment->id)
            ->assertNotFound()
            ->assertJsonPath('error.code', 'lightning_payment_not_found');
    }

    public function test_invoice_creation_is_idempotent_for_same_key_and_payload(): void
    {
        $user = $this->readyUser();
        [, $token] = $this->createKey($user, ['lightning:receive']);
        $payment = $this->createLightningPayment($user, 'incoming', LightningPayment::STATUS_PENDING);
        $payment->wasRecentlyCreated = true;

        $this->mock(LightningWalletService::class, function ($mock) use ($payment, $user) {
            $mock->shouldReceive('createReceiveInvoice')->once()->withArgs(function ($owner, $amount, $memo, $metadata, $paymentIdempotencyKey) use ($user): bool {
                return $owner->is($user)
                    && $amount === 25000
                    && str_starts_with($memo, 'AFRIK API ')
                    && data_get($metadata, 'source') === 'developer_api'
                    && data_get($metadata, 'developer_api.request_id') === $paymentIdempotencyKey
                    && Str::isUuid($paymentIdempotencyKey);
            })->andReturn($payment);
        });
        $this->mock(ActivityLogger::class, function ($mock) {
            $mock->shouldReceive('log')->once();
        });

        $payload = ['amount_sats' => 25000, 'memo' => 'Order 1001'];
        $headers = ['Idempotency-Key' => 'invoice-order-1001'];

        $first = $this->withToken($token)->postJson('/api/v1/lightning/invoices', $payload, $headers);
        $first->assertCreated()
            ->assertJsonPath('data.id', $payment->id)
            ->assertJsonPath('data.direction', 'incoming')
            ->assertJsonPath('data.payment_request', $payment->payment_request);

        $second = $this->withToken($token)->postJson('/api/v1/lightning/invoices', $payload, $headers);
        $second->assertOk()->assertJsonPath('data.id', $payment->id);

        $this->assertDatabaseCount('lightning_payments', 1);
        $this->assertDatabaseCount('developer_lightning_api_requests', 1);
        $this->assertDatabaseHas('developer_lightning_api_requests', [
            'user_id' => $user->getKey(),
            'status' => DeveloperLightningApiRequest::STATUS_READY,
            'lightning_payment_id' => $payment->id,
        ]);
    }

    public function test_reusing_invoice_idempotency_key_with_different_amount_returns_conflict(): void
    {
        $user = $this->readyUser();
        [, $token] = $this->createKey($user, ['lightning:receive']);
        $payment = $this->createLightningPayment($user, 'incoming', LightningPayment::STATUS_PENDING);
        $payment->wasRecentlyCreated = true;

        $this->mock(LightningWalletService::class, function ($mock) use ($payment) {
            $mock->shouldReceive('createReceiveInvoice')->once()->andReturn($payment);
        });
        $this->mock(ActivityLogger::class, function ($mock) {
            $mock->shouldReceive('log')->once();
        });

        $headers = ['Idempotency-Key' => 'invoice-order-1002'];
        $this->withToken($token)->postJson('/api/v1/lightning/invoices', [
            'amount_sats' => 25000,
        ], $headers)->assertCreated();

        $this->withToken($token)->postJson('/api/v1/lightning/invoices', [
            'amount_sats' => 30000,
        ], $headers)->assertStatus(409)
            ->assertJsonPath('error.code', 'idempotency_conflict');

        $this->assertDatabaseCount('lightning_payments', 1);
    }

    public function test_outgoing_payment_requires_separate_2fa_and_retries_do_not_resend(): void
    {
        $user = $this->readyUser();
        [, $token] = $this->createKey($user, ['lightning:pay']);
        $payment = $this->createLightningPayment($user, 'outgoing', LightningPayment::STATUS_PENDING_2FA);
        $payment->wasRecentlyCreated = true;

        $this->mock(LightningWalletService::class, function ($mock) use ($payment) {
            $mock->shouldReceive('prepareOutgoing')->once()->andReturn($payment);
            $mock->shouldReceive('authorizeAndSend')->once()->andReturnUsing(function () use ($payment) {
                $payment->forceFill([
                    'status' => LightningPayment::STATUS_UNKNOWN,
                    'reserved_at' => now(),
                ])->save();
                return $payment->fresh();
            });
        });
        $this->mock(ActivityLogger::class, function ($mock) {
            $mock->shouldReceive('log')->twice();
        });

        $this->withToken($token)->postJson('/api/v1/lightning/payments', [
            'payment_request' => $payment->payment_request,
        ], ['Idempotency-Key' => 'lightning-send-1001'])
            ->assertCreated()
            ->assertJsonPath('data.status', LightningPayment::STATUS_PENDING_2FA);

        $this->withToken($token)->postJson('/api/v1/lightning/payments/' . $payment->id . '/authorize', [
            'code' => '123456',
        ])->assertStatus(202)
            ->assertJsonPath('data.status', LightningPayment::STATUS_UNKNOWN);

        // A repeated authorization call reads the existing state and never calls LND again.
        $this->withToken($token)->postJson('/api/v1/lightning/payments/' . $payment->id . '/authorize', [
            'code' => '123456',
        ])->assertStatus(202)
            ->assertJsonPath('data.status', LightningPayment::STATUS_UNKNOWN);
    }

    public function test_send_payment_retry_recovers_payment_created_before_request_claim_was_linked(): void
    {
        $user = $this->readyUser();
        [$apiKey, $token] = $this->createKey($user, ['lightning:pay']);
        $account = DeveloperAccount::query()->where('user_id', $user->getKey())->firstOrFail();
        $idempotencyKey = 'lightning-send-restart-1001';
        $requestHash = hash('sha256', 'lnbc-restart-recovery-invoice');
        $claim = DeveloperLightningApiRequest::query()->create([
            'developer_account_id' => $account->id,
            'developer_app_id' => $apiKey->developer_app_id,
            'network' => $apiKey->network,
            'user_id' => $user->getKey(),
            'api_key_id' => $apiKey->id,
            'operation' => 'send_payment',
            'idempotency_hash' => hash('sha256', $idempotencyKey),
            'request_hash' => $requestHash,
            'reference' => (string) Str::uuid(),
            'status' => DeveloperLightningApiRequest::STATUS_INITIATING,
        ]);
        $payment = $this->createLightningPayment($user, 'outgoing', LightningPayment::STATUS_PENDING_2FA);
        $payment->forceFill([
            'idempotency_key' => $claim->reference,
            'metadata' => [
                'source' => 'developer_api',
                'developer_api' => [
                    'developer_account_id' => $account->id,
                    'api_key_id' => $apiKey->id,
                    'developer_app_id' => $apiKey->developer_app_id,
                    'request_id' => $claim->reference,
                    'operation' => 'send_payment',
                ],
            ],
        ])->save();

        $this->mock(LightningWalletService::class, function ($mock) {
            $mock->shouldNotReceive('prepareOutgoing');
        });

        $this->withToken($token)->postJson('/api/v1/lightning/payments', [
            'payment_request' => 'lnbc-restart-recovery-invoice',
        ], ['Idempotency-Key' => $idempotencyKey])
            ->assertOk()
            ->assertJsonPath('data.id', $payment->id)
            ->assertJsonPath('data.status', LightningPayment::STATUS_PENDING_2FA);

        $this->assertSame($payment->id, $claim->fresh()->lightning_payment_id);
        $this->assertSame(DeveloperLightningApiRequest::STATUS_READY, $claim->fresh()->status);
        $this->assertDatabaseCount('lightning_payments', 1);
    }

    public function test_developer_can_cancel_an_outgoing_payment_before_authorization(): void
    {
        $user = $this->readyUser();
        [, $token] = $this->createKey($user, ['lightning:pay']);
        $payment = $this->createLightningPayment($user, 'outgoing', LightningPayment::STATUS_CANCELLED);

        $this->mock(DeveloperLightningApiService::class, function ($mock) use ($user, $payment) {
            $mock->shouldReceive('assertAccess')->once();
            $mock->shouldReceive('cancelPayment')->once()->withArgs(function ($owner, $apiKey, $paymentId, $request) use ($user, $payment): bool {
                return $owner->is($user)
                    && $paymentId === $payment->id
                    && $request instanceof \Illuminate\Http\Request;
            })->andReturn($payment);
        });

        $this->withToken($token)->postJson('/api/v1/lightning/payments/'.$payment->id.'/cancel')
            ->assertOk()
            ->assertJsonPath('data.id', $payment->id)
            ->assertJsonPath('data.direction', LightningPayment::DIRECTION_OUTGOING)
            ->assertJsonPath('data.status', LightningPayment::STATUS_CANCELLED);
    }

    public function test_lightning_mainnet_cannot_be_accessed_with_a_test_api_key(): void
    {
        config(['bitcoin.network' => 'testnet4']);
        $user = $this->readyUser();
        [, $token] = $this->createKey($user, ['lightning:read'], 'testnet4');

        $this->withToken($token)->getJson('/api/v1/lightning/status')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'lightning_not_permitted');
    }

    public function test_lightning_endpoints_require_their_specific_scopes(): void
    {
        $user = $this->readyUser();
        [, $token] = $this->createKey($user, ['lightning:read']);

        $this->withToken($token)->postJson('/api/v1/lightning/invoices', [
            'amount_sats' => 10000,
        ], ['Idempotency-Key' => 'invoice-scope-1001'])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'insufficient_scope');
    }

    public function test_unresolved_invoice_claim_does_not_expose_placeholder_identity(): void
    {
        $user = $this->readyUser();
        [, $token] = $this->createKey($user, ['lightning:receive', 'lightning:read']);
        $payment = $this->createLightningPayment($user, 'incoming', LightningPayment::STATUS_UNKNOWN);
        $payment->forceFill([
            'payment_request' => 'pending://afrik-lightning-invoice/' . Str::uuid(),
        ])->save();
        $payment->wasRecentlyCreated = true;

        $this->mock(LightningWalletService::class, function ($mock) use ($payment) {
            $mock->shouldReceive('createReceiveInvoice')->once()->andReturn($payment);
        });
        $this->mock(ActivityLogger::class, function ($mock) {
            $mock->shouldReceive('log')->once();
        });

        $this->withToken($token)->postJson('/api/v1/lightning/invoices', [
            'amount_sats' => 25000,
            'memo' => 'Unresolved invoice',
        ], ['Idempotency-Key' => 'invoice-unresolved-1001'])
            ->assertStatus(202)
            ->assertJsonPath('data.status', LightningPayment::STATUS_UNKNOWN)
            ->assertJsonPath('data.payment_hash', null)
            ->assertJsonPath('data.payment_request', null);

        $claim = DeveloperLightningApiRequest::query()->where('lightning_payment_id', $payment->id)->firstOrFail();
        $this->assertSame(DeveloperLightningApiRequest::STATUS_UNKNOWN, $claim->status);

        // Simulate the invoice reconciler replacing the placeholder with the real invoice.
        $payment->forceFill([
            'status' => LightningPayment::STATUS_PENDING,
            'payment_request' => 'lnbc-reconciled-invoice',
        ])->save();

        $this->withToken($token)->getJson('/api/v1/lightning/requests/' . $claim->reference)
            ->assertOk()
            ->assertJsonPath('data.status', DeveloperLightningApiRequest::STATUS_READY)
            ->assertJsonPath('data.payment.status', LightningPayment::STATUS_PENDING)
            ->assertJsonPath('data.payment.payment_request', 'lnbc-reconciled-invoice');

        $this->assertDatabaseHas('developer_lightning_api_requests', [
            'user_id' => $user->getKey(),
            'status' => DeveloperLightningApiRequest::STATUS_READY,
            'lightning_payment_id' => $payment->id,
        ]);
    }
}
