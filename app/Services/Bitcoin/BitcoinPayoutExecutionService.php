<?php

namespace App\Services\Bitcoin;

use App\Middleware\Contracts\Nodes\BitcoinNode;

use App\Models\BitcoinPayout;
use App\Services\Activity\ActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use App\Services\Developer\DeveloperWebhookEventDispatcher;
use RuntimeException;
use Throwable;

class BitcoinPayoutExecutionService
{
    public function __construct(
        private BitcoinNode $rpc,
        private ActivityLogger $activityLogger,
        private DeveloperWebhookEventDispatcher $webhookDispatcher
    ) {
    }

    /**
     * Execute one previously authorized payout.
     *
     * Actual broadcast requires both configuration flags to be enabled.
     */
    public function execute(BitcoinPayout $payout): BitcoinPayout
    {
        if (config('bitcoin.payouts.execution_hold', true)) {
            throw new RuntimeException(
                'Bitcoin payout execution is currently on hold.'
            );
        }

        if (! config('bitcoin.payouts.enabled', false)) {
            throw new RuntimeException('Bitcoin payouts are disabled.');
        }

        if (! config('bitcoin.payouts.broadcast_enabled', false)) {
            throw new RuntimeException('Bitcoin payout broadcasting is disabled.');
        }

        return $this->withWalletLock(function () use ($payout) {
            $payout = DB::transaction(function () use ($payout) {
                $locked = BitcoinPayout::query()
                    ->whereKey($payout->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($locked->status !== BitcoinPayout::STATUS_AUTHORIZED) {
                    throw new RuntimeException(
                        'Only authorized payouts can be executed.'
                    );
                }

                if (! $locked->hasActiveReservation()) {
                    throw new RuntimeException(
                        'This payout does not have an active balance reservation.'
                    );
                }

                $locked->update([
                    'status' => BitcoinPayout::STATUS_QUEUED,
                ]);

                return $locked->fresh();
            }, 3);

            try {
                return $this->buildSignAndBroadcast($payout);
            } catch (Throwable $exception) {
                report($exception);

                $current = $payout->fresh();

                if (
                    $current
                    && $current->status !== BitcoinPayout::STATUS_BROADCAST_UNKNOWN
                    && $current->status !== BitcoinPayout::STATUS_BROADCAST
                    && $current->status !== BitcoinPayout::STATUS_CONFIRMED
                ) {
                    $this->failBeforeBroadcast(
                        $current,
                        'The transaction could not be prepared or validated.'
                    );
                }

                throw $exception;
            }
        });
    }

    public function reconcile(BitcoinPayout $payout): BitcoinPayout
    {
        return $this->reconciliationService()->reconcile($payout);
    }

    /**
     * Retry ledger settlement after a successful broadcast.
     */
    public function settle(BitcoinPayout $payout): void
    {
        $this->withWalletLock(function () use ($payout) {
            $this->ledgerSettlementService()->settle($payout);
        });
    }

    private function buildSignAndBroadcast(
        BitcoinPayout $payout
        ): BitcoinPayout {
        $this->assertConfiguredNodeNetwork($payout->network);

        // Keep every Bitcoin RPC operation on the same injected node client.
        // Resolving the builder from the container here can silently create a
        // second BitcoinNode instance, bypassing the caller's test double and,
        // more importantly, splitting network identity across one execution.
        $builder = new BitcoinPayoutTransactionBuilder(
            $this->rpc,
            new BitcoinFinalizedTransactionVerifier($this->rpc)
        );
        $prepared = $builder->build($payout);
        $actualFeeSats = $prepared['fee_sats'];
        $txid = $prepared['txid'];
        $finalized = ['hex' => $prepared['hex']];

        /*
         * Persist the exact fee and txid before attempting broadcast.
         * The actual fee can be lower than the approved estimate,
         * but can never be higher.
         */
        $payout = DB::transaction(function () use (
            $payout,
            $actualFeeSats,
            $txid,
            $finalized
        ) {
            $locked = BitcoinPayout::query()
                ->whereKey($payout->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== BitcoinPayout::STATUS_QUEUED) {
                throw new RuntimeException(
                    'Payout state changed before broadcast.'
                );
            }

            if ($actualFeeSats > $locked->fee_sats) {
                throw new RuntimeException(
                    'The actual fee exceeds the approved fee.'
                );
            }

            if ($locked->amount_sats > PHP_INT_MAX - $actualFeeSats) {
                throw new RuntimeException(
                    'The payout total exceeds the supported amount.'
                );
            }

            $locked->update([
                'fee_sats' => $actualFeeSats,
                'total_debit_sats' => $locked->amount_sats + $actualFeeSats,
                'txid' => $txid,
                'signed_transaction_hex' => $finalized['hex'],
                'transaction_prepared_at' => now(),
                'broadcast_attempted_at' => null,
                'status' => BitcoinPayout::STATUS_QUEUED,
                'metadata' => array_merge($locked->metadata ?? [], [
                    'actual_fee_sats' => $actualFeeSats,
                    'finalized_txid' => $txid,
                    'signed_at' => now()->toIso8601String(),
                ]),
            ]);

            return $locked->fresh();
        }, 3);

        /*
         * The coordinator only submits the exact transaction persisted above.
         * It owns mempool preflight, uncertain-state marking, RPC submission,
         * and the confirmed broadcast transition.
         */
        $payout = $this->broadcastCoordinator()->broadcast(
            $payout,
            $finalized['hex'],
            'initial_preflight',
            fn (string $reason): bool =>
                $this->isAlreadyKnownMempoolRejection($reason),
            fn (BitcoinPayout $prepared, string $reason, string $source): mixed =>
                $this->preservePreparedPayoutForReconciliation($prepared, $reason, $source),
            fn (BitcoinPayout $prepared, string $reason, bool $allowPrepared): mixed =>
                $this->failBeforeBroadcast($prepared, $reason, $allowPrepared),
            true
        );

        // Settlement is idempotent using the unique ledger reference.
        $this->ledgerSettlementService()->settle($payout);

        $this->activityLogger->log(
            'bitcoin.payout_broadcast',
            $payout->user,
            'A Bitcoin payout was broadcast to the network.',
            [
                'payout_reference' => $payout->reference,
                'txid' => $payout->txid,
                'amount_sats' => $payout->amount_sats,
                'fee_sats' => $payout->fee_sats,
            ]
        );

        return $payout->fresh();
    }

    /**
     * Verify both the configured payout network and the actual Bitcoin Core
     * chain before signing, recovery or reconciliation.
     */
    private function assertConfiguredNodeNetwork(string $payoutNetwork): void
    {
        $configuredNetwork = $payoutNetwork;
        if (! in_array($configuredNetwork, ['testnet4', 'main'], true)
            || (! (bool) config('bitcoin.networks.' . $configuredNetwork . '.enabled', false)
                    && ! ($configuredNetwork === (string) config('bitcoin.network', '') && (bool) config('bitcoin.enabled', false)))) {
            throw new RuntimeException(
                'The payout network does not match the configured Bitcoin network.'
            );
        }

        $blockchain = $this->rpc->getBlockchainInfo();

        if (
            ! is_array($blockchain)
            || ! is_string($blockchain['chain'] ?? null)
            || $blockchain['chain'] !== $configuredNetwork
        ) {
            throw new RuntimeException(
                'The connected Bitcoin Core node is on a different network. Payout processing has been stopped.'
            );
        }
    }

    /**
     * Bitcoin Core can reject testmempoolaccept because the exact transaction
     * is already in the mempool or chain. That response is not proof that the
     * payout was never broadcast, so it must never release the reservation.
     */
    private function isAlreadyKnownMempoolRejection(string $reason): bool
    {
        return in_array(strtolower(trim($reason)), [
            'txn-already-in-mempool',
            'txn-already-known',
            'txn-already-in-chain',
        ], true);
    }

    /**
     * Preserve an already-known transaction for reconciliation without
     * fabricating a sendrawtransaction attempt timestamp.
     */
    private function preservePreparedPayoutForReconciliation(
        BitcoinPayout $payout,
        string $reason,
        string $source
    ): void {
        $updated = DB::transaction(function () use ($payout, $reason, $source) {
            $locked = BitcoinPayout::query()
                ->whereKey($payout->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                ! in_array($locked->status, [
                    BitcoinPayout::STATUS_QUEUED,
                    BitcoinPayout::STATUS_BROADCAST_UNKNOWN,
                ], true)
                || ! $locked->reserved_at
                || $locked->reservation_released_at !== null
                || ! $locked->txid
                || ! $locked->signed_transaction_hex
                || ! $locked->transaction_prepared_at
            ) {
                throw new RuntimeException(
                    'The already-known transaction cannot be safely preserved. Manual review is required.'
                );
            }

            $metadata = is_array($locked->metadata) ? $locked->metadata : [];
            $metadata['broadcast_uncertainty'] = [
                'source' => $source,
                'reason' => mb_substr($reason, 0, 500),
                'detected_at' => now()->toIso8601String(),
                'requires_reconciliation' => true,
            ];

            $locked->update([
                'status' => BitcoinPayout::STATUS_BROADCAST_UNKNOWN,
                'metadata' => $metadata,
            ]);

            return $locked->fresh();
        }, 3);

        $this->activityLogger->log(
            'bitcoin.payout_already_known_reconciliation_required',
            $updated->user,
            'Bitcoin Core reports that a prepared payout transaction is already known. The reservation remains active pending reconciliation.',
            [
                'payout_reference' => $updated->reference,
                'txid' => $updated->txid,
                'source' => $source,
                'reason' => mb_substr($reason, 0, 500),
            ]
        );
    }

    private function failBeforeBroadcast(
        BitcoinPayout $payout,
        string $reason,
        bool $allowPreparedTransaction = false
    ): void {
        $this->failureHandler()->failBeforeBroadcast(
            $payout,
            $reason,
            $allowPreparedTransaction
        );
    }


    private function failureHandler(): BitcoinPayoutFailureHandler
    {
        return new BitcoinPayoutFailureHandler(
            $this->activityLogger,
            $this->webhookDispatcher
        );
    }

    private function broadcastCoordinator(): BitcoinPayoutBroadcastCoordinator
    {
        return new BitcoinPayoutBroadcastCoordinator(
            $this->rpc,
            $this->activityLogger,
            $this->webhookDispatcher
        );
    }

    private function transactionVerifier(): BitcoinFinalizedTransactionVerifier
    {
        return new BitcoinFinalizedTransactionVerifier($this->rpc);
    }

    private function verifyFinalizedTransaction(
        array $decoded,
        BitcoinPayout $payout,
        int $expectedAmountSats
    ): void {
        $this->transactionVerifier()->verifyFinalizedTransaction(
            $decoded,
            $payout,
            $expectedAmountSats
        );
    }


    private function ledgerSettlementService(): BitcoinPayoutLedgerSettlementService
    {
        return app(BitcoinPayoutLedgerSettlementService::class);
    }

    /**
     * Build the reconciliation collaborator with this execution's exact node
     * instance and existing verification and ledger-settlement implementations.
     */
    private function reconciliationService(): BitcoinPayoutReconciliationService
    {
        return new BitcoinPayoutReconciliationService(
            $this->rpc,
            $this->activityLogger,
            $this->webhookDispatcher,
            fn (BitcoinPayout $payout): mixed => $this->ledgerSettlementService()->settle($payout),
            fn (array $decoded, BitcoinPayout $payout, int $amount): mixed =>
                $this->verifyFinalizedTransaction($decoded, $payout, $amount)
        );
    }

    /**
     * Run a payout operation under the shared serialized Bitcoin payout lock.
     *
     * Every operation that can change payout state or interact with the
     * custody wallet must use this same lock.
     */
    private function withWalletLock(callable $callback): mixed
    {
        $network = (string) config('bitcoin.network', '');
        $wallet = (string) config('bitcoin.wallet', '');

        if ($network === '' || $wallet === '') {
            throw new RuntimeException(
                'Bitcoin network or RPC wallet is not configured.'
            );
        }

        $lockName = sprintf(
            'bitcoin:payout:wallet:%s:%s',
            $network,
            hash('sha256', $wallet)
        );

        return Cache::store('database')
            ->lock($lockName, 900)
            ->block(5, $callback);
    }


    /**
     * Delegate recovery to its dedicated collaborator. The callbacks preserve
     * the existing ledger, verification, reconciliation and failure policies.
     */
    public function recover(BitcoinPayout $payout): BitcoinPayout
    {
        return $this->recoveryService()->recover($payout);
    }

    private function recoveryService(): BitcoinPayoutRecoveryService
    {
        return new BitcoinPayoutRecoveryService(
            $this->rpc,
            $this->activityLogger,
            $this->webhookDispatcher,
            fn (BitcoinPayout $payout): mixed => $this->reconciliationService()->reconcileWithinLock($payout),
            fn (BitcoinPayout $payout): mixed => $this->ledgerSettlementService()->settle($payout),
            fn (array $decoded, BitcoinPayout $payout, int $amount): mixed =>
                $this->verifyFinalizedTransaction($decoded, $payout, $amount),
            fn (string $reason): bool => $this->isAlreadyKnownMempoolRejection($reason),
            fn (BitcoinPayout $payout, string $reason, string $source): mixed =>
                $this->preservePreparedPayoutForReconciliation($payout, $reason, $source),
            fn (BitcoinPayout $payout, string $reason, bool $allowPrepared = false): mixed =>
                $this->failBeforeBroadcast($payout, $reason, $allowPrepared),
            fn (string $network): mixed => $this->assertConfiguredNodeNetwork($network)
        );
    }

}