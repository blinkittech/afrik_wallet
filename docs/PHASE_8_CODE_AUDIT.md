# Phase 8, code-level settings API audit and implementation record

Baseline: `afrik-wallet-core(20261215-092832).zip`. This report is based on PHP source, routes, migrations and feature tests, not earlier Markdown completion claims.

## Customer settings

| Requirement | Existing API / implementation | Result |
|---|---|---|
| Profile settings | `GET /api/auth/me`, `PUT /api/auth/profile` | Existing, audit now records before/after profile values. |
| Security settings | `GET /api/auth/me`, `POST /api/auth/password/change` | Existing, `/me` now includes 2FA state, enabled timestamp, remaining recovery-code count and password-change timestamp. Password secrets are never audited. |
| 2FA settings | `GET /api/auth/me`, setup, confirm, recovery-code regeneration and disable routes | Existing, state transitions are audited without secrets. |
| KYC status | `GET /api/kyc` | Existing. |
| Transaction limits and eligibility | Shared engine existed, customer read API did not | Added `GET /api/settings/transaction-limits`, read-only and reservation-free. |
| Wallet/network settings | Wallet endpoint omitted network when no wallet row existed | `GET /api/wallet` now reports Bitcoin and Lightning network context even before wallet provisioning. |
| Wallet and network | `GET /api/wallet`, balance and transactions | Existing, wallet response now includes Bitcoin and Lightning network even before wallet provisioning. |
| Notification preferences | Transactional email/outbox exists, no preference model or supported channels/settings exist | Not implemented because there is no existing preference capability to expose. |

## Developer settings

| Requirement | Existing API / implementation | Result |
|---|---|---|
| Application management | `/api/developer/apps` | Existing. |
| API key management | Account and app-scoped key endpoints | Existing. |
| Webhook management | Account and app-scoped webhook endpoints | Existing. |
| Scopes and permissions | App-scoped key create/update, fixed allowlist duplicated in two controllers | Consolidated into `DeveloperApiScopeCatalog`; added `GET /api/developer/scopes` for portal scope labels/descriptions. |
| Environment selection | App-scoped key creation accepts `test` or `live`; live requires approved compliance | Existing, deployment network remains a hard ceiling. |
| API usage and request history | App usage and API v1 monitoring endpoints | Existing. |
| Live access and compliance status | Developer account and compliance endpoints | Existing. |
| Change audit | Some developer app, key, webhook and live-access decision logs lacked before/after values | Corrected for mutable application, key-scope/expiry, webhook settings and live-access compliance decisions. Secret material is never logged. |

## Administrator configuration

| Requirement | Existing API / implementation | Result |
|---|---|---|
| Country policies | Country payout compliance policy GET/PUT | Existing, audit now records before/after. |
| Verified/unverified transaction limits | Transaction limit policy GET/POST/PATCH | Existing, create audit now records before/after (`null` to created values); update already did. |
| Provider activation/deactivation | Provider GET/PATCH | Existing. |
| Provider routing | DB catalogue stored route arrays, but registry did not consume them and no API updated them | Corrected. Admin can narrow routes to code-registered adapter capabilities; registry enforces the configured subset. |
| Risk controls | Risk threshold was deployment-config-only | Added the active Cameroon XAF manual-review threshold to the existing runtime-settings allowlist. |
| Compliance settings | Country KYC and transaction limit APIs | Existing. |
| System health/diagnostics | `/api/admin/system/health`, `/api/admin/system/diagnostics` | Existing. |
| Audit logs | `/api/admin/activity-logs` | Existing. |
| Runtime setting audit | Old values were not recorded | Corrected, records before/after and actor/reason. Queue workers refresh DB-backed settings before each job. |

## Safety boundaries

- Deployment secrets, Bitcoin/Lightning network identity, global payout kill switches, broadcast enablement and execution holds remain deployment-managed. They are reported by the settings API but are not API-editable.
- Provider routing is an intersection of administrator-selected routes and the code-registered adapter's actual capabilities. API configuration cannot add an unsupported country, currency or operator. Rails remain code-owned because the provider catalogue has no rail field and adapters declare rail capabilities in code.
- Live developer access remains gated by administrator-approved compliance.
- Customer transaction limit snapshots are informational only. Transaction preparation and authorization continue to recheck current policy, balance, risk and security conditions. The endpoint never creates a reservation.
- Notification preferences are explicitly unsupported in the current code. No duplicate preferences table or notification settings service was introduced.

## Duplicate class correction

The byte-identical duplicate `app/Services/Bitcoin/LegacyPayoutCanonicalSynchronizer.php` is removed. The canonical PSR-4 class remains at `app/Services/Bitcoin/Payouts/LegacyPayoutCanonicalSynchronizer.php`, matching the observer import.
