<?php

namespace App\Console\Commands;

use App\Middleware\Payments\Payouts\PayoutExecutionOrchestrator;
use Illuminate\Console\Command;
use Throwable;

class ReconcileMobileMoneyPayouts extends Command
{
    protected $signature = 'bitcoin:mobile-money:reconcile {--limit=50}';
    protected $description = 'Recover and reconcile canonical BTC-to-fiat payouts without resubmitting withdrawals.';

    public function handle(PayoutExecutionOrchestrator $payouts): int
    {
        $limit = max(1, min(200, (int) $this->option('limit')));
        try {
            // Recovery attempts are corridor-resolved and therefore fail closed
            // while the global deployment switch is off. Timeout and status
            // reconciliation still run so in-flight funds are never abandoned.
            $dispatched = $payouts->recoverUnclaimed($limit);
            $timedOut = $payouts->markTimedOut(max($limit, 200));
            $reconciled = $payouts->reconcilePending($limit);
        } catch (Throwable $exception) {
            report($exception);
            $this->error('Payout reconciliation could not be completed. Existing reservations remain in place.');
            return self::FAILURE;
        }

        $this->info(sprintf(
            'Payout reconciliation complete. Dispatch recoveries: %d. Timed out for review: %d. Reconciliation checks: %d.',
            $dispatched,
            $timedOut,
            $reconciled
        ));

        return self::SUCCESS;
    }
}
