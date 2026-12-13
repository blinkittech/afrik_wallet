<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Middleware\Operations\Health\SystemHealthService;
use Illuminate\Http\JsonResponse;

class SystemHealthController extends Controller
{
    public function show(SystemHealthService $health): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $health->report(false)]);
    }

    /** Performs only read-only database and node RPC diagnostics. */
    public function diagnose(SystemHealthService $health): JsonResponse
    {
        $report = $health->report(true);
        $status = $report['status'] === 'unhealthy' ? 503 : 200;

        return response()->json(['success' => $status === 200, 'data' => $report], $status);
    }
}
