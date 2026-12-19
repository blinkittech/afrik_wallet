<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\CountryPayoutCompliancePolicy;
use App\Models\PayoutMarket;
use App\Services\Activity\ActivityLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CountryPayoutCompliancePolicyController extends Controller
{
    public function show(string $country): JsonResponse
    {
        $country = strtoupper($country);
        abort_unless(preg_match('/^[A-Z]{2}$/', $country) === 1, 404);
        $policy = CountryPayoutCompliancePolicy::query()->where('country_code', $country)->first();
        $currency = $policy?->currency_code ?: $this->currencyFor($country);

        return response()->json(['success' => true, 'data' => $this->present(
            $country, $currency,
            $policy?->kyc_required ?? (bool) config('customer_kyc.payout_policy.kyc_required', true),
            $policy?->unverified_single_limit_minor, $policy?->unverified_daily_limit_minor,
            $policy?->unverified_monthly_limit_minor, $policy?->updated_at?->toISOString(),
            $policy?->change_reason, $policy?->updated_by,
        )]);
    }

    public function update(Request $request, string $country, ActivityLogger $activity): JsonResponse
    {
        $country = strtoupper($country);
        abort_unless(preg_match('/^[A-Z]{2}$/', $country) === 1, 404);
        $data = $request->validate([
            'currency_code' => ['required', 'string', 'size:3', 'regex:/^[A-Za-z]{3}$/'],
            'kyc_required' => ['required', 'boolean'],
            'unverified_single_limit_minor' => ['nullable', 'integer', 'min:1'],
            'unverified_daily_limit_minor' => ['nullable', 'integer', 'min:1'],
            'unverified_monthly_limit_minor' => ['nullable', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
        ]);
        $currency = strtoupper($data['currency_code']);
        if (! $this->currencyConfiguredForCountry($country, $currency)) {
            return response()->json(['success' => false, 'message' => 'The supplied currency is not configured for this payout country.'], 422);
        }

        $mandatory = array_map('strtoupper', (array) config('customer_kyc.payout_policy.mandatory_countries', []));
        if (in_array($country, $mandatory, true) && ! $data['kyc_required']) {
            return response()->json(['success' => false, 'message' => 'KYC is mandatory for this country and cannot be disabled by an administrator.'], 422);
        }
        $legacyLimitFields = ['unverified_single_limit_minor', 'unverified_daily_limit_minor', 'unverified_monthly_limit_minor'];
        $providedLegacyLimits = array_filter($legacyLimitFields, fn (string $field): bool => array_key_exists($field, $data) && $data[$field] !== null);
        if ($providedLegacyLimits !== [] && count($providedLegacyLimits) !== count($legacyLimitFields)) {
            return response()->json(['success' => false, 'message' => 'Legacy payout limit fields must either all be supplied or all be omitted. Configure current transaction limits through the shared transaction-limit policy API.'], 422);
        }
        if (count($providedLegacyLimits) === count($legacyLimitFields)
            && ($data['unverified_daily_limit_minor'] < $data['unverified_single_limit_minor']
                || $data['unverified_monthly_limit_minor'] < $data['unverified_daily_limit_minor'])) {
            return response()->json(['success' => false, 'message' => 'Limits must satisfy single transaction ≤ daily ≤ monthly.'], 422);
        }

        $result = DB::transaction(function () use ($country, $currency, $data, $request, $activity): array {
            $existing = CountryPayoutCompliancePolicy::query()
                ->where('country_code', $country)
                ->lockForUpdate()
                ->first();
            $before = [
                'country_code' => $country,
                'currency_code' => $existing?->currency_code ?: $this->currencyFor($country),
                'kyc_required' => $existing?->kyc_required ?? (bool) config('customer_kyc.payout_policy.kyc_required', true),
                'unverified_single_limit_minor' => $existing?->unverified_single_limit_minor,
                'unverified_daily_limit_minor' => $existing?->unverified_daily_limit_minor,
                'unverified_monthly_limit_minor' => $existing?->unverified_monthly_limit_minor,
            ];

            $policy = CountryPayoutCompliancePolicy::query()->updateOrCreate(
                ['country_code' => $country],
                [
                    'currency_code' => $currency,
                    'kyc_required' => (bool) $data['kyc_required'],
                    'unverified_single_limit_minor' => $data['kyc_required'] ? null : ($data['unverified_single_limit_minor'] ?? null),
                    'unverified_daily_limit_minor' => $data['kyc_required'] ? null : ($data['unverified_daily_limit_minor'] ?? null),
                    'unverified_monthly_limit_minor' => $data['kyc_required'] ? null : ($data['unverified_monthly_limit_minor'] ?? null),
                    'updated_by' => $request->user()->getKey(),
                    'change_reason' => $data['reason'],
                ]
            );
            $after = [
                'country_code' => $country,
                'currency_code' => $policy->currency_code,
                'kyc_required' => (bool) $policy->kyc_required,
                'unverified_single_limit_minor' => $policy->unverified_single_limit_minor,
                'unverified_daily_limit_minor' => $policy->unverified_daily_limit_minor,
                'unverified_monthly_limit_minor' => $policy->unverified_monthly_limit_minor,
            ];
            $activity->log('compliance.country_payout_policy_updated', $request->user(), 'Country payout KYC policy was updated.', [
                'before' => $before,
                'after' => $after,
                'reason' => $data['reason'],
            ], $request);

            return ['policy' => $policy, 'before' => $before, 'after' => $after];
        }, 3);
        $policy = $result['policy'];

        return response()->json(['success' => true, 'message' => 'Country payout compliance policy updated.', 'data' => $this->present(
            $country, $currency, $policy->kyc_required, $policy->unverified_single_limit_minor,
            $policy->unverified_daily_limit_minor, $policy->unverified_monthly_limit_minor,
            $policy->updated_at?->toISOString(), $policy->change_reason, $policy->updated_by,
        )]);
    }

    private function currencyFor(string $country): ?string
    {
        $market = PayoutMarket::query()->with(['currencies' => fn ($query) => $query->orderBy('enabled', 'desc')->orderBy('id')])
            ->where('country_code', strtoupper($country))->first();
        $currency = $market?->currencies?->first()?->currency_code;
        if (is_string($currency) && preg_match('/^[A-Z]{3}$/', strtoupper($currency))) {
            return strtoupper($currency);
        }

        // Temporary compatibility for countries not yet imported into the
        // database market catalogue. Database configuration always wins.
        $map = (array) config('middleware.market.currency_by_country', []);
        $currency = $map[strtoupper($country)] ?? null;
        return is_string($currency) && preg_match('/^[A-Z]{3}$/', strtoupper($currency)) ? strtoupper($currency) : null;
    }

    private function currencyConfiguredForCountry(string $country, string $currency): bool
    {
        $market = PayoutMarket::query()->with('currencies')->where('country_code', strtoupper($country))->first();
        if ($market && $market->currencies->isNotEmpty()) {
            return $market->currencies->contains(fn ($row) => strtoupper((string) $row->currency_code) === strtoupper($currency));
        }
        $map = (array) config('middleware.market.currency_by_country', []);
        return strtoupper((string) ($map[strtoupper($country)] ?? '')) === strtoupper($currency);
    }

    private function present(string $country, ?string $currency, bool $required, ?int $single, ?int $daily, ?int $monthly, ?string $updatedAt, ?string $reason, ?string $updatedBy): array
    {
        return [
            'country_code' => $country, 'currency_code' => $currency,
            'kyc_required' => $required, 'kyc_mode' => $required ? 'required' : 'optional',
            'unverified_single_limit_minor' => $single,
            'unverified_daily_limit_minor' => $daily,
            'unverified_monthly_limit_minor' => $monthly,
            'amount_unit' => 'minor', 'legacy_limit_fields_deprecated' => true, 'updated_at' => $updatedAt,
            'updated_by' => $updatedBy, 'change_reason' => $reason,
            'mandatory_by_deployment_config' => in_array($country, array_map('strtoupper', (array) config('customer_kyc.payout_policy.mandatory_countries', [])), true),
        ];
    }
}
