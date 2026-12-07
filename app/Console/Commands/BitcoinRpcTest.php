<?php

namespace App\Console\Commands;

use App\Services\Bitcoin\BitcoinRpcClient;
use Illuminate\Console\Command;
use Throwable;

class BitcoinRpcTest extends Command
{
    protected $signature = 'bitcoin:test';

    protected $description = 'Test AFRIK Bitcoin Core RPC connection';

    public function handle(BitcoinRpcClient $bitcoin): int
    {
        $this->info('Testing AFRIK Bitcoin RPC connection...');

        try {
            $blockchain = $bitcoin->getBlockchainInfo();

            $this->newLine();
            $this->info('Blockchain connection successful.');

            $this->table(
                ['Property', 'Value'],
                [
                    ['Network', $blockchain['chain'] ?? 'Unknown'],
                    ['Block height', $blockchain['blocks'] ?? 'Unknown'],
                    [
                        'Fully synchronized',
                        empty($blockchain['initialblockdownload'])
                            ? 'Yes'
                            : 'No'
                    ],
                ]
            );

            $wallet = $bitcoin->getWalletInfo();

            $this->newLine();
            $this->info('Wallet connection successful.');

            $this->table(
                ['Property', 'Value'],
                [
                    ['Wallet', $wallet['walletname'] ?? 'Unknown'],
                    ['Transactions', $wallet['txcount'] ?? 'Unknown'],
                    ['Format', $wallet['format'] ?? 'Unknown'],
                ]
            );

            $this->newLine();
            $this->info('All Bitcoin RPC tests passed.');

            return self::SUCCESS;

        } catch (Throwable $exception) {
            $this->newLine();
            $this->error('Bitcoin RPC test failed.');
            $this->line($exception->getMessage());

            return self::FAILURE;
        }
    }
}
