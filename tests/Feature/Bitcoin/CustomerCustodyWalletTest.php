<?php

namespace Tests\Feature\Bitcoin;

use App\Middleware\Contracts\Nodes\BitcoinNode;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletAddress;
use App\Services\Bitcoin\BitcoinDepositAddressService;
use App\Services\Security\TwoFactorService;
use Illuminate\Support\Str;
use Mockery;
use App\Services\Bitcoin\BitcoinCustomerCustodyWalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerCustodyWalletTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'bitcoin.network' => 'main',
            'bitcoin.customer_wallets.enabled' => true,
            'bitcoin.customer_wallets.master_key' => str_repeat('ab', 32),
        ]);
    }

    public function test_customer_wallet_is_created_as_an_independent_encrypted_descriptor_wallet(): void
    {
        $user = User::factory()->create();
        $wallet = Wallet::query()->create([
            'user_id' => $user->getKey(),
            'asset' => 'BTC',
            'network' => 'main',
            'status' => 'active',
        ]);

        $xpub = 'xpub'.str_repeat('A', 107);
        $node = new CustomerCustodyWalletFakeNode($xpub);
        $this->app->instance(BitcoinNode::class, $node);

        $provisioned = app(BitcoinCustomerCustodyWalletService::class)->ensureProvisioned($wallet);

        $this->assertSame('ready', $provisioned->custody_wallet_status);
        $this->assertSame('main', $provisioned->network);
        $this->assertSame($xpub, $provisioned->account_xpub);
        $this->assertStringStartsWith('afrik_customer_', $provisioned->custody_wallet_name);
        $this->assertStringContainsString('/0/*', $provisioned->receive_descriptor);
        $this->assertStringContainsString('/1/*', $provisioned->change_descriptor);
        $this->assertNotNull($provisioned->custody_wallet_provisioned_at);

        $rawXpub = $provisioned->getRawOriginal('account_xpub');
        $this->assertNotSame($xpub, $rawXpub);
        $this->assertSame('createwallet', $node->createdWalletMethod);
        $this->assertSame($provisioned->custody_wallet_name, $node->createdWalletName);
    }

    public function test_customer_wallet_names_are_isolated_by_user_and_network(): void
    {
        $firstUser = User::factory()->create();
        $secondUser = User::factory()->create();

        $first = Wallet::query()->create([
            'user_id' => $firstUser->getKey(),
            'asset' => 'BTC',
            'network' => 'main',
            'status' => 'active',
        ]);
        $second = Wallet::query()->create([
            'user_id' => $secondUser->getKey(),
            'asset' => 'BTC',
            'network' => 'main',
            'status' => 'active',
        ]);

        $node = new CustomerCustodyWalletFakeNode('xpub'.str_repeat('B', 107));
        $this->app->instance(BitcoinNode::class, $node);
        $service = app(BitcoinCustomerCustodyWalletService::class);

        $firstProvisioned = $service->ensureProvisioned($first);
        $secondProvisioned = $service->ensureProvisioned($second);

        $this->assertNotSame($firstProvisioned->custody_wallet_name, $secondProvisioned->custody_wallet_name);
    }

    public function test_xpub_endpoint_requires_a_fresh_totp_and_returns_customer_address_without_cache(): void
    {
        $user = User::factory()->create();
        $user->forceFill([
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(),
            'two_factor_secret' => 'test-encrypted-totp-secret',
            'two_factor_last_used_at_step' => 1000,
            'api_token_hash' => hash('sha256', 'customer-xpub-token'),
            'api_token_expires_at' => now()->addHour(),
        ])->save();

        $node = new CustomerCustodyWalletFakeNode('xpub'.str_repeat('D', 107));
        $this->app->instance(BitcoinNode::class, $node);

        $totp = Mockery::mock(TwoFactorService::class);
        $totp->shouldReceive('verifyCodeAndGetTimeStep')
            ->once()
            ->with('test-encrypted-totp-secret', '123456')
            ->andReturn(1001);
        $this->app->instance(TwoFactorService::class, $totp);

        $address = new WalletAddress([
            'address' => 'bc1qcustomerderivedaddress',
            'network' => 'main',
            'address_type' => 'bech32',
            'status' => 'active',
        ]);
        $addressService = Mockery::mock(BitcoinDepositAddressService::class);
        $addressService->shouldReceive('getOrCreateAddress')->once()->andReturn($address);
        $this->app->instance(BitcoinDepositAddressService::class, $addressService);

        $this->withToken('customer-xpub-token')
            ->postJson('/api/wallet/xpub', ['code' => '123456'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.xpub', 'xpub'.str_repeat('D', 107))
            ->assertJsonPath('data.receiving_address', 'bc1qcustomerderivedaddress')
            ->assertJsonPath('data.derivation_path', "m/84'/0'/0'")
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->assertSame(
            1001,
            $user->fresh()->two_factor_last_used_at_step
        );
    }

    public function test_xpub_endpoint_rejects_replayed_totp_without_revealing_or_generating_address(): void
    {
        $user = User::factory()->create();
        $user->forceFill([
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(),
            'two_factor_secret' => 'test-encrypted-totp-secret',
            'two_factor_last_used_at_step' => 1001,
            'api_token_hash' => hash('sha256', 'customer-xpub-replay-token'),
            'api_token_expires_at' => now()->addHour(),
        ])->save();

        $node = new CustomerCustodyWalletFakeNode('xpub'.str_repeat('E', 107));
        $this->app->instance(BitcoinNode::class, $node);

        $totp = Mockery::mock(TwoFactorService::class);
        $totp->shouldReceive('verifyCodeAndGetTimeStep')
            ->once()
            ->with('test-encrypted-totp-secret', '123456')
            ->andReturn(1001);
        $this->app->instance(TwoFactorService::class, $totp);

        $addressService = Mockery::mock(BitcoinDepositAddressService::class);
        $addressService->shouldNotReceive('getOrCreateAddress');
        $this->app->instance(BitcoinDepositAddressService::class, $addressService);

        $this->withToken('customer-xpub-replay-token')
            ->postJson('/api/wallet/xpub', ['code' => '123456'])
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'two_factor_code_replayed');

        $this->assertSame(1001, $user->fresh()->two_factor_last_used_at_step);
    }

    public function test_customer_wallet_provisioning_fails_closed_without_master_key(): void
    {
        config(['bitcoin.customer_wallets.master_key' => null]);

        $user = User::factory()->create();
        $wallet = Wallet::query()->create([
            'user_id' => $user->getKey(),
            'asset' => 'BTC',
            'network' => 'main',
            'status' => 'active',
        ]);

        $node = new CustomerCustodyWalletFakeNode('xpub'.str_repeat('C', 107));
        $this->app->instance(BitcoinNode::class, $node);

        try {
            app(BitcoinCustomerCustodyWalletService::class)->ensureProvisioned($wallet);
            $this->fail('Expected customer wallet provisioning to require a master key.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('BITCOIN_CUSTOMER_WALLET_MASTER_KEY', $exception->getMessage());
        }

        $this->assertNull($wallet->fresh()->custody_wallet_name);
        $this->assertNull($node->createdWalletName);
    }
}

/**
 * Fake node exposes the same wallet-scoped method implemented by the
 * production Bitcoin Core adapter without changing the shared BitcoinNode
 * contract used by existing node integrations.
 */
class CustomerCustodyWalletFakeNode implements BitcoinNode
{
    public ?string $createdWalletName = null;
    public ?string $createdWalletMethod = null;

    public function __construct(private readonly string $xpub)
    {
    }

    public function call(string $method, array $params = [], bool $useWallet = false): mixed
    {
        if ($method === 'listwallets') {
            return [];
        }

        if ($method === 'listwalletdir') {
            return ['wallets' => []];
        }

        if ($method === 'createwallet') {
            $this->createdWalletMethod = $method;
            $this->createdWalletName = $params[0] ?? null;
            return ['name' => $this->createdWalletName, 'warnings' => []];
        }

        throw new \RuntimeException('Unexpected global Bitcoin RPC call: '.$method);
    }

    public function callForWallet(string $walletName, string $method, array $params = []): mixed
    {
        if ($method === 'getwalletinfo') {
            return [
                'walletname' => $walletName,
                'descriptors' => true,
                'private_keys_enabled' => true,
                'unlocked_until' => 0,
            ];
        }

        if ($method === 'listdescriptors') {
            return [
                'wallet_name' => $walletName,
                'descriptors' => [
                    [
                        'desc' => 'wpkh([deadbeef/84h/0h/0h]'.$this->xpub.'/0/*)#receive',
                        'active' => true,
                        'internal' => false,
                    ],
                    [
                        'desc' => 'wpkh([deadbeef/84h/0h/0h]'.$this->xpub.'/1/*)#change',
                        'active' => true,
                        'internal' => true,
                    ],
                ],
            ];
        }

        throw new \RuntimeException('Unexpected wallet Bitcoin RPC call: '.$method);
    }

    public function getBlockchainInfo(): array
    {
        return ['chain' => 'main'];
    }

    public function getWalletInfo(): array
    {
        return ['walletname' => 'custody_mainnet'];
    }

    public function getNetworkInfo(): array
    {
        return ['version' => 310100, 'subversion' => '/Satoshi:31.1.0/'];
    }
}
