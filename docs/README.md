# AFRIK documentation

This directory contains the maintained product, API, architecture, development, and operations documentation. Phase-by-phase implementation notes and temporary audit records are intentionally not part of the public documentation set.

## Start here

1. [Project overview and quick start](../README.md)
2. [Architecture](ARCHITECTURE.md)
3. [Complete API route reference](API_REFERENCE.md)
4. [Customer API guide](USER_API.md)
5. [Developer API guide](DEVELOPER_API.md)
6. [Administrator API guide](ADMIN_API.md)
7. [API security matrix](API_ROUTE_SECURITY_MATRIX.md)

## API and integration

- [API route reference](API_REFERENCE.md), every registered API route, access model, and handler.
- [Customer API](USER_API.md), identity, onboarding, wallet, Bitcoin, Lightning, KYC and local-fiat payout flows.
- [Developer API](DEVELOPER_API.md), keys, scopes, requests, wallet, deposits, payment requests, payouts and monitoring.
- [Administrator API](ADMIN_API.md), permissions, user support, KYC, developer compliance, payout operations and runtime configuration.
- [Lightning integration](LIGHTNING-INTEGRATION.md), LND configuration and payment lifecycle.
- [Provider integration](PROVIDER_INTEGRATION.md), provider contracts, routing and adapter rules.
- [API testing](API_TESTING.md), safe local API verification and test database use.

## Engineering and operations

- [Architecture](ARCHITECTURE.md)
- [Core and Middleware boundaries](CORE_MIDDLEWARE_BOUNDARIES.md)
- [Local development](LOCAL_DEVELOPMENT.md)
- [PostgreSQL](POSTGRESQL.md)
- [Deployment](DEPLOYMENT.md)
- [Production operations](PRODUCTION_OPERATIONS.md)
- [Operations checklist](OPERATIONS_CHECKLIST.md)
- [Operational health](OPERATIONS_HEALTH.md)
- [Product readiness](PRODUCT_READINESS.md)
- [Security policy](../SECURITY.md)

## Documentation maintenance

Update the relevant maintained guide whenever an API route, request contract, response resource, scope, permission, financial state transition, environment variable, scheduled task, or provider contract changes. Regenerate the route inventory after route changes with `php artisan route:list --json`. Do not document a feature as live merely because its code or route exists.
