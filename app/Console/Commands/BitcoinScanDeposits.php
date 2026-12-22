<?php

namespace App\Console\Commands;

use App\Services\Bitcoin\BitcoinTransactionService;
use App\Services\Bitcoin\BitcoinRpcClient;
use Illuminate\Console\Command;
use Throwable;

class BitcoinScanDeposits extends Command
{
    protected $signature = 'bitcoin:scan-deposits {--network= : Explicit network profile, testnet4 or main}';

    protected $description = 'Scan Bitcoin Core for user deposits and process confirmations.';

    public function handle(
        BitcoinTransactionService $service,
        BitcoinRpcClient $rpc
    ): int {
        $this->info('Scanning Bitcoin deposits...');

        try {
            $network = (string) ($this->option('network') ?: config('bitcoin.network', ''));
            if (! in_array($network, ['testnet4', 'main'], true)
                || ! (bool) config('bitcoin.networks.' . $network . '.enabled', false)) {
                $this->warn('The requested Bitcoin network profile is unavailable. No deposits were scanned.');
                return self::SUCCESS;
            }
            $result = $rpc->withNetwork($network, fn () => $service->scanDeposits($network));

            $this->table(
                ['Property', 'Value'],
                [
                    ['Network', $result['network']],
                    ['Block height', $result['block_height'] ?? 'Unknown'],
                    ['New deposits', $result['detected']],
                    ['Updated deposits', $result['updated']],
                    ['Credited deposits', $result['credited']],
                    ['Orphaned deposits', $result['orphaned']],
                ]
            );

            $this->info('Bitcoin deposit scan completed.');

            return self::SUCCESS;

        } catch (Throwable $exception) {
            report($exception);

            $this->error(
                'Bitcoin deposit scan failed. Check the application logs.'
            );

            return self::FAILURE;
        }
    }
}
