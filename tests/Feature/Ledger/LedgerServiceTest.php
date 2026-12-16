<?php

namespace Tests\Feature\Ledger;

use App\Models\BitcoinTransaction;
use App\Models\BtcMobileMoneyPayout;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerTransaction;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletAddress;
use App\Services\Ledger\LedgerService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class LedgerServiceTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A confirmed deposit creates a balanced double-entry journal.
     */
    public function test_confirmed_bitcoin_deposit_creates_balanced_journal(): void
    {
        $deposit = $this->createDeposit();

        $result = app(LedgerService::class)
            ->creditBitcoinDeposit($deposit);

        $this->assertTrue($result);

        $this->assertDatabaseHas('bitcoin_transactions', [
            'id' => $deposit->id,
            'status' => 'credited',
        ]);

        $this->assertNotNull($deposit->fresh()->credited_at);

        $journal = LedgerTransaction::query()
            ->where('bitcoin_transaction_id', $deposit->id)
            ->firstOrFail();

        $this->assertSame(
            'bitcoin-deposit:testnet4:' . $deposit->txid . ':' . $deposit->vout,
            $journal->reference
        );

        $this->assertSame('bitcoin_deposit', $journal->type);
        $this->assertSame('BTC', $journal->asset);
        $this->assertSame('testnet4', $journal->network);

        $entries = LedgerEntry::query()
            ->where('ledger_transaction_id', $journal->id)
            ->with('ledgerAccount')
            ->get();

        $this->assertCount(2, $entries);

        $debit = $entries->firstWhere('direction', 'debit');
        $credit = $entries->firstWhere('direction', 'credit');

        $this->assertNotNull($debit);
        $this->assertNotNull($credit);

        $this->assertSame(
            $deposit->amount_sats,
            $debit->amount_sats
        );

        $this->assertSame(
            $deposit->amount_sats,
            $credit->amount_sats
        );

        $this->assertSame(
            'BTC:CUSTODY:testnet4',
            $debit->ledgerAccount->code
        );

        $this->assertSame(
            'asset',
            $debit->ledgerAccount->account_type
        );

        $this->assertSame(
            'BTC:USER:' . $deposit->user_id . ':testnet4',
            $credit->ledgerAccount->code
        );

        $this->assertSame(
            'liability',
            $credit->ledgerAccount->account_type
        );

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $deposit->user_id,
            'event' => 'bitcoin.deposit.credited',
        ]);
    }

    /**
     * Reprocessing the same deposit must not create another credit.
     */
    public function test_duplicate_deposit_credit_is_idempotent(): void
    {
        $deposit = $this->createDeposit();

        $service = app(LedgerService::class);

        $firstResult = $service->creditBitcoinDeposit($deposit);
        $secondResult = $service->creditBitcoinDeposit($deposit->fresh());

        $this->assertTrue($firstResult);
        $this->assertFalse($secondResult);

        $this->assertSame(
            1,
            LedgerTransaction::query()
                ->where('bitcoin_transaction_id', $deposit->id)
                ->count()
        );

        $this->assertSame(
            2,
            LedgerEntry::query()
                ->whereHas('ledgerTransaction', function ($query) use ($deposit) {
                    $query->where('bitcoin_transaction_id', $deposit->id);
                })
                ->count()
        );

        $this->assertSame(
            1,
            DB::table('activity_logs')
                ->where('event', 'bitcoin.deposit.credited')
                ->where('user_id', $deposit->user_id)
                ->count()
        );
    }

    /**
     * A deposit cannot be credited below the configured threshold.
     */
    public function test_deposit_with_insufficient_confirmations_is_rejected(): void
    {
        config(['bitcoin.deposit_confirmations' => 2]);

        $deposit = $this->createDeposit([
            'confirmations' => 1,
        ]);

        $this->assertLedgerException(
            fn () => app(LedgerService::class)
                ->creditBitcoinDeposit($deposit),
            'Bitcoin deposit has insufficient confirmations.'
        );

        $this->assertDatabaseMissing('ledger_transactions', [
            'bitcoin_transaction_id' => $deposit->id,
        ]);

        $this->assertNotNull($deposit->fresh());
        $this->assertNull($deposit->fresh()->credited_at);
    }

    /**
     * A deposit must explicitly have confirmed status.
     */
    public function test_deposit_without_confirmed_status_is_rejected(): void
    {
        $deposit = $this->createDeposit([
            'status' => 'confirming',
            'confirmations' => 10,
        ]);

        $this->assertLedgerException(
            fn () => app(LedgerService::class)
                ->creditBitcoinDeposit($deposit),
            'Bitcoin deposit must have confirmed status before crediting.'
        );

        $this->assertDatabaseMissing('ledger_transactions', [
            'bitcoin_transaction_id' => $deposit->id,
        ]);
    }

    /**
     * An orphaned deposit cannot be credited.
     */
    public function test_orphaned_deposit_cannot_be_credited(): void
    {
        $deposit = $this->createDeposit([
            'status' => 'orphaned',
            'confirmations' => 10,
        ]);

        $this->assertLedgerException(
            fn () => app(LedgerService::class)
                ->creditBitcoinDeposit($deposit),
            'An orphaned or reversed deposit cannot be credited.'
        );

        $this->assertDatabaseMissing('ledger_transactions', [
            'bitcoin_transaction_id' => $deposit->id,
        ]);
    }

    /**
     * A reversed deposit cannot be credited.
     */
    public function test_reversed_deposit_cannot_be_credited(): void
    {
        $deposit = $this->createDeposit([
            'status' => 'reversed',
            'confirmations' => 10,
        ]);

        $this->assertLedgerException(
            fn () => app(LedgerService::class)
                ->creditBitcoinDeposit($deposit),
            'An orphaned or reversed deposit cannot be credited.'
        );

        $this->assertDatabaseMissing('ledger_transactions', [
            'bitcoin_transaction_id' => $deposit->id,
        ]);
    }

    /**
     * Zero-value deposits must not create ledger entries.
     */
    public function test_zero_value_deposit_is_rejected(): void
    {
        $deposit = $this->createDeposit([
            'amount_sats' => 0,
        ]);

        $this->assertLedgerException(
            fn () => app(LedgerService::class)
                ->creditBitcoinDeposit($deposit),
            'Bitcoin deposit amount must be greater than zero.'
        );

        $this->assertDatabaseMissing('ledger_transactions', [
            'bitcoin_transaction_id' => $deposit->id,
        ]);
    }

    /**
     * A journal header cannot be committed before its entries are posted.
     */
    public function test_database_rejects_a_journal_header_without_entries(): void
    {
        $deposit = $this->createDeposit();

        $reference = sprintf(
            'bitcoin-deposit:%s:%s:%d',
            $deposit->network,
            $deposit->txid,
            $deposit->vout
        );

        try {
            DB::transaction(function () use ($deposit, $reference): void {
                LedgerTransaction::create([
                    'reference' => $reference,
                    'type' => 'bitcoin_deposit',
                    'asset' => 'BTC',
                    'network' => $deposit->network,
                    'description' => 'Incomplete test journal.',
                    'bitcoin_transaction_id' => $deposit->id,
                    'metadata' => [],
                    'posted_at' => now(),
                ]);

                DB::statement('SET CONSTRAINTS ledger_transactions_balanced_check IMMEDIATE');
            });
            $this->fail('PostgreSQL must reject a journal header without entries.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('at least two entries', strtolower($exception->getMessage()));
        }

        $this->assertDatabaseMissing('ledger_transactions', ['reference' => $reference]);
        $this->assertNull($deposit->fresh()->credited_at);
        $this->assertSame(0, LedgerEntry::query()->count());
    }

    /**
     * Create a user, wallet, address and confirmed Bitcoin output.
     */

    public function test_verified_lightning_funding_posts_a_balanced_journal_and_is_idempotent(): void
    {
        $payout = $this->createLightningPayout();
        $service = app(LedgerService::class);

        $this->assertTrue($service->creditLightningMobileMoneyFunding($payout));

        $journal = LedgerTransaction::query()
            ->where('reference', 'lightning-deposit:' . $payout->lightning_payment_hash)
            ->firstOrFail();

        $entries = LedgerEntry::query()
            ->where('ledger_transaction_id', $journal->id)
            ->with('ledgerAccount')
            ->get();

        $this->assertCount(2, $entries);

        $debit = $entries->firstWhere('direction', 'debit');
        $credit = $entries->firstWhere('direction', 'credit');

        $this->assertNotNull($debit);
        $this->assertNotNull($credit);
        $this->assertSame('BTC:LIGHTNING:CUSTODY:testnet4', $debit->ledgerAccount->code);
        $this->assertSame('asset', $debit->ledgerAccount->account_type);
        $this->assertSame('BTC:USER:' . $payout->user_id . ':testnet4', $credit->ledgerAccount->code);
        $this->assertSame('liability', $credit->ledgerAccount->account_type);
        $this->assertSame(100_000, (int) $debit->amount_sats);
        $this->assertSame(100_000, (int) $credit->amount_sats);

        $this->assertFalse($service->creditLightningMobileMoneyFunding($payout->fresh()));
        $this->assertSame(1, LedgerTransaction::query()->where('reference', $journal->reference)->count());
        $this->assertSame(2, LedgerEntry::query()->where('ledger_transaction_id', $journal->id)->count());
    }

    public function test_existing_lightning_journal_with_incomplete_entries_is_rejected(): void
    {
        $payout = $this->createLightningPayout();
        $service = app(LedgerService::class);

        $this->assertTrue($service->creditLightningMobileMoneyFunding($payout));

        $journal = LedgerTransaction::query()
            ->where('reference', 'lightning-deposit:' . $payout->lightning_payment_hash)
            ->firstOrFail();

        LedgerEntry::query()
            ->where('ledger_transaction_id', $journal->id)
            ->where('direction', 'credit')
            ->delete();

        $this->assertLedgerException(
            fn () => $service->creditLightningMobileMoneyFunding($payout->fresh()),
            'Existing Lightning ledger journal is not a complete double-entry posting.'
        );
    }

    private function createDeposit(array $overrides = []): BitcoinTransaction
    {
        $user = User::factory()->create();

        $wallet = Wallet::create([
            'user_id' => $user->getKey(),
            'asset' => 'BTC',
            'network' => 'testnet4',
            'status' => 'active',
        ]);

        $address = WalletAddress::create([
            'wallet_id' => $wallet->id,
            'address' => 'tb1q' . strtolower(fake()->unique()->bothify('??????????????????????????????????')),
            'network' => 'testnet4',
            'address_type' => 'bech32',
            'label' => 'Test deposit address',
            'script_pub_key' => '0014' . str_repeat('a', 40),
            'status' => 'active',
            'is_used' => false,
        ]);

        $attributes = [
            'wallet_id' => $wallet->id,
            'wallet_address_id' => $address->id,
            'user_id' => $user->getKey(),
            'network' => 'testnet4',
            'txid' => str_repeat('a', 64),
            'vout' => 0,
            'amount_sats' => 100000,
            'confirmations' => 6,
            'block_hash' => str_repeat('b', 64),
            'block_height' => 157040,
            'status' => 'confirmed',
            'detected_at' => now(),
            'confirmed_at' => now(),
            'last_seen_at' => now(),
            'metadata' => [],
        ];

        return BitcoinTransaction::create(
            array_merge($attributes, $overrides)
        );
    }


    private function createLightningPayout(): BtcMobileMoneyPayout
    {
        $user = User::factory()->create();

        $wallet = Wallet::create([
            'user_id' => $user->getKey(),
            'asset' => 'BTC',
            'network' => 'testnet4',
            'status' => 'active',
        ]);

        return BtcMobileMoneyPayout::create([
            'user_id' => $user->getKey(),
            'wallet_id' => $wallet->id,
            'reference' => 'AFM-LIGHTNING-' . strtolower(fake()->unique()->lexify('??????')),
            'idempotency_key' => (string) \Illuminate\Support\Str::uuid(),
            'network' => 'testnet4',
            'operator' => 'MTN',
            'recipient_phone' => '237670000000',
            'amount_sats' => 100_000,
            'btc_usd_cents' => 10_000_000,
            'usd_xaf_milli' => 600_000,
            'xaf_per_btc' => 60_000_000_000,
            'gross_xaf' => 600,
            'provider_fee_xaf' => 6,
            'platform_fee_xaf' => 0,
            'payout_xaf' => 594,
            'btc_price_source' => 'test',
            'fx_rate_source' => 'test',
            'quote_expires_at' => now()->addHour(),
            'status' => BtcMobileMoneyPayout::STATUS_PROCESSING,
            'wallet_source' => 'lightning',
            'funding_source' => 'external',
            'funding_status' => 'lightning_payment_verified',
            'lightning_payment_hash' => str_repeat('c', 64),
            'lightning_payment_request' => 'lnbc1000n1testinvoice',
            'lightning_amount_msat' => 100_000_000,
            'lightning_invoice_state' => 'SETTLED',
            'lightning_expires_at' => now()->addMinutes(30),
            'lightning_settled_at' => now(),
            'received_amount_sats' => 100_000,
        ]);
    }

    /**
     * Assert a ledger operation throws the expected exception.
     */
    private function assertLedgerException(
        callable $callback,
        string $expectedMessage
    ): void {
        try {
            $callback();

            $this->fail(
                'Expected RuntimeException was not thrown.'
            );
        } catch (RuntimeException $exception) {
            $this->assertSame(
                $expectedMessage,
                $exception->getMessage()
            );
        }
    }
}
