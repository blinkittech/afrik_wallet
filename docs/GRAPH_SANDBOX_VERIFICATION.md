# Graph sandbox verification and reconciliation

The Graph sandbox payout `eea2b583fb9011f1a0f80affef376fc5` was confirmed successful in the provider dashboard. Do not submit another payout to verify it.

## Fetch the existing payout

After deploying the current verification patch and confirming the sandbox credentials are configured, fetch the existing transaction by its Graph payout ID:

```bash
php artisan afrik:graph:sandbox-verify --payout-id=eea2b583fb9011f1a0f80affef376fc5
```

This performs a sandbox-pinned `GET /payout/{payout_id}` lookup. It prints only the payout status, amount in minor units, currency, AFRIK custom reference when returned, and a reported charge/fee field when available. It does not submit a payout or touch the AFRIK ledger. The command also verifies the sandbox bank endpoint and refuses to combine a lookup with payout-submission options.

The existing transaction is expected to identify the same Graph transaction, NGN 10,000 kobo amount, and successful status. The dashboard previously showed Amount = NGN 100 and Charge = NGN 100. If the API response does not expose the charge field, retain the dashboard evidence and obtain written clarification from Graph.

## Normal sandbox checks

```bash
php artisan afrik:graph:sandbox-verify
php artisan afrik:graph:sandbox-verify --account=6171517954 --bank-code=120001
```

These verify bank discovery and beneficiary resolution only. Neither command submits a payout.

## Safety and reconciliation behavior

- The Graph adapter persists the selected environment on the canonical payout before its first provider network request. A later sandbox/production switch cannot redirect a timed-out payout's status lookup.
- Graph status reconciliation refuses to use the currently active environment when a payout has no pinned environment.
- A timeout after submission remains at-most-once. AFRIK does not blindly resubmit. The operator must identify the provider-side transaction and link its Graph ID to the canonical payout, then reconcile it.
- For Graph canonical-only payouts, reference linking requires an explicit `sandbox` or `production` environment if the original request did not already pin one. The operator must independently verify the exact payout reference, amount, currency, beneficiary, and rail.
- A status result with a mismatching AFRIK custom reference, destination ID, beneficiary account, currency, or amount must not settle. Conflicting response values are rejected.
- Graph inbound callbacks remain untrusted for settlement until their signature contract is independently verified. Authenticated server-side status lookup remains the settlement authority.

## Fee observation

The public Graph API documentation describes payout amounts in currency subunits but does not publish a fee schedule sufficient to explain the NGN 100 charge on the NGN 100 sandbox payout. Do not assume this is AFRIK's customer fee or include it in the quote model without Graph's written confirmation of whether it is an actual additional source-account debit, a displayed fee field, or a sandbox-only artifact.

## Production gate

Keep Graph production disabled until all of the following are evidenced:

1. Graph confirms the fee and source-account debit treatment in writing.
2. Production credentials and source account are independently configured, isolated from sandbox, and request signing is `required`.
3. Graph confirms its webhook signature contract, or settlement continues to rely exclusively on authenticated status lookup.
4. Timeout and manual reference-link recovery are verified without a duplicate payout.
5. Amount, currency, AFRIK reference, destination and beneficiary mismatch tests pass.
6. CamPay regression tests remain green.

Do not run another sandbox payout or any production payout as part of these checks.
