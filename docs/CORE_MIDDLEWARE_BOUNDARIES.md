# Core and Middleware application boundaries

This document defines the implementation rules for AFRIK's custodial wallet and external financial integrations.

## Core owns the custodial wallet

The core is strictly the Bitcoin wallet and custody foundation. It owns:

- Bitcoin wallet and receiving-address management.
- Bitcoin Layer 1 and Lightning wallet operations.
- Deposit detection, confirmation, and wallet crediting.
- Bitcoin send preparation, authorization, execution, and reconciliation.
- Authoritative BTC balances and ledger integrity.
- Wallet-level reservations and financial invariants.
- Approved wallet and ledger services exposed to Middleware through stable interfaces.

Core must not own country-specific payout policies, local currencies, exchange-rate policy, Mobile Money operators, provider identifiers, provider SDKs, or fiat payout workflows.

## Middleware owns local-fiat and external payment workflows

Middleware owns the complete external integration and local-fiat payout domain:

- BTC/USD market-price retrieval for quote valuation.
- Administrator-managed USD/local-currency exchange rates.
- Quote calculation, fees, rate snapshots, expiry, and quote audit metadata.
- Country, currency, rail, operator, and provider capability catalogues.
- Country-specific compliance and eligibility orchestration.
- Provider registration, activation, routing, and diagnostics.
- External provider adapters, credentials, and transport clients.
- Provider request/response normalization.
- Webhook verification and normalization.
- Payout authorization orchestration, provider submission, status polling, settlement coordination, and reconciliation.
- Customer-facing corridor discovery and payout APIs.

The middleware may request approved wallet operations, reservations, and ledger postings through the designated wallet/ledger interfaces. It must not change the wallet's balance source of truth or independently calculate available BTC from provider responses.

## Dependency direction

Allowed:

```text
Customer / Developer / Admin API
              |
       Middleware workflows
              |
     Approved wallet/ledger APIs
              |
       Custodial wallet core
              |
        Authoritative ledger

Middleware -> provider adapters -> external systems
```

Not allowed:

```text
Wallet core -> Middleware
Wallet core -> provider SDK / fiat exchange-rate provider
Wallet core -> country-specific payout policy
Customer API -> direct provider adapter
Customer API -> direct database access
Developer API key -> provider selection
Provider response -> customer BTC balance
```

## Current middleware implementation

- `Middleware/Pricing/BitcoinUsdMarketPriceService`: BTC/USD market-price snapshot used for indicative valuation and fiat quotes.
- `Middleware/Pricing/UsdXafRateService`: administrator-managed USD/XAF rate. It fails closed if no valid admin rate is configured. It does not silently replace the approved rate with a public FX feed.
- `Middleware/Payments/Payouts/BtcLocalFiatQuoteService`: BTC-to-local-fiat quote calculation and immutable quote snapshots.
- `Middleware/Payments/Payouts`: local-fiat payout authorization, funding coordination, provider dispatch, and settlement orchestration.
- `Middleware/Providers`: provider contracts, registry, CamPay adapter, and capability discovery.
- Customer corridor discovery only advertises corridors implemented by the customer quote lifecycle and enabled in Middleware.

The current customer payout implementation supports Cameroon (CM), XAF, Mobile Money, and the MTN/ORANGE operators through the enabled CamPay adapter. Do not advertise other countries, currencies, rails, operators, or providers until their complete quote, compliance, routing, execution, webhook, settlement, reconciliation, and test paths exist.

## Admin-managed USD/XAF rate

The administrator manages `services.usd_xaf.rate_milli` through the authenticated Admin Runtime Settings API.

- The value is XAF per USD multiplied by 1,000.
- Example: `625000` means `625.000 XAF per USD`.
- A missing or invalid value disables customer corridor discovery and payout quoting.
- The approved rate is captured in each quote snapshot.
- BTC/USD market price and USD/XAF business rate are separate inputs.
- Market-price valuation is indicative and never changes BTC ledger balances.

## Provider activation

A provider is not enabled merely because its adapter exists. Effective routing requires the code-registered adapter, deployment enablement, and database-backed operational approval. Database capability settings can narrow an adapter's supported countries, currencies, operators, and rails, but cannot grant unsupported capabilities.

Customers and Developer API clients must never submit a provider identifier to select a provider. Middleware chooses the configured provider.

## Financial integrity requirements

1. The custodial wallet ledger remains authoritative for BTC.
2. Provider responses never independently determine available BTC.
3. Outgoing operations pass authorization, eligibility, limit, and risk checks before dispatch.
4. Reserve funds before execution where the workflow requires it.
5. Treat timeouts and ambiguous provider outcomes as unknown, not failed.
6. Do not blindly resubmit an uncertain provider operation.
7. Reconcile provider state before releasing reservations or refunding BTC.
8. Keep customer-facing APIs separate from provider-specific transport and payloads.

## Node integration adapters

Bitcoin Core and LND are infrastructure integrations, not customer-selectable payout providers. Middleware owns stable node contracts and concrete adapters:

- `Middleware\Contracts\Nodes\BitcoinNode` is implemented by the Bitcoin Core adapter.
- `Middleware\Contracts\Nodes\LightningNode` is implemented by the LND adapter.
- Application services use these contracts rather than depending on HTTP transport details.

Do not expose node RPC methods as customer API routes. Only explicitly authorized wallet business operations should be available through customer or Developer APIs.
