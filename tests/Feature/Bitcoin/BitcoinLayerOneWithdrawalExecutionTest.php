<?php

namespace Tests\Feature\Bitcoin;

use App\Middleware\Contracts\Nodes\BitcoinNode;
use App\Models\BitcoinPayout;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerTransaction;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Activity\ActivityLogger;
use App\Services\Bitcoin\BitcoinPayoutExecutionService;
use App\Services\Developer\DeveloperWebhookEventDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class BitcoinLayerOneWithdrawalExecutionTest extends TestCase
{
    use RefreshDatabase;

    private const RECIPIENT = 'tb1qbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const TXID = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const RAW_TRANSACTION = '01000000';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cache.default' => 'database',
            'bitcoin.enabled' => true,
            'bitcoin.network' => 'testnet4',
            'bitcoin.wallet' => 'afrik-test-wallet',
            'bitcoin.payouts.enabled' => true,
            'bitcoin.payouts.broadcast_enabled' => true,
            'bitcoin.payouts.execution_hold' => false,
            'bitcoin.payouts.max_fee_sats' => 50000,
            'bitcoin.payouts.min_confirmations' => 1,
        ]);
    }

    public function test_execution_is_blocked_by_the_default_execution_hold(): void
    {
        $payout = $this->authorizedPayout();
        config(['bitcoin.payouts.execution_hold' => true]);

        $rpc = Mockery::mock(BitcoinNode::class);
        $rpc->shouldNotReceive('call');

        $service = $this->service($rpc);

        try {
            $service->execute($payout);
            $this->fail('Execution should have been blocked by the hold.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('on hold', $exception->getMessage());
        }

        $this->assertSame(BitcoinPayout::STATUS_AUTHORIZED, $payout->fresh()->status);
        $this->assertNull($payout->fresh()->broadcast_attempted_at);
    }

    public function test_execution_refuses_an_authorized_payout_without_an_active_reservation(): void
    {
        $payout = $this->authorizedPayout(['reserved_at' => null]);
        $rpc = Mockery::mock(BitcoinNode::class);
        $rpc->shouldNotReceive('call');

        try {
            $this->service($rpc)->execute($payout);
            $this->fail('An unreserved payout must not execute.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('active balance reservation', $exception->getMessage());
        }

        $this->assertSame(BitcoinPayout::STATUS_AUTHORIZED, $payout->fresh()->status);
    }

    public function test_successful_execution_persists_the_transaction_and_posts_one_balanced_ledger_journal(): void
    {
        $payout = $this->authorizedPayout();
        $this->createLedgerAccounts($payout);
        $rpc = $this->executionRpc();

        $result = $this->service($rpc)->execute($payout);

        $fresh = $payout->fresh();
        $this->assertSame(BitcoinPayout::STATUS_BROADCAST, $fresh->status);
        $this->assertSame(self::TXID, $fresh->txid);
        $this->assertSame(self::RAW_TRANSACTION, $fresh->signed_transaction_hex);
        $this->assertNotNull($fresh->transaction_prepared_at);
        $this->assertNotNull($fresh->broadcast_attempted_at);
        $this->assertNotNull($fresh->broadcast_at);
        $this->assertNotNull($fresh->ledger_posted_at);
        $this->assertSame(200, (int) $fresh->fee_sats);
        $this->assertSame(100200, (int) $fresh->total_debit_sats);
        $this->assertSame(BitcoinPayout::STATUS_BROADCAST, $result->status);

        $journal = LedgerTransaction::query()
            ->where('reference', 'bitcoin-payout:testnet4:'.$fresh->reference)
            ->firstOrFail();

        $entries = LedgerEntry::query()
            ->where('ledger_transaction_id', $journal->id)
            ->get();

        $this->assertCount(2, $entries);
        $this->assertSame(100200, (int) $entries->firstWhere('direction', 'debit')->amount_sats);
        $this->assertSame(100200, (int) $entries->firstWhere('direction', 'credit')->amount_sats);

        // A retry must validate and reuse the existing journal, not duplicate it.
        $this->service(Mockery::mock(BitcoinNode::class))
            ->settle($fresh);

        $this->assertSame(1, LedgerTransaction::query()
            ->where('reference', 'bitcoin-payout:testnet4:'.$fresh->reference)
            ->count());
        $this->assertSame(2, LedgerEntry::query()
            ->where('ledger_transaction_id', $journal->id)
            ->count());
    }

    public function test_recovery_reuses_the_exact_persisted_signed_transaction_without_creating_a_new_psbt(): void
    {
        $payout = $this->preparedPayout();
        $this->createLedgerAccounts($payout);
        $calls = [];
        $rpc = $this->executionRpc(null, $calls);

        $result = $this->service($rpc)->recover($payout);

        $fresh = $payout->fresh();
        $this->assertSame(BitcoinPayout::STATUS_BROADCAST, $fresh->status);
        $this->assertSame(self::TXID, $fresh->txid);
        $this->assertSame(self::RAW_TRANSACTION, $fresh->signed_transaction_hex);
        $this->assertNotNull($fresh->ledger_posted_at);
        $this->assertSame(BitcoinPayout::STATUS_BROADCAST, $result->status);
        $this->assertContains('decoderawtransaction', $calls);
        $this->assertContains('testmempoolaccept', $calls);
        $this->assertContains('sendrawtransaction', $calls);
        $this->assertNotContains('walletcreatefundedpsbt', $calls);
        $this->assertNotContains('walletprocesspsbt', $calls);
        $this->assertNotContains('finalizepsbt', $calls);
    }

    public function test_already_known_mempool_rejection_keeps_the_reservation_and_requires_reconciliation(): void
    {
        $payout = $this->authorizedPayout();
        $calls = [];
        $rpc = $this->executionRpc('txn-already-in-mempool', $calls);

        try {
            $this->service($rpc)->execute($payout);
            $this->fail('An already-known transaction must be held for reconciliation.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('already known', strtolower($exception->getMessage()));
        }

        $fresh = $payout->fresh();
        $this->assertSame(BitcoinPayout::STATUS_BROADCAST_UNKNOWN, $fresh->status);
        $this->assertNotNull($fresh->signed_transaction_hex);
        $this->assertNotNull($fresh->txid);
        $this->assertNull($fresh->broadcast_attempted_at, 'Preflight must not fabricate a sendrawtransaction attempt.');
        $this->assertNull($fresh->reservation_released_at);
        $this->assertTrue($fresh->hasActiveReservation());
        $this->assertSame('initial_preflight', $fresh->metadata['broadcast_uncertainty']['source'] ?? null);
        $this->assertNotContains('sendrawtransaction', $calls);
    }

    public function test_uncertain_broadcast_keeps_the_exact_signed_transaction_and_reservation(): void
    {
        $payout = $this->authorizedPayout();
        $calls = null;
        $rpc = $this->executionRpc(null, $calls, true);

        try {
            $this->service($rpc)->execute($payout);
            $this->fail('The simulated broadcast timeout should be surfaced.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('uncertain', strtolower($exception->getMessage()));
        }

        $fresh = $payout->fresh();
        $this->assertSame(BitcoinPayout::STATUS_BROADCAST_UNKNOWN, $fresh->status);
        $this->assertSame(self::TXID, $fresh->txid);
        $this->assertSame(self::RAW_TRANSACTION, $fresh->signed_transaction_hex);
        $this->assertNotNull($fresh->broadcast_attempted_at);
        $this->assertNull($fresh->reservation_released_at);
        $this->assertTrue($fresh->hasActiveReservation());
    }

    public function test_definitive_mempool_rejection_fails_before_broadcast_and_releases_the_reservation(): void
    {
        $payout = $this->authorizedPayout();
        $calls = [];
        $rpc = $this->executionRpc('min relay fee not met', $calls);

        try {
            $this->service($rpc)->execute($payout);
            $this->fail('The mempool rejection should fail the payout.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('rejected', strtolower($exception->getMessage()));
        }

        $fresh = $payout->fresh();
        $this->assertSame(BitcoinPayout::STATUS_FAILED, $fresh->status);
        $this->assertNotNull($fresh->reservation_released_at);
        $this->assertNull($fresh->broadcast_attempted_at);
        $this->assertNotContains('sendrawtransaction', $calls);
    }

    public function test_actual_fee_above_user_approved_fee_fails_before_signing_or_broadcast(): void
    {
        $payout = $this->authorizedPayout(['fee_sats' => 500, 'total_debit_sats' => 100500]);
        $rpc = Mockery::mock(BitcoinNode::class);
        $rpc->shouldReceive('getBlockchainInfo')
            ->once()
            ->andReturn(['chain' => 'testnet4']);
        $rpc->shouldReceive('call')->with('validateaddress', [self::RECIPIENT], true)->once()->andReturn(['isvalid' => true]);
        $rpc->shouldReceive('call')->with('walletcreatefundedpsbt', Mockery::type('array'), true)->once()->andReturn([
            'psbt' => 'funded-psbt',
            'fee' => 0.00000600,
        ]);
        $rpc->shouldNotReceive('call')->with('sendrawtransaction', Mockery::any(), Mockery::any());

        try {
            $this->service($rpc)->execute($payout);
            $this->fail('An actual fee above the approved fee must be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('exceeds the approved', $exception->getMessage());
        }

        $fresh = $payout->fresh();
        $this->assertSame(BitcoinPayout::STATUS_FAILED, $fresh->status);
        $this->assertNull($fresh->signed_transaction_hex);
        $this->assertNotNull($fresh->reservation_released_at);
    }

    public function test_execution_stops_when_the_connected_node_is_on_the_wrong_network(): void
    {
        $payout = $this->authorizedPayout();
        $rpc = Mockery::mock(BitcoinNode::class);
        $rpc->shouldReceive('getBlockchainInfo')
            ->once()
            ->andReturn(['chain' => 'main']);
        $rpc->shouldNotReceive('call');

        try {
            $this->service($rpc)->execute($payout);
            $this->fail('Execution must stop when the connected node network does not match.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('different network', $exception->getMessage());
        }

        $fresh = $payout->fresh();
        $this->assertSame(BitcoinPayout::STATUS_FAILED, $fresh->status);
        $this->assertNotNull($fresh->reservation_released_at);
        $this->assertNull($fresh->broadcast_attempted_at);
    }

    public function test_recovery_releases_a_queued_prepared_payout_after_definitive_mempool_rejection(): void
    {
        $payout = $this->preparedPayout();
        $calls = [];
        $rpc = $this->executionRpc('min relay fee not met', $calls);

        try {
            $this->service($rpc)->recover($payout);
            $this->fail('A definitive pre-broadcast rejection should fail the queued payout.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('min relay fee', strtolower($exception->getMessage()));
        }

        $fresh = $payout->fresh();
        $this->assertSame(BitcoinPayout::STATUS_FAILED, $fresh->status);
        $this->assertNotNull($fresh->reservation_released_at);
        $this->assertNull($fresh->broadcast_attempted_at);
        $this->assertNotContains('sendrawtransaction', $calls);
    }

    public function test_confirmed_payout_missing_from_mempool_is_persistently_flagged_for_reorg_review(): void
    {
        $payout = $this->preparedPayout([
            'status' => BitcoinPayout::STATUS_CONFIRMED,
            'broadcast_attempted_at' => now(),
            'broadcast_at' => now(),
            'confirmed_at' => now(),
            'confirmations' => 6,
            'ledger_posted_at' => now(),
        ]);

        $rpc = Mockery::mock(BitcoinNode::class);
        $rpc->shouldReceive('getBlockchainInfo')
            ->once()
            ->andReturn(['chain' => 'testnet4']);
        $rpc->shouldReceive('call')->with('decoderawtransaction', [self::RAW_TRANSACTION])->once()->andReturn([
            'txid' => self::TXID,
            'vout' => [[
                'value' => 0.001,
                'scriptPubKey' => ['address' => self::RECIPIENT],
            ]],
        ]);
        $rpc->shouldReceive('call')->with('gettransaction', [self::TXID, true], true)->once()->andReturn([
            'txid' => self::TXID,
            'confirmations' => 0,
        ]);
        $rpc->shouldReceive('call')->with('getmempoolentry', [self::TXID])->once()
            ->andThrow(new RuntimeException('Bitcoin RPC error (-5): Transaction not in mempool'));

        $result = $this->service($rpc)->reconcile($payout);
        $fresh = $payout->fresh();

        $this->assertSame(BitcoinPayout::STATUS_CONFIRMED, $fresh->status);
        $this->assertSame(0, $fresh->confirmations);
        $this->assertTrue($fresh->metadata['confirmation_reorg_review']['requires_manual_review'] ?? false);
        $this->assertSame(0, $fresh->metadata['confirmation_reorg_review']['reported_confirmations'] ?? null);
        $this->assertSame(BitcoinPayout::STATUS_CONFIRMED, $result->status);
        $this->assertNotNull($fresh->ledger_posted_at);
        $this->assertNull($fresh->reservation_released_at);
    }

    public function test_negative_confirmations_are_persisted_as_a_conflict_review(): void
    {
        $payout = $this->preparedPayout([
            'status' => BitcoinPayout::STATUS_BROADCAST,
            'broadcast_attempted_at' => now(),
            'broadcast_at' => now(),
            'confirmations' => 2,
        ]);

        $rpc = Mockery::mock(BitcoinNode::class);
        $rpc->shouldReceive('getBlockchainInfo')
            ->once()
            ->andReturn(['chain' => 'testnet4']);
        $rpc->shouldReceive('call')->with('decoderawtransaction', [self::RAW_TRANSACTION])->once()->andReturn([
            'txid' => self::TXID,
            'vout' => [[
                'value' => 0.001,
                'scriptPubKey' => ['address' => self::RECIPIENT],
            ]],
        ]);
        $rpc->shouldReceive('call')->with('gettransaction', [self::TXID, true], true)->once()->andReturn([
            'txid' => self::TXID,
            'confirmations' => -1,
        ]);
        $rpc->shouldNotReceive('call')->with('getmempoolentry', Mockery::any());

        $this->service($rpc)->reconcile($payout);
        $fresh = $payout->fresh();

        $this->assertSame(BitcoinPayout::STATUS_BROADCAST, $fresh->status);
        $this->assertSame(2, $fresh->confirmations, 'Negative values must not be written to the unsigned confirmations column.');
        $this->assertTrue($fresh->metadata['broadcast_conflict_review']['requires_manual_review'] ?? false);
        $this->assertSame(-1, $fresh->metadata['broadcast_conflict_review']['reported_confirmations'] ?? null);
    }

    public function test_reconciliation_refuses_to_query_a_node_on_the_wrong_network(): void
    {
        $payout = $this->preparedPayout([
            'status' => BitcoinPayout::STATUS_BROADCAST,
            'broadcast_attempted_at' => now(),
            'broadcast_at' => now(),
        ]);

        $rpc = Mockery::mock(BitcoinNode::class);
        $rpc->shouldReceive('getBlockchainInfo')
            ->once()
            ->andReturn(['chain' => 'main']);
        $rpc->shouldNotReceive('call');

        try {
            $this->service($rpc)->reconcile($payout);
            $this->fail('Reconciliation must stop when the node is on another network.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('different network', $exception->getMessage());
        }

        $this->assertSame(BitcoinPayout::STATUS_BROADCAST, $payout->fresh()->status);
    }

    private function service(BitcoinNode $rpc): BitcoinPayoutExecutionService
    {
        $activity = Mockery::mock(ActivityLogger::class);
        $activity->shouldIgnoreMissing();

        $webhooks = Mockery::mock(DeveloperWebhookEventDispatcher::class);
        $webhooks->shouldIgnoreMissing();

        return new BitcoinPayoutExecutionService($rpc, $activity, $webhooks);
    }

    private function authorizedPayout(array $overrides = []): BitcoinPayout
    {
        $user = User::factory()->create();
        $wallet = Wallet::query()->create([
            'user_id' => $user->getKey(),
            'asset' => 'BTC',
            'network' => 'testnet4',
            'status' => 'active',
        ]);

        static $sequence = 0;
        $sequence++;

        return BitcoinPayout::query()->create(array_merge([
            'user_id' => $user->getKey(),
            'wallet_id' => $wallet->getKey(),
            'reference' => 'BTC-WITHDRAWAL-TEST-'.$sequence,
            'idempotency_key' => 'btc-withdrawal-test-'.$sequence,
            'network' => 'testnet4',
            'recipient_address' => self::RECIPIENT,
            'amount_sats' => 100000,
            'fee_sats' => 500,
            'total_debit_sats' => 100500,
            'fee_rate_sat_vbyte' => 2,
            'estimated_vbytes' => 250,
            'status' => BitcoinPayout::STATUS_AUTHORIZED,
            'authorized_at' => now(),
            'reserved_at' => now(),
            'reservation_released_at' => null,
            'metadata' => [],
        ], $overrides));
    }

    private function preparedPayout(array $overrides = []): BitcoinPayout
    {
        return $this->authorizedPayout(array_merge([
            'status' => BitcoinPayout::STATUS_QUEUED,
            'txid' => self::TXID,
            'signed_transaction_hex' => self::RAW_TRANSACTION,
            'transaction_prepared_at' => now(),
            'broadcast_attempted_at' => null,
            'metadata' => [
                'actual_fee_sats' => 200,
                'finalized_txid' => self::TXID,
            ],
            'fee_sats' => 200,
            'total_debit_sats' => 100200,
        ], $overrides));
    }

    private function createLedgerAccounts(BitcoinPayout $payout): void
    {
        LedgerAccount::query()->create([
            'user_id' => $payout->user_id,
            'wallet_id' => $payout->wallet_id,
            'code' => 'BTC:USER:'.$payout->user_id.':'.$payout->network,
            'name' => 'User Bitcoin liability',
            'account_type' => 'liability',
            'asset' => 'BTC',
            'network' => $payout->network,
            'status' => 'active',
        ]);

        LedgerAccount::query()->create([
            'user_id' => null,
            'wallet_id' => null,
            'code' => 'BTC:CUSTODY:'.$payout->network,
            'name' => 'Bitcoin custody asset',
            'account_type' => 'asset',
            'asset' => 'BTC',
            'network' => $payout->network,
            'status' => 'active',
        ]);
    }

    private function executionRpc(
        ?string $mempoolRejection = null,
        ?array &$calls = null,
        bool $broadcastThrows = false
    ): BitcoinNode {
        $rpc = Mockery::mock(BitcoinNode::class);
        $rpc->shouldReceive('getBlockchainInfo')
            ->andReturn(['chain' => 'testnet4']);
        $rpc->shouldReceive('call')->andReturnUsing(function (
            string $method,
            array $params = [],
            bool $useWallet = false
        ) use ($mempoolRejection, &$calls, $broadcastThrows) {
            if (is_array($calls)) {
                $calls[] = $method;
            }

            return match ($method) {
                'validateaddress' => ['isvalid' => true],
                'walletcreatefundedpsbt' => [
                    'psbt' => 'funded-psbt',
                    'fee' => 0.00000200,
                ],
                'walletprocesspsbt' => [
                    'psbt' => 'signed-psbt',
                    'complete' => true,
                ],
                'finalizepsbt' => [
                    'complete' => true,
                    'hex' => self::RAW_TRANSACTION,
                ],
                'decoderawtransaction' => [
                    'txid' => self::TXID,
                    'vout' => [[
                        'value' => 0.001,
                        'scriptPubKey' => ['address' => self::RECIPIENT],
                    ]],
                ],
                'testmempoolaccept' => [[
                    'allowed' => $mempoolRejection === null,
                    ...($mempoolRejection === null ? [] : ['reject-reason' => $mempoolRejection]),
                ]],
                'sendrawtransaction' => $broadcastThrows
                    ? throw new RuntimeException('Simulated RPC timeout after submission.')
                    : self::TXID,
                default => throw new RuntimeException('Unexpected mocked Bitcoin RPC method: '.$method),
            };
        });

        return $rpc;
    }
}