<?php

namespace App\Console\Commands;

use App\Middleware\Operations\Payouts\PayoutOperatorService;
use Illuminate\Console\Command;

class ReleaseUnknownMobileMoneyPayout extends Command
{
    protected $signature = 'bitcoin:mobile-money:release-unknown {transfer_reference}';
    protected $description = 'Release a BTC reservation only after an operator verifies no disbursement exists with the assigned payout provider.';

    public function handle(PayoutOperatorService $payouts): int
    {
        $this->error('Only continue after checking the assigned provider transaction history and confirming that no payout was accepted for this exact AFRIK transfer reference.');
        if (! $this->confirm('Have you verified that no payout exists and no recipient received XAF?')) {
            $this->comment('No changes were made.');
            return self::FAILURE;
        }

        if (! $payouts->releaseUnknownReservation((string) $this->argument('transfer_reference'))) {
            $this->error('The transfer was not found or is no longer eligible for manual reservation release.');
            return self::FAILURE;
        }

        $this->info('BTC reservation released. No payout was submitted by this command.');
        return self::SUCCESS;
    }
}
