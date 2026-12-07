<?php

namespace App\Services\Activity;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Http\Request;

class ActivityLogger
{
    public function log(
        string $event,
        ?User $user = null,
        ?string $description = null,
        array $metadata = [],
        ?Request $request = null
    ): void {
        $request ??= request();

        ActivityLog::create([
            'user_id' => $user?->getKey(),
            'event' => $event,
            'description' => $description,
            'ip_address' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 2000),
            'metadata' => $metadata ?: null,
        ]);
    }
}
