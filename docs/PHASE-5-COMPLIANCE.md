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
