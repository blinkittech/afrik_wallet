<?php

namespace App\Jobs;

use App\Models\DeveloperWebhookDelivery;
use App\Services\Developer\DeveloperWebhookDeliveryService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class DeliverDeveloperWebhookJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * Maximum number of delivery attempts.
     */
    public int $tries = 5;

    /**
     * Maximum execution time in seconds.
     */
    public int $timeout = 30;

    /**
     * Retry intervals in seconds.
     */
    public function backoff(): array
    {
        return [30, 120, 300, 900];
    }

    public function __construct(
        public int $deliveryId
    ) {
    }

    public function handle(
        DeveloperWebhookDeliveryService $deliveryService
    ): void {
        $delivery = DeveloperWebhookDelivery::query()
            ->find($this->deliveryId);

        if (! $delivery || $delivery->isDelivered() || $delivery->isFailed()) {
            return;
        }

        try {
            $deliveryService->deliver(
                $delivery,
                $this->attempts()
            );
        } catch (Throwable $exception) {
            DeveloperWebhookDelivery::query()
                ->whereKey($this->deliveryId)
                ->where(
                    'status',
                    DeveloperWebhookDelivery::STATUS_PENDING
                )
                ->update([
                    'queued_at' => now(),
                ]);

            throw $exception;
        }
    }

    /**
     * Mark the delivery as permanently failed after retries are exhausted.
     */
    public function failed(?Throwable $exception): void
    {
        $delivery = DeveloperWebhookDelivery::query()
            ->find($this->deliveryId);

        if (! $delivery || $delivery->isDelivered()) {
            return;
        }

        $delivery->update([
            'status' => DeveloperWebhookDelivery::STATUS_FAILED,
            'next_attempt_at' => null,
            'last_error' => $exception
                ? mb_substr($exception->getMessage(), 0, 2000)
                : 'Webhook delivery exhausted its retry attempts.',
        ]);
    }
}
