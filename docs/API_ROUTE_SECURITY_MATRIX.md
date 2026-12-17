# API route and authorization matrix

The route definitions are in `routes/api.php`. This matrix records the intended security boundary for the current source.

## Public identity routes

| Route | Access control |
|---|---|
| `POST /api/auth/register` | Public, throttled |
| `POST /api/auth/login` | Public, throttled |
| `POST /api/auth/password/forgot` | Public, throttled |
| `POST /api/auth/password/reset` | Public, throttled |
| `GET /api/auth/email/verify/{uuid}/{hash}` | Signed URL, throttled |
| `POST /api/auth/two-factor/challenge` | Short-lived challenge token, throttled |

## Customer bearer-token routes

All authenticated customer routes require the existing User bearer token. Wallet and payment routes additionally require verified email, completed profile, enabled 2FA, and route-specific business authorization.

- `/api/auth/*`: account, profile, KYC, password, email, and 2FA management.
- `/api/activity`: authenticated user's own activity.
- `/api/wallet*`, `/api/transactions`, `/api/bitcoin/deposits*`: customer wallet, Layer 1 deposit history/detail, and transaction history.
- `/api/bitcoin/payouts*`: prepare, inspect, TOTP-authorize, and cancel before execution.
- `/api/lightning/*`: create/inspect invoices and prepare, TOTP-authorize, refresh, or cancel Lightning payments.
- `/api/mobile-money/*`: quote, inspect, and authorize Cameroon BTC-to-XAF transfers.

Customer routes never accept a provider identifier as a routing instruction.

## Developer account management

`/api/developer/*` requires the existing User bearer token, account readiness, and the active Developer Mode capability where key issuance or Developer API operations require it.

The user API manages API keys, webhook endpoints, compliance applications, and private compliance documents. API secrets and webhook signing secrets are returned only at creation or rotation.

## Developer API v1

Every `/api/v1/*` route uses:

1. `EnsureDeveloperApiKey`
2. `LogDeveloperApiRequest`
3. Endpoint-specific `EnsureDeveloperApiScope`, except `/api/v1/me`, which returns the authenticated key/account context.

| Scope | Current route purpose |
|---|---|
| `wallet:read` | Wallet and balance reads |
| `wallet:receive` | Generate/return a receiving address |
| `transactions:read` | Transaction history |
| `deposits:read` | Deposit history and detail |
| `requests:read` | Payment request monitoring |
| `usage:read` | API usage monitoring |
| `payment_requests:read` | Read developer payment requests |
| `payment_requests:write` | Create developer payment requests |
| `payouts:read` | Read Bitcoin payouts |
| `payouts:write` | Prepare and authorize Bitcoin payouts |
| `lightning:read` | Lightning status, balances, and payment reads |
| `lightning:receive` | Create/cancel incoming invoices |
| `lightning:pay` | Prepare and authorize outgoing Lightning payments |
| `mobile_money:quote` | Create supported Cameroon Mobile Money quotes |
| `mobile_money:read` | Read Mobile Money payout/request status |
| `mobile_money:authorize` | Authorize an eligible Mobile Money payout |

Mainnet keys additionally require an active Developer Mode account and current explicit live-compliance approval. A key's network must match the configured Bitcoin network. A scope is not a substitute for user authorization, TOTP, compliance, payout gates, or available-balance checks.

## Administrator routes

`/api/admin/*` requires:

1. Existing User bearer-token authentication.
2. Account readiness.
3. `EnsureAdminUser`.
4. Route-specific `EnsureAdminPermission` checks for least-privilege authorization.

Administrator access is separate from Developer Mode and Developer API keys. Provider activation/default routing, compliance review, KYC review, payout risk decisions, canonical payout inspection, exceptional payout reconciliation actions, activity-log access, user administration, and IP-block management are administrator operations.

Canonical payout administration routes:

| Route | Purpose | Additional safety |
|---|---|---|
| `GET /api/admin/payout-transactions` | Filter and paginate canonical payout records | Read-only; raw provider payloads excluded |
| `GET /api/admin/payout-transactions/{payout}` | Inspect canonical quote, recipient, funding, provider, ledger, reservation, and legacy projection | Read-only |
| `POST /api/admin/payout-transactions/{payout}/provider-reference` | Link a manually verified provider reference | Explicit verification confirmation, immutable provider assignment, locked canonical/legacy records, no submission |
| `POST /api/admin/payout-transactions/{payout}/release-unknown-reservation` | Release a stale unknown reservation after provider absence verification | Explicit confirmation, 15-minute minimum age, no provider reference, no posted BTC debit, audited reason |
| `POST /api/admin/payout-transactions/{payout}/reconcile` | Request one provider status lookup | Existing reference required; calls status reconciliation only, never provider submission |

These operator actions are individually throttled and activity-logged with the acting administrator. See `docs/PHASE_D_ADMIN_PAYOUT_OPERATIONS.md` for request bodies and invariants.

## Provider callbacks

`POST /api/webhooks/{providerIdentifier}/btc-mobile-money` is public by design. The Middleware adapter must authenticate the provider callback, normalize it, and verify the callback against the assigned provider and immutable payout data before settlement.

Do not add a provider callback route without implementing its signature verification, event normalization, duplicate handling, and reconciliation semantics.

## Route verification

The `LayerBoundaryTest` checks that every Developer API v1 route except `/api/v1/me` declares a scope. New routes must include feature tests for authentication, scope/role denial, ownership isolation, idempotency, and financial authorization as applicable.

| `GET /api/admin/system/health` | User API token + active account + administrator | Read-only operational status |
| `POST /api/admin/system/diagnostics` | User API token + active account + administrator | Read-only local node diagnostics |


## Runtime settings administration

| Route | Purpose | Additional safety |
|---|---|---|
| `GET /api/admin/settings` | Read approved runtime business settings and deployment-control status | Secrets omitted; deployment controls are explicitly read-only |
| `PATCH /api/admin/settings` | Update approved runtime business settings | Code allowlist, integer bounds, required reason, transaction, audit log, throttled |

Runtime-editable settings cover Bitcoin deposit/payout policy, Lightning amount/fee/expiry limits, and the existing BTC-to-XAF payout quote, fee, amount, and funding-confirmation policy. Bitcoin node identity and credentials, Lightning node identity and credentials, payout execution/broadcast/hold switches, global fiat payout gate, provider credentials, adapter registration, and corridor activation are deployment-controlled and cannot be changed through this API. See `PHASE-E-SETTINGS-API.md`.


## Administrator roles and permissions, Phase F

The administrator capability remains an additional flag on the existing User identity. Each administrator route now requires a named permission in addition to the existing bearer-token, account-readiness and administrator checks.

| Permission group | Representative permissions | Route coverage |
|---|---|---|
| Users | `users.read` | User list and detail |
| Payouts | `payouts.read`, `payouts.operate` | Canonical payout reads and audited operator actions |
| Providers | `providers.read`, `providers.manage` | Provider catalogue and configuration |
| Settings | `settings.read`, `settings.manage` | Runtime settings read/update |
| Compliance | `kyc.*`, `developer_compliance.*`, `payout_policy.*`, `payout_risk.*` | Customer KYC, Developer live access, country policy and risk decisions |
| Operations | `system.health.read`, `system.diagnostics.run` | Read-only health and diagnostics |
| Security | `ip_blocks.read`, `ip_blocks.manage` | IP block management |
| Audit | `activity_logs.read` | Activity log search and detail |
| Access control | `roles.read`, `roles.manage` | Role and permission catalogue, role assignment |

Built-in roles are `super_admin`, `administrator`, `operations`, `compliance_officer`, `support`, and `auditor`. The `roles.manage` permission is reserved for the built-in `super_admin` role. Existing administrators are migrated to `administrator`, preserving broad operational access without automatically granting super-admin authority.

Role assignment is available only to a super administrator through the admin API or the controlled CLI. The last super administrator cannot be removed. All role changes are audited. See `docs/PHASE_F_ADMIN_ROLES_PERMISSIONS.md`.

## Unified outgoing risk review

| Route | Purpose | Additional safety |
|---|---|---|
| `GET /api/admin/compliance/risk-assessments` | List pending, cleared, blocked, expired and cancelled risk assessments across BTC L1, Lightning and fiat payouts | Requires `payout_risk.read`; pagination and status validation; provider secrets are not exposed |
| `GET /api/admin/compliance/risk-assessments/{assessment}` | Inspect the associated outgoing transaction and explainable risk reasons | Requires `payout_risk.read`; returns only safe transaction fields |
| `POST /api/admin/compliance/risk-assessments/{assessment}/decision` | Clear or block a pending manual review | Requires `payout_risk.review`; reason required; subject-user and assessment rows locked; action audited; clear restores only a still-valid pre-authorization record; block releases unused allowance |

The legacy `/api/admin/compliance/payout-risk-assessments` routes remain available as compatibility aliases. Risk thresholds and hourly velocity settings are available through the existing audited Runtime Settings API where explicitly allowlisted.
