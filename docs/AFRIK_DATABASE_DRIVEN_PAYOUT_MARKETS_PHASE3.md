# AFRIK Database-Driven Payout Markets, Phase 3

## Scope

This phase makes `payout_markets` and `payout_market_currencies` the only runtime source for country, currency, rail, recipient-schema, adapter and routing-priority configuration. The legacy `middleware.markets` code catalogue is removed from runtime configuration and is no longer consulted by `PayoutMarketRegistry`.

## Safe upgrade

The migration adds `routing_priority` (default 100) and performs a one-time import of the legacy Cameroon XAF / CamPay mobile-money corridor only when that exact market/adapter/rail row is absent. Existing administrator-created markets and rates are not overwritten. The imported row preserves the previous recipient field rules and minimum payout. The migration deliberately does not delete imported market data on rollback.

## Routing priority

`routing_priority` is an integer where lower numbers are preferred. A market lookup selects the enabled adapter route with the lowest priority, then the oldest row ID as a deterministic tie-breaker. Provider resolution is pinned to that selected adapter, so a global default provider cannot silently override an administrator's market route.

## Admin API

`PUT /api/admin/payout-markets/currencies` accepts optional `routing_priority` (0 to 1,000,000). The market catalogue returns this value for each configured currency/rail/adapter row. Existing clients that omit it receive priority 100.

## Important boundary

This phase removes the static market catalogue from corridor discovery and execution. It does not yet remove every legacy CM/XAF assumption from customer limits, risk policy, runtime settings, legacy BTC mobile-money compatibility services, or quote pricing. Those are separate follow-on migrations because they affect compliance policy and legacy transaction history. Provider protocol details such as Graph NIP and CamPay phone handling remain adapter-owned.

## Verification

Run migrations, provider catalogue sync, the focused multi-market tests and the full test suite after installation. The patch build environment does not include the full PHP test extension set, so deployment-side PHPUnit verification is required.
