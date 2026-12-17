# AFRIK Phase 5 compliance and transaction limits

## Shared outgoing transaction policy

`SharedTransactionLimitService` is the authoritative limit reservation engine for:

- `btc_layer1_send`, denomination `SAT`
- `lightning_send`, denomination `SAT`
- `btc_fiat_payout`, using the configured local currency's minor unit

Each policy is scoped by transaction type, country (or global fallback), KYC status and denomination. It contains per-transaction, daily and monthly maximums, an enabled flag and optional effective dates. Missing or inactive policies fail closed.

Amounts are integer base units. Bitcoin amounts include the amount plus the applicable fee reservation. Fiat payout amounts use the recipient amount in the payout currency's minor unit.

## Country and account controls

The `users.account_status` field supports `active`, `suspended` and `blocked`. Only active accounts may create or authorize outgoing transactions. Administrators with `users.manage` can change the account status through:

`PATCH /api/admin/users/{user}/account-status`

The request requires `account_status` and a reason. Changes are audited. Administrators cannot suspend themselves, and an inactive administrator cannot use the admin API.

The following deployment settings apply to all outgoing transaction types:

- `CUSTOMER_KYC_MANDATORY_TRANSACTION_COUNTRIES`, comma-separated ISO country codes.
- `CUSTOMER_KYC_RESTRICTED_TRANSACTION_COUNTRIES`, comma-separated ISO country codes.
- `customer_kyc.transaction_policy.restricted_countries_by_type`, an optional map of transaction type to restricted country codes.

The existing payout-specific `CUSTOMER_KYC_MANDATORY_COUNTRIES` remains enforced for fiat payouts for compatibility.

A country can also be restricted for a transaction type by omitting or disabling its applicable limit policy. A global policy is a fallback and should only be used where that broad scope is intentional.

## KYC workflow

Customer identity fields are encrypted at rest. Document uploads are stored on the configured private storage disk, and the database record and profile state are protected by row locks during customer submission and administrator review. The workflow supports submission, document review, approval, rejection, additional-information requests, suspension, reinstatement and revocation.

## Reservation lifecycle

Reservations are serialized by locking the customer row. The transaction reference is unique per transaction type. A reservation is consumed only after the financial outcome succeeds, released only after a confirmed failure or valid cancellation, and retained while the payment outcome is uncertain. Rail-specific expiry and reconciliation jobs remain responsible for repairing interrupted terminal transitions.

## API surfaces

- Customer KYC: `/api/auth/kyc`
- Customer limit snapshot: `/api/settings/transaction-limits`
- Admin KYC review: `/api/admin/kyc/applications`
- Admin limit policies: `/api/admin/compliance/transaction-limits`
- Admin account status: `/api/admin/users/{user}/account-status`

The customer limit endpoint is informational. The transaction preparation or authorization path rechecks current account status, KYC status, country controls and limits.

## Compatibility and remaining scope

The legacy `country_payout_compliance_policies.unverified_*_limit_minor` columns and `payout_limit_reservations` table are retained for compatibility with historical records. They are not the authority for new payouts, and the API marks the old limit fields as deprecated. New verified and unverified payouts reserve against `transaction_limit_policies` and `transaction_limit_reservations`. Existing settlement code may still consume or release historical legacy reservation rows.

The existing high-value manual-review workflow is still implemented for local-fiat payouts through `PayoutRiskAssessmentService`. The current source does not yet provide a unified suspicious-transaction and manual-review queue for BTC Layer 1 and Lightning sends. Phase 5 must remain open until that scope is explicitly implemented and tested, or the authoritative acceptance criteria are clarified to limit manual review to fiat payouts.

Before applying the unique policy-scope migration to an existing database, check for duplicate scopes:

```sql
SELECT transaction_type, country_code, kyc_status, denomination, COUNT(*)
FROM transaction_limit_policies
GROUP BY transaction_type, country_code, kyc_status, denomination
HAVING COUNT(*) > 1;
```

The migration intentionally aborts if duplicates exist. It does not delete or merge financial policy records automatically.


## Unified outgoing risk review (Phase 5 completion work)

The risk assessment queue now also supports Bitcoin Layer 1 and Lightning outgoing sends. Their risk amount is reserved in satoshis (`SAT`) and can be configured using `PAYOUT_RISK_MANUAL_REVIEW_THRESHOLDS`, for example `{"CM":{"SAT":1000000}}`. Optional hourly velocity controls can be configured with `CUSTOMER_KYC_RISK_VELOCITY_LIMITS`, for example `{"CM":{"SAT":{"max_transactions_per_hour":5,"max_amount_per_hour":1000000}}}`. Set only thresholds approved by the compliance owner. A zero or omitted velocity threshold disables that particular velocity rule.

All three outgoing transaction types reserve allowance before risk review. A pending review therefore consumes daily/monthly allowance while waiting. Admin clear returns a still-valid pre-authorization transaction to `pending_2fa`; admin block marks it failed and releases its unused allowance. Expired authorizations are expired by the existing rail reconciliation commands and release the allowance. The same underlying records are used by customer and Developer API entry points.

The scheduled `compliance:expire-fiat-review-reservations` command expires fiat payouts held in manual review after their quote or authorization challenge expires, marks the assessment expired, and releases the shared allowance. The existing Bitcoin and Lightning expiry/reconciliation workers perform the equivalent cleanup for their rails. Customer and Developer Bitcoin/Lightning send creation paths use the same risk gate because they converge on the same underlying payment records and authorization services.

The generic admin review queue is available at `/api/admin/compliance/risk-assessments` (list, detail, and `/{assessment}/decision`). The previous `/api/admin/compliance/payout-risk-assessments` URLs remain as compatibility aliases. Cameroon SAT manual-review and hourly velocity controls are also exposed through the audited Admin Runtime Settings API; broader country-specific values can be supplied through deployment configuration until their country-specific settings are added to the runtime allowlist.

Velocity rules for Bitcoin and Lightning are evaluated across both SAT-denominated send rails, not independently per rail. Fiat payout velocity is evaluated in the local currency denomination. The configured maximum count/amount is crossed only when observed usage is greater than the configured maximum.

Hourly velocity rules count all outgoing attempts recorded in the preceding hour, including requests that were later cancelled or released. This prevents repeated create/cancel attempts from evading velocity review. Daily and monthly transaction-limit usage continues to count only reserved and consumed allowances.
