<?php

namespace App\Console\Commands;

use App\Middleware\Operations\Payouts\PayoutOperatorService;
use Illuminate\Console\Command;

/** Backward-compatible command name. The operation is provider-neutral. */
class LinkPayoutProviderReference extends Command
{
    protected $signature = 'bitcoin:mobile-money:link-provider-reference {transfer_reference} {provider_reference} {--provider-environment= : Required for Graph when the payout environment was not already pinned (sandbox or production)}';
    protected $description = 'Attach a manually verified provider transaction reference to an uncertain AFRIK payout for reconciliation.';

    public function handle(PayoutOperatorService $payouts): int
    {
        $transferReference = (string) $this->argument('transfer_reference');
        $providerReference = (string) $this->argument('provider_reference');

        $this->warn('Verify with the assigned provider that this reference belongs to the exact AFRIK transfer, amount, currency, beneficiary and payout rail. This command never submits a payout.');
        if (! $this->confirm('Have you independently verified all of those details?')) {
            $this->comment('No changes were made.');
            return self::FAILURE;
        }

        if (! $payouts->linkProviderReference(
            $transferReference,
            $providerReference,
            null,
            null,
            'Operator confirmed the provider reference belongs to this exact payout, amount, currency, beneficiary and rail.',
            $this->option('provider-environment') ?: null,
        )) {
            $this->error('The transfer was not found or is no longer eligible for provider-reference linking.');
            return self::FAILURE;
        }

        $this->info('Provider reference linked. Run bitcoin:mobile-money:reconcile to fetch and validate its status. No payout was submitted.');
        return self::SUCCESS;
    }
}
