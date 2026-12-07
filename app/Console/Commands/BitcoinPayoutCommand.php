<?php

namespace App\Console\Commands;

use App\Models\BitcoinPayout;
use App\Services\Bitcoin\BitcoinPayoutExecutionService;
use Illuminate\Console\Command;
use Throwable;

class BitcoinPayoutCommand extends Command
{
    protected $signature = 'bitcoin:payout
        {payout : The payout database ID}
        {--reconcile : Reconcile an uncertain broadcast}
        {--recover : Recover a persisted signed transaction}
        {--settle : Retry ledger settlement for an already broadcast payout}';

    protected $description = 'Execute, recover, reconcile or settle a Bitcoin payout';

    public function handle(
        BitcoinPayoutExecutionService $service
    ): int {
        $payout = BitcoinPayout::query()
            ->find($this->argument('payout'));

        if (! $payout) {
            $this->error('Payout not found.');

            return self::FAILURE;
        }

        $selectedOperations = collect([
            $this->option('reconcile'),
            $this->option('recover'),
            $this->option('settle'),
        ])->filter()->count();

        if ($selectedOperations > 1) {
            $this->error(
                'Choose only one of --reconcile, --recover or --settle.'
            );

            return self::FAILURE;
        }

        try {
            if ($this->option('reconcile')) {
                $payout = $service->reconcile($payout);
            } elseif ($this->option('recover')) {
                $payout = $service->recover($payout);
            } elseif ($this->option('settle')) {
                $service->settle($payout);
                $payout = $payout->fresh();
            } else {
                $payout = $service->execute($payout);
            }

            $this->info('Payout reference: '.$payout->reference);
            $this->info('Current status: '.$payout->status);

            if ($payout->txid) {
                $this->line('Transaction ID: '.$payout->txid);
            }

            return self::SUCCESS;
        } catch (Throwable $exception) {
            report($exception);
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}