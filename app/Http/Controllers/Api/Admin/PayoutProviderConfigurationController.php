<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Middleware\Contracts\Providers\ConfigurablePayoutProvider;
use App\Middleware\Contracts\Providers\PayoutProviderEnvironmentSchema;
use App\Middleware\Contracts\Providers\PayoutProviderEnvironmentTester;
use App\Middleware\Providers\Registry\PayoutProviderRegistry;
use App\Middleware\Providers\Adapters\CamPay\CamPayEnvironmentConfiguration;
use App\Models\PayoutProviderConfiguration;
use App\Models\PayoutProviderEnvironment;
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
        $configurations = PayoutProviderConfiguration::query()->orderBy('identifier')->get()->keyBy('identifier');
        $identifiers = $configurations->keys()->merge($registered->keys())->unique()->values();

        $records = $identifiers->map(function (string $identifier) use ($registered, $configurations, $providers): array {
            $adapter = $registered->get($identifier);
            $record = $configurations->get($identifier);
            $configured = $record instanceof PayoutProviderConfiguration;
            if (! $configured) {
                $record = new PayoutProviderConfiguration([
                    'identifier' => $identifier,
                    'enabled' => false,
                    'is_default' => false,
                    'countries' => [],
                    'currencies' => [],
                    'operators' => [],
                    'settings' => [],
                ]);
            }

            $providerInstance = null;
            if ($adapter !== null) {
                try {
                    $providerInstance = $providers->get($identifier, false);
                } catch (Throwable) {
                    $providerInstance = null;
                }
            }

            return [
                'identifier' => $identifier,
                'configured' => $configured,
                'registered' => $adapter !== null,
                'enabled' => $configured && (bool) $record->enabled,
                'is_default' => $configured && (bool) $record->is_default,
                'countries' => $record->countries ?? [],
                'currencies' => $record->currencies ?? [],
                'operators' => $record->operators ?? [],
                'supported_countries' => $adapter['supported_countries'] ?? [],
                'supported_currencies' => $adapter['supported_currencies'] ?? [],
                'supported_operators' => $adapter['supported_operators'] ?? [],
                'rails' => $adapter['rails'] ?? [],
                'credential_fields' => $this->credentialFieldsFor($providerInstance),
                'environment_managed' => $providerInstance instanceof PayoutProviderEnvironmentSchema,
                'environment_schema' => $providerInstance instanceof PayoutProviderEnvironmentSchema
                    ? $providerInstance->environmentSchema()
                    : ['settings' => []],
                'configured_credentials' => $this->configuredCredentialStatus($record, $providerInstance),
                'effective' => $configured && $adapter !== null && (bool) $record->enabled
                    && ($adapter['countries'] ?? []) !== []
                    && ($adapter['currencies'] ?? []) !== []
                    && ($adapter['rails'] ?? []) !== []
                    && (bool) config('services.fiat_payouts.enabled', false)
                    && $providers->isEnabled($identifier),
                'diagnostics' => $providerInstance instanceof \App\Middleware\Contracts\Providers\PayoutProviderDiagnostics
                    ? $this->safeDiagnostics($providerInstance->diagnostics())
                    : ['diagnostics_supported' => false],
                'environments' => $configured
                    ? PayoutProviderEnvironment::query()
                        ->where('provider_identifier', $identifier)
                        ->orderBy('environment')
                        ->get()
                        ->map(fn (PayoutProviderEnvironment $environment) => [
                            'environment' => $environment->environment,
                            'enabled' => (bool) $environment->enabled,
                            'active' => (bool) $environment->active,
                            'base_url' => $environment->base_url,
                            'configured_settings' => array_fill_keys(array_keys(is_array($environment->settings) ? $environment->settings : []), true),
                            'last_tested_at' => $environment->last_tested_at?->toISOString(),
                            'last_test_passed' => (bool) $environment->last_test_passed,
                            'changed_at' => $environment->updated_at?->toISOString(),
                            'changed_by' => $environment->changed_by,
                            'change_reason' => $environment->change_reason,
                        ])->values()
                    : [],
                'changed_at' => $record->updated_at?->toISOString(),
                'changed_by' => $record->changed_by,
                'change_reason' => $record->change_reason,
            ];
        })->values();

        return response()->json([
            'success' => true,
            'data' => $records,
            'global_execution_enabled' => (bool) config('services.fiat_payouts.enabled', false),
            'default_provider' => PayoutProviderRegistry::defaultIdentifier(),
        ]);
    }

    /** Add a code-registered adapter to the admin-managed payout catalogue. */
    public function store(Request $request, PayoutProviderRegistry $providers, ActivityLogger $activity): JsonResponse
    {
        $data = $request->validate([
            'identifier' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9_-]+$/'],
            'countries' => ['required', 'array', 'min:1', 'max:100'],
            'countries.*' => ['required', 'string', 'size:2', 'regex:/^[A-Za-z]{2}$/', 'distinct'],
            'currencies' => ['required', 'array', 'min:1', 'max:100'],
            'currencies.*' => ['required', 'string', 'size:3', 'regex:/^[A-Za-z]{3}$/', 'distinct'],
            'operators' => ['sometimes', 'array', 'max:100'],
            'operators.*' => ['required', 'string', 'min:2', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/', 'distinct'],
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
        ]);

        $identifier = strtolower(trim($data['identifier']));
        try {
            $provider = $providers->get($identifier, false);
        } catch (Throwable) {
            return response()->json(['success' => false, 'error' => [
                'code' => 'provider_adapter_not_registered',
                'message' => 'Only payout adapters registered in AFRIK Middleware can be added.',
            ]], 422);
        }

        if (PayoutProviderConfiguration::query()->where('identifier', $identifier)->exists()) {
            return response()->json(['success' => false, 'error' => [
                'code' => 'provider_configuration_exists',
                'message' => 'This payout adapter is already present in the AFRIK configuration catalogue.',
            ]], 409);
        }

        $capability = collect($providers->capabilities(false))->firstWhere('identifier', $identifier) ?? [];
        if ((array) ($capability['rails'] ?? []) === []) {
            return response()->json(['success' => false, 'error' => [
                'code' => 'provider_rails_not_declared',
                'message' => 'This adapter must declare at least one provider-neutral payout rail before it can be added.',
            ]], 422);
        }

        $supported = [
            'countries' => array_map('strtoupper', (array) ($capability['supported_countries'] ?? $provider->countries())),
            'currencies' => array_map('strtoupper', (array) ($capability['supported_currencies'] ?? $provider->currencies())),
            'operators' => array_map('strtoupper', (array) ($capability['supported_operators'] ?? $provider->operators())),
        ];
        foreach (['countries', 'currencies', 'operators'] as $field) {
            $values = array_values(array_unique(array_map('strtoupper', (array) ($data[$field] ?? []))));
            $unsupported = array_values(array_diff($values, $supported[$field]));
            if ($unsupported !== []) {
                throw ValidationException::withMessages([$field => ['The selected values exceed the capabilities implemented by this adapter: '.implode(', ', $unsupported).'.']]);
            }
            if ($field !== 'operators' && $values === []) {
                throw ValidationException::withMessages([$field => ['Select at least one supported value.']]);
            }
            $data[$field] = $values;
        }

        $record = DB::transaction(function () use ($identifier, $data, $request, $activity): PayoutProviderConfiguration {
            $record = PayoutProviderConfiguration::query()->create([
                'identifier' => $identifier,
                'enabled' => false,
                'is_default' => false,
                'countries' => $data['countries'],
                'currencies' => $data['currencies'],
                'operators' => $data['operators'],
                'settings' => null,
                'changed_by' => $request->user()->getKey(),
                'change_reason' => trim($data['reason']),
            ]);
            $activity->log('payments.payout_provider_configuration_created', $request->user(), 'A registered payout adapter was added to the AFRIK provider catalogue in disabled state.', [
                'provider' => $identifier,
                'before' => null,
                'after' => [
                    'configured' => true,
                    'enabled' => false,
                    'is_default' => false,
                    'countries' => $record->countries,
                    'currencies' => $record->currencies,
                    'operators' => $record->operators,
                ],
                'reason' => trim($data['reason']),
            ], $request);
            return $record;
        }, 3);

        return response()->json([
            'success' => true,
            'message' => 'Payout adapter added in disabled state. Configure and test an environment before enabling it.',
            'data' => [
                'identifier' => $record->identifier,
                'configured' => true,
                'registered' => true,
                'enabled' => false,
                'is_default' => false,
                'countries' => $record->countries,
                'currencies' => $record->currencies,
                'operators' => $record->operators,
            ],
        ], 201);
    }

    /** Safe live diagnostics for a registered adapter. Secrets are never returned. */
    public function diagnostics(string $providerIdentifier, PayoutProviderRegistry $providers): JsonResponse
    {
        $identifier = strtolower(trim($providerIdentifier));
        try {
            $provider = $providers->get($identifier, false);
        } catch (Throwable) {
            return response()->json([
                'success' => false,
                'error' => ['code' => 'provider_adapter_not_registered', 'message' => 'No Middleware adapter is registered for this provider.'],
            ], 404);
        }

        $report = $provider instanceof \App\Middleware\Contracts\Providers\PayoutProviderDiagnostics
            ? $provider->diagnostics()
            : ['diagnostics_supported' => false];

        return response()->json([
            'success' => true,
            'data' => [
                'identifier' => $identifier,
                'registered' => true,
                'enabled' => $providers->isEnabled($identifier),
                'diagnostics' => $this->safeDiagnostics($report),
            ],
        ]);
    }

    /** Remove secret-like fields from any adapter supplied diagnostic payload. */
    private function safeDiagnostics(array $diagnostics): array
    {
        $safe = [];
        foreach ($diagnostics as $key => $value) {
            if (preg_match('/secret|token|password|api[_-]?key|credential|private[_-]?key/i', (string) $key)) {
                if (is_bool($value)) {
                    $safe[str_ends_with((string) $key, '_configured') ? $key : $key.'_configured'] = $value;
                }
                continue;
            }
            if (is_array($value)) {
                $safe[$key] = $this->safeDiagnostics($value);
            } elseif (is_scalar($value) || $value === null) {
                $safe[$key] = $value;
            }
        }
        return $safe;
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
            'credentials' => ['sometimes', 'required', 'array', 'min:1'],
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
        ]);


        $credentialFields = $provider instanceof ConfigurablePayoutProvider
            ? $provider->credentialFields()
            : [];
        if (array_key_exists('credentials', $data)) {
            $unknownCredentials = array_diff(array_keys($data['credentials']), array_keys($credentialFields));
            if ($unknownCredentials !== []) {
                throw ValidationException::withMessages([
                    'credentials' => ['Unsupported credential fields: '.implode(', ', $unknownCredentials).'.'],
                ]);
            }

            foreach (array_keys($credentialFields) as $field) {
                $request->validate([
                    'credentials.'.$field => ['sometimes', 'nullable', 'string', 'min:1', 'max:4096'],
                ]);
            }
        }

        $routingFields = ['countries', 'currencies', 'operators'];
        if (! array_intersect(array_keys($data), ['enabled', 'make_default', ...$routingFields, 'credentials'])) {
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

        $result = DB::transaction(function () use ($identifier, $data, $request, $activity, $routingFields, $provider): array {
            $lockedRows = PayoutProviderConfiguration::query()->orderBy('id')->lockForUpdate()->get();
            $record = $lockedRows->firstWhere('identifier', $identifier);
            if (! $record) {
                abort(404, 'Provider configuration was not found. Run the provider catalogue synchronization command first.');
            }

            $requestedEnabled = array_key_exists('enabled', $data) ? (bool) $data['enabled'] : (bool) $record->enabled;
            if ($requestedEnabled && ! $record->enabled && $provider instanceof PayoutProviderEnvironmentSchema
                && (array) $provider->environmentSchema() !== []) {
                if (! $provider instanceof PayoutProviderEnvironmentTester) {
                    throw ValidationException::withMessages(['enabled' => 'This adapter must implement the safe environment test contract before it can be enabled.']);
                }
                $activeEnvironment = PayoutProviderEnvironment::query()
                    ->where('provider_identifier', $identifier)
                    ->where('enabled', true)
                    ->where('active', true)
                    ->lockForUpdate()
                    ->first();
                if (! $activeEnvironment) {
                    throw ValidationException::withMessages(['enabled' => 'Configure and activate a provider environment before enabling this adapter.']);
                }
                // CamPay production credentials are deployment-managed through .env.
                // Its test and activation gate must fingerprint the exact same resolved settings.
                $currentSettingsHash = $identifier === 'campay'
                    && strtolower((string) $activeEnvironment->environment) === 'production'
                    ? CamPayEnvironmentConfiguration::fingerprint($activeEnvironment)
                    : hash('sha256', json_encode([
                        'base_url' => $activeEnvironment->base_url,
                        'settings' => is_array($activeEnvironment->settings) ? $activeEnvironment->settings : [],
                    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
                if (! $activeEnvironment->last_test_passed || ! is_string($activeEnvironment->tested_settings_hash)
                    || ! hash_equals($activeEnvironment->tested_settings_hash, $currentSettingsHash)) {
                    throw ValidationException::withMessages(['enabled' => 'Test the active environment successfully after its latest credential or URL change before enabling this adapter.']);
                }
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

            $credentialChanges = [];
            if (array_key_exists('credentials', $data)) {
                $settings = is_array($record->settings) ? $record->settings : [];
                $storedCredentials = is_array($settings['credentials'] ?? null)
                    ? $settings['credentials']
                    : [];

                foreach ($data['credentials'] as $field => $value) {
                    $credentialChanges[] = $field;
                    if ($value === null) {
                        unset($storedCredentials[$field]);
                    } else {
                        $storedCredentials[$field] = $value;
                    }
                }

                if ($storedCredentials === []) {
                    unset($settings['credentials']);
                } else {
                    $settings['credentials'] = $storedCredentials;
                }

                $record->settings = $settings === [] ? null : $settings;
            }

            $record->changed_by = $request->user()->getKey();
            $record->change_reason = trim($data['reason']);
            $record->save();

            $afterRows = PayoutProviderConfiguration::query()->orderBy('id')->get();
            $after = $snapshot($afterRows);
            $activity->log(
                'payments.payout_provider_configuration_updated',
                $request->user(),
                'Payout provider credentials, activation, or corridor-routing configuration changed.',
                [
                    'provider' => $identifier,
                    'before' => $before,
                    'after' => $after,
                    'credential_fields_updated' => $credentialChanges,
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
                'credential_fields' => $this->credentialFieldsFor($provider),
                'configured_credentials' => $this->configuredCredentialStatus($record, $provider),
                'effective' => $providers->isEnabled($identifier) && (bool) config('services.fiat_payouts.enabled', false),
                'audit' => ['before' => $result['before'], 'after' => $result['after']],
            ],
        ]);
    }


    /** @return array<string, string> */
    private function credentialFieldsFor(mixed $provider): array
    {
        return $provider instanceof ConfigurablePayoutProvider
            ? $provider->credentialFields()
            : [];
    }

    /**
     * Return only whether a credential exists, never its value.
     *
     * @return array<string, bool>
     */
    private function configuredCredentialStatus(PayoutProviderConfiguration $record, mixed $provider): array
    {
        if (! $provider instanceof ConfigurablePayoutProvider) {
            return [];
        }

        $settings = is_array($record->settings) ? $record->settings : [];
        $stored = is_array($settings['credentials'] ?? null) ? $settings['credentials'] : [];
        $status = [];

        foreach ($provider->credentialFields() as $field => $label) {
            $databaseValue = $stored[$field] ?? null;
            $environmentValue = config('services.'.$record->identifier.'.'.$field);
            $status[$field] = (is_string($databaseValue) && trim($databaseValue) !== '')
                || (is_string($environmentValue) && trim($environmentValue) !== '');
        }

        return $status;
    }
}
