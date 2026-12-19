# AFRIK Go-Live Readiness and Closeout Audit

**Audit date:** 2026-12-19  
**Source:** `afrik-wallet-core(20261219-120353).zip` plus the installed payout environment/recipient contract patch and CamPay environment-result hotfix.  
**User-reported regression baseline:** **571 passed, 3,878 assertions, 42.80 seconds**.  
**Live financial execution decision:** NOT CERTIFIED until the operational gates below are evidenced on the actual VPS and with the providers.

## 1. Source closeout evidence

| Check | Result |
|---|---|
| Laravel route registration | 212 total application routes, 209 API routes |
| Full API route inventory | Generated from `php artisan route:list --json` in `docs/AFRIK_API_ROUTE_INVENTORY.md` |
| API security matrix | Regenerated from live route middleware in `docs/API_ROUTE_SECURITY_MATRIX.md` |
| Customer API/Postman | Customer/N9NE collection added |
| Developer/Admin Postman | Existing collections retained |
| CamPay environment pinning result | Hotfix preserves environment in normalized adapter result; user-reported suite is green after install |
| PHPUnit | User-reported 571 tests, 3,878 assertions, 42.80 seconds |
| Local PHPUnit rerun | Not available in this build runtime because PHP lacks `dom`, `mbstring` and `xmlwriter` |
| Production `.env`, database, Bitcoin Core, LND and provider connectivity | Not inspected by source archive review |

## 2. Product and financial boundaries

- AFRIK remains the only system of record for BTC custody, BTC balances, ledger journals, reservations, Bitcoin/Lightning operations and local-fiat payout settlement.
- N9NE consumes customer APIs only. It must not hold provider credentials or perform ledger accounting.
- Payout market/currency/rail/recipient requirements and adapter capabilities are configuration-driven, but adapters are reviewed code and must be explicitly registered.
- The only approved/active production corridor represented in current docs is Cameroon (CM), XAF, Mobile Money rail through CamPay. Graph NIP/Nigeria code and tests do not constitute production approval.
- Legacy Cameroon `/api/mobile-money/*` endpoints remain for compatibility. New local-fiat integrations use `/api/payout-corridors` and `/api/payouts/*`; external Developer API uses `/api/v1/local-payouts*`.
- Provider-unknown outcomes remain reserved until reconciled. Do not blindly resubmit or refund an unknown payout.

## 3. Required VPS and production evidence

| Gate | Evidence required | Status from this source review |
|---|---|---|
| PHP platform | `php -v`, required extensions, `composer check-platform-reqs --no-dev` | Not verified on VPS |
| PostgreSQL | Connection, least-privilege role, migration status | Not verified on VPS |
| Migrations | Reviewed `migrate --pretend`, approved forward migrations only | Not verified on VPS |
| Backup/restore | Encrypted app and PostgreSQL backups, restore into isolated environment | Not verified |
| Bitcoin Core | Private authenticated RPC, correct network/wallet, sync and read-only diagnostics | Not verified |
| LND | Private REST, TLS, least-privilege macaroon, independent network, sync/liquidity | Not verified |
| CamPay | Merchant approval, sandbox/production credentials, webhook signing and callback certification | Not verified |
| Graph NIP | Provider approval, environment credentials, beneficiary/account checks, callback/status lifecycle and reconciliation | Not certified |
| Compliance | Country KYC, verified/unverified limits, risk thresholds, velocity and manual review | Not verified |
| Queue/scheduler | Supervisor/systemd worker, cron, failed-job review, scheduler heartbeat | Not verified on VPS |
| Monitoring | Log rotation/redaction, alerts, escalation and retention | Not verified on VPS |
| Concurrency | Multi-connection PostgreSQL reservation/idempotency tests on staging | Staging evidence required |
| Canary | Explicitly approved low-value test/production canary and independent ledger/provider reconciliation | Not performed |

## 4. Safe deployment checks

Run on the actual VPS from the AFRIK project root. Do not paste secrets or full `.env` contents into support messages.

```bash
php -v
php -m
composer check-platform-reqs --no-dev
php artisan about
php artisan route:list --path=api
php artisan schedule:list
php artisan migrate:status
php artisan migrate --pretend
python3 security/afrik_security.py audit --root .
python3 security/host_audit.py --root .
```

`migrate --pretend` is a review step. Do not apply migrations until backup, duplicate-policy checks and change approval are complete. The host audit is read-only. It does not change firewall, SSH, services or application settings.

## 5. Financial safety defaults

Keep Bitcoin broadcasting, Lightning execution and fiat payouts disabled/held until their independent approvals are complete. Do not enable a rail simply because its API route is present or its unit tests pass.

Before any controlled canary, verify:
1. Correct BTC network and wallet identity.
2. BTC ledger debit/reservation and compensating refund behavior.
3. Provider environment pinned before submission and reused for status/reconciliation/webhook verification.
4. Recipient schema and corridor match.
5. Idempotency and duplicate callback handling.
6. Unknown outcomes remain reserved.
7. Final provider status, canonical payout state and balanced ledger journal agree.

## 6. N9NE handoff criteria

N9NE may proceed against the customer API once the actual deployed AFRIK route inventory matches this source and the customer flows are verified in staging. N9NE must: discover corridors dynamically; submit UUID-idempotent quotes; display the returned amount/fees/expiry; authorize through AFRIK's 2FA flow; and poll/read canonical payout status. It must never calculate payout fees, adjust balances, store provider credentials or settle payouts locally.

The 571-test result is a strong regression gate, not a live-money certification.
