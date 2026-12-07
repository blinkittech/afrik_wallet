<?php

namespace App\Console\Commands;

use App\Models\DeveloperPaymentRequest;
use App\Services\Developer\DeveloperPaymentRequestLifecycleService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class ExpireDeveloperPaymentRequests extends Command
{
    protected $signature = 'app:expire-developer-payment-requests
                            {--limit=100 : Maximum number of requests to inspect}';

    protected $description = 'Update expired developer payment request statuses';

    public function handle(
        DeveloperPaymentRequestLifecycleService $lifecycle
    ): int {
        $limit = (int) $this->option('limit');

        if ($limit < 1 || $limit > 1000) {
            $this->error('The limit must be between 1 and 1000.');

            return self::FAILURE;
        }

        $requestIds = DeveloperPaymentRequest::query()
            ->whereIn('status', [
                DeveloperPaymentRequest::STATUS_PENDING,
                DeveloperPaymentRequest::STATUS_DETECTED,
                DeveloperPaymentRequest::STATUS_PARTIALLY_PAID,
            ])
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->orderBy('expires_at')
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');

        $processed = 0;
        $failed = 0;

        foreach ($requestIds as $requestId) {
            try {
                $lifecycle->syncForPaymentRequest((int) $requestId);
                $processed++;
            } catch (Throwable $exception) {
                $failed++;

                Log::error(
                    'Failed to expire developer payment request.',
                    [
                        'payment_request_id' => $requestId,
                        'exception' => $exception->getMessage(),
                    ]
                );

                $this->error(
                    "Failed to process payment request ID {$requestId}."
                );
            }
        }

        $this->info("Processed: {$processed}");
        $this->info("Failed: {$failed}");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
