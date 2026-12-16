# Phase 8 Settings API Reference

All endpoints below are backend APIs. The portal frontend was not included in the December 15 backend archive and must be reviewed separately when supplied.

Authenticated customer and developer-management endpoints use the existing customer bearer token. Administrator endpoints additionally require administrator role and the relevant `admin.permission:*` permission.

## Customer portal

| Portal section | API | Method | Notes |
|---|---|---|---|
| Profile | `/api/auth/me` | GET | Returns account identity and profile. |
| Profile | `/api/auth/profile` | PUT | Updates name, phone and profile address/location fields. |
| Security | `/api/auth/me` | GET | `security` reports 2FA state, enabled timestamp, remaining recovery-code count and password-change timestamp. |
| Password | `/api/auth/password/change` | POST | Requires current password and confirmed new password. |
| 2FA | `/api/auth/two-factor/setup` | POST | Starts authenticator enrollment. Secret is returned only to the authenticated user, never written to audit metadata. |
| 2FA | `/api/auth/two-factor/confirm` | POST | Confirms TOTP enrollment and returns recovery codes once. |
| 2FA | `/api/auth/two-factor/recovery-codes` | POST | Requires current password and TOTP. |
| 2FA | `/api/auth/two-factor/disable` | POST | Requires current password and TOTP, then revokes the active API token. |
| KYC | `/api/auth/kyc` | GET | Returns the customer's KYC profile/status. |
| KYC | `/api/auth/kyc/profile`, `/api/auth/kyc/documents`, `/api/auth/kyc/submit` | PUT/POST | Existing KYC submission workflow. |
| Transaction limits | `/api/settings/transaction-limits` | GET | Read-only snapshot for BTC Layer 1, Lightning and configured BTC-to-fiat policy. Includes limits, usage, remaining allowance and eligibility reason. Does not reserve funds. |
| Wallet/network | `/api/wallet` | GET | Returns Bitcoin and Lightning network context even if no wallet has yet been provisioned. |
| Wallet | `/api/wallet/balance`, `/api/wallet/address`, `/api/transactions` | GET/POST | Existing wallet APIs. |
| Notifications | Not available | - | Transactional notifications exist, but no customer notification-preference model/settings are implemented. |

### Transaction limit response semantics

`eligible` means the account currently has an applicable policy and positive daily/monthly headroom, and is not blocked by KYC suspension/revocation or the applicable fiat KYC requirement. It is informational only. Transaction preparation and authorization must continue to recheck the current policy, balance, risk assessment, authorization and reservation state.

`remaining.single` is the maximum amount that could currently fit under the single, daily and monthly limits. Amounts are integer base units, `SAT` for Bitcoin rails and currency minor units for fiat.

## Developer portal

| Portal section | API | Method | Notes |
|---|---|---|---|
| Developer account/live access | `/api/developer` | GET | Returns Developer Mode and live-access status. |
| Scope catalogue | `/api/developer/scopes` | GET | New read-only catalogue, including scope identifiers, labels and descriptions. |
| Applications | `/api/developer/apps` and `/api/developer/apps/{app}` | GET/POST/PATCH | Existing application management. |
| App keys | `/api/developer/apps/{app}/keys` | GET/POST | `network` selects `test` or `live`; live requires approved compliance. |
| App key scopes/expiry | `/api/developer/apps/{app}/keys/{key}` | PATCH | Updates scopes and expiry using the shared scope catalogue. |
| App key rotation/revocation | `/api/developer/apps/{app}/keys/{key}/rotate`, `/revoke` | POST | Existing lifecycle. Secrets are returned once and never audited. |
| Webhooks | `/api/developer/apps/{app}/webhooks` and `/api/developer/webhooks` | GET/POST/PATCH/DELETE | Existing app-scoped and account-scoped management. |
| Usage/request history | `/api/developer/apps/{app}/usage`, `/api/v1/requests`, `/api/v1/usage` | GET | Existing usage and request-history APIs. |
| Live compliance | `/api/developer/compliance` | GET | Returns application and compliance status. Existing application/document submission endpoints remain. |

Example app key creation:

```json
{
  "name": "Production integration",
  "network": "live",
  "scopes": ["wallet:read", "transactions:read"],
  "expires_at": "2027-03-15T00:00:00Z"
}
```

Live key creation remains blocked until the developer's live-access compliance application is approved. The deployment's configured Bitcoin network remains a hard environment ceiling.

## Administrator portal

| Portal section | API | Method | Permission |
|---|---|---|---|
| Runtime settings | `/api/admin/settings` | GET/PATCH | `settings.read`, `settings.manage` |
| Provider activation/routing | `/api/admin/payment-providers` and `/api/admin/payment-providers/{providerIdentifier}` | GET/PATCH | `providers.read`, `providers.manage` |
| Transaction limits | `/api/admin/compliance/transaction-limits` | GET/POST/PATCH | `payout_policy.read`, `payout_policy.manage` |
| Country KYC payout policy | `/api/admin/compliance/countries/{country}/payout-policy` | GET/PUT | `payout_policy.read`, `payout_policy.manage` |
| Payout risk review | `/api/admin/compliance/payout-risk-assessments` | GET/POST decision | `payout_risk.read`, `payout_risk.review` |
| Health/diagnostics | `/api/admin/system/health`, `/api/admin/system/diagnostics` | GET/POST | `system.health.read`, `system.diagnostics.run` |
| Audit logs | `/api/admin/activity-logs` | GET | `activity_logs.read` |

### Runtime settings example

```json
{
  "settings": {
    "bitcoin.deposit_confirmations": 3,
    "customer_kyc.risk.manual_review_thresholds.CM.XAF": 500000
  },
  "reason": "Approved policy change following operational review."
}
```

Only keys returned by `GET /api/admin/settings` and present in the server-side allowlist can be changed. Each update records the actor, reason and before/after values. Runtime settings are applied after commit and refreshed before each queued job.

### Provider corridor routing example

```json
{
  "operators": ["MTN"],
  "reason": "Temporarily restrict new payouts to MTN while Orange is under maintenance."
}
```

`countries`, `currencies` and `operators` may be narrowed only to values implemented by the registered provider adapter. They cannot expand adapter capabilities. Rails remain code-owned. The deployment-wide fiat payout switch and provider-specific environment switch remain hard safety ceilings.

## Deliberate deployment-only controls

Bitcoin/Lightning network identity, node credentials, provider secrets, global payout enablement, broadcast enablement and execution holds are returned as read-only deployment controls. They are not editable through the API because doing so would let an ordinary configuration change bypass deployment and financial safety controls.
