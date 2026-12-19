<?php

namespace App\Middleware\Capabilities;

use App\Middleware\Contracts\Providers\PayoutProvider;
use App\Middleware\Payments\Payouts\PayoutCorridorResolver;
use App\Middleware\Pricing\FiatExchangeRateService;
use App\Models\PayoutTransaction;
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

        $countryMarket = config('middleware.markets.'.$country);
        $currencyMarket = is_array($countryMarket)
            ? ($countryMarket['currencies'][$currency] ?? null)
            : null;
        $railMarket = is_array($currencyMarket)
            ? ($currencyMarket['payout_rails'][$payoutRail] ?? null)
            : null;

        if (! is_array($countryMarket) || ! ($countryMarket['enabled'] ?? false)
            || ! is_array($currencyMarket) || ! ($currencyMarket['enabled'] ?? false)
            || ! is_array($railMarket) || ! ($railMarket['enabled'] ?? false)) {
            throw ValidationException::withMessages([
                'country_code' => 'The selected payout market is not configured or enabled.',
            ]);
        }

        $exponent = $currencyMarket['minor_unit_exponent'] ?? null;
        if (! is_int($exponent) || $exponent < 0 || $exponent > 3) {
            throw ValidationException::withMessages([
                'currency_code' => 'The configured currency precision is invalid.',
            ]);
        }

        return [
            'country_code' => $country,
            'country_name' => (string) ($countryMarket['name'] ?? $country),
            'currency_code' => $currency,
            'currency_name' => (string) ($currencyMarket['name'] ?? $currency),
            'minor_unit_exponent' => $exponent,
            'payout_rail' => $payoutRail,
            'rail' => $railMarket,
        ];
    }

    public function resolveProvider(string $country, string $currency, string $rail, string $operator): PayoutProvider
    {
        $market = $this->market($country, $currency, $rail);
        $operator = strtoupper(trim($operator));
        $configuredOperators = array_map('strtoupper', (array) ($market['rail']['operators'] ?? []));

        if ($operator === '' || ! in_array($operator, $configuredOperators, true)) {
            throw ValidationException::withMessages([
                'operator' => 'The selected operator is not configured for this payout corridor.',
            ]);
        }

        try {
            return $this->corridors->resolve(new PayoutTransaction([
                'country_code' => $market['country_code'],
                'currency_code' => $market['currency_code'],
                'payout_rail' => $market['payout_rail'],
                'operator' => $operator,
            ]));
        } catch (\RuntimeException $exception) {
            throw ValidationException::withMessages([
                'operator' => 'No enabled payment provider currently supports this payout corridor.',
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
        foreach ((array) config('middleware.markets', []) as $country => $countryMarket) {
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
