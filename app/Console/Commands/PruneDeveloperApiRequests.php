<?php

namespace App\Console\Commands;

use App\Models\DeveloperApiRequest;
use Illuminate\Console\Command;

class PruneDeveloperApiRequests extends Command
{
    protected $signature = 'afrik:developer-api-prune-requests {--days=30 : Retain request logs for this many days}';

    protected $description = 'Prune old AFRIK developer API request logs.';

    public function handle(): int
    {
        $days = max(7, min(365, (int) $this->option('days')));

        $deleted = DeveloperApiRequest::query()
            ->where('created_at', '<', now()->subDays($days))
            ->delete();

        $this->info("Deleted {$deleted} developer API request log(s) older than {$days} days.");

        return self::SUCCESS;
    }
}
