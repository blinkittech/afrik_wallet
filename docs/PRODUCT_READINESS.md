# AFRIK product readiness and release evidence

This checklist separates source implementation from live operational verification.

## Product API surfaces

- User authentication, email verification, profile completion, 2FA, recovery codes, and token revocation.
- Customer Bitcoin wallet, balance, receiving addresses, transaction history, Bitcoin withdrawal preparation, authorization, and cancellation.
- Customer Lightning invoice creation, outgoing payment preparation, TOTP authorization, status refresh, cancellation, and reconciliation.
- Customer BTC-to-local-fiat canonical quote, authorization, payout history, provider settlement, and reconciliation. The active production corridor remains Cameroon/XAF through CamPay; the configurable market registry supports additional reviewed corridors.
- Developer Mode activation, scoped API key creation, one-time secret display, rotation, revocation, and test-key deletion.
- Developer API v1 wallet, deposits, transactions, payment requests, Bitcoin payouts, Lightning, legacy Cameroon Mobile Money, provider-neutral multi-market local-fiat payouts, monitoring, and webhook routes.
- Administrator user, KYC, developer compliance, provider configuration, payout policy, activity-log, and IP-block routes.

Route availability does not imply that every external system is connected or every operation is enabled.

## Required release evidence

| Area | Source-level evidence | Live verification required |
|---|---|---|
| User authentication | Feature tests and middleware | Email delivery, TLS, token expiry in deployed environment |
| Developer API keys | Hash storage, scopes, expiry, revocation, network binding | Test key against deployed API, then approved live-key process |
| Bitcoin Core | Authenticated RPC client and network checks | `bitcoin:test`, wallet ownership, sync and deposit scan |
| Bitcoin payouts | Authorization, fee limits, broadcast gates, recovery | Explicit low-value approved test and chain confirmation |
| LND | TLS/macaroon REST client and network checks | `LND_ENABLED` health check, node identity, invoice and payment tests |
| CamPay | Adapter, normalization, webhook verification, reconciliation | Merchant approval, credential validation, callback and controlled low-value test |
| Ledger | Double-entry service and idempotent journals | Reconciliation against node/provider records and independent review |
| Queues | Jobs and recovery commands | Supervisor status, failed jobs, retry policy, worker restart |
| Scheduler | `routes/console.php` schedules | Cron execution and scheduler heartbeat |
| Database | Migrations and PostgreSQL tests | Backup restore test, permissions, replication/availability |
| Secrets | Environment-based configuration | Secret manager/access policy, rotation and incident procedure |

## Do not mark complete without evidence

- A configured API key is not proof that a provider accepted it.
- A successful HTTP response is not proof of financial settlement.
- A passing PHPUnit suite is not proof of live Bitcoin, LND, or CamPay connectivity.
- A Laravel `/up` response is not a dependency health check.
- A scheduled command in source is not proof that cron is running.
- A queue job class is not proof that a worker is supervised.
- A migration file is not proof that the intended production database has been migrated.

## Live corridor boundary

The current production-enabled local-fiat corridor is Cameroon XAF through CamPay for MTN and Orange. The canonical quote and execution path is currency-precision-aware and market-configurable, but other countries remain disabled until a reviewed provider adapter, approved FX rate, recipient schema, country/currency compliance policy, limits, webhook/reconciliation tests and production approval are completed.
