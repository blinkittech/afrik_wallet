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
