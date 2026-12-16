<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Middleware\Contracts\Providers\PayoutProvider;
use App\Middleware\Contracts\Providers\PayoutRailCapabilities;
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
                    'supported_countries' => $adapter['supported_countries'] ?? [],
                    'supported_currencies' => $adapter['supported_currencies'] ?? [],
                    'supported_operators' => $adapter['supported_operators'] ?? [],
                    'rails' => $adapter['rails'] ?? [],
                    'effective' => $adapter !== null && (bool) $record->enabled
                        && ($adapter['countries'] ?? []) !== []
                        && ($adapter['currencies'] ?? []) !== []
                        && ($adapter['operators'] ?? []) !== []
                        && (bool) config('services.fiat_payouts.enabled', false)
                        && (bool) config('services.'.$record->identifier.'.enabled', false),
                    'changed_at' => $record->updated_at?->toISOString(),
                    'changed_by' => $record->changed_by,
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
            $provider = $providers->get($identifier, false);
        } catch (Throwable) {
            return response()->json([
                'success' => false,
                'error' => ['code' => 'provider_adapter_not_registered', 'message' => 'No Middleware adapter is registered for this provider.'],
            ], 404);
        }

        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'make_default' => ['sometimes', 'boolean'],
            'countries' => ['sometimes', 'required', 'array', 'min:1', 'max:100'],
            'countries.*' => ['required', 'string', 'size:2', 'regex:/^[A-Za-z]{2}$/', 'distinct'],
            'currencies' => ['sometimes', 'required', 'array', 'min:1', 'max:100'],
            'currencies.*' => ['required', 'string', 'size:3', 'regex:/^[A-Za-z]{3}$/', 'distinct'],
            'operators' => ['sometimes', 'required', 'array', 'min:1', 'max:100'],
            'operators.*' => ['required', 'string', 'min:2', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/', 'distinct'],
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
        ]);

        $routingFields = ['countries', 'currencies', 'operators'];
        if (! array_intersect(array_keys($data), ['enabled', 'make_default', ...$routingFields])) {
            throw ValidationException::withMessages(['enabled' => 'Specify an activation, default-routing or corridor-routing change.']);
        }

        $supported = [
            'countries' => $provider->countries(),
            'currencies' => $provider->currencies(),
            'operators' => $provider->operators(),
        ];
        foreach ($routingFields as $field) {
            if (! array_key_exists($field, $data)) {
                continue;
            }
            $normalized = array_values(array_unique(array_map('strtoupper', $data[$field])));
            $allowed = array_map('strtoupper', $supported[$field]);
            $unsupported = array_values(array_diff($normalized, $allowed));
            if ($unsupported !== []) {
                throw ValidationException::withMessages([
                    $field => ['Routing can only be narrowed to capabilities implemented by the registered provider adapter. Unsupported values: '.implode(', ', $unsupported).'.'],
                ]);
            }
            $data[$field] = $normalized;
        }

        $result = DB::transaction(function () use ($identifier, $data, $request, $activity, $routingFields): array {
            $lockedRows = PayoutProviderConfiguration::query()->orderBy('id')->lockForUpdate()->get();
            $record = $lockedRows->firstWhere('identifier', $identifier);
            if (! $record) {
                abort(404, 'Provider configuration was not found. Run the provider catalogue synchronization command first.');
            }

            $snapshot = static fn ($rows): array => $rows->mapWithKeys(fn (PayoutProviderConfiguration $row) => [
                $row->identifier => [
                    'enabled' => (bool) $row->enabled,
                    'is_default' => (bool) $row->is_default,
                    'countries' => $row->countries ?? [],
                    'currencies' => $row->currencies ?? [],
                    'operators' => $row->operators ?? [],
                ],
            ])->all();
            $before = $snapshot($lockedRows);

            $enabled = array_key_exists('enabled', $data) ? (bool) $data['enabled'] : (bool) $record->enabled;
            $makeDefault = array_key_exists('make_default', $data) && (bool) $data['make_default'];
            if ($makeDefault && ! $enabled) {
                throw ValidationException::withMessages(['make_default' => 'A disabled provider cannot be selected as the default.']);
            }

            if ($makeDefault) {
                foreach ($lockedRows as $other) {
                    if ($other->getKey() !== $record->getKey() && $other->is_default) {
                        $other->forceFill([
                            'is_default' => false,
                            'changed_by' => $request->user()->getKey(),
                            'change_reason' => trim($data['reason']),
                        ])->save();
                    }
                }
                $record->is_default = true;
            } elseif (array_key_exists('enabled', $data) && ! $enabled && $record->is_default) {
                // Existing payouts still reconcile through get(identifier, false).
                $record->is_default = false;
            }

            $record->enabled = $enabled;
            foreach ($routingFields as $field) {
                if (array_key_exists($field, $data)) {
                    $record->{$field} = $data[$field];
                }
            }
            $record->changed_by = $request->user()->getKey();
            $record->change_reason = trim($data['reason']);
            $record->save();

            $afterRows = PayoutProviderConfiguration::query()->orderBy('id')->get();
            $after = $snapshot($afterRows);
            $activity->log(
                'payments.payout_provider_configuration_updated',
                $request->user(),
                'Payout provider activation or corridor-routing configuration changed.',
                [
                    'provider' => $identifier,
                    'before' => $before,
                    'after' => $after,
                    'reason' => trim($data['reason']),
                ],
                $request,
            );

            return ['record' => $record->fresh(), 'before' => $before, 'after' => $after];
        }, 3);

        $record = $result['record'];
        $capability = collect($providers->capabilities(false))->firstWhere('identifier', $identifier) ?? [];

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
                'supported_countries' => $capability['supported_countries'] ?? [],
                'supported_currencies' => $capability['supported_currencies'] ?? [],
                'supported_operators' => $capability['supported_operators'] ?? [],
                'rails' => $capability['rails'] ?? [],
                'effective' => $providers->isEnabled($identifier) && (bool) config('services.fiat_payouts.enabled', false),
                'audit' => ['before' => $result['before'], 'after' => $result['after']],
            ],
        ]);
    }
}
