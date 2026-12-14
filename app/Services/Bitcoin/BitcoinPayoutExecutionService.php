<?php

namespace App\Services\Bitcoin;

use App\Middleware\Contracts\Nodes\BitcoinNode;

use App\Models\BitcoinPayout;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerTransaction;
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

    /**
     * Reconcile a broadcast whose RPC response was uncertain.
     *
     * Never releases a reservation just because a transaction cannot
     * immediately be found.
     */
    private function reconcileLocked(BitcoinPayout $payout): BitcoinPayout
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

        $this->verifyFinalizedTransaction($decoded, $payout, (int) $payout->amount_sats);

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

        $this->settleLedger($payout);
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

    public function reconcile(BitcoinPayout $payout): BitcoinPayout
    {
        return $this->withWalletLock(function () use ($payout) {
            return $this->reconcileLocked($payout);
        });
    }

    /**
     * Retry ledger settlement after a successful broadcast.
     */
    public function settle(BitcoinPayout $payout): void
    {
        $this->withWalletLock(function () use ($payout) {
            $this->settleLedger($payout);
        });
    }

    private function buildSignAndBroadcast(
        BitcoinPayout $payout
        ): BitcoinPayout {
        $this->assertConfiguredNodeNetwork($payout->network);

        $addressCheck = $this->rpc->call(
            'validateaddress',
            [$payout->recipient_address],
            true
        );

        if (
            ! is_array($addressCheck)
            || ($addressCheck['isvalid'] ?? null) !== true
        ) {
            throw new RuntimeException('The recipient address is invalid.');
        }

        $amountBtc = (float) $this->satoshisToBtc(
            (int) $payout->amount_sats
        );

        if (! is_finite($amountBtc) || $amountBtc <= 0) {
            throw new RuntimeException(
                'The Bitcoin payout amount is invalid.'
            );
        }

       // Bitcoin Core's fee_rate option expects sat/vB.
        $feeRateSatPerVbyte = (float) $payout->fee_rate_sat_vbyte;

        $created = $this->rpc->call(
            'walletcreatefundedpsbt',
            [
                [],
                [
                    $payout->recipient_address => $amountBtc,
                ],
                0,
                [
                    'add_inputs' => true,
                    'lockUnspents' => false,
                    'fee_rate' => $feeRateSatPerVbyte,
                ],
                true,
            ],
            true
        );

        if (
            ! is_array($created)
            || empty($created['psbt'])
            || ! isset($created['fee'])
        ) {
            throw new RuntimeException(
                'Bitcoin Core did not return a valid funded PSBT.'
            );
        }

        $actualFeeSats = $this->btcAmountToSatoshis($created['fee']);

        if ($actualFeeSats < 0) {
            throw new RuntimeException('Bitcoin Core returned an invalid fee.');
        }

        $maximumFee = max(
            0,
            (int) config('bitcoin.payouts.max_fee_sats', 50000)
        );

        if ($actualFeeSats > $maximumFee) {
            throw new RuntimeException(
                'The network fee exceeds the configured maximum payout fee.'
            );
        }

        // Never charge more than the fee approved by the user.
        if ($actualFeeSats > $payout->fee_sats) {
            throw new RuntimeException(
                'The actual network fee exceeds the approved payout fee.'
            );
        }

        $processed = $this->rpc->call(
            'walletprocesspsbt',
            [
                $created['psbt'],
                true,
                'ALL',
                true,
            ],
            true
        );

        if (
            ! is_array($processed)
            || ! is_string($processed['psbt'] ?? null)
            || $processed['psbt'] === ''
            || ($processed['complete'] ?? null) !== true
        ) {
            throw new RuntimeException(
                'The configured Bitcoin wallet could not completely sign the payout.'
            );
        }

        $finalized = $this->rpc->call(
            'finalizepsbt',
            [$processed['psbt'], true],
            true
        );

        if (
            ! is_array($finalized)
            || ($finalized['complete'] ?? null) !== true
            || ! is_string($finalized['hex'] ?? null)
            || $finalized['hex'] === ''
            || strlen($finalized['hex']) % 2 !== 0
            || ! ctype_xdigit($finalized['hex'])
        ) {
            throw new RuntimeException(
                'Bitcoin Core could not finalize the signed transaction.'
            );
        }

        $decoded = $this->rpc->call(
            'decoderawtransaction',
            [$finalized['hex']]
        );

        if (! is_array($decoded) || empty($decoded['txid'])) {
            throw new RuntimeException(
                'Bitcoin Core could not decode the finalized transaction.'
            );
        }

        $this->verifyFinalizedTransaction(
            $decoded,
            $payout,
            (int) $payout->amount_sats
        );

        $txid = $decoded['txid'];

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

        // Validate against the node's mempool policy before broadcast.
        $mempool = $this->rpc->call(
            'testmempoolaccept',
            [[$finalized['hex']]]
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

            if ($this->isAlreadyKnownMempoolRejection($reason)) {
                $this->preservePreparedPayoutForReconciliation(
                    $payout,
                    $reason,
                    'initial_preflight'
                );

                throw new RuntimeException(
                    'Bitcoin Core reports that the prepared transaction is already known. The payout remains reserved for reconciliation.'
                );
            }

            $this->failBeforeBroadcast($payout, $reason, true);

            throw new RuntimeException(
                'Bitcoin Core rejected the prepared transaction: ' . $reason
            );
        }

        /*
         * Set broadcast_unknown before submitting the transaction.
         * If the RPC times out, funds remain reserved and the payout
         * must be reconciled instead of automatically retried.
         */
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

        try {
            $broadcastTxid = $this->rpc->call(
                'sendrawtransaction',
                [$finalized['hex']]
            );
        } catch (Throwable $exception) {
            $this->activityLogger->log(
                'bitcoin.payout_broadcast_unknown',
                $payout->user,
                'Bitcoin broadcast result is unknown and requires reconciliation.',
                [
                    'payout_reference' => $payout->reference,
                    'txid' => $txid,
                ]
            );

            throw new RuntimeException(
                'The broadcast result is uncertain. Funds remain reserved while the transaction is reconciled.',
                0,
                $exception
            );
        }

        if (! is_string($broadcastTxid) || $broadcastTxid !== $txid) {
            throw new RuntimeException(
                'Bitcoin Core returned an unexpected transaction ID. Reconciliation is required.'
            );
        }

        $payout = DB::transaction(function () use ($payout, $broadcastTxid) {
            $locked = BitcoinPayout::query()
                ->whereKey($payout->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== BitcoinPayout::STATUS_BROADCAST_UNKNOWN) {
                throw new RuntimeException(
                    'Payout state changed after broadcast. Manual reconciliation is required.'
                );
            }

            $locked->update([
                'status' => BitcoinPayout::STATUS_BROADCAST,
                'broadcast_at' => now(),
                'txid' => $broadcastTxid,
            ]);

            $broadcastPayout = $locked->fresh();

            $this->webhookDispatcher->dispatchBitcoinPayoutBroadcast(
                $broadcastPayout
            );

            return $broadcastPayout;
        }, 3);

        // Settlement is idempotent using the unique ledger reference.
        $this->settleLedger($payout);

        $this->activityLogger->log(
            'bitcoin.payout_broadcast',
            $payout->user,
            'A Bitcoin payout was broadcast to the network.',
            [
                'payout_reference' => $payout->reference,
                'txid' => $broadcastTxid,
                'amount_sats' => $payout->amount_sats,
                'fee_sats' => $payout->fee_sats,
            ]
        );

        return $payout->fresh();
    }

   /**
     * Post the user liability debit and custody asset credit.
     *
     * This is safe to retry because the ledger reference is unique.
     * Existing journals are accepted only after strict validation.
     */
   private function settleLedger(BitcoinPayout $payout): void
    {
        DB::transaction(function () use ($payout) {
            $lockedPayout = BitcoinPayout::query()
                ->whereKey($payout->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! in_array($lockedPayout->status, [
                BitcoinPayout::STATUS_BROADCAST,
                BitcoinPayout::STATUS_CONFIRMED,
            ], true)) {
                throw new RuntimeException(
                    'Only broadcast payouts can be settled.'
                );
            }

            /*
            * Ensure the payout still has an active reservation.
            * Never settle a payout whose reservation is missing
            * or has already been released.
            */
            if (
                ! $lockedPayout->reserved_at
                || $lockedPayout->reservation_released_at !== null
            ) {
                throw new RuntimeException(
                    'The payout reservation is missing or has already been released. Manual review is required.'
                );
            }

            if (
                ! $lockedPayout->txid
                || ! preg_match('/^[a-f0-9]{64}$/i', $lockedPayout->txid)
            ) {
                throw new RuntimeException(
                    'A valid transaction ID is required before payout settlement.'
                );
            }

            $amount = (int) $lockedPayout->amount_sats;
            $fee = (int) $lockedPayout->fee_sats;
            $totalDebit = (int) $lockedPayout->total_debit_sats;

            if (
                $amount <= 0
                || $fee < 0
                || $totalDebit <= 0
                || $amount > PHP_INT_MAX - $fee
                || $totalDebit !== $amount + $fee
            ) {
                throw new RuntimeException(
                    'Payout accounting values are inconsistent. Manual review is required.'
                );
            }

            $reference = 'bitcoin-payout:'
                . $lockedPayout->network
                . ':' . $lockedPayout->reference;

            $userCode = sprintf(
                'BTC:USER:%s:%s',
                $lockedPayout->user_id,
                $lockedPayout->network
            );

            $custodyCode = sprintf(
                'BTC:CUSTODY:%s',
                $lockedPayout->network
            );

            /*
            * Lock and validate both ledger accounts before using them.
            */
            $userAccount = LedgerAccount::query()
                ->where('code', $userCode)
                ->lockForUpdate()
                ->first();

            $custodyAccount = LedgerAccount::query()
                ->where('code', $custodyCode)
                ->lockForUpdate()
                ->first();

            if (
                ! $userAccount
                || $userAccount->account_type !== 'liability'
                || $userAccount->asset !== 'BTC'
                || $userAccount->network !== $lockedPayout->network
                || $userAccount->status !== 'active'
                || (string) $userAccount->user_id !== (string) $lockedPayout->user_id
                || (int) $userAccount->wallet_id !== (int) $lockedPayout->wallet_id
            ) {
                throw new RuntimeException(
                    'The user Bitcoin liability account is invalid. Manual review is required.'
                );
            }

            if (
                ! $custodyAccount
                || $custodyAccount->account_type !== 'asset'
                || $custodyAccount->asset !== 'BTC'
                || $custodyAccount->network !== $lockedPayout->network
                || $custodyAccount->status !== 'active'
                || $custodyAccount->user_id !== null
                || $custodyAccount->wallet_id !== null
                || (int) $userAccount->id === (int) $custodyAccount->id
            ) {
                throw new RuntimeException(
                    'The custody Bitcoin asset account is invalid. Manual review is required.'
                );
            }

            $expectedMetadata = [
                'payout_reference' => $lockedPayout->reference,
                'recipient_address' => $lockedPayout->recipient_address,
                'txid' => strtolower($lockedPayout->txid),
                'amount_sats' => $amount,
                'fee_sats' => $fee,
                'total_debit_sats' => $totalDebit,
            ];

            $existing = LedgerTransaction::query()
                ->where('reference', $reference)
                ->lockForUpdate()
                ->first();

            /*
            * Existing journal: validate every relevant property.
            * Never repair or modify a malformed journal.
            */
            if ($existing) {
                $metadata = $existing->metadata;

                $metadataIsValid = is_array($metadata)
                    && ($metadata['payout_reference'] ?? null)
                        === $expectedMetadata['payout_reference']
                    && ($metadata['recipient_address'] ?? null)
                        === $expectedMetadata['recipient_address']
                    && strtolower((string) ($metadata['txid'] ?? ''))
                        === $expectedMetadata['txid']
                    && (int) ($metadata['amount_sats'] ?? -1)
                        === $expectedMetadata['amount_sats']
                    && (int) ($metadata['fee_sats'] ?? -1)
                        === $expectedMetadata['fee_sats']
                    && (int) ($metadata['total_debit_sats'] ?? -1)
                        === $expectedMetadata['total_debit_sats'];

                if (
                    $existing->type !== 'bitcoin_withdrawal'
                    || $existing->asset !== 'BTC'
                    || $existing->network !== $lockedPayout->network
                    || ! $existing->posted_at
                    || ! $metadataIsValid
                ) {
                    throw new RuntimeException(
                        'The existing payout journal metadata or properties do not match. Manual review is required.'
                    );
                }

                $entries = LedgerEntry::query()
                    ->where('ledger_transaction_id', $existing->id)
                    ->lockForUpdate()
                    ->get();

                $userDebits = $entries->filter(function ($entry) use (
                    $userAccount,
                    $totalDebit
                ) {
                    return (int) $entry->ledger_account_id
                            === (int) $userAccount->id
                        && $entry->direction === 'debit'
                        && (int) $entry->amount_sats === $totalDebit;
                });

                $custodyCredits = $entries->filter(function ($entry) use (
                    $custodyAccount,
                    $totalDebit
                ) {
                    return (int) $entry->ledger_account_id
                            === (int) $custodyAccount->id
                        && $entry->direction === 'credit'
                        && (int) $entry->amount_sats === $totalDebit;
                });

                if (
                    $entries->count() !== 2
                    || $userDebits->count() !== 1
                    || $custodyCredits->count() !== 1
                ) {
                    throw new RuntimeException(
                        'The existing payout journal entries do not match the expected accounting. Manual review is required.'
                    );
                }

                /*
                * Only a completely validated existing journal can repair
                * the payout's ledger marker.
                */
                $lockedPayout->update([
                    'ledger_posted_at' => $existing->posted_at,
                ]);

                return;
            }

            if ($lockedPayout->ledger_posted_at !== null) {
                throw new RuntimeException(
                    'The payout is marked as ledger-posted but its journal is missing. Manual review is required.'
                );
            }

            /*
            * Create a new journal.
            */
            $ledgerTransaction = LedgerTransaction::query()->create([
                'reference' => $reference,
                'type' => 'bitcoin_withdrawal',
                'asset' => 'BTC',
                'network' => $lockedPayout->network,
                'description' => 'Bitcoin payout ' . $lockedPayout->reference,
                'metadata' => $expectedMetadata,
                'posted_at' => now(),
            ]);

            LedgerEntry::query()->create([
                'ledger_transaction_id' => $ledgerTransaction->id,
                'ledger_account_id' => $userAccount->id,
                'direction' => 'debit',
                'amount_sats' => $totalDebit,
            ]);

            LedgerEntry::query()->create([
                'ledger_transaction_id' => $ledgerTransaction->id,
                'ledger_account_id' => $custodyAccount->id,
                'direction' => 'credit',
                'amount_sats' => $totalDebit,
            ]);

            /*
            * The journal and payout marker commit or roll back together.
            */
            $lockedPayout->update([
                'ledger_posted_at' => $ledgerTransaction->posted_at,
            ]);
        }, 3);
        $settled = BitcoinPayout::query()->find($payout->id);
        if ($settled?->ledger_posted_at !== null) {
            app(\App\Middleware\Compliance\Limits\SharedTransactionLimitService::class)
                ->consume('btc_layer1_send', $settled->reference);
        }
    }

    
    /**
     * Verify both the configured payout network and the actual Bitcoin Core
     * chain before signing, recovery or reconciliation.
     */
    private function assertConfiguredNodeNetwork(string $payoutNetwork): void
    {
        $configuredNetwork = (string) config('bitcoin.network', '');

        if ($configuredNetwork === '' || $payoutNetwork !== $configuredNetwork) {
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


    private function satoshisToBtc(int $satoshis): string
    {
        return sprintf(
            '%d.%08d',
            intdiv($satoshis, 100000000),
            $satoshis % 100000000
        );
    }

    private function btcAmountToSatoshis(mixed $amount): int
    {
        if (is_float($amount)) {
            if (! is_finite($amount) || $amount < 0 || $amount > 21000000) {
                throw new RuntimeException('Bitcoin Core returned an invalid BTC amount.');
            }

            // Bitcoin Core JSON decimals are decoded by Laravel as PHP floats.
            // At the 21-million-BTC supply bound, double precision remains
            // sufficiently fine to round a satoshi-denominated value safely.
            $value = sprintf('%.8F', $amount);
        } elseif (is_int($amount) || is_string($amount)) {
            $value = (string) $amount;
        } else {
            throw new RuntimeException('Bitcoin Core returned an invalid BTC amount.');
        }

        if (! preg_match('/^(0|[1-9][0-9]*)(?:\.([0-9]{1,8}))?$/', $value, $matches)) {
            throw new RuntimeException('Bitcoin Core returned an invalid BTC amount.');
        }

        $whole = $matches[1];
        $fraction = str_pad($matches[2] ?? '', 8, '0');
        $maximumWhole = 21000000;

        if ((int) $whole > $maximumWhole || ((int) $whole === $maximumWhole && (int) $fraction > 0)) {
            throw new RuntimeException('Bitcoin Core returned an amount outside the Bitcoin supply range.');
        }

        return ((int) $whole * 100000000) + (int) $fraction;
    }

        private function verifyFinalizedTransaction(
        array $decoded,
        BitcoinPayout $payout,
        int $expectedAmountSats
        ): void {
        if (
            empty($decoded['txid'])
            || ! preg_match('/^[a-f0-9]{64}$/i', $decoded['txid'])
        ) {
            throw new RuntimeException(
                'The finalized transaction has an invalid transaction ID.'
            );
        }

        if (
            empty($decoded['vout'])
            || ! is_array($decoded['vout'])
        ) {
            throw new RuntimeException(
                'The finalized transaction has no valid outputs.'
            );
        }

        $recipientMatches = 0;

        foreach ($decoded['vout'] as $output) {
            if (
                ! is_array($output)
                || ! isset($output['value'])
                || ! is_array($output['scriptPubKey'] ?? null)
            ) {
                throw new RuntimeException(
                    'The finalized transaction contains an invalid output.'
                );
            }

            $outputSats = $this->btcAmountToSatoshis(
                $output['value']
            );

            $script = $output['scriptPubKey'];

            $addresses = [];

            if (! empty($script['address']) && is_string($script['address'])) {
                $addresses[] = $script['address'];
            }

            if (! empty($script['addresses']) && is_array($script['addresses'])) {
                foreach ($script['addresses'] as $address) {
                    if (is_string($address)) {
                        $addresses[] = $address;
                    }
                }
            }

            $addresses = array_values(array_unique($addresses));

            if (in_array($payout->recipient_address, $addresses, true)) {
                $recipientMatches++;

                if ($outputSats !== $expectedAmountSats) {
                    throw new RuntimeException(
                        'The finalized transaction recipient amount does not match the approved payout.'
                    );
                }

                continue;
            }

            /*
            * Every additional output must be change owned by this wallet.
            * Unknown scripts and external outputs are rejected.
            */
            if (count($addresses) !== 1) {
                throw new RuntimeException(
                    'The finalized transaction contains an unrecognized non-recipient output.'
                );
            }

            $changeAddress = $addresses[0];

            $addressInfo = $this->rpc->call(
                'getaddressinfo',
                [$changeAddress],
                true
            );

            if (
                ! is_array($addressInfo)
                || ! array_key_exists('ismine', $addressInfo)
                || $addressInfo['ismine'] !== true
            ) {
                throw new RuntimeException(
                    'The finalized transaction contains an output that is not owned by the custody wallet.'
                );
            }
        }

        if ($recipientMatches !== 1) {
            throw new RuntimeException(
                'The finalized transaction must contain exactly one output to the approved recipient.'
            );
        }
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


    /**
     * Recover a prepared or uncertain payout using its exact persisted
     * signed transaction. This method never creates or signs a replacement.
     */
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
                $payout->network !== config('bitcoin.network')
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
                $this->assertConfiguredNodeNetwork($payout->network);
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

            /*
            * For an uncertain payout, first check whether the transaction
            * is already known to the wallet.
            */
            if ($wasUncertain) {
                $reconciled = $this->reconcileLocked($payout);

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

            $this->verifyFinalizedTransaction(
                $decoded,
                $payout,
                (int) $payout->amount_sats
            );

            /*
            * Check the exact same raw transaction against mempool policy.
            * A rejection does not prove that the transaction was never
            * broadcast, so preserve the reservation and current state.
            */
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

                if ($this->isAlreadyKnownMempoolRejection($reason)) {
                    $this->preservePreparedPayoutForReconciliation(
                        $payout,
                        $reason,
                        'recovery_preflight'
                    );

                    throw new RuntimeException(
                        'Bitcoin Core reports that the persisted transaction is already known. The payout remains reserved for reconciliation.'
                    );
                }

                $this->failBeforeBroadcast(
                    $payout,
                    $reason,
                    ! $wasUncertain
                );

                throw new RuntimeException($reason);
            }


            /*
            * Atomically mark a previously queued transaction as uncertain
            * before making the RPC call.
            */
            if (! $wasUncertain) {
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
                        'Payout state changed before recovery broadcast. No transaction was submitted.'
                    );
                }

                $payout = $payout->fresh();
            }

            /*
            * Submit only the exact transaction already stored in the DB.
            */
            try {
                $broadcastTxid = $this->rpc->call(
                    'sendrawtransaction',
                    [$rawTransaction]
                );
            } catch (Throwable $exception) {
                report($exception);

                $this->activityLogger->log(
                    'bitcoin.payout_recovery_unknown',
                    $payout->user,
                    'Recovery broadcast result remains uncertain.',
                    [
                        'payout_reference' => $payout->reference,
                        'txid' => $payout->txid,
                    ]
                );

                throw new RuntimeException(
                    'Recovery broadcast result is uncertain. The reservation remains active.',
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
                    'Recovery returned an unexpected transaction ID. Manual reconciliation is required.'
                );
            }

            $payout = DB::transaction(function () use (
                $payout,
                $broadcastTxid
            ) {
                $locked = BitcoinPayout::query()
                    ->whereKey($payout->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (
                    $locked->status
                    !== BitcoinPayout::STATUS_BROADCAST_UNKNOWN
                    || ! $locked->broadcast_attempted_at
                    || ! hash_equals(
                        strtolower($locked->txid),
                        strtolower($broadcastTxid)
                    )
                ) {
                    throw new RuntimeException(
                        'Payout state changed after recovery broadcast. Manual reconciliation is required.'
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

            $this->settleLedger($payout);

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

}
