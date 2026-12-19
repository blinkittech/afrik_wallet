# AFRIK Plug-and-Play API Configuration, Phase 2

Baseline: `afrik-wallet-core(20261219-105302).zip` plus the Phase 1 configuration patch. The production server reported 558 passing tests and 3,813 assertions after Phase 1.

## Implemented in this increment

- Added `PayoutProviderEnvironmentSchema`, an adapter-owned safe schema for environment-specific endpoint and setting fields.
- Added `PayoutProviderEnvironmentTester`, a contract for explicit, read-only provider connectivity verification.
- CamPay and Graph now publish their environment configuration schemas.
- Environment writes are validated against the selected adapter schema. Unknown setting names are rejected.
- Environment activation checks adapter-declared required fields and environment-specific constraints.
- Provider environment settings remain encrypted through `PayoutProviderEnvironment` and responses expose only configured field names.
- Added `POST /api/admin/payment-providers/{providerIdentifier}/environment/test` for explicit sandbox/production verification.
- CamPay runtime now resolves environment-specific base URL and credentials first. Existing provider-level and deployment credentials remain a backwards-compatibility fallback for installations not yet migrated.
- CamPay verification performs an authenticated balance request. Graph verification reads the bank directory in the selected environment.
- Provider-specific `.env enabled` switches are no longer required for normal activation. Optional `FIAT_PAYOUTS_ENABLED` remains the global deployment kill switch. Optional `FIAT_PAYOUT_DISABLED_PROVIDERS=campay,graph` provides a provider-neutral emergency denylist.
- Country and currency/rail upserts now validate selected adapters against registered country, currency and rail capabilities, and write audit records.
- Country, currency/rail, rate and provider-environment configuration changes are audited.

## New or expanded admin API operations

- `GET /api/admin/payment-providers` now returns adapter environment schemas, safe configured-field status and diagnostics.
- `PATCH /api/admin/payment-providers/{providerIdentifier}` updates adapter activation, default routing, provider capability narrowing and legacy credential metadata.
- `PUT /api/admin/payment-providers/{providerIdentifier}/environment` creates or updates sandbox/production settings using the adapter schema.
- `POST /api/admin/payment-providers/{providerIdentifier}/environment/test` verifies the saved selected environment without submitting a payout.
- `GET /api/admin/payout-markets` lists country, currency, rail and active rate configuration.
- `PUT /api/admin/payout-markets` creates or updates a country market.
- `PUT /api/admin/payout-markets/currencies` creates or updates an adapter-backed currency/rail corridor.
- Existing disable and rate endpoints remain available.

## Remaining acceptance work

This is not the final no-hardcoding or plug-and-play acceptance. The following must still be completed and tested before building the admin UI and integrating N9NE:

1. Remove the static `middleware.markets` catalogue and its fallback from `PayoutMarketRegistry`; migrate existing CM/NG corridor records to database-backed markets first.
2. Replace remaining CM/XAF and currency-map assumptions in KYC, risk, quote, runtime settings, customer limits and legacy BTC mobile-money compatibility flows with country/corridor configuration lookups.
3. Move adapter capability metadata and recipient schemas into adapter-owned contracts, then expose them consistently to the admin portal. Admin configuration must be able to narrow but never invent executable capabilities.
4. Finish environment-pinned CamPay submission, reconciliation and webhook verification, including the case where sandbox and production are both enabled and callbacks arrive after an environment switch.
5. Add generic adapter lifecycle operations for onboarding, environment deactivation, credential rotation, webhook setup and diagnostics.
6. Complete API CRUD for country metadata, currencies, corridors, recipient schemas, fees, limits, routing priorities and rate history, including full audit coverage.
7. Verify real sandbox credentials against each provider. Tests with HTTP fakes are regression coverage, not proof of live provider connectivity.
8. Run the targeted tests and full suite on the AFRIK server. The build container's PHP CLI lacks `dom`, `mbstring` and `xmlwriter`, so PHPUnit cannot be run here.

## Security boundaries

- Provider credentials are write-only in API responses and encrypted at rest.
- Adapter schemas describe allowed fields, types, enums and activation requirements. Unknown fields are rejected.
- Provider activation requires a registered adapter and database approval. The global deployment kill switch and optional emergency provider kill switches remain authoritative.
- Environment verification is read-only and does not create a payout.
- A provider adapter still requires reviewed implementation code. Once installed, operational configuration should be managed through AFRIK Admin without editing application code.
