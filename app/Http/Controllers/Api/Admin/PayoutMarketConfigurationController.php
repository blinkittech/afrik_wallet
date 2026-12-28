<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Middleware\Contracts\Providers\PayoutProviderEnvironmentSchema;
use App\Middleware\Contracts\Providers\PayoutProviderEnvironmentTester;
use App\Middleware\Providers\Registry\PayoutProviderRegistry;
use App\Models\PayoutCurrencyRate;
use App\Models\PayoutMarket;
use App\Models\PayoutMarketCurrency;
use App\Models\PayoutProviderEnvironment;
use App\Models\PayoutProviderConfiguration;
use App\Services\Activity\ActivityLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class PayoutMarketConfigurationController extends Controller
{
    public function index(): JsonResponse
    {
        $markets = PayoutMarket::query()->with(['currencies.rates' => fn ($q) => $q->where('enabled', true)->where('effective_at', '<=', now())->orderByDesc('effective_at')])->orderBy('country_code')->get();
        return response()->json(['success' => true, 'data' => $markets->map(fn ($market) => [
            'country_code' => $market->country_code, 'country_name' => $market->country_name,
            'enabled' => $market->enabled, 'default_adapter' => $market->default_adapter,
            'currencies' => $market->currencies->map(fn ($currency) => [
                'id' => $currency->id,
                'currency_code' => $currency->currency_code, 'currency_name' => $currency->currency_name,
                'minor_unit_exponent' => $currency->minor_unit_exponent, 'enabled' => $currency->enabled,
                'adapter_identifier' => $currency->adapter_identifier, 'routing_priority' => (int) $currency->routing_priority, 'payout_rail' => $currency->payout_rail,
                'recipient_schema' => $currency->recipient_schema,
                'active_rate' => ($rate = $currency->rates->first()) ? [
                    'id' => $rate->id,
                    'rate_milli' => $rate->rate_milli, 'usd_exchange_rate' => number_format($rate->rate_milli / 1000, 3, '.', ''),
                    'transaction_charge_bps' => $rate->transaction_charge_bps,
                    'transaction_charge_percent' => number_format($rate->transaction_charge_bps / 100, 2, '.', ''),
                    'fixed_charge_minor' => $rate->fixed_charge_minor, 'effective_at' => $rate->effective_at?->toIso8601String(),
                ] : null,
            ])->values(),
        ])->values()]);
    }

    public function saveMarket(Request $request, PayoutProviderRegistry $providers, ActivityLogger $activity): JsonResponse
    {
        $data = $request->validate([
            'country_code' => ['required','string','size:2','regex:/^[A-Za-z]{2}$/'],
            'country_name' => ['required','string','max:120'], 'enabled' => ['required','boolean'],
            'default_adapter' => ['nullable','string','max:64','regex:/^[a-z0-9_-]+$/'],
            'reason' => ['required','string','min:10','max:2000'],
        ]);
        $country = strtoupper($data['country_code']);
        $defaultAdapter = $data['default_adapter'] ?? null;
        if ($defaultAdapter !== null) {
            try { $adapter = $providers->get($defaultAdapter, false); }
            catch (\Throwable) { throw ValidationException::withMessages(['default_adapter' => 'The selected adapter is not registered.']); }
            if (! in_array($country, array_map('strtoupper', $adapter->countries()), true)) {
                throw ValidationException::withMessages(['default_adapter' => 'The selected adapter does not support this country.']);
            }
        }
        $market = PayoutMarket::query()->firstOrNew(['country_code' => $country]);
        $before = $market->exists ? $market->only(['country_name', 'enabled', 'default_adapter']) : null;
        $market->fill([
            'country_name' => $data['country_name'], 'enabled' => $data['enabled'],
            'default_adapter' => $defaultAdapter, 'changed_by' => $request->user()->getKey(), 'change_reason' => trim($data['reason']),
        ])->save();
        $activity->log('payments.payout_market_updated', $request->user(), 'A payout country market was created or updated.', [
            'country_code' => $country, 'before' => $before,
            'after' => $market->only(['country_name', 'enabled', 'default_adapter']), 'reason' => trim($data['reason']),
        ], $request);
        return response()->json(['success' => true, 'data' => ['country_code' => $market->country_code, 'country_name' => $market->country_name, 'enabled' => $market->enabled, 'default_adapter' => $market->default_adapter]]);
    }

    public function saveCurrency(Request $request, PayoutProviderRegistry $providers, ActivityLogger $activity): JsonResponse
    {
        $data = $request->validate([
            'country_code' => ['required','string','size:2'], 'currency_code' => ['required','string','size:3','regex:/^[A-Za-z]{3}$/'],
            'currency_name' => ['required','string','max:120'], 'minor_unit_exponent' => ['required','integer','between:0,3'],
            'enabled' => ['required','boolean'], 'adapter_identifier' => ['required','string','max:64','regex:/^[a-z0-9_-]+$/'],
            'payout_rail' => ['required','string','max:40','regex:/^[a-z0-9_-]+$/'], 'routing_priority' => ['sometimes','integer','min:0','max:1000000'], 'recipient_schema' => ['nullable','array'],
            'minimum_payout_minor' => ['nullable','integer','min:0'], 'maximum_payout_minor' => ['nullable','integer','min:1'],
            'reason' => ['required','string','min:10','max:2000'],
        ]);
        $market = PayoutMarket::query()->where('country_code', strtoupper($data['country_code']))->firstOrFail();
        try { $adapter = $providers->get(strtolower($data['adapter_identifier']), false); }
        catch (\Throwable) { throw ValidationException::withMessages(['adapter_identifier' => 'The selected adapter is not registered.']); }
        $countryCode = strtoupper($data['country_code']);
        $currencyCode = strtoupper($data['currency_code']);
        if (! in_array($countryCode, array_map('strtoupper', $adapter->countries()), true)
            || ! in_array($currencyCode, array_map('strtoupper', $adapter->currencies()), true)) {
            throw ValidationException::withMessages(['adapter_identifier' => 'The adapter does not support the selected country and currency.']);
        }
        if (! $adapter instanceof \App\Middleware\Contracts\Providers\PayoutRailCapabilities
            || ! in_array(strtolower($data['payout_rail']), array_map('strtolower', $adapter->rails()), true)) {
            throw ValidationException::withMessages(['payout_rail' => 'The adapter does not implement the selected payout rail.']);
        }
        $recipientSchema = $data['recipient_schema'] ?? [];
        $operators = array_values(array_unique(array_map('strtoupper', (array) ($recipientSchema['operators'] ?? []))));
        $supportedOperators = array_map('strtoupper', $adapter->operators());
        if ($operators !== [] && array_diff($operators, $supportedOperators) !== []) {
            throw ValidationException::withMessages(['recipient_schema.operators' => 'The configured operators must be supported by the selected adapter.']);
        }
        if (($data['maximum_payout_minor'] ?? null) !== null && ($data['minimum_payout_minor'] ?? null) !== null && $data['maximum_payout_minor'] < $data['minimum_payout_minor']) {
            throw ValidationException::withMessages(['maximum_payout_minor' => 'Maximum payout must be greater than or equal to the minimum.']);
        }
        $currency = PayoutMarketCurrency::query()->firstOrNew([
            'payout_market_id' => $market->id, 'currency_code' => strtoupper($data['currency_code']),
            'adapter_identifier' => $data['adapter_identifier'], 'payout_rail' => $data['payout_rail'],
        ]);
        $before = $currency->exists ? $currency->only(['currency_name', 'minor_unit_exponent', 'enabled', 'adapter_identifier', 'payout_rail', 'routing_priority', 'recipient_schema', 'minimum_payout_minor', 'maximum_payout_minor']) : null;
        $currency->fill([
            'currency_name' => $data['currency_name'], 'minor_unit_exponent' => $data['minor_unit_exponent'],
            'enabled' => $data['enabled'], 'routing_priority' => $data['routing_priority'] ?? ($currency->routing_priority ?? 100), 'recipient_schema' => $recipientSchema,
            'minimum_payout_minor' => $data['minimum_payout_minor'] ?? null, 'maximum_payout_minor' => $data['maximum_payout_minor'] ?? null,
        ])->save();
        $activity->log('payments.payout_market_currency_updated', $request->user(), 'A payout market currency and rail configuration was created or updated.', [
            'country_code' => $market->country_code, 'currency_id' => $currency->id, 'before' => $before,
            'after' => $currency->only(['currency_name', 'minor_unit_exponent', 'enabled', 'adapter_identifier', 'payout_rail', 'routing_priority', 'recipient_schema', 'minimum_payout_minor', 'maximum_payout_minor']),
            'reason' => trim($data['reason']),
        ], $request);
        return response()->json(['success' => true, 'data' => ['id' => $currency->id, 'country_code' => $market->country_code, 'currency_code' => $currency->currency_code, 'adapter_identifier' => $currency->adapter_identifier, 'routing_priority' => (int) $currency->routing_priority, 'payout_rail' => $currency->payout_rail, 'enabled' => $currency->enabled]]);
    }

    /** Disable a country without deleting historical payout or audit references. */
    public function disableMarket(Request $request, string $country, ActivityLogger $activity): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:2000']]);
        $market = PayoutMarket::query()->where('country_code', strtoupper($country))->firstOrFail();
        $before = (bool) $market->enabled;
        $market->forceFill([
            'enabled' => false,
            'changed_by' => $request->user()->getKey(),
            'change_reason' => trim($data['reason']),
        ])->save();
        $activity->log('payments.payout_market_disabled', $request->user(), 'A payout country market was disabled.', [
            'country_code' => $market->country_code, 'before_enabled' => $before, 'after_enabled' => false, 'reason' => trim($data['reason']),
        ], $request);

        return response()->json(['success' => true, 'data' => ['country_code' => $market->country_code, 'enabled' => false]]);
    }

    /** Disable a currency/rail configuration without deleting historical references. */
    public function disableCurrency(Request $request, string $country, int $currency, ActivityLogger $activity): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:2000']]);
        $market = PayoutMarket::query()->where('country_code', strtoupper($country))->firstOrFail();
        $record = PayoutMarketCurrency::query()->where('payout_market_id', $market->id)->findOrFail($currency);
        $record->forceFill(['enabled' => false])->save();
        $activity->log(
            'payments.payout_market_currency_disabled',
            $request->user(),
            'A payout market currency and rail configuration was disabled.',
            ['country_code' => $market->country_code, 'currency_code' => $record->currency_code, 'adapter_identifier' => $record->adapter_identifier, 'payout_rail' => $record->payout_rail, 'reason' => trim($data['reason'])],
            $request,
        );

        return response()->json(['success' => true, 'data' => [
            'country_code' => $market->country_code,
            'currency_code' => $record->currency_code,
            'adapter_identifier' => $record->adapter_identifier,
            'payout_rail' => $record->payout_rail,
            'enabled' => false,
        ]]);
    }

    public function saveRate(Request $request, ActivityLogger $activity): JsonResponse
    {
        $data = $request->validate([
            'market_currency_id' => ['required','integer','exists:payout_market_currencies,id'],
            'usd_exchange_rate' => ['required','numeric','gt:0','lte:1000000000'],
            'transaction_charge_percent' => ['required','numeric','min:0','max:100'],
            'fixed_charge_minor' => ['sometimes','integer','min:0'], 'enabled' => ['required','boolean'],
            'effective_at' => ['sometimes','date'], 'reason' => ['required','string','min:10','max:2000'],
        ]);
        $row = DB::transaction(function () use ($data, $request) {
            $currency = PayoutMarketCurrency::query()->findOrFail($data['market_currency_id']);
            PayoutCurrencyRate::query()->where('payout_market_currency_id', $currency->id)->where('enabled', true)->update(['enabled' => false]);
            return PayoutCurrencyRate::query()->create([
                'payout_market_currency_id' => $currency->id,
                'rate_milli' => (int) round(((float) $data['usd_exchange_rate']) * 1000),
                'transaction_charge_bps' => (int) round(((float) $data['transaction_charge_percent']) * 100),
                'fixed_charge_minor' => $data['fixed_charge_minor'] ?? 0, 'enabled' => $data['enabled'],
                'effective_at' => $data['effective_at'] ?? now(), 'changed_by' => $request->user()->getKey(), 'change_reason' => $data['reason'],
            ]);
        });
        $activity->log('payments.payout_market_rate_updated', $request->user(), 'A payout currency exchange rate and pricing configuration was updated.', ['rate_id' => $row->id, 'market_currency_id' => $row->payout_market_currency_id, 'rate_milli' => $row->rate_milli, 'transaction_charge_bps' => $row->transaction_charge_bps, 'fixed_charge_minor' => $row->fixed_charge_minor, 'enabled' => $row->enabled, 'reason' => trim($data['reason'])], $request);
        return response()->json(['success' => true, 'data' => ['id' => $row->id, 'rate_milli' => $row->rate_milli, 'transaction_charge_bps' => $row->transaction_charge_bps]]);
    }

    public function saveEnvironment(
        Request $request,
        string $providerIdentifier,
        PayoutProviderRegistry $providers,
        ActivityLogger $activity,
    ): JsonResponse {
        $provider = strtolower(trim($providerIdentifier));
        try {
            $adapter = $providers->get($provider, false);
        } catch (Throwable) {
            return response()->json(['success' => false, 'error' => [
                'code' => 'provider_adapter_not_registered',
                'message' => 'No Middleware adapter is registered for this provider.',
            ]], 404);
        }
        if (! $adapter instanceof PayoutProviderEnvironmentSchema) {
            return response()->json(['success' => false, 'error' => [
                'code' => 'provider_environment_schema_unsupported',
                'message' => 'This adapter does not expose an administrator environment configuration schema.',
            ]], 422);
        }

        $data = $request->validate([
            'environment' => ['required', 'in:sandbox,production'],
            'enabled' => ['required', 'boolean'],
            'active' => ['sometimes', 'boolean'],
            'base_url' => ['sometimes', 'nullable', 'url', 'max:500'],
            'settings' => ['sometimes', 'array'],
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
        ]);
        if (isset($data['base_url']) && $data['base_url'] !== null
            && ! str_starts_with(strtolower($data['base_url']), 'https://')) {
            throw ValidationException::withMessages(['base_url' => 'Provider endpoints must use HTTPS.']);
        }
        if (($data['active'] ?? false) && ! $data['enabled']) {
            throw ValidationException::withMessages(['active' => 'An active environment must also be enabled.']);
        }

        $schema = $adapter->environmentSchema();
        $fieldSchema = is_array($schema['settings'] ?? null) ? $schema['settings'] : [];
        $incomingSettings = is_array($data['settings'] ?? null) ? $data['settings'] : [];
        $unknown = array_diff(array_keys($incomingSettings), array_keys($fieldSchema));
        if ($unknown !== []) {
            throw ValidationException::withMessages([
                'settings' => ['Unsupported adapter settings: '.implode(', ', $unknown).'.'],
            ]);
        }

        foreach ($incomingSettings as $field => $value) {
            $definition = $fieldSchema[$field];
            if ($value === null) continue; // Null explicitly removes a stored setting.
            $type = (string) ($definition['type'] ?? 'string');
            $rules = ['required'];
            if ($type === 'enum') {
                $options = array_values(array_map('strval', (array) ($definition['options'] ?? [])));
                if ($options === []) {
                    throw new \LogicException("Adapter [{$provider}] has an enum setting without options.");
                }
                $rules[] = 'string';
                $rules[] = 'in:'.implode(',', $options);
            } elseif ($type === 'url') {
                $rules[] = 'string';
                $rules[] = 'url';
            } elseif ($type === 'integer') {
                $rules[] = 'integer';
                if (isset($definition['min'])) $rules[] = 'min:'.$definition['min'];
                if (isset($definition['max'])) $rules[] = 'max:'.$definition['max'];
            } elseif ($type === 'boolean') {
                $rules[] = 'boolean';
            } else {
                $rules[] = 'string';
                $rules[] = 'min:1';
                $rules[] = 'max:'.min(4096, max(1, (int) ($definition['max_length'] ?? 4096)));
            }
            $request->validate(['settings.'.$field => $rules]);
        }

        $record = PayoutProviderEnvironment::query()->firstOrNew([
            'provider_identifier' => $provider,
            'environment' => $data['environment'],
        ]);
        $mergedSettings = is_array($record->settings) ? $record->settings : [];
        foreach ($incomingSettings as $field => $value) {
            if ($value === null || $value === '') unset($mergedSettings[$field]);
            else $mergedSettings[$field] = $value;
        }

        $nextActive = (bool) ($data['active'] ?? $record->active);
        if (! $data['enabled']) $nextActive = false;
        if ($nextActive) {
            $this->assertEnvironmentCanBeActivated($schema, $fieldSchema, $mergedSettings, $data['base_url'] ?? $record->base_url, $data['environment']);
        }
        $nextBaseUrl = array_key_exists('base_url', $data) ? $data['base_url'] : $record->base_url;
        $currentSettings = is_array($record->settings) ? $record->settings : [];
        $configurationChanged = ! $record->exists
            || $record->base_url !== $nextBaseUrl
            || $currentSettings !== $mergedSettings;
        $lastTestedAt = $configurationChanged ? null : $record->last_tested_at;
        $lastTestPassed = $configurationChanged ? false : (bool) $record->last_test_passed;
        $testedSettingsHash = $configurationChanged ? null : $record->tested_settings_hash;
        $currentSettingsHash = $provider === 'campay' && strtolower((string) $data['environment']) === 'production'
            ? (function () use ($record, $nextBaseUrl, $mergedSettings): string {
                $candidate = clone $record;
                $candidate->base_url = $nextBaseUrl;
                $candidate->settings = $mergedSettings;
                $candidate->environment = 'production';
                return \App\Middleware\Providers\Adapters\CamPay\CamPayEnvironmentConfiguration::fingerprint($candidate);
            })()
            : hash('sha256', json_encode([
                'base_url' => $nextBaseUrl,
                'settings' => $mergedSettings,
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $testStillValid = $lastTestPassed && is_string($testedSettingsHash)
            && hash_equals($testedSettingsHash, $currentSettingsHash);
        $mustDisableProvider = ($record->active && ! $nextActive) || ($nextActive && ! $testStillValid);
        $providerDisabled = false;

        $before = [
            'enabled' => (bool) $record->enabled,
            'active' => (bool) $record->active,
            'base_url' => $record->base_url,
            'configured_settings' => array_fill_keys(array_keys(is_array($record->settings) ? $record->settings : []), true),
        ];

        DB::transaction(function () use ($provider, $record, $data, $mergedSettings, $request, $nextActive, $lastTestedAt, $lastTestPassed, $testedSettingsHash, $mustDisableProvider, &$providerDisabled): void {
            if ($nextActive) {
                PayoutProviderEnvironment::query()
                    ->where('provider_identifier', $provider)
                    ->where('id', '<>', $record->id ?? 0)
                    ->update(['active' => false]);
            }
            $record->fill([
                'enabled' => (bool) $data['enabled'],
                'active' => $nextActive,
                'base_url' => array_key_exists('base_url', $data) ? $data['base_url'] : $record->base_url,
                'settings' => $mergedSettings === [] ? null : $mergedSettings,
                'last_tested_at' => $lastTestedAt,
                'last_test_passed' => $lastTestPassed,
                'tested_settings_hash' => $testedSettingsHash,
                'changed_by' => $request->user()->getKey(),
                'change_reason' => trim($data['reason']),
            ]);
            $record->save();

            if ($mustDisableProvider) {
                $providerConfiguration = PayoutProviderConfiguration::query()
                    ->where('identifier', $provider)
                    ->lockForUpdate()
                    ->first();
                if ($providerConfiguration && $providerConfiguration->enabled) {
                    $providerConfiguration->forceFill([
                        'enabled' => false,
                        'is_default' => false,
                        'changed_by' => $request->user()->getKey(),
                        'change_reason' => 'Automatically disabled because its active environment changed or has not passed verification.',
                    ])->save();
                    $providerDisabled = true;
                }
            }
        }, 3);
        $record->refresh();

        $after = [
            'enabled' => (bool) $record->enabled,
            'active' => (bool) $record->active,
            'base_url' => $record->base_url,
            'configured_settings' => array_fill_keys(array_keys(is_array($record->settings) ? $record->settings : []), true),
        ];
        $activity->log(
            'payments.payout_provider_environment_updated',
            $request->user(),
            'A payout provider environment configuration was updated.',
            [
                'provider' => $provider,
                'environment' => $record->environment,
                'before' => $before,
                'after' => $after,
                'settings_updated' => array_keys($incomingSettings),
                'reason' => trim($data['reason']),
                'provider_disabled' => $providerDisabled,
            ],
            $request,
        );

        return response()->json([
            'success' => true,
            'message' => $providerDisabled
                ? 'Environment configuration saved. The provider was automatically disabled until the updated active environment passes verification.'
                : 'Environment configuration saved. Secret values are write-only.',
            'data' => [
                'provider' => $provider,
                'environment' => $record->environment,
                'enabled' => (bool) $record->enabled,
                'active' => (bool) $record->active,
                'base_url' => $record->base_url,
                'configured_settings' => $after['configured_settings'],
                'last_tested_at' => $record->last_tested_at?->toISOString(),
                'last_test_passed' => (bool) $record->last_test_passed,
                'provider_disabled' => $providerDisabled,
            ],
        ]);
    }

    /** Verify a configured environment without submitting a payout. */
    public function testEnvironment(
        Request $request,
        string $providerIdentifier,
        PayoutProviderRegistry $providers,
        ActivityLogger $activity,
    ): JsonResponse {
        $data = $request->validate([
            'environment' => ['required', 'in:sandbox,production'],
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
        ]);
        $provider = strtolower(trim($providerIdentifier));
        try {
            $adapter = $providers->get($provider, false);
        } catch (Throwable) {
            return response()->json(['success' => false, 'error' => [
                'code' => 'provider_adapter_not_registered',
                'message' => 'No Middleware adapter is registered for this provider.',
            ]], 404);
        }
        if (! $adapter instanceof PayoutProviderEnvironmentTester) {
            return response()->json(['success' => false, 'error' => [
                'code' => 'provider_environment_test_unsupported',
                'message' => 'This adapter does not implement a safe environment connectivity test.',
            ]], 422);
        }
        $environmentRecord = PayoutProviderEnvironment::query()
            ->where('provider_identifier', $provider)
            ->where('environment', $data['environment'])
            ->where('enabled', true)
            ->first();
        if (! $environmentRecord) {
            return response()->json(['success' => false, 'error' => [
                'code' => 'provider_environment_not_configured',
                'message' => 'Save and enable this environment before testing its connection.',
            ]], 409);
        }

        try {
            $result = $adapter->testEnvironment($data['environment']);
        } catch (Throwable $exception) {
            // Record diagnostic metadata only. Never log exception messages, request
            // headers, response bodies, URLs with query strings, or provider secrets.
            $failureCategory = match (true) {
                $exception instanceof \App\Middleware\Providers\Adapters\CamPay\CamPayVerificationException => 'http_error',
                $exception instanceof \Illuminate\Http\Client\RequestException => 'http_error',
                $exception instanceof \Illuminate\Http\Client\ConnectionException => 'connection_error',
                str_contains(strtolower($exception->getMessage()), 'https') => 'invalid_endpoint',
                str_contains(strtolower($exception->getMessage()), 'requires') => 'credentials_missing',
                default => 'provider_test_error',
            };
            Log::warning('Payout provider environment verification failed.', [
                'provider' => $provider,
                'environment' => $data['environment'],
                'failure_category' => $failureCategory,
                'exception_class' => get_class($exception),
                'http_status' => $exception instanceof \App\Middleware\Providers\Adapters\CamPay\CamPayVerificationException
                    ? $exception->httpStatus
                    : ($exception instanceof \Illuminate\Http\Client\RequestException ? $exception->response->status() : null),
                'failure_stage' => $exception instanceof \App\Middleware\Providers\Adapters\CamPay\CamPayVerificationException
                    ? $exception->stage
                    : null,
            ]);
            $environmentRecord->forceFill(['last_tested_at' => now(), 'last_test_passed' => false, 'tested_settings_hash' => null])->save();
            if ($environmentRecord->active) {
                PayoutProviderConfiguration::query()
                    ->where('identifier', $provider)
                    ->where('enabled', true)
                    ->update([
                        'enabled' => false,
                        'is_default' => false,
                        'changed_by' => $request->user()->getKey(),
                        'change_reason' => 'Automatically disabled after the active provider environment failed verification.',
                    ]);
            }
            $activity->log(
                'payments.payout_provider_environment_test_failed',
                $request->user(),
                'A payout provider environment verification failed.',
                ['provider' => $provider, 'environment' => $data['environment'], 'reason' => trim($data['reason'])],
                $request,
            );
            return response()->json(['success' => false, 'error' => [
                'code' => 'provider_environment_verification_failed',
                'message' => 'Provider verification failed. Check the endpoint and credentials, then retry.',
            ]], 422);
        }

        $safeResult = [];
        foreach ($result as $key => $value) {
            if (preg_match('/secret|token|password|api[_-]?key|credential|private[_-]?key|raw/i', (string) $key)) continue;
            if (is_scalar($value) || $value === null) $safeResult[$key] = $value;
        }
        $testedSettingsHash = $provider === 'campay'
            ? \App\Middleware\Providers\Adapters\CamPay\CamPayEnvironmentConfiguration::fingerprint($environmentRecord)
            : hash('sha256', json_encode([
                'base_url' => $environmentRecord->base_url,
                'settings' => is_array($environmentRecord->settings) ? $environmentRecord->settings : [],
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $environmentRecord->forceFill([
            'last_tested_at' => now(),
            'last_test_passed' => true,
            'tested_settings_hash' => $testedSettingsHash,
        ])->save();
        $activity->log(
            'payments.payout_provider_environment_test_passed',
            $request->user(),
            'A payout provider environment verification passed.',
            ['provider' => $provider, 'environment' => $data['environment'], 'result' => $safeResult, 'reason' => trim($data['reason'])],
            $request,
        );
        return response()->json(['success' => true, 'data' => [
            'provider' => $provider,
            'environment' => $data['environment'],
            'verified' => true,
            'tested_at' => $environmentRecord->last_tested_at?->toISOString(),
            'result' => $safeResult,
        ]]);
    }

    private function assertEnvironmentCanBeActivated(
        array $schema,
        array $fieldSchema,
        array $settings,
        ?string $baseUrl,
        string $environment,
    ): void {
        if (($schema['base_url']['required_when_active'] ?? false) && trim((string) $baseUrl) === '') {
            throw ValidationException::withMessages(['base_url' => 'A provider base URL is required before activation.']);
        }
        foreach ($fieldSchema as $field => $definition) {
            if (($definition['required_when_active'] ?? false) && trim((string) ($settings[$field] ?? '')) === '') {
                throw ValidationException::withMessages(['settings.'.$field => 'This setting is required before activation.']);
            }
        }
        foreach ((array) ($schema['required_all_when_active'] ?? []) as $field) {
            if (trim((string) ($settings[$field] ?? '')) === '') {
                throw ValidationException::withMessages(['settings.'.$field => 'This setting is required before activation.']);
            }
        }
        $requiredAnyGroups = array_values((array) ($schema['required_any'] ?? []));
        if ($requiredAnyGroups !== []) {
            $hasCompleteOption = false;
            foreach ($requiredAnyGroups as $group) {
                $fields = array_values((array) $group);
                if ($fields === []) {
                    continue;
                }

                $groupSatisfied = true;
                foreach ($fields as $field) {
                    if (trim((string) ($settings[$field] ?? '')) === '') {
                        $groupSatisfied = false;
                        break;
                    }
                }

                if ($groupSatisfied) {
                    $hasCompleteOption = true;
                    break;
                }
            }

            if (! $hasCompleteOption) {
                throw ValidationException::withMessages(['settings' => 'Configure at least one complete authentication option required by this adapter.']);
            }
        }
        foreach ((array) ($schema['required_by_environment'][$environment] ?? []) as $field) {
            if (trim((string) ($settings[$field] ?? '')) === '') {
                throw ValidationException::withMessages(['settings.'.$field => 'This setting is required for the selected environment.']);
            }
        }
        foreach ((array) ($schema['required_values'][$environment] ?? []) as $field => $expected) {
            if (($settings[$field] ?? null) !== $expected) {
                throw ValidationException::withMessages(['settings.'.$field => 'This setting must be '.$expected.' for the selected environment.']);
            }
        }
    }

}
