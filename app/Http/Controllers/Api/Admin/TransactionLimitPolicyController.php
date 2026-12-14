<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\TransactionLimitPolicy;
use App\Services\Activity\ActivityLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class TransactionLimitPolicyController extends Controller
{
    private const TYPES = ['btc_layer1_send', 'lightning_send', 'btc_fiat_payout'];
    private const KYC = ['unverified', 'verified'];

    public function index(Request $request): JsonResponse
    {
        $query = TransactionLimitPolicy::query();
        foreach (['transaction_type', 'country_code', 'kyc_status', 'denomination', 'is_enabled'] as $field) {
            if ($request->filled($field)) {
                $query->where($field, $request->input($field));
            }
        }

        return response()->json(['success' => true, 'data' => $query->orderBy('transaction_type')->orderBy('country_code')->paginate(100)]);
    }

    public function store(Request $request, ActivityLogger $activity): JsonResponse
    {
        $data = $this->validated($request);
        $duplicateQuery = TransactionLimitPolicy::query()
            ->where('transaction_type', $data['transaction_type'])
            ->where('kyc_status', $data['kyc_status'])
            ->where('denomination', $data['denomination']);
        if (($data['country_code'] ?? null) === null) $duplicateQuery->whereNull('country_code');
        else $duplicateQuery->where('country_code', $data['country_code']);
        if ($duplicateQuery->exists()) abort(409, 'A policy already exists for this transaction type, country, KYC status and denomination. Update the existing policy.');
        $policy = DB::transaction(function () use ($data, $request, $activity) {
            $policy = TransactionLimitPolicy::query()->create($data);
            $activity->log('compliance.transaction_limit_policy_created', $request->user(), 'A transaction limit policy was created.', [
                'policy_id' => $policy->id,
                'transaction_type' => $policy->transaction_type,
                'country_code' => $policy->country_code,
                'kyc_status' => $policy->kyc_status,
                'denomination' => $policy->denomination,
                'single_limit' => $policy->single_limit,
                'daily_limit' => $policy->daily_limit,
                'monthly_limit' => $policy->monthly_limit,
            ], $request);
            return $policy;
        }, 3);

        return response()->json(['success' => true, 'data' => $policy], 201);
    }

    public function update(Request $request, int $policy, ActivityLogger $activity): JsonResponse
    {
        $record = TransactionLimitPolicy::query()->findOrFail($policy);
        $data = $this->validated($request, true);
        $effectiveLimits = array_merge($record->only(['single_limit', 'daily_limit', 'monthly_limit']), $data);
        if ((int) $effectiveLimits['single_limit'] > (int) $effectiveLimits['daily_limit']
            || (int) $effectiveLimits['daily_limit'] > (int) $effectiveLimits['monthly_limit']) {
            abort(422, 'Limits must satisfy single transaction ≤ daily ≤ monthly.');
        }
        $effectiveFrom = array_key_exists('effective_from', $data) ? $data['effective_from'] : $record->effective_from;
        $effectiveUntil = array_key_exists('effective_until', $data) ? $data['effective_until'] : $record->effective_until;
        if ($effectiveFrom && $effectiveUntil && $effectiveUntil <= $effectiveFrom) {
            abort(422, 'The policy end date must be later than its effective start date.');
        }
        DB::transaction(function () use ($record, $data, $request, $activity): void {
            $before = $record->only(array_keys($data));
            $record->fill($data)->save();
            $activity->log('compliance.transaction_limit_policy_updated', $request->user(), 'A transaction limit policy was updated.', [
                'policy_id' => $record->id,
                'before' => $before,
                'after' => $record->only(array_keys($data)),
            ], $request);
        }, 3);

        return response()->json(['success' => true, 'data' => $record->fresh()]);
    }

    private function validated(Request $request, bool $partial = false): array
    {
        $required = $partial ? 'sometimes|required' : 'required';
        $data = $request->validate([
            'transaction_type' => [$required, 'string', Rule::in(self::TYPES)],
            'country_code' => ['sometimes', 'nullable', 'string', 'size:2', 'regex:/^[A-Za-z]{2}$/'],
            'kyc_status' => [$required, 'string', Rule::in(self::KYC)],
            'denomination' => [$required, 'string', 'min:2', 'max:8', 'regex:/^[A-Z0-9_]+$/'],
            'single_limit' => [$required, 'integer', 'min:1'],
            'daily_limit' => [$required, 'integer', 'min:1'],
            'monthly_limit' => [$required, 'integer', 'min:1'],
            'is_enabled' => ['sometimes', 'boolean'],
            'effective_from' => ['sometimes', 'nullable', 'date'],
            'effective_until' => ['sometimes', 'nullable', 'date', 'after:effective_from'],
        ]);

        if (isset($data['country_code'])) $data['country_code'] = strtoupper($data['country_code']);
        if (isset($data['denomination'])) $data['denomination'] = strtoupper($data['denomination']);
        if (isset($data['single_limit'], $data['daily_limit'], $data['monthly_limit'])
            && ($data['single_limit'] > $data['daily_limit'] || $data['daily_limit'] > $data['monthly_limit'])) {
            abort(422, 'Limits must satisfy single transaction ≤ daily ≤ monthly.');
        }

        return $data;
    }
}
