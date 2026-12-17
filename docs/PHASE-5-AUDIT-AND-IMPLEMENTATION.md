# AFRIK Phase 5 source audit and implementation record

## Authoritative source baseline

- Source of truth: `afrik-wallet-core(20261217-165909).zip`, supplied 17 December 2026.
- User-reported regression result for that source before this completion overlay: 467 tests passed, 3,156 assertions, 33.98 seconds.
- This environment can run PHP syntax checks, but it cannot run PHPUnit: the PHP runtime has no PDO drivers and is missing PHPUnit-required `dom`, `mbstring`, and `xmlwriter` extensions. The reported 467-test result is therefore a historical baseline, not verification of the new completion overlay.

## Phase 5 acceptance coverage

| Requirement | Source coverage after completion overlay | Verification still required |
|---|---|---|
| Customer KYC submission and private document handling | Existing customer KYC APIs, encrypted identity fields, private document storage and upload cleanup | Run KYC feature tests on PostgreSQL |
| Document review, approval and rejection | Existing admin review workflow and review audit records | Run full KYC lifecycle tests |
| Additional information, suspension, reinstatement and revocation | Existing state transitions and customer response APIs | Run transition and authorization tests |
| Verified and unverified L1, Lightning and fiat limits | Shared `SharedTransactionLimitService`, policy dimensions include type, country, KYC state and denomination | Verify policy records for every enabled corridor |
| Single, daily and monthly limits | Integer-base-unit policy checks, customer-row lock serializes reservations | Run concurrency and boundary tests on PostgreSQL |
| Country restrictions and mandatory KYC | Shared outgoing policy checks country restrictions and mandatory KYC; payout-specific compatibility checks remain | Verify production country/currency mapping and policy configuration |
| Account suspension and blocking | `users.account_status`, audited admin endpoint, active-account enforcement in shared reservation engine | Run account-state tests and confirm admin permissions |
| Effective dates and policy activation | Enabled/effective date filtering and partial-update validation | Run policy API tests |
| Duplicate policy scopes | PostgreSQL partial unique indexes for country-specific and global scopes | Run read-only duplicate query before migration |
| Atomic allowance reservation and terminal handling | Shared reservation table, row locking, immutable reference context, consume/release terminal guards | Run concurrency and reconciliation tests |
| Suspicious activity and manual review across all outgoing rails | Unified risk queue now covers BTC L1, Lightning and local-fiat payout. Configurable high-value thresholds and hourly velocity rules are applied. | Run new risk tests and admin decision tests on PostgreSQL; set approved thresholds |
| Customer and Developer consistency | Customer and Developer BTC L1 paths share the same Bitcoin payout record and authorization service. Customer and Developer Lightning paths share the same Lightning service. Fiat payout flow uses shared compliance and limits. | Exercise customer and Developer API endpoints independently |
| Pending-review allowance protection | Fiat allowance is reserved before risk assessment; BTC and Lightning reserve before risk assessment. Pending items therefore count against the daily/monthly policy. | Verify reservations remain reserved on pending review and are released on block, cancel or expiry |
| Stale/expired review recovery | BTC expiry command, Lightning reconciliation expiry, and new scheduled fiat compliance-review expiry command mark assessments terminal and release allowance | Verify scheduler registration and command execution in staging |
| Inbound BTC receiving | Receiving flows remain outside outgoing transaction-limit and outgoing risk assessment paths | Verify inbound controls remain separate |

## Completion overlay

The completion overlay adds:

1. `bitcoin_payout_id` and `lightning_payment_id` subjects to the existing risk-assessment table, retaining the historical payout columns and API compatibility.
2. Shared BTC-denominated high-value and hourly velocity risk checks for BTC L1 and Lightning sends.
3. Hourly velocity risk checks for local-fiat payouts, using the same reservation ledger and currency denomination.
4. Customer and Developer BTC L1 integration, plus shared customer/Developer Lightning integration, before authorization or external send.
5. A generic admin risk-review route at `/api/admin/compliance/risk-assessments`, while preserving `/api/admin/compliance/payout-risk-assessments`.
6. Audited clear/block decisions. Clear restores only a still-valid pre-authorization transaction to `pending_2fa`. Block marks the transaction failed and releases its unused allowance.
7. Cancellation and expiry state handling for pending risk assessments.
8. A scheduled `compliance:expire-fiat-review-reservations` recovery command. Existing Bitcoin and Lightning expiry/reconciliation jobs handle their own rails.
9. Admin Runtime Settings entries for Cameroon XAF and SAT risk thresholds and hourly velocity settings.
10. New focused risk-assessment and admin decision tests.

## Operational rules

- The BTC ledger remains authoritative. Risk assessments and transaction-limit reservations do not create or alter BTC balances.
- A provider response cannot consume a reservation or determine customer BTC balance.
- Unknown Bitcoin broadcast, Lightning payment, or fiat provider outcomes remain reserved until the relevant rail reconciler proves a terminal outcome.
- Incoming BTC deposits and incoming Lightning invoices do not inherit outgoing limits or outgoing risk thresholds.
- Risk thresholds are business/compliance settings. Do not invent or silently enable values. The compliance owner must approve the live thresholds and countries before enabling the relevant rail.

## Phase 5 status

**Implementation overlay prepared. Phase 5 is not yet release-verified.** The source-level changes pass PHP syntax validation, but PHPUnit cannot execute in this build environment. Do not close Phase 5 or enable live financial execution until the new migration, focused tests, complete regression suite, policy configuration, scheduler checks and release gates in `AFRIK-PHASE-5-GO-LIVE-AUDIT.md` pass in an isolated PostgreSQL staging environment.
