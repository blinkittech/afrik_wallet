# AFRIK

**An API-first custodial Bitcoin wallet infrastructure.**

AFRIK is a custodial Bitcoin wallet infrastructure designed to provide secure Bitcoin custody, wallet management, deposits, withdrawals, and payment operations through Bitcoin Layer 1 and the Lightning Network.

AFRIK provides the financial foundation for products and applications that need Bitcoin wallet capabilities. Its core is responsible for wallet operations, custody, transaction processing, and ledger integrity. Additional capabilities can be connected through a separate middleware layer without coupling external payment providers or product-specific workflows to the wallet core.

The platform exposes these capabilities through the **AFRIK API**, allowing customer applications, merchant platforms, developer integrations, and administrative interfaces to consume the infrastructure.

This repository contains the backend infrastructure and API. Customer, developer, and administrator interfaces are separate applications and should consume the AFRIK API rather than implement financial or wallet logic independently.

> [!IMPORTANT]
> AFRIK is a **custodial wallet system**. Customer balances are maintained through the platform's internal ledger. They are not a direct representation of individual Bitcoin UTXOs or the platform's total node balance. Operating a custodial service requires appropriate legal and compliance review, secure key management, access control, infrastructure security, monitoring, backups, tested recovery, reconciliation, and incident response.

> [!CAUTION]
> Start with an isolated development environment and the configured test network. Keep financial execution disabled until deployment, custody, compliance, security, ledger, and reconciliation controls have been independently reviewed and approved. Never run test suites or migrations against a production database containing customer funds.

---

## 1. Core capabilities

### Bitcoin wallet core

The AFRIK core is responsible for custodial Bitcoin wallet operations.

- Bitcoin Core JSON-RPC integration.
- Wallet and receiving-address management.
- Deposit detection, scanning, and confirmation tracking.
- Ledger-backed deposit crediting.
- Withdrawal preparation and authorization.
- Transaction execution and reconciliation.
- Wallet-level balance and transaction management.

### Lightning Network

AFRIK supports Lightning Network operations through its LND integration.

- Incoming invoice creation and tracking.
- Outgoing payment preparation and authorization.
- Payment execution and settlement tracking.
- Payment-state refresh and reconciliation.
- Integration with the internal ledger.

### Financial ledger and controls

The internal ledger is the authoritative accounting system for customer funds.

- Double-entry ledger.
- Posted-ledger balance calculation.
- Available, reserved, and pending balance semantics.
- Atomic reservations and reservation lifecycle management.
- Idempotency and duplicate-operation protection.
- Transaction authorization and eligibility checks.
- Auditable financial operations.
- Reconciliation and recovery workflows.

---

## 2. AFRIK architecture

AFRIK is organized into three distinct layers. Each layer has a defined responsibility and communicates through controlled interfaces.

### Layer 1. Custodial wallet core

The core provides the fundamental Bitcoin wallet infrastructure.

Its responsibilities include:

- Custody and wallet management.
- Bitcoin Layer 1 operations.
- Lightning Network operations.
- Deposit and withdrawal processing.
- Ledger accounting.
- Balance calculation.
- Transaction authorization.
- Financial integrity and reconciliation.

The core does not own country-specific payment providers, local payment methods, or product-specific payout integrations.

Its responsibility is to maintain the integrity of custodial Bitcoin operations.

### Layer 2. Middleware

The middleware provides an extension and integration boundary between the custodial wallet core and external financial services.

It allows applications built on AFRIK to extend wallet functionality without introducing external provider dependencies into the core.

The middleware is responsible for:

- Defining integration contracts.
- Coordinating external financial operations.
- Managing local-payout workflows where enabled.
- Applying integration-specific policies and eligibility checks.
- Handling provider routing and capability selection.
- Managing external execution requests and responses.
- Processing callbacks and webhooks.
- Tracking settlement and reconciliation.
- Coordinating ledger reservations and final financial outcomes through approved core services.

Local payouts are treated as a generic middleware capability. The middleware should not be structurally tied to a particular country, currency, payment rail, or provider.

Individual products consuming AFRIK may configure and expose their own local payment methods and provider integrations. Those choices must not redefine or complicate the custodial wallet core.

The AFRIK core ledger remains authoritative for customer balances. External provider responses must never independently determine available Bitcoin balances.

### Layer 3. AFRIK API

The AFRIK API exposes the core and approved middleware capabilities to external applications.

It provides authenticated interfaces for:

- Customer wallet operations.
- Bitcoin deposits and withdrawals.
- Lightning operations.
- Wallet and transaction information.
- Account and security settings.
- Developer application management.
- API key and permission management.
- Administrative operations.
- Middleware-backed operations where enabled.

Applications consume the AFRIK API through its documented authentication, authorization, validation, and transaction workflows.

The API is the access layer. It does not transfer responsibility for financial accounting or transaction execution to the frontend.

### Architecture flow

```text
              Applications and Products
                         |
          +--------------+--------------+
          |              |              |
      Customer App   Developer App   Admin Portal
          |              |              |
          +--------------+--------------+
                         |
                     AFRIK API
                         |
             Authentication and Access
                         |
             +-----------+-----------+
             |                       |
       Custodial Wallet         Middleware
            Core              Integration Layer
             |                       |
      +------+-------+       +-------+--------+
      |              |       |                |
  Bitcoin L1     Lightning  Local Payouts   External
      |              |      Workflows     Integrations
      |              |       |                |
      +--------------+-------+----------------+
                         |
                  Core Ledger
                         |
                    PostgreSQL
```

**Important architectural boundary:** Middleware integrations must use approved core contracts and services when an operation affects customer funds. They must not bypass ledger controls, directly manipulate customer balances, or independently determine settlement of custodial Bitcoin transactions.

See [Architecture](docs/ARCHITECTURE.md) and [Core/Middleware boundaries](docs/CORE_MIDDLEWARE_BOUNDARIES.md).

---

## 3. Core financial principles

1. **The ledger is authoritative.** Provider responses and node balances do not independently determine a customer's available balance.
2. **Reserve before execution.** Outgoing financial operations must pass authorization and policy checks and reserve the required amount before execution.
3. **Idempotency is mandatory.** Retryable financial operations must use the original idempotency key for the same logical request.
4. **Uncertain outcomes remain uncertain.** Do not blindly retry, refund, release a reservation, or submit a second payment when an external outcome is unknown. Reconcile first.
5. **Settlement is not HTTP success.** A successful API response may mean only that a request was accepted or authorized. The actual transaction state and reconciliation result must be checked.
6. **Core and middleware remain separated.** External integrations must not introduce provider-specific assumptions into custodial wallet accounting.
7. **Access is controlled.** Customer, developer, and administrator access remain distinct, with scoped developer keys and explicit administrator permissions.

---

## 4. Technology stack

- PHP `^8.3`
- Laravel `^13.17`
- PostgreSQL
- Bitcoin Core JSON-RPC
- LND REST API
- Laravel queues, scheduler, cache, and filesystem abstractions

The `composer.json`, `composer.lock`, configuration files, and migrations in this repository are authoritative for exact dependency and runtime requirements.

---

## 5. Getting started

### Requirements

- PHP 8.3 or newer with the extensions required by Laravel and Composer.
- Composer 2.
- PostgreSQL.
- A web server or PHP's local development server.
- Node.js is not required by this backend repository unless frontend build tooling is added.

### Installation

```bash
git clone YOUR_REPOSITORY_URL afrik
cd afrik
composer install
cp .env.example .env
php artisan key:generate
```

Create a dedicated PostgreSQL database and application role. Configure the database connection and application URL in `.env`.

Keep financial execution disabled in a new environment until its configuration and operational controls have been reviewed.

```bash
php artisan config:clear
php artisan migrate
php artisan about
php artisan route:list --path=api
php artisan schedule:list
```

Start AFRIK locally:

```bash
php artisan serve --host=127.0.0.1 --port=8000
```

The health endpoint is available at `GET /up`. It confirms that the application responds. It does not certify database, node, queue, scheduler, or financial processing health.

See [Local development](docs/LOCAL_DEVELOPMENT.md), [PostgreSQL](docs/POSTGRESQL.md), and [Deployment](docs/DEPLOYMENT.md).

---

## 6. Consuming the AFRIK API

AFRIK is designed to be consumed by independent applications. The backend provides the financial infrastructure, while applications provide the user experience and product-specific functionality.

### API surfaces

| API surface | Prefix | Authentication | Consumer |
|---|---|---|---|
| Customer API | `/api` | Customer bearer token | Customer applications |
| Developer API v1 | `/api/v1` | Scoped Developer API key as bearer token | Merchant and third-party integrations |
| Administrator API | `/api/admin` | Customer bearer token plus administrator entitlement and permission | Administration applications |

Customer identity and developer portal management endpoints are documented separately from the versioned integration API. Webhook endpoints are registered under `/api/webhooks`.

### Recommended consumption flow

**1. Customer applications**

Customer applications authenticate users and consume the customer API for wallet information, account settings, deposits, withdrawals, transaction history, and other enabled wallet capabilities.

**2. Developer integrations**

External developers create applications, manage API keys, configure permissions, and consume the versioned Developer API from trusted backend environments.

**3. Administrator applications**

Administrative interfaces consume protected endpoints for platform configuration, account administration, monitoring, risk controls, and operational management.

**4. Product-specific middleware integrations**

Products built on AFRIK may consume middleware-backed capabilities when those capabilities are enabled and exposed through the API. The consuming product is responsible for presenting its supported services and payment options to its users.

### API documentation

Start with the [complete AFRIK API reference](docs/API_REFERENCE.md). It lists the registered API routes, access requirements, and controller handlers.

Additional guides:

- [Customer API](docs/USER_API.md)
- [Developer API](docs/DEVELOPER_API.md)
- [Administrator API](docs/ADMIN_API.md)
- [API security matrix](docs/API_ROUTE_SECURITY_MATRIX.md)
- [API testing](docs/API_TESTING.md)
- [Provider integration](docs/PROVIDER_INTEGRATION.md)
- [Lightning integration](docs/LIGHTNING-INTEGRATION.md)

API paths, authentication requirements, validation rules, and response structures must always be checked against the current implementation. Documentation does not replace the actual API contract.

---

## 7. Developer API keys

Developer access belongs to an existing AFRIK user account.

An eligible account must satisfy the application readiness requirements, activate Developer Mode, and create an API key with only the required scopes.

Keys are presented using:

```http
Authorization: Bearer <prefix.secret>
```

Live access is separately gated by the developer compliance workflow and explicit administrator approval.

Keep secret developer keys on trusted servers. Never embed a secret Developer API key in browser JavaScript, mobile application bundles, or a public repository.

See [Developer API](docs/DEVELOPER_API.md).

---

## 8. Background processing

The following operations depend on configured scheduler and queue workers:

- Bitcoin deposit scanning.
- Withdrawal processing.
- Lightning reconciliation.
- Middleware-backed financial workflows.
- Webhook processing.
- Settlement and reconciliation.
- Recovery and operational maintenance tasks.

Register the Laravel scheduler using the deployment's cron or systemd mechanism. Supervise queue workers with an appropriate process manager.

A registered scheduled task is not proof that it is running.

See [Deployment](docs/DEPLOYMENT.md), [Operational health](docs/OPERATIONS_HEALTH.md), and [Operations checklist](docs/OPERATIONS_CHECKLIST.md).

---

## 9. Testing

Use a dedicated test database. The test configuration must never point at a production database or a database containing customer funds.

```bash
php artisan test
```

The latest user-reported full regression suite for the source preceding this documentation refresh completed with **482 tests and 3,275 assertions passing**. This is a reported regression baseline, not a claim that tests were rerun while preparing these documentation changes.

See [API testing](docs/API_TESTING.md) for safe test and API smoke-test guidance.

---

## 10. Repository structure

```text
app/
  Core/                   Custodial wallet contracts and financial invariants
  Http/
    Controllers/          Customer, developer and administrator API controllers
    Middleware/           Authentication, scopes, permissions and request logging
  Jobs/                   Queue-driven processing
  Middleware/             External integration and local-payout workflows
  Models/                 Users, wallets, transactions, ledger and developer entities
  Services/               Bitcoin, Lightning, ledger and security services
  Console/Commands/       Scanning, execution, reconciliation and recovery

bootstrap/                 Application bootstrap
config/                    Application and integration configuration
database/migrations/       PostgreSQL schema evolution
docs/                      Project and AFRIK API documentation
public/                    HTTP front controller and web-server rules
routes/                    API and console routes
storage/                   Runtime storage, logs and private files
tests/                     Automated tests
```

The core and middleware directories have separate responsibilities. Changes to external integrations must preserve the core's financial invariants and use approved integration contracts.

---

## 11. Security and responsible operation

Read [SECURITY.md](SECURITY.md) before reporting a vulnerability.

AFRIK includes an independent Python security verification toolkit under `security/`.
It supplements, but does not replace, Laravel authorization, financial controls, or
host/network protections. The toolkit provides:

- A source and deployment configuration audit.
- A route-contract and middleware-baseline comparison.
- Read-only host checks for sensitive listeners, firewall status, `.env` permissions,
  and SSH/Fail2ban visibility.
- A safe unauthenticated API access probe using GET requests against protected endpoints.
- Redacted application-log monitoring.
- Release packaging checks that exclude secrets, runtime data, and private backups.
- Python unit tests for the security tooling.
- A dedicated five-attempts-per-minute limit on 2FA enrollment confirmation.
- Source-IP throttling for invalid Developer API credentials, applied before key-table lookup; valid keys retain the existing per-key request limit.

Run the toolkit from the repository root:

```bash
python3 -m unittest discover -s security/tests -v
python3 security/afrik_security.py audit --root .
python3 security/host_audit.py --root .
```

The host audit should be run on the actual VPS by an authorized operator. Use elevated
privileges when necessary to inspect host firewall and socket information. The audit
is read-only and does not configure the firewall, SSH, Fail2ban, Bitcoin Core, LND,
database services, or financial execution settings.

For a deployment-specific checklist, findings, limitations, and safe operating
instructions, see [Security hardening](docs/SECURITY_HARDENING.md) and
[Security policy](SECURITY.md). A clean static audit is not a penetration-test
certification and does not prove that the live VPS is secure.

Never commit:

- `.env` files or application credentials.
- Bitcoin RPC passwords.
- LND macaroons.
- Private keys or wallet secrets.
- Customer documents or personally identifiable information.
- Database dumps.
- Unredacted production logs.

Do not use the production environment for test suites or destructive migration experiments.

Custodial operations require secure key management, controlled access, monitoring, tested backups, recovery procedures, reconciliation, and incident response.

---

## 12. License

This project includes a root [`LICENSE`](LICENSE) file. Read that file for the exact license terms. Third-party dependencies, Bitcoin Core, and LND remain subject to their respective licenses and terms.

---

## 13. Contributing

Contributions affecting wallet custody, ledger posting, reservations, idempotency, transaction authorization, middleware execution, webhook processing, or reconciliation must include tests for:

- Successful processing.
- Validation and authorization failures.
- Duplicate requests.
- Concurrent operations.
- Failed external operations.
- Uncertain outcomes.
- Recovery and reconciliation.

Keep the architecture boundaries intact:

- The **core** owns custodial wallet operations and financial integrity.
- The **middleware** owns external integration workflows and their coordination with the core.
- The **AFRIK API** exposes approved capabilities to applications and integrations.
- **Products consuming AFRIK** own their user experience and product-specific presentation of external services.

Update the API and operational documentation whenever routes, payloads, response shapes, scopes, permissions, financial state transitions, or integration contracts change.