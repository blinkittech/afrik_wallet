<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Middleware\Providers\Registry\PayoutProviderRegistry;
use App\Models\PayoutProviderConfiguration;
use App\Services\Activity\ActivityLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class PayoutProviderConfigurationController extends Controller
{
    public function index(PayoutProviderRegistry $providers): JsonResponse
    {
        $registered = collect($providers->capabilities(false))->keyBy('identifier');
        $records = PayoutProviderConfiguration::query()->orderBy('identifier')->get();

        return response()->json([
            'success' => true,
            'data' => $records->map(function (PayoutProviderConfiguration $record) use ($registered): array {
                $adapter = $registered->get($record->identifier);
                return [
                    'identifier' => $record->identifier,
                    'registered' => $adapter !== null,
                    'enabled' => (bool) $record->enabled,
                    'is_default' => (bool) $record->is_default,
                    'countries' => $record->countries ?? [],
                    'currencies' => $record->currencies ?? [],
                    'operators' => $record->operators ?? [],
                    'effective' => $adapter !== null && $record->enabled && $record->is_default && (bool) config('services.fiat_payouts.enabled', false),
                    'changed_at' => $record->updated_at?->toISOString(),
                    'change_reason' => $record->change_reason,
                ];
            })->values(),
            'global_execution_enabled' => (bool) config('services.fiat_payouts.enabled', false),
            'default_provider' => PayoutProviderRegistry::defaultIdentifier(),
        ]);
    }

    public function update(
        Request $request,
        string $providerIdentifier,
        PayoutProviderRegistry $providers,
        ActivityLogger $activity,
    ): JsonResponse {
        $identifier = strtolower(trim($providerIdentifier));
        try {
            $providers->get($identifier, false);
        } catch (Throwable) {
            return response()->json([
                'success' => false,
                'error' => ['code' => 'provider_adapter_not_registered', 'message' => 'No Middleware adapter is registered for this provider.'],
            ], 404);
        }

        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'make_default' => ['sometimes', 'boolean'],
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
        ]);
        if (! array_key_exists('enabled', $data) && ! array_key_exists('make_default', $data)) {
            throw ValidationException::withMessages(['enabled' => 'Specify enabled or make_default.']);
        }

        $record = DB::transaction(function () use ($identifier, $data, $request, $activity): PayoutProviderConfiguration {
            PayoutProviderConfiguration::query()->lockForUpdate()->get();
            $record = PayoutProviderConfiguration::query()->where('identifier', $identifier)->lockForUpdate()->firstOrFail();
            $enabled = array_key_exists('enabled', $data) ? (bool) $data['enabled'] : (bool) $record->enabled;
            $makeDefault = array_key_exists('make_default', $data) && (bool) $data['make_default'];

            if ($makeDefault && ! $enabled) {
                throw ValidationException::withMessages(['make_default' => 'A disabled provider cannot be selected as the default.']);
            }

            if ($makeDefault) {
                PayoutProviderConfiguration::query()->where('id', '!=', $record->id)->update([
                    'is_default' => false,
                    'updated_at' => now(),
                ]);
                $record->is_default = true;
            } elseif (array_key_exists('enabled', $data) && ! $enabled && $record->is_default) {
                // Disabling the current default closes new dispatch. Existing
                // payouts still reconcile through get(identifier, false).
                $record->is_default = false;
            }

            $record->enabled = $enabled;
            $record->changed_by = $request->user()->getKey();
            $record->change_reason = trim($data['reason']);
            $record->save();

            $activity->log(
                'payments.payout_provider_configuration_updated',
                $request->user(),
                'Payout provider activation or default routing configuration changed.',
                [
                    'provider' => $identifier,
                    'enabled' => (bool) $record->enabled,
                    'is_default' => (bool) $record->is_default,
                    'reason' => $record->change_reason,
                ],
                $request,
            );

            return $record->fresh();
        }, 3);

        return response()->json([
            'success' => true,
            'message' => 'Payout provider configuration updated.',
            'data' => [
                'identifier' => $record->identifier,
                'enabled' => (bool) $record->enabled,
                'is_default' => (bool) $record->is_default,
                'countries' => $record->countries ?? [],
                'currencies' => $record->currencies ?? [],
                'operators' => $record->operators ?? [],
                'effective' => (bool) $record->enabled && (bool) $record->is_default && (bool) config('services.fiat_payouts.enabled', false),
            ],
        ]);
    }
}
