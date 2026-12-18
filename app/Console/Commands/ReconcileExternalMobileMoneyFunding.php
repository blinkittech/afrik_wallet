<?php

namespace App\Console\Commands;

use App\Middleware\Payments\Payouts\BtcMobileMoneyExternalFundingService;
use Illuminate\Console\Command;
use Throwable;

class ReconcileExternalMobileMoneyFunding extends Command
{
    protected $signature = 'bitcoin:mobile-money:funding-reconcile {--limit=50}';
    protected $description = 'Recover confirmed external BTC Mobile Money payments after ledger credit commits.';

    public function handle(BtcMobileMoneyExternalFundingService $funding): int
    {
        if (! config('services.btc_mobile_money.enabled') || ! \App\Middleware\Providers\Registry\PayoutProviderRegistry::defaultEnabled()) {
            $this->info('BTC to Mobile Money is disabled; no provider calls were made.');
            return self::SUCCESS;
        }

        try {
            $count = $funding->reconcileFundedPayments((int) $this->option('limit'));
            $this->info("Checked {$count} credited external funding deposit(s).");
            return self::SUCCESS;
        } catch (Throwable $exception) {
            report($exception);
            $this->error('External funding reconciliation failed. No duplicate provider submission was attempted.');
            return self::FAILURE;
        }
    }
}
