# AFRIK multi-market payout foundation patch

## Source baseline

Built against `afrik-wallet-core(20261219-064442).zip` with the previously deployed middleware provider-configuration release. The deployed baseline reported by the user passed **511 tests and 3,527 assertions** before this incremental patch.

This patch must be installed after the provider-configuration patch. Its installer checks for the encrypted provider settings model, configurable provider contract, canonical payout transaction model and canonical middleware execution boundary.

## What this release adds

- A code-owned country/currency/payout-rail market registry.
- Dynamic corridor discovery from market configuration, approved FX rates and enabled provider capabilities.
- Currency minor-unit precision from zero to three decimal places.
- Market-specific recipient field schemas and validation.
- Multi-currency integer quote calculations using BTC/USD and approved USD-to-fiat rates.
- Currency-generic pricing snapshots for canonical payout history.
- Structured recipient details passed to provider quote and submit adapters.
- A generic canonical quote API that uses `PayoutTransaction` for all configured corridors.
- Updated API, provider integration, user API, readiness and multi-market onboarding documentation.
- Feature tests for a future Nigeria/NGN bank-transfer corridor using a test adapter.

## Current production availability

The shipped production configuration still enables only the existing Cameroon/XAF/Mobile Money/CamPay corridor. The Nigeria/NGN bank-transfer test is an isolated test fixture. It is not a production provider or market activation.

Additional countries require:
1. A code-owned market definition.
2. An approved FX rate.
3. A reviewed provider adapter explicitly registered in code.
4. Provider credentials and a deployment kill switch.
5. Provider catalogue synchronization and explicit administrator approval.
6. Country/currency KYC, compliance policy, limits and risk configuration.
7. Sandbox webhook, settlement, failure, timeout and reconciliation tests.

The legacy `/api/mobile-money/*` flow remains for backwards compatibility. New markets use `/api/payout-corridors` and `/api/payouts/*`.

## Financial and architectural boundaries preserved

- No Bitcoin wallet core or Lightning wallet core implementation was changed.
- No ledger schema, wallet balance, reservation or settlement code was changed.
- All local-fiat provider submissions remain inside Middleware.
- Canonical payout execution still uses the existing core authorization, ledger debit, settlement/refund and reconciliation boundaries.
- Provider/database configuration cannot add capabilities not declared by a reviewed code adapter.
- Missing market configuration, provider approval or FX rates fail closed.
- No database migration is required.

## FX configuration

`FIAT_EXCHANGE_RATES_JSON` accepts an ISO currency-keyed JSON object. Rates are milli-units of the currency's major unit per USD.

Example:

```dotenv
FIAT_EXCHANGE_RATES_JSON='{"NGN":{"rate_milli":1500000,"source":"operator_approved_usd_ngn"}}'
```

The existing `USD_XAF_ADMIN_RATE_MILLI` remains supported for XAF. No public FX fallback is used.

## Deployment

```bash
cd ~/production

mkdir -p afrik-multi-market-payout-foundation

unzip -o afrik-multi-market-payout-foundation-patch.zip \
  -d afrik-multi-market-payout-foundation

bash ~/production/afrik-multi-market-payout-foundation/install-afrik-multi-market-payout-foundation.sh \
  ~/production/afrik-wallet-core

cd ~/production/afrik-wallet-core

php artisan optimize:clear

php artisan test --filter=MultiMarketPayoutFoundationTest

php artisan test
```

Backups are stored under:

```text
storage/app/private/afrik-patch-backups/multi-market-payouts-<UTC timestamp>/
```

## Verification performed for this patch

- All **437 PHP files** in the patched source tree passed `php -l`.
- Installer shell syntax and backup/copy behavior are checked separately before release.
- The current N9NE contract patch adds server-side payout history filters and requires a caller-supplied UUID idempotency key for quote creation.
- Added regression coverage for payout filters and missing idempotency keys.
- PHP syntax checks are run on all changed PHP files. The source archive does not include `vendor/`, so the PHPUnit suite cannot be executed in this build environment. The previously reported 514 passing tests apply to the multi-market baseline before this N9NE contract patch. Run the focused and full suites after installation.

## N9NE customer API contract

The canonical customer payout API includes live corridor discovery, idempotent quote creation, TOTP authorization, payout history filters and payout detail/status retrieval. See:

- `docs/N9NE_INTEGRATION.md` for the complete N9NE customer portal integration guide, request/response examples, status handling and security requirements.
- `docs/openapi-n9ne-payouts.yaml` for an OpenAPI 3.1 description of the canonical payout endpoints.
- `docs/API_REFERENCE.md` for the complete AFRIK API route inventory.

N9NE must display only corridors returned by `GET /api/payout-corridors`. The current production corridor remains Cameroon/XAF through CamPay.
