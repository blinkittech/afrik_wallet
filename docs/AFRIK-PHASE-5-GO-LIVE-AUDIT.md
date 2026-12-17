# AFRIK Phase 5 and release audit gate

## Current evidence

- Authoritative source: `afrik-wallet-core(20261217-165909).zip`.
- User-reported test baseline before the completion overlay: 467 passed, 3,156 assertions, 33.98 seconds.
- Completion overlay adds new migrations, risk paths, admin decisions, expiry handling and tests.
- PHP syntax validation passes for the application, migrations, routes and test PHP files.
- PHPUnit was not executable in the build environment because PDO has no installed drivers and the runtime lacks `dom`, `mbstring`, and `xmlwriter`.

## Phase audit status

| Area | Existing source evidence | Release status |
|---|---|---|
| Phase 1, Bitcoin receiving | Deposit address generation, incremental scanning, confirmation refresh, idempotent ledger credit, customer and developer APIs | Previously closed by user-reported regression tests. Re-run full suite after this overlay. |
| Phase 2, Bitcoin sending | Idempotency, fee controls, TOTP, ledger reservation, broadcast/reconciliation and exactly-once settlement | Previously closed by user-reported regression tests. Re-run full suite after this overlay. |
| Phase 3, Lightning receiving | Invoice lifecycle, preimage handling, reconciliation and exactly-once credit | Previously closed by user-reported regression tests. Re-run full suite after this overlay. |
| Phase 4, Lightning sending | Fee estimation, TOTP, idempotency, uncertain outcomes, ledger settlement and recovery | Previously closed by user-reported regression tests. Re-run full suite after this overlay. |
| Phase 5, compliance and transaction limits | Shared limits, KYC, account/country restrictions, generic outgoing risk review and reservation recovery | Implementation overlay prepared, runtime verification pending. |
| Production environment | No production `.env`, secrets, database state, node/provider health or server configuration is included in this archive | Cannot certify from source archive. Must be checked on the actual release host using read-only diagnostics. |

## Required staging verification

Run these only in an isolated staging environment with a dedicated PostgreSQL test database, test Bitcoin node, test LND and provider sandbox credentials.

1. Confirm the new migration plan:

   ```bash
   php artisan migrate --pretend
   ```

2. Apply migrations to staging only:

   ```bash
   php artisan migrate --force
   ```

3. Run focused Phase 5 tests:

   ```bash
   php artisan test --filter='AdminUserAccountStatusApiTest|SharedTransactionLimitServiceTest|CustomerKycApiTest|CountryPayoutCompliancePolicyTest|CustomerTransactionLimitsSettingsApiTest|OutgoingBitcoinRiskAssessmentTest|AdminPayoutTransactionOperationsApiTest'
   ```

4. Run the complete suite:

   ```bash
   php artisan test
   ```

5. Confirm the new scheduled command is registered:

   ```bash
   php artisan schedule:list
   ```

6. Confirm the generic risk queue and compatibility routes are registered:

   ```bash
   php artisan route:list --path=api/admin/compliance/risk-assessments
   php artisan route:list --path=api/admin/compliance/payout-risk-assessments
   ```

7. Confirm duplicate policy scopes before any database migration on an existing environment:

   ```sql
   SELECT transaction_type, country_code, kyc_status, denomination, COUNT(*)
   FROM transaction_limit_policies
   GROUP BY transaction_type, country_code, kyc_status, denomination
   HAVING COUNT(*) > 1;
   ```

8. Exercise all three outgoing transaction types for both allowed and denied scenarios. Verify manual-review clear, block, customer cancellation, expiry, and reservation consume/release behavior. Verify that no test or review path calls Bitcoin broadcast, LND sendPayment, or a live fiat provider.

## Live policy configuration gate

Before enabling each outgoing rail, the compliance owner must approve and configure:

- Per-transaction, daily and monthly limits for verified and unverified customers.
- Country, transaction type, currency/denomination and effective dates.
- Mandatory KYC and restricted-country settings.
- Manual-review amount thresholds.
- Hourly transaction-count and amount velocity thresholds.
- Admin permissions for KYC review, transaction policy management and risk decisions.

Cameroon runtime settings expose XAF and SAT threshold/velocity controls. Other country-specific values must be explicitly configured through deployment settings until their settings are added to the runtime allowlist. Empty risk thresholds mean the corresponding high-value/velocity rule is disabled, not that a compliance threshold has been approved.

## Production release gate

Do not use the production VPS for PHPUnit, migrations rehearsals, test transactions, broadcasts or real-money tests. Before a controlled release:

- Take and verify a restorable database backup and application backup.
- Confirm staging migration and complete regression results.
- Confirm production migration plan and rollback implications.
- Confirm Bitcoin Core and LND network identity, private authenticated RPC, TLS and health.
- Confirm CamPay live account credentials, callback signature verification, settlement and reconciliation readiness.
- Confirm queue workers, scheduler, logs, monitoring and incident escalation.
- Keep all financial execution kill-switches in the approved safe state until explicit operator authorization.
- Use a controlled, low-value canary only after the compliance, security and operations owners approve it.

## Go-live decision

**Not certified for live financial execution by this source audit alone.** The archive cannot prove production credentials, database state, node/provider connectivity, current limits, legal/compliance approval or live operational staffing. The Phase 5 code overlay must first pass staging runtime verification. A same-day launch is possible only if those external gates are already satisfied and independently signed off. Do not skip them to meet a calendar deadline.
