# Core and Middleware application boundaries

This document defines the implementation rules for all future AFRIK payment rails and provider integrations.

## Core owns financial invariants

Core owns the provider-neutral financial rules and must not import Middleware classes or provider SDKs.

Core responsibilities include:

- Authoritative customer balance and ledger accounting.
- Double-entry journal construction and validation.
- Idempotency and transaction-state invariants.
- Reservation, debit, settlement, refund, and reversal rules.
- Amount, fee, ownership, and authorization invariants.
- Typed outcomes that describe what happened without exposing provider-specific payloads.

Core contracts and value objects live under `app/Core`. Core must not know whether CamPay, Bitcoin Core, LND, or another external provider performed an operation.

## Middleware owns integrations and execution

Middleware depends on Core contracts and value objects. It owns:

- Provider adapters and transport clients.
- Provider selection, registration, and capability discovery.
- Credential loading and provider-specific configuration.
- Request/response normalization.
- Webhook authentication, verification, and normalization.
- Provider lifecycle, status polling, reconciliation, and operator workflows.
- Country, currency, operator, and provider eligibility policy.
- External retry semantics and at-most-once dispatch claims.

Provider-specific data must be validated and normalized before Middleware passes a typed execution outcome to Core. Raw provider payloads must not be passed into Core settlement methods.

## Dependency direction

Allowed:

```text
HTTP/API -> Middleware orchestration -> Core contracts/services
                         |
                         +-> Provider adapters -> external systems
```

Not allowed:

```text
Core -> Middleware
Core -> provider SDK / HTTP client
Core -> provider-specific model or status vocabulary
Customer API -> direct provider adapter
Developer API key -> provider selection
```

The current Middleware settlement-gateway adapter is a compatibility bridge around the established BTC-to-XAF ledger settlement service. The adapter implements the Core-owned settlement contract, so Core does not depend on Middleware or the legacy service. The existing settlement implementation remains in `App\Services\Bitcoin` as documented technical debt; a later extraction may move its financial invariants into Core after compliance-limit and notification side effects have been separated behind explicit ports.

## Adding a new provider adapter

A new provider is not complete merely because an HTTP client exists. Its Middleware adapter must return the shared normalized result envelope from both submit and status operations, implement safe configuration diagnostics, and keep raw vendor payloads inside Middleware. Before activation it must have:

1. A unique stable identifier.
2. A Middleware adapter implementing the provider execution contract.
3. Explicit supported countries, currencies, operators, and capabilities.
4. Provider-specific credential configuration, never hard-coded secrets.
5. Request and response normalization with strict amount, currency, recipient, operator, and reference validation.
6. Authenticated webhook verification, replay/duplicate handling, and event normalization if webhooks are supported.
7. Status lookup and reconciliation semantics for accepted, pending, failed, and unknown outcomes.
8. A documented idempotency strategy. Uncertain operations must never be blindly resubmitted.
9. Database-backed activation and default routing.
10. Administrator-only activation with audit logging.
11. Unit tests for transport, normalization, signatures, and failure cases.
12. Feature tests for duplicate callbacks, mismatched data, provider outages, unknown outcomes, and settlement idempotency.
13. A controlled sandbox integration test before production credentials or live execution are enabled.

Customers and Developer API clients must never submit a provider identifier to select the payout provider. Middleware chooses the configured provider.

## Current implementation scope

- CamPay: native Middleware payout adapter for Cameroon XAF, MTN and Orange.
- Bitcoin Core: authenticated RPC client currently used by Bitcoin application services. It is not yet a generalized Middleware adapter catalogue.
- LND: REST client currently used by Lightning application services. It is not yet a generalized Middleware adapter catalogue.
- Other local payout providers and other country corridors: not implemented or activated.

Do not advertise a provider or corridor as supported until its adapter, capabilities, credentials, routes, compliance controls, reconciliation, and tests are complete.

## Node integration adapters

Bitcoin Core and LND are infrastructure integrations, not customer-selectable payout providers. Middleware owns their stable node contracts and concrete adapters:

- `Middleware\Contracts\Nodes\BitcoinNode` is implemented by the Bitcoin Core adapter.
- `Middleware\Contracts\Nodes\LightningNode` is implemented by the LND adapter.
- Application services depend on these Middleware-owned contracts, not on HTTP transport implementation details.
- The existing `BitcoinRpcClient` and `LndRestClient` remain transport clients for backwards-compatible tests and console tooling. Middleware adapters are registered in the service container and are the normal application-service bindings.

Do not expose node RPC methods as customer API routes. Only explicitly authorized business operations should be available through customer or Developer API controllers.
