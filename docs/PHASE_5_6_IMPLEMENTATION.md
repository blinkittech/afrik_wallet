# Phase 5 and Phase 6 implementation notes

This document describes the Phase 5 and Phase 6 additions layered onto the AFRIK Core source. The authoritative phase requirements remain in `AFRIK Platform Completion`.

## Phase 5: shared compliance and transaction limits

### Transaction types and units

The shared limit engine uses these transaction types:

| Type | Meaning | Amount denomination |
|---|---|---|
| `btc_layer1_send` | Customer Bitcoin Layer 1 withdrawal | `SAT` |
| `lightning_send` | Customer outgoing Lightning payment | `SAT` |
| `btc_fiat_payout` | BTC-funded local-fiat payout | Country currency minor units, for example `XAF` |

Incoming BTC deposits and Lightning invoices are not charged against outgoing limits. They remain subject to separate inbound exposure and risk controls.

### Policy dimensions

A policy is selected by transaction type, KYC status (`unverified` or `verified`), denomination, and optionally country. A country-specific policy wins over the global policy. Only enabled policies whose effective dates include the current time are eligible.

Every amount is an integer. Do not send decimal BTC or decimal fiat values to the limit engine. BTC amounts are satoshis. Fiat amounts use the currency's minor unit. Policy limits must satisfy:

`single_limit <= daily_limit <= monthly_limit`

No numeric policy defaults are seeded by this patch. This is intentional. Administrators must set limits based on the approved compliance/risk policy before enabling the corresponding transaction type. The service fails closed when no matching policy exists.

### Admin policy API

The endpoints use the existing administrator permission boundary:

- `GET /api/admin/compliance/transaction-limits`
- `POST /api/admin/compliance/transaction-limits`
- `PATCH /api/admin/compliance/transaction-limits/{policy}`

Read access requires `payout_policy.read`. Changes require `payout_policy.manage`. Changes are written to the activity log with the administrator, policy ID, and before/after values.

Example policy request:

```json
{
  "transaction_type": "btc_layer1_send",
  "country_code": "CM",
  "kyc_status": "unverified",
  "denomination": "SAT",
  "single_limit": 250000,
  "daily_limit": 500000,
  "monthly_limit": 2000000,
  "is_enabled": true
}
```

The values above are illustrative only. They are not recommended production limits.

Create policies for every supported combination before enabling the matching outgoing flow. At minimum, configure both `verified` and `unverified` policies for each enabled type and denomination. Add country-specific overrides where required.

### Reservation lifecycle

The reservation service serializes reservation creation per customer by locking the customer row. It counts both reserved and consumed allowances in daily and monthly usage. Repeated calls with the same transaction type and reference are idempotent only when user, amount, and denomination match.

- Bitcoin Layer 1: reserve when the withdrawal is prepared, re-check eligibility at TOTP authorization, consume after the BTC debit journal posts, release after confirmed pre-broadcast failure, cancellation, or authorization expiry.
- Lightning: reserve when the outgoing payment is prepared, re-check eligibility at TOTP authorization, consume after the successful payment debit journal posts, release after a confirmed LND failure or an expired unapproved authorization.
- BTC-to-fiat: reserve during the compliance eligibility check before payout execution. Consume after provider settlement. Release after a confirmed failure/refund or after an authorized operator verifies that the provider did not accept the payout. Unknown provider outcomes remain reserved.

The existing country-specific unverified payout reservation remains in place during this compatibility patch so existing payout reconciliation behaviour is not silently removed. The shared reservation is applied to both verified and unverified customers.

### Important operating requirement

Before enabling any outgoing rail, configure the appropriate policies and verify that the rail's reservation is created and reaches the correct terminal state. Never release a reservation solely because a provider or node timed out.

## Phase 6: developer applications

### Ownership model

`User -> DeveloperAccount -> DeveloperApps -> App API Keys and App Webhooks`

A DeveloperAccount remains the identity and compliance boundary. Multiple apps belong to that account. App ownership is stored on API keys, webhooks, payment requests, and developer-created receiving addresses.

### Application endpoints

- `GET /api/developer/apps`
- `POST /api/developer/apps`
- `GET /api/developer/apps/{app}`
- `PATCH /api/developer/apps/{app}`
- `PATCH /api/developer/apps/{app}/status`
- `GET /api/developer/apps/{app}/usage`

Application status values are `active`, `inactive`, and `archived`. Archiving revokes the app's keys and disables its webhooks. An archived app cannot be reactivated; create a new app instead.

### App API keys

- `GET /api/developer/apps/{app}/keys`
- `POST /api/developer/apps/{app}/keys`
- `PATCH /api/developer/apps/{app}/keys/{key}`
- `POST /api/developer/apps/{app}/keys/{key}/rotate`
- `POST /api/developer/apps/{app}/keys/{key}/revoke`

Test keys are bound to the configured non-mainnet network. Live keys are bound to `main` and can only be created or rotated while the DeveloperAccount has explicit approved live compliance status. Secrets are hashed, returned once on creation/rotation, and never included in list responses. Key scopes and expiry are independently managed per app key.

### App webhooks

- `GET /api/developer/apps/{app}/webhooks`
- `POST /api/developer/apps/{app}/webhooks`
- `PATCH /api/developer/apps/{app}/webhooks/{webhook}`
- `POST /api/developer/apps/{app}/webhooks/{webhook}/toggle`
- `POST /api/developer/apps/{app}/webhooks/{webhook}/rotate-secret`
- `GET /api/developer/apps/{app}/webhooks/{webhook}/deliveries`
- `POST /api/developer/apps/{app}/webhooks/{webhook}/deliveries/{delivery}/retry`
- `DELETE /api/developer/apps/{app}/webhooks/{webhook}`

The app ID is validated against the authenticated DeveloperAccount. Webhook mutations and delivery history are scoped to the requested app. Manual retries preserve the original event ID and payload, reset the delivery attempt counter, and enqueue the existing delivery job.

Webhook signature verification uses the raw request body and the timestamp header:

```text
signed_payload = timestamp + "." + raw_request_body
expected_signature = HMAC-SHA256(signed_payload, webhook_signing_secret)
```

Headers:

- `AFRIK-Webhook-ID`
- `AFRIK-Webhook-Type`
- `AFRIK-Webhook-Network`
- `AFRIK-Webhook-Timestamp`
- `AFRIK-Webhook-Signature` with the `v1=` prefix

Compare the received signature to the locally calculated signature using a constant-time comparison. Reject stale timestamps according to the integration's replay window and deduplicate using `AFRIK-Webhook-ID`.

### App resource isolation

App-bound payment requests and dedicated receiving addresses retain their originating app ID. Developer Lightning payments and BTC/fiat payouts retain app identity in their developer API metadata. App-bound webhook dispatch is filtered to the originating app. Developer API request history for a key is key-scoped, while the developer portal app usage endpoint aggregates all keys belonging to that app.

Legacy account-level keys and webhooks remain supported for backwards compatibility. They are not automatically attached to a newly created app.

## Installation

This is an overlay patch. It does not replace the project or alter `.env` files.

1. Back up the project and database.
2. Extract the patch ZIP into the Laravel project root, preserving the `app/`, `database/`, `routes/`, `tests/`, and `docs/` directories.
3. Confirm the project uses PostgreSQL. The app-specific payment-request uniqueness migration uses PostgreSQL partial unique indexes.
4. Install the exact locked Composer dependencies if `vendor/` is absent:

   ```bash
   composer install --no-interaction --prefer-dist
   ```

5. Run migrations against a local development database first:

   ```bash
   php artisan migrate
   ```

6. Configure transaction limit policies through the authenticated Admin API before testing outgoing sends or payouts.
7. Run focused tests, then the full suite, only in an isolated test database:

   ```bash
   php artisan test --filter=SharedTransactionLimitServiceTest
   php artisan test --filter=DeveloperAppManagementTest
   php artisan test
   ```

8. Verify the new API routes:

   ```bash
   php artisan route:list --path=api/developer/apps
   php artisan route:list --path=api/admin/compliance/transaction-limits
   ```

Do not run migrations or the full test suite against the production VPS as part of installation. Prepare a separate reviewed backup, deployment, and rollback plan before production deployment.

## Verification status

PHP syntax checks and ZIP integrity checks are performed when the patch is assembled. Runtime PHPUnit verification requires the project's Composer dependencies and a PostgreSQL test database. Do not treat a syntax-only result as phase acceptance. Phase 5 and Phase 6 remain pending until the focused tests, complete regression suite, and the API-level acceptance checks in the platform guide pass.

## Acceptance gaps that must be closed before marking either phase complete

- The existing suspicious-activity and manual-review workflow is payout-focused. This patch does not yet provide one shared risk-decision/manual-review workflow for Layer 1 and Lightning sends. The platform guide requires those decisions to be consistent across customer and developer operations.
- The source has no separate customer account-status field. This patch blocks KYC profiles in suspended/revoked states and preserves DeveloperAccount suspension checks, but a distinct customer account restriction state is not introduced here.
- The guide calls for inbound exposure/risk controls to be defined separately. The shared outgoing allowance engine deliberately does not impose outgoing limits on receiving transactions, but it does not introduce a new inbound exposure policy.
- The authenticated developer wallet balance remains the account-level BTC balance because custody and ledger ownership remain with the user account. App-owned addresses, deposits, withdrawals, Lightning records, payment requests, and fiat payout records are scoped to the originating app. The balance endpoint is therefore shared across apps and should only be granted with the `wallet:read` scope to integrations that are permitted to see the account-level balance.
- The full PHPUnit suite and database migrations have not been executed in this build environment. PHP syntax checks alone do not establish runtime correctness. Run all focused and regression tests against an isolated PostgreSQL test database before phase acceptance.
