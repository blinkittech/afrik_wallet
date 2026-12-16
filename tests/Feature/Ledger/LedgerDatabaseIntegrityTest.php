<?php

namespace Tests\Feature\Ledger;

use App\Models\LedgerAccount;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LedgerDatabaseIntegrityTest extends TestCase
{
    use RefreshDatabase;

    public function test_postgres_accepts_a_balanced_journal_written_without_the_application_poster(): void
    {
        [$debit, $credit] = $this->accounts();

        DB::transaction(function () use ($debit, $credit): void {
            $journalId = $this->insertJournal('db-balanced-direct-write');
            $this->insertEntry($journalId, $debit->id, 'debit', 500);
            $this->insertEntry($journalId, $credit->id, 'credit', 500);
            $this->forceLedgerConstraints();
        });

        $this->assertDatabaseHas('ledger_transactions', ['reference' => 'db-balanced-direct-write']);
    }

    public function test_postgres_rejects_an_unbalanced_journal_even_when_application_poster_is_bypassed(): void
    {
        [$debit, $credit] = $this->accounts();

        try {
            DB::transaction(function () use ($debit, $credit): void {
                $journalId = $this->insertJournal('db-unbalanced-direct-write');
                $this->insertEntry($journalId, $debit->id, 'debit', 500);
                $this->insertEntry($journalId, $credit->id, 'credit', 499);
                $this->forceLedgerConstraints();
            });
            $this->fail('PostgreSQL must reject an unbalanced ledger journal.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('unbalanced', strtolower($exception->getMessage()));
        }

        $this->assertDatabaseMissing('ledger_transactions', ['reference' => 'db-unbalanced-direct-write']);
    }

    public function test_postgres_rejects_a_journal_with_fewer_than_two_entries(): void
    {
        [$debit] = $this->accounts();

        try {
            DB::transaction(function () use ($debit): void {
                $journalId = $this->insertJournal('db-incomplete-direct-write');
                $this->insertEntry($journalId, $debit->id, 'debit', 500);
                $this->forceLedgerConstraints();
            });
            $this->fail('PostgreSQL must reject a journal with fewer than two entries.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('at least two entries', strtolower($exception->getMessage()));
        }

        $this->assertDatabaseMissing('ledger_transactions', ['reference' => 'db-incomplete-direct-write']);
    }

    public function test_postgres_rejects_an_inactive_or_incompatible_account_on_direct_entry_insert(): void
    {
        [$debit, $credit] = $this->accounts();
        $credit->forceFill(['network' => 'mainnet'])->save();

        $this->expectException(QueryException::class);
        DB::transaction(function () use ($debit, $credit): void {
            $journalId = $this->insertJournal('db-incompatible-account');
            $this->insertEntry($journalId, $debit->id, 'debit', 500);
            $this->insertEntry($journalId, $credit->id, 'credit', 500);
        });
    }

    public function test_postgres_prevents_changing_asset_or_network_after_account_is_used(): void
    {
        [$debit] = $this->accounts();

        DB::transaction(function () use ($debit): void {
            $journalId = $this->insertJournal('db-used-account-identity');
            $credit = LedgerAccount::query()->create([
                'code' => 'TEST:CREDIT:' . fake()->unique()->numerify('######'),
                'name' => 'Test credit account',
                'account_type' => 'liability',
                'asset' => 'BTC',
                'network' => 'testnet4',
                'status' => 'active',
            ]);
            $this->insertEntry($journalId, $debit->id, 'debit', 500);
            $this->insertEntry($journalId, $credit->id, 'credit', 500);
            $this->forceLedgerConstraints();
        });

        $this->expectException(QueryException::class);
        DB::transaction(function () use ($debit): void {
            $debit->refresh()->forceFill(['network' => 'mainnet'])->save();
        });
    }

    public function test_postgres_prevents_changing_asset_or_network_after_journal_is_used(): void
    {
        [$debit, $credit] = $this->accounts();
        $journalId = null;

        DB::transaction(function () use ($debit, $credit, &$journalId): void {
            $journalId = $this->insertJournal('db-used-journal-identity');
            $this->insertEntry($journalId, $debit->id, 'debit', 500);
            $this->insertEntry($journalId, $credit->id, 'credit', 500);
            $this->forceLedgerConstraints();
        });

        $this->expectException(QueryException::class);
        DB::transaction(function () use ($journalId): void {
            DB::table('ledger_transactions')->where('id', $journalId)->update(['network' => 'mainnet']);
        });
    }

    private function accounts(): array
    {
        $debit = LedgerAccount::query()->create([
            'code' => 'TEST:DEBIT:' . fake()->unique()->numerify('######'),
            'name' => 'Test debit account',
            'account_type' => 'asset',
            'asset' => 'BTC',
            'network' => 'testnet4',
            'status' => 'active',
        ]);
        $credit = LedgerAccount::query()->create([
            'code' => 'TEST:CREDIT:' . fake()->unique()->numerify('######'),
            'name' => 'Test credit account',
            'account_type' => 'liability',
            'asset' => 'BTC',
            'network' => 'testnet4',
            'status' => 'active',
        ]);

        return [$debit, $credit];
    }

    private function insertJournal(string $reference): int
    {
        return (int) DB::table('ledger_transactions')->insertGetId([
            'reference' => $reference,
            'type' => 'test_journal',
            'asset' => 'BTC',
            'network' => 'testnet4',
            'description' => 'Direct database integrity test.',
            'metadata' => json_encode(['test' => true]),
            'posted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertEntry(int $journalId, int $accountId, string $direction, int $amount): void
    {
        DB::table('ledger_entries')->insert([
            'ledger_transaction_id' => $journalId,
            'ledger_account_id' => $accountId,
            'direction' => $direction,
            'amount_sats' => $amount,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function forceLedgerConstraints(): void
    {
        DB::statement('SET CONSTRAINTS ledger_transactions_balanced_check, ledger_entries_balanced_check IMMEDIATE');
    }
}
