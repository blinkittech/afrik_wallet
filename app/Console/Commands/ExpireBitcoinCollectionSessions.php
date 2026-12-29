<?php

namespace App\Console\Commands;

use App\Middleware\Payments\Collections\BitcoinCollectionLifecycleService;
use Illuminate\Console\Command;
use Throwable;

final class ExpireBitcoinCollectionSessions extends Command
{
    protected $signature = 'app:expire-bitcoin-collection-sessions {--limit=100 : Maximum number of collection sessions to inspect}';

    protected $description = 'Expire due Bitcoin collection quotes while retaining late-payment monitoring';

    public function handle(BitcoinCollectionLifecycleService $lifecycle): int
    {
        $limit = (int) $this->option('limit');
        if ($limit < 1 || $limit > 2000) {
            $this->error('The limit must be between 1 and 2000.');
            return self::FAILURE;
        }

        try {
            $processed = $lifecycle->expireDueSessions($limit);
            $this->info("Inspected due collection sessions: {$processed}");
            return self::SUCCESS;
        } catch (Throwable $exception) {
            report($exception);
            $this->error('Bitcoin collection expiry processing failed.');
            return self::FAILURE;
        }
    }
}
