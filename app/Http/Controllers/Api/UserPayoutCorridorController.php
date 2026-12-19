<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Middleware\Capabilities\PayoutMarketRegistry;
use Illuminate\Http\JsonResponse;

/** Customer-safe catalogue of fully executable Middleware payout corridors. */
final class UserPayoutCorridorController extends Controller
{
    public function index(PayoutMarketRegistry $markets): JsonResponse
    {
        $corridors = (bool) config('services.fiat_payouts.enabled', false)
            ? $markets->corridors()
            : [];

        return response()->json([
            'success' => true,
            'data' => [
                'corridors' => $corridors,
                'available' => $corridors !== [],
            ],
        ]);
    }
}
