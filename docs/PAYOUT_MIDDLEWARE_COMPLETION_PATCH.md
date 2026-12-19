# AFRIK payout middleware completion patch

## Included corrections

1. Graph payout submission and status normalization now extract provider identifiers from nested Graph response objects. Identifier precedence is `transaction_id`, `payout_id`, `id`, then `reference`. AFRIK's `custom_reference` is deliberately excluded because it is not a Graph transaction identifier. Conflicting values at the same priority are rejected instead of persisting an ambiguous reference.
2. Graph status normalization accepts common nested status fields and phrases such as `Payout Successful` and `Payout Failed`.
3. Admin-managed fixed transaction charges are now included in the canonical market quote as part of `platform_fee_minor`. The fixed charge is expressed in the currency's minor units, added to the percentage fee, captured in the immutable quote snapshot, and included when working backwards from a requested recipient amount.
4. Percentage fee arithmetic uses integer decomposition to avoid overflow from multiplying large minor-unit amounts by basis points.
5. Regression tests cover nested Graph references, ignored AFRIK custom references, ambiguous identifiers, and a Nigeria quote with both a percentage fee and fixed NGN minor-unit charge.

## Financial accounting contract

For canonical market quotes:

- `gross_amount_minor = recipient_amount_minor + provider_fee_minor + platform_fee_minor`.
- When an active admin market rate exists, its percentage transaction charge and fixed charge are represented in `platform_fee_minor`, preserving the existing immutable payout accounting schema.
- `transaction_charge_fixed_minor` and `platform_fee_fixed_minor` are persisted in the quote snapshot for auditability.
- For fiat-target input, the gross target is solved using both the percentage and fixed fee, then rounded upward to satoshis. A final rounding guard ensures the recipient never receives less than the requested target.
- Existing corridors without a database-managed rate retain their existing provider/platform basis-point configuration and have no additional fixed charge.

## Graph reference and reconciliation

The adapter persists Graph's provider-side transaction identifier, not AFRIK's `external_reference` / Graph `custom_reference`. The stored provider reference is then used for authenticated Graph payout status lookup. No Graph inbound webhook is trusted for settlement by this patch because the inbound webhook signature contract has not yet been independently verified.

## Verification limits and production gate

The source ZIP did not include `vendor/`, so the full Laravel/PHPUnit suite could not be executed in this build environment. PHP syntax checks and isolated reference/fee arithmetic checks were run. Deploy this patch and run the targeted and full-suite commands below on the AFRIK server before accepting it.

Graph's public developer materials found during this audit do not publish a sufficiently specific payout fee schedule to explain the sandbox dashboard's NGN 100 charge on a NGN 100 payout. Do not assume that amount is AFRIK's customer fee or bake it into quote pricing. Obtain written Graph confirmation of the charge basis, whether it is a fixed debit, a test-mode artifact, or a separately displayed fee, and how it affects the source-account balance before enabling production payouts.

Do not enable Graph production or submit another sandbox payout as part of this patch. The already-confirmed sandbox transaction must not be repeated.
