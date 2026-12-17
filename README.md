# AFRIK

**Open-source custodial Bitcoin wallet and payment infrastructure for Africa.**

AFRIK is an API-first financial infrastructure project for holding, receiving, sending, and spending Bitcoin through Bitcoin Layer 1 and the Lightning Network, with a ledger-backed wallet model and a provider-adapter layer for supported local-fiat payment corridors. The initial local-fiat implementation targets Cameroon and XAF through the configured CamPay integration.

AFRIK is designed to be consumed by customer applications, merchant integrations, and developer platforms through authenticated APIs. This repository contains the Laravel backend and financial infrastructure. The customer, developer, and administrator frontends are separate clients and should consume these APIs rather than implement wallet accounting or payout logic in the browser.

> [!IMPORTANT]
> AFRIK is a **custodial** wallet system. Customer balances are ledger balances maintained by the platform. They are not a direct representation of individual Bitcoin UTXOs or the platform's total node balance. Operating a custodial service requires appropriate legal/compliance review, key management, access control, infrastructure security, monitoring, backups, tested recovery, reconciliation, and incident response.

> [!CAUTION]
> Start with an isolated development environment and the configured test network. Keep financial execution disabled until the deployment, custody, compliance, security, ledger, reconciliation, and provider controls have been independently reviewed and approved. Never run test suites or migrations against a production database containing customer funds.

## Product capabilities

### Bitcoin Layer 1

- Bitcoin Core JSON-RPC integration.
- Wallet and receiving-address operations.
- Deposit scanning, confirmation tracking, and ledger crediting.
- Withdrawal preparation, authorization, execution, and reconciliation.

### Lightning Network

- LND REST integration.
- Incoming invoice creation and tracking.
- Outgoing payment preparation, authorization, and settlement tracking.
- Payment-state refresh and reconciliation.

### Local-fiat payout infrastructure

- Canonical, provider-neutral payout transaction model and routing layer.
- Country, currency, payment-rail, provider-capability, and activation-aware routing.
- Implemented Cameroon BTC-to-XAF local-fiat payout corridor, using Mobile Money as the payment rail through the configured CamPay adapter.
- Quote, compliance, funding, authorization, provider execution, webhook, settlement, and reconciliation workflows.
- The existence of adapter contracts does not mean additional countries or providers are already supported or live.

### Financial controls

- Double-entry ledger and posted-ledger balance calculation.
- Available, reserved, and pending balance semantics.
- Atomic reservations and release/consumption lifecycle.
- Idempotency and duplicate-operation protection.
- KYC, account eligibility, country policies, transaction limits, and risk assessment.
- Auditable administrative decisions and provider reconciliation.

## Core financial principles

1. **The ledger is authoritative.** Provider responses and node balances do not independently determine a customer's available balance.
2. **Reserve before execution.** Outgoing operations must pass authorization and policy checks and reserve the required amount before execution.
3. **Idempotency is mandatory for retryable financial operations.** Reuse the original idempotency key for the same logical request.
4. **Uncertain outcomes stay uncertain.** Do not blindly retry, refund, release a reservation, or submit a second payment when the provider or node outcome is unknown. Reconcile first.
5. **Settlement is not the same as HTTP success.** A successful API response may mean only that a request was accepted or authorized. Read the transaction state and reconciliation result.
6. **Customer, developer, and administrator access remain distinct.** Developer keys are scoped and network-bound. Administrator operations require explicit permissions.

## Architecture overview

```text
Customer apps       Developer integrations       Admin console
      |                       |                        |
      +-----------------------+------------------------+
                              |
                         Laravel API
                              |
             Authentication / scopes / permissions
                              |
                Policies / routing / adapters
                              |
              Core financial contracts and services
                              |
         Ledger / reservations / idempotency / settlement
                              |
                         PostgreSQL
                              |
          Bitcoin Core       LND       CamPay adapter
```

The application separates financial invariants from external integrations. The existing Bitcoin Core RPC integration is retained as configured. This documentation-only refresh does not change node settings, wallet configuration, RPC credentials, or node connectivity. See [Architecture](docs/ARCHITECTURE.md) and [Core/Middleware boundaries](docs/CORE_MIDDLEWARE_BOUNDARIES.md).

## Technology stack

- PHP `^8.3`
- Laravel `^13.17`
- PostgreSQL
- Bitcoin Core JSON-RPC
- LND REST API
- CamPay provider adapter for the implemented Cameroon corridor
- Laravel queues, scheduler, cache, and filesystem abstractions

The `composer.json`, `composer.lock`, configuration files, and migrations in this repository are authoritative for exact dependency and runtime requirements.

## Getting started

### Requirements

- PHP 8.3 or newer with the extensions required by Laravel and Composer.
- Composer 2.
- PostgreSQL.
- A web server or PHP's local development server.
- Node.js is not required by this backend repository unless you add frontend build tooling.

### Install

```bash
git clone YOUR_REPOSITORY_URL afrik
cd afrik
composer install
cp .env.example .env
php artisan key:generate
```

Create a dedicated PostgreSQL database and application role. Configure the database connection and application URL in `.env`. Keep Bitcoin, Lightning, and payout execution switches disabled in a new environment until its configuration and controls are reviewed.

```bash
php artisan config:clear
php artisan migrate
php artisan about
php artisan route:list --path=api
php artisan schedule:list
```

Start the API locally:

```bash
php artisan serve --host=127.0.0.1 --port=8000
```

Laravel's health endpoint is available at `GET /up`. It confirms that the application responds. It does not certify database, node, provider, queue, scheduler, or settlement health.

See [Local development](docs/LOCAL_DEVELOPMENT.md), [PostgreSQL](docs/POSTGRESQL.md), and [Deployment](docs/DEPLOYMENT.md).

## API documentation

The backend exposes three principal API surfaces:

| API surface | Prefix | Authentication | Intended consumer |
|---|---|---|---|
| Customer API | `/api` | Customer bearer token | Customer-facing apps |
| Developer API v1 | `/api/v1` | Scoped Developer API key as bearer token | Merchant and third-party integrations |
| Administrator API | `/api/admin` | Customer bearer token plus admin entitlement and permission | Internal operations/admin frontend |

The customer identity and developer portal management endpoints are documented separately from the versioned integration API. Provider callbacks are under `/api/webhooks`.

**Start with the [complete API reference](docs/API_REFERENCE.md).** It lists all API routes registered in this source snapshot, their access requirements, and controller handlers. Then use the detailed guides:

- [Customer API](docs/USER_API.md)
- [Developer API v1](docs/DEVELOPER_API.md)
- [Administrator API](docs/ADMIN_API.md)
- [API security matrix](docs/API_ROUTE_SECURITY_MATRIX.md)
- [API testing](docs/API_TESTING.md)
- [Lightning integration](docs/LIGHTNING-INTEGRATION.md)
- [Provider integration](docs/PROVIDER_INTEGRATION.md)

All API paths and middleware must be checked against the current route table and controller validation. Documentation does not replace the actual API contract.

## Developer API keys

Developer access belongs to an existing AFRIK user account. An eligible account must satisfy the application readiness requirements, activate Developer Mode, and create a key with only the scopes it needs. Keys are presented using `Authorization: Bearer <prefix.secret>`.

Mainnet/live access is separately gated by the developer compliance workflow and explicit administrator approval. Keep keys on a trusted server. Never embed a secret Developer API key in browser JavaScript, mobile bundles, or a public repository.

See [Developer API](docs/DEVELOPER_API.md).

## Background processing

Bitcoin deposit scanning, withdrawal processing, Lightning reconciliation, fiat payout processing, webhook delivery, and related recovery tasks depend on the configured scheduler and queue workers. Register the Laravel scheduler using the deployment's cron/systemd mechanism and supervise queue workers with an appropriate process manager. A registered scheduled task is not proof that it is running.

See [Deployment](docs/DEPLOYMENT.md), [Operational health](docs/OPERATIONS_HEALTH.md), and [Operations checklist](docs/OPERATIONS_CHECKLIST.md).

## Testing

Use a dedicated test database. The test configuration must not point at a production database or a database containing customer funds.

```bash
php artisan test
```

The latest user-reported full suite for the source preceding this documentation refresh completed with **482 tests and 3,275 assertions passing**. This is a reported regression baseline, not a claim that tests were rerun while preparing these documentation changes.

See [API testing](docs/API_TESTING.md) for safe test and API smoke-test guidance.

## Repository structure

```text
app/
  Console/Commands/       Scheduled scanning, execution, reconciliation and recovery
  Core/                   Financial contracts and core invariants
  Http/Controllers/        Customer, developer and administrator APIs
  Http/Middleware/         Authentication, scopes, permissions and request logging
  Jobs/                    Queue-driven work
  Middleware/              Provider routing, adapters, policies and webhook handling
  Models/                  Users, wallets, transactions, ledger and developer entities
  Services/                Bitcoin, Lightning, ledger, fiat and security services
bootstrap/                 Laravel application bootstrap
config/                    Application and integration configuration
database/migrations/       PostgreSQL schema evolution
docs/                      Maintained project and API documentation
public/                    Laravel HTTP front controller and web-server rules
routes/                    API and console routes
storage/                   Runtime storage, logs and private files
tests/                     Automated tests
```

## Security and responsible operation

Read [SECURITY.md](SECURITY.md) before reporting a vulnerability. Do not commit `.env`, credentials, RPC passwords, LND macaroons, private keys, customer documents, database dumps, or unredacted production logs. Do not use the production environment for test suites or destructive migration experiments.

## License

This project includes a root [`LICENSE`](LICENSE) file. Read that file for the exact license terms. Third-party dependencies, Bitcoin Core, LND, and payment-provider services remain subject to their own licenses and terms.

## Contributing

Contributions affecting ledger posting, reservations, idempotency, payout authorization, webhook processing, or reconciliation must include tests for successful processing, validation failures, duplicates, concurrency, and uncertain outcomes. Update the API and operational documentation whenever routes, payloads, response shapes, scopes, permissions, financial state transitions, or provider contracts change.
