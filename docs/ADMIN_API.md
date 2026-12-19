# Administrator API

Administrator access is an additional capability on the existing `User` identity. It does not introduce a separate administrator identity or replace bearer authentication.

Every endpoint requires:

- A valid, unexpired user bearer token.
- Verified email, completed profile, and enabled 2FA.
- `users.is_admin = true`.

The API returns JSON errors. There are no administrator browser routes or views.

## Bootstrap administrator access

A trusted server operator grants the first administrator through the CLI after verifying the account UUID:

```bash
php artisan afrik:admin:grant USER_UUID
```

In production, the command requires `--force` after the operator has independently verified the UUID and approval:

```bash
php artisan afrik:admin:grant USER_UUID --force
```

Revoke administrator capability:

```bash
php artisan afrik:admin:grant USER_UUID --revoke --force
```

The command changes only `users.is_admin` and records an activity log event. There is no HTTP endpoint that can grant administrator capability.

## Users

| Method | Endpoint | Purpose |
|---|---|---|
| `GET` | `/api/admin/users` | List users |
| `GET` | `/api/admin/users/{user_uuid}` | Read user profile, wallet summaries, recent on-chain transactions, payouts, and Developer Mode status |

List filters:

- `q`: UUID, name, or email search.
- `verified`: `yes` or `no`.
- `two_factor`: `yes` or `no`.
- `admin`: `yes` or `no`.
- `per_page`: 1 to 50.

The API does not expose password hashes, bearer token hashes, 2FA secrets, or recovery-code hashes.

## Activity logs

| Method | Endpoint | Purpose |
|---|---|---|
| `GET` | `/api/admin/activity-logs` | Search activity logs |
| `GET` | `/api/admin/activity-logs/{id}` | Read an activity log entry |

Filters include `q`, `event`, `user_id` (UUID), `ip_address`, `from`, `to`, and `per_page`. Sensitive metadata keys are redacted in detail responses.

## Developer live compliance review

| Method | Endpoint | Purpose |
|---|---|---|
| `GET` | `/api/admin/developer/compliance/applications` | List applications |
| `GET` | `/api/admin/developer/compliance/applications/{id}` | Read application, applicant, and document details |
| `POST` | `/api/admin/developer/compliance/applications/{id}/start-review` | Move a submitted application into review |
| `POST` | `/api/admin/developer/compliance/applications/{id}/request-information` | Request additional information |
| `POST` | `/api/admin/developer/compliance/applications/{id}/approve` | Approve live API access |
| `POST` | `/api/admin/developer/compliance/applications/{id}/reject` | Reject live API access |
| `POST` | `/api/admin/developer/compliance/applications/{id}/documents/{document_id}/review` | Accept or reject a document |
| `GET` | `/api/admin/developer/compliance/applications/{id}/documents/{document_id}/download` | Download a private document |

Approval rules:

- Only submitted or under-review applications can be approved.
- The Developer Mode account must be active.
- The latest uploaded document of each type must not be pending or rejected.
- A replacement document supersedes an older upload of the same type.
- Approval updates both the application and `developer_accounts.live_access_status` in one transaction.
- The administrator UUID is recorded in `reviewed_by` and `live_reviewed_by`.
- Rejection never grants live access.

Request additional information payload:

```json
{ "request": "Please provide the requested business and source-of-funds evidence." }
```

Approval payload:

```json
{ "review_notes": "Business registration and supporting evidence reviewed." }
```

Rejection payload:

```json
{
  "rejection_reason": "The submitted business information could not be verified.",
  "review_notes": "The supporting registration details did not match."
}
```

Document review payload:

```json
{
  "verification_status": "accepted",
  "review_notes": "Document is legible and details match the application."
}
```

A rejected document requires `review_notes`.

## IP blocks

| Method | Endpoint | Purpose |
|---|---|---|
| `GET` | `/api/admin/ip-blocks` | List and filter IP blocks |
| `POST` | `/api/admin/ip-blocks` | Create an IP block |
| `POST` | `/api/admin/ip-blocks/{id}/toggle` | Enable or disable an IP block |
| `DELETE` | `/api/admin/ip-blocks/{id}` | Delete an IP block |

Create payload:

```json
{
  "ip_address": "203.0.113.10",
  "reason": "Repeated unauthorized access attempts",
  "duration": "7_days"
}
```

`duration` supports `permanent`, `24_hours`, `7_days`, and `30_days`. Blocking the current administrator IP requires `confirm_self_block: true`. This may block the administrator's next request from that address.

All review, user administration reads, activity-log access, and IP-block changes are authenticated and audited where applicable. Never expose admin bearer tokens or use an admin account for ordinary API integration.

## Operational health

All endpoints below require an authenticated, active administrator account:

- `GET /api/admin/system/health`: safe configuration and scheduler/database status, without probing external nodes.
- `POST /api/admin/system/diagnostics`: read-only Bitcoin Core and local LND diagnostics. This endpoint never submits transactions or provider payouts.

CamPay status reflects adapter registration and credential presence only. It does not claim that the provider API is reachable.



## Payout provider catalogue

The provider catalogue is managed by Middleware and requires the route-specific permissions `providers.read` and `providers.manage`.

- `GET /api/admin/payment-providers` lists code-registered providers, configured and adapter-supported countries/currencies/operators, payout rails, activation/default state, and safe credential-presence indicators.
- `PATCH /api/admin/payment-providers/{providerIdentifier}` updates activation, default routing, corridor narrowing, and supported encrypted credentials.

For the currently registered CamPay adapter, the configurable credential keys are `token`, `username`, `password`, and `webhook_key`. The endpoint never returns secret values. The encrypted settings are read by the CamPay middleware API client, with existing deployment credentials retained as fallback. Only code-registered adapters can be configured, and their database corridor settings cannot exceed capabilities declared by the adapter.

See [Provider integration and self-hosted configuration](PROVIDER_INTEGRATION.md) for exact request examples, deployment switches, and adapter onboarding requirements.

## Roles and permissions

All administrator routes retain the existing user bearer-token, account-readiness, 2FA and `users.is_admin` checks. Phase F adds route-specific permission checks.

Built-in roles:
- `super_admin`: all permissions, including role management.
- `administrator`: broad operational permissions, excluding role management.
- `operations`: payout operations and operational diagnostics.
- `compliance_officer`: KYC, Developer live-access, payout policy and risk review.
- `support`: read-only user and payout support.
- `auditor`: read-only operational, payout and compliance visibility.

The `roles.manage` permission is reserved to the built-in `super_admin` role. Built-in roles cannot be edited or deleted. Custom roles can be created with permissions from the code-seeded permission catalogue, excluding `roles.manage`.

Endpoints:
- `GET /api/admin/me/permissions`
- `GET /api/admin/roles`
- `GET /api/admin/roles/{role}`
- `GET /api/admin/permissions`
- `POST /api/admin/roles`
- `PATCH /api/admin/roles/{role}`
- `DELETE /api/admin/roles/{role}`
- `GET /api/admin/users/{uuid}/roles`
- `PUT /api/admin/users/{uuid}/roles`

Only super administrators can create, update, delete, or assign roles. Every write requires a reason and creates an activity log. A target account must have verified email, completed profile and enabled 2FA before administrator roles can be assigned. The last super administrator cannot be removed, and self-removal of the super-admin role is blocked.

Existing `is_admin=true` users receive the `administrator` role in the Phase F migration. They are not automatically promoted to `super_admin`.

Bootstrap or promote a super administrator only through the controlled CLI after verifying the user's UUID and readiness:

```bash
php artisan afrik:admin:role USER_UUID super_admin --force
```

See [API route security matrix](API_ROUTE_SECURITY_MATRIX.md) for route-level permission requirements.

## Platform reporting and financial ledger

The platform reporting API is read-only. It is sourced from AFRIK's persisted customer records and posted, balanced ledger journals. It does not calculate custody from customer wallet snapshots, and it does not mutate wallet or ledger state.

| Method | Endpoint | Permission | Purpose |
|---|---|---|---|
| `GET` | `/api/admin/dashboard` | `dashboard.read` | Platform counts, payout status counts and ledger balance summaries |
| `GET` | `/api/admin/ledger/balances` | `ledger.read` | Posted ledger balances grouped by account type, asset and network |
| `GET` | `/api/admin/ledger/transactions` | `ledger.read` | Search and paginate posted global ledger journals |
| `GET` | `/api/admin/ledger/transactions/{id}` | `ledger.read` | Inspect a posted journal and its debit/credit entries |

Ledger transaction filters: `reference` (partial match), `type`, `asset`, `network`, `user_id` (UUID), `from`, `to`, and `per_page` (1 to 100). Unposted journals are not returned. Entries are shown in integer minor units, BTC amounts are sats. Account balances use normal-balance signs: debit-normal accounts are debits minus credits, credit-normal accounts are credits minus debits. The response includes the raw debit and credit totals as well as the normal balance.

The dashboard distinguishes customer count from administrator count. `ledger_balances` are posted journal balances, not a claim about Bitcoin Core or LND hot-wallet balances. Use the node operations endpoints for node-reported balances.

## Bitcoin and Lightning operations snapshots

| Method | Endpoint | Permission | Purpose |
|---|---|---|---|
| `GET` | `/api/admin/operations/bitcoin` | `bitcoin.operations.read` | Read-only Bitcoin Core chain, network and wallet snapshot |
| `GET` | `/api/admin/operations/lightning` | `lightning.operations.read` | Read-only LND identity, sync, wallet balance, channel balance and channel inventory |

These endpoints never broadcast a Bitcoin transaction, submit a Lightning payment, create or cancel an invoice, or modify a channel. Node errors return sanitized 503 responses. Private keys, macaroons, TLS material, RPC credentials and raw node configuration are never returned. Bitcoin wallet balances are returned as decimal BTC strings to preserve precision. Lightning balances are integer sats.

The `ledger.read`, `bitcoin.operations.read` and `lightning.operations.read` permissions are added by the platform reporting migration and granted to the built-in super administrator, administrator, operations and auditor roles. Custom roles must be explicitly granted these permissions by a super administrator.

### Market, currency and provider environment configuration

| Method | Endpoint | Permission | Purpose |
|---|---|---|---|
| `GET` | `/api/admin/payout-markets` | `providers.read` | Read market, currency, rail and active FX-rate configuration |
| `PUT` | `/api/admin/payout-markets` | `providers.manage` | Create/update a country market and enablement |
| `PUT` | `/api/admin/payout-markets/currencies` | `providers.manage` | Configure currency, precision, rail, recipient schema and adapter |
| `POST` | `/api/admin/payout-markets/rates` | `providers.manage` | Add an effective-dated USD-to-currency rate and percentage/fixed charges |
| `PUT` | `/api/admin/payment-providers/{providerIdentifier}/environment` | `providers.manage` | Save an encrypted provider sandbox or production environment |

Provider environment secrets are write-only. The response reports configured field names, never values. Graph has separate sandbox and production settings, including API key, signing secret/token/mode, source account, source type, webhook secret and callback URL. A payout pins its environment before the first provider request, and reconciliation must use that pinned environment. Do not switch a live provider to production until its credential isolation, timeout recovery, fee treatment and mismatch/reconciliation gates have been accepted.
