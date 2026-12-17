# AFRIK Phase 5 source audit and implementation record

## Source baseline

- Audited source: `afrik-wallet-core-phase4-audited.zip`.
- Phase 4 runtime baseline reported by the user: 453 tests passed, 3,106 assertions, 37.42 seconds.
- The Phase 4 baseline is historical user-reported verification. This workspace did not contain `vendor/` or `vendor/autoload.php`, so no Laravel test suite could be executed here.
- Static verification after the Phase 5 changes: PHP syntax validation passed for all 354 PHP files under `app`, `database`, `routes` and `tests`.

## Acceptance coverage matrix

| Guide requirement | Audited implementation | Phase 5 change / result |
|---|---|---|
| Customer KYC submission | Identity profile and document upload APIs existed | Added parent/profile row locking, private file cleanup on database failure, and atomic activity logging |
| Document review and approval | Admin document review and approval existed | Serialized document review against profile approval and rejected document review outside submitted/review states |
| Rejection and additional information | Existing admin/customer endpoints | Added lifecycle tests and atomic additional-information submission logging |
| Suspension, reinstatement and revocation | Existing KYC state transitions | Added lifecycle tests; shared limit checks read the current KYC state on every reservation |
| Shared limits for BTC L1, Lightning and fiat payout | Existing shared service integrated into all three transaction types | Kept the shared service authoritative and added country/account gates and additional tests |
| Single, daily and monthly limits | Existing policy and reservation implementation | Existing amount checks retained; test coverage expanded |
| Currency / denomination and country policies | Existing denomination checks and country-specific policy fallback | Added generic mandatory-country and restricted-country controls, including per-transaction-type restrictions |
| Account status | No customer account status column existed. A check against `users.status` was ineffective | Added `users.account_status`, audited admin status API and enforcement for outgoing operations |
| Effective dates and activation | Existing active/effective date checks | Fixed partial policy updates so an `effective_until` update validates against the stored `effective_from` |
| Duplicate policy scope prevention | Application-level duplicate checks only | Added partial unique database indexes for both country-specific and global scopes, with safe migration refusal if duplicates already exist |
| Atomic reservations | Existing customer-row locking and per-reference records | Preserved and verified call paths; added account/KYC/country checks before new reservations |
| Reservation consumption / release | Existing BTC, Lightning and payout settlement paths | Preserved existing financial settlement and reconciliation behavior |
| Optional-KYC fiat limits | Two independent limit systems were being enforced, shared limits plus legacy country limits | New payouts now use the shared policy engine only. Historical legacy reservations remain settlement-compatible |
| Suspicious activity and manual review | Existing high-value manual-review workflow is specific to local-fiat payouts | Not yet generalized to BTC Layer 1 and Lightning sends. This remains an open Phase 5 gap |
| Customer and Developer consistency | Both use shared reservation services for supported BTC L1 and Lightning send operations | Country, account and KYC checks are centralized in the shared limit service. Developer fiat payout is not exposed in the audited source |
| Inbound receiving | Receiving flows are separate from outgoing reservation logic | No outgoing limit is applied to BTC receiving by these changes |

## Important implementation decisions

### One source of truth for new transaction limits

New optional-KYC payouts no longer require duplicate values in `country_payout_compliance_policies.unverified_*_limit_minor`. The active limit is the matching `transaction_limit_policies` record. The old country-policy columns and `payout_limit_reservations` table remain for backward compatibility with historical data and settlement cleanup. They are marked deprecated in the relevant API response.

### Account restrictions

Customer accounts now have `active`, `suspended` and `blocked` states. Only `active` accounts can create or authorize outgoing transactions. The admin API requires the `users.manage` permission and a reason for every state change. An inactive administrator cannot use admin APIs, and an administrator cannot suspend their own account.

### Country controls

Deployment configuration supports:

- `CUSTOMER_KYC_MANDATORY_TRANSACTION_COUNTRIES`
- `CUSTOMER_KYC_RESTRICTED_TRANSACTION_COUNTRIES`
- `customer_kyc.transaction_policy.restricted_countries_by_type`

The previous payout-only mandatory-country setting remains enforced for fiat payouts. A country without an applicable active limit policy fails closed. A global policy is still a deliberate fallback, so it should not be configured if every country must have a separate policy.

### Policy uniqueness

The new migration creates two unique partial indexes because a normal unique key does not prevent multiple NULL country scopes in PostgreSQL. The migration checks for existing duplicates and aborts without changing policy records if any are found.

## New and expanded tests

Added or expanded tests cover:

- Customer account suspension and reactivation, including audit records and permission checks.
- KYC additional-information response, rejection, suspension, reinstatement and revocation.
- Immediate enforcement of KYC suspension, account suspension, mandatory-country KYC and restricted-country controls.
- Optional-KYC fiat payout eligibility using only the shared transaction-limit policy.
- Fail-closed behavior when the shared fiat policy is missing.
- Customer limit snapshot behavior for optional-KYC fiat corridors.

## Remaining blockers before Phase 5 can close

1. Generalize suspicious-transaction assessment and manual-review decisions to BTC Layer 1 and Lightning sends, or obtain an explicit amendment to the guide that limits manual review to local-fiat payouts.
2. Add runtime tests for the full suite after applying the patch. This workspace lacks Composer dependencies, so syntax validation is not a substitute for the user's full Laravel test run.
3. Run a read-only duplicate-scope query against the target database before migration. Do not automatically merge or delete duplicate financial policies.
4. Verify the migration and all tests in a non-production environment. Do not run the test suite or financial operations on the production VPS.

**Phase 5 status: in progress, not closed.**
