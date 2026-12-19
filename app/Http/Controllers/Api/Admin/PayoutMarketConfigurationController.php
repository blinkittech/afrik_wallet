<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\PayoutCurrencyRate;
use App\Models\PayoutMarket;
use App\Models\PayoutMarketCurrency;
use App\Models\PayoutProviderEnvironment;
use App\Services\Activity\ActivityLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PayoutMarketConfigurationController extends Controller
{
    public function index(): JsonResponse
    {
        $markets = PayoutMarket::query()->with(['currencies.rates' => fn ($q) => $q->where('enabled', true)->where('effective_at', '<=', now())->orderByDesc('effective_at')])->orderBy('country_code')->get();
        return response()->json(['success' => true, 'data' => $markets->map(fn ($market) => [
            'country_code' => $market->country_code, 'country_name' => $market->country_name,
            'enabled' => $market->enabled, 'default_adapter' => $market->default_adapter,
            'currencies' => $market->currencies->map(fn ($currency) => [
                'currency_code' => $currency->currency_code, 'currency_name' => $currency->currency_name,
                'minor_unit_exponent' => $currency->minor_unit_exponent, 'enabled' => $currency->enabled,
                'adapter_identifier' => $currency->adapter_identifier, 'payout_rail' => $currency->payout_rail,
                'recipient_schema' => $currency->recipient_schema,
                'active_rate' => ($rate = $currency->rates->first()) ? [
                    'rate_milli' => $rate->rate_milli, 'usd_exchange_rate' => number_format($rate->rate_milli / 1000, 3, '.', ''),
                    'transaction_charge_bps' => $rate->transaction_charge_bps,
                    'transaction_charge_percent' => number_format($rate->transaction_charge_bps / 100, 2, '.', ''),
                    'fixed_charge_minor' => $rate->fixed_charge_minor, 'effective_at' => $rate->effective_at?->toIso8601String(),
                ] : null,
            ])->values(),
        ])->values()]);
    }

    public function saveMarket(Request $request): JsonResponse
    {
        $data = $request->validate([
            'country_code' => ['required','string','size:2','regex:/^[A-Za-z]{2}$/'],
            'country_name' => ['required','string','max:120'], 'enabled' => ['required','boolean'],
            'default_adapter' => ['nullable','string','max:64','regex:/^[a-z0-9_-]+$/'],
            'reason' => ['required','string','min:10','max:2000'],
        ]);
        $market = PayoutMarket::query()->updateOrCreate(['country_code' => strtoupper($data['country_code'])], [
            'country_name' => $data['country_name'], 'enabled' => $data['enabled'],
            'default_adapter' => $data['default_adapter'] ?? null, 'changed_by' => $request->user()->getKey(), 'change_reason' => $data['reason'],
        ]);
        return response()->json(['success' => true, 'data' => ['country_code' => $market->country_code, 'enabled' => $market->enabled]]);
    }

    public function saveCurrency(Request $request): JsonResponse
    {
        $data = $request->validate([
            'country_code' => ['required','string','size:2'], 'currency_code' => ['required','string','size:3','regex:/^[A-Za-z]{3}$/'],
            'currency_name' => ['required','string','max:120'], 'minor_unit_exponent' => ['required','integer','between:0,3'],
            'enabled' => ['required','boolean'], 'adapter_identifier' => ['required','string','max:64','regex:/^[a-z0-9_-]+$/'],
            'payout_rail' => ['required','string','max:40','regex:/^[a-z0-9_-]+$/'], 'recipient_schema' => ['nullable','array'],
            'minimum_payout_minor' => ['nullable','integer','min:0'], 'maximum_payout_minor' => ['nullable','integer','min:1'],
            'reason' => ['required','string','min:10','max:2000'],
        ]);
        $market = PayoutMarket::query()->where('country_code', strtoupper($data['country_code']))->firstOrFail();
        if ($data['maximum_payout_minor'] !== null && $data['minimum_payout_minor'] !== null && $data['maximum_payout_minor'] < $data['minimum_payout_minor']) {
            throw ValidationException::withMessages(['maximum_payout_minor' => 'Maximum payout must be greater than or equal to the minimum.']);
        }
        $currency = PayoutMarketCurrency::query()->updateOrCreate([
            'payout_market_id' => $market->id, 'currency_code' => strtoupper($data['currency_code']),
            'adapter_identifier' => $data['adapter_identifier'], 'payout_rail' => $data['payout_rail'],
        ], [
            'currency_name' => $data['currency_name'], 'minor_unit_exponent' => $data['minor_unit_exponent'],
            'enabled' => $data['enabled'], 'recipient_schema' => $data['recipient_schema'] ?? [],
            'minimum_payout_minor' => $data['minimum_payout_minor'] ?? null, 'maximum_payout_minor' => $data['maximum_payout_minor'] ?? null,
        ]);
        return response()->json(['success' => true, 'data' => ['id' => $currency->id]]);
    }

    /** Disable a country without deleting historical payout or audit references. */
    public function disableMarket(Request $request, string $country): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:2000']]);
        $market = PayoutMarket::query()->where('country_code', strtoupper($country))->firstOrFail();
        $market->forceFill([
            'enabled' => false,
            'changed_by' => $request->user()->getKey(),
            'change_reason' => trim($data['reason']),
        ])->save();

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

    public function saveRate(Request $request): JsonResponse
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
        return response()->json(['success' => true, 'data' => ['id' => $row->id, 'rate_milli' => $row->rate_milli, 'transaction_charge_bps' => $row->transaction_charge_bps]]);
    }

    public function saveEnvironment(Request $request, string $providerIdentifier): JsonResponse
    {
        $provider = strtolower($providerIdentifier);
        $data = $request->validate([
            'environment' => ['required','in:sandbox,production'], 'enabled' => ['required','boolean'], 'active' => ['sometimes','boolean'],
            'base_url' => ['nullable','url','max:500'], 'settings' => ['sometimes','array'],
            'settings.*' => ['nullable','string','max:4096'], 'reason' => ['required','string','min:10','max:2000'],
        ]);
        if (isset($data['base_url']) && ! str_starts_with(strtolower($data['base_url']), 'https://')) {
            throw ValidationException::withMessages(['base_url' => 'Provider endpoints must use HTTPS.']);
        }
        $allowed = ['api_key','signing_token','signing_secret','signing_mode','source_account_id','source_type','webhook_secret','callback_url'];
        if (isset($data['settings']['signing_mode']) && ! in_array($data['settings']['signing_mode'], ['off', 'optional', 'required'], true)) {
            throw ValidationException::withMessages(['settings.signing_mode' => 'Signing mode must be off, optional or required.']);
        }
        $unknown = array_diff(array_keys($data['settings'] ?? []), $allowed);
        if ($unknown) throw ValidationException::withMessages(['settings' => 'Unsupported settings: '.implode(', ', $unknown)]);
        if (($data['active'] ?? false) && ! $data['enabled']) {
            throw ValidationException::withMessages(['active' => 'An active environment must also be enabled.']);
        }
        if (($data['active'] ?? false) && $provider === 'graph') {
            $existingRecord = PayoutProviderEnvironment::query()->where('provider_identifier', $provider)->where('environment', $data['environment'])->first();
            $existingSettings = $existingRecord?->settings;
            $existingSettings = is_array($existingSettings) ? $existingSettings : [];
            $incomingSettings = $data['settings'] ?? [];
            $apiKey = $incomingSettings['api_key'] ?? $existingSettings['api_key'] ?? null;
            $signingSecret = $incomingSettings['signing_secret'] ?? $incomingSettings['signing_token'] ?? $existingSettings['signing_secret'] ?? $existingSettings['signing_token'] ?? null;
            $sourceAccount = $incomingSettings['source_account_id'] ?? $existingSettings['source_account_id'] ?? null;
            $signingMode = $incomingSettings['signing_mode'] ?? $existingSettings['signing_mode'] ?? ($data['environment'] === 'production' ? 'required' : 'optional');
            if (empty($apiKey) || empty($signingSecret) || empty($sourceAccount)) {
                throw ValidationException::withMessages(['active' => 'Graph requires an API key, signing secret and source account before activation.']);
            }
            if ($data['environment'] === 'production' && $signingMode !== 'required') {
                throw ValidationException::withMessages(['active' => 'Graph production must use required request signing.']);
            }
        }
        $record = PayoutProviderEnvironment::query()->firstOrNew(['provider_identifier' => $provider, 'environment' => $data['environment']]);
        $settings = is_array($record->settings) ? $record->settings : [];
        foreach (($data['settings'] ?? []) as $key => $value) {
            if ($value === null || $value === '') unset($settings[$key]); else $settings[$key] = $value;
        }
        if (($data['active'] ?? false) === true) {
            PayoutProviderEnvironment::query()->where('provider_identifier', $provider)->update(['active' => false]);
        }
        $record->fill(['enabled' => $data['enabled'], 'active' => (bool) ($data['active'] ?? $record->active), 'base_url' => $data['base_url'] ?? $record->base_url, 'settings' => $settings, 'changed_by' => $request->user()->getKey(), 'change_reason' => $data['reason']]);
        $record->save();
        return response()->json(['success' => true, 'message' => 'Environment configuration saved. Secrets are write-only.', 'data' => ['provider' => $provider, 'environment' => $record->environment, 'enabled' => $record->enabled, 'active' => $record->active, 'base_url' => $record->base_url, 'configured_settings' => array_fill_keys(array_keys($settings), true)]]);
    }
}
