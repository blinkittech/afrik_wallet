<?php

namespace App\Console\Commands;

use App\Services\Bitcoin\BitcoinTransactionService;
use Illuminate\Console\Command;
use Throwable;

class BitcoinScanDeposits extends Command
{
    protected $signature = 'bitcoin:scan-deposits';

    protected $description = 'Scan Bitcoin Core for customer deposits and process confirmations.';

    public function handle(
        BitcoinTransactionService $service
    ): int {
        $this->info('Scanning Bitcoin deposits...');

        try {
            $result = $service->scanDeposits();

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
