# AFRIK payout adapter environment and recipient contract

## CamPay environment pinning

A canonical payout is pinned to the selected CamPay environment before the first outbound submission request. The environment is stored on `payout_transactions.provider_environment` and cannot be changed after it has been assigned. A retry, status query, reconciliation, or webhook verification must use that same environment. If the canonical record has no valid pinned environment, webhook authentication fails closed and reconciliation refuses to follow the currently active environment.

The webhook adapter resolves `external_reference` to the canonical payout before validating the CamPay JWT. It uses the webhook key from that payout's pinned environment. The orchestrator then independently queries the same provider transaction before applying a financial state transition.

## Adapter-owned recipient fields

Adapters implementing `PayoutRecipientSchema` declare the fields supported for a country, currency, and rail. Admin configuration may select a subset of optional fields, but cannot add unknown fields, alter adapter-owned types, patterns, options, or length limits, or omit mandatory fields. This keeps the Admin contract aligned with provider execution requirements.

Current declarations:

- CamPay CM/XAF `mobile_money`: required `phone`.
- Graph NG/NGN `nip_bank_transfer`: required `account_number`, `bank_code`, and `beneficiary_name`, with optional `account_type`.

## Operational verification still required

Automated tests and source inspection do not prove that external sandbox or production accounts accept requests. Before production activation, verify sandbox and production credentials independently, execute a sandbox payout, reconcile its final provider state, verify ledger settlement/refund idempotency, and retain the provider request IDs and audit events as operational evidence.
