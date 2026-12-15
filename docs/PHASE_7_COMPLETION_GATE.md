# AFRIK Phase 7 completion gate

## Implementation status

The Phase 7 completion patch adds the remaining canonical-only customer payout lifecycle for the currently enabled Cameroon corridor:

1. Provider-neutral canonical quote creation without a legacy Mobile Money row.
2. Idempotent quote API, request-hash verification and immutable quote snapshots.
3. Corridor preflight against country, currency, operator, rail, provider activation and deployment kill switches.
4. Customer KYC, risk assessment, shared transaction limits and optional-KYC country/currency reservations.
5. Google Authenticator authorization with replay prevention and bounded attempts.
6. Available BTC verification and canonical double-entry debit before provider submission.
7. Canonical debit/refund journal references and balance calculation support.
8. Canonical settlement, webhook, timeout and reconciliation without a legacy row.
9. Typed provider error semantics that permit refunds only for confirmed non-acceptance.
10. Canonical risk review and reservation administration support.
11. Provider submission sends the quoted recipient amount, while gross valuation remains the BTC-funded amount including fees.

## Active corridor policy

Only CamPay is active. The only enabled payout corridor remains Cameroon, XAF, Mobile Money, MTN or ORANGE. The architecture accepts additional adapters and corridors only after they are explicitly implemented, configured, enabled and tested. The canonical-only quote endpoint currently rejects all other markets. External on-chain/Lightning funding remains on the established legacy Mobile Money flow until canonical funding evidence and recovery are migrated.

## Required isolated regression run

Before running tests, confirm that the checkout is not the production VPS and that `phpunit.xml` points to the disposable PostgreSQL database `afrik_wallet_test`. The patch installer checks the configured test database name. Do not point PHPUnit at a production database.

After installation:

```bash
php artisan optimize:clear
php artisan test --filter=CanonicalPayoutLedgerFundingTest
php artisan test --filter=CanonicalPayoutRiskAssessmentTest
php artisan test --filter=PayoutLimitReservationTest
php artisan test --filter=CanonicalPayoutExecutionRecoveryTest
php artisan test --filter=PayoutProviderExceptionTest
php artisan test --filter=CamPayWebhookLifecycleTest
php artisan test --filter=FiatPayoutWebhookControllerTest
php artisan test
```

The first feature tests use `RefreshDatabase`, which applies the new migrations to the database selected by PHPUnit. Confirm the database is disposable and empty/recreatable before running them.

## Acceptance decision

The implementation patch is ready to install and test. It is not yet regression-accepted because PHPUnit could not be run in the patch-authoring environment. Mark Phase 7 accepted only after the focused tests and complete Phase 5/6 plus Phase 7 regression suite pass on the isolated PostgreSQL test database, with no real CamPay requests or production wallet activity.


## Additional canonical customer lifecycle regression coverage

The customer lifecycle regression suite now includes direct API coverage for canonical quote creation, same-key idempotent replay, payload mismatch rejection, persisted quote amount stability, expired quote authorization rejection, and TOTP time-step replay rejection. Admin coverage includes clearing a canonical-only compliance review back to pending customer authorization without posting a ledger debit, plus manual reconciliation of canonical-only provider-unknown payouts without a legacy projection.

Run these focused tests on the isolated PostgreSQL test database before the full suite:

```bash
php artisan test --filter=CanonicalPayoutCustomerLifecycleTest
php artisan test --filter=AdminPayoutTransactionOperationsApiTest
php artisan test --filter=CanonicalPayoutRiskAssessmentTest
php artisan test --filter=CanonicalPayoutExecutionRecoveryTest
php artisan test --filter=CamPayWebhookLifecycleTest
php artisan test
```

The source archive used to author this patch did not include `vendor/`, so these new PHPUnit tests have been syntax-checked but not executed in the authoring environment. Phase 7 remains pending the focused and full isolated PostgreSQL test run.
