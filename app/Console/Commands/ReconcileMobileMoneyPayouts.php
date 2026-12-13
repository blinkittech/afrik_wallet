<?php

namespace App\Console\Commands;

use App\Middleware\Payments\Payouts\PayoutExecutionOrchestrator;
use Illuminate\Console\Command;
use Throwable;

class ReconcileMobileMoneyPayouts extends Command
{
    protected $signature = 'bitcoin:mobile-money:reconcile {--limit=50}';
    protected $description = 'Reconcile pending BTC to Mobile Money payouts without resubmitting withdrawals.';

    public function handle(PayoutExecutionOrchestrator $payouts): int
    {
        if (! config('services.btc_mobile_money.enabled')
            || ! \App\Middleware\Providers\Registry\PayoutProviderRegistry::defaultEnabled()) {
            $this->info('BTC to Mobile Money is disabled; no provider calls were made.');
            return self::SUCCESS;
        }

        $limit = max(1, min(200, (int) $this->option('limit')));
        try {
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
