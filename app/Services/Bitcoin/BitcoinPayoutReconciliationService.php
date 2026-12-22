<?php

namespace App\Services\Bitcoin;

use App\Middleware\Contracts\Nodes\BitcoinNode;
use App\Models\BitcoinPayout;
use App\Services\Activity\ActivityLogger;
use App\Services\Developer\DeveloperWebhookEventDispatcher;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Owns Bitcoin payout chain-state reconciliation.
 *
 * It never creates, signs, or broadcasts a replacement transaction. Ledger
 * settlement and finalized-transaction verification are supplied by the
 * existing execution service so this extraction preserves their established
 * implementations and the same injected Bitcoin node client.
 */
class BitcoinPayoutReconciliationService
{
    public function __construct(
        private BitcoinNode $rpc,
        private ActivityLogger $activityLogger,
        private DeveloperWebhookEventDispatcher $webhookDispatcher,
        private Closure $settleLedger,
        private Closure $verifyFinalizedTransaction
    ) {
    }

    public function reconcile(BitcoinPayout $payout): BitcoinPayout
    {
        return $this->withWalletLock(function () use ($payout) {
            return $this->reconcileWithinLock($payout);
        });
    }

    /**
     * Reconcile a broadcast whose RPC response was uncertain.
     *
     * Never releases a reservation just because a transaction cannot
     * immediately be found.
     */
    public function reconcileWithinLock(BitcoinPayout $payout): BitcoinPayout
    {
        $payout->refresh();

        if (! in_array($payout->status, [
            BitcoinPayout::STATUS_BROADCAST_UNKNOWN,
            BitcoinPayout::STATUS_BROADCAST,
            BitcoinPayout::STATUS_CONFIRMED,
        ], true) || ! is_string($payout->txid) || ! preg_match('/^[a-f0-9]{64}$/i', $payout->txid)) {
            throw new RuntimeException(
                'This payout does not have valid data for broadcast reconciliation.'
            );
        }

        $this->assertConfiguredNodeNetwork($payout->network);

        if (! $payout->reserved_at || $payout->reservation_released_at !== null) {
            throw new RuntimeException(
                'The payout reservation state is inconsistent. Manual review is required.'
            );
        }

        $rawTransaction = $payout->signed_transaction_hex;
        if (
            ! is_string($rawTransaction)
            || $rawTransaction === ''
            || strlen($rawTransaction) % 2 !== 0
            || ! ctype_xdigit($rawTransaction)
        ) {
            throw new RuntimeException(
                'The persisted signed transaction is invalid. Manual review is required.'
            );
        }

        $metadata = $payout->metadata ?? [];
        if (
            ! is_array($metadata)
            || ! is_string($metadata['finalized_txid'] ?? null)
            || ! hash_equals(strtolower($payout->txid), strtolower($metadata['finalized_txid']))
            || (int) ($metadata['actual_fee_sats'] ?? -1) !== (int) $payout->fee_sats
            || (int) $payout->amount_sats <= 0
            || (int) $payout->fee_sats < 0
            || (int) $payout->amount_sats > PHP_INT_MAX - (int) $payout->fee_sats
            || (int) $payout->total_debit_sats !== (int) $payout->amount_sats + (int) $payout->fee_sats
        ) {
            throw new RuntimeException(
                'Persisted payout transaction or accounting metadata is inconsistent. Manual review is required.'
            );
        }

        $decoded = $this->rpc->call('decoderawtransaction', [$rawTransaction]);
        if (
            ! is_array($decoded)
            || ! is_string($decoded['txid'] ?? null)
            || ! hash_equals(strtolower($payout->txid), strtolower($decoded['txid']))
        ) {
            throw new RuntimeException(
                'The persisted signed transaction does not match the payout transaction ID.'
            );
        }

        ($this->verifyFinalizedTransaction)($decoded, $payout, (int) $payout->amount_sats);

        try {
            $transaction = $this->rpc->call('gettransaction', [$payout->txid, true], true);
        } catch (Throwable $exception) {
            report($exception);
            return $payout->fresh();
        }

        if (
            ! is_array($transaction)
            || ! is_string($transaction['txid'] ?? null)
            || ! hash_equals(strtolower($payout->txid), strtolower($transaction['txid']))
            || ! array_key_exists('confirmations', $transaction)
            || ! is_int($transaction['confirmations'])
        ) {
            return $payout->fresh();
        }

        $confirmations = $transaction['confirmations'];
        if ($confirmations < 0) {
            return $this->persistPayoutReview(
                $payout,
                'broadcast_conflict_review',
                'bitcoin.payout_reconciliation_review',
                'A Bitcoin payout has a negative confirmation count and requires manual review.',
                $confirmations
            );
        }


        /*
        * Zero confirmations do not prove that a transaction
        * is currently in the node's mempool.
        *
        * Verify actual mempool presence before treating it as
        * broadcast or posting its ledger settlement.
        */
        if ($confirmations === 0) {
            try {
                $mempoolEntry = $this->rpc->call(
                    'getmempoolentry',
                    [$payout->txid]
                );
            } catch (Throwable $exception) {
                if ($this->isTransactionNotInMempool($exception)) {
                    if ($payout->status === BitcoinPayout::STATUS_CONFIRMED) {
                        return $this->persistPayoutReview(
                            $payout,
                            'confirmation_reorg_review',
                            'bitcoin.payout_confirmation_reorg_review',
                            'A previously confirmed Bitcoin payout is no longer in the mempool and requires manual review.',
                            0
                        );
                    }

                    if ($payout->status === BitcoinPayout::STATUS_BROADCAST) {
                        return $this->persistPayoutReview(
                            $payout,
                            'broadcast_mempool_absence_review',
                            'bitcoin.payout_mempool_absence_review',
                            'A broadcast Bitcoin payout is no longer in the mempool and requires manual review.',
                            0
                        );
                    }

                    // An uncertain payout remains reserved until its outcome is known.
                    return $payout->fresh();
                }

                report($exception);

                // An unavailable node is not evidence of a reorganisation.
                // Keep the existing payout state and reservation.
                return $payout->fresh();
            }

            if (
                ! is_array($mempoolEntry)
                || ! isset($mempoolEntry['vsize'])
                || ! is_numeric($mempoolEntry['vsize'])
                || (int) $mempoolEntry['vsize'] <= 0
            ) {
                return $payout->fresh();
            }
        }


        $minimumConfirmations = max(1, (int) config('bitcoin.payouts.min_confirmations', 1));
        $result = DB::transaction(function () use ($payout, $confirmations, $minimumConfirmations) {
            $locked = BitcoinPayout::query()->whereKey($payout->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, [
                BitcoinPayout::STATUS_BROADCAST_UNKNOWN,
                BitcoinPayout::STATUS_BROADCAST,
                BitcoinPayout::STATUS_CONFIRMED,
            ], true)) {
                return ['payout' => $locked, 'reorg_review_detected' => false];
            }

            if (! $locked->reserved_at || $locked->reservation_released_at !== null) {
                throw new RuntimeException('The payout reservation state is inconsistent. Manual review is required.');
            }

            $wasConfirmed = $locked->status === BitcoinPayout::STATUS_CONFIRMED;
            $metadata = $locked->metadata ?? [];

            if (
                $wasConfirmed
                && (
                    $confirmations < $minimumConfirmations
                    || $confirmations < (int) $locked->confirmations
                )
            ) {
                $previousReview = is_array($metadata['confirmation_reorg_review'] ?? null)
                    ? $metadata['confirmation_reorg_review']
                    : [];

                $metadata['confirmation_reorg_review'] = [
                    'detected_at' => $previousReview['detected_at'] ?? now()->toIso8601String(),
                    'reported_confirmations' => $confirmations,
                    'previous_confirmed_at' => $locked->confirmed_at?->toIso8601String(),
                    'requires_manual_review' => true,
                ];
                $locked->update(['confirmations' => $confirmations, 'metadata' => $metadata]);
                return ['payout' => $locked->fresh(), 'reorg_review_detected' => true];
            }

            // A historical reorg warning does not block future reconciliation
            // forever. Its manual-review flag remains intact for an operator.

            $newStatus = $confirmations >= $minimumConfirmations
                ? BitcoinPayout::STATUS_CONFIRMED
                : BitcoinPayout::STATUS_BROADCAST;

            // Capture the previous state before changing broadcast_at.
            $broadcastWasEstablished = $locked->broadcast_at !== null;

            $locked->update([
                'status' => $wasConfirmed
                    ? BitcoinPayout::STATUS_CONFIRMED
                    : $newStatus,
                'broadcast_at' => $locked->broadcast_at ?? now(),
                'confirmations' => $confirmations,
                'confirmed_at' => $newStatus === BitcoinPayout::STATUS_CONFIRMED
                    ? ($locked->confirmed_at ?? now())
                    : null,
                'metadata' => $metadata,
            ]);

            $updatedPayout = $locked->fresh();

            // A transaction first discovered during reconciliation must emit
            // its broadcast event before its confirmation event.
            if (! $broadcastWasEstablished) {
                $this->webhookDispatcher->dispatchBitcoinPayoutBroadcast(
                    $updatedPayout
                );
            }

            // Emit confirmation only on the first transition into confirmed.
            if (
                ! $wasConfirmed
                && $newStatus === BitcoinPayout::STATUS_CONFIRMED
            ) {
                $this->webhookDispatcher->dispatchBitcoinPayoutConfirmed(
                    $updatedPayout
                );
            }

            return [
                'payout' => $updatedPayout,
                'reorg_review_detected' => false,
            ];
        }, 3);

        $payout = $result['payout'];
        if ($result['reorg_review_detected']) {
            $this->activityLogger->log(
                'bitcoin.payout_confirmation_reorg_review',
                $payout->user,
                'A previously confirmed Bitcoin payout has a lower confirmation count and requires manual review.',
                [
                    'payout_reference' => $payout->reference,
                    'txid' => $payout->txid,
                    'confirmations' => $confirmations,
                ]
            );
            return $payout->fresh();
        }

        ($this->settleLedger)($payout);
        $this->activityLogger->log(
            'bitcoin_payout_reconciled',
            $payout->user,
            'Bitcoin payout status reconciled.',
            [
                'payout_id' => $payout->id,
                'reference' => $payout->reference,
                'txid' => $payout->txid,
                'confirmations' => $confirmations,
                'status' => $payout->status,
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
     * Bitcoin Core uses RPC error -5 when getmempoolentry cannot find a
     * transaction in the mempool. Other RPC failures must not be interpreted
     * as proof that the transaction was dropped.
     */
    private function isTransactionNotInMempool(Throwable $exception): bool
    {
        return preg_match(
            '/Bitcoin RPC error \\(-5\\):.*(?:not in mempool|not found)/i',
            $exception->getMessage()
        ) === 1;
    }


    /**
     * Persist a reconciliation warning without releasing funds or changing
     * the payout's broadcast/confirmed lifecycle state.
     */
    private function persistPayoutReview(
        BitcoinPayout $payout,
        string $reviewKey,
        string $event,
        string $message,
        int $reportedConfirmations
    ): BitcoinPayout {
        $updated = DB::transaction(function () use (
            $payout,
            $reviewKey,
            $reportedConfirmations
        ) {
            $locked = BitcoinPayout::query()
                ->whereKey($payout->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! in_array($locked->status, [
                BitcoinPayout::STATUS_BROADCAST_UNKNOWN,
                BitcoinPayout::STATUS_BROADCAST,
                BitcoinPayout::STATUS_CONFIRMED,
            ], true)) {
                return [$locked->fresh(), false];
            }

            $metadata = is_array($locked->metadata)
                ? $locked->metadata
                : [];

            $existingReview = is_array($metadata[$reviewKey] ?? null)
                ? $metadata[$reviewKey]
                : [];

            $firstDetection = empty($existingReview['requires_manual_review']);

            $metadata[$reviewKey] = [
                'detected_at' => $existingReview['detected_at']
                    ?? now()->toIso8601String(),
                'reported_confirmations' => $reportedConfirmations,
                'previous_confirmed_at' => $locked->confirmed_at?->toIso8601String(),
                'requires_manual_review' => true,
            ];

            $changes = ['metadata' => $metadata];

            // The database column is unsigned, so negative conflict counts
            // are retained only in metadata.
            if ($reportedConfirmations >= 0) {
                $changes['confirmations'] = $reportedConfirmations;
            }

            $locked->update($changes);

            return [$locked->fresh(), $firstDetection];
        }, 3);

        [$updatedPayout, $firstDetection] = $updated;

        if ($firstDetection) {
            $this->activityLogger->log(
                $event,
                $updatedPayout->user,
                $message,
                [
                    'payout_reference' => $updatedPayout->reference,
                    'txid' => $updatedPayout->txid,
                    'confirmations' => $reportedConfirmations,
                    'review_key' => $reviewKey,
                ]
            );
        }

        return $updatedPayout;
    }

    /**
     * Run a payout operation under the shared Mainnet wallet lock.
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
}
