<?php

namespace Tests\Feature\Bitcoin;

use App\Middleware\Contracts\Nodes\BitcoinNode;
use App\Models\BitcoinAddressGenerationAttempt;
use App\Models\BitcoinTransaction;
use App\Models\DeveloperAccount;
use App\Models\DeveloperApiKey;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletAddress;
use App\Services\Activity\ActivityLogger;
use App\Services\Bitcoin\BitcoinDepositAddressService;
use App\Services\Bitcoin\BitcoinTransactionService;
use App\Middleware\Payments\Payouts\BtcMobileMoneyExternalFundingService;
use App\Services\Ledger\LedgerService;
use App\Services\Developer\DeveloperPaymentRequestLifecycleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class BitcoinLayerOneDepositFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'bitcoin.network' => 'testnet4',
            'bitcoin.deposit_confirmations' => 1,
        ]);
    }

    private function readyUser(): User
    {
        return User::factory()->create([
            'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(),
        ]);
    }

    private function walletWithAddress(User $user, string $address = 'tb1qafrikdepositaddress'): array
    {
        $wallet = Wallet::query()->create([
            'user_id' => $user->getKey(),
            'asset' => 'BTC',
            'network' => 'testnet4',
            'status' => 'active',
        ]);

        $walletAddress = WalletAddress::query()->create([
            'wallet_id' => $wallet->id,
            'address' => $address,
            'network' => 'testnet4',
            'address_type' => 'bech32',
            'label' => 'afrik-test-address',
            'status' => 'active',
            'is_used' => false,
        ]);

        return [$wallet, $walletAddress];
    }

    private function bindScannerDependencies(
        BitcoinNode $node,
        ?callable $credit = null
    ): void {
        $ledger = Mockery::mock(LedgerService::class);
        if ($credit) {
            $ledger->shouldReceive('creditBitcoinDeposit')
                ->zeroOrMoreTimes()
                ->andReturnUsing($credit);
        }
        $this->app->instance(LedgerService::class, $ledger);

        $externalFunding = Mockery::mock(BtcMobileMoneyExternalFundingService::class);
        $externalFunding->shouldReceive('processConfirmedDeposit')->zeroOrMoreTimes();
        $this->app->instance(BtcMobileMoneyExternalFundingService::class, $externalFunding);

        $paymentRequests = Mockery::mock(DeveloperPaymentRequestLifecycleService::class);
        $paymentRequests->shouldReceive('syncForDeposit')->zeroOrMoreTimes();
        $this->app->instance(DeveloperPaymentRequestLifecycleService::class, $paymentRequests);

        $this->app->instance(BitcoinNode::class, $node);
    }

    public function test_customer_receiving_address_is_reused_until_it_is_used_then_rotated(): void
    {
        $user = $this->readyUser();
        $node = Mockery::mock(BitcoinNode::class);
        $node->shouldReceive('getBlockchainInfo')->times(3)->andReturn(['chain' => 'testnet4']);
        $node->shouldReceive('call')->once()->with('listlabels', [], true)->andReturn([]);
        $node->shouldReceive('call')->once()->withArgs(fn ($method, $params = [], $useWallet = false) => $method === 'getnewaddress')
            ->andReturn('tb1qfirstgeneratedaddress');
        $node->shouldReceive('call')->once()->with('getaddressinfo', ['tb1qfirstgeneratedaddress'], true)
            ->andReturn([
                'ismine' => true,
                'address' => 'tb1qfirstgeneratedaddress',
                'scriptPubKey' => '0014testscript',
            ]);

        $service = new BitcoinDepositAddressService($node, app(ActivityLogger::class));
        $first = $service->getOrCreateAddress($user);
        $same = $service->getOrCreateAddress($user);

        $this->assertSame($first->id, $same->id);
        $this->assertSame('tb1qfirstgeneratedaddress', $same->address);

        $first->update(['is_used' => true]);

        $node->shouldReceive('call')->once()->with('listlabels', [], true)->andReturn([]);
        $node->shouldReceive('call')->once()->withArgs(fn ($method, $params = [], $useWallet = false) => $method === 'getnewaddress')
            ->andReturn('tb1qsecondgeneratedaddress');
        $node->shouldReceive('call')->once()->with('getaddressinfo', ['tb1qsecondgeneratedaddress'], true)
            ->andReturn([
                'ismine' => true,
                'address' => 'tb1qsecondgeneratedaddress',
                'scriptPubKey' => '0014secondscript',
            ]);

        $second = $service->getOrCreateAddress($user);

        $this->assertNotSame($first->id, $second->id);
        $this->assertSame('inactive', $first->fresh()->status);
        $this->assertSame('active', $second->fresh()->status);
    }


    public function test_developer_network_argument_overrides_global_wallet_default_for_address_generation(): void
    {
        $user = $this->readyUser();
        config(['bitcoin.network' => 'main']);

        $node = Mockery::mock(BitcoinNode::class);
        $node->shouldReceive('getBlockchainInfo')->once()->andReturn(['chain' => 'testnet4']);
        $node->shouldReceive('call')->once()->with('listlabels', [], true)->andReturn([]);
        $node->shouldReceive('call')->once()->withArgs(fn ($method, $params = [], $useWallet = false) => $method === 'getnewaddress' && $useWallet === true)
            ->andReturn('tb1qnetworkboundaddress');
        $node->shouldReceive('call')->once()->with('getaddressinfo', ['tb1qnetworkboundaddress'], true)
            ->andReturn([
                'ismine' => true,
                'address' => 'tb1qnetworkboundaddress',
                'scriptPubKey' => '0014networkboundscript',
            ]);

        $service = new BitcoinDepositAddressService($node, app(ActivityLogger::class));
        $address = $service->getOrCreateAddress($user, null, 'testnet4');

        $this->assertSame('testnet4', $address->network);
        $this->assertSame('testnet4', $address->wallet->network);
        $this->assertSame('tb1qnetworkboundaddress', $address->address);
    }

    public function test_general_wallet_address_generation_does_not_reuse_dedicated_payment_addresses(): void
    {
        $user = $this->readyUser();
        $wallet = Wallet::query()->create([
            'user_id' => $user->getKey(),
            'asset' => 'BTC',
            'network' => 'testnet4',
            'status' => 'active',
        ]);
        WalletAddress::query()->create([
            'wallet_id' => $wallet->id,
            'address' => 'tb1qdeveloperpaymentrequestaddress',
            'network' => 'testnet4',
            'address_type' => 'bech32',
            'label' => 'afrik-payment-request-123',
            'status' => 'active',
            'is_used' => false,
        ]);

        $node = Mockery::mock(BitcoinNode::class);
        $node->shouldReceive('getBlockchainInfo')->once()->andReturn(['chain' => 'testnet4']);
        $node->shouldReceive('call')->once()->with('listlabels', [], true)->andReturn([]);
        $node->shouldReceive('call')->once()->withArgs(fn ($method, $params = [], $useWallet = false) => $method === 'getnewaddress')
            ->andReturn('tb1qgeneralwalletaddress');
        $node->shouldReceive('call')->once()->with('getaddressinfo', ['tb1qgeneralwalletaddress'], true)
            ->andReturn([
                'ismine' => true,
                'address' => 'tb1qgeneralwalletaddress',
                'scriptPubKey' => '0014generalscript',
            ]);

        $service = new BitcoinDepositAddressService($node, app(ActivityLogger::class));
        $address = $service->getOrCreateAddress($user);

        $this->assertSame('tb1qgeneralwalletaddress', $address->address);
        $this->assertSame('active', WalletAddress::query()
            ->where('address', 'tb1qdeveloperpaymentrequestaddress')
            ->value('status'));
    }

    public function test_interrupted_address_generation_recovers_existing_node_address_by_label(): void
    {
        $user = $this->readyUser();
        $wallet = Wallet::query()->create([
            'user_id' => $user->getKey(),
            'asset' => 'BTC',
            'network' => 'testnet4',
            'status' => 'active',
        ]);
        $attempt = BitcoinAddressGenerationAttempt::query()->create([
            'wallet_id' => $wallet->id,
            'user_id' => $user->getKey(),
            'network' => 'testnet4',
            'label' => 'afrik-user-recovery-label',
            'status' => 'pending',
        ]);

        $node = Mockery::mock(BitcoinNode::class);
        $node->shouldReceive('getBlockchainInfo')->once()->andReturn(['chain' => 'testnet4']);
        $node->shouldReceive('call')->once()->with('listlabels', [], true)
            ->andReturn([$attempt->label]);
        $node->shouldReceive('call')->once()->with('getaddressesbylabel', [$attempt->label], true)
            ->andReturn(['tb1qrecoveredaddress' => ['purpose' => 'receive']]);
        $node->shouldReceive('call')->once()->with('getaddressinfo', ['tb1qrecoveredaddress'], true)
            ->andReturn([
                'ismine' => true,
                'address' => 'tb1qrecoveredaddress',
                'scriptPubKey' => '0014recoveredscript',
            ]);
        $node->shouldNotReceive('call')->withArgs(fn ($method, $params = [], $useWallet = false) => $method === 'getnewaddress');

        $service = new BitcoinDepositAddressService($node, app(ActivityLogger::class));
        $address = $service->getOrCreateAddress($user);

        $this->assertSame('tb1qrecoveredaddress', $address->address);
        $this->assertSame('recorded', $attempt->fresh()->status);
        $this->assertSame('tb1qrecoveredaddress', $attempt->fresh()->address);
    }


    public function test_customer_wallet_address_api_uses_the_shared_address_service_without_requiring_kyc(): void
    {
        $user = $this->readyUser();
        $plainToken = 'customer-address-api-token';
        $user->forceFill([
            'api_token_hash' => hash('sha256', $plainToken),
            'api_token_expires_at' => now()->addHour(),
        ])->save();

        $address = new WalletAddress([
            'address' => 'tb1qcustomerapiaddress',
            'network' => 'testnet4',
            'address_type' => 'bech32',
            'status' => 'active',
        ]);

        $service = Mockery::mock(BitcoinDepositAddressService::class);
        $service->shouldReceive('getOrCreateAddress')->once()->andReturn($address);
        $this->app->instance(BitcoinDepositAddressService::class, $service);

        $this->withToken($plainToken)
            ->postJson('/api/wallet/address')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.address', 'tb1qcustomerapiaddress')
            ->assertJsonPath('data.network', 'testnet4');
    }

    public function test_developer_wallet_address_api_uses_the_shared_address_service(): void
    {
        $user = $this->readyUser();
        DeveloperAccount::query()->create([
            'user_id' => $user->getKey(),
            'status' => DeveloperAccount::STATUS_ACTIVE,
            'activated_at' => now(),
            'live_access_status' => DeveloperAccount::LIVE_NOT_REQUESTED,
        ]);

        $secret = bin2hex(random_bytes(32));
        $prefix = 'afrik_test_' . strtoupper(bin2hex(random_bytes(5)));
        DeveloperApiKey::query()->create([
            'user_id' => $user->getKey(),
            'name' => 'Layer 1 receiving test',
            'key_prefix' => $prefix,
            'secret_hash' => hash('sha256', $secret),
            'network' => 'testnet4',
            'scopes' => ['wallet:receive'],
            'expires_at' => now()->addDay(),
        ]);

        $address = new WalletAddress([
            'address' => 'tb1qdeveloperapiaddress',
            'network' => 'testnet4',
            'address_type' => 'bech32',
            'status' => 'active',
        ]);

        // A sandbox key must select Testnet4 even when the global customer
        // wallet default is Mainnet. This guards against cross-network address
        // generation through the developer API.
        config(['bitcoin.network' => 'main']);
        $service = Mockery::mock(BitcoinDepositAddressService::class);
        $service->shouldReceive('getOrCreateAddress')
            ->once()
            ->withArgs(fn ($receivedUser, $appId, $network) => $receivedUser instanceof User && $appId === null && $network === 'testnet4')
            ->andReturn($address);
        $this->app->instance(BitcoinDepositAddressService::class, $service);

        $this->withToken($prefix . '.' . $secret)
            ->postJson('/api/v1/wallet/address')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.address', 'tb1qdeveloperapiaddress')
            ->assertJsonPath('data.network', 'testnet4');
    }

    public function test_first_seen_confirmed_deposit_is_credited_once_and_duplicate_scans_do_not_duplicate_it(): void
    {
        $user = $this->readyUser();
        [$wallet, $address] = $this->walletWithAddress($user);
        $entry = [
            'category' => 'receive',
            'txid' => str_repeat('a', 64),
            'vout' => 1,
            'address' => $address->address,
            'amount' => 0.00123456,
            'confirmations' => 1,
            'blockhash' => str_repeat('b', 64),
            'blockheight' => 100,
        ];

        $node = Mockery::mock(BitcoinNode::class);
        $node->shouldReceive('getBlockchainInfo')->twice()->andReturn([
            'chain' => 'testnet4',
            'blocks' => 100,
        ]);
        $node->shouldReceive('call')->twice()->withArgs(fn ($method, $params = [], $useWallet = false) => $method === 'listsinceblock')
            ->andReturn([
                'transactions' => [$entry],
                'removed' => [],
                'lastblock' => str_repeat('c', 64),
            ]);

        $creditCalls = 0;
        $this->bindScannerDependencies($node, function (BitcoinTransaction $deposit) use (&$creditCalls): bool {
            $creditCalls++;
            $deposit->update([
                'status' => 'credited',
                'credited_at' => now(),
            ]);
            return true;
        });

        $service = app(BitcoinTransactionService::class);
        $service->scanDeposits();
        $service->scanDeposits();

        $this->assertSame(1, $creditCalls);
        $this->assertDatabaseCount('bitcoin_transactions', 1);
        $deposit = BitcoinTransaction::query()->firstOrFail();
        $this->assertSame(123456, $deposit->amount_sats);
        $this->assertSame('credited', $deposit->status);
        $this->assertNotNull($deposit->credited_at);
        $this->assertSame($wallet->id, $deposit->wallet_id);
    }

    public function test_pending_deposit_is_refreshed_and_credited_when_confirmation_threshold_is_reached(): void
    {
        $user = $this->readyUser();
        [, $address] = $this->walletWithAddress($user);
        $txid = str_repeat('d', 64);
        $entry = [
            'category' => 'receive',
            'txid' => $txid,
            'vout' => 0,
            'address' => $address->address,
            'amount' => 0.00000001,
            'confirmations' => 0,
        ];

        $node = Mockery::mock(BitcoinNode::class);
        $node->shouldReceive('getBlockchainInfo')->twice()->andReturn([
            'chain' => 'testnet4',
            'blocks' => 101,
        ]);
        $node->shouldReceive('call')->once()->withArgs(fn ($method, $params = [], $useWallet = false) => $method === 'listsinceblock')
            ->andReturn([
                'transactions' => [$entry],
                'removed' => [],
                'lastblock' => str_repeat('e', 64),
            ]);
        $node->shouldReceive('call')->once()->withArgs(fn ($method, $params = [], $useWallet = false) => $method === 'listsinceblock')
            ->andReturn([
                'transactions' => [],
                'removed' => [],
                'lastblock' => str_repeat('f', 64),
            ]);
        $node->shouldReceive('call')->twice()->with('gettransaction', [$txid, true], true)
            ->andReturn(
                [
                    'confirmations' => 0,
                    'details' => [[
                        'category' => 'receive',
                        'vout' => 0,
                        'address' => $address->address,
                        'amount' => 0.00000001,
                    ]],
                ],
                [
                    'confirmations' => 1,
                    'blockhash' => str_repeat('1', 64),
                    'blockheight' => 101,
                    'details' => [[
                        'category' => 'receive',
                        'vout' => 0,
                        'address' => $address->address,
                        'amount' => 0.00000001,
                    ]],
                ]
            );

        $creditCalls = 0;
        $this->bindScannerDependencies($node, function (BitcoinTransaction $deposit) use (&$creditCalls): bool {
            $creditCalls++;
            $deposit->update([
                'status' => 'credited',
                'credited_at' => now(),
            ]);
            return true;
        });

        $service = app(BitcoinTransactionService::class);
        $first = $service->scanDeposits();
        $second = $service->scanDeposits();

        $this->assertSame(0, $first['credited']);
        $this->assertSame(1, $second['credited']);
        $this->assertSame(1, $creditCalls);
        $this->assertSame(1, BitcoinTransaction::query()->count());
        $this->assertSame(1, BitcoinTransaction::query()->firstOrFail()->amount_sats);
    }

    public function test_removed_confirmed_deposit_is_flagged_for_reorganisation_review_without_automatic_reversal(): void
    {
        $user = $this->readyUser();
        [, $address] = $this->walletWithAddress($user);
        $txid = str_repeat('9', 64);
        $entry = [
            'category' => 'receive',
            'txid' => $txid,
            'vout' => 0,
            'address' => $address->address,
            'amount' => 0.0001,
            'confirmations' => 1,
        ];

        $node = Mockery::mock(BitcoinNode::class);
        $node->shouldReceive('getBlockchainInfo')->twice()->andReturn([
            'chain' => 'testnet4',
            'blocks' => 102,
        ]);
        $node->shouldReceive('call')->once()->withArgs(fn ($method, $params = [], $useWallet = false) => $method === 'listsinceblock')
            ->andReturn([
                'transactions' => [$entry],
                'removed' => [],
                'lastblock' => str_repeat('2', 64),
            ]);
        $node->shouldReceive('call')->once()->withArgs(fn ($method, $params = [], $useWallet = false) => $method === 'listsinceblock')
            ->andReturn([
                'transactions' => [],
                'removed' => [[
                    'category' => 'receive',
                    'txid' => $txid,
                    'vout' => 0,
                ]],
                'lastblock' => str_repeat('3', 64),
            ]);

        $this->bindScannerDependencies($node, function (BitcoinTransaction $deposit): bool {
            $deposit->update([
                'status' => 'credited',
                'credited_at' => now(),
            ]);
            return true;
        });

        $service = app(BitcoinTransactionService::class);
        $service->scanDeposits();
        $service->scanDeposits();

        $deposit = BitcoinTransaction::query()->firstOrFail();
        $this->assertSame('reorg_review', $deposit->status);
        $this->assertNotNull($deposit->credited_at);
        $this->assertSame(0, $deposit->confirmations);
    }

    public function test_multiple_outputs_from_one_transaction_are_recorded_and_credited_independently(): void
    {
        $user = $this->readyUser();
        [, $address] = $this->walletWithAddress($user);
        $txid = str_repeat('a', 64);
        $entries = [
            [
                'category' => 'receive',
                'txid' => $txid,
                'vout' => 0,
                'address' => $address->address,
                'amount' => 0.0001,
                'confirmations' => 1,
            ],
            [
                'category' => 'receive',
                'txid' => $txid,
                'vout' => 1,
                'address' => $address->address,
                'amount' => 0.0002,
                'confirmations' => 1,
            ],
        ];

        $node = Mockery::mock(BitcoinNode::class);
        $node->shouldReceive('getBlockchainInfo')->once()->andReturn([
            'chain' => 'testnet4',
            'blocks' => 150,
        ]);
        $node->shouldReceive('call')->once()
            ->withArgs(fn ($method, $params = [], $useWallet = false) => $method === 'listsinceblock')
            ->andReturn([
                'transactions' => $entries,
                'removed' => [],
                'lastblock' => str_repeat('b', 64),
            ]);

        $creditCalls = 0;
        $this->bindScannerDependencies($node, function (BitcoinTransaction $deposit) use (&$creditCalls): bool {
            $creditCalls++;
            $deposit->update([
                'status' => 'credited',
                'credited_at' => now(),
            ]);
            return true;
        });

        $result = app(BitcoinTransactionService::class)->scanDeposits();

        $this->assertSame(2, $result['credited']);
        $this->assertSame(2, $creditCalls);
        $this->assertDatabaseCount('bitcoin_transactions', 2);
        $this->assertDatabaseHas('bitcoin_transactions', [
            'network' => 'testnet4',
            'txid' => $txid,
            'vout' => 0,
            'amount_sats' => 10000,
        ]);
        $this->assertDatabaseHas('bitcoin_transactions', [
            'network' => 'testnet4',
            'txid' => $txid,
            'vout' => 1,
            'amount_sats' => 20000,
        ]);
    }

    public function test_rpc_failure_keeps_generation_attempt_pending_and_records_error(): void
    {
        $user = $this->readyUser();
        $node = Mockery::mock(BitcoinNode::class);
        $node->shouldReceive('getBlockchainInfo')->once()->andReturn(['chain' => 'testnet4']);
        $node->shouldReceive('call')->once()->with('listlabels', [], true)->andReturn([]);
        $node->shouldReceive('call')->once()
            ->withArgs(fn ($method, $params = [], $useWallet = false) => $method === 'getnewaddress')
            ->andThrow(new \RuntimeException('Bitcoin Core RPC unavailable.'));

        $service = new BitcoinDepositAddressService($node, app(ActivityLogger::class));
        try {
            $service->getOrCreateAddress($user);
            $this->fail('Expected address generation to fail.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Bitcoin Core RPC unavailable.', $exception->getMessage());
        }

        $attempt = BitcoinAddressGenerationAttempt::query()->firstOrFail();
        $this->assertSame('pending', $attempt->status);
        $this->assertStringContainsString('RPC unavailable', $attempt->last_error);
        $this->assertNull($attempt->address);
    }

    public function test_existing_label_without_an_address_stops_for_manual_reconciliation(): void
    {
        $user = $this->readyUser();
        $wallet = Wallet::query()->create([
            'user_id' => $user->getKey(),
            'asset' => 'BTC',
            'network' => 'testnet4',
            'status' => 'active',
        ]);
        $attempt = BitcoinAddressGenerationAttempt::query()->create([
            'wallet_id' => $wallet->id,
            'user_id' => $user->getKey(),
            'network' => 'testnet4',
            'label' => 'afrik-user-empty-label',
            'status' => 'pending',
        ]);

        $node = Mockery::mock(BitcoinNode::class);
        $node->shouldReceive('getBlockchainInfo')->once()->andReturn(['chain' => 'testnet4']);
        $node->shouldReceive('call')->once()->with('listlabels', [], true)
            ->andReturn([$attempt->label]);
        $node->shouldReceive('call')->once()->with('getaddressesbylabel', [$attempt->label], true)
            ->andReturn([]);
        $node->shouldNotReceive('call')->withArgs(
            fn ($method, $params = [], $useWallet = false) => $method === 'getnewaddress'
        );

        $service = new BitcoinDepositAddressService($node, app(ActivityLogger::class));
        try {
            $service->getOrCreateAddress($user);
            $this->fail('Expected inconsistent label state to fail.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Manual reconciliation', $exception->getMessage());
        }

        $this->assertSame('pending', $attempt->fresh()->status);
        $this->assertStringContainsString('no address was returned', $attempt->fresh()->last_error);
    }

    public function test_multiple_addresses_under_generation_label_require_manual_reconciliation(): void
    {
        $user = $this->readyUser();
        $wallet = Wallet::query()->create([
            'user_id' => $user->getKey(),
            'asset' => 'BTC',
            'network' => 'testnet4',
            'status' => 'active',
        ]);
        $attempt = BitcoinAddressGenerationAttempt::query()->create([
            'wallet_id' => $wallet->id,
            'user_id' => $user->getKey(),
            'network' => 'testnet4',
            'label' => 'afrik-user-multiple-label',
            'status' => 'pending',
        ]);

        $node = Mockery::mock(BitcoinNode::class);
        $node->shouldReceive('getBlockchainInfo')->once()->andReturn(['chain' => 'testnet4']);
        $node->shouldReceive('call')->once()->with('listlabels', [], true)
            ->andReturn([$attempt->label]);
        $node->shouldReceive('call')->once()->with('getaddressesbylabel', [$attempt->label], true)
            ->andReturn([
                'tb1qfirstlabelledaddress' => ['purpose' => 'receive'],
                'tb1qsecondlabelledaddress' => ['purpose' => 'receive'],
            ]);
        $node->shouldNotReceive('call')->withArgs(
            fn ($method, $params = [], $useWallet = false) => $method === 'getnewaddress'
        );

        $service = new BitcoinDepositAddressService($node, app(ActivityLogger::class));
        try {
            $service->getOrCreateAddress($user);
            $this->fail('Expected ambiguous label state to fail.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Multiple Bitcoin addresses', $exception->getMessage());
        }

        $this->assertSame('pending', $attempt->fresh()->status);
        $this->assertStringContainsString('Multiple Bitcoin addresses', $attempt->fresh()->last_error);
        $this->assertSame(0, WalletAddress::query()->count());
    }

    public function test_retry_recovers_original_address_and_clears_previous_generation_error(): void
    {
        $user = $this->readyUser();
        $node = Mockery::mock(BitcoinNode::class);
        $node->shouldReceive('getBlockchainInfo')->twice()->andReturn(['chain' => 'testnet4']);
        $generatedLabel = null;
        $node->shouldReceive('call')->twice()->with('listlabels', [], true)
            ->andReturnUsing(function () use (&$generatedLabel) {
                return $generatedLabel === null ? [] : [$generatedLabel];
            });
        $node->shouldReceive('call')->once()
            ->withArgs(function ($method, $params = [], $useWallet = false) use (&$generatedLabel) {
                if ($method !== 'getnewaddress') {
                    return false;
                }

                $generatedLabel = $params[0] ?? null;
                return true;
            })
            ->andThrow(new \RuntimeException('Temporary RPC timeout.'));
        $node->shouldReceive('call')->once()
            ->withArgs(function ($method, $params = [], $useWallet = false) use (&$generatedLabel) {
                return $method === 'getaddressesbylabel'
                    && ($params[0] ?? null) === $generatedLabel;
            })
            ->andReturn(['tb1qoriginalrecoveredaddress' => ['purpose' => 'receive']]);
        $node->shouldReceive('call')->once()->with('getaddressinfo', ['tb1qoriginalrecoveredaddress'], true)
            ->andReturn([
                'ismine' => true,
                'address' => 'tb1qoriginalrecoveredaddress',
                'scriptPubKey' => '0014retryrecoveredscript',
            ]);
        $service = new BitcoinDepositAddressService($node, app(ActivityLogger::class));
        try {
            $service->getOrCreateAddress($user);
            $this->fail('Expected first address generation attempt to fail.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Temporary RPC timeout.', $exception->getMessage());
        }

        $attempt = BitcoinAddressGenerationAttempt::query()->firstOrFail();
        $this->assertNotNull($attempt->last_error);

        $address = $service->getOrCreateAddress($user);

        $this->assertSame('tb1qoriginalrecoveredaddress', $address->address);
        $this->assertSame('recorded', $attempt->fresh()->status);
        $this->assertSame('tb1qoriginalrecoveredaddress', $attempt->fresh()->address);
        $this->assertNull($attempt->fresh()->last_error);
    }

}
