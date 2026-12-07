<?php

namespace Tests\Feature\Lightning;

use App\Models\LedgerEntry;
use App\Models\LedgerTransaction;
use App\Models\LightningPayment;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Bitcoin\BitcoinCustomerBalanceService;
use App\Services\Ledger\LedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LightningWalletLedgerTest extends TestCase
{
    use RefreshDatabase;

    public function test_settled_lightning_receive_credits_customer_balance_idempotently(): void
    {
        [$user, $wallet] = $this->wallet();
        $payment = $this->payment($user->getKey(), $wallet->id, [
            'direction' => 'incoming',
            'status' => 'succeeded',
            'amount_sats' => 12000,
            'amount_msat' => 12000000,
            'settled_at' => now(),
        ]);

        $ledger = app(LedgerService::class);
        $this->assertTrue($ledger->creditLightningWalletReceive($payment));
        $this->assertFalse($ledger->creditLightningWalletReceive($payment->fresh()));

        $journal = LedgerTransaction::query()->where('reference', 'lightning-wallet-deposit:' . $payment->payment_hash)->firstOrFail();
        $entries = LedgerEntry::query()->where('ledger_transaction_id', $journal->id)->get();
        $this->assertCount(2, $entries);
        $debit = $entries->firstWhere('direction', 'debit');
        $credit = $entries->firstWhere('direction', 'credit');
        $this->assertSame(12000, (int) $debit->amount_sats);
        $this->assertSame(12000, (int) $credit->amount_sats);

        $account = \App\Models\LedgerAccount::query()
            ->where('code', 'BTC:CUSTOMER:' . $user->getKey() . ':testnet4')->firstOrFail();
        $this->assertSame(12000, app(BitcoinCustomerBalanceService::class)->getPostedBalanceForAccount($account));
    }

    public function test_successful_lightning_send_debits_amount_and_actual_fee(): void
    {
        [$user, $wallet] = $this->wallet();
        $incoming = $this->payment($user->getKey(), $wallet->id, [
            'direction' => 'incoming', 'status' => 'succeeded', 'amount_sats' => 50000,
            'amount_msat' => 50000000, 'settled_at' => now(),
        ]);
        $ledger = app(LedgerService::class);
        $ledger->creditLightningWalletReceive($incoming);

        $outgoing = $this->payment($user->getKey(), $wallet->id, [
            'direction' => 'outgoing', 'status' => 'succeeded', 'amount_sats' => 20000,
            'amount_msat' => 20000000, 'fee_limit_sats' => 100,
            'fee_sats' => 3, 'total_debit_sats' => 20003, 'settled_at' => now(),
        ]);
        $this->assertTrue($ledger->debitLightningWalletPayment($outgoing));

        $journal = LedgerTransaction::query()->where('reference', 'lightning-wallet-payment:' . $outgoing->payment_hash)->firstOrFail();
        $entries = LedgerEntry::query()->where('ledger_transaction_id', $journal->id)->with('ledgerAccount')->get();
        $this->assertCount(3, $entries);
        $customerDebit = $entries->first(fn ($entry) => $entry->ledgerAccount->code === 'BTC:CUSTOMER:' . $user->getKey() . ':testnet4');
        $this->assertSame(20003, (int) $customerDebit->amount_sats);

        $account = \App\Models\LedgerAccount::query()
            ->where('code', 'BTC:CUSTOMER:' . $user->getKey() . ':testnet4')->firstOrFail();
        $this->assertSame(29997, app(BitcoinCustomerBalanceService::class)->getPostedBalanceForAccount($account));
    }

    private function wallet(): array
    {
        $user = User::factory()->create();
        $wallet = Wallet::query()->create([
            'user_id' => $user->getKey(), 'asset' => 'BTC', 'network' => 'testnet4', 'status' => 'active',
        ]);
        return [$user, $wallet];
    }

    private function payment(string $userId, int $walletId, array $overrides = []): LightningPayment
    {
        static $counter = 0;
        $counter++;
        $hash = str_pad(dechex($counter), 64, '0', STR_PAD_LEFT);
        return LightningPayment::query()->create(array_merge([
            'user_id' => $userId,
            'wallet_id' => $walletId,
            'reference' => 'LN-TEST-' . $counter,
            'network' => 'testnet4',
            'direction' => 'incoming',
            'payment_hash' => $hash,
            'payment_request' => 'lntb-test-invoice-' . $counter,
            'amount_sats' => 1000,
            'amount_msat' => 1000000,
            'fee_limit_sats' => 0,
            'fee_sats' => 0,
            'total_debit_sats' => 0,
            'status' => 'pending',
            'expires_at' => now()->addMinutes(30),
            'metadata' => ['test' => true],
        ], $overrides));
    }
}
