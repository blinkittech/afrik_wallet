# AFRIK API route security matrix

**Registered API routes: 209.** Generated on 2026-12-19 from Laravel route registration.
This is a route-level access inventory. It does not replace controller authorization, resource ownership checks, TOTP, compliance, ledger controls or provider signature validation.

See [AFRIK API route inventory](AFRIK_API_ROUTE_INVENTORY.md) for the complete 209-route method, handler and middleware table.

## Security invariants

- Customer wallet, Bitcoin, Lightning and local payout endpoints require customer bearer authentication and account readiness where registered.
- Administrator endpoints require customer bearer authentication, a ready account, administrator entitlement and route-specific `admin.permission:*` middleware.
- External Developer API v1 endpoints require a developer API key, request logging and the declared `EnsureDeveloperApiScope:*` scope.
- Provider callbacks must pass provider-specific authentication/signature validation and duplicate-event protections.
- Financial create/authorize flows must retain idempotency, TOTP/compliance gates, ledger reservation and reconciliation protections.
- Never expose secrets in route responses, logs, Postman variables or support output.

## Route-count integrity

- `security/route_baseline.json` records **212** total registered routes.
- Of those, **209** are API routes.
- The security audit compares the live registry with this baseline. Regenerate it only after reviewing intentional route changes.

## Full matrix

The complete route and middleware matrix is maintained in `AFRIK_API_ROUTE_INVENTORY.md` to avoid duplicated inventories drifting apart.
