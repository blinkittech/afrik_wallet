# Stage 4C: Middleware boundary hardening

## Changes

- The Core settlement gateway is now implemented by a Middleware-side compatibility adapter, not by a class inside Core.
- The Core `PayoutExecutionOutcome` value object now validates a three-letter currency code instead of hardcoding XAF. It contains no provider identifier, provider reference, raw payload, or vendor-specific behavior.
- Middleware resolves the expected payout currency from `middleware.market.currency_by_country` and validates the selected adapter's country, currency, and operator capabilities before dispatch.
- Provider webhook currency validation uses the authorized payout country's configured currency.
- Provider diagnostics are now an optional Middleware adapter contract. The system health service iterates registered adapters and no longer contains CamPay-specific credential checks or a CamPay identifier lookup.
- CamPay configuration diagnostics are read-only and report only boolean configuration state and public capabilities. They never return secrets and never call the provider network.
- Provider-specific wording in application workflows and customer notifications has been generalized.

## Deliberate scope limits

- The current payout product model and ledger settlement implementation remain the Cameroon BTC-to-XAF corridor (`BtcMobileMoneyPayout`, XAF quote fields, and XAF settlement amount checks). This is product/market scope, not a CamPay dependency. Supporting NGN, KES, or GHS requires a separate market model and settlement design, not merely adding a provider adapter.
- CamPay remains the only registered payout adapter in this release. Adding another provider requires a Middleware adapter implementing the provider contract and, ideally, the diagnostics contract, then registering it in the Middleware provider catalogue.
- A provider-unknown payout without a provider reference cannot be safely status-polled using the current generic contract. It must remain reserved until a verified callback or operator reconciliation. Never resubmit it.
- No migrations, credentials, payout flags, queue settings, or production operations are changed by this patch.

## Validation

Run the focused tests and the full suite after applying the patch. Static syntax checks are not a substitute for PHPUnit. Do not begin live-value testing until the focused and full suites pass and the operational preflight checklist is complete.
