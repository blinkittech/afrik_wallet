# AFRIK Go-Live Readiness Audit

**Audit source:** `afrik-wallet-core(20261217-174747).zip`  
**Project identity:** AFRIK  
**Audit date:** 2026-12-17  
**Release decision:** NOT YET CERTIFIED FOR LIVE FINANCIAL EXECUTION

## 1. Executive decision

The current source has a strong automated regression baseline and the customer, developer, administrator, ledger, payout, and reconciliation APIs are registered. The user reported the complete suite passing with **482 tests, 3,275 assertions, in 39.77 seconds** after installing the Phase 11 regression fixes.

This is not, by itself, production go-live approval. The archive does not contain the production `.env`, PostgreSQL state, node credentials, CamPay credentials, server process configuration, backup evidence, or live provider certification. Those must be verified on the actual deployment host.

No real-money operation should be enabled merely to complete a checklist. Keep the financial execution switches in their safe state until the relevant operational, compliance, and custody owners approve the corridor.

## 2. Verified source facts

| Item | Verified result |
|---|---|
| Source archive | `afrik-wallet-core(20261217-174747).zip` |
| Laravel framework | 13.37.0 |
| PHP constraint | `^8.3` |
| Database engine | PostgreSQL |
| API routes | 180 registered by `php artisan route:list --path=api` |
| Scheduled tasks | 14 registered by `php artisan schedule:list` |
| Migration files | 64 |
| Test PHP files | 89 |
| PHP syntax | 377 files under `app`, `bootstrap`, `config`, `database`, `routes`, and `tests` passed `php -l` |
| Full PHPUnit suite | User-reported: 482 passed, 3,275 assertions, 39.77 seconds |
| Production environment | Not included in the archive |
| Runtime database and provider connectivity | Not verified by this source audit |

The test result above is recorded as a user-reported result. It was not rerun by this audit environment, which does not have the PostgreSQL PDO driver required by this project.

## 3. Implemented product boundary

The current source supports:
- Customer authentication, email verification, profile completion, 2FA and customer wallet APIs.
- Bitcoin Layer 1 receive, balance/history, withdrawal preparation, authorization, processing and reconciliation.
- Lightning receive and send workflows with LND reconciliation and uncertain-outcome handling.
- Developer Mode, multiple developer apps, app-bound API keys, scopes, usage/request monitoring and webhooks.
- Administrator KYC, developer compliance, role/permission, transaction-limit, provider configuration, risk review, audit and system health APIs.
- A single implemented local-fiat payout corridor: Cameroon XAF, MTN and Orange, through CamPay.

Nigeria NGN, Kenya KES, Ghana GHS, and other corridors are not certified by this source. Do not expose them in a frontend or accept them through API configuration.

The customer BTC ledger remains authoritative. Provider responses do not independently determine customer BTC balances. Unknown external outcomes must remain reserved and be reconciled, not blindly retried or refunded.

## 4. Important source and packaging findings

### 4.1 Missing root environment example

The uploaded archive did not contain a root `.env.example`, although the README instructs users to copy it and `composer.json` has a `post-root-package-install` script that expects it. This patch supplies a safe example configuration.

The supplied `.env.example`:
- Uses PostgreSQL.
- Uses local file cache and sessions, and the database queue.
- Keeps Bitcoin RPC disabled.
- Keeps Bitcoin payout execution and broadcasting disabled.
- Keeps the payout execution hold enabled.
- Keeps LND disabled.
- Keeps fiat payouts, CamPay, and BTC-to-local-fiat payouts disabled.
- Uses Bitcoin `testnet4` as the configured default and keeps LND's network independently set to `mainnet`, matching the documented deployment arrangement.
- Contains no production credentials or generated application key.

It is an example only. Do not overwrite an existing production `.env` with it. Generate and protect `APP_KEY` for a new installation, and configure production secrets through the server's protected environment.

### 4.2 No default transaction policy seed data

The archive contains no production seeder for `transaction_limit_policies`. The table is created by migration, but transaction limits and country payout policies must be configured through the authenticated administrator workflows.

A missing or non-matching policy is intentionally fail-closed. Before opening outgoing operations, configure and approve policies for:
- `btc_layer1_send`, denomination `SAT`.
- `lightning_send`, denomination `SAT`.
- `btc_fiat_payout`, denomination `XAF` for the Cameroon corridor.
- Both verified and unverified KYC categories where the approved policy permits them.
- Per-transaction, daily and monthly limits, effective dates, country restrictions and mandatory KYC rules.

Configure risk manual-review thresholds and hourly velocity controls. Empty threshold maps mean those particular high-value or velocity rules are disabled. Do not treat an empty map as an approved risk policy.

### 4.3 Provider catalogue is not automatically activated

`php artisan afrik:payout-providers:sync` creates missing provider catalogue rows in a disabled state. It does not approve credentials, prove provider reachability, or activate CamPay. CamPay activation and default routing require an explicit administrator/operator approval after provider certification.

### 4.4 Runtime files in the archive

The archive contains historical patch/provider backup folders and log/runtime files under `storage`. Do not deploy archived `storage` contents over the live server's storage tree. Preserve the server's existing private KYC documents, backups, logs, sessions, cache, and runtime state. Deploy application source and reviewed configuration separately.

## 5. Required production gates

| Gate | Required evidence | Current status |
|---|---|---|
| Full automated regression | Full suite passes against dedicated PostgreSQL test database | PASS, user-reported 482/3,275 |
| PHP runtime and extensions | `composer check-platform-reqs --no-dev`; required PHP extensions installed | NOT VERIFIED ON VPS |
| PostgreSQL connectivity and privileges | Dedicated application role, database connection, migration status | NOT VERIFIED ON VPS |
| Migration plan | `migrate:status`, reviewed `migrate --pretend`, duplicate policy scope query | NOT VERIFIED ON VPS |
| Backup and recovery | Application and PostgreSQL backups, restore into a separate database, integrity review | NOT VERIFIED |
| Bitcoin Core | Private authenticated RPC, expected network, correct wallet, synchronized node, fresh deposit scan | NOT VERIFIED |
| Bitcoin payout controls | Fee limits, execution/broadcast switches, hold, authorization, reconciliation and approved canary plan | NOT VERIFIED |
| LND | Loopback-only REST, TLS certificate, dedicated least-privilege macaroon, correct independent network, sync and channel liquidity | NOT VERIFIED |
| CamPay | Approved merchant withdrawal account, confirmed production endpoint/credentials, webhook signing key, HTTPS callback and provider certification | NOT VERIFIED |
| Compliance | KYC rules, country policies, verified/unverified limits, risk thresholds, velocity controls and review staffing | NOT VERIFIED |
| Provider registry | CamPay catalogue entry, capability/corridor match, explicit activation/default selection | NOT VERIFIED |
| Scheduler | OS cron invokes `schedule:run` every minute and heartbeat advances | SOURCE REGISTERED, VPS NOT VERIFIED |
| Queue workers | Supervised worker, restart behavior, logs, failed-job review and retry policy | SOURCE CONFIGURED, VPS NOT VERIFIED |
| Webhooks | TLS, signature verification, duplicate handling, retry/recovery and endpoint monitoring | CODE TESTED, LIVE ENDPOINT NOT VERIFIED |
| Monitoring | Admin health and read-only diagnostics, alerting, log retention and escalation | SOURCE PRESENT, VPS NOT VERIFIED |
| Financial concurrency | Multi-connection PostgreSQL stress test proving no negative available balance/double reservation | STAGING GATE OUTSTANDING |
| Production consistency | Deployed source revision, lock file, migration state, config cache and worker version match | NOT VERIFIED |

## 6. Safe release sequence

### Stage A. Freeze and identify the release

1. Use this archive as the source baseline.
2. Compare the deployed source to this archive. Do not overwrite the existing Bitcoin node or its data directory.
3. Record the current application revision, PHP version, Composer lock hash, database name, Bitcoin network/wallet, LND network and provider environment.
4. Keep production financial execution switches disabled/held while the release is prepared.

### Stage B. Staging verification

1. Deploy to an isolated staging application with a dedicated PostgreSQL database.
2. Use test Bitcoin Core and test LND endpoints, and CamPay sandbox credentials only.
3. Verify the PHP platform requirements and Composer lock file.
4. Review the complete forward migration plan with `php artisan migrate:pretend`.
5. Check for duplicate transaction-limit policy scopes before the unique-scope migration:

   ```sql
   SELECT transaction_type, country_code, kyc_status, denomination, COUNT(*)
   FROM transaction_limit_policies
   GROUP BY transaction_type, country_code, kyc_status, denomination
   HAVING COUNT(*) > 1;
   ```

6. Apply reviewed migrations to staging only.
7. Run the focused customer/developer/admin and reconciliation tests, then the full suite.
8. Run multi-connection PostgreSQL concurrency tests for competing outgoing BTC, Lightning and fiat payout reservations.
9. Exercise deposit confirmations, Bitcoin payout uncertain outcomes, Lightning unknown outcomes, CamPay sandbox callbacks, duplicate callbacks, amount mismatch, provider unknown, webhook retries and recovery.
10. Verify balanced ledger journals and reservations after every scenario.

### Stage C. Production pre-deployment

1. Schedule a release window and notify the operations/compliance owners.
2. Take an application backup and PostgreSQL custom-format backup.
3. Restore the PostgreSQL backup into a separate database and verify the restore.
4. Run `php artisan migrate:status` and review `php artisan migrate --pretend` against the production database. Do not run `migrate:fresh`, `db:wipe`, or broad rollback commands.
5. Review every pending migration and its data/index implications. The unique transaction-limit policy migration intentionally stops if duplicate scopes exist.
6. Confirm `.env` values without printing secrets. Never replace the production `.env` with `.env.example`.
7. Confirm Bitcoin Core RPC and LND listeners remain private/loopback-only.
8. Confirm queue workers and scheduler service definitions before deployment.

### Stage D. Deploy with financial execution held

1. Deploy reviewed application files without copying archive `storage` contents over production.
2. Install dependencies from the committed lock file.
3. Clear and rebuild Laravel caches as appropriate.
4. Apply only reviewed forward migrations after the backup and migration gate is approved.
5. Restart PHP-FPM and supervised queue workers.
6. Confirm API route registration, scheduler registration, database health and application logs.
7. Wait for the scheduler heartbeat and verify it through the admin health endpoint.
8. Run read-only Bitcoin Core/LND diagnostics. The diagnostics endpoint must not be treated as a provider connectivity test.
9. Confirm the provider registry and policy configuration without enabling payouts.

### Stage E. Controlled corridor certification

1. Verify Bitcoin Core network and wallet identity. The documented configuration uses Bitcoin Core `testnet4`; do not switch the existing node or its data directory as part of this release.
2. Verify LND separately. The documented arrangement uses `LND_NETWORK=mainnet` independently of Bitcoin Core's `testnet4`; do not force the two networks to match.
3. Verify CamPay merchant approval, live credentials, webhook signing, callback URL and supported status lookup behavior directly with CamPay.
4. Configure the approved Cameroon XAF transaction policies, KYC requirements, risk thresholds, velocity controls and manual-review process.
5. Sync the code-registered provider catalogue. The sync command creates disabled provider records only.
6. Enable only the approved provider/corridor after the operations and compliance owners sign off.
7. Run an explicitly approved low-value canary with test/authorized accounts. Reconcile the provider record, callback, ledger debit, settlement journal and user-visible status independently.
8. Only after successful evidence and explicit approval should any payout execution/broadcast switch or execution hold be changed.

## 7. Operational commands and endpoints

Read-only/source inspection commands:

```bash
php -v
php -m
composer check-platform-reqs --no-dev
php artisan about
php artisan route:list --path=api
php artisan schedule:list
php artisan migrate:status
php artisan migrate --pretend
```

`php artisan migrate --pretend` must be reviewed. Do not follow it with a production migration until the backup, duplicate checks and migration approval are complete.

Bitcoin RPC connectivity test:

```bash
php artisan bitcoin:test
```

This performs read-only Bitcoin RPC calls, including blockchain and wallet information. It does not broadcast a transaction.

Administrator operational endpoints:

- `GET /api/admin/system/health` checks application/database/scheduler configuration without probing external nodes.
- `POST /api/admin/system/diagnostics` performs read-only Bitcoin Core and local LND checks. It does not test CamPay reachability, submit payouts, create invoices, broadcast Bitcoin, or send Lightning payments.

Both endpoints require an authenticated administrator. Do not paste bearer tokens, `.env` contents, RPC passwords, LND macaroons, private keys or provider credentials into support messages.

The health endpoint deliberately reports queue worker liveness as unverified. Verify the actual Supervisor/systemd process and failed-job queue on the host.

## 8. Production environment safety defaults

For initial deployment, keep these switches disabled/held:

```dotenv
BITCOIN_RPC_ENABLED=false
BITCOIN_PAYOUTS_ENABLED=false
BITCOIN_PAYOUTS_BROADCAST_ENABLED=false
BITCOIN_PAYOUTS_EXECUTION_HOLD=true
LND_ENABLED=false
FIAT_PAYOUTS_ENABLED=false
BTC_MOBILE_MONEY_ENABLED=false
CAMPAY_ENABLED=false
CAMPAY_PAYOUTS_ENABLED=false
```

These are safe initial values, not a permanent operating policy. Enabling any financial rail requires its own verified controls and explicit approval. Do not enable a rail simply because its API route is present.

## 9. Current go-live decision

**The source and automated regression gate are green. Production go-live remains blocked pending VPS/runtime evidence and independent operational/compliance approval.**

The next required evidence is:
- Redacted PHP/platform requirement output.
- `php artisan migrate:status` and reviewed `migrate --pretend` output.
- `php artisan route:list --path=api` and `php artisan schedule:list`.
- `php artisan bitcoin:test` output with no credentials.
- Admin health and read-only diagnostics output with all tokens and secrets removed.
- Supervisor/systemd queue worker status and OS cron entry.
- Backup restore evidence.
- Approved KYC/transaction-limit/risk policy configuration.
- CamPay merchant/callback certification evidence.
- Production source/dependency/migration consistency record.

Do not mark AFRIK live until these items have been checked and signed off.
