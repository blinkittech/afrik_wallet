<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DeveloperApiRequest;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DeveloperMonitoringController extends Controller
{
    /**
     * Return paginated API request history for the authenticated developer.
     */
    public function requests(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'status' => ['nullable', 'in:success,error'],
            'status_code' => ['nullable', 'integer', 'between:100,599'],
            'method' => [
                'nullable',
                'string',
                'in:GET,POST,PUT,PATCH,DELETE,OPTIONS,HEAD',
            ],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);

        $apiKey = $request->attributes->get('developer_api_key');

        if (!$apiKey) {
            return $this->unauthorized();
        }

        $query = DeveloperApiRequest::query()
            ->where('user_id', $apiKey->user_id)
            ->where('api_key_id', $apiKey->id);

        if (!empty($validated['from'])) {
            $query->where(
                'created_at',
                '>=',
                Carbon::createFromFormat('Y-m-d', $validated['from'])->startOfDay()
            );
        }

        if (!empty($validated['to'])) {
            $query->where(
                'created_at',
                '<=',
                Carbon::createFromFormat('Y-m-d', $validated['to'])->endOfDay()
            );
        }

        if (($validated['status'] ?? null) === 'success') {
            $query->whereBetween('status_code', [200, 299]);
        }

        if (($validated['status'] ?? null) === 'error') {
            $query->where('status_code', '>=', 400);
        }

        if (!empty($validated['status_code'])) {
            $query->where('status_code', $validated['status_code']);
        }

        if (!empty($validated['method'])) {
            $query->where('method', strtoupper($validated['method']));
        }

        $perPage = (int) ($validated['per_page'] ?? 25);

        $requests = $query
            ->select([
                'id',
                'request_id',
                'api_key_id',
                'method',
                'route',
                'status_code',
                'duration_ms',
                'created_at',
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();

        return response()->json([
            'success' => true,
            'data' => $requests->items(),
            'pagination' => [
                'current_page' => $requests->currentPage(),
                'last_page' => $requests->lastPage(),
                'per_page' => $requests->perPage(),
                'total' => $requests->total(),
                'from' => $requests->firstItem(),
                'to' => $requests->lastItem(),
                'has_more_pages' => $requests->hasMorePages(),
            ],
            'filters' => [
                'from' => $validated['from'] ?? null,
                'to' => $validated['to'] ?? null,
                'status' => $validated['status'] ?? null,
                'status_code' => $validated['status_code'] ?? null,
                'method' => $validated['method'] ?? null,
            ],
        ]);
    }

    /**
     * Return aggregated API usage statistics for the authenticated developer.
     */
    public function usage(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => [
                'nullable',
                'date_format:Y-m-d',
                'after_or_equal:from',
                'before_or_equal:today',
            ],
        ]);

        $apiKey = $request->attributes->get('developer_api_key');

        if (!$apiKey) {
            return $this->unauthorized();
        }

        $from = isset($validated['from'])
            ? Carbon::createFromFormat('Y-m-d', $validated['from'])->startOfDay()
            : now()->subDays(29)->startOfDay();

        $to = isset($validated['to'])
            ? Carbon::createFromFormat('Y-m-d', $validated['to'])->endOfDay()
            : now()->endOfDay();

        if ($from->greaterThan($to)) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'invalid_date_range',
                    'message' => 'The start date must not be later than the end date.',
                ],
            ], 422);
        }

        $query = DeveloperApiRequest::query()
            ->where('user_id', $apiKey->user_id)
            ->where('api_key_id', $apiKey->id)
            ->whereBetween('created_at', [$from, $to]);

        $summary = (clone $query)
            ->selectRaw('COUNT(*) as total_requests')
            ->selectRaw(
                'SUM(CASE WHEN status_code BETWEEN 200 AND 299 THEN 1 ELSE 0 END) as successful_requests'
            )
            ->selectRaw(
                'SUM(CASE WHEN status_code >= 400 THEN 1 ELSE 0 END) as failed_requests'
            )
            ->selectRaw(
                'SUM(CASE WHEN status_code BETWEEN 300 AND 399 THEN 1 ELSE 0 END) as redirected_requests'
            )
            ->selectRaw('AVG(duration_ms) as average_duration_ms')
            ->first();

        $dailyUsage = (clone $query)
            ->selectRaw('DATE(created_at) as date')
            ->selectRaw('COUNT(*) as total_requests')
            ->selectRaw(
                'SUM(CASE WHEN status_code BETWEEN 200 AND 299 THEN 1 ELSE 0 END) as successful_requests'
            )
            ->selectRaw(
                'SUM(CASE WHEN status_code >= 400 THEN 1 ELSE 0 END) as failed_requests'
            )
            ->groupByRaw('DATE(created_at)')
            ->orderBy('date')
            ->get()
            ->map(fn ($row) => [
                'date' => $row->date,
                'total_requests' => (int) $row->total_requests,
                'successful_requests' => (int) $row->successful_requests,
                'failed_requests' => (int) $row->failed_requests,
            ]);

        $methodBreakdown = (clone $query)
            ->select('method')
            ->selectRaw('COUNT(*) as total_requests')
            ->groupBy('method')
            ->orderByDesc('total_requests')
            ->get()
            ->map(fn ($row) => [
                'method' => $row->method,
                'total_requests' => (int) $row->total_requests,
            ]);

        return response()->json([
            'success' => true,
            'period' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
            ],
            'summary' => [
                'total_requests' => (int) ($summary->total_requests ?? 0),
                'successful_requests' => (int) ($summary->successful_requests ?? 0),
                'failed_requests' => (int) ($summary->failed_requests ?? 0),
                'redirected_requests' => (int) ($summary->redirected_requests ?? 0),
                'average_duration_ms' => round(
                    (float) ($summary->average_duration_ms ?? 0),
                    2
                ),
            ],
            'daily_usage' => $dailyUsage,
            'method_breakdown' => $methodBreakdown,
        ]);
    }

    private function unauthorized(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'error' => [
                'code' => 'unauthorized',
                'message' => 'A valid authenticated developer API key is required.',
            ],
        ], 401);
    }
}
