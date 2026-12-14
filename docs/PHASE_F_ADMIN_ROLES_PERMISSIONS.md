# Phase F: Administrator roles and permissions

## Scope

Phase F adds role-based authorization to the existing administrator API. It does not create a second identity system. Administrators remain ordinary AFRIK users authenticated by the existing expiring, hashed bearer token, verified email, completed profile, and enabled 2FA.

## Built-in roles

| Role | Purpose |
|---|---|
| `super_admin` | Full access, including role and permission administration |
| `administrator` | Broad operational access, cannot manage roles |
| `operations` | Payout operations, provider visibility, runtime settings read, diagnostics |
| `compliance_officer` | Customer KYC, Developer live-access reviews, payout policy and risk decisions |
| `support` | Read-only user and payout support |
| `auditor` | Read-only operational, payout, provider, settings and compliance visibility |

The permission catalogue is seeded by migration and is code-defined. `roles.manage` is reserved exclusively for the built-in `super_admin` role. Built-in roles cannot be edited or deleted. Custom roles may use catalogue permissions except `roles.manage`.

## API endpoints

All routes require the existing administrator authentication middleware.

| Method | Endpoint | Permission |
|---|---|---|
| `GET` | `/api/admin/me/permissions` | Any administrator |
| `GET` | `/api/admin/roles` | `roles.read` |
| `GET` | `/api/admin/roles/{role}` | `roles.read` |
| `GET` | `/api/admin/permissions` | `roles.read` |
| `POST` | `/api/admin/roles` | `roles.manage` |
| `PATCH` | `/api/admin/roles/{role}` | `roles.manage` |
| `DELETE` | `/api/admin/roles/{role}` | `roles.manage` |
| `GET` | `/api/admin/users/{uuid}/roles` | `roles.read` |
| `PUT` | `/api/admin/users/{uuid}/roles` | `roles.manage` |

Role assignment payload:

```json
{
  "roles": ["operations"],
  "reason": "Assign operations access for the approved support rotation."
}
```

`PUT` replaces the user's administrator role set. An empty `roles` array removes all roles and administrator capability. The target must have verified email, completed profile, and enabled 2FA before roles can be assigned.

Only a `super_admin` can assign or revoke roles. A non-super administrator cannot grant `super_admin`. The last super administrator cannot be removed, and a super administrator cannot remove their own super-admin role through the API.

Role creation payload:

```json
{
  "slug": "regional_support",
  "name": "Regional Support",
  "description": "Read-only regional customer support.",
  "permissions": ["users.read", "payouts.read", "activity_logs.read"],
  "reason": "Create a least-privilege role for the regional support team."
}
```

Every role create/update/delete and user role assignment is activity-logged with actor, target, before/after values, and reason.

## Route authorization

The existing administrator route group continues to require:
- Valid user bearer token.
- Verified email.
- Completed profile.
- Enabled 2FA.
- `users.is_admin = true`.

Each administrator route now additionally checks a specific permission. Read and write permissions are separated for payouts, compliance, KYC, provider configuration, settings, diagnostics, activity logs, and IP blocks.

A user without a required permission receives HTTP 403 with `error.code=admin_permission_required`.

## Migration and compatibility

Migration: `2026_12_14_190000_create_admin_roles_and_permissions_tables`.

It creates:
- `admin_roles`
- `admin_permissions`
- `admin_role_permission`
- `admin_user_role`

Existing users with `is_admin=true` are assigned the `administrator` role. They retain their existing broad administrator access, but do not receive `roles.manage`. No user is automatically promoted to `super_admin`.

The `is_admin` field remains as an additional administrator capability gate. Existing admin identities created outside the role assignment flow retain a compatibility fallback to the `administrator` permission set until explicitly assigned roles.

## CLI bootstrap and emergency operations

Grant broad administrator access:

```bash
php artisan afrik:admin:grant USER_UUID --force
```

Promote an approved, fully onboarded administrator to super administrator:

```bash
php artisan afrik:admin:role USER_UUID super_admin --force
```

Assign a predefined or custom role:

```bash
php artisan afrik:admin:role USER_UUID operations --force
```

Revoke a role:

```bash
php artisan afrik:admin:role USER_UUID operations --revoke --force
```

Revoke all administrator access:

```bash
php artisan afrik:admin:grant USER_UUID --revoke --force
```

In production, use `--force` only after independently verifying the UUID and approval. These commands are CLI-only. No HTTP endpoint can set `is_admin` directly or bootstrap the first super administrator.

## Safety boundaries

- No public or customer API role assignment endpoint exists.
- Developer API keys and scopes are not changed.
- Admin role permissions do not alter payout execution gates, KYC policy, or provider/corridor availability.
- Existing CamPay-only Cameroon/XAF/Mobile Money scope remains unchanged.
- No Bitcoin, Lightning, fiat payout, ledger or customer balance operation is performed by role management.
- The migration does not change financial tables.
