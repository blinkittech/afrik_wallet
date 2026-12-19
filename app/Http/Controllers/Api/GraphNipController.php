<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Middleware\Providers\Adapters\Graph\GraphNipPayoutAdapter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/** Customer-facing Graph bank discovery and beneficiary name resolution. */
final class GraphNipController extends Controller
{
    public function banks(GraphNipPayoutAdapter $graph): JsonResponse
    {
        try {
            $response = $graph->banks();
            $data = $response['data'] ?? $response['banks'] ?? $response;
            return response()->json(['success' => true, 'data' => is_array($data) ? $data : []]);
        } catch (Throwable $exception) {
            report($exception);
            return response()->json(['success' => false, 'message' => 'Nigerian bank directory is temporarily unavailable.'], 503);
        }
    }

    public function resolveAccount(Request $request, GraphNipPayoutAdapter $graph): JsonResponse
    {
        $data = $request->validate([
            'account_number' => ['required','string','regex:/^\d{10}$/'],
            'bank_code' => ['required','string','max:20'],
            'account_type' => ['sometimes','string','in:personal,business'],
        ]);
        try {
            $result = $graph->resolveAccount($data);
            $resolved = (array) ($result['data'] ?? $result);
            $name = $resolved['account_name'] ?? $resolved['beneficiary_name'] ?? $resolved['name'] ?? null;
            if (! is_string($name) || trim($name) === '') {
                return response()->json(['success' => false, 'message' => 'Graph could not confirm the beneficiary name.'], 422);
            }
            return response()->json(['success' => true, 'data' => [
                'account_number' => $data['account_number'], 'bank_code' => $data['bank_code'],
                'beneficiary_name' => trim($name), 'account_type' => $data['account_type'] ?? 'personal',
            ]]);
        } catch (Throwable $exception) {
            report($exception);
            return response()->json(['success' => false, 'message' => 'Bank account resolution is temporarily unavailable.'], 503);
        }
    }
}
