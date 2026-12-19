# Payout provider integration and self-hosted configuration

## 1. Ownership and execution boundary

Local-fiat payout provider integrations belong to `App\Middleware`.

Middleware owns:
- Adapter registration and capability discovery.
- Provider credentials and provider-specific configuration.
- Country, currency, operator, and rail routing.
- Provider request/response normalization.
- Webhook verification and normalization.
- External payout status checks and reconciliation coordination.

The custodial core remains provider-neutral. Middleware coordinates the existing core contracts and services for ledger reservations and financial outcomes. Provider adapters must not write customer balances, bypass the core ledger, or declare an external payout settled solely because an HTTP request succeeded.

All local payout execution must pass through the Middleware payout workflow. The customer and developer API routes use the existing provider-neutral payout lifecycle and its configured corridor catalogue.

## 2. What is implemented in this source

The current implementation includes:

- `PayoutProvider`, the normalized payout adapter contract.
- `PayoutWebhookHandler`, the optional webhook contract.
- `PayoutProviderDiagnostics`, the optional provider diagnostics contract.
- `PayoutRailCapabilities`, the optional payout-rail declaration.
- `PayoutRecipientSchema`, the adapter-owned recipient field contract.
- `ConfigurablePayoutProvider`, the optional contract for administrator-managed credential fields.
- `PayoutProviderRegistry`, the explicit runtime registry and capability filter.
- `PayoutProviderConfiguration`, the database-backed operational configuration model.
- `PayoutProviderConfigurationController`, the protected administrator API.
- `afrik:payout-providers:sync`, which adds code-registered adapters to the database catalogue in a disabled state.
- Provider-neutral payout execution, webhook, and reconciliation orchestration.

### Currently registered adapter

The current `config/middleware.php` registers the reviewed `campay` and `graph` adapters. Their declared capabilities are:
- Country: `CM`.
- Currency: `XAF`.
- Operators: `MTN`, `ORANGE`.
- Rail: `mobile_money`.

Graph declares Nigeria (NG), Nigerian naira (NGN), and `nip_bank_transfer`. CamPay declares Cameroon (CM), XAF, MTN/ORANGE and `mobile_money`. These are adapter capabilities, not an unrestricted list of corridors. Database configuration can narrow them, but cannot add unsupported values.

Customer-facing corridors are resolved from database-backed `payout_markets` and `payout_market_currencies`, intersected with registered, enabled provider capabilities and an approved FX rate. The legacy static `middleware.markets` catalogue is not a runtime source. A corridor is advertised only when all of these are true:

1. The market, currency and payout rail are enabled in the database.
2. The adapter is explicitly registered in `config/middleware.php`.
3. The adapter declares the country, currency, operator and rail.
4. The provider deployment switch and database approval are enabled.
5. An administrator/deployment-approved USD-to-currency rate is configured.
6. The market defines an adapter-compatible recipient schema, currency minor-unit exponent, fees and amount bounds.

Customer applications retrieve executable corridors from `GET /api/payout-corridors`. The response includes country/currency names, minor-unit precision, rails, enabled operators, provider identifiers and recipient field metadata. Adapter capabilities alone are never advertised as an executable customer corridor.

## 3. Provider registration is code-approved

A database row cannot install or instantiate PHP code. This is intentional.

To add another payment provider:

1. Implement a reviewed adapter under `app/Middleware/Providers/Adapters/{Provider}`.
2. Implement `App\Middleware\Contracts\Providers\PayoutProvider`.
3. Return a stable identifier, supported countries, currencies, and operators.
4. Normalize submit and status responses into the provider-neutral payout result envelope.
5. Implement `PayoutWebhookHandler` if the provider uses webhooks.
6. Implement `PayoutProviderDiagnostics` if the adapter can report configuration or operational diagnostics.
7. Implement `PayoutRailCapabilities` to declare supported rails.
8. Implement `PayoutRecipientSchema` to declare adapter-owned required and optional recipient fields.
8. Implement `ConfigurablePayoutProvider` if administrator-managed encrypted credentials are required. Return only the allowed credential keys and safe labels from `credentialFields()`.
9. Add the adapter class to `middleware.payout_providers` in `config/middleware.php`.
10. Register required adapter dependencies in `AppServiceProvider` if they are not automatically resolvable.
11. Add unit and feature tests for authentication, normalized results, status checks, webhook signature validation, error handling, idempotency/retries, and payout lifecycle integration.
12. Deploy the reviewed code, run migrations if any are required, then run `php artisan afrik:payout-providers:sync`.
13. Verify the new catalogue row is disabled. Configure and approve it through the administrator API before enabling production routing.

Do not accept adapter class names, arbitrary URLs, PHP code, or executable configuration from administrator API requests or database rows.

## 4. Database provider catalogue

The `payout_provider_configurations` table stores:

| Field | Purpose |
|---|---|
| `identifier` | Stable adapter identifier |
| `enabled` | Operational approval for new payout routing |
| `is_default` | Default provider selection |
| `countries` | Enabled country subset |
| `currencies` | Enabled currency subset |
| `operators` | Enabled operator subset |
| `settings` | Encrypted provider-specific settings |
| `changed_by` | Administrator who made the latest change |
| `change_reason` | Required operational reason |

The model casts `settings` as `encrypted:array`. Never access or serialize the raw database ciphertext as provider configuration.

Provider capabilities are fail-closed:
- The adapter must be registered in code.
- The global payout execution switch must be enabled.
- The provider deployment switch must be enabled.
- The database catalogue record must be enabled.
- The effective country/currency/operator lists must intersect with the adapter's declared capabilities.

The database configuration can narrow adapter capabilities but cannot expand them.

## 5. CamPay credentials

CamPay is the only adapter currently implementing `ConfigurablePayoutProvider`.

Its administrator-managed credential fields are:

| Field | Purpose |
|---|---|
| `token` | CamPay API token |
| `username` | CamPay API username, used when token authentication is not configured |
| `password` | CamPay API password, paired with username |
| `webhook_key` | Secret used to verify CamPay webhook JWT signatures |

The API client resolves credentials in this order:
1. Encrypted credentials stored in `payout_provider_configurations.settings.credentials`.
2. Existing deployment configuration under `services.campay`, populated from the `CAMPAY_*` environment variables.

This preserves compatibility with installations that already use environment-based credentials. Database-managed credentials take precedence when a non-empty value is stored.

The CamPay base URL and timeout continue to come from deployment configuration. They are not currently editable through the administrator provider-configuration API.

### Configure credentials through the administrator API

Endpoint:

`PATCH /api/admin/payment-providers/campay`

Permission:

`providers.manage`

Example request:

```json
{
  "credentials": {
    "token": "REPLACE_WITH_CAMPAY_TOKEN",
    "webhook_key": "REPLACE_WITH_CAMPAY_WEBHOOK_SIGNING_KEY"
  },
  "reason": "Configure the approved CamPay API and webhook credentials."
}
```

For username/password authentication, configure both fields:

```json
{
  "credentials": {
    "username": "REPLACE_WITH_CAMPAY_USERNAME",
    "password": "REPLACE_WITH_CAMPAY_PASSWORD",
    "webhook_key": "REPLACE_WITH_CAMPAY_WEBHOOK_SIGNING_KEY"
  },
  "reason": "Configure CamPay username/password authentication and webhook verification."
}
```

A credential can be cleared by explicitly submitting `null` for that field. Do not submit empty strings.

The API response returns only boolean `configured_credentials` indicators and the safe field labels. It never returns the submitted values. Activity metadata records the names of credential fields changed, not their values.

### Read provider catalogue

Endpoint:

`GET /api/admin/payment-providers`

Permission:

`providers.read`

The response includes:
- Registered/adapter status.
- Enabled and default status.
- Configured and adapter-supported countries.
- Configured and adapter-supported currencies.
- Configured and adapter-supported operators.
- Supported payout rails.
- Credential field labels and boolean configured indicators.
- Effective enablement.

No credentials, tokens, passwords, webhook keys, or decrypted settings are returned.

## 6. Activation and deployment kill switches

Provider database approval does not override deployment-level execution controls.

For CamPay, the following must be configured in the deployment environment and loaded into Laravel configuration:

- `FIAT_PAYOUTS_ENABLED=true`
- `CAMPAY_ENABLED=true`

The provider database record must also be enabled. A provider cannot become the default while disabled.

After changing environment variables, refresh cached configuration using the deployment's normal Laravel configuration deployment procedure. Do not print secret values when checking configuration.

The environment variables for existing CamPay installations remain supported:
- `CAMPAY_TOKEN`
- `CAMPAY_USERNAME`
- `CAMPAY_PASSWORD`
- `CAMPAY_WEBHOOK_KEY`
- `CAMPAY_BASE_URL`
- `CAMPAY_TIMEOUT`

## 7. Synchronize registered adapters

After deploying code that registers a new adapter, run:

```bash
php artisan afrik:payout-providers:sync
```

The command creates missing provider catalogue records disabled. It does not enable providers, change an existing provider's corridors, or select a default provider.

Review the resulting catalogue and configure it through the administrator API.

## 8. Existing payouts and provider disablement

Disabling a provider blocks new dispatch through that provider. Existing payouts retain their provider identity so webhook verification, status checks, and reconciliation can continue using the registered adapter.

Do not remove or unregister an adapter while unresolved payouts still reference it. Existing transactions may require that adapter for reconciliation even when it is disabled for new dispatch.

## 9. Security and operational requirements

- Store provider credentials only in the encrypted provider settings or a protected deployment secret store.
- Never return secrets in API responses.
- Never write credentials, webhook signatures, authorization headers, or raw secret-bearing payloads to activity logs.
- Keep the deployment-level global and provider-specific kill switches available.
- Validate provider webhook signatures before accepting webhook events.
- Normalize provider states before they reach provider-neutral payout orchestration.
- Treat timeouts and unknown provider outcomes as uncertain until reconciled.
- Do not release a reservation or retry a payout solely because a request timed out.
- Test adapters against provider sandbox environments and isolated test databases before production activation.
- Do not use production payout execution as an integration test.

## 10. Current implementation boundary and remaining gaps

This source provides database-managed encrypted credentials for CamPay and an extension contract for other reviewed adapters. The provider registry, routing resolver, canonical payout transaction model, quote lifecycle and adapter execution envelope are provider-neutral. The market registry now supports country/currency/rail-specific recipient schemas and currency precision.

The following implementation boundaries remain:

| Area | Current implementation |
|---|---|
| Registered provider adapters | CamPay only |
| Configured market | Cameroon (`CM`) |
| Configured currency | `XAF`, zero decimal places |
| Configured operators | `MTN`, `ORANGE` |
| Customer corridor catalogue | Dynamic intersection of configured markets, enabled adapters and configured FX rates |
| Recipient validation | Code-owned per-market field schema; Cameroon phone pattern currently configured |
| FX pricing | BTC/USD market price plus explicit USD-to-currency configured rate |
| Customer payout amount currency | BTC or the corridor currency |
| Additional country adapters | Require reviewed adapter implementation, registration, tests and catalogue synchronization |
| credential management | Encrypted database credentials for adapters implementing `ConfigurablePayoutProvider` |
| Provider API base URL and timeout | Deployment configuration, not administrator-editable |
| Runtime adapter installation | Not implemented. New adapters require reviewed code and explicit registration. |
| Automatic provider onboarding/discovery | Not implemented. Providers are explicitly registered in deployment code. |
| Administrator-editable provider API URL | Not implemented. Endpoint configuration remains in deployment config. |

A new provider with a different country, currency, recipient format, operator set, or pricing model must not be enabled for customer execution just because its adapter appears in the admin catalogue. The customer quote and payout lifecycle, market-specific FX/rate source, amount precision, recipient validation, fees, limits, compliance policy, webhook lifecycle, and end-to-end tests must support that corridor first.

The customer quote API and canonical payout execution path now accept any corridor returned by the market registry. The shipped production catalogue still contains only the reviewed Cameroon/XAF/CamPay corridor. Other countries remain unavailable until their adapter, FX rate, market definition, compliance policy, provider credentials, webhook/reconciliation behavior and full lifecycle tests are deployed and approved.
