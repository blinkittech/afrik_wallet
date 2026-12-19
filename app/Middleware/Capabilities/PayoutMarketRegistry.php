<?php

namespace App\Middleware\Capabilities;

use App\Middleware\Contracts\Providers\PayoutProvider;
use App\Middleware\Payments\Payouts\PayoutCorridorResolver;
use App\Middleware\Pricing\FiatExchangeRateService;
use App\Models\PayoutTransaction;
use App\Models\PayoutMarket;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Resolves executable country/currency/rail corridors from code-owned market
 * metadata intersected with enabled, registered provider capabilities.
 */
final class PayoutMarketRegistry
{
    public function __construct(
        private readonly FiatExchangeRateService $rates,
        private readonly PayoutCorridorResolver $corridors,
    ) {
    }

    public function market(string $countryCode, string $currencyCode, string $rail): array
    {
        $country = strtoupper(trim($countryCode));
        $currency = strtoupper(trim($currencyCode));
        $payoutRail = strtolower(trim($rail));

        if (! preg_match('/^[A-Z]{2}$/', $country)
            || ! preg_match('/^[A-Z]{3}$/', $currency)
            || ! preg_match('/^[a-z0-9_-]{2,40}$/', $payoutRail)) {
            throw ValidationException::withMessages([
                'country_code' => 'The requested payout corridor is invalid.',
            ]);
        }

        // Database-backed market configuration takes precedence. This is the
        // operational source of truth for newly onboarded corridors. The
        // code-owned catalogue remains a compatibility fallback for existing
        // markets until they have been migrated by an administrator.
        if (Schema::hasTable('payout_markets')) {
            $dbMarket = PayoutMarket::query()->with('currencies')
                ->where('country_code', $country)->first();
            if ($dbMarket) {
                $row = $dbMarket->currencies->first(fn ($item) =>
                    strtoupper($item->currency_code) === $currency
                    && strtolower($item->payout_rail) === $payoutRail
                    && (bool) $item->enabled
                );
                if (! $dbMarket->enabled || ! $row) {
                    throw ValidationException::withMessages(['country_code' => 'The selected payout market is not configured or enabled.']);
                }
                $schema = is_array($row->recipient_schema) ? $row->recipient_schema : [];
                return [
                    'country_code' => $country,
                    'country_name' => (string) $dbMarket->country_name,
                    'currency_code' => $currency,
                    'currency_name' => (string) $row->currency_name,
                    'minor_unit_exponent' => (int) $row->minor_unit_exponent,
                    'payout_rail' => $payoutRail,
                    'adapter_identifier' => (string) $row->adapter_identifier,
                    'rail' => [
                        'enabled' => true,
                        'operators' => (array) ($schema['operators'] ?? []),
                        'recipient_reference_field' => (string) ($schema['recipient_reference_field'] ?? ''),
                        'recipient_fields' => (array) ($schema['recipient_fields'] ?? $schema['fields'] ?? []),
                        'minimum_payout_minor' => $row->minimum_payout_minor,
                        'maximum_payout_minor' => $row->maximum_payout_minor,
                    ],
                ];
            }
        }

        $countryMarket = config('middleware.markets.'.$country);
        $currencyMarket = is_array($countryMarket) ? ($countryMarket['currencies'][$currency] ?? null) : null;
        $railMarket = is_array($currencyMarket) ? ($currencyMarket['payout_rails'][$payoutRail] ?? null) : null;
        if (! is_array($countryMarket) || ! ($countryMarket['enabled'] ?? false)
            || ! is_array($currencyMarket) || ! ($currencyMarket['enabled'] ?? false)
            || ! is_array($railMarket) || ! ($railMarket['enabled'] ?? false)) {
            throw ValidationException::withMessages(['country_code' => 'The selected payout market is not configured or enabled.']);
        }
        $exponent = $currencyMarket['minor_unit_exponent'] ?? null;
        if (! is_int($exponent) || $exponent < 0 || $exponent > 3) {
            throw ValidationException::withMessages(['currency_code' => 'The configured currency precision is invalid.']);
        }
        return [
            'country_code' => $country, 'country_name' => (string) ($countryMarket['name'] ?? $country),
            'currency_code' => $currency, 'currency_name' => (string) ($currencyMarket['name'] ?? $currency),
            'minor_unit_exponent' => $exponent, 'payout_rail' => $payoutRail, 'rail' => $railMarket,
        ];
    }

    public function resolveProvider(string $country, string $currency, string $rail, string $operator): PayoutProvider
    {
        $market = $this->market($country, $currency, $rail);
        $operator = strtoupper(trim($operator));
        $configuredOperators = array_map('strtoupper', (array) ($market['rail']['operators'] ?? []));

        if (($configuredOperators !== [] && ($operator === '' || ! in_array($operator, $configuredOperators, true)))
            || ($configuredOperators === [] && $operator !== '')) {
            throw ValidationException::withMessages([
                'operator' => 'The selected operator is not configured for this payout corridor.',
            ]);
        }

        try {
            $provider = $this->corridors->resolve(new PayoutTransaction([
                'country_code' => $market['country_code'],
                'currency_code' => $market['currency_code'],
                'payout_rail' => $market['payout_rail'],
                'operator' => $operator,
            ]));
            $expected = strtolower((string) ($market['adapter_identifier'] ?? ''));
            if ($expected !== '' && strtolower($provider->identifier()) !== $expected) {
                throw new \RuntimeException('The configured adapter does not match the resolved corridor provider.');
            }
            return $provider;
        } catch (\RuntimeException $exception) {
            throw ValidationException::withMessages([
                'payout_rail' => 'No enabled payment provider currently supports this payout corridor.',
            ]);
        }
    }

    /**
     * Validate only code-declared recipient fields. Unknown fields are
     * discarded, preventing provider-specific arbitrary payload injection.
     */
    public function validateRecipient(array $market, array $input, ?string $reference = null): array
    {
        $schema = (array) ($market['rail']['recipient_fields'] ?? []);
        $primary = (string) ($market['rail']['recipient_reference_field'] ?? '');
        if ($primary === '' && isset($schema['account_number'])) { $primary = 'account_number'; }
        $details = [];

        foreach ($schema as $field => $definition) {
            $value = $input[$field] ?? (($field === $primary) ? $reference : null);
            if ($value !== null && ! is_string($value) && ! is_numeric($value)) {
                throw ValidationException::withMessages([
                    'recipient_details.'.$field => 'This recipient field must be text.',
                ]);
            }

            $empty = $value === null || trim((string) $value) === '';
            if ($empty && (bool) ($definition['required'] ?? false)) {
                throw ValidationException::withMessages([
                    'recipient_details.'.$field => 'This recipient field is required.',
                ]);
            }
            if ($empty) {
                continue;
            }

            $value = trim((string) $value);
            if (($definition['normalizer'] ?? null) === 'phone') {
                $value = preg_replace('/[\\s()+-]/', '', $value) ?? $value;
            }
            $max = max(1, min(256, (int) ($definition['max_length'] ?? 128)));
            if (strlen($value) > $max) {
                throw ValidationException::withMessages([
                    'recipient_details.'.$field => 'This recipient field is too long.',
                ]);
            }
            $pattern = $definition['pattern'] ?? null;
            if (is_string($pattern) && $pattern !== ''
                && @preg_match('~'.$pattern.'~D', $value) !== 1) {
                throw ValidationException::withMessages([
                    'recipient_details.'.$field => 'The recipient details do not match the required format for this market.',
                ]);
            }

            $details[$field] = $value;
        }

        $recipientReference = $primary !== ''
            ? (string) ($details[$primary] ?? '')
            : trim((string) $reference);

        if ($recipientReference === '' || strlen($recipientReference) > 160) {
            throw ValidationException::withMessages([
                'recipient_reference' => 'A valid recipient reference of no more than 160 characters is required.',
            ]);
        }

        return [$recipientReference, $details];
    }

    public function corridors(): array
    {
        $items = [];
        $databaseCountryCodes = [];
        if (Schema::hasTable('payout_markets')) {
            $databaseMarkets = PayoutMarket::query()->with('currencies.rates')
                ->where('enabled', true)->orderBy('country_code')->get();
            foreach ($databaseMarkets as $dbMarket) {
                $databaseCountryCodes[] = strtoupper($dbMarket->country_code);
                foreach ($dbMarket->currencies as $dbCurrency) {
                    if (! $dbCurrency->enabled || ! $this->rates->isConfigured((string) $dbCurrency->currency_code, (string) $dbMarket->country_code, (string) $dbCurrency->adapter_identifier)) continue;
                    $schema = is_array($dbCurrency->recipient_schema) ? $dbCurrency->recipient_schema : [];
                    $operators = array_values(array_map('strtoupper', (array) ($schema['operators'] ?? [])));
                    try {
                        $provider = $this->resolveProvider($dbMarket->country_code, $dbCurrency->currency_code, $dbCurrency->payout_rail, $operators[0] ?? '');
                    } catch (ValidationException) { continue; }
                    $key = strtoupper($dbMarket->country_code).':'.strtoupper($dbCurrency->currency_code).':'.strtolower($dbCurrency->payout_rail);
                    $items[$key] = [
                        'country_code' => strtoupper($dbMarket->country_code), 'country_name' => $dbMarket->country_name,
                        'currency_code' => strtoupper($dbCurrency->currency_code), 'currency_name' => $dbCurrency->currency_name,
                        'minor_unit_exponent' => (int) $dbCurrency->minor_unit_exponent,
                        'payout_rail' => strtolower($dbCurrency->payout_rail), 'operators' => $operators,
                        'providers' => [$provider->identifier()],
                        'recipient_fields' => $schema['recipient_fields'] ?? $schema['fields'] ?? [],
                    ];
                }
            }
        }
        foreach ((array) config('middleware.markets', []) as $country => $countryMarket) {
            if (in_array(strtoupper((string) $country), $databaseCountryCodes, true)) continue;
            if (! is_array($countryMarket) || ! ($countryMarket['enabled'] ?? false)) {
                continue;
            }
            foreach ((array) ($countryMarket['currencies'] ?? []) as $currency => $currencyMarket) {
                if (! is_array($currencyMarket) || ! ($currencyMarket['enabled'] ?? false)
                    || ! $this->rates->isConfigured((string) $currency)) {
                    continue;
                }
                foreach ((array) ($currencyMarket['payout_rails'] ?? []) as $rail => $railMarket) {
                    if (! is_array($railMarket) || ! ($railMarket['enabled'] ?? false)) {
                        continue;
                    }
                    foreach ((array) ($railMarket['operators'] ?? []) as $operator) {
                        try {
                            $provider = $this->resolveProvider((string) $country, (string) $currency, (string) $rail, (string) $operator);
                        } catch (ValidationException) {
                            continue;
                        }

                        $key = strtoupper((string) $country).':'.strtoupper((string) $currency).':'.strtolower((string) $rail);
                        $items[$key] ??= [
                            'country_code' => strtoupper((string) $country),
                            'country_name' => (string) ($countryMarket['name'] ?? $country),
                            'currency_code' => strtoupper((string) $currency),
                            'currency_name' => (string) ($currencyMarket['name'] ?? $currency),
                            'minor_unit_exponent' => (int) ($currencyMarket['minor_unit_exponent'] ?? 2),
                            'payout_rail' => strtolower((string) $rail),
                            'operators' => [],
                            'providers' => [],
                            'recipient_fields' => $railMarket['recipient_fields'] ?? [],
                        ];
                        $items[$key]['operators'][] = strtoupper((string) $operator);
                        $items[$key]['providers'][] = $provider->identifier();
                    }
                }
            }
        }

        foreach ($items as &$item) {
            $item['operators'] = array_values(array_unique($item['operators']));
            $item['providers'] = array_values(array_unique($item['providers']));
        }
        unset($item);

        return array_values($items);
    }
}
