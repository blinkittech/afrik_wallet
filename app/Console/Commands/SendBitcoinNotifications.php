<?php

namespace App\Console\Commands;

use App\Middleware\Notifications\N9neNotificationDispatcher;
use App\Models\BitcoinNotificationEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class SendBitcoinNotifications extends Command
{
    protected $signature = 'bitcoin:notifications:send {--limit=50}';

    protected $description = 'Dispatch pending notification outbox events to N9NE';

    public function handle(N9neNotificationDispatcher $dispatcher): int
    {
        if (! config('services.n9ne.notification_dispatch_enabled', false)) {
            $this->comment('N9NE notification dispatch is disabled. Outbox events remain pending.');

            return self::SUCCESS;
        }

        $limit = max(1, min(200, (int) $this->option('limit')));
        $processed = 0;

        while ($processed < $limit) {
            $event = $this->claimNextEvent();

            if (! $event) {
                break;
            }

            $processed++;

            $user = $event->user;
            if (! $user || ! $user->email || ! $user->email_verified_at) {
                $event->forceFill([
                    'status' => 'skipped',
                    'locked_until' => null,
                    'last_error' => 'Recipient has no verified email address.',
                ])->save();

                continue;
            }

            try {
                $dispatcher->dispatch($event);

                $event->forceFill([
                    'status' => 'sent',
                    'sent_at' => now(),
                    'locked_until' => null,
                    'last_error' => null,
                ])->save();
            } catch (Throwable $exception) {
                report($exception);

                $attempts = (int) $event->attempts;
                $delays = [1, 2, 5, 10, 20, 30, 60, 120, 240, 360];

                $event->forceFill([
                    'status' => $attempts >= 10 ? 'failed' : 'pending',
                    'available_at' => now()->addMinutes($delays[min(max($attempts - 1, 0), 9)]),
                    'locked_until' => null,
                    'last_error' => mb_substr($exception->getMessage(), 0, 1500),
                ])->save();
            }
        }

        $this->info("Dispatched {$processed} notification event(s) to N9NE.");

        return self::SUCCESS;
    }

    private function claimNextEvent(): ?BitcoinNotificationEvent
    {
        return DB::transaction(function (): ?BitcoinNotificationEvent {
            $event = BitcoinNotificationEvent::query()
                ->where(function ($query): void {
                    $query->where(function ($pending): void {
                        $pending->where('status', 'pending')
                            ->where('available_at', '<=', now());
                    })->orWhere(function ($expired): void {
                        $expired->where('status', 'processing')
                            ->where('locked_until', '<=', now());
                    });
                })
                ->orderBy('id')
                ->lock('FOR UPDATE SKIP LOCKED')
                ->first();

            if (! $event) {
                return null;
            }

            $event->forceFill([
                'status' => 'processing',
                'attempts' => (int) $event->attempts + 1,
                'locked_until' => now()->addMinutes(5),
            ])->save();

            return $event->fresh();
        }, 3);
    }
}
