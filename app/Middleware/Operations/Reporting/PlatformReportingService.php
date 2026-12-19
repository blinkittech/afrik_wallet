<?php

namespace App\Middleware\Operations\Reporting;

use App\Models\BitcoinPayout;
use App\Models\BitcoinTransaction;
use App\Models\DeveloperAccount;
use App\Models\LedgerAccount;
use App\Models\LightningPayment;
use App\Models\PayoutTransaction;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Support\Facades\DB;

/** Read-only platform reporting sourced from AFRIK's persisted records and journal. */
class PlatformReportingService
{
    public function overview(): array
    {
        return [
            'generated_at' => now()->toISOString(),
            'counts' => [
                'customers' => User::query()->where('is_admin', false)->count(),
                'active_customers' => User::query()->where('is_admin', false)->where(fn ($q) => $q->whereNull('account_status')->orWhere('account_status', User::ACCOUNT_ACTIVE))->count(),
                'administrators' => User::query()->where('is_admin', true)->count(),
                'wallets' => Wallet::query()->count(),
                'developer_accounts' => DeveloperAccount::query()->count(),
                'bitcoin_deposits' => BitcoinTransaction::query()->count(),
                'bitcoin_payouts' => BitcoinPayout::query()->count(),
                'lightning_payments' => LightningPayment::query()->count(),
                'local_fiat_payouts' => PayoutTransaction::query()->count(),
                'ledger_transactions' => DB::table('ledger_transactions')->count(),
            ],
            'payout_statuses' => [
                'bitcoin' => BitcoinPayout::query()->select('status', DB::raw('COUNT(*) AS total'))->groupBy('status')->orderBy('status')->get()->map(fn ($r) => ['status' => $r->status, 'total' => (int) $r->total])->values(),
                'lightning' => LightningPayment::query()->select('status', DB::raw('COUNT(*) AS total'))->groupBy('status')->orderBy('status')->get()->map(fn ($r) => ['status' => $r->status, 'total' => (int) $r->total])->values(),
                'local_fiat' => PayoutTransaction::query()->select('status', DB::raw('COUNT(*) AS total'))->groupBy('status')->orderBy('status')->get()->map(fn ($r) => ['status' => $r->status, 'total' => (int) $r->total])->values(),
            ],
            'ledger_balances' => $this->ledgerBalances(),
            'source' => [
                'financial_balances' => 'posted_ledger_journals',
                'operational_counts' => 'AFRIK_persisted_records',
                'balances_are_not_node_wallet_balances' => true,
            ],
        ];
    }

    public function ledgerBalances(): array
    {
        return DB::table('ledger_accounts as a')
            ->leftJoin('ledger_entries as e', 'e.ledger_account_id', '=', 'a.id')
            ->leftJoin('ledger_transactions as t', function ($join): void {
                $join->on('t.id', '=', 'e.ledger_transaction_id')->whereNotNull('t.posted_at');
            })
            ->select([
                'a.account_type', 'a.asset', 'a.network',
                DB::raw('COUNT(DISTINCT a.id) AS account_count'),
                DB::raw("COALESCE(SUM(CASE WHEN e.direction = 'debit' AND t.id IS NOT NULL THEN e.amount_sats ELSE 0 END), 0) AS debit_total"),
                DB::raw("COALESCE(SUM(CASE WHEN e.direction = 'credit' AND t.id IS NOT NULL THEN e.amount_sats ELSE 0 END), 0) AS credit_total"),
            ])
            ->groupBy('a.account_type', 'a.asset', 'a.network')
            ->orderBy('a.asset')->orderBy('a.network')->orderBy('a.account_type')
            ->get()
            ->map(function ($row): array {
                $debits = (int) $row->debit_total;
                $credits = (int) $row->credit_total;
                $normal = in_array($row->account_type, ['liability', 'equity', 'revenue'], true)
                    ? $credits - $debits
                    : $debits - $credits;

                return [
                    'account_type' => $row->account_type,
                    'asset' => $row->asset,
                    'network' => $row->network,
                    'account_count' => (int) $row->account_count,
                    'debits' => $debits,
                    'credits' => $credits,
                    'normal_balance' => $normal,
                    'unit' => $row->asset === 'BTC' ? 'sats' : strtolower((string) $row->asset),
                ];
            })->values()->all();
    }
}
