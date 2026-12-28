<?php

namespace App\Middleware\Capabilities;

use App\Middleware\Contracts\Providers\PayoutProvider;
use App\Middleware\Payments\Payouts\PayoutCorridorResolver;
use App\Middleware\Pricing\FiatExchangeRateService;
use App\Middleware\Providers\Registry\PayoutProviderRegistry;
use App\Models\PayoutTransaction;
use App\Models\PayoutMarket;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Resolves executable country/currency/rail corridors from database-owned market
 * configuration intersected with enabled, registered provider capabilities.
 */
final class PayoutMarketRegistry
{
    public function __construct(
        private readonly FiatExchangeRateService $rates,
        private readonly PayoutCorridorResolver $corridors,
        private readonly PayoutProviderRegistry $providers,
    ) {
    }

    public function market(string $countryCode, string $currencyCode, string $rail, ?string $adapterIdentifier = null): array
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

        // Database configuration is the sole runtime source of truth. The
        // legacy static market catalogue is imported once by migration and is
        // never consulted during quote or payout execution.
        if (! Schema::hasTable('payout_markets')) {
            throw ValidationException::withMessages(['country_code' => 'Payout market configuration is not available.']);
        }

        $dbMarket = PayoutMarket::query()->with(['currencies' => fn ($query) =>
            $query->where('currency_code', $currency)
                ->where('payout_rail', $payoutRail)
                ->where('enabled', true)
                ->when($adapterIdentifier !== null && trim($adapterIdentifier) !== '', fn ($query) => $query->where('adapter_identifier', strtolower(trim($adapterIdentifier))))
                ->orderBy('routing_priority')
                ->orderBy('id')
        ])->where('country_code', $country)->first();
        $row = $dbMarket?->currencies->first();
        if (! $dbMarket || ! $dbMarket->enabled || ! $row) {
            throw ValidationException::withMessages(['country_code' => 'The selected payout market is not configured or enabled.']);
        }
        $schema = is_array($row->recipient_schema) ? $row->recipient_schema : [];
        $providerCapabilities = collect($this->providers->capabilities(true))
            ->firstWhere('identifier', strtolower(trim((string) $row->adapter_identifier)));
        // Provider-level countries/currencies/operators are the administrator-approved
        // routing capabilities. The market recipient schema describes recipient
        // fields only and must not silently replace the provider's saved operators.
        $providerOperators = array_values(array_unique(array_map(
            static fn ($operator): string => strtoupper(trim((string) $operator)),
            (array) data_get($providerCapabilities, 'operators', []),
        )));
        $marketData = [
            'country_code' => $country,
            'country_name' => (string) $dbMarket->country_name,
            'currency_code' => $currency,
            'currency_name' => (string) $row->currency_name,
            'minor_unit_exponent' => (int) $row->minor_unit_exponent,
            'payout_rail' => $payoutRail,
            'adapter_identifier' => (string) $row->adapter_identifier,
            'routing_priority' => (int) $row->routing_priority,
            'rail' => [
                'enabled' => true,
                'operators' => $providerOperators,
                'recipient_reference_field' => (string) ($schema['recipient_reference_field'] ?? ''),
                'recipient_fields' => (array) ($schema['recipient_fields'] ?? $schema['fields'] ?? []),
                'minimum_payout_minor' => $row->minimum_payout_minor,
                'maximum_payout_minor' => $row->maximum_payout_minor,
            ],
        ];

        $exponent = $marketData['minor_unit_exponent'] ?? null;
        if (! is_int($exponent) || $exponent < 0 || $exponent > 3) {
            throw ValidationException::withMessages(['currency_code' => 'The configured currency precision is invalid.']);
        }
        return $marketData;
    }

    public function resolveProvider(string $country, string $currency, string $rail, string $operator, ?string $adapterIdentifier = null): PayoutProvider
    {
        $market = $this->market($country, $currency, $rail, $adapterIdentifier);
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
            ]), (string) ($market['adapter_identifier'] ?? ''));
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
        if (Schema::hasTable('payout_markets')) {
            $databaseMarkets = PayoutMarket::query()->with(['currencies' => fn ($q) => $q->orderBy('routing_priority')->orderBy('id'), 'currencies.rates'])
                ->where('enabled', true)->orderBy('country_code')->get();
            foreach ($databaseMarkets as $dbMarket) {
                foreach ($dbMarket->currencies as $dbCurrency) {
                    if (! $dbCurrency->enabled || ! $this->rates->isConfigured((string) $dbCurrency->currency_code, (string) $dbMarket->country_code, (string) $dbCurrency->adapter_identifier)) continue;
                    $schema = is_array($dbCurrency->recipient_schema) ? $dbCurrency->recipient_schema : [];
                    $providerCapabilities = collect($this->providers->capabilities(true))
                        ->firstWhere('identifier', strtolower(trim((string) $dbCurrency->adapter_identifier)));
                    $operators = array_values(array_unique(array_map(
                        static fn ($operator): string => strtoupper(trim((string) $operator)),
                        (array) data_get($providerCapabilities, 'operators', []),
                    )));
                    try {
                        $provider = $this->resolveProvider($dbMarket->country_code, $dbCurrency->currency_code, $dbCurrency->payout_rail, $operators[0] ?? '', $dbCurrency->adapter_identifier);
                    } catch (ValidationException) { continue; }
                    $key = strtoupper($dbMarket->country_code).':'.strtoupper($dbCurrency->currency_code).':'.strtolower($dbCurrency->payout_rail);
                    $items[$key] ??= [
                        'country_code' => strtoupper($dbMarket->country_code), 'country_name' => $dbMarket->country_name,
                        'currency_code' => strtoupper($dbCurrency->currency_code), 'currency_name' => $dbCurrency->currency_name,
                        'minor_unit_exponent' => (int) $dbCurrency->minor_unit_exponent,
                        'payout_rail' => strtolower($dbCurrency->payout_rail), 'operators' => $operators,
                        'providers' => [],
                        'recipient_reference_field' => (string) ($schema['recipient_reference_field'] ?? ''),
                        'recipient_fields' => $schema['recipient_fields'] ?? $schema['fields'] ?? [],
                    ];
                    $items[$key]['providers'][] = $provider->identifier();
                    $items[$key]['operators'] = array_merge($items[$key]['operators'], $operators);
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
