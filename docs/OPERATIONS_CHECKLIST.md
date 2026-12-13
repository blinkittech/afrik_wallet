# Operations checklist

Use this checklist before a release or any change to financial execution settings.

## Application and infrastructure

- [ ] Supported PHP runtime and required extensions are installed.
- [ ] Composer dependencies match `composer.lock`.
- [ ] PostgreSQL backups are current and restore-tested.
- [ ] Application database role has only required privileges.
- [ ] TLS and reverse-proxy configuration are verified.
- [ ] Queue workers and scheduler are supervised.
- [ ] Logs and metrics are collected without exposing secrets or sensitive payloads.
- [ ] Health checks distinguish Laravel availability from provider/node availability.

## Identity and API security

- [ ] User IDs and all user foreign keys are UUIDs.
- [ ] User bearer tokens are hashed at rest and expire.
- [ ] Password reset and change revoke active tokens.
- [ ] Email verification signatures and expirations are enforced.
- [ ] 2FA replay protection and recovery-code single-use behavior are tested.
- [ ] Wallet APIs enforce verified email, completed profile, and enabled 2FA.
- [ ] Developer API keys enforce scopes, expiry, revocation, and network boundaries.
- [ ] Live Developer API access requires explicit compliance approval.
- [ ] IP blocking returns JSON errors and does not bypass provider webhook verification.

## Bitcoin and Lightning

- [ ] Bitcoin Core RPC is private and authenticated.
- [ ] Bitcoin Core network matches the configured AFRIK network.
- [ ] Deposit scanning cursor and confirmation refresh are operating.
- [ ] Deposit ledger posting is idempotent and balanced.
- [ ] Payout broadcast gates and fee limits are verified.
- [ ] Payout authorization requires a fresh TOTP step.
- [ ] Unknown broadcast outcomes remain reserved for reconciliation.
- [ ] LND REST is private and authenticated with TLS and macaroon controls.
- [ ] LND network is independently verified.
- [ ] Lightning invoices and payments are reconciled before ledger posting.
- [ ] Unknown Lightning payment outcomes are not blindly retried.

## Mobile Money

- [ ] The provider merchant account and live credentials are approved.
- [ ] Only the implemented Cameroon BTC-to-XAF corridor is enabled.
- [ ] Callback URL and signature verification are tested.
- [ ] Duplicate and mismatched callbacks are rejected or handled idempotently.
- [ ] Provider-unknown outcomes are investigated without duplicate dispatch.
- [ ] Debit, settlement, failure, and refund journals are balanced and idempotent.
- [ ] Provider reconciliation and manual evidence procedures are documented.

## Release and financial execution

- [ ] Test suite passes against a dedicated PostgreSQL test database.
- [ ] No test uses production credentials, live funds, or production RPC.
- [ ] Migration plan and rollback implications are reviewed.
- [ ] Database backup has been verified before migration.
- [ ] Bitcoin broadcasts remain disabled until explicitly approved.
- [ ] Lightning payments remain disabled until explicitly approved.
- [ ] Mobile Money payouts remain disabled until explicitly approved.
- [ ] Incident response and operator escalation contacts are current.

A checked box records that a control was reviewed. It does not independently prove that a live provider or financial operation is healthy.

## Operational health diagnostics

- [ ] Confirm the OS scheduler invokes `php artisan schedule:run` every minute.
- [ ] Confirm `afrik:ops-heartbeat` appears in the scheduler and the admin health endpoint reports a recent heartbeat.
- [ ] Confirm the queue worker is supervised by systemd or Supervisor. The API health report intentionally does not claim worker liveness.
- [ ] Use `POST /api/admin/system/diagnostics` only with an administrator token. It performs read-only Bitcoin Core and local LND checks.
- [ ] Treat CamPay as configured, not connected, until a controlled provider certification or documented read-only provider check is performed.
