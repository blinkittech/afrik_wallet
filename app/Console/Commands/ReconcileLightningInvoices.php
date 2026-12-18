<?php

namespace App\Console\Commands;

use App\Middleware\Payments\Payouts\LightningMobileMoneyFundingService;
use Illuminate\Console\Command;
use Throwable;

class ReconcileLightningInvoices extends Command
{
    protected $signature = 'bitcoin:mobile-money:lightning-reconcile {--limit=50}';
    protected $description = 'Reconcile AFRIK BTC-to-Mobile-Money Lightning invoices with LND.';

    public function handle(LightningMobileMoneyFundingService $funding): int
    {
        if (! config('bitcoin.lightning.enabled')) {
            $this->comment('Lightning is disabled. No invoices were queried.');
            return self::SUCCESS;
        }

        try {
            $count = $funding->reconcilePending((int) $this->option('limit'));
            $this->info("Lightning reconciliation completed. {$count} verified payment(s) handed to the configured payout provider.");
            return self::SUCCESS;
        } catch (Throwable $exception) {
            report($exception);
            $this->error('Lightning reconciliation encountered an error. See application logs.');
            return self::FAILURE;
        }
    }
}
