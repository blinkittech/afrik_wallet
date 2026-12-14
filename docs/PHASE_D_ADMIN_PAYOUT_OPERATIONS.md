# AFRIK Phase D: Canonical payout administration and operations

## Scope

Phase D completes the administrator-facing operational layer for the canonical `payout_transactions` record. It does not introduce a new payout provider, country, currency, rail, provider credential, or automatic dispatch path.

The currently configured production corridor remains Cameroon (`CM`), XAF, Mobile Money, through the CamPay adapter only. Provider activation remains constrained by the code-registered adapter, the provider deployment environment switch, the database approval row, and the global fiat payout kill switch.

## Canonical read API

All routes require the existing User bearer token, a ready account, and administrator authorization.

- `GET /api/admin/payout-transactions`
- `GET /api/admin/payout-transactions/{payout}`

The collection supports status, provider, country, currency, rail, operator, reference, user, date-range, and page-size filters. The detail response includes the canonical quote, recipient, funding, provider, ledger journal, limit reservation, and linked legacy projection. Raw provider response payloads are not exposed.

## Audited operator actions

### Link a provider reference

`POST /api/admin/payout-transactions/{payout}/provider-reference`

```json
{
  "provider_reference": "provider-reference-from-provider-dashboard",
  "provider_verified": true,
  "reason": "Verified against the assigned provider transaction history."
}
```

The administrator must explicitly confirm independent verification. The canonical and compatibility records are locked and checked together. The payout must have an immutable provider assignment, an existing dispatch claim, a posted BTC debit, no existing provider reference, and an unreleased reservation. Duplicate references are rejected. The operation only links the reference. It does not submit a payout.

### Release an uncertain reservation

`POST /api/admin/payout-transactions/{payout}/release-unknown-reservation`

```json
{
  "provider_absence_verified": true,
  "reason": "Provider transaction history confirms no accepted disbursement exists."
}
```

This is deliberately narrow. The payout must still be `provider_unknown`, have no provider reference, have a reservation and dispatch claim, have no posted BTC debit, have no previous reservation release, and be older than the existing 15-minute review window. Both canonical and compatibility records are updated in one transaction. Any linked payout-limit reservation is released as well. The action is audited with the administrator identity and reason. It never contacts the provider or submits a payout.

### Reconcile one payout

`POST /api/admin/payout-transactions/{payout}/reconcile`

```json
{
  "reason": "Manually requested provider status verification."
}
```

The payout must have a linked legacy execution record, an assigned provider reference, and a reconcilable state. This calls the existing provider status reconciliation path. It never calls provider `submit()` and never retries an uncertain payout. A provider-confirmed terminal outcome continues through the existing canonical settlement/refund service and ledger safeguards. Failed status lookups leave the existing reservation and financial state subject to the normal reconciliation rules.

## Provider administration

- `GET /api/admin/payment-providers`
- `PATCH /api/admin/payment-providers/{providerIdentifier}`

Only code-registered adapters can be changed. The API cannot add adapter classes, edit provider capabilities, or accept provider credentials. The `effective` indicator now reflects registration, environment/database enablement, and the global deployment switch. Being the default provider is reported separately and is not itself a requirement when only one provider supports a corridor.

## Compliance administration

- `GET /api/admin/compliance/countries/{country}/payout-policy`
- `PUT /api/admin/compliance/countries/{country}/payout-policy`
- `GET /api/admin/compliance/payout-risk-assessments`
- `GET /api/admin/compliance/payout-risk-assessments/{assessment}`
- `POST /api/admin/compliance/payout-risk-assessments/{assessment}/decision`

Country policy updates validate the configured country currency, deployment-mandated KYC countries, and ordered minor-unit limits. The policy change and its activity log entry are committed in one database transaction. Risk decisions lock the assessment, permit only a pending review to be decided, and record the reviewer, timestamp, and reason.

## Audit and safety invariants

- All write operations require administrator authentication and record the acting administrator and reason.
- Canonical payout identity and quote fields remain immutable.
- Provider assignment remains immutable after assignment.
- Provider references cannot be silently replaced or assigned to multiple payouts.
- Unknown provider outcomes are not resubmitted.
- Manual reference linking and manual reservation release are distinct actions with separate explicit confirmations.
- Reconciliation performs provider status lookup only, never provider submission.
- Financial settlement and refunds continue through the existing canonical settlement service and double-entry ledger validation.
- No new migration is introduced by this Phase D patch.
- No live-money or production-VPS test is part of Phase D verification.

## Verification

Run focused tests first:

```bash
php artisan test --filter=AdminPayoutTransactionApiTest
php artisan test --filter=AdminPayoutTransactionOperationsApiTest
php artisan test --filter=AdminPayoutProviderConfigurationApiTest
php artisan test --filter=BtcMobileMoneyDebitAndIdempotencyTest
php artisan test --filter=CountryPayoutCompliancePolicyTest
php artisan test --filter=DeveloperComplianceReviewTest
```

Then run the complete test suite against the test database configured in `phpunit.xml`:

```bash
php artisan test
```

Before running tests, verify that `phpunit.xml` still forces `APP_ENV=testing`, `DB_CONNECTION=pgsql`, and `DB_DATABASE=afrik_wallet_test`. Never point PHPUnit at the production database.
