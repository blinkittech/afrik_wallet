# Afrik Wallet Core

**Open-source Bitcoin wallet and payment-processing engine for Africa.**

Afrik Wallet Core is the backend-only core extracted from the Afrik Wallet application. It contains the Bitcoin and Lightning services, financial ledger, transaction orchestration, payout controls, reconciliation processes, provider adapters, database schema, scheduled commands, and developer API.

This repository intentionally excludes the customer dashboard, administrator screens, Blade templates, frontend assets, and other presentation-layer components.

## What is included

### Core engine

- Bitcoin Core JSON-RPC integration.
- Bitcoin wallet and address services.
- Deposit address generation and deposit scanning.
- On-chain transaction tracking and confirmation refresh.
- Bitcoin withdrawal preparation, authorization, execution, and reconciliation.
- Lightning Network integration through LND REST.
- Incoming Lightning invoices and outgoing Lightning payment workflows.
- BTC-to-XAF Mobile Money quote, funding, payout, and settlement workflows for the Cameroon integration.
- CamPay provider adapter and webhook handling.
- Fiat exchange-rate and Bitcoin market-price services.
- Developer payment requests and webhook delivery.

### Financial controller and accounting

The financial control responsibilities are implemented across the ledger and transaction-control services, rather than in a UI controller.

- Double-entry ledger accounts, transactions, and entries.
- Customer balance calculation from posted ledger entries.
- Available, reserved, and pending balance calculations.
- Funds reservation and release for supported payout workflows.
- Idempotency and duplicate-operation protection.
- Transaction authorization and policy checks.
- Provider-result verification and settlement.
- Reconciliation of Bitcoin, Lightning, and Mobile Money operations.
- Activity logging and financial event notifications.

**Core Engine:** coordinates the business operation and selects the appropriate payment rail.

**Financial Controller:** enforces financial rules, controls reservations and ledger posting, and ensures that an operation is not treated as settled until its outcome is verified.

Unknown or ambiguous provider outcomes must remain unresolved for reconciliation. Do not blindly retry, refund, or release funds when the provider outcome is uncertain.

### API and integrations

- Versioned developer API at `/api/v1`.
- Developer API key authentication and scope enforcement.
- Per-key rate limiting and request logging.
- Bitcoin wallet, balance, address, transaction, and deposit endpoints.
- Developer payment request endpoints.
- Bitcoin payout endpoints with separate authorization.
- Lightning invoice and payment endpoints.
- Cameroon BTC-to-XAF Mobile Money endpoints.
- CamPay provider webhook endpoint at `/api/webhooks/campay/btc-mobile-money`.

The API routes in this repository are the existing **developer API and provider webhook routes**. This extraction does not add a general customer/mobile-app authentication API. A consuming application must provide its own customer-facing API/authentication layer or implement one against these services.

## Architecture

```text
Developer API Clients / Integrating Applications
                    |
                    v
             Laravel API Routes
                    |
          API Key + Scope + Rate Limit
                    |
                    v
              Core Engine
       +------------+-------------+
       |            |             |
   Bitcoin       Lightning     Mobile Money
   Services       Services       Services
       |            |             |
       +------------+-------------+
                    |
                    v
          Financial Controller
       +------------+-------------+
       |            |             |
   Balance       Reservation   Idempotency
   Control       & Release      & Policy
       |            |             |
       +------------+-------------+
                    |
                    v
             Double-entry Ledger
                    |
                    v
               PostgreSQL
                    |
                    v
       Reconciliation / Audit / Events
                    |
        +-----------+-----------+
        |           |           |
   Bitcoin Core    LND        CamPay
```

See [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md) for the component map and financial lifecycle.

See [`docs/POSTGRESQL.md`](docs/POSTGRESQL.md) for database creation, Laravel configuration, and safe PostgreSQL test setup.

## Current scope and limitations

- The supplied implementation is Bitcoin-focused, with on-chain and Lightning functionality.
- The Mobile Money integration in this source is the Cameroon BTC-to-XAF flow through CamPay. This repository does not establish that other African corridors are live.
- Direct Bitcoin merchant checkout integrations are not included as a completed production capability.
- The existing developer API has live-access/compliance gates. The web-based administrator interface used to review compliance applications is deliberately excluded from this backend-only repository. A deployment must provide a controlled administrator workflow for compliance approval.
- The existing API key creation and management screens are excluded. This extraction includes CLI commands for sandbox Developer Mode activation, API key creation, and API key revocation. Mainnet key creation requires the existing compliance approval state and an explicit `--confirm-live` acknowledgement. Do not create keys by directly inserting unhashed secrets into the database.
- Some existing source documentation may describe an earlier API surface. The route definitions in `routes/api.php` are the source of truth for the endpoints included here.

## Technology

- PHP `^8.3`
- Laravel `^13.17`
- PostgreSQL
- Bitcoin Core JSON-RPC
- LND REST API
- CamPay provider integration
- PHPUnit

## Requirements

- PHP version supported by the Composer constraints.
- Composer.
- PostgreSQL.
- A Bitcoin Core node with wallet RPC enabled for Bitcoin operations.
- An LND node for Lightning operations.
- CamPay credentials and webhook configuration for the Cameroon Mobile Money integration.
- A queue worker and Laravel scheduler for background operations.

The application can be installed and its non-network-dependent services explored without connecting live financial providers. Provider integrations remain disabled by default in `.env.example`.

## Local setup

1. Clone the repository.

   ```bash
   git clone YOUR_REPOSITORY_URL afrik-wallet-core
   cd afrik-wallet-core
   ```

2. Install PHP dependencies.

   ```bash
   composer install
   ```

3. Create the local environment file and application key.

   ```bash
   cp .env.example .env
   php artisan key:generate
   ```

4. Create a PostgreSQL database and configure the `DB_*` variables in `.env`.

5. Run migrations.

   ```bash
   php artisan migrate
   ```

6. Start the API server.

   ```bash
   php artisan serve
   ```

The API is served under `/api`. The health endpoint is `/up`.

## Bitcoin and Lightning configuration

All external financial integrations are disabled by default. Configure credentials only in the local environment or a secrets manager.

For Bitcoin Core, configure:

- `BITCOIN_RPC_ENABLED`
- `BITCOIN_RPC_URL`
- `BITCOIN_RPC_USER`
- `BITCOIN_RPC_PASSWORD`
- `BITCOIN_RPC_WALLET`
- `BITCOIN_NETWORK`

For LND, configure the `LND_*` variables and provide the TLS certificate and macaroon through secure filesystem paths. Keep LND REST and gRPC private. Do not expose them directly to the public internet.

For CamPay, configure the `CAMPAY_*` variables and the BTC-to-Mobile-Money settings only after the provider account, webhook verification, and operational controls are ready.

## Financial safety defaults

The sample environment deliberately sets:

```dotenv
BITCOIN_PAYOUTS_ENABLED=false
BITCOIN_PAYOUTS_BROADCAST_ENABLED=false
BITCOIN_PAYOUTS_EXECUTION_HOLD=true
LND_ENABLED=false
CAMPAY_PAYOUTS_ENABLED=false
BTC_MOBILE_MONEY_ENABLED=false
```

Do not enable live payouts or broadcasts simply to test the application. Begin with Bitcoin regtest/testnet and provider sandbox environments. Review all payout gates, fee limits, network settings, provider callbacks, ledger invariants, and reconciliation behavior before any live deployment.

Never:

- Commit `.env`, API secrets, RPC credentials, macaroons, TLS private keys, or provider credentials.
- Run payout-processing commands against a live environment as a diagnostic.
- Retry an uncertain financial operation with a new idempotency key.
- Release a reservation or issue a refund solely because a provider request timed out.
- Assume a successful HTTP response means the financial operation has settled.

## Developer API key provisioning without a dashboard

The web-based developer dashboard is not part of this repository. For controlled sandbox setup, the core includes CLI equivalents:

1. Ensure the user already exists, has verified email, completed their profile, and enabled two-factor authentication.
2. Activate sandbox Developer Mode:

   ```bash
   php artisan afrik:developer:activate USER_ID
   ```

3. Create a scoped sandbox API key:

   ```bash
   php artisan afrik:developer-key:create USER_ID "Local integration" wallet:read wallet:receive transactions:read --expires=90
   ```

4. Copy the secret API key from the command output immediately. Only the SHA-256 hash is stored.
5. Revoke a key when it is no longer needed:

   ```bash
   php artisan afrik:developer-key:revoke API_KEY_ID
   ```

   Add `--force` only when revocation is being performed through a controlled non-interactive administrative process.

The key creation command supports the route scopes, including `mobile_money:quote`, `mobile_money:read`, and `mobile_money:authorize`. Mainnet key creation additionally requires the developer account to have approved live compliance access and the operator to pass `--confirm-live`. Never issue live credentials to an unapproved account.

## Background processing

The Laravel scheduler in `routes/console.php` registers deposit scanning, payout processing, reconciliation, notifications, Mobile Money reconciliation, and developer webhook recovery.

For local development, inspect scheduled tasks first:

```bash
php artisan schedule:list
```

Run a queue worker when queue-backed jobs are required:

```bash
php artisan queue:work
```

A production scheduler normally invokes `php artisan schedule:run` once per minute. Production operation requires a separate deployment and risk review. See the safety guidance above before enabling any financial command.

## Tests

The included test suite covers ledger behavior, Bitcoin and Mobile Money financial workflows, Lightning integration safety, developer API behavior, payment requests, and webhook delivery.

The test configuration uses PostgreSQL and expects a dedicated database named `afrik_test` by default. Create that database and use a non-production database account before running:

```bash
php artisan test
```

Do not point the test suite at a production database. Tests and migrations must be run in an isolated development/test environment.

## Repository layout

```text
app/
  Console/Commands/       Scanning, execution, reconciliation and recovery
  Http/Controllers/Api/   Developer API controllers
  Http/Middleware/        API authentication, scopes, logging and IP controls
  Jobs/                   Queued financial and webhook jobs
  Models/                 Wallet, transaction, ledger and developer models
  Observers/              Transaction notification observer
  Providers/              Provider bindings and application bootstrapping
  Services/
    Bitcoin/              Bitcoin and Mobile Money workflows
    Developer/            Developer API, payment requests and webhooks
    Fiat/                 Money and exchange-rate helpers
    Ledger/               Double-entry ledger
    Lightning/            LND and Lightning payment workflows
    Providers/             Payment provider contracts and adapters
    Security/             2FA and Turnstile services
database/
  migrations/             Database schema
  factories/              Test model factories
routes/
  api.php                 API and provider webhook routes
  console.php             Scheduled financial operations
tests/                    Unit and feature tests
```

## Licensing

Licensed under the [Apache License, Version 2.0](LICENSE).

The license applies to this repository's original code. Third-party packages, provider APIs, Bitcoin Core, and LND remain subject to their own licenses and terms.

## Contributing

Contributions should preserve financial correctness and security. Changes to ledger posting, reservations, idempotency, provider callbacks, payout authorization, or reconciliation should include tests covering success, failure, duplicate requests, concurrency, and uncertain outcomes.

Do not submit real credentials, customer data, production logs containing sensitive information, or private infrastructure details in issues or pull requests.
