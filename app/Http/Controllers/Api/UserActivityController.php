<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UserActivityController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $logs = ActivityLog::query()
            ->where('user_id', $request->user()->getKey())
            ->latest('created_at')
            ->latest('id')
            ->paginate(min(50, max(1, (int) $request->query('per_page', 20))))
            ->through(fn (ActivityLog $log) => [
                'id' => $log->getKey(),
                'event' => $log->event,
                'description' => $log->description,
                'ip_address' => $log->ip_address,
                'created_at' => $log->created_at?->toIso8601String(),
            ]);

        return response()->json(['success' => true, 'data' => $logs]);
    }
}
