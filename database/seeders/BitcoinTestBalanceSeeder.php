<?php

namespace Database\Seeders;

use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerTransaction;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class BitcoinTestBalanceSeeder extends Seeder
{
    private const USER_EMAIL = 'rosehchambah99@gmail.com';

    private const AMOUNT_SATS = 100_000_000; // 1 BTC

    private const REFERENCE = 'AFRIK-DEV-BTC-TEST-CREDIT-ROSEH-1BTC';

    public function run(): void
    {
        // Never seed artificial Bitcoin balances in production.
        if (app()->environment('production')) {
            throw new RuntimeException(
                'Bitcoin test balances cannot be seeded in production.'
            );
        }

        $network = config('bitcoin.network');

        if (! in_array($network, ['testnet4', 'regtest'], true)) {
            throw new RuntimeException(
                'This seeder only supports testnet4 or regtest.'
            );
        }

        DB::transaction(function () use ($network) {

            // Prevent duplicate credits when the seeder is executed again.
            $existingTransaction = LedgerTransaction::query()
                ->where('reference', self::REFERENCE)
                ->lockForUpdate()
                ->first();

            if ($existingTransaction) {
                $this->command?->warn(
                    'The 1 BTC test balance has already been seeded.'
                );

                return;
            }

            // Find the target user.
            $user = User::query()
                ->where('email', self::USER_EMAIL)
                ->first();

            if (! $user) {
                throw new RuntimeException(
                    'User not found: ' . self::USER_EMAIL
                );
            }

            // Get the user's existing Bitcoin wallet.
            $wallet = $user->wallets()
                ->where('asset', 'BTC')
                ->first();

            if (! $wallet) {
                throw new RuntimeException(
                    'Bitcoin wallet not found for ' . self::USER_EMAIL
                );
            }

            $userAccountCode = sprintf(
                'BTC:USER:%s:%s',
                $user->id,
                $network
            );

            $custodyAccountCode = 'BTC:CUSTODY:' . $network;

            /*
             * Create or retrieve the user's Bitcoin liability account.
             */
            $userAccount = LedgerAccount::query()->firstOrCreate(
                ['code' => $userAccountCode],
                [
                    'user_id' => $user->id,
                    'wallet_id' => $wallet->id,
                    'name' => 'User Bitcoin Liability',
                    'account_type' => 'liability',
                    'asset' => 'BTC',
                    'network' => $network,
                    'status' => 'active',
                ]
            );

            $userAccount = LedgerAccount::query()
                ->whereKey($userAccount->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Validate the user's ledger account.
            if (
                (string) $userAccount->user_id !== (string) $user->id
                || (int) $userAccount->wallet_id !== (int) $wallet->id
                || $userAccount->account_type !== 'liability'
                || $userAccount->asset !== 'BTC'
                || $userAccount->network !== $network
                || $userAccount->status !== 'active'
            ) {
                throw new RuntimeException(
                    'User Bitcoin liability account validation failed.'
                );
            }

            /*
             * Create or retrieve AFRIK's shared custody asset account.
             */
            $custodyAccount = LedgerAccount::query()->firstOrCreate(
                ['code' => $custodyAccountCode],
                [
                    'user_id' => null,
                    'wallet_id' => null,
                    'name' => 'Bitcoin Custody Asset',
                    'account_type' => 'asset',
                    'asset' => 'BTC',
                    'network' => $network,
                    'status' => 'active',
                ]
            );

            $custodyAccount = LedgerAccount::query()
                ->whereKey($custodyAccount->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Validate the shared custody account.
            if (
                $custodyAccount->user_id !== null
                || $custodyAccount->wallet_id !== null
                || $custodyAccount->account_type !== 'asset'
                || $custodyAccount->asset !== 'BTC'
                || $custodyAccount->network !== $network
                || $custodyAccount->status !== 'active'
            ) {
                throw new RuntimeException(
                    'Bitcoin custody ledger account validation failed.'
                );
            }

            /*
             * Create the test credit journal.
             */
            $transaction = LedgerTransaction::query()->create([
                'reference' => self::REFERENCE,
                'type' => 'bitcoin_test_credit',
                'asset' => 'BTC',
                'network' => $network,
                'description' => 'Development test funding - 1 BTC',
                'metadata' => [
                    'source' => 'development_seeder',
                    'simulated' => true,
                    'user_email' => self::USER_EMAIL,
                    'amount_sats' => self::AMOUNT_SATS,
                    'warning' => 'Not backed by real Bitcoin. Never broadcast.',
                ],
                'posted_at' => now(),
            ]);

            /*
             * Balanced double-entry posting.
             *
             * Credit user liability.
             * Debit custody asset.
             */
            LedgerEntry::query()->create([
                'ledger_transaction_id' => $transaction->id,
                'ledger_account_id' => $userAccount->id,
                'direction' => 'credit',
                'amount_sats' => self::AMOUNT_SATS,
            ]);

            LedgerEntry::query()->create([
                'ledger_transaction_id' => $transaction->id,
                'ledger_account_id' => $custodyAccount->id,
                'direction' => 'debit',
                'amount_sats' => self::AMOUNT_SATS,
            ]);
        }, 3);

        $this->command?->info(
            'Successfully seeded 1 BTC (100,000,000 sats) for '
            . self::USER_EMAIL
        );

        $this->command?->warn(
            'This is simulated test funding and is not backed by real Bitcoin.'
        );
    }
}
