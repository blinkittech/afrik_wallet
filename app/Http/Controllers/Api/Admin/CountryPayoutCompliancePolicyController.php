<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\CountryPayoutCompliancePolicy;
use App\Services\Activity\ActivityLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CountryPayoutCompliancePolicyController extends Controller
{
    public function show(string $country): JsonResponse
    {
        $country = strtoupper($country);
        abort_unless(preg_match('/^[A-Z]{2}$/', $country) === 1, 404);
        $policy = CountryPayoutCompliancePolicy::query()->where('country_code', $country)->first();

        return response()->json(['success' => true, 'data' => $this->present(
            $country,
            $policy?->kyc_required ?? (bool) config('customer_kyc.payout_policy.kyc_required', true),
            $policy?->unverified_single_limit_xaf,
            $policy?->unverified_daily_limit_xaf,
            $policy?->unverified_monthly_limit_xaf,
            $policy?->updated_at?->toISOString(),
            $policy?->change_reason,
            $policy?->updated_by,
        )]);
    }

    public function update(Request $request, string $country, ActivityLogger $activity): JsonResponse
    {
        $country = strtoupper($country);
        abort_unless(preg_match('/^[A-Z]{2}$/', $country) === 1, 404);

        $mandatoryCountries = array_map('strtoupper', (array) config('customer_kyc.payout_policy.mandatory_countries', []));
        $data = $request->validate([
            'kyc_required' => ['required', 'boolean'],
            'unverified_single_limit_xaf' => ['nullable', 'integer', 'min:1'],
            'unverified_daily_limit_xaf' => ['nullable', 'integer', 'min:1'],
            'unverified_monthly_limit_xaf' => ['nullable', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
        ]);

        if (in_array($country, $mandatoryCountries, true) && ! $data['kyc_required']) {
            return response()->json(['success' => false, 'message' => 'KYC is mandatory for this country and cannot be disabled by an administrator.'], 422);
        }

        if (! $data['kyc_required']) {
            foreach (['unverified_single_limit_xaf', 'unverified_daily_limit_xaf', 'unverified_monthly_limit_xaf'] as $field) {
                if (empty($data[$field])) {
                    return response()->json(['success' => false, 'message' => 'All three unverified payout limits are required when KYC is optional.', 'errors' => [$field => ['This limit is required when KYC is optional.']]], 422);
                }
            }
            if ($data['unverified_daily_limit_xaf'] < $data['unverified_single_limit_xaf']
                || $data['unverified_monthly_limit_xaf'] < $data['unverified_daily_limit_xaf']) {
                return response()->json(['success' => false, 'message' => 'Limits must satisfy single transaction ≤ daily ≤ monthly.'], 422);
            }
        }

        $policy = CountryPayoutCompliancePolicy::query()->updateOrCreate(
            ['country_code' => $country],
            [
                'kyc_required' => (bool) $data['kyc_required'],
                'unverified_single_limit_xaf' => $data['kyc_required'] ? null : $data['unverified_single_limit_xaf'],
                'unverified_daily_limit_xaf' => $data['kyc_required'] ? null : $data['unverified_daily_limit_xaf'],
                'unverified_monthly_limit_xaf' => $data['kyc_required'] ? null : $data['unverified_monthly_limit_xaf'],
                'updated_by' => $request->user()->getKey(),
                'change_reason' => $data['reason'],
            ]
        );

        $activity->log('compliance.country_payout_policy_updated', $request->user(), 'Country payout KYC policy was updated.', [
            'country_code' => $country,
            'kyc_required' => (bool) $policy->kyc_required,
            'unverified_single_limit_xaf' => $policy->unverified_single_limit_xaf,
            'unverified_daily_limit_xaf' => $policy->unverified_daily_limit_xaf,
            'unverified_monthly_limit_xaf' => $policy->unverified_monthly_limit_xaf,
            'reason' => $data['reason'],
        ], $request);

        return response()->json(['success' => true, 'message' => 'Country payout compliance policy updated.', 'data' => $this->present(
            $country, $policy->kyc_required, $policy->unverified_single_limit_xaf,
            $policy->unverified_daily_limit_xaf, $policy->unverified_monthly_limit_xaf,
            $policy->updated_at?->toISOString(), $policy->change_reason, $policy->updated_by,
        )]);
    }

    private function present(string $country, bool $required, ?int $single, ?int $daily, ?int $monthly, ?string $updatedAt, ?string $reason, ?string $updatedBy): array
    {
        return [
            'country_code' => $country,
            'currency' => $country === 'CM' ? 'XAF' : null,
            'kyc_required' => $required,
            'kyc_mode' => $required ? 'required' : 'optional',
            'unverified_single_limit_xaf' => $single,
            'unverified_daily_limit_xaf' => $daily,
            'unverified_monthly_limit_xaf' => $monthly,
            'updated_at' => $updatedAt,
            'updated_by' => $updatedBy,
            'change_reason' => $reason,
            'mandatory_by_deployment_config' => in_array($country, array_map('strtoupper', (array) config('customer_kyc.payout_policy.mandatory_countries', [])), true),
        ];
    }
}
