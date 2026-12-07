<?php

namespace App\Console\Commands;

use App\Jobs\DeliverDeveloperWebhookJob;
use App\Models\DeveloperWebhookDelivery;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

#[Signature('app:recover-developer-webhook-deliveries {--limit=100 : Maximum number of deliveries to inspect}')]
#[Description('Recover pending developer webhook deliveries whose queue jobs may have been lost')]
class RecoverDeveloperWebhookDeliveries extends Command
{
    /**
     * A delivery must have been undispatched for this long
     * before the recovery process considers it lost.
     */
    private const STALE_QUEUE_MINUTES = 15;

    public function handle(): int
    {
        $limit = (int) $this->option('limit');

        if ($limit < 1 || $limit > 1000) {
            $this->error('The limit must be between 1 and 1000.');

            return self::FAILURE;
        }

        $now = now();
        $staleBefore = $now->copy()->subMinutes(
            self::STALE_QUEUE_MINUTES
        );

        /*
         * Find candidates that:
         * - Are still pending.
         * - Have reached their retry time.
         * - Have never been queued or have a stale queue timestamp.
         */
        $deliveryIds = DeveloperWebhookDelivery::query()
            ->where(
                'status',
                DeveloperWebhookDelivery::STATUS_PENDING
            )
            ->where(function ($query) use ($now): void {
                $query->whereNull('next_attempt_at')
                    ->orWhere('next_attempt_at', '<=', $now);
            })
            ->where(function ($query) use ($staleBefore): void {
                $query->whereNull('queued_at')
                    ->orWhere('queued_at', '<=', $staleBefore);
            })
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');

        $dispatched = 0;
        $skipped = 0;
        $dispatchErrors = 0;

        foreach ($deliveryIds as $deliveryId) {
            /*
             * Recheck and reserve each delivery under a database lock.
             * This prevents overlapping recovery runs from dispatching
             * the same delivery at the same time.
             */
            $reserved = DB::transaction(
                function () use ($deliveryId, $now, $staleBefore): bool {
                    $delivery = DeveloperWebhookDelivery::query()
                        ->lockForUpdate()
                        ->find($deliveryId);

                    if (
                        ! $delivery
                        || ! $delivery->isPending()
                        || $delivery->attempts >= $delivery->max_attempts
                    ) {
                        return false;
                    }

                    if (
                        $delivery->next_attempt_at
                        && $delivery->next_attempt_at->greaterThan($now)
                    ) {
                        return false;
                    }

                    if (
                        $delivery->queued_at
                        && $delivery->queued_at->greaterThan($staleBefore)
                    ) {
                        return false;
                    }

                    $delivery->update([
                        'queued_at' => $now,
                    ]);

                    return true;
                }
            );

            if (! $reserved) {
                $skipped++;

                continue;
            }

            /*
             * Dispatch only after the reservation transaction commits.
             * If dispatch fails, the stale timestamp allows a later
             * recovery run to try again.
             */
            try {
                DeliverDeveloperWebhookJob::dispatch(
                    (int) $deliveryId
                );

                $dispatched++;
            } catch (Throwable $exception) {
                $dispatchErrors++;

                report($exception);

                $this->error(
                    "Could not dispatch webhook delivery #{$deliveryId}: "
                    . $exception->getMessage()
                );
            }
        }

        $this->info("Webhook recovery completed.");
        $this->line("Dispatched: {$dispatched}");
        $this->line("Skipped: {$skipped}");
        $this->line("Dispatch errors: {$dispatchErrors}");

        return $dispatchErrors > 0
            ? self::FAILURE
            : self::SUCCESS;
    }
}
