<?php

namespace App\Services\Bitcoin;

use App\Models\LedgerAccount;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class BitcoinUserBalanceService
{
    public function getPostedBalanceForAccount(LedgerAccount $account): int
    {
        $this->assertUserAccount($account);

        $minimumConfirmations = max(
            1,
            (int) config('bitcoin.deposits.min_confirmations', 1)
        );

        $balance = DB::table('ledger_entries as entries')
            ->join(
                'ledger_transactions as journals',
                'journals.id',
                '=',
                'entries.ledger_transaction_id'
            )
            ->leftJoin(
                'bitcoin_transactions as bt',
                'bt.id',
                '=',
                'journals.bitcoin_transaction_id'
            )
            ->where('entries.ledger_account_id', $account->id)
            ->whereNotNull('journals.posted_at')
            ->where('journals.asset', 'BTC')
            ->where('journals.network', $account->network)
            ->where(function ($query) use ($account, $minimumConfirmations) {
                $query->where(function ($deposit) use (
                    $account,
                    $minimumConfirmations
                ) {
                    $deposit
                        ->where('journals.type', 'bitcoin_deposit')
                        ->where('entries.direction', 'credit')
                        ->where('bt.user_id', $account->user_id)
                        ->where('bt.wallet_id', $account->wallet_id)
                        ->whereColumn('bt.network', 'journals.network')
                        ->where('bt.status', 'credited')
                        ->whereNotNull('bt.credited_at')
                        ->where('bt.confirmations', '>=', $minimumConfirmations)
                        ->whereColumn('entries.amount_sats', 'bt.amount_sats')
                        ->whereRaw("bt.txid ~ '^[a-fA-F0-9]{64}$'");
                })->orWhere(function ($withdrawal) use ($account) {
                    $withdrawal
                        ->where('journals.type', 'bitcoin_withdrawal')
                        ->where('entries.direction', 'debit')
                        ->whereExists(function ($payout) use ($account) {
                            $payout
                                ->selectRaw('1')
                                ->from('bitcoin_payouts as payouts')
                                ->where('payouts.user_id', $account->user_id)
                                ->where('payouts.wallet_id', $account->wallet_id)
                                ->whereColumn('payouts.network', 'journals.network')
                                ->whereIn('payouts.status', ['broadcast', 'confirmed'])
                                ->whereNotNull('payouts.ledger_posted_at')
                                ->whereNotNull('payouts.broadcast_at')
                                ->whereNotNull('payouts.txid')
                                ->whereRaw("payouts.txid ~ '^[a-fA-F0-9]{64}$'")
                                ->whereColumn(
                                    'entries.amount_sats',
                                    'payouts.total_debit_sats'
                                )
                                ->whereRaw(
                                    "journals.reference = 'bitcoin-payout:' || payouts.network || ':' || payouts.reference"
                                )
                                ->whereRaw(
                                    "journals.metadata->>'payout_reference' = payouts.reference"
                                )
                                ->whereRaw(
                                    "lower(journals.metadata->>'txid') = lower(payouts.txid)"
                                )
                               ->whereRaw(
                                    "journals.metadata->>'amount_sats' = payouts.amount_sats::text"
                                )
                                ->whereRaw(
                                    "journals.metadata->>'fee_sats' = payouts.fee_sats::text"
                                )
                                ->whereRaw(
                                    "journals.metadata->>'total_debit_sats' = payouts.total_debit_sats::text"
                                );
                        });
                })->orWhere(function ($mobileMoney) use ($account) {
                    $mobileMoney
                        ->where('journals.type', 'btc_mobile_money_payout')
                        ->where('entries.direction', 'debit')
                        ->whereExists(function ($payout) use ($account) {
                            $payout
                                ->selectRaw('1')
                                ->from('btc_mobile_money_payouts as payouts')
                                ->where('payouts.user_id', $account->user_id)
                                ->where('payouts.wallet_id', $account->wallet_id)
                                ->whereColumn('payouts.network', 'journals.network')
                                ->whereNotNull('payouts.ledger_posted_at')
                                ->whereColumn('entries.amount_sats', 'payouts.amount_sats')
                                ->whereRaw(
                                    "journals.reference = 'btc-mobile-money:' || payouts.reference"
                                )
                                ->whereRaw(
                                    "journals.metadata->>'transfer_reference' = payouts.reference"
                                )
                                ->whereRaw(
                                    "journals.metadata->>'amount_sats' = payouts.amount_sats::text"
                                );
                        });
                })->orWhere(function ($canonicalPayout) use ($account) {
                    $canonicalPayout
                        ->where('journals.type', 'btc_fiat_payout_debit')
                        ->where('entries.direction', 'debit')
                        ->whereExists(function ($payout) use ($account) {
                            $payout->selectRaw('1')->from('payout_transactions as payouts')
                                ->where('payouts.user_id', $account->user_id)
                                ->where('payouts.wallet_id', $account->wallet_id)
                                ->whereColumn('payouts.network', 'journals.network')
                                ->whereNotNull('payouts.ledger_posted_at')
                                ->whereColumn('entries.amount_sats', 'payouts.amount_sats')
                                ->whereRaw("journals.reference = 'btc-payout:' || payouts.reference")
                                ->whereRaw("journals.metadata->>'payout_reference' = payouts.reference")
                                ->whereRaw("journals.metadata->>'amount_sats' = payouts.amount_sats::text");
                        });
                })->orWhere(function ($canonicalRefund) use ($account) {
                    $canonicalRefund
                        ->where('journals.type', 'btc_fiat_payout_refund')
                        ->where('entries.direction', 'credit')
                        ->whereExists(function ($payout) use ($account) {
                            $payout->selectRaw('1')->from('payout_transactions as payouts')
                                ->where('payouts.user_id', $account->user_id)
                                ->where('payouts.wallet_id', $account->wallet_id)
                                ->whereColumn('payouts.network', 'journals.network')
                                ->where('payouts.status', 'failed')
                                ->whereNotNull('payouts.ledger_posted_at')
                                ->whereNotNull('payouts.refunded_at')
                                ->whereColumn('entries.amount_sats', 'payouts.amount_sats')
                                ->whereRaw("journals.reference = 'btc-payout-refund:' || payouts.reference")
                                ->whereRaw("journals.metadata->>'transfer_reference' = payouts.reference")
                                ->whereRaw("journals.metadata->>'amount_sats' = payouts.amount_sats::text");
                        });
                })->orWhere(function ($refund) use ($account) {
                    $refund
                        ->where('journals.type', 'btc_mobile_money_refund')
                        ->where('entries.direction', 'credit')
                        ->whereExists(function ($payout) use ($account) {
                            $payout
                                ->selectRaw('1')
                                ->from('btc_mobile_money_payouts as payouts')
                                ->where('payouts.user_id', $account->user_id)
                                ->where('payouts.wallet_id', $account->wallet_id)
                                ->whereColumn('payouts.network', 'journals.network')
                                ->where('payouts.status', 'failed')
                                ->whereNotNull('payouts.ledger_posted_at')
                                ->whereNotNull('payouts.refunded_at')
                                ->whereColumn('entries.amount_sats', 'payouts.amount_sats')
                                ->whereRaw("journals.reference = 'btc-mobile-money-refund:' || payouts.reference")
                                ->whereRaw("journals.metadata->>'transfer_reference' = payouts.reference")
                                ->whereRaw("journals.metadata->>'amount_sats' = payouts.amount_sats::text");
                        });
                })->orWhere(function ($lightning) use ($account) {
                    $lightning
                        ->where('journals.type', 'lightning_deposit')
                        ->where('entries.direction', 'credit')
                        ->whereExists(function ($payout) use ($account) {
                            $payout
                                ->selectRaw('1')
                                ->from('btc_mobile_money_payouts as payouts')
                                ->where('payouts.user_id', $account->user_id)
                                ->where('payouts.wallet_id', $account->wallet_id)
                                ->whereColumn('payouts.network', 'journals.network')
                                ->where('payouts.wallet_source', 'lightning')
                                ->where('payouts.funding_source', 'external')
                                ->whereNotNull('payouts.lightning_settled_at')
                                ->whereNotNull('payouts.lightning_payment_hash')
                                ->whereColumn('entries.amount_sats', 'payouts.amount_sats')
                                ->whereRaw("journals.reference = 'lightning-deposit:' || payouts.lightning_payment_hash")
                                ->whereRaw("journals.metadata->>'transfer_reference' = payouts.reference")
                                ->whereRaw("journals.metadata->>'payment_hash' = payouts.lightning_payment_hash")
                                ->whereRaw("journals.metadata->>'amount_sats' = payouts.amount_sats::text")
                                ->whereRaw("journals.metadata->>'verified' = 'true'");
                        });
                })->orWhere(function ($incoming) use ($account) {
                    $incoming->where('journals.type', 'lightning_wallet_deposit')
                        ->where('entries.direction', 'credit')
                        ->whereExists(function ($payment) use ($account) {
                            $payment->selectRaw('1')->from('lightning_payments as payments')
                                ->where('payments.user_id', $account->user_id)
                                ->where('payments.wallet_id', $account->wallet_id)
                                ->whereColumn('payments.network', 'journals.network')
                                ->where('payments.direction', 'incoming')
                                ->where('payments.status', 'succeeded')
                                ->whereNotNull('payments.settled_at')
                                ->whereNotNull('payments.ledger_posted_at')
                                ->whereColumn('entries.amount_sats', 'payments.amount_sats')
                                ->whereRaw("journals.reference = 'lightning-wallet-deposit:' || payments.payment_hash")
                                ->whereRaw("journals.metadata->>'payment_hash' = payments.payment_hash")
                                ->whereRaw("journals.metadata->>'amount_sats' = payments.amount_sats::text")
                                ->whereRaw("journals.metadata->>'verified' = 'true'");
                        });
                })->orWhere(function ($outgoing) use ($account) {
                    $outgoing->where('journals.type', 'lightning_wallet_payment')
                        ->where('entries.direction', 'debit')
                        ->whereExists(function ($payment) use ($account) {
                            $payment->selectRaw('1')->from('lightning_payments as payments')
                                ->where('payments.user_id', $account->user_id)
                                ->where('payments.wallet_id', $account->wallet_id)
                                ->whereColumn('payments.network', 'journals.network')
                                ->where('payments.direction', 'outgoing')
                                ->where('payments.status', 'succeeded')
                                ->whereNotNull('payments.settled_at')
                                ->whereNotNull('payments.ledger_posted_at')
                                ->whereColumn('entries.amount_sats', 'payments.total_debit_sats')
                                ->whereRaw("journals.reference = 'lightning-wallet-payment:' || payments.payment_hash")
                                ->whereRaw("journals.metadata->>'payment_hash' = payments.payment_hash")
                                ->whereRaw("journals.metadata->>'amount_sats' = payments.amount_sats::text")
                                ->whereRaw("journals.metadata->>'fee_sats' = payments.fee_sats::text")
                                ->whereRaw("journals.metadata->>'total_debit_sats' = payments.total_debit_sats::text")
                                ->whereRaw("journals.metadata->>'verified' = 'true'");
                        });
                });
            })
            ->selectRaw("
                COALESCE(
                    SUM(
                        CASE
                            WHEN entries.direction = 'credit'
                                THEN entries.amount_sats
                            WHEN entries.direction = 'debit'
                                THEN -entries.amount_sats
                            ELSE 0
                        END
                    ),
                    0
                ) AS balance_sats
            ")
            ->value('balance_sats');

        return (int) $balance;
    }

    public function assertUserAccount(LedgerAccount $account): void
    {
        if (
            $account->account_type !== 'liability'
            || $account->asset !== 'BTC'
            || $account->status !== 'active'
            || ! $account->user_id
            || ! $account->wallet_id
            || ! $account->network
        ) {
            throw new RuntimeException(
                'The user Bitcoin liability account is invalid.'
            );
        }
    }
}