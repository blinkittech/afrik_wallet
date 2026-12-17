<?php

namespace App\Services\Bitcoin;

use App\Models\BitcoinPayout;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerTransaction;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Posts and validates the Bitcoin Layer One payout ledger journal.
 *
 * This service owns only the accounting settlement boundary. It does not
 * broadcast transactions, alter payout reservations, or decide whether a
 * Bitcoin transaction is safe to settle. Callers must establish that the
 * payout has reached a broadcast/confirmed state before invoking settle().
 */
class BitcoinPayoutLedgerSettlementService
{
    public function settle(BitcoinPayout $payout): void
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
            $ledgerTransaction = app(\App\Services\Ledger\LedgerJournalPoster::class)->post([
                'reference' => $reference,
                'type' => 'bitcoin_withdrawal',
                'asset' => 'BTC',
                'network' => $lockedPayout->network,
                'description' => 'Bitcoin payout ' . $lockedPayout->reference,
                'metadata' => $expectedMetadata,
                'posted_at' => now(),
            ], [
                ['account' => $userAccount, 'direction' => 'debit', 'amount_sats' => (int) $totalDebit],
                ['account' => $custodyAccount, 'direction' => 'credit', 'amount_sats' => (int) $totalDebit],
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
}
