<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\TransactionLimitPolicy;
use App\Models\PayoutMarket;
use App\Services\Activity\ActivityLogger;
use App\Middleware\Providers\Registry\PayoutProviderRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\QueryException;
use Illuminate\Validation\Rule;

class TransactionLimitPolicyController extends Controller
{
    private const TYPES = ['btc_layer1_send', 'lightning_send', 'btc_fiat_payout'];
    private const KYC = ['unverified', 'verified'];

    public function index(Request $request): JsonResponse
    {
        $query = TransactionLimitPolicy::query();
        foreach (['transaction_type', 'provider_identifier', 'country_code', 'kyc_status', 'denomination', 'is_enabled'] as $field) {
            if ($request->filled($field)) {
                $query->where($field, $request->input($field));
            }
        }

        return response()->json(['success' => true, 'data' => $query->orderBy('transaction_type')->orderBy('country_code')->paginate(100)]);
    }

    public function store(Request $request, ActivityLogger $activity, PayoutProviderRegistry $providers): JsonResponse
    {
        $data = $this->validated($request);
        $reason = $data['reason'];
        unset($data['reason']);
        $this->assertValidScope($data, $providers);
        $this->assertValidEffectiveWindow($data);

        try {
            $policy = DB::transaction(function () use ($data, $reason, $request, $activity): TransactionLimitPolicy {
            $duplicateQuery = TransactionLimitPolicy::query()
                ->where('transaction_type', $data['transaction_type'])
                ->where('provider_identifier', $data['provider_identifier'] ?? null)
                ->where('kyc_status', $data['kyc_status'])
                ->where('denomination', $data['denomination']);
            if (($data['country_code'] ?? null) === null) {
                $duplicateQuery->whereNull('country_code');
            } else {
                $duplicateQuery->where('country_code', $data['country_code']);
            }
            if ($duplicateQuery->exists()) {
                abort(409, 'A policy already exists for this transaction type, country, KYC status and denomination. Update the existing policy.');
            }

            $policy = TransactionLimitPolicy::query()->create($data);
            $activity->log('compliance.transaction_limit_policy_created', $request->user(), 'A transaction limit policy was created.', [
                'policy_id' => $policy->id,
                'before' => null,
                'after' => $policy->only(['transaction_type', 'provider_identifier', 'country_code', 'kyc_status', 'denomination', 'single_limit', 'daily_limit', 'monthly_limit', 'is_enabled', 'effective_from', 'effective_until']),
                'reason' => $reason,
            ], $request);
                return $policy;
            }, 3);
        } catch (QueryException $exception) {
            if ($this->isDuplicatePolicyScope($exception)) {
                abort(409, 'A policy already exists for this transaction type, country, KYC status and denomination. Update the existing policy.');
            }
            throw $exception;
        }

        return response()->json(['success' => true, 'data' => $policy], 201);
    }

    public function update(Request $request, int $policy, ActivityLogger $activity, PayoutProviderRegistry $providers): JsonResponse
    {
        $data = $this->validated($request, true);
        $reason = $data['reason'];
        unset($data['reason']);

        try {
            $record = DB::transaction(function () use ($policy, $data, $reason, $request, $activity, $providers): TransactionLimitPolicy {
            $record = TransactionLimitPolicy::query()->whereKey($policy)->lockForUpdate()->firstOrFail();
            $effective = array_merge($record->only([
                'transaction_type', 'provider_identifier', 'country_code', 'kyc_status', 'denomination',
                'single_limit', 'daily_limit', 'monthly_limit', 'is_enabled',
                'effective_from', 'effective_until',
            ]), $data);

            $this->assertValidScope($effective, $providers);

            if ((int) $effective['single_limit'] > (int) $effective['daily_limit']
                || (int) $effective['daily_limit'] > (int) $effective['monthly_limit']) {
                abort(422, 'Limits must satisfy single transaction ≤ daily ≤ monthly.');
            }
            $this->assertValidEffectiveWindow($effective);

            $duplicateQuery = TransactionLimitPolicy::query()
                ->where('transaction_type', $effective['transaction_type'])
                ->where('provider_identifier', $effective['provider_identifier'] ?? null)
                ->where('kyc_status', $effective['kyc_status'])
                ->where('denomination', $effective['denomination'])
                ->whereKeyNot($record->getKey());
            if ($effective['country_code'] === null) {
                $duplicateQuery->whereNull('country_code');
            } else {
                $duplicateQuery->where('country_code', strtoupper((string) $effective['country_code']));
            }
            if ($duplicateQuery->exists()) {
                abort(409, 'Another policy already uses this transaction type, country, KYC status and denomination.');
            }

            $fields = ['transaction_type', 'provider_identifier', 'country_code', 'kyc_status', 'denomination', 'single_limit', 'daily_limit', 'monthly_limit', 'is_enabled', 'effective_from', 'effective_until'];
            $before = $record->only($fields);
            $record->fill($data)->save();
            $after = $record->fresh()->only($fields);
            $activity->log('compliance.transaction_limit_policy_updated', $request->user(), 'A transaction limit policy was updated.', [
                'policy_id' => $record->id,
                'before' => $before,
                'after' => $after,
                'reason' => $reason,
            ], $request);
                return $record->fresh();
            }, 3);
        } catch (QueryException $exception) {
            if ($this->isDuplicatePolicyScope($exception)) {
                abort(409, 'Another policy already uses this transaction type, country, KYC status and denomination.');
            }
            throw $exception;
        }

        return response()->json(['success' => true, 'data' => $record]);
    }

    /** Prevent administrators from defining policies that no transaction rail can consume. */
    private function isDuplicatePolicyScope(QueryException $exception): bool
    {
        $message = strtolower($exception->getMessage());
        return str_contains($message, 'transaction_limit_policy_global_unique')
            || str_contains($message, 'transaction_limit_policy_country_unique')
            || str_contains($message, 'txn_limit_policy_global_provider_unique')
            || str_contains($message, 'txn_limit_policy_global_adapter_unique')
            || str_contains($message, 'txn_limit_policy_country_provider_unique')
            || str_contains($message, 'txn_limit_policy_country_adapter_unique');
    }

    private function assertValidScope(array $scope, PayoutProviderRegistry $providers): void
    {
        $type = $scope['transaction_type'] ?? null;
        $denomination = strtoupper((string) ($scope['denomination'] ?? ''));
        $providerIdentifier = strtolower(trim((string) ($scope['provider_identifier'] ?? '')));
        if ($providerIdentifier !== '' && $type !== 'btc_fiat_payout') {
            abort(422, 'A payout adapter can only be assigned to a BTC-to-local-fiat payout limit policy.');
        }
        if ($providerIdentifier !== '') {
            try { $adapter = $providers->get($providerIdentifier, false); }
            catch (\Throwable) { abort(422, 'The selected payout adapter is not registered in AFRIK Middleware.'); }
            $capability = collect($providers->capabilities(false))->firstWhere('identifier', $providerIdentifier) ?? [];
            $adapterCountries = array_map('strtoupper', (array) ($capability['countries'] ?? $adapter->countries()));
            $adapterCurrencies = array_map('strtoupper', (array) ($capability['currencies'] ?? $adapter->currencies()));
            $countryCode = strtoupper((string) ($scope['country_code'] ?? ''));
            if ($countryCode !== '' && ! in_array($countryCode, $adapterCountries, true)) {
                abort(422, 'The selected payout adapter does not support this policy country in its configured routing scope.');
            }
            if (! in_array($denomination, $adapterCurrencies, true)) {
                abort(422, 'The policy denomination must be a currency enabled for the selected payout adapter.');
            }
            $scope['provider_identifier'] = $providerIdentifier;
        }

        if (in_array($type, ['btc_layer1_send', 'lightning_send'], true) && $denomination !== 'SAT') {
            abort(422, 'Bitcoin Layer 1 and Lightning transaction limits must use SAT denomination.');
        }

        $country = $scope['country_code'] ?? null;
        if ($type === 'btc_fiat_payout' && $country !== null) {
            $market = PayoutMarket::query()->with('currencies')->where('country_code', strtoupper((string) $country))->first();
            $configuredCurrencies = $market?->currencies?->pluck('currency_code')->map(fn ($value) => strtoupper((string) $value))->all() ?? [];
            if ($configuredCurrencies === []) {
                // Temporary compatibility for markets not yet imported into
                // the database. Once a market has currency rows, only those
                // rows are authoritative for policy denomination validation.
                $currencyMap = (array) config('middleware.market.currency_by_country', []);
                $legacyCurrency = strtoupper((string) ($currencyMap[strtoupper((string) $country)] ?? ''));
                if ($legacyCurrency !== '') $configuredCurrencies = [$legacyCurrency];
            }
            if (! in_array($denomination, $configuredCurrencies, true)) {
                abort(422, 'Fiat payout policy denomination must match a currency configured for its payout market.');
            }
        }
    }

    private function assertValidEffectiveWindow(array $scope): void
    {
        $from = $scope['effective_from'] ?? null;
        $until = $scope['effective_until'] ?? null;
        if ($from && $until && Carbon::parse($until)->lessThanOrEqualTo(Carbon::parse($from))) {
            abort(422, 'The policy end date must be later than its effective start date.');
        }
    }

    private function validated(Request $request, bool $partial = false): array
    {
        // Keep conditional rules as separate entries. A pipe-delimited
        // "sometimes|required" string is parsed as one validator method
        // by Request::validate() when supplied inside a rule array.
        $required = $partial ? ['sometimes', 'required'] : ['required'];
        $data = $request->validate([
            'transaction_type' => [...$required, 'string', Rule::in(self::TYPES)],
            'provider_identifier' => ['sometimes', 'nullable', 'string', 'max:64', 'regex:/^[a-z0-9_-]+$/'],
            'country_code' => ['sometimes', 'nullable', 'string', 'size:2', 'regex:/^[A-Za-z]{2}$/'],
            'kyc_status' => [...$required, 'string', Rule::in(self::KYC)],
            'denomination' => [...$required, 'string', 'min:2', 'max:8', 'regex:/^[A-Z0-9_]+$/'],
            'single_limit' => [...$required, 'integer', 'min:1'],
            'daily_limit' => [...$required, 'integer', 'min:1'],
            'monthly_limit' => [...$required, 'integer', 'min:1'],
            'is_enabled' => ['sometimes', 'boolean'],
            'effective_from' => ['sometimes', 'nullable', 'date'],
            'effective_until' => ['sometimes', 'nullable', 'date'],
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
        ]);

        if (isset($data['country_code'])) $data['country_code'] = strtoupper($data['country_code']);
        if (isset($data['provider_identifier'])) $data['provider_identifier'] = strtolower(trim($data['provider_identifier']));
        if (isset($data['denomination'])) $data['denomination'] = strtoupper($data['denomination']);
        if (isset($data['single_limit'], $data['daily_limit'], $data['monthly_limit'])
            && ($data['single_limit'] > $data['daily_limit'] || $data['daily_limit'] > $data['monthly_limit'])) {
            abort(422, 'Limits must satisfy single transaction ≤ daily ≤ monthly.');
        }

        return $data;
    }
}
