<?php

namespace App\Console\Commands;

use App\Models\BitcoinTransaction;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class BitcoinDepositHealth extends Command
{
    protected $signature = 'bitcoin:deposit-health';

    protected $description = 'Report Bitcoin deposit health and flag deposits requiring attention.';

    public function handle(): int
    {
        $network = (string) config('bitcoin.network');
        $staleMinutes = max(
            1,
            (int) config('bitcoin.pending_alert_minutes', 60)
        );

        try {
            $statusCounts = BitcoinTransaction::query()
                ->where('network', $network)
                ->selectRaw('status, COUNT(*) as total')
                ->groupBy('status')
                ->pluck('total', 'status')
                ->map(fn ($total) => (int) $total)
                ->all();

            $pendingQuery = BitcoinTransaction::query()
                ->where('network', $network)
                ->whereNull('credited_at')
                ->whereIn('status', ['detected', 'confirming']);

            $pending = (clone $pendingQuery)->count();

            $stalePendingQuery = (clone $pendingQuery)
                ->where('detected_at', '<=', now()->subMinutes($staleMinutes));

            $stalePending = (clone $stalePendingQuery)->count();
            $oldestPending = (clone $pendingQuery)->min('detected_at');

            $confirmedUncredited = BitcoinTransaction::query()
                ->where('network', $network)
                ->whereNull('credited_at')
                ->where('status', 'confirmed')
                ->count();

            $orphaned = (int) ($statusCounts['orphaned'] ?? 0);
            $reorgReview = (int) ($statusCounts['reorg_review'] ?? 0);
            $credited = BitcoinTransaction::query()
                ->where('network', $network)
                ->whereNotNull('credited_at')
                ->count();

            $this->table(
                ['Metric', 'Count / Value'],
                [
                    ['Network', $network],
                    ['Detected', $statusCounts['detected'] ?? 0],
                    ['Confirming', $statusCounts['confirming'] ?? 0],
                    ['Confirmed but not credited', $confirmedUncredited],
                    ['Credited', $credited],
                    ['Orphaned', $orphaned],
                    ['Reorganisation review', $reorgReview],
                    ['Pending deposits', $pending],
                    ["Pending longer than {$staleMinutes} minutes", $stalePending],
                    ['Oldest pending deposit', $oldestPending ?: 'None'],
                ]
            );

            if ($stalePending > 0) {
                Log::warning('AFRIK Bitcoin deposits have exceeded the pending confirmation alert threshold.', [
                    'network' => $network,
                    'threshold_minutes' => $staleMinutes,
                    'stale_pending_count' => $stalePending,
                    'oldest_pending_at' => $oldestPending,
                ]);

                $this->warn(
                    "Attention: {$stalePending} deposit(s) have remained pending longer than {$staleMinutes} minutes."
                );
            }

            if ($confirmedUncredited > 0) {
                Log::critical('AFRIK has confirmed Bitcoin deposits that have not been credited.', [
                    'network' => $network,
                    'confirmed_uncredited_count' => $confirmedUncredited,
                ]);

                $this->error(
                    "Attention: {$confirmedUncredited} confirmed deposit(s) are awaiting ledger credit."
                );
            }

            if ($orphaned > 0 || $reorgReview > 0) {
                Log::critical('AFRIK Bitcoin deposits require chain or reorganisation review.', [
                    'network' => $network,
                    'orphaned_count' => $orphaned,
                    'reorg_review_count' => $reorgReview,
                ]);

                $this->error(
                    "Attention: {$orphaned} orphaned and {$reorgReview} reorganisation-review deposit(s) require investigation."
                );
            }

            if (
                $stalePending === 0
                && $confirmedUncredited === 0
                && $orphaned === 0
                && $reorgReview === 0
            ) {
                $this->info('Bitcoin deposit health check completed. No deposits currently require operational attention.');
            }

            return self::SUCCESS;

        } catch (Throwable $exception) {
            report($exception);

            Log::critical('AFRIK Bitcoin deposit health check failed.', [
                'network' => $network,
                'exception' => $exception->getMessage(),
            ]);

            $this->error('Bitcoin deposit health check failed. Check the application logs.');

            return self::FAILURE;
        }
    }
}
