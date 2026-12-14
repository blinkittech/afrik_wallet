<?php

namespace App\Console\Commands;

use App\Middleware\Providers\Registry\PayoutProviderRegistry;
use App\Models\PayoutProviderConfiguration;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/** Add newly code-registered adapters to the DB catalogue, always disabled. */
class SyncPayoutProviderCatalogue extends Command
{
    protected $signature = 'afrik:payout-providers:sync';

    protected $description = 'Synchronize registered payout adapter capabilities into the provider catalogue without enabling them';

    public function handle(PayoutProviderRegistry $registry): int
    {
        $created = 0;
        $existing = 0;

        foreach ($registry->capabilities(false) as $provider) {
            $configuration = PayoutProviderConfiguration::query()->firstOrCreate(
                ['identifier' => $provider['identifier']],
                [
                    'enabled' => false,
                    'is_default' => false,
                    'countries' => $provider['countries'],
                    'currencies' => $provider['currencies'],
                    'operators' => $provider['operators'],
                    'settings' => null,
                    'changed_by' => null,
                    'change_reason' => 'Created by adapter catalogue synchronization. Provider remains disabled pending explicit operational approval.',
                ]
            );

            if ($configuration->wasRecentlyCreated) {
                $created++;
            } else {
                $existing++;
            }
        }

        Log::info('Payout provider catalogue synchronization completed.', [
            'created_disabled' => $created,
            'already_configured' => $existing,
        ]);

        $this->info("Provider catalogue synchronized. Created disabled: {$created}. Already configured: {$existing}.");

        return self::SUCCESS;
    }
}
