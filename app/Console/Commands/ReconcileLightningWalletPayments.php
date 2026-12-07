<?php

namespace App\Console\Commands;

use App\Services\Lightning\LightningWalletService;
use Illuminate\Console\Command;
use Throwable;

class ReconcileLightningWalletPayments extends Command
{
    protected $signature = 'bitcoin:lightning-wallet:reconcile {--limit=50}';
    protected $description = 'Reconcile AFRIK customer Lightning wallet invoices and outgoing payments with LND.';

    public function handle(LightningWalletService $lightning): int
    {
        if (! config('bitcoin.lightning.enabled')) {
            $this->comment('Lightning is disabled. No customer Lightning wallet payments were queried.');
            return self::SUCCESS;
        }

        if (! $lightning->isReady()) {
            $this->comment('Bitcoin Core or LND is not ready on its separately configured synchronized network. No Lightning wallet records were changed.');
            return self::SUCCESS;
        }

        try {
            $count = $lightning->reconcile((int) $this->option('limit'));
            $this->info("Lightning wallet reconciliation completed. {$count} payment record(s) updated.");
            return self::SUCCESS;
        } catch (Throwable $exception) {
            report($exception);
            $this->error('Lightning wallet reconciliation failed. See application logs.');
            return self::FAILURE;
        }
    }
}
