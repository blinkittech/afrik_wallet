# Afrik

**An African-native Bitcoin financial infrastructure platform.**

Afrik is an open-source financial technology platform built to make
Bitcoin practical for everyday use and to connect Bitcoin with the wider
financial system.

Afrik provides the underlying wallet, custody, ledger, payment, and
integration infrastructure. It supports Bitcoin Layer 1 and the
Lightning Network, enabling individuals and businesses to hold, receive,
send, and use Bitcoin through applications built on the platform.

Afrik is also the foundation on which products can be built. **N9NE is a
product built from Afrik's infrastructure**, using its Bitcoin, ledger,
and payment capabilities to deliver a focused Bitcoin-to-local-fiat
payout experience. N9NE is not the name of this repository or a
replacement for Afrik.

Afrik's payment architecture is designed for global reach. Local-fiat
payouts are a general payment capability, not a Mobile Money feature. A
payout may be delivered through whichever supported local payment rail
and provider are available for the destination country and currency.
Mobile Money is one possible rail among many.

Afrik also provides a scoped Developer API so applications and
businesses can integrate supported wallet and payment capabilities into
their own services.

> **Product and custody note:** Afrik supports a custodial wallet model.
> Customer-facing balances are maintained by Afrik's financial ledger
> and are not necessarily equivalent to individual on-chain UTXOs.
> Production custody requires documented key-management, access-control,
> backup, recovery, monitoring, and incident-response procedures. Do not
> interpret this repository's existence as proof that a production
> custody operation has completed those reviews.

> **Operational warning:** Start with an isolated development
> environment and Bitcoin `testnet4`. Keep Bitcoin broadcasts, Lightning
> payments, and local-fiat payout execution disabled until the
> deployment, custody, compliance, security, ledger, reconciliation, and
> provider controls have been reviewed and approved.

## Afrik platform capabilities

### Custodial Bitcoin wallets

-   Provides wallet and address services through the Bitcoin Core
    integration.
-   Generates deposit addresses and scans for incoming Bitcoin
    transactions.
-   Tracks on-chain transactions and confirmation progress.
-   Maintains customer financial balances through the internal ledger.
-   Supports controlled Bitcoin withdrawal workflows.
-   Separates customer ledger balances from the platform's underlying
    on-chain wallet balances.

### Bitcoin Layer 1

-   Authenticated Bitcoin Core JSON-RPC integration.
-   Wallet and address operations.
-   Incremental deposit scanning and confirmation refresh.
-   On-chain transaction tracking.
-   Withdrawal preparation, authorization, execution, and
    reconciliation.

### Lightning Network

-   LND REST integration through the application's Lightning
    infrastructure.
-   Incoming invoice workflows.
-   Outgoing Lightning payment workflows.
-   Payment status tracking and reconciliation.
-   Network configuration and validation for Bitcoin Core and LND.

### Global local-fiat payout infrastructure

Afrik treats **local-fiat payout** as a global payment capability. It is
not defined by a particular country, provider, currency, or payment
rail.

The payout architecture is designed to support:

-   Bitcoin valuation and local-fiat payout quotes.
-   Country- and currency-aware payout eligibility.
-   Rail- and operator-aware routing.
-   Provider-neutral adapters behind middleware contracts.
-   Provider submission, webhook handling, settlement, and
    reconciliation.
-   Consistent ledger reservations and settlement rules across payout
    providers and rails.
-   Future integration of bank transfers, Mobile Money, and other
    supported local payment methods, depending on country and provider
    availability.

**Current implementation status:** The currently implemented local-fiat
payout corridor is BTC-to-XAF in Cameroon, using CamPay as the active
provider and Mobile Money as the delivery rail. This is the current
implementation of the broader local-fiat payout capability. It does not
limit the product architecture or definition to Mobile Money, Cameroon,
or XAF. Other countries, currencies, providers, and payout rails must
not be represented as live until they have been implemented, configured,
and verified.

CamPay is the only currently active payout provider. Keep
provider-specific behavior inside its adapter and integration boundary.
The core financial ledger remains the source of truth for customer
balances, reservations, and financial settlement.

### Financial ledger and controls

-   Double-entry ledger accounts, transactions, and entries.
-   Balance calculation from posted ledger entries.
-   Available, reserved, and pending balance calculations.
-   Funds reservation and release for supported payout workflows.
-   Idempotency and duplicate-operation protection.
-   Transaction authorization and policy checks.
-   Provider-result verification and settlement.
-   Reconciliation of Bitcoin, Lightning, and local-fiat payout
    operations.
-   Activity logging and financial event notifications.

Unknown or ambiguous provider outcomes must remain unresolved and
reserved for reconciliation. Do not blindly retry, refund, or release
funds when a provider outcome is uncertain. An HTTP success response is
not proof of financial settlement.

## Products built on Afrik

Afrik is the underlying platform and infrastructure. Products built on
Afrik may use selected platform capabilities and may expose their own
product-specific user experiences, workflows, and commercial offerings.

### N9NE

N9NE is a product built from Afrik. It uses Afrik's Bitcoin, wallet,
ledger, and payment infrastructure to focus on Bitcoin-to-local-fiat
payouts.

N9NE's product focus is to make Bitcoin useful for payments across
markets by enabling Bitcoin value to be paid out in supported local
currencies through the available local payment rails. Mobile Money can
be one delivery method, but it is not the definition of N9NE's payout
capability.

N9NE should therefore be understood as a product built on Afrik, while
Afrik remains the platform and the owner of the underlying
infrastructure described in this repository.

## How Afrik works

Afrik separates product experiences and integrating applications from
the underlying financial controls and payment rails.

1.  A customer uses an Afrik-powered product or integrating application.
2.  Afrik maintains the customer's internal wallet balance and
    transaction records.
3.  When Bitcoin is received, the platform detects and tracks the
    on-chain transaction and applies the relevant ledger treatment
    according to the confirmation and posting rules.
4.  When a customer initiates a payment or payout, Afrik validates the
    request, authorization, available balance, policy limits, quote, and
    idempotency requirements.
5.  The relevant payment rail processes the operation, such as Bitcoin
    Layer 1, Lightning, or a supported local-fiat payout rail.
6.  For a local-fiat payout, middleware checks destination country,
    currency, rail, operator, and provider capabilities, then dispatches
    through the configured provider adapter.
7.  Afrik verifies the provider outcome, applies the appropriate
    settlement or reversal through the core financial contracts, updates
    the transaction state, and reconciles provider records.

This is a high-level platform flow. Consult the implementation and tests
for the exact lifecycle and state transitions of each operation.

## Balance terminology

A custodial wallet must distinguish the customer's account balance from
the assets held by the platform.

-   **Ledger balance:** The customer's balance calculated from posted
    ledger entries.
-   **Available balance:** Funds currently eligible for a new operation.
-   **Reserved balance:** Funds committed to an operation that has not
    completed.
-   **Pending balance:** Funds awaiting the required confirmation,
    provider result, or settlement condition.
-   **On-chain wallet balance:** Bitcoin reported by the underlying
    Bitcoin wallet infrastructure. It is a platform-level wallet measure
    and is not automatically identical to the sum of customer available
    balances.

Never manually edit balances to resolve a discrepancy. Investigate the
underlying transactions and ledger entries, then use the approved
correction and reconciliation process.

## Developer API

The versioned Developer API is under `/api/v1`. It provides scoped
access to supported wallet, balance, address, transaction, deposit,
payment request, Bitcoin payout, Lightning, and local-fiat payout
operations.

User account registration and authentication are handled by the existing
`User` model and `UserAuthController`. The `/api/auth` routes provide
registration, login, password recovery and reset, email verification,
profile completion, two-factor setup and challenge flows, recovery-code
management, and logout. The same `User` identity is used throughout the
wallet, ledger, Bitcoin, Lightning, local-fiat payout, and Developer
infrastructure.

The `users.uuid` column is the sole user primary key. Related tables
retain their established `user_id` columns, which reference
`users.uuid`. Do not introduce a second user identifier or a parallel
user identity model.

Developer access is a capability associated with the existing user
account. It remains separate from administrator privileges and from live
financial approval. Live API access must remain pending until compliance
has been reviewed and an administrator has explicitly approved it.

## Architecture at a glance

``` text
Products and integrating applications
                 |
                 v
              Afrik API
                 |
        Identity / authentication
        scopes / roles / audit logs
                 |
                 v
              Middleware
        policies / country and rail routing
        provider adapters / webhooks / recovery
                 |
           typed Core contracts
                 |
                 v
                Core
        balances / ledger / reservations
        idempotency / authorization /
        settlement / reversals
                 |
                 v
              PostgreSQL
```

See [Architecture](docs/ARCHITECTURE.md), [API route security
matrix](docs/API_ROUTE_SECURITY_MATRIX.md), [Core and Middleware
boundaries](docs/CORE_MIDDLEWARE_BOUNDARIES.md), and [Product
readiness](docs/PRODUCT_READINESS.md).

## Technology

The current project documentation identifies:

-   PHP `^8.3`
-   Laravel `^13.17`
-   PostgreSQL
-   Bitcoin Core authenticated JSON-RPC
-   LND REST API
-   Provider-neutral local-fiat payout middleware, with CamPay currently
    active for the implemented Cameroon corridor
-   Laravel queues and scheduler for background operations

Check `composer.json`, `.env.example`, and the checked-out source for
authoritative version and configuration requirements.

## Quick start

``` bash
git clone YOUR_REPOSITORY_URL afrik
cd afrik
composer install
cp .env.example .env
php artisan key:generate
```

Create a dedicated PostgreSQL database and configure `.env` using the
exact variable names in the repository. Keep provider integrations and
financial execution disabled during initial setup.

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

Check Laravel's health endpoint:

``` bash
curl -i http://127.0.0.1:8000/up
```

This confirms that Laravel responds. It does not prove that PostgreSQL,
Bitcoin Core, LND, local-fiat payout providers, queues, or settlement
are healthy.

See [Local development](docs/LOCAL_DEVELOPMENT.md).

## Developer API keys

An eligible existing user must satisfy the account requirements enforced
by the application, including verified email, completed profile, enabled
2FA, and active Developer Mode.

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

The key secret is displayed once. Store it in a password manager or
secure local secret store. Never commit it, paste it into chat, or embed
it in frontend/mobile code.

See [Developer API](docs/DEVELOPER_API.md).

## Testing

Automated tests must use a dedicated test database. The supplied
`phpunit.xml` forces `APP_ENV=testing`, `DB_CONNECTION=pgsql`, and
`DB_DATABASE=afrik_wallet_test`. Verify those settings and confirm that
the database is isolated from production before running tests.

``` bash
php artisan test
```

Never point tests at production or a database containing real customer
funds. See [API testing](docs/API_TESTING.md) and
[PostgreSQL](docs/POSTGRESQL.md).

## Production

Production requires more than a running Laravel process. It requires
reviewed custody operations, key-management controls, access
restrictions, TLS, database protection, backups, queue supervision,
scheduler configuration, monitoring, incident response, reconciliation,
compliance review, and approved financial execution settings.

Provider integration does not by itself authorize live payout execution.
Keep payout execution subject to deployment-level controls, provider
enablement, compliance policy, and operational approval. Unknown
provider outcomes must remain reserved until reconciled. Never manually
resubmit an uncertain payout.

Follow [Deployment](docs/DEPLOYMENT.md) and [Operations
checklist](docs/OPERATIONS_CHECKLIST.md).

## Documentation

  -------------------------------------------------------------------------------------
  Guide                                             Purpose
  ------------------------------------------------- -----------------------------------
  [Local development](docs/LOCAL_DEVELOPMENT.md)    Install, configure, migrate, run,
                                                    and troubleshoot

  [PostgreSQL](docs/POSTGRESQL.md)                  Application and isolated test
                                                    databases

  [Architecture](docs/ARCHITECTURE.md)              Custodial wallet model, ledger, and
                                                    payment lifecycle

  [API route security                               Customer, Developer API,
  matrix](docs/API_ROUTE_SECURITY_MATRIX.md)        administrator, and webhook access
                                                    controls

  [Core and Middleware                              Rules for financial Core, adapters,
  boundaries](docs/CORE_MIDDLEWARE_BOUNDARIES.md)   routing, and adding providers

  [Product readiness](docs/PRODUCT_READINESS.md)    Implemented surfaces and required
                                                    live verification evidence

  [Developer API](docs/DEVELOPER_API.md)            API access, keys, scopes, terminal
                                                    authentication

  [API testing](docs/API_TESTING.md)                Postman, curl, and safe acceptance
                                                    testing

  [Deployment](docs/DEPLOYMENT.md)                  Linux, web server, PHP-FPM, queues,
                                                    scheduler, backups

  [Operations                                       Custody, security, financial, and
  checklist](docs/OPERATIONS_CHECKLIST.md)          release controls
  -------------------------------------------------------------------------------------

## Repository layout

``` text
app/
  Console/Commands/       Scanning, execution, reconciliation and recovery
  Http/Controllers/Api/   API controllers
  Http/Middleware/        API authentication, scopes, logging and IP controls
  Jobs/                   Queued financial and webhook jobs
  Core/                   Financial contracts, outcomes, and settlement boundaries
  Middleware/             Provider adapters, policies, routing, webhooks and operations
  Models/                 Wallet, transaction, ledger and developer models
  Services/
    Bitcoin/              Bitcoin and local-fiat payout workflows
    Developer/            Developer API, payment requests and webhooks
    Fiat/                 Money and exchange-rate helpers
    Ledger/               Double-entry ledger
    Lightning/            LND and Lightning payment workflows
    Providers/             Provider integrations and compatibility helpers
    Security/             Security services
database/migrations/       Database schema
routes/api.php             API and provider webhook routes
routes/console.php         Scheduled financial operations
tests/                     Automated tests
docs/                      Setup, architecture, API and deployment guides
```

## Open-source licensing

This project is described as open source. Confirm that the repository
contains the intended `LICENSE` file and that its terms match the
project's distribution and contribution model before publishing or
claiming a specific license. Third-party packages, provider APIs,
Bitcoin Core, and LND remain subject to their own licenses and terms.

## Contributing

Changes to wallet accounting, ledger posting, reservations, idempotency,
provider callbacks, withdrawal authorization, local-fiat payout routing,
or reconciliation must include tests for success, failure, duplicate
requests, concurrency, and uncertain outcomes. Do not submit
credentials, customer data, private keys, or sensitive production logs.
