<?php

namespace App\Services\Bitcoin;

use App\Models\BitcoinPayout;
use App\Services\Activity\ActivityLogger;
use App\Services\Developer\DeveloperWebhookEventDispatcher;
use Illuminate\Support\Facades\DB;

/**
 * Owns definitive pre-broadcast failure transitions and reservation release.
 * Uncertain or attempted broadcasts are deliberately outside this policy.
 */
class BitcoinPayoutFailureHandler
{
    public function __construct(
        private ActivityLogger $activityLogger,
        private DeveloperWebhookEventDispatcher $webhookDispatcher
    ) {
    }

    public function failBeforeBroadcast(
        BitcoinPayout $payout,
        string $reason,
        bool $allowPreparedTransaction = false
    ): void {
        $failed = DB::transaction(function () use (
            $payout,
            $reason,
            $allowPreparedTransaction
        ) {
            $locked = BitcoinPayout::query()
                ->whereKey($payout->id)
                ->lockForUpdate()
                ->firstOrFail();

            /*
            * Never release a reservation after a broadcast attempt.
            * The transaction may already exist on the Bitcoin network.
            */
            if (
                $locked->broadcast_attempted_at !== null
                || in_array($locked->status, [
                    BitcoinPayout::STATUS_BROADCAST_UNKNOWN,
                    BitcoinPayout::STATUS_BROADCAST,
                    BitcoinPayout::STATUS_CONFIRMED,
                ], true)
            ) {
                return false;
            }

            /*
            * A persisted signed transaction must remain recoverable.
            * Generic exceptions must never release its reservation.
            *
            * Only an explicit Bitcoin Core mempool rejection may
            * authorize releasing a prepared transaction.
            */
            if (
                ! $allowPreparedTransaction
                && (
                    $locked->txid !== null
                    || $locked->signed_transaction_hex !== null
                    || $locked->transaction_prepared_at !== null
                )
            ) {
                return false;
            }

            /*
            * Do not rewrite an already terminal payout.
            */
            if (! in_array($locked->status, [
                BitcoinPayout::STATUS_PENDING_2FA,
                BitcoinPayout::STATUS_AUTHORIZED,
                BitcoinPayout::STATUS_QUEUED,
            ], true)) {
                return false;
            }

            $locked->update([
                'status' => BitcoinPayout::STATUS_FAILED,
                'failure_reason' => mb_substr($reason, 0, 1000),
                'reservation_released_at' => $locked->reserved_at
                    ? now()
                    : null,
            ]);

            $this->webhookDispatcher->dispatchBitcoinPayoutFailed(
                $locked->fresh()
            );

            return true;
        }, 3);

        /*
        * Only log an actual state transition.
        */
        if (! $failed) {
            return;
        }

        app(\App\Middleware\Compliance\Limits\SharedTransactionLimitService::class)
            ->release('btc_layer1_send', $payout->reference, 'Bitcoin Core confirmed failure before broadcast.');

        $this->activityLogger->log(
            'bitcoin.payout_failed',
            $payout->user,
            'A Bitcoin payout failed before broadcast.',
            [
                'payout_reference' => $payout->reference,
                'reason' => mb_substr($reason, 0, 500),
            ]
        );
    }

}
