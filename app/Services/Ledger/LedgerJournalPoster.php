<?php

namespace App\Services\Ledger;

use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerTransaction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * The single application-level write boundary for balanced BTC ledger journals.
 * Callers remain responsible for business authorization, source verification,
 * idempotency and locking their source records before posting.
 */
class LedgerJournalPoster
{
    /**
     * @param array<string, mixed> $header
     * @param array<int, array{account: LedgerAccount|int, direction: string, amount_sats: int}> $lines
     */
    public function post(array $header, array $lines): LedgerTransaction
    {
        return DB::transaction(function () use ($header, $lines): LedgerTransaction {
            foreach (['reference', 'type', 'asset', 'network'] as $required) {
                if (! isset($header[$required]) || trim((string) $header[$required]) === '') {
                    throw new InvalidArgumentException("Ledger journal {$required} is required.");
                }
            }

            if (strlen((string) $header['reference']) > 150
                || strlen((string) $header['type']) > 50
                || strlen((string) $header['asset']) > 10
                || strlen((string) $header['network']) > 20) {
                throw new InvalidArgumentException('Ledger journal header exceeds a supported field length.');
            }

            if (count($lines) < 2) {
                throw new InvalidArgumentException('A ledger journal requires at least two entries.');
            }

            $debits = 0;
            $credits = 0;
            $normalized = [];

            foreach ($lines as $line) {
                if (! isset($line['account'], $line['direction'], $line['amount_sats'])) {
                    throw new InvalidArgumentException('Every ledger entry requires an account, direction and amount.');
                }

                $direction = $line['direction'];
                $amount = filter_var($line['amount_sats'], FILTER_VALIDATE_INT);
                if (! in_array($direction, ['debit', 'credit'], true) || $amount === false || $amount <= 0) {
                    throw new InvalidArgumentException('Ledger entries require debit/credit direction and a positive integer amount.');
                }

                $accountId = $line['account'] instanceof LedgerAccount
                    ? $line['account']->getKey()
                    : $line['account'];
                $account = LedgerAccount::query()->whereKey($accountId)->lockForUpdate()->first();

                if (! $account || $account->status !== 'active'
                    || $account->asset !== $header['asset']
                    || ($account->network !== null && $account->network !== $header['network'])) {
                    throw new RuntimeException('Ledger entry account is missing, inactive, or incompatible with the journal asset/network.');
                }

                if ($direction === 'debit') {
                    if ($debits > PHP_INT_MAX - $amount) {
                        throw new InvalidArgumentException('Ledger debit total exceeds the supported integer range.');
                    }
                    $debits += $amount;
                } else {
                    if ($credits > PHP_INT_MAX - $amount) {
                        throw new InvalidArgumentException('Ledger credit total exceeds the supported integer range.');
                    }
                    $credits += $amount;
                }

                $normalized[] = [
                    'ledger_account_id' => $account->getKey(),
                    'direction' => $direction,
                    'amount_sats' => $amount,
                ];
            }

            if ($debits !== $credits) {
                throw new RuntimeException('Ledger journal is unbalanced. Debit and credit totals must match.');
            }

            $postedAt = $header['posted_at'] ?? now();
            if (! $postedAt instanceof Carbon && ! $postedAt instanceof \DateTimeInterface) {
                throw new InvalidArgumentException('Ledger posted_at must be a valid date/time value.');
            }

            $journal = LedgerTransaction::query()->create([
                'reference' => $header['reference'],
                'type' => $header['type'],
                'asset' => $header['asset'],
                'network' => $header['network'],
                'description' => $header['description'] ?? null,
                'metadata' => $header['metadata'] ?? null,
                'bitcoin_transaction_id' => $header['bitcoin_transaction_id'] ?? null,
                'posted_at' => $postedAt,
            ]);

            foreach ($normalized as $line) {
                LedgerEntry::query()->create([
                    'ledger_transaction_id' => $journal->getKey(),
                    ...$line,
                ]);
            }

            return $journal->load('entries');
        }, 3);
    }
}
