<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class RecordOperationsHeartbeat extends Command
{
    protected $signature = 'afrik:ops-heartbeat';

    protected $description = 'Record a scheduler heartbeat for operational health checks';

    public function handle(): int
    {
        Cache::put('afrik:ops:last-scheduler-heartbeat', now()->toISOString(), now()->addMinutes(5));
        $this->info('AFRIK scheduler heartbeat recorded.');

        return self::SUCCESS;
    }
}
