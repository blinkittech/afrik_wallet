<?php

namespace App\Services\Bitcoin;

use App\Middleware\Contracts\Nodes\BitcoinNode;
use App\Models\BitcoinPayout;
use App\Services\Activity\ActivityLogger;
use App\Services\Developer\DeveloperWebhookEventDispatcher;
use Closure;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Coordinates submission of an already-persisted signed Bitcoin transaction.
 *
 * This service deliberately cannot construct PSBTs or sign transactions.
 * It centralizes the preflight, uncertainty marker, exact-transaction
 * submission, and successful broadcast transition shared by execution and
 * recovery.
 */
class BitcoinPayoutBroadcastCoordinator
{
    public function __construct(
        private BitcoinNode $rpc,
        private ActivityLogger $activityLogger,
        private DeveloperWebhookEventDispatcher $webhookDispatcher
    ) {
    }

    public function broadcast(
        BitcoinPayout $payout,
        string $rawTransaction,
        string $source,
        Closure $isAlreadyKnownMempoolRejection,
        Closure $preservePreparedPayoutForReconciliation,
        Closure $failBeforeBroadcast,
        bool $allowPreparedFailure
    ): BitcoinPayout {
        $payout = BitcoinPayout::query()->findOrFail($payout->id);

        if (
            ! $payout->hasActiveReservation()
            || ! $payout->txid
            || ! $payout->transaction_prepared_at
            || ! is_string($payout->signed_transaction_hex)
            || $payout->signed_transaction_hex === ''
            || ! hash_equals(
                strtolower($payout->signed_transaction_hex),
                strtolower($rawTransaction)
            )
            || strlen($rawTransaction) % 2 !== 0
            || ! ctype_xdigit($rawTransaction)
            || ! preg_match('/^[a-f0-9]{64}$/i', $payout->txid)
        ) {
            throw new RuntimeException(
                'Broadcast requires the exact persisted signed transaction and an active reservation.'
            );
        }

        if (! in_array($payout->status, [
            BitcoinPayout::STATUS_QUEUED,
            BitcoinPayout::STATUS_BROADCAST_UNKNOWN,
        ], true)) {
            throw new RuntimeException(
                'Only queued or uncertain payouts can be submitted.'
            );
        }

        if (
            $payout->status === BitcoinPayout::STATUS_QUEUED
            && $payout->broadcast_attempted_at !== null
        ) {
            throw new RuntimeException(
                'A queued payout already has a broadcast-attempt timestamp. Manual review is required.'
            );
        }

        if (
            $payout->status === BitcoinPayout::STATUS_BROADCAST_UNKNOWN
            && $payout->broadcast_attempted_at === null
        ) {
            throw new RuntimeException(
                'An uncertain payout is missing its broadcast-attempt timestamp. Manual review is required.'
            );
        }

        $mempool = $this->rpc->call(
            'testmempoolaccept',
            [[$rawTransaction]]
        );

        if (
            ! is_array($mempool)
            || ! isset($mempool[0])
            || ! is_array($mempool[0])
            || ! array_key_exists('allowed', $mempool[0])
            || ! is_bool($mempool[0]['allowed'])
        ) {
            throw new RuntimeException(
                'Bitcoin Core returned an invalid mempool acceptance response. Payout state is preserved.'
            );
        }

        if (! $mempool[0]['allowed']) {
            $reason = $mempool[0]['reject-reason'] ?? null;
            $reason = is_string($reason) && $reason !== ''
                ? mb_substr($reason, 0, 500)
                : 'Transaction rejected by Bitcoin mempool policy.';

            if ($isAlreadyKnownMempoolRejection($reason)) {
                $preservePreparedPayoutForReconciliation(
                    $payout,
                    $reason,
                    $source
                );

                throw new RuntimeException(
                    'Bitcoin Core reports that the persisted transaction is already known. The payout remains reserved for reconciliation.'
                );
            }

            $wasUncertain = $payout->status
                === BitcoinPayout::STATUS_BROADCAST_UNKNOWN;

            $failBeforeBroadcast(
                $payout,
                $reason,
                $allowPreparedFailure
            );

            if ($wasUncertain) {
                $this->activityLogger->log(
                    'bitcoin.payout_recovery_rejected_reservation_retained',
                    $payout->user,
                    'Recovery preflight rejected an uncertain transaction. The reservation remains active because a previous broadcast may have succeeded.',
                    [
                        'payout_reference' => $payout->reference,
                        'txid' => $payout->txid,
                        'reason' => $reason,
                    ]
                );
            }

            throw new RuntimeException(
                'Bitcoin Core rejected the persisted transaction: ' . $reason
            );
        }

        /*
         * Commit uncertainty before the network call. A timeout or lost
         * response must never leave the transaction looking unsubmitted.
         */
        if ($payout->status === BitcoinPayout::STATUS_QUEUED) {
            $updated = BitcoinPayout::query()
                ->whereKey($payout->id)
                ->where('status', BitcoinPayout::STATUS_QUEUED)
                ->whereNull('broadcast_attempted_at')
                ->whereNotNull('signed_transaction_hex')
                ->whereNotNull('transaction_prepared_at')
                ->update([
                    'status' => BitcoinPayout::STATUS_BROADCAST_UNKNOWN,
                    'broadcast_attempted_at' => now(),
                ]);

            if ($updated !== 1) {
                throw new RuntimeException(
                    'Payout state changed before broadcast. Transaction was not submitted.'
                );
            }

            $payout = $payout->fresh();
        }

        try {
            $broadcastTxid = $this->rpc->call(
                'sendrawtransaction',
                [$rawTransaction]
            );
        } catch (Throwable $exception) {
            report($exception);

            $event = str_starts_with($source, 'recovery')
                ? 'bitcoin.payout_recovery_unknown'
                : 'bitcoin.payout_broadcast_unknown';

            $this->activityLogger->log(
                $event,
                $payout->user,
                'Bitcoin broadcast result is unknown and requires reconciliation. The reservation remains active.',
                [
                    'payout_reference' => $payout->reference,
                    'txid' => $payout->txid,
                    'source' => $source,
                ]
            );

            throw new RuntimeException(
                'The broadcast result is uncertain. Funds remain reserved while the transaction is reconciled.',
                0,
                $exception
            );
        }

        if (
            ! is_string($broadcastTxid)
            || ! hash_equals(
                strtolower($payout->txid),
                strtolower($broadcastTxid)
            )
        ) {
            throw new RuntimeException(
                'Bitcoin Core returned an unexpected transaction ID. Manual reconciliation is required.'
            );
        }

        return DB::transaction(function () use ($payout, $broadcastTxid) {
            $locked = BitcoinPayout::query()
                ->whereKey($payout->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                $locked->status !== BitcoinPayout::STATUS_BROADCAST_UNKNOWN
                || ! $locked->broadcast_attempted_at
                || ! hash_equals(
                    strtolower((string) $locked->txid),
                    strtolower($broadcastTxid)
                )
            ) {
                throw new RuntimeException(
                    'Payout state changed after broadcast. Manual reconciliation is required.'
                );
            }

            $locked->update([
                'status' => BitcoinPayout::STATUS_BROADCAST,
                'broadcast_at' => $locked->broadcast_at ?? now(),
            ]);

            $broadcastPayout = $locked->fresh();

            $this->webhookDispatcher->dispatchBitcoinPayoutBroadcast(
                $broadcastPayout
            );

            return $broadcastPayout;
        }, 3);
    }
}
