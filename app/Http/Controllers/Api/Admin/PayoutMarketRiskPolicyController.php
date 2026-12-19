<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\PayoutMarket;
use App\Models\PayoutMarketRiskPolicy;
use App\Services\Activity\ActivityLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PayoutMarketRiskPolicyController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = PayoutMarketRiskPolicy::query();
        if ($request->filled('country_code')) $query->where('country_code', strtoupper((string) $request->input('country_code')));
        if ($request->filled('currency_code')) $query->where('currency_code', strtoupper((string) $request->input('currency_code')));
        return response()->json(['success' => true, 'data' => $query->orderBy('country_code')->orderBy('currency_code')->paginate(100)]);
    }

    public function show(string $country, string $currency): JsonResponse
    {
        [$country, $currency] = $this->scope($country, $currency);
        $policy = PayoutMarketRiskPolicy::query()->where('country_code', $country)->where('currency_code', $currency)->first();
        return response()->json(['success' => true, 'data' => $this->present($country, $currency, $policy)]);
    }

    public function update(Request $request, string $country, string $currency, ActivityLogger $activity): JsonResponse
    {
        [$country, $currency] = $this->scope($country, $currency);
        $data = $request->validate([
            'manual_review_threshold_minor' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'max_transactions_per_hour' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:10000'],
            'max_amount_per_hour' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'enabled' => ['sometimes', 'boolean'],
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
        ]);
        if (! array_intersect(array_keys($data), ['manual_review_threshold_minor', 'max_transactions_per_hour', 'max_amount_per_hour', 'enabled'])) {
            abort(422, 'At least one risk policy setting must be supplied.');
        }
        $reason = $data['reason'];
        unset($data['reason']);

        $policy = DB::transaction(function () use ($country, $currency, $data, $reason, $request, $activity) {
            // Lock the parent market as well as the policy row. This serializes
            // first-time policy creation where no child row exists to lock.
            PayoutMarket::query()->where('country_code', $country)->lockForUpdate()->firstOrFail();
            $policy = PayoutMarketRiskPolicy::query()->where('country_code', $country)->where('currency_code', $currency)->lockForUpdate()->first();
            $before = $policy?->only(['country_code', 'currency_code', 'manual_review_threshold_minor', 'max_transactions_per_hour', 'max_amount_per_hour', 'enabled']);
            $policy = PayoutMarketRiskPolicy::query()->updateOrCreate(
                ['country_code' => $country, 'currency_code' => $currency],
                array_merge($data, ['updated_by' => $request->user()->getKey(), 'change_reason' => $reason])
            );
            $activity->log('compliance.payout_market_risk_policy_updated', $request->user(), 'Payout market risk policy was updated.', [
                'before' => $before,
                'after' => $policy->only(['country_code', 'currency_code', 'manual_review_threshold_minor', 'max_transactions_per_hour', 'max_amount_per_hour', 'enabled']),
                'reason' => $reason,
            ], $request);
            return $policy->fresh();
        }, 3);

        return response()->json(['success' => true, 'message' => 'Payout market risk policy updated.', 'data' => $this->present($country, $currency, $policy)]);
    }

    private function scope(string $country, string $currency): array
    {
        $country = strtoupper(trim($country));
        $currency = strtoupper(trim($currency));
        abort_unless(preg_match('/^[A-Z]{2}$/', $country) === 1 && preg_match('/^[A-Z0-9_]{2,8}$/', $currency) === 1, 404);
        $market = PayoutMarket::query()->with('currencies')->where('country_code', $country)->first();
        abort_unless($market, 404, 'The payout country is not configured.');
        if ($currency !== 'SAT') {
            abort_unless($market->currencies->contains(fn ($row) => strtoupper((string) $row->currency_code) === $currency), 422, 'The currency is not configured for this payout market.');
        }
        return [$country, $currency];
    }

    private function present(string $country, string $currency, ?PayoutMarketRiskPolicy $policy): array
    {
        return [
            'country_code' => $country,
            'currency_code' => $currency,
            'manual_review_threshold_minor' => $policy?->manual_review_threshold_minor,
            'max_transactions_per_hour' => $policy?->max_transactions_per_hour,
            'max_amount_per_hour' => $policy?->max_amount_per_hour,
            'enabled' => $policy?->enabled ?? false,
            'configured' => $policy !== null,
            'updated_at' => $policy?->updated_at?->toISOString(),
            'updated_by' => $policy?->updated_by,
            'change_reason' => $policy?->change_reason,
        ];
    }
}
