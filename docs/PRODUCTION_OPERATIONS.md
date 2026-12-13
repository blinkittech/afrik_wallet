# AFRIK production operations and payout lifecycle

This guide describes the operational boundaries present in the current source tree. It is not a substitute for provider onboarding, legal approval, incident response or production monitoring.

## Supported fiat payout corridor

The only local fiat payout corridor currently implemented in the application is:

- Bitcoin to Cameroon XAF.
- Cameroon MTN Mobile Money and Orange Money.
- CamPay as the payout provider.

Nigeria NGN, Kenya KES and Ghana GHS are roadmap corridors only. No code path in this release should accept those currencies or represent them as available. Do not add currency options to a payout form until a provider adapter, quote/rate source, country-specific recipient validation, payout lifecycle, webhook verification, reconciliation, ledger treatment, compliance checks and tests exist for that corridor.

## BTC-to-XAF workflow

1. The user creates a quote for an eligible on-chain or Lightning BTC funding source.
2. The server calculates and stores an immutable quote, including the BTC amount, XAF valuation, fees, recipient, operator, network and expiry.
3. If external funding is selected, the server creates an on-chain or Lightning payment request. The payout is not dispatched until the exact required funding has been verified and credited.
4. The user authorizes the exact quote with a fresh Google Authenticator code.
5. The server reserves and posts the user debit in the ledger transaction before provider dispatch.
6. A queue job calls the Middleware-owned `PayoutExecutionOrchestrator` through `DispatchBtcMobileMoneyPayoutJob`.
7. The dispatch service claims the payout under a PostgreSQL row lock before calling CamPay. It does not submit a second time once the claim is present.
8. CamPay's provider reference and response are stored when returned.
9. A verified CamPay callback or provider status query drives final settlement.
10. The settlement service posts the success or failure accounting transition idempotently and records activity.

## Payout status interpretation

| Status | Meaning | User-facing treatment |
|---|---|---|
| `quoted` | Quote created, not yet authorized | Review quote |
| `pending_2fa` | Waiting for user authorization | Awaiting authorization |
| `awaiting_payment` | External BTC funding invoice/address is awaiting payment | Awaiting payment |
| `processing` | Debit posted and provider dispatch/processing is underway | Processing, not completed |
| `provider_unknown` | CamPay submission result is uncertain | Under review, do not promise success or failure |
| `amount_mismatch` | External funding amount does not match the required amount | Funding review |
| `funding_review` | Funding requires manual review | Under review |
| `settled` | Provider-confirmed payout success and ledger settlement completed | Completed |
| `failed` | Provider-confirmed failure and the settlement service has applied its failure accounting | Failed |
| `expired` | Quote or funding window expired before dispatch | Expired |

The exact status and funding fields should be read from the database record and corresponding service logic. Do not manually update status values to make the interface look complete.

## Provider uncertainty and recovery

CamPay submission is deliberately at-most-once. A network timeout after a provider request may mean CamPay accepted the payout even though AFRIK did not receive the response.

When a payout becomes `provider_unknown`:
- Do not dispatch it again.
- Keep the user debit and ledger evidence intact.
- Check the provider dashboard using the AFRIK external reference and available provider details.
- If CamPay supplies a callback, the callback must pass the existing signature and payload checks.
- If a provider reference is known, the scheduled reconciliation command can query that provider reference.
- If no provider reference is known, do not invent one or assume the status endpoint can search by AFRIK's external reference. Use the provider's supported lookup or callback procedure and record the operator evidence.
- Only use the existing operator release command after independently verifying that no payout was accepted. The command requires an explicit operator-supplied reason/confirmation and records an audit event.

The current source includes a provider status lookup by provider reference. It does not establish a generic CamPay lookup-by-AFRIK-reference API contract. Therefore an unknown submission without a provider reference may require provider dashboard investigation or callback resolution. Do not claim automatic polling can always resolve that case.

## Status update and ledger invariants

- The AFRIK payout reference is immutable.
- Quote inputs are immutable after creation.
- The provider reference cannot be silently replaced by a different provider reference.
- A final `settled` or `failed` payout cannot be revived by a duplicate callback.
- Callback amount, currency, operator and optional recipient phone are checked against the original payout.
- A payout debit is posted once, before dispatch.
- Settlement/refund journals use stable references and must be idempotent.
- A timeout is not a final provider status.
- A ledger journal is the accounting record. Do not adjust balances directly to repair UI state.

## Scheduled reconciliation

The application schedules the following payout/funding tasks in `routes/console.php`:

```bash
php artisan bitcoin:mobile-money:reconcile --limit=50
php artisan bitcoin:mobile-money:funding-reconcile --limit=50
php artisan bitcoin:mobile-money:lightning-reconcile --limit=50
php artisan bitcoin:lightning-wallet:reconcile --limit=50
```

The server cron must call `php artisan schedule:run` every minute. Queue workers must be supervised and restarted after deployment.

## Go-live checks for CamPay

Before enabling `CAMPAY_PAYOUTS_ENABLED` and `BTC_MOBILE_MONEY_ENABLED`:
- Verify the CamPay merchant account is approved for withdrawals.
- Confirm production credentials and base URL with CamPay.
- Confirm the callback URL is publicly reachable over HTTPS.
- Configure and verify the callback signing key.
- Confirm the exact callback payload and provider status vocabulary with CamPay.
- Run controlled low-value tests using approved test accounts.
- Verify callback signature rejection, duplicate callback idempotency, mismatched amount rejection and provider-reference mismatch rejection.
- Verify confirmed success, confirmed failure, timeout/unknown and manual review scenarios.
- Verify queue workers and scheduler are active.
- Verify ledger journals and user-visible statuses after each scenario.
- Establish an operator process for unknown submissions and evidence retention.

## Developer API go-live checks

- Create test keys with least-privilege scopes.
- Confirm test keys cannot reach mainnet resources.
- Submit a live-access application and wait for explicit administrator approval before using live keys.
- Verify the key's network/environment and scope on every endpoint.
- Verify webhook signature validation and duplicate event handling.
- Verify invoice idempotency, payment idempotency and request-status recovery.
- Verify outgoing Lightning 2FA, fee reservation, LND tracking and unknown outcome handling.
- Verify Bitcoin payout preparation, authorization, broadcast gates and reconciliation.
- Do not expose secret API keys to browser or mobile clients.

## Database and release safety

Never run `migrate:fresh`, `db:wipe` or a rollback on a database containing financial records. Back up PostgreSQL and inspect the pending forward migrations first:

```bash
pg_dump --format=custom --file="afrik-pre-release.dump" "$DB_DATABASE"
php artisan migrate:status
php artisan migrate --pretend
```

Apply only reviewed forward migrations:

```bash
php artisan migrate --force
```

If a change requires modifying existing transaction state, use an additive migration with a reviewed backfill. Preserve original transaction identifiers, ledger entries, provider references and audit history.

## Operational truth for proposals

It is accurate to describe AFRIK as having implemented Bitcoin on-chain and Lightning wallet/payment workflows, ledger-backed accounting, a scoped Developer API and a BTC-to-Cameroon-XAF Mobile Money payout integration. Do not state that NGN, KES or GHS payouts are live. Do not describe all provider-unknown cases as automatically recoverable. Do not claim that a live integration is production-approved solely because its code exists.
