# AFRIK Phase 7 implementation register

Source baseline: `afrik-wallet-core-phase7-canonical-execution.zip`, which includes the earlier Phase 7 regression fixes and canonical dispatch/recovery increment.

This register records the implementation delivered in the Phase 7 completion patch. Code completion and regression acceptance are separate: the final PHPUnit suite must still pass on the isolated PostgreSQL test database after installation.

## 7.1 Provider-neutral payout lifecycle

- Canonical `PayoutTransaction` is the source of truth. A legacy `BtcMobileMoneyPayout` row is optional and retained only for compatibility.
- Added canonical-only quote creation for the currently enabled Cameroon/XAF/Mobile Money corridor. It creates no legacy payout row.
- Quote inputs and normalized provider quotes use immutable value objects and integer minor units/satoshis. The quote snapshot stores the pricing inputs, source timestamps, corridor, provider quote metadata and expiry.
- The canonical user API exposes quote creation, listing, detail and TOTP authorization endpoints under `/api/payouts`.
- Idempotency keys are scoped to the customer and request hash. Reusing a key with a different payload is rejected.
- Canonical authorization applies account/KYC/risk policy, shared transaction limits, optional-KYC country/currency limits, TOTP replay protection, wallet ownership, network validation and available BTC calculation before ledger debit.
- External funding remains on the existing Mobile Money workflow until its funding evidence and recovery transitions have been migrated to canonical-only records. The canonical-only API intentionally accepts internal wallet funding only.

## 7.2 Corridor-aware routing

- Provider selection resolves the exact country, currency, operator and rail capability.
- Global deployment and provider environment switches remain hard ceilings. Database provider approval is also required when the provider catalogue table exists.
- The default provider is only a tie-breaker for multiple providers supporting the same corridor. It is not a universal execution route.
- CamPay remains the only active provider and the only enabled corridor: CM / XAF / Mobile Money / MTN or ORANGE.
- No unimplemented country, currency, rail or provider is enabled or advertised as available.

## 7.3 Adapter contracts and outcomes

- Required adapter operations remain `submit()` and `status()`, with explicit rail capability and webhook verification/normalization contracts.
- `PayoutQuoteProvider` is an optional capability. Adapters without quote endpoints use the central pricing service.
- `PayoutExecutionOutcome` is the normalized Core settlement evidence. `PayoutProviderError` and `PayoutProviderException` provide normalized provider failure categories.
- A provider exception may be marked definitive non-acceptance only for validation, insufficient provider funds or rejection. A timeout, unavailable provider, authentication issue, rate limit or unknown error cannot be marked definitive.
- Only a typed, explicit definitive non-acceptance is eligible for compensating refund. All ambiguous outcomes remain reserved for status lookup or webhook reconciliation.

## 7.4 Canonical BTC funding, settlement and recovery

- Added canonical-only double-entry debit posting with journal reference `btc-payout:{reference}` and type `btc_fiat_payout_debit`.
- Added canonical-only compensating refund journal reference `btc-payout-refund:{reference}` and type `btc_fiat_payout_refund`.
- The balance calculation now recognizes verified canonical payout debit and refund journals. It verifies the journal against the canonical payout row and immutable amount metadata.
- The debit path requires a live shared transaction-limit reservation, valid user/custody ledger accounts, and sufficient available BTC after other active reservations.
- Provider submission still requires the posted debit journal. A locked one-time claim prevents duplicate submission. The provider receives `recipient_amount_minor`; `gross_amount_minor` is the BTC-funded XAF valuation including provider/platform fees and is not the beneficiary transfer amount.
- Timeout and unknown provider outcomes do not release BTC or resubmit. Recovery polls status for known provider references and submits only canonical debit-posted records whose submission claim has never been taken.
- Webhook authentication, provider identity, corridor, recipient, provider reference and callback lifecycle checks operate against the canonical payout. Duplicate and out-of-order callbacks cannot reverse a settled payout.
- Settlement consumes the applicable allowance. Confirmed failure posts one compensating refund and releases the applicable allowance. A recipient amount mismatch is held for reconciliation, never auto-refunded.

## 7.5 Compliance and operations

- Country/currency risk assessments and optional-KYC payout-limit reservations now support canonical-only payout IDs. Legacy IDs remain nullable compatibility links.
- Admin risk review can inspect and clear/block canonical-only payout assessments. A cleared assessment returns an unexpired payout to `pending_2fa`; an expired quote is not reactivated.
- Legacy Mobile Money history and existing external funding paths remain supported.

## Safety invariants

- Bitcoin ledger balances, not provider responses, determine available BTC.
- No provider submission occurs before TOTP authorization, compliance reservation and verified double-entry BTC debit.
- A provider timeout or ambiguous response is never treated as a confirmed failure.
- A provider reference is immutable once accepted and cannot be reused by another payout.
- No automatic retry is performed after a submission claim. Reconciliation uses the frozen provider assignment and reference.
- CamPay is the only active provider. No live provider credentials are required by automated tests.
- Do not run migrations, PHPUnit or financial operations against the production VPS.

## Regression acceptance still required

The patch adds targeted coverage for canonical-only ledger debit/refund, canonical optional-KYC allowance reservation, canonical risk assessment and normalized provider failure classification. Existing CamPay webhook, registry, corridor, timeout, reconciliation and Phase 5/6 tests remain part of the full suite.

The patch authoring environment does not contain Composer, `vendor/`, `pdo_pgsql` or `pdo_sqlite`. PHP syntax lint can be performed here, but PHPUnit cannot. Phase 7 is implementation-complete in this patch, but it must not be marked regression-accepted until the installer is applied to an isolated development checkout and the full `php artisan test` suite passes.
