<?php

namespace App\Console\Commands;

use App\Models\BitcoinPayout;
use App\Services\Bitcoin\BitcoinPayoutExecutionService;
use App\Services\Bitcoin\BitcoinRpcClient;
use Illuminate\Console\Command;
use Throwable;

class ReconcileBitcoinPayouts extends Command
{
    protected $signature = 'bitcoin:payouts:reconcile {--network= : Explicit network profile, testnet4 or main}';

    protected $description = 'Reconcile Bitcoin payouts already submitted to the network';

    public function handle(
        BitcoinPayoutExecutionService $executionService,
        BitcoinRpcClient $rpc
    ): int {
        $network = (string) ($this->option('network') ?: config('bitcoin.network', ''));
        if (! in_array($network, ['testnet4', 'main'], true)
            || ! (bool) config('bitcoin.networks.' . $network . '.enabled', false)) {
            $this->warn('The requested Bitcoin network profile is unavailable. No payouts were reconciled.');

            return self::SUCCESS;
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
                $rpc,
                &$processed,
                &$errors
            ) {
                foreach ($payouts as $payout) {
                    try {
                        $updated = $rpc->withNetwork((string) $payout->network, fn () => $executionService->reconcile($payout));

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
