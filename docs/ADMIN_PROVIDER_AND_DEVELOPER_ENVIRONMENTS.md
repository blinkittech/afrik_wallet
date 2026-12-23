# Admin Provider and Developer Environment Configuration

This document describes the administrator-managed configuration surface for AFRIK payout adapters and developer API environments.

## Payout adapter credentials and environments

Administrators with `providers.manage` can open **Admin → Operations → Payment providers**. AFRIK lists every adapter registered in the code-owned Middleware registry, including adapters that have not yet been added to the database catalogue. An administrator can add a registered adapter from this page. AFRIK validates its declared capabilities and creates the configuration in a disabled, non-default state. Arbitrary adapter classes cannot be uploaded or executed from the dashboard.

For a new adapter, the required sequence is: add it to the AFRIK code registry, add the configuration row from N9NE, configure its environment-specific values, save and test the environment, then enable the adapter. The adapter must implement a safe environment tester when it exposes an environment schema. A successful test is bound to the saved base URL and settings hash. Changing a URL or credential invalidates the test and requires another successful test before the adapter can be enabled.

Administrators can then configure:

- Provider activation, default routing and supported country/currency/operator subsets.
- Legacy/global adapter credentials exposed by the adapter's `ConfigurablePayoutProvider::credentialFields()` contract.
- Separate `sandbox` and `production` environment records.
- Environment-specific base URLs and every setting declared by `PayoutProviderEnvironmentSchema::environmentSchema()`.
- Explicit connection tests before enabling an adapter that uses the environment schema.

The N9NE form is generated from the registered adapter schema. Secret fields are write-only. AFRIK returns only configured/not-configured flags, never the secret value. Provider environment settings are encrypted by the `PayoutProviderEnvironment` model. Legacy/global credentials are encrypted in the provider configuration settings. Audit records contain field names and before/after configuration state, not credential values.

Environment-specific settings take precedence over legacy/global credentials. The legacy/global credential form is only exposed for adapters that do not declare an environment schema. Adapters that declare Sandbox/Production settings must use their environment-specific fields, so a production secret cannot silently become a Sandbox fallback. Adapter activation still requires the global payout feature flag, registered adapter capabilities, enabled provider configuration, an active provider environment and a valid market/currency/rail mapping.

Provider environment fields are constrained by the adapter schema. AFRIK rejects unknown fields, invalid enum values, unsupported values and non-HTTPS provider base URLs. An environment cannot be activated until its declared required settings and base URL are configured. Testing an environment does not submit or authorize a payout.

## Adapter-scoped transaction limits

`transaction_limit_policies.provider_identifier` optionally binds a BTC-to-local-fiat policy to a registered payout adapter. When a canonical payout is authorized, AFRIK reads the adapter selected in the immutable quote snapshot and evaluates:

1. The exact adapter and country policy.
2. The exact adapter's global-country policy.
3. The global fallback for that country.
4. The global fallback across countries.

The first matching policy is applied. A policy with no `provider_identifier` is a deliberate global fallback and aggregates usage across payout adapters. Adapter-specific reservations record the selected adapter and apply daily/monthly usage to that adapter's policy. Historical reservations without an adapter identifier are conservatively included in adapter-specific usage. Non-payout transaction policies cannot be bound to a payout adapter.

Administrators can manage these policies under **Admin → Financial controls → Compliance policies**. Leave the adapter identifier blank to create or retain a global fallback. AFRIK validates that a selected adapter is registered and supports the policy country and denomination.

## Developer API environments

Administrators with `developer_environments.manage` can open **Admin → Operations → Developer environments**.

The environment bindings are immutable:

| Developer environment | Bitcoin network | Lightning network |
| --- | --- | --- |
| Sandbox | Testnet4 | Testnet4 |
| Live | Mainnet | Mainnet |

The administrator workspace can:

- Enable or disable Sandbox and Live key issuance.
- Inspect whether the assigned Bitcoin RPC profile is enabled and has the required deployment configuration.
- Inspect whether the matching Lightning profile is configured and enabled.
- Run a Bitcoin RPC diagnostic that verifies the actual reported chain matches the environment's fixed network.
- See the AFRIK API base URL without exposing node credentials.

Disabling an environment immediately blocks existing API keys for that environment as well as new key creation and key rotation. A disabled or unconfigured Bitcoin RPC profile makes the environment unavailable. Live API access remains subject to each developer account's separate compliance approval.

### Infrastructure secrets remain deployment-managed

The administrator UI does not edit `.env`, arbitrary process environment variables, Bitcoin RPC credentials, LND macaroon files, TLS certificate paths or node endpoints. These are host-level infrastructure secrets and remain deployment-managed. The dashboard reports readiness and controls developer API environment availability without exposing those secrets. Testnet4 and Mainnet bindings cannot be reassigned in the dashboard.

This separation is intentional. Payment-provider API credentials belong to AFRIK's encrypted provider configuration and can be entered in the admin dashboard. Bitcoin Core and LND credentials grant infrastructure control and remain outside the web application.

## Required deployment

Apply the AFRIK migrations before using the new admin controls:

```bash
cd ~/production/afrik-wallet-core
php artisan migrate --force
php artisan optimize:clear
php artisan test --filter=AdminTransactionLimitPolicyApiTest
php artisan test --filter=DeveloperEnvironmentConfigurationApiTest
php artisan test
```

Then deploy the matching N9NE admin dashboard patch. N9NE remains database-free and does not run migrations. Its admin portal forwards configuration changes directly to AFRIK over the authenticated server-side API session.
