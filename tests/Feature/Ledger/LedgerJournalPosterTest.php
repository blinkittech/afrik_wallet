<?php

namespace Tests\Feature\Ledger;

use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerTransaction;
use App\Services\Ledger\LedgerJournalPoster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class LedgerJournalPosterTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_posts_a_balanced_journal_atomically(): void
    {
        [$debit, $credit] = $this->accounts();

        $journal = app(LedgerJournalPoster::class)->post($this->header('balanced-post'), [
            ['account' => $debit, 'direction' => 'debit', 'amount_sats' => 1250],
            ['account' => $credit, 'direction' => 'credit', 'amount_sats' => 1250],
        ]);

        $this->assertSame('balanced-post', $journal->reference);
        $this->assertSame(2, LedgerEntry::query()->where('ledger_transaction_id', $journal->id)->count());
        $this->assertSame(1250, (int) LedgerEntry::query()->where('ledger_transaction_id', $journal->id)->where('direction', 'debit')->sum('amount_sats'));
        $this->assertSame(1250, (int) LedgerEntry::query()->where('ledger_transaction_id', $journal->id)->where('direction', 'credit')->sum('amount_sats'));
    }

    public function test_it_rejects_unbalanced_journal_without_persisting_anything(): void
    {
        [$debit, $credit] = $this->accounts();

        try {
            app(LedgerJournalPoster::class)->post($this->header('unbalanced-post'), [
                ['account' => $debit, 'direction' => 'debit', 'amount_sats' => 1250],
                ['account' => $credit, 'direction' => 'credit', 'amount_sats' => 1249],
            ]);
            $this->fail('An unbalanced journal must be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Ledger journal is unbalanced. Debit and credit totals must match.', $exception->getMessage());
        }

        $this->assertDatabaseMissing('ledger_transactions', ['reference' => 'unbalanced-post']);
        $this->assertDatabaseCount('ledger_entries', 0);
    }

    public function test_it_rejects_inactive_or_incompatible_accounts(): void
    {
        [$debit, $credit] = $this->accounts();
        $credit->forceFill(['network' => 'mainnet'])->save();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Ledger entry account is missing, inactive, or incompatible with the journal asset/network.');

        app(LedgerJournalPoster::class)->post($this->header('wrong-network-post'), [
            ['account' => $debit, 'direction' => 'debit', 'amount_sats' => 100],
            ['account' => $credit, 'direction' => 'credit', 'amount_sats' => 100],
        ]);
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

    private function header(string $reference): array
    {
        return [
            'reference' => $reference,
            'type' => 'test_journal',
            'asset' => 'BTC',
            'network' => 'testnet4',
            'description' => 'Ledger journal poster test.',
            'metadata' => ['test' => true],
            'posted_at' => now(),
        ];
    }
}
