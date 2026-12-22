<?php

namespace App\Console\Commands;

use App\Models\BitcoinPayout;
use App\Services\Bitcoin\BitcoinPayoutExecutionService;
use App\Services\Bitcoin\BitcoinRpcClient;
use Illuminate\Console\Command;
use Throwable;

class ProcessBitcoinPayouts extends Command
{
    protected $signature = 'bitcoin:payouts:process
        {--limit=25 : Maximum number of payouts to process per run}
        {--network= : Explicit network profile, testnet4 or main}';

    protected $description = 'Process authorized Bitcoin payouts using the configured Bitcoin Core wallet';

    public function handle(
        BitcoinPayoutExecutionService $executionService,
        BitcoinRpcClient $rpc
        ): int {
        /*
         * Never process payouts unless real Bitcoin RPC and broadcasting
         * have both been explicitly enabled.
         */
        $network = (string) ($this->option('network') ?: config('bitcoin.network', ''));
        if (! in_array($network, ['testnet4', 'main'], true)
            || ! (bool) config('bitcoin.networks.' . $network . '.enabled', false)) {
            $this->warn('The requested Bitcoin network profile is unavailable. No payouts were processed.');

            return self::SUCCESS;
        }

        if (! config('bitcoin.payouts.enabled', false)) {
            $this->warn('Bitcoin payouts are disabled. No payouts were processed.');

            return self::SUCCESS;
        }

        if (! config('bitcoin.payouts.broadcast_enabled', false)) {
            $this->warn('Bitcoin payout broadcasting is disabled. No payouts were processed.');

            return self::SUCCESS;
        }

        if (config('bitcoin.payouts.execution_hold', true)) {
            $this->warn(
                'Bitcoin payout execution is on hold. No payouts will be executed or recovered.'
            );

            return self::SUCCESS;
        }


        $limit = max(
            1,
            min((int) $this->option('limit'), 100)
        );

        $processed = 0;
        $failed = 0;

        /*
         * First process payouts authorized through the user's
         * successful two-factor authorization.
         *
         * Only untouched authorized records are selected.
         */
        $authorizedPayouts = BitcoinPayout::query()
            ->where('network', $network)
            ->where('status', BitcoinPayout::STATUS_AUTHORIZED)
            ->whereNotNull('reserved_at')
            ->whereNull('reservation_released_at')
            ->whereNull('ledger_posted_at')
            ->whereNull('txid')
            ->whereNull('signed_transaction_hex')
            ->whereNull('transaction_prepared_at')
            ->whereNull('broadcast_attempted_at')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        foreach ($authorizedPayouts as $payout) {
            try {
                $result = $rpc->withNetwork($network, fn () => $executionService->execute($payout));

                $processed++;

                $this->info(sprintf(
                    'Payout %s processed. Status: %s. TXID: %s',
                    $result->reference,
                    $result->status,
                    $result->txid ?? 'pending'
                ));
            } catch (Throwable $exception) {
                $failed++;

                report($exception);

                $this->error(sprintf(
                    'Payout ID %d (%s) failed: %s',
                    $payout->id,
                    $payout->reference,
                    $exception->getMessage()
                ));
            }
        }

        /*
         * Next recover transactions that were already signed and
         * persisted, but for which no broadcast attempt was recorded.
         *
         * Recovery uses the exact persisted transaction. It does not
         * create a replacement PSBT or sign another transaction.
         */
        $remaining = max(0, $limit - $authorizedPayouts->count());

        if ($remaining > 0) {
            $preparedPayouts = BitcoinPayout::query()
                ->where('network', $network)
                ->where('status', BitcoinPayout::STATUS_QUEUED)
                ->whereNotNull('reserved_at')
                ->whereNull('reservation_released_at')
                ->whereNull('ledger_posted_at')
                ->whereNotNull('txid')
                ->whereNotNull('signed_transaction_hex')
                ->whereNotNull('transaction_prepared_at')
                ->whereNull('broadcast_attempted_at')
                ->orderBy('id')
                ->limit($remaining)
                ->get();

            foreach ($preparedPayouts as $payout) {
                try {
                    $result = $rpc->withNetwork($network, fn () => $executionService->recover($payout));

                    $processed++;

                    $this->info(sprintf(
                        'Prepared payout %s recovered. Status: %s. TXID: %s',
                        $result->reference,
                        $result->status,
                        $result->txid ?? 'pending'
                    ));
                } catch (Throwable $exception) {
                    $failed++;

                    report($exception);

                    $this->error(sprintf(
                        'Recovery failed for payout ID %d (%s): %s',
                        $payout->id,
                        $payout->reference,
                        $exception->getMessage()
                    ));
                }
            }
        }

        $this->newLine();

        $this->info(sprintf(
            'Payout processing finished. Processed: %d. Failed: %d.',
            $processed,
            $failed
        ));

        return $failed > 0
            ? self::FAILURE
            : self::SUCCESS;
    }
}
