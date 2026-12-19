# Multi-market local-fiat payouts

## Purpose

AFRIK supports a provider-neutral local-fiat payout lifecycle. The Bitcoin and Lightning wallet core remains responsible for BTC custody, authorization, reservations, ledger debits/refunds and settlement accounting. Middleware resolves a configured market corridor, validates recipient details, calculates the fiat quote, selects an approved adapter, normalizes provider responses and coordinates webhook/status reconciliation.

Adding a country must not require adding country-specific execution logic to the wallet core.

## What is shipped

- Database-backed country, currency, corridor and payout-rail configuration in `payout_markets` and `payout_market_currencies`.
- Country, currency, payout-rail and operator definitions.
- Currency minor-unit precision, from zero to three decimal places.
- Per-corridor recipient field schemas and validation patterns.
- Per-corridor provider/platform fee basis points, minimum fiat amount, maximum BTC amount and rate markup.
- A provider-neutral quote and canonical `PayoutTransaction` lifecycle.
- USD-to-fiat exchange-rate configuration by ISO currency code.
- A customer-safe corridor catalogue that advertises only configured, rate-backed, enabled provider combinations.
- Provider submit envelopes containing country, currency, rail, operator, recipient reference and normalized recipient details.
- The existing CamPay adapter and Cameroon corridor as the initial active implementation.

The customer-facing legacy `/api/mobile-money/*` endpoints remain for backwards compatibility. New integrations should use `/api/payout-corridors` and `/api/payouts/*`.

## Corridor enablement conditions

A corridor is not available merely because a provider advertises a country. All of the following are required:

1. The country, currency and payout rail are present and enabled in the database-backed Admin configuration.
2. The provider adapter is reviewed and explicitly registered in `middleware.payout_providers`.
3. The adapter declares the exact country, currency, operator and rail.
4. Its provider deployment switch is enabled.
5. Its database provider catalogue record is synchronized and explicitly enabled.
6. The required database-backed USD-to-currency rate is configured.
7. Recipient fields and validation are defined.
8. Country/currency compliance policy and transaction limits are configured.
9. Provider credentials, webhook verification and status reconciliation are tested.
10. End-to-end tests pass in a sandbox before production activation.

The provider database configuration may narrow code-declared adapter capabilities. It cannot expand them. The legacy static market catalogue is imported for compatibility but is not consulted for runtime corridor discovery, quoting or execution.

## Configure a currency rate

`config/services.php` reads `FIAT_EXCHANGE_RATES_JSON`. Values are milli-units of the currency's major unit per USD.

Example for NGN:

```dotenv
FIAT_EXCHANGE_RATES_JSON='{"NGN":{"rate_milli":1500000,"source":"operator_approved_usd_ngn"}}'
```

This represents 1,500.000 NGN per USD. The existing `USD_XAF_ADMIN_RATE_MILLI` remains supported for XAF. There is deliberately no silent public FX fallback. A missing rate means the corridor is not advertised and quote creation fails closed.

Rates must be obtained from the deployment's approved source and updated through its secret/configuration management process. Do not use a user-supplied rate or an unverified provider response as the authoritative payout rate.

## Define a market

Create or update a country and its currencies/rails through the protected AFRIK Admin API. Do not add new runtime corridors to `config/middleware.php`. The following historical configuration example is retained only to explain the shape of the original imported market catalogue, it is not the active configuration workflow:

```php
'NG' => [
    'name' => 'Nigeria',
    'enabled' => true,
    'currencies' => [
        'NGN' => [
            'name' => 'Nigerian naira',
            'minor_unit_exponent' => 2,
            'enabled' => true,
            'payout_rails' => [
                'bank_transfer' => [
                    'enabled' => true,
                    'operators' => ['BANK_A'],
                    'recipient_reference_field' => 'account_number',
                    'recipient_fields' => [
                        'account_number' => [
                            'label' => 'Bank account number',
                            'required' => true,
                            'pattern' => '^[0-9]{10}$',
                            'max_length' => 10,
                        ],
                        'account_name' => [
                            'label' => 'Account name',
                            'required' => true,
                            'max_length' => 100,
                        ],
                    ],
                    'provider_fee_bps' => 100,
                    'platform_fee_bps' => 25,
                    'minimum_payout_minor' => 100,
                    'maximum_amount_sats' => 100000000,
                    'rate_markup_minor_per_btc' => 0,
                ],
            ],
        ],
    ],
],
```

`minor_unit_exponent` is the number of decimal places used by the currency: XAF uses `0`; NGN, USD, EUR and GHS typically use `2`. Use the official ISO 4217 currency precision for the chosen currency. The application persists payout values as integer minor units, never floating-point amounts.

Recipient field patterns are trusted deployment code. Never accept executable regular expressions or arbitrary provider payload schemas from customer or administrator requests. Only fields declared in the market schema are passed to the provider adapter.

## Add a payment adapter

1. Create an adapter under `app/Middleware/Providers/Adapters/{Provider}`.
2. Implement `PayoutProvider`.
3. Implement `PayoutRailCapabilities`.
4. Declare exact countries, currencies, operators and rails.
5. Implement `ConfigurablePayoutProvider` if encrypted administrator-managed credentials are needed.
6. Implement `PayoutWebhookHandler` when the provider uses callbacks.
7. Implement `PayoutProviderDiagnostics` when safe readiness diagnostics are available.
8. Normalize provider responses into the shared payout lifecycle statuses.
9. Register the adapter in `config/middleware.php` and ensure its dependencies are resolvable.
10. Add its provider deployment kill switch and credential configuration in `config/services.php`.
11. Add unit tests for authentication, submit, status, timeout/unknown results, definitive rejection, amount/currency normalization and webhook signature validation.
12. Add integration tests for the complete quote, authorization, ledger debit, provider dispatch, reconciliation and settlement/refund lifecycle.
13. Deploy the code and run:

```bash
php artisan afrik:payout-providers:sync
```

The sync command creates a disabled catalogue row. Configure credentials and routing through the protected administrator API, review the corridor, then explicitly enable it. Do not remove an adapter while unresolved payouts still depend on it.

## Customer API

### Discover executable corridors

`GET /api/payout-corridors`

The response includes only corridors that have:
- enabled market/currency/rail configuration,
- an enabled registered adapter for the operator,
- an approved currency FX rate.

Each corridor returns country and currency codes/names, minor-unit precision, rail, operators, provider identifiers and recipient field metadata.

### Create a quote

`POST /api/payouts/quotes`

Send an `Idempotency-Key` UUID header.

Example Cameroon request:

```json
{
  "country_code": "CM",
  "currency_code": "XAF",
  "payout_rail": "mobile_money",
  "operator": "MTN",
  "recipient_details": {
    "phone": "237670000000"
  },
  "amount_mode": "XAF",
  "amount": "10000",
  "wallet_source": "onchain"
}
```

Example future bank-transfer request after the Nigeria corridor and adapter are implemented and enabled:

```json
{
  "country_code": "NG",
  "currency_code": "NGN",
  "payout_rail": "bank_transfer",
  "operator": "BANK_A",
  "recipient_details": {
    "account_number": "0123456789",
    "account_name": "Example Customer"
  },
  "amount_mode": "NGN",
  "amount": "1000.00",
  "wallet_source": "onchain"
}
```

The second example is a schema illustration, not a currently enabled production corridor.

`amount_mode` must be `BTC` or the selected corridor currency. Fiat input accepts no more decimal places than the currency's minor-unit exponent. The quote captures BTC/USD, FX rate, precision, fees, provider quote evidence and expiry. Replaying the same idempotency key and payload returns the original immutable quote.

### Authorize

`POST /api/payouts/{id}/authorize`

The customer authorizes the immutable quote with the existing TOTP workflow. The core checks account status, country/currency policy, KYC eligibility, transaction limits and available BTC. It reserves/debits through the existing ledger service before Middleware dispatches to the provider.

## Financial safety invariants

- The ledger remains the authority for BTC balances.
- Provider responses never directly modify wallet balances.
- All fiat payouts use canonical `PayoutTransaction` records and the Middleware resolver.
- Provider identity becomes immutable once assigned.
- A timeout or unknown submission result is not retried blindly.
- Unknown outcomes retain the BTC debit/reservation until reconciled.
- Confirmed provider failure uses the existing canonical refund path.
- Provider success is normalized and settled through the core settlement boundary.
- Webhook signatures and provider identity are verified before lifecycle transitions.
- Country and currency compliance policies and shared transaction limits remain enforced.
- The old Cameroon Mobile Money flow remains available for compatibility.

## Deployment checklist for a new country

- [ ] Verify country, currency and payout rail are legally and operationally supported.
- [ ] Confirm currency precision from ISO 4217.
- [ ] Configure an approved USD/fiat rate source and stale-rate policy.
- [ ] Define recipient fields, formats and operator codes.
- [ ] Implement and register a provider adapter.
- [ ] Configure encrypted credentials and webhook verification.
- [ ] Run provider catalogue synchronization.
- [ ] Configure and enable country/currency compliance policy.
- [ ] Configure transaction limits, KYC requirements and risk rules.
- [ ] Verify fees, minimums, maximums and rounding.
- [ ] Test idempotency, timeout, duplicate callback, mismatch, reconciliation and refund cases.
- [ ] Confirm the corridor appears in `GET /api/payout-corridors`.
- [ ] Test complete customer lifecycle in provider sandbox.
- [ ] Enable the deployment kill switch only after approval.
- [ ] Monitor first production transactions and reconciliation outcomes.

## Current production availability

The code in this release ships with Cameroon (`CM`), XAF, Mobile Money, MTN/Orange and the CamPay adapter. The generic market registry and quote path are implemented, but other countries are not production-enabled by this patch. A new country requires its own reviewed adapter and the complete operational, compliance and sandbox validation listed above.

## Nigeria Graph NIP adapter status

The Graph adapter is implemented and registered for `NG`, `NGN`, and the operatorless `nip_bank_transfer` rail. Customer bank discovery and account-name resolution are available through `/api/payouts/ng/banks` and `/api/payouts/ng/resolve-account`. The NG corridor is configured through the database-backed administrator market/currency/rate APIs and is not enabled by adapter registration alone. Production activation remains gated on provider fee clarification, sandbox reconciliation, environment isolation, timeout recovery and duplicate/mismatch protection.
