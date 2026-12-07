<?php

namespace App\Services\Ledger;

use App\Models\BitcoinTransaction;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerTransaction;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletAddress;
use App\Services\Activity\ActivityLogger;
use App\Services\Developer\DeveloperWebhookEventDispatcher;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class LedgerService
{
    public function __construct(
        private readonly ActivityLogger $activityLogger,
        private readonly DeveloperWebhookEventDispatcher $webhookEventDispatcher
    ) {}

    /**
     * Credit a confirmed Bitcoin deposit using a balanced journal.
     *
     * Debit:  AFRIK Bitcoin custody asset.
     * Credit: Customer Bitcoin liability.
     *
     * Returns true when a new credit is posted.
     * Returns false when the deposit was already credited.
     */
    public function creditBitcoinDeposit(
        BitcoinTransaction $deposit
    ): bool {
        return DB::transaction(function () use ($deposit) {

            $deposit = BitcoinTransaction::query()
                ->whereKey($deposit->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($deposit->credited_at !== null) {
                return false;
            }

            if (in_array($deposit->status, ['orphaned', 'reversed'], true)) {
                throw new RuntimeException(
                    'An orphaned or reversed deposit cannot be credited.'
                );
            }

            /*
             * A deposit must explicitly be confirmed.
             * A confirmation count alone is not sufficient.
             */
            if ($deposit->status !== 'confirmed') {
                throw new RuntimeException(
                    'Bitcoin deposit must have confirmed status before crediting.'
                );
            }

            $requiredConfirmations = max(
                1,
                (int) config('bitcoin.deposit_confirmations', 1)
            );

            if ((int) $deposit->confirmations < $requiredConfirmations) {
                throw new RuntimeException(
                    'Bitcoin deposit has insufficient confirmations.'
                );
            }

            if ((int) $deposit->amount_sats <= 0) {
                throw new RuntimeException(
                    'Bitcoin deposit amount must be greater than zero.'
                );
            }

            if (
                empty($deposit->txid)
                || $deposit->vout === null
                || empty($deposit->network)
            ) {
                throw new RuntimeException(
                    'Bitcoin deposit is missing required transaction details.'
                );
            }

            $wallet = Wallet::query()
                ->whereKey($deposit->wallet_id)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                (int) $wallet->user_id !== (int) $deposit->user_id
                || $wallet->network !== $deposit->network
                || $wallet->asset !== 'BTC'
                || $wallet->status !== 'active'
            ) {
                throw new RuntimeException(
                    'Bitcoin deposit wallet validation failed.'
                );
            }

            $walletAddress = WalletAddress::query()
                ->whereKey($deposit->wallet_address_id)
                ->lockForUpdate()
                ->first();

           if (
                !$walletAddress
                || (int) $walletAddress->wallet_id !== (int) $wallet->id
                || $walletAddress->network !== $deposit->network
                || !in_array($walletAddress->status, ['active', 'inactive'], true)
            ) {
                throw new RuntimeException(
                    'Bitcoin deposit address validation failed.'
                );
            }

            $user = User::query()
                ->whereKey($deposit->user_id)
                ->firstOrFail();

            /*
             * Unique reference based on the exact Bitcoin output.
             */
            $reference = sprintf(
                'bitcoin-deposit:%s:%s:%d',
                $deposit->network,
                $deposit->txid,
                $deposit->vout
            );

            /*
             * Check both possible idempotency identifiers.
             */
            $existingJournal = LedgerTransaction::query()
                ->where(function ($query) use ($deposit, $reference) {
                    $query
                        ->where('bitcoin_transaction_id', $deposit->id)
                        ->orWhere('reference', $reference);
                })
                ->lockForUpdate()
                ->first();

            if ($existingJournal) {
                $this->verifyExistingDepositJournal(
                    $existingJournal,
                    $deposit,
                    $reference
                );

                $deposit->update([
                    'status' => 'credited',
                    'confirmed_at' => $deposit->confirmed_at ?? now(),
                    'credited_at' => $existingJournal->posted_at,
                ]);

                return false;
            }

            /*
             * Create or retrieve AFRIK's shared custody asset account.
             */
            $custodyCode = 'BTC:CUSTODY:' . $deposit->network;

            $custodyAccount = LedgerAccount::query()
                ->firstOrCreate(
                    ['code' => $custodyCode],
                    [
                        'user_id' => null,
                        'wallet_id' => null,
                        'name' => 'Bitcoin Custody Asset',
                        'account_type' => 'asset',
                        'asset' => 'BTC',
                        'network' => $deposit->network,
                        'status' => 'active',
                    ]
                );

            $custodyAccount = LedgerAccount::query()
                ->whereKey($custodyAccount->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                $custodyAccount->user_id !== null
                || $custodyAccount->wallet_id !== null
                || $custodyAccount->account_type !== 'asset'
                || $custodyAccount->asset !== 'BTC'
                || $custodyAccount->network !== $deposit->network
                || $custodyAccount->status !== 'active'
            ) {
                throw new RuntimeException(
                    'Bitcoin custody ledger account validation failed.'
                );
            }

            /*
             * Create or retrieve the customer's Bitcoin liability account.
             */
            $customerCode = sprintf(
                'BTC:CUSTOMER:%d:%s',
                $user->id,
                $deposit->network
            );

            $customerAccount = LedgerAccount::query()
                ->firstOrCreate(
                    ['code' => $customerCode],
                    [
                        'user_id' => $user->id,
                        'wallet_id' => $wallet->id,
                        'name' => 'Customer Bitcoin Liability',
                        'account_type' => 'liability',
                        'asset' => 'BTC',
                        'network' => $deposit->network,
                        'status' => 'active',
                    ]
                );

            $customerAccount = LedgerAccount::query()
                ->whereKey($customerAccount->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                (int) $customerAccount->user_id !== (int) $user->id
                || (int) $customerAccount->wallet_id !== (int) $wallet->id
                || $customerAccount->account_type !== 'liability'
                || $customerAccount->asset !== 'BTC'
                || $customerAccount->network !== $deposit->network
                || $customerAccount->status !== 'active'
            ) {
                throw new RuntimeException(
                    'Customer Bitcoin liability account validation failed.'
                );
            }

            /*
             * Create the journal header.
             */
            $journal = LedgerTransaction::create([
                'reference' => $reference,
                'type' => 'bitcoin_deposit',
                'asset' => 'BTC',
                'network' => $deposit->network,
                'description' => 'Confirmed Bitcoin customer deposit.',
                'bitcoin_transaction_id' => $deposit->id,
                'metadata' => [
                    'txid' => $deposit->txid,
                    'vout' => $deposit->vout,
                    'amount_sats' => (int) $deposit->amount_sats,
                    'confirmations' => (int) $deposit->confirmations,
                ],
                'posted_at' => now(),
            ]);

            /*
             * Balanced double-entry posting.
             */
            LedgerEntry::create([
                'ledger_transaction_id' => $journal->id,
                'ledger_account_id' => $custodyAccount->id,
                'direction' => 'debit',
                'amount_sats' => $deposit->amount_sats,
            ]);

            LedgerEntry::create([
                'ledger_transaction_id' => $journal->id,
                'ledger_account_id' => $customerAccount->id,
                'direction' => 'credit',
                'amount_sats' => $deposit->amount_sats,
            ]);

            /*
             * Mark the Bitcoin output as credited.
             */
            $deposit->update([
                'status' => 'credited',
                'confirmed_at' => $deposit->confirmed_at ?? now(),
                'credited_at' => $journal->posted_at,
            ]);

            /*
            * Update the associated merchant payment request only after
            * the balanced ledger posting has been created.
            *
            * This runs inside the same database transaction.
            */
            app(
                \App\Services\Developer\DeveloperPaymentRequestLifecycleService::class
            )->syncForDeposit($deposit->fresh());

            /*
             * Financial activity audit.
             */
            $this->activityLogger->log(
                'bitcoin.deposit.credited',
                $user,
                'Bitcoin deposit credited to customer ledger.',
                [
                    'bitcoin_transaction_id' => $deposit->id,
                    'ledger_transaction_id' => $journal->id,
                    'txid' => $deposit->txid,
                    'vout' => $deposit->vout,
                    'amount_sats' => (int) $deposit->amount_sats,
                    'network' => $deposit->network,
                    'confirmations' => (int) $deposit->confirmations,
                ]
            );

            /*
            * Create webhook delivery records for the successful deposit.
            * The delivery job runs after this database transaction commits.
            */
            $this->webhookEventDispatcher->dispatchBitcoinDepositConfirmed(
                $deposit,
                $user
            );

            return true;
        }, 3);
    }

    /**
     * Post a verified Lightning-funded BTC-to-Mobile-Money invoice.
     * Debit Lightning channel custody and credit the customer's BTC liability.
     * Idempotency is enforced by a unique payment-hash-derived journal reference.
     */
    public function creditLightningMobileMoneyFunding(\App\Models\BtcMobileMoneyPayout $payout): bool
    {
        return DB::transaction(function () use ($payout) {
            $payout = \App\Models\BtcMobileMoneyPayout::query()->whereKey($payout->id)->lockForUpdate()->firstOrFail();
            if ($payout->wallet_source !== 'lightning' || $payout->funding_source !== 'external' || ! $payout->lightning_payment_hash
                || ! $payout->lightning_settled_at || $payout->lightning_invoice_state !== 'SETTLED'
                || (int) $payout->amount_sats <= 0
                || (int) $payout->received_amount_sats !== (int) $payout->amount_sats
                || (int) $payout->lightning_amount_msat !== (int) $payout->amount_sats * 1000) {
                throw new RuntimeException('Lightning funding is not independently verified.');
            }

            $reference = 'lightning-deposit:' . strtolower($payout->lightning_payment_hash);
            $existing = LedgerTransaction::query()->where('reference', $reference)->lockForUpdate()->first();

            $wallet = Wallet::query()->whereKey($payout->wallet_id)->lockForUpdate()->firstOrFail();
            if ((int) $wallet->user_id !== (int) $payout->user_id || $wallet->asset !== 'BTC'
                || $wallet->network !== $payout->network || $wallet->status !== 'active') {
                throw new RuntimeException('Lightning funding wallet validation failed.');
            }
            $custodyCode = 'BTC:LIGHTNING:CUSTODY:' . $payout->network;
            $custody = LedgerAccount::query()->firstOrCreate(['code' => $custodyCode], [
                'user_id' => null, 'wallet_id' => null, 'name' => 'Lightning Channel Custody Asset',
                'account_type' => 'asset', 'asset' => 'BTC', 'network' => $payout->network, 'status' => 'active',
            ]);
            $custody = LedgerAccount::query()->whereKey($custody->id)->lockForUpdate()->firstOrFail();
            if ($custody->user_id !== null || $custody->wallet_id !== null || $custody->account_type !== 'asset'
                || $custody->asset !== 'BTC' || $custody->network !== $payout->network || $custody->status !== 'active') {
                throw new RuntimeException('Lightning custody ledger account validation failed.');
            }

            $customerCode = sprintf('BTC:CUSTOMER:%d:%s', $payout->user_id, $payout->network);
            $customer = LedgerAccount::query()->firstOrCreate(['code' => $customerCode], [
                'user_id' => $payout->user_id, 'wallet_id' => $wallet->id,
                'name' => 'Customer Bitcoin Liability', 'account_type' => 'liability',
                'asset' => 'BTC', 'network' => $payout->network, 'status' => 'active',
            ]);
            $customer = LedgerAccount::query()->whereKey($customer->id)->lockForUpdate()->firstOrFail();
            if ((int) $customer->user_id !== (int) $payout->user_id || (int) $customer->wallet_id !== (int) $wallet->id
                || $customer->account_type !== 'liability' || $customer->asset !== 'BTC'
                || $customer->network !== $payout->network || $customer->status !== 'active') {
                throw new RuntimeException('Customer BTC liability account validation failed.');
            }

            if ($existing) {
                if ($existing->type !== 'lightning_deposit' || $existing->asset !== 'BTC'
                    || $existing->network !== $payout->network || $existing->posted_at === null
                    || (int) ($existing->metadata['amount_sats'] ?? 0) !== (int) $payout->amount_sats
                    || (int) ($existing->metadata['amount_msat'] ?? 0) !== (int) $payout->lightning_amount_msat
                    || ($existing->metadata['transfer_reference'] ?? null) !== $payout->reference
                    || ($existing->metadata['payment_hash'] ?? null) !== strtolower($payout->lightning_payment_hash)
                    || ($existing->metadata['verified'] ?? false) !== true) {
                    throw new RuntimeException('Existing Lightning ledger journal conflicts with the verified invoice.');
                }

                $entries = LedgerEntry::query()
                    ->where('ledger_transaction_id', $existing->id)
                    ->with('ledgerAccount')
                    ->lockForUpdate()
                    ->get();

                $expected = [
                    [
                        'code' => $custodyCode,
                        'direction' => 'debit',
                        'amount_sats' => (int) $payout->amount_sats,
                    ],
                    [
                        'code' => $customerCode,
                        'direction' => 'credit',
                        'amount_sats' => (int) $payout->amount_sats,
                    ],
                ];

                if ($entries->count() !== 2) {
                    throw new RuntimeException('Existing Lightning ledger journal is not a complete double-entry posting.');
                }

                foreach ($expected as $line) {
                    $matches = $entries->filter(function (LedgerEntry $entry) use ($line): bool {
                        return $entry->ledgerAccount?->code === $line['code']
                            && $entry->direction === $line['direction']
                            && (int) $entry->amount_sats === $line['amount_sats'];
                    });

                    if ($matches->count() !== 1) {
                        throw new RuntimeException('Existing Lightning ledger entries conflict with the verified invoice.');
                    }
                }

                return false;
            }

            $journal = LedgerTransaction::create([
                'reference' => $reference, 'type' => 'lightning_deposit', 'asset' => 'BTC',
                'network' => $payout->network, 'description' => 'Verified Lightning invoice funding for BTC to Mobile Money.',
                'bitcoin_transaction_id' => null,
                'metadata' => [
                    'transfer_reference' => $payout->reference,
                    'payment_hash' => strtolower($payout->lightning_payment_hash),
                    'amount_sats' => (int) $payout->amount_sats,
                    'amount_msat' => (int) $payout->lightning_amount_msat,
                    'verified' => true,
                    'source' => 'lnd_invoice_settlement',
                ],
                'posted_at' => now(),
            ]);
            LedgerEntry::create(['ledger_transaction_id' => $journal->id, 'ledger_account_id' => $custody->id,
                'direction' => 'debit', 'amount_sats' => (int) $payout->amount_sats]);
            LedgerEntry::create(['ledger_transaction_id' => $journal->id, 'ledger_account_id' => $customer->id,
                'direction' => 'credit', 'amount_sats' => (int) $payout->amount_sats]);

            return true;
        }, 3);
    }

    /** Post a settled generic Lightning receive invoice to the customer BTC liability. */
    public function creditLightningWalletReceive(\App\Models\LightningPayment $payment): bool
    {
        return DB::transaction(function () use ($payment): bool {
            $payment = \App\Models\LightningPayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($payment->direction !== 'incoming' || $payment->status !== 'succeeded'
                || ! $payment->settled_at || (int) $payment->amount_sats <= 0
                || (int) $payment->amount_msat !== (int) $payment->amount_sats * 1000) {
                throw new RuntimeException('Lightning receive invoice is not verified as settled.');
            }

            $wallet = Wallet::query()->whereKey($payment->wallet_id)->lockForUpdate()->firstOrFail();
            if ((int) $wallet->user_id !== (int) $payment->user_id || $wallet->asset !== 'BTC'
                || $wallet->network !== $payment->network || $wallet->status !== 'active') {
                throw new RuntimeException('Lightning receive wallet validation failed.');
            }

            $reference = 'lightning-wallet-deposit:' . strtolower($payment->payment_hash);
            $existing = LedgerTransaction::query()->where('reference', $reference)->lockForUpdate()->first();
            if ($existing) {
                if ($existing->type !== 'lightning_wallet_deposit' || $existing->network !== $payment->network
                    || $existing->asset !== 'BTC' || $existing->posted_at === null
                    || (int) ($existing->metadata['amount_sats'] ?? 0) !== (int) $payment->amount_sats
                    || (int) ($existing->metadata['amount_msat'] ?? 0) !== (int) $payment->amount_msat
                    || (int) ($existing->metadata['lightning_payment_id'] ?? 0) !== (int) $payment->id
                    || ($existing->metadata['payment_hash'] ?? null) !== strtolower($payment->payment_hash)
                    || ($existing->metadata['verified'] ?? false) !== true) {
                    throw new RuntimeException('Existing Lightning receive journal conflicts with the settled invoice.');
                }
                $this->assertLightningJournalEntries($existing, [
                    ['code' => 'BTC:LIGHTNING:CUSTODY:' . $payment->network, 'direction' => 'debit', 'amount' => (int) $payment->amount_sats, 'account_type' => 'asset'],
                    ['code' => sprintf('BTC:CUSTOMER:%d:%s', $payment->user_id, $payment->network), 'direction' => 'credit', 'amount' => (int) $payment->amount_sats, 'account_type' => 'liability'],
                ]);
                $payment->forceFill(['ledger_posted_at' => $existing->posted_at])->save();
                $this->webhookEventDispatcher->dispatchLightningDepositConfirmed($payment->fresh());
                return false;
            }

            $custody = $this->lightningLedgerAccount(
                'BTC:LIGHTNING:CUSTODY:' . $payment->network,
                'Lightning Channel Custody Asset', 'asset', null, null, $payment->network
            );
            $customer = $this->lightningLedgerAccount(
                sprintf('BTC:CUSTOMER:%d:%s', $payment->user_id, $payment->network),
                'Customer Bitcoin Liability', 'liability', $payment->user_id, $wallet->id, $payment->network
            );

            $journal = LedgerTransaction::create([
                'reference' => $reference,
                'type' => 'lightning_wallet_deposit',
                'asset' => 'BTC',
                'network' => $payment->network,
                'description' => 'Settled Lightning invoice received into AFRIK wallet.',
                'metadata' => [
                    'lightning_payment_id' => $payment->id,
                    'payment_hash' => strtolower($payment->payment_hash),
                    'amount_sats' => (int) $payment->amount_sats,
                    'amount_msat' => (int) $payment->amount_msat,
                    'verified' => true,
                    'source' => 'lnd_invoice_settlement',
                ],
                'posted_at' => now(),
            ]);

            LedgerEntry::create(['ledger_transaction_id' => $journal->id, 'ledger_account_id' => $custody->id, 'direction' => 'debit', 'amount_sats' => (int) $payment->amount_sats]);
            LedgerEntry::create(['ledger_transaction_id' => $journal->id, 'ledger_account_id' => $customer->id, 'direction' => 'credit', 'amount_sats' => (int) $payment->amount_sats]);
            $payment->forceFill(['ledger_posted_at' => $journal->posted_at])->save();
            $this->webhookEventDispatcher->dispatchLightningDepositConfirmed($payment->fresh());
            return true;
        }, 3);
    }

    /** Post a successful outgoing Lightning payment and its actual routing fee. */
    public function debitLightningWalletPayment(\App\Models\LightningPayment $payment): bool
    {
        return DB::transaction(function () use ($payment): bool {
            $payment = \App\Models\LightningPayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($payment->direction !== 'outgoing' || $payment->status !== 'succeeded'
                || ! $payment->settled_at || (int) $payment->amount_sats <= 0
                || (int) $payment->fee_sats < 0
                || (int) $payment->amount_sats > PHP_INT_MAX - (int) $payment->fee_sats
                || (int) $payment->total_debit_sats !== (int) $payment->amount_sats + (int) $payment->fee_sats) {
                throw new RuntimeException('Lightning payment is not verified as successfully settled.');
            }

            $wallet = Wallet::query()->whereKey($payment->wallet_id)->lockForUpdate()->firstOrFail();
            if ((int) $wallet->user_id !== (int) $payment->user_id || $wallet->asset !== 'BTC'
                || $wallet->network !== $payment->network || $wallet->status !== 'active') {
                throw new RuntimeException('Lightning payment wallet validation failed.');
            }

            $reference = 'lightning-wallet-payment:' . strtolower($payment->payment_hash);
            $existing = LedgerTransaction::query()->where('reference', $reference)->lockForUpdate()->first();
            if ($existing) {
                if ($existing->type !== 'lightning_wallet_payment' || $existing->network !== $payment->network
                    || $existing->asset !== 'BTC' || $existing->posted_at === null
                    || (int) ($existing->metadata['amount_sats'] ?? 0) !== (int) $payment->amount_sats
                    || (int) ($existing->metadata['fee_sats'] ?? 0) !== (int) $payment->fee_sats
                    || (int) ($existing->metadata['total_debit_sats'] ?? 0) !== (int) $payment->total_debit_sats
                    || (int) ($existing->metadata['lightning_payment_id'] ?? 0) !== (int) $payment->id
                    || ($existing->metadata['payment_hash'] ?? null) !== strtolower($payment->payment_hash)
                    || ($existing->metadata['verified'] ?? false) !== true) {
                    throw new RuntimeException('Existing Lightning payment journal conflicts with the successful payment.');
                }
                $expectedEntries = [
                    ['code' => sprintf('BTC:CUSTOMER:%d:%s', $payment->user_id, $payment->network), 'direction' => 'debit', 'amount' => (int) $payment->total_debit_sats, 'account_type' => 'liability'],
                    ['code' => 'BTC:LIGHTNING:CUSTODY:' . $payment->network, 'direction' => 'credit', 'amount' => (int) $payment->amount_sats, 'account_type' => 'asset'],
                ];
                if ((int) $payment->fee_sats > 0) {
                    $expectedEntries[] = ['code' => 'BTC:LIGHTNING:FEE_REVENUE:' . $payment->network, 'direction' => 'credit', 'amount' => (int) $payment->fee_sats, 'account_type' => 'revenue'];
                }
                $this->assertLightningJournalEntries($existing, $expectedEntries);
                $payment->forceFill(['ledger_posted_at' => $existing->posted_at])->save();
                $this->webhookEventDispatcher->dispatchLightningPaymentSettled($payment->fresh());
                return false;
            }

            $custody = $this->lightningLedgerAccount(
                'BTC:LIGHTNING:CUSTODY:' . $payment->network,
                'Lightning Channel Custody Asset', 'asset', null, null, $payment->network
            );
            $customer = $this->lightningLedgerAccount(
                sprintf('BTC:CUSTOMER:%d:%s', $payment->user_id, $payment->network),
                'Customer Bitcoin Liability', 'liability', $payment->user_id, $wallet->id, $payment->network
            );

            $entries = [
                ['account' => $customer, 'direction' => 'debit', 'amount' => (int) $payment->total_debit_sats],
                ['account' => $custody, 'direction' => 'credit', 'amount' => (int) $payment->amount_sats],
            ];
            if ((int) $payment->fee_sats > 0) {
                $feeRevenue = $this->lightningLedgerAccount(
                    'BTC:LIGHTNING:FEE_REVENUE:' . $payment->network,
                    'Lightning Routing Fee Revenue', 'revenue', null, null, $payment->network
                );
                $entries[] = ['account' => $feeRevenue, 'direction' => 'credit', 'amount' => (int) $payment->fee_sats];
            }

            $journal = LedgerTransaction::create([
                'reference' => $reference,
                'type' => 'lightning_wallet_payment',
                'asset' => 'BTC',
                'network' => $payment->network,
                'description' => 'Successful outgoing Lightning payment.',
                'metadata' => [
                    'lightning_payment_id' => $payment->id,
                    'payment_hash' => strtolower($payment->payment_hash),
                    'amount_sats' => (int) $payment->amount_sats,
                    'fee_sats' => (int) $payment->fee_sats,
                    'total_debit_sats' => (int) $payment->total_debit_sats,
                    'verified' => true,
                    'source' => 'lnd_payment_settlement',
                ],
                'posted_at' => now(),
            ]);

            foreach ($entries as $entry) {
                LedgerEntry::create([
                    'ledger_transaction_id' => $journal->id,
                    'ledger_account_id' => $entry['account']->id,
                    'direction' => $entry['direction'],
                    'amount_sats' => $entry['amount'],
                ]);
            }

            $payment->forceFill(['ledger_posted_at' => $journal->posted_at])->save();
            $this->webhookEventDispatcher->dispatchLightningPaymentSettled($payment->fresh());
            return true;
        }, 3);
    }

    private function assertLightningJournalEntries(LedgerTransaction $journal, array $expected): void
    {
        $entries = LedgerEntry::query()->where('ledger_transaction_id', $journal->id)
            ->with('ledgerAccount')->lockForUpdate()->get();
        if ($entries->count() !== count($expected)) {
            throw new RuntimeException('Existing Lightning journal does not contain the expected complete double-entry lines.');
        }
        foreach ($expected as $line) {
            $matches = $entries->filter(function (LedgerEntry $entry) use ($line, $journal): bool {
                return $entry->ledgerAccount?->code === $line['code']
                    && $entry->ledgerAccount?->account_type === ($line['account_type'] ?? null)
                    && $entry->ledgerAccount?->asset === 'BTC'
                    && $entry->ledgerAccount?->network === $journal->network
                    && $entry->ledgerAccount?->status === 'active'
                    && $entry->direction === $line['direction']
                    && (int) $entry->amount_sats === $line['amount'];
            });
            if ($matches->count() !== 1) {
                throw new RuntimeException('Existing Lightning journal entries conflict with the settled payment.');
            }
        }
    }

    private function lightningLedgerAccount(
        string $code, string $name, string $type, ?int $userId, ?int $walletId, string $network
    ): LedgerAccount {
        $account = LedgerAccount::query()->firstOrCreate(['code' => $code], [
            'user_id' => $userId,
            'wallet_id' => $walletId,
            'name' => $name,
            'account_type' => $type,
            'asset' => 'BTC',
            'network' => $network,
            'status' => 'active',
        ]);
        $account = LedgerAccount::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();
        $userMatches = $userId === null
            ? $account->user_id === null
            : (int) $account->user_id === $userId;
        $walletMatches = $walletId === null
            ? $account->wallet_id === null
            : (int) $account->wallet_id === $walletId;
        if (! $userMatches || ! $walletMatches
            || $account->account_type !== $type || $account->asset !== 'BTC'
            || $account->network !== $network || $account->status !== 'active') {
            throw new RuntimeException('Lightning ledger account configuration is invalid.');
        }
        return $account;
    }

    /**
     * Verify that an existing journal is a complete and correct
     * double-entry posting for this exact Bitcoin output.
     */
    private function verifyExistingDepositJournal(
        LedgerTransaction $journal,
        BitcoinTransaction $deposit,
        string $reference
    ): void {
        if (
            $journal->reference !== $reference
            || $journal->type !== 'bitcoin_deposit'
            || $journal->asset !== 'BTC'
            || $journal->network !== $deposit->network
            || (int) $journal->bitcoin_transaction_id !== (int) $deposit->id
            || $journal->posted_at === null
        ) {
            throw new RuntimeException(
                'Existing Bitcoin deposit journal has conflicting or incomplete details.'
            );
        }

        $expectedCustodyCode = 'BTC:CUSTODY:' . $deposit->network;

        $expectedCustomerCode = sprintf(
            'BTC:CUSTOMER:%d:%s',
            $deposit->user_id,
            $deposit->network
        );

        $entries = LedgerEntry::query()
            ->where('ledger_transaction_id', $journal->id)
            ->with('ledgerAccount')
            ->lockForUpdate()
            ->get();

        if ($entries->count() !== 2) {
            throw new RuntimeException(
                'Existing Bitcoin deposit journal does not contain exactly two entries.'
            );
        }

        $debit = $entries->first(
            fn (LedgerEntry $entry) => $entry->direction === 'debit'
        );

        $credit = $entries->first(
            fn (LedgerEntry $entry) => $entry->direction === 'credit'
        );

        if (!$debit || !$credit) {
            throw new RuntimeException(
                'Existing Bitcoin deposit journal is not balanced by direction.'
            );
        }

        if (
            (int) $debit->amount_sats !== (int) $deposit->amount_sats
            || (int) $credit->amount_sats !== (int) $deposit->amount_sats
            || (int) $debit->amount_sats !== (int) $credit->amount_sats
        ) {
            throw new RuntimeException(
                'Existing Bitcoin deposit journal amounts do not balance.'
            );
        }

        if (
            !$debit->ledgerAccount
            || !$credit->ledgerAccount
            || $debit->ledgerAccount->code !== $expectedCustodyCode
            || $credit->ledgerAccount->code !== $expectedCustomerCode
            || $debit->ledgerAccount->account_type !== 'asset'
            || $credit->ledgerAccount->account_type !== 'liability'
            || $debit->ledgerAccount->asset !== 'BTC'
            || $credit->ledgerAccount->asset !== 'BTC'
            || $debit->ledgerAccount->network !== $deposit->network
            || $credit->ledgerAccount->network !== $deposit->network
        ) {
            throw new RuntimeException(
                'Existing Bitcoin deposit journal contains incorrect ledger accounts.'
            );
        }
    }
}
