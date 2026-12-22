<?php

namespace App\Services\Bitcoin;

use App\Middleware\Contracts\Nodes\BitcoinNode;
use App\Models\BitcoinPayout;
use App\Services\Activity\ActivityLogger;
use App\Services\Developer\DeveloperWebhookEventDispatcher;
use Closure;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Owns recovery of prepared and uncertain Bitcoin payouts.
 *
 * Recovery only ever submits the exact signed transaction persisted on the
 * payout. It cannot create a PSBT or sign a replacement transaction. All
 * policy-sensitive operations are delegated to the existing execution and
 * reconciliation implementations through explicit callbacks.
 */
class BitcoinPayoutRecoveryService
{
    public function __construct(
        private BitcoinNode $rpc,
        private ActivityLogger $activityLogger,
        private DeveloperWebhookEventDispatcher $webhookDispatcher,
        private Closure $reconcileWithinLock,
        private Closure $settleLedger,
        private Closure $verifyFinalizedTransaction,
        private Closure $isAlreadyKnownMempoolRejection,
        private Closure $preservePreparedPayoutForReconciliation,
        private Closure $failBeforeBroadcast,
        private Closure $assertConfiguredNodeNetwork
    ) {
    }

    public function recover(BitcoinPayout $payout): BitcoinPayout
    {

        if (config('bitcoin.payouts.execution_hold', true)) {
            throw new RuntimeException(
                'Bitcoin payout recovery is currently on hold.'
            );
        }

        if (! config('bitcoin.payouts.enabled', false)) {
            throw new RuntimeException('Bitcoin payouts are disabled.');
        }

        if (! config('bitcoin.payouts.broadcast_enabled', false)) {
            throw new RuntimeException(
                'Bitcoin payout broadcasting is disabled.'
            );
        }

        return $this->withWalletLock(function () use ($payout) {
            $payout = BitcoinPayout::query()
                ->findOrFail($payout->id);

            if (! in_array($payout->status, [
                BitcoinPayout::STATUS_QUEUED,
                BitcoinPayout::STATUS_BROADCAST_UNKNOWN,
            ], true)) {
                throw new RuntimeException(
                    'Only queued or uncertain payouts can be recovered.'
                );
            }

            if (! $payout->hasActiveReservation()) {
                throw new RuntimeException(
                    'The payout does not have an active balance reservation.'
                );
            }

            if (
                ! in_array($payout->network, ['testnet4', 'main'], true)
                || (! (bool) config('bitcoin.networks.' . $payout->network . '.enabled', false)
                    && ! ($payout->network === (string) config('bitcoin.network', '') && (bool) config('bitcoin.enabled', false)))
                || ! $payout->txid
                || ! $payout->signed_transaction_hex
                || ! $payout->transaction_prepared_at
            ) {
                throw new RuntimeException(
                    'The payout is missing required persisted transaction data.'
                );
            }

            $wasUncertain = $payout->status
                === BitcoinPayout::STATUS_BROADCAST_UNKNOWN;

            if (! $wasUncertain) {
                ($this->assertConfiguredNodeNetwork)($payout->network);
            }

            /*
            * The status and timestamp must agree.
            * Never guess whether an earlier broadcast was attempted.
            */
            if (
                $wasUncertain
                && ! $payout->broadcast_attempted_at
            ) {
                throw new RuntimeException(
                    'The uncertain payout has no broadcast-attempt timestamp. Manual review is required.'
                );
            }

            if (
                ! $wasUncertain
                && $payout->broadcast_attempted_at
            ) {
                throw new RuntimeException(
                    'The queued payout already has a broadcast-attempt timestamp. Manual review is required.'
                );
            }

            $this->activityLogger->log(
                'bitcoin.payout_recovery_started',
                $payout->user,
                'Recovery started for a previously prepared Bitcoin payout.',
                [
                    'payout_reference' => $payout->reference,
                    'txid' => $payout->txid,
                    'previous_status' => $payout->status,
                    'broadcast_attempted_at' => $payout->broadcast_attempted_at?->toIso8601String(),
                ]
            );

            /*
            * For an uncertain payout, first check whether the transaction
            * is already known to the wallet.
            */
            if ($wasUncertain) {
                $reconciled = ($this->reconcileWithinLock)($payout);

                if (in_array($reconciled->status, [
                    BitcoinPayout::STATUS_BROADCAST,
                    BitcoinPayout::STATUS_CONFIRMED,
                ], true)) {
                    return $reconciled->fresh();
                }

                $payout = $reconciled->fresh();
            }

            /*
            * Verify the exact persisted transaction.
            * Never generate a replacement PSBT here.
            */
            $rawTransaction = $payout->signed_transaction_hex;

            if (
                ! is_string($rawTransaction)
                || $rawTransaction === ''
                || strlen($rawTransaction) % 2 !== 0
                || ! ctype_xdigit($rawTransaction)
            ) {
                throw new RuntimeException(
                    'The persisted signed transaction is invalid.'
                );
            }

            $amount = (int) $payout->amount_sats;
            $fee = (int) $payout->fee_sats;
            $totalDebit = (int) $payout->total_debit_sats;

            $maximumFee = max(
                0,
                (int) config('bitcoin.payouts.max_fee_sats', 50000)
            );

            if (
                $amount <= 0
                || $fee < 0
                || $fee > $maximumFee
                || $totalDebit <= 0
                || $amount > PHP_INT_MAX - $fee
                || $totalDebit !== $amount + $fee
            ) {
                throw new RuntimeException(
                    'Persisted payout accounting values are inconsistent. Recovery stopped; reservation remains active.'
                );
            }

            $metadata = $payout->metadata ?? [];

            if (
                ! is_array($metadata)
                || (int) ($metadata['actual_fee_sats'] ?? -1) !== $fee
                || ! is_string($metadata['finalized_txid'] ?? null)
                || ! hash_equals(
                    strtolower($payout->txid),
                    strtolower($metadata['finalized_txid'])
                )
            ) {
                throw new RuntimeException(
                    'Persisted payout preparation metadata is inconsistent. Manual review is required.'
                );
            }

            $decoded = $this->rpc->call(
                'decoderawtransaction',
                [$rawTransaction]
            );

            if (
                ! is_array($decoded)
                || ! isset($decoded['txid'])
                || ! hash_equals(
                    strtolower($payout->txid),
                    strtolower((string) $decoded['txid'])
                )
            ) {
                throw new RuntimeException(
                    'The persisted transaction does not match the stored transaction ID.'
                );
            }

            ($this->verifyFinalizedTransaction)(
                $decoded,
                $payout,
                (int) $payout->amount_sats
            );

            /*
             * Submit only the exact persisted transaction. The shared
             * coordinator preserves uncertainty and never builds or signs.
             */
            $payout = (new BitcoinPayoutBroadcastCoordinator(
                $this->rpc,
                $this->activityLogger,
                $this->webhookDispatcher
            ))->broadcast(
                $payout,
                $rawTransaction,
                'recovery_preflight',
                $this->isAlreadyKnownMempoolRejection,
                $this->preservePreparedPayoutForReconciliation,
                $this->failBeforeBroadcast,
                ! $wasUncertain
            );

            ($this->settleLedger)($payout);

            $this->activityLogger->log(
                'bitcoin.payout_recovered',
                $payout->user,
                'A previously prepared Bitcoin payout was recovered.',
                [
                    'payout_reference' => $payout->reference,
                    'txid' => $payout->txid,
                ]
            );

            return $payout->fresh();
        });
    }

    /** Use the same wallet lock as execution and reconciliation. */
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
