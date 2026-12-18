<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Middleware\Providers\Registry\PayoutProviderRegistry;
use Illuminate\Http\JsonResponse;

/**
 * Customer-safe catalogue of payout corridors currently enabled by Middleware.
 * It never advertises a corridor that the customer quote API cannot process.
 */
final class UserPayoutCorridorController extends Controller
{
    public function index(PayoutProviderRegistry $providers): JsonResponse
    {
        $rateConfigured = is_numeric(config('services.usd_xaf.rate_milli'))
            && (int) config('services.usd_xaf.rate_milli') > 0;

        $corridors = [];
        if ((bool) config('services.fiat_payouts.enabled', false) && $rateConfigured) {
            foreach ($providers->capabilities(true) as $provider) {
                // The current reviewed customer payout implementation supports
                // Cameroon XAF Mobile Money only. Future adapters/corridors are
                // not advertised until the customer quote lifecycle supports them.
                if (! in_array('CM', $provider['countries'] ?? [], true)
                    || ! in_array('XAF', $provider['currencies'] ?? [], true)
                    || ! in_array('mobile_money', array_map('strtolower', $provider['rails'] ?? []), true)) {
                    continue;
                }

                $operators = array_values(array_intersect(
                    ['MTN', 'ORANGE'],
                    $provider['operators'] ?? []
                ));
                if ($operators === []) {
                    continue;
                }

                $key = 'CM:XAF:mobile_money';
                $corridors[$key] ??= [
                    'country_code' => 'CM',
                    'country_name' => 'Cameroon',
                    'currency_code' => 'XAF',
                    'currency_name' => 'Central African CFA franc',
                    'payout_rail' => 'mobile_money',
                    'operators' => [],
                    'providers' => [],
                ];
                $corridors[$key]['operators'] = array_values(array_unique(array_merge(
                    $corridors[$key]['operators'],
                    $operators
                )));
                $corridors[$key]['providers'][] = $provider['identifier'];
            }
        }

        return response()->json([
            'success' => true,
            'data' => [
                'corridors' => array_values($corridors),
                'available' => $corridors !== [],
            ],
        ]);
    }
}
