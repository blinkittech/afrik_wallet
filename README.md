# Afrik Wallet Core

**Bitcoin wallet, Lightning, ledger, and payment-processing
infrastructure with a scoped Developer API.**

Afrik Wallet Core is an independent backend service for managing Bitcoin
wallets and payment flows, processing Lightning payments, coordinating
Mobile Money operations, maintaining a double-entry financial ledger,
and exposing controlled capabilities through a versioned Developer API.

It is designed to run as a standalone service. Integrating applications
and developer clients communicate with it through its API and configured
provider integrations.

> **Operational warning:** Start with an isolated development
> environment and Bitcoin `testnet4`. Do not enable mainnet broadcasts,
> live payouts, or live Mobile Money operations until deployment,
> compliance, security, ledger, reconciliation, and provider controls
> have been reviewed and approved.

## Capabilities

### Bitcoin

-   Bitcoin Core authenticated JSON-RPC integration.
-   Wallet and address services.
-   Deposit address generation, scanning, and confirmation refresh.
-   On-chain transaction tracking.
-   Bitcoin withdrawal preparation, authorization, execution, and
    reconciliation.

### Lightning

-   LND REST integration.
-   Incoming invoice workflows.
-   Outgoing Lightning payment workflows.
-   Payment status tracking and reconciliation.

### Mobile Money

-   Cameroon BTC-to-XAF Mobile Money flow through the Cameroon MOMO providers
    adapter.
-   Quote, funding, payout, webhook, and settlement workflows
    implemented for that corridor.
-   This does not imply that other African corridors are implemented or
    live.

### Ledger and financial controls

-   Double-entry ledger accounts, transactions, and entries.
-   Balance calculation from posted ledger entries.
-   Available, reserved, and pending balance calculations.
-   Funds reservation and release for supported payout workflows.
-   Idempotency and duplicate-operation protection.
-   Transaction authorization and policy checks.
-   Provider-result verification and settlement.
-   Reconciliation of Bitcoin, Lightning, and Mobile Money operations.
-   Activity logging and financial event notifications.

Unknown or ambiguous provider outcomes must remain unresolved for
reconciliation. Do not blindly retry, refund, or release funds when a
provider outcome is uncertain. An HTTP success response is not proof of
financial settlement.

### Developer API

The versioned Developer API is under `/api/v1` and includes: - API-key
authentication, scope enforcement, per-key rate limiting, and request
logging. - Wallet, balance, address, transaction, and deposit
operations. - Developer payment requests. - Bitcoin payout endpoints
with separate authorization. - Lightning invoice and payment
endpoints. - Cameroon BTC-to-XAF Mobile Money endpoints. - MOMO
webhook endpoint at `/api/webhooks/momo/btc-mobile-money`.

The Developer API is not customer login authentication. This service
does not provide general customer registration, login, email
verification, profile completion, or 2FA setup HTTP endpoints.
Integrating applications must provide their own customer-facing identity
layer.

## Architecture

``` text
Developer clients / integrating applications
                    |
                    v
                Laravel API
                    |
       API keys, scopes, rate limits,
             request logging
                    |
                    v
               Core services
        +-----------+------------+
        |           |            |
     Bitcoin     Lightning   Mobile Money
        |           |            |
        +-----------+------------+
                    |
                    v
        Financial controls and ledger
        +-----------+------------+
        |           |            |
     Balances   Reservations  Idempotency
        |           |            |
        +-----------+------------+
                    |
                    v
                PostgreSQL
                    |
                    v
       Audit, events and reconciliation
```

See [Architecture](docs/ARCHITECTURE.md).

## Technology and requirements

-   PHP `^8.3`
-   Laravel `^13.17`
-   PostgreSQL
-   Bitcoin Core JSON-RPC for Bitcoin operations
-   LND REST API for Lightning operations
-   MOMO credentials for the implemented Cameroon Mobile Money
    integration
-   Queue worker and Laravel scheduler for background operations
-   Composer and the PHP extensions required by the installed
    dependencies

Check `composer.json` and `.env.example` in the checked-out release for
authoritative requirements and environment variable names.

## Quick start

``` bash
git clone YOUR_REPOSITORY_URL afrik-wallet-core
cd afrik-wallet-core
composer install
cp .env.example .env
php artisan key:generate
```

Create a dedicated PostgreSQL database and configure `.env`. Example
local settings:

``` dotenv
APP_NAME="Afrik Wallet Core"
APP_ENV=local
APP_DEBUG=true
APP_URL=http://127.0.0.1:8000

DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=afrik_wallet_core
DB_USERNAME=afrik_app
DB_PASSWORD=CHANGE_THIS_LOCALLY

BITCOIN_NETWORK=testnet4
BITCOIN_RPC_ENABLED=false
BITCOIN_PAYOUTS_ENABLED=false
BITCOIN_PAYOUTS_BROADCAST_ENABLED=false
BITCOIN_PAYOUTS_EXECUTION_HOLD=true
LND_ENABLED=false
MOMO_PAYOUTS_ENABLED=false
BTC_MOBILE_MONEY_ENABLED=false
```

This is an abbreviated example, not a replacement for `.env.example`.
Preserve other required settings and use the exact variable names in the
repository.

Run migrations and inspect the application:

``` bash
php artisan config:clear
php artisan migrate
php artisan about
php artisan route:list --path=api
php artisan schedule:list
```

Start the local API:

``` bash
php artisan serve --host=127.0.0.1 --port=8000
```

Check health:

``` bash
curl -i http://127.0.0.1:8000/up
```

The health endpoint confirms Laravel responds. It does not prove Bitcoin
Core, LND, MOMO, queues, or settlement are healthy.

Full instructions: [Local development](docs/LOCAL_DEVELOPMENT.md).

## Running background processes

Use separate terminals locally:

``` bash
php artisan queue:work
```

``` bash
php artisan schedule:work
```

Inspect scheduled jobs before running workers:

``` bash
php artisan schedule:list
```

Only run workers needed for the feature under test. Keep financial
execution disabled during initial setup.

## Developer API keys

An eligible existing user must have verified email, completed profile,
enabled 2FA, and active Developer Mode.

Activate sandbox Developer Mode:

``` bash
php artisan afrik:developer:activate USER_ID
```

Create a least-privilege sandbox key:

``` bash
php artisan afrik:developer-key:create USER_ID "Local integration" wallet:read transactions:read deposits:read --expires=90
```

Revoke a key:

``` bash
php artisan afrik:developer-key:revoke API_KEY_ID
```

The secret is displayed once. Only a hash is stored. Save the secret
directly in a password manager or secure local environment. Never paste
it into chat, commit it, or embed it in frontend/mobile code.

See [Developer API access](docs/DEVELOPER_API.md) for account
prerequisites, scope reference, terminal authentication, Postman,
rotation, and revocation.

## Testing

Automated tests use a dedicated test database. The supplied
configuration expects PostgreSQL database `afrik_test` by default.
Confirm `phpunit.xml` and the test environment, then run:

``` bash
php artisan test
```

Never point automated tests at production or a database containing real
customer funds.

See [API testing](docs/API_TESTING.md) for HTTP acceptance testing.

## Production deployment

A production installation requires Nginx or an equivalent web server,
PHP-FPM, TLS, PostgreSQL, queue supervision, scheduler configuration,
backups, monitoring, secrets management, and a reviewed
financial-control configuration.

Follow [Production deployment](docs/DEPLOYMENT.md) and [Operations
checklist](docs/OPERATIONS_CHECKLIST.md).

## Financial safety

The sample environment deliberately disables financial execution:

``` dotenv
BITCOIN_PAYOUTS_ENABLED=false
BITCOIN_PAYOUTS_BROADCAST_ENABLED=false
BITCOIN_PAYOUTS_EXECUTION_HOLD=true
LND_ENABLED=false
MOMO_PAYOUTS_ENABLED=false
BTC_MOBILE_MONEY_ENABLED=false
```

Never commit `.env`, API secrets, RPC credentials, macaroons, TLS
private keys, or provider credentials. Never retry an uncertain
financial operation with a new idempotency key. Do not release
reservations or issue refunds solely because a provider request timed
out.

## Documentation

  ------------------------------------------------------------------------------
  Guide                                      Contents
  ------------------------------------------ -----------------------------------
  [Local                                     Install, configure, migrate, start,
  development](docs/LOCAL_DEVELOPMENT.md)    troubleshoot

  [PostgreSQL](docs/POSTGRESQL.md)           Application and isolated test
                                             databases

  [Architecture](docs/ARCHITECTURE.md)       Services, ledger, financial
                                             lifecycle

  [Developer API](docs/DEVELOPER_API.md)     Provisioning, API keys, terminal
                                             authentication

  [API testing](docs/API_TESTING.md)         Postman, curl, acceptance-test
                                             sequence

  [Deployment](docs/DEPLOYMENT.md)           Linux, Nginx, PHP-FPM, queues,
                                             scheduler, backups

  [Operations                                Release and live-readiness
  checklist](docs/OPERATIONS_CHECKLIST.md)   checklist
  ------------------------------------------------------------------------------

## Repository layout

``` text
app/
  Console/Commands/       Scanning, execution, reconciliation and recovery
  Http/Controllers/Api/   Developer API controllers
  Http/Middleware/        API authentication, scopes, logging and IP controls
  Jobs/                   Queued financial and webhook jobs
  Models/                 Wallet, transaction, ledger and developer models
  Services/
    Bitcoin/              Bitcoin and Mobile Money workflows
    Developer/            Developer API, payment requests and webhooks
    Fiat/                 Money and exchange-rate helpers
    Ledger/               Double-entry ledger
    Lightning/            LND and Lightning payment workflows
    Providers/             Payment provider contracts and adapters
    Security/             2FA and security services
database/migrations/       Database schema
routes/api.php             Developer API and provider webhook routes
routes/console.php         Scheduled financial operations
tests/                     Automated tests
docs/                      Setup, architecture, API and deployment guides
```

## License

Licensed under the [Apache License, Version 2.0](LICENSE). Third-party
packages, provider APIs, Bitcoin Core, and LND remain subject to their
respective licenses and terms.

## Contributing

Changes to ledger posting, reservations, idempotency, provider
callbacks, payout authorization, or reconciliation must include tests
for success, failure, duplicate requests, concurrency, and uncertain
outcomes. Do not submit credentials, customer data, or sensitive
production logs.