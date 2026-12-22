<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\Activity\ActivityLogger;
use App\Services\Settings\RuntimeSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RuntimeSettingsController extends Controller
{
    public function index(RuntimeSettings $settings): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [
                'settings' => $settings->currentValues(),
                'deployment_controls' => [
                    'bitcoin_rpc_enabled' => (bool) config('bitcoin.enabled', false),
                    'bitcoin_network' => config('bitcoin.network'),
                    'bitcoin_payouts_enabled' => (bool) config('bitcoin.payouts.enabled', false),
                    'bitcoin_payout_broadcast_enabled' => (bool) config('bitcoin.payouts.broadcast_enabled', false),
                    'bitcoin_payout_execution_hold' => (bool) config('bitcoin.payouts.execution_hold', true),
                    'lightning_enabled' => (bool) config('bitcoin.lightning.enabled', false),
                    'lightning_network' => config('bitcoin.lightning.network'),
                    'lightning_profiles' => collect((array) config('bitcoin.lightning_profiles', []))
                        ->only(['mainnet', 'testnet4'])
                        ->map(fn (array $profile, string $network): array => [
                            'enabled' => (bool) ($profile['enabled'] ?? false),
                            'network' => (string) ($profile['network'] ?? $network),
                            'rest_host' => (string) ($profile['rest_host'] ?? '127.0.0.1'),
                            'rest_port' => (int) ($profile['rest_port'] ?? 0),
                        ])
                        ->all(),
                    'fiat_payouts_enabled' => (bool) config('services.fiat_payouts.enabled', false),
                    'campay_enabled' => (bool) config('services.campay.enabled', false),
                    'active_payout_corridor' => [
                        'country_code' => 'CM',
                        'currency_code' => 'XAF',
                        'payout_rail' => 'mobile_money',
                        'provider' => 'campay',
                    ],
                    'editable_via_api' => false,
                    'management' => 'deployment environment and secret manager',
                ],
            ],
        ]);
    }

    public function update(Request $request, RuntimeSettings $settings, ActivityLogger $activity): JsonResponse
    {
        $data = $request->validate([
            'settings' => ['required', 'array', 'min:1'],
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
        ]);

        $definitions = RuntimeSettings::definitions();
        $values = [];
        $errors = [];
        foreach ($data['settings'] as $key => $value) {
            if (! is_string($key) || ! isset($definitions[$key])) {
                $errors['settings'] = 'One or more settings are not on the approved runtime allowlist.';
                continue;
            }
            $definition = $definitions[$key];
            if (! is_int($value) && !(is_string($value) && preg_match('/^-?\d+$/', $value))) {
                $errors['settings.'.$key] = 'The setting must be an integer.';
                continue;
            }
            $integer = (int) $value;
            if ($integer < $definition['min'] || $integer > $definition['max']) {
                $errors['settings.'.$key] = "The setting must be between {$definition['min']} and {$definition['max']}.";
                continue;
            }
            $values[$key] = $integer;
        }

        if ($errors !== []) {
            return response()->json([
                'success' => false,
                'error' => ['code' => 'invalid_runtime_settings', 'message' => 'One or more settings failed validation.', 'details' => $errors],
            ], 422);
        }

        $updated = DB::transaction(function () use ($settings, $values, $data, $request, $activity): array {
            $changes = $settings->update($values, trim($data['reason']), (string) $request->user()->getKey());
            $activity->log(
                'system.runtime_settings_updated',
                $request->user(),
                'Updated approved runtime business settings.',
                [
                    'before' => $changes['before'],
                    'after' => $changes['after'],
                    'reason' => trim($data['reason']),
                ],
                $request,
            );

            return $changes;
        }, 3);

        // Apply only after both the setting writes and audit record commit.
        $settings->apply();

        return response()->json([
            'success' => true,
            'message' => 'Runtime settings updated. New requests will use the updated values.',
            'data' => ['settings' => $settings->currentValues()],
        ]);
    }
}
