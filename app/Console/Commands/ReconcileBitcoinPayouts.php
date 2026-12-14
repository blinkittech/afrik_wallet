<?php

namespace App\Console\Commands;

use App\Models\BitcoinPayout;
use App\Services\Bitcoin\BitcoinPayoutExecutionService;
use Illuminate\Console\Command;
use Throwable;

class ReconcileBitcoinPayouts extends Command
{
    protected $signature = 'bitcoin:payouts:reconcile';

    protected $description = 'Reconcile Bitcoin payouts already submitted to the network';

    public function handle(
        BitcoinPayoutExecutionService $executionService
    ): int {
        if (! config('bitcoin.enabled', false)) {
            $this->warn('Bitcoin RPC is disabled. No payouts were reconciled.');

            return self::SUCCESS;
        }

        $network = (string) config('bitcoin.network', '');

        if ($network === '') {
            $this->error('Bitcoin network is not configured.');

            return self::FAILURE;
        }

        $this->info('Starting Bitcoin payout reconciliation for '.$network.'...');

        $processed = 0;
        $errors = 0;

        BitcoinPayout::query()
            ->where('network', $network)
            ->whereNotNull('txid')
            ->whereIn('status', [
                BitcoinPayout::STATUS_BROADCAST_UNKNOWN,
                BitcoinPayout::STATUS_BROADCAST,
                BitcoinPayout::STATUS_CONFIRMED,
            ])
            ->orderBy('id')
            ->chunkById(100, function ($payouts) use (
                $executionService,
                &$processed,
                &$errors
            ) {
                foreach ($payouts as $payout) {
                    try {
                        $updated = $executionService->reconcile($payout);

                        $processed++;

                        $this->line(sprintf(
                            'Payout #%d | %s | %s | Confirmations: %d',
                            $updated->id,
                            $updated->reference,
                            $updated->status,
                            $updated->confirmations
                        ));
                    } catch (Throwable $exception) {
                        $errors++;

                        report($exception);

                        $this->error(sprintf(
                            'Payout #%d could not be reconciled: %s',
                            $payout->id,
                            $exception->getMessage()
                        ));
                    }
                }
            });

        $this->newLine();

        $this->info("Reconciliation completed. Processed: {$processed}");

        if ($errors > 0) {
            $this->warn("Errors encountered: {$errors}");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
