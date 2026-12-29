<?php

namespace App\Middleware\Notifications;

use App\Models\BitcoinNotificationEvent;
use Illuminate\Database\Eloquent\Model;

final class NotificationEventRecorder
{
    public function record(
        string $eventType,
        string $eventKey,
        int|string $userId,
        ?Model $subject,
        array $data,
    ): BitcoinNotificationEvent {
        return BitcoinNotificationEvent::query()->firstOrCreate(
            ['event_key' => $eventKey],
            [
                'event_type' => $eventType,
                'user_id' => $userId,
                'subject_type' => $subject ? $subject::class : null,
                'subject_id' => $subject ? (string) $subject->getKey() : null,
                'payload' => $data,
                'status' => 'pending',
                'attempts' => 0,
                'available_at' => now(),
            ],
        );
    }
}
