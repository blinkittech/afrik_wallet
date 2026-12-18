<?php

namespace Tests\Feature\Payouts;

use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerTransaction;
use App\Models\BitcoinTransaction;
use App\Models\PayoutTransaction;
use App\Models\TransactionLimitReservation;
use App\Models\User;
use App\Models\Wallet;
use App\Middleware\Payments\ValueObjects\PayoutExecutionOutcome;
use App\Middleware\Payments\ValueObjects\PayoutExecutionStatus;
use App\Middleware\Payments\Payouts\PayoutSettlementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CanonicalPayoutLedgerFundingTest extends TestCase
{
    use RefreshDatabase;

    public function test_canonical_only_debit_posts_one_generic_double_entry_journal(): void
    {
        $user = User::factory()->create();
        $wallet = Wallet::query()->create([
            'user_id' => $user->getKey(), 'asset' => 'BTC', 'network' => 'main', 'status' => 'active',
        ]);
        $userAccount = LedgerAccount::query()->create([
            'code' => 'BTC:USER:' . $user->getKey() . ':main',
            'user_id' => $user->getKey(), 'wallet_id' => $wallet->id,
            'name' => 'User BTC Liability', 'account_type' => 'liability',
            'asset' => 'BTC', 'network' => 'main', 'status' => 'active',
        ]);
        $custodyAccount = LedgerAccount::query()->create([
            'code' => 'BTC:CUSTODY:main', 'name' => 'Bitcoin Custody Asset',
            'account_type' => 'asset', 'asset' => 'BTC', 'network' => 'main', 'status' => 'active',
        ]);
        $reference = 'AFRIK-GENERIC-DEBIT-' . strtoupper(fake()->unique()->lexify('??????'));
        $payout = PayoutTransaction::query()->create([
            'legacy_btc_mobile_money_payout_id' => null,
            'user_id' => $user->getKey(), 'wallet_id' => $wallet->id,
            'reference' => $reference, 'idempotency_key' => (string) fake()->uuid(),
            'network' => 'main', 'country_code' => 'CM', 'currency_code' => 'XAF',
            'payout_rail' => 'mobile_money', 'operator' => 'MTN',
            'recipient_reference' => '237670000000', 'recipient_details' => ['phone' => '237670000000'],
            'wallet_source' => 'onchain', 'funding_source' => 'internal',
            'funding_status' => 'not_required', 'amount_sats' => 120000,
            'gross_amount_minor' => 50000, 'recipient_amount_minor' => 49000,
            'provider_fee_minor' => 1000, 'platform_fee_minor' => 0,
            'quote_snapshot' => ['test' => true], 'status' => PayoutTransaction::STATUS_PROCESSING,
            'authorized_at' => now(), 'reserved_at' => now(),
            'provider' => 'campay', 'provider_reference' => 'CAMPAY-GENERIC-REF',
            'provider_submission_claimed_at' => now(), 'provider_status' => 'PROCESSING',
        ]);

        $bitcoinTransaction = BitcoinTransaction::query()->create([
            'wallet_id' => $wallet->id, 'user_id' => $user->getKey(), 'network' => 'main',
            'txid' => str_repeat('a', 64), 'vout' => 0, 'amount_sats' => 200000,
            'confirmations' => 2, 'status' => 'credited', 'credited_at' => now()->subMinute(),
        ]);
        $deposit = LedgerTransaction::query()->create([
            'reference' => 'test-deposit:' . $reference, 'type' => 'bitcoin_deposit',
            'asset' => 'BTC', 'network' => 'main', 'description' => 'Test customer BTC funding',
            'metadata' => [], 'posted_at' => now()->subMinute(),
            'bitcoin_transaction_id' => $bitcoinTransaction->id,
        ]);
        LedgerEntry::query()->create([
            'ledger_transaction_id' => $deposit->id, 'ledger_account_id' => $custodyAccount->id,
            'direction' => 'debit', 'amount_sats' => 200000,
        ]);
        LedgerEntry::query()->create([
            'ledger_transaction_id' => $deposit->id, 'ledger_account_id' => $userAccount->id,
            'direction' => 'credit', 'amount_sats' => 200000,
        ]);
        TransactionLimitReservation::query()->create([
            'user_id' => $user->getKey(), 'transaction_type' => 'btc_fiat_payout',
            'transaction_reference' => $reference, 'country_code' => 'CM', 'kyc_status' => 'verified',
            'denomination' => 'XAF', 'amount' => 49000, 'status' => TransactionLimitReservation::RESERVED,
            'reserved_at' => now(),
        ]);

        $service = app(PayoutSettlementService::class);
        $this->assertTrue($service->debitForDispatch($payout));
        $this->assertFalse($service->debitForDispatch($payout));

        $journal = LedgerTransaction::query()->where('reference', 'btc-payout:' . $reference)->firstOrFail();
        $this->assertSame('btc_fiat_payout_debit', $journal->type);
        $this->assertSame(2, LedgerEntry::query()->where('ledger_transaction_id', $journal->id)->count());
        $this->assertDatabaseHas('ledger_entries', [
            'ledger_transaction_id' => $journal->id,
            'ledger_account_id' => $userAccount->id,
            'direction' => 'debit', 'amount_sats' => 120000,
        ]);
        $this->assertDatabaseHas('ledger_entries', [
            'ledger_transaction_id' => $journal->id,
            'ledger_account_id' => $custodyAccount->id,
            'direction' => 'credit', 'amount_sats' => 120000,
        ]);
        $this->assertNotNull($payout->fresh()->ledger_posted_at);
        $balanceService = app(\App\Services\Bitcoin\BitcoinUserBalanceService::class);
        $this->assertSame(80000, $balanceService->getPostedBalanceForAccount($userAccount));

        $outcome = new PayoutExecutionOutcome(
            $reference, PayoutExecutionStatus::FAILED, 'XAF', null, '237670000000', 'MTN'
        );
        $service->fail($payout->fresh(), $outcome);
        $service->fail($payout->fresh(), $outcome);

        $this->assertDatabaseHas('ledger_transactions', [
            'reference' => 'btc-payout-refund:' . $reference, 'type' => 'btc_fiat_payout_refund',
        ]);
        $this->assertSame(200000, $balanceService->getPostedBalanceForAccount($userAccount));
        $this->assertSame(PayoutTransaction::STATUS_FAILED, $payout->fresh()->status);
        $this->assertNotNull($payout->fresh()->refunded_at);
        
        $debitJournal = LedgerTransaction::query()
            ->where('reference', 'btc-payout:' . $reference)
            ->firstOrFail();

        $refundJournal = LedgerTransaction::query()
            ->where('reference', 'btc-payout-refund:' . $reference)
            ->firstOrFail();

        // Each payout journal must contain exactly two entries.
        $this->assertSame(
            2,
            LedgerEntry::query()
                ->where('ledger_transaction_id', $debitJournal->id)
                ->count()
        );

        $this->assertSame(
            2,
            LedgerEntry::query()
                ->where('ledger_transaction_id', $refundJournal->id)
                ->count()
        );

        // Four entries belong to the payout debit and compensating refund.
        $this->assertSame(
            4,
            LedgerEntry::query()
                ->whereIn('ledger_transaction_id', [
                    $debitJournal->id,
                    $refundJournal->id,
                ])
                ->count()
        );

        // Six entries overall, including the original two-entry deposit.
        $this->assertSame(6, LedgerEntry::query()->count());
    }
}
