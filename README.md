# AFRIK Wallet Core

**Custodial Bitcoin Infrastructure for Africa**

AFRIK is a custodial Bitcoin wallet and financial infrastructure platform designed to make Bitcoin more accessible, practical, and usable across African markets.

It provides the foundational infrastructure required to build robust financial applications on top of Bitcoin, combining Bitcoin Layer 1 custody, Lightning Network payments, an authoritative financial ledger, provider-neutral local payout infrastructure, compliance controls, and comprehensive APIs.

AFRIK is built around a simple idea: **Bitcoin adoption should go beyond owning Bitcoin. People and businesses should be able to receive it, store it securely, send it efficiently, and access its value through supported local financial systems.**

AFRIK is not simply a wallet application. It is a financial infrastructure core designed to support complex transactions, multiple financial workflows, different markets, external integrations, and the operational requirements of modern financial systems.

---

## 1. What AFRIK Is

AFRIK is a custodial Bitcoin wallet and financial infrastructure platform supporting:

- **Bitcoin Layer 1:** On-chain Bitcoin deposits, withdrawals, address management, transaction tracking, and custody operations.
- **Bitcoin Layer 2:** Lightning Network payment infrastructure for faster and more efficient Bitcoin transactions.
- **Custodial wallet management:** Customer wallet accounts, balances, transaction records, and controlled access to Bitcoin operations.
- **Authoritative financial ledger:** A central accounting system responsible for recording financial movements and maintaining transaction integrity.
- **Local payouts:** Provider-neutral infrastructure for converting Bitcoin value into supported local currencies through external financial providers.
- **Multi-market infrastructure:** Configurable countries, currencies, payout corridors, recipient requirements, and provider integrations.
- **Customer APIs:** Interfaces for customer identity, wallet operations, transactions, Bitcoin, Lightning, compliance, and local payouts.
- **Developer APIs:** Secure interfaces for third-party applications to integrate with AFRIK.
- **Administration APIs:** Controls for platform settings, payout configuration, markets, risk, compliance, and operations.
- **Security and audit infrastructure:** Authentication, authorization, API scopes, environment isolation, request logging, and operational controls.

AFRIK separates Bitcoin custody from external local payout execution. This allows the wallet core to remain focused on Bitcoin and ledger integrity while the payout infrastructure handles the complexity of external financial systems.

## 2. Why AFRIK Exists

Bitcoin offers an opportunity to improve access to global financial infrastructure. However, adoption across African markets depends on more than access to a Bitcoin address.

Users need practical ways to:

- Receive Bitcoin.
- Store Bitcoin securely.
- Send Bitcoin to other wallets and services.
- Make faster payments using Lightning.
- Convert Bitcoin value into supported local currencies.
- Access funds through locally available financial services.
- Use financial applications that understand local markets, currencies, and payment requirements.

Financial infrastructure is fragmented across countries. Banking systems, payment providers, settlement processes, compliance requirements, and currency conventions vary significantly between markets.

Building financial products that operate across these environments requires much more than a wallet balance and a payment endpoint.

AFRIK addresses this challenge by providing a reusable Bitcoin custody and transaction-processing foundation, alongside a modular local payout integration layer.

### Our objective

To provide African businesses, developers, and financial technology platforms with infrastructure that makes Bitcoin usable in everyday financial activity.

AFRIK aims to reduce the technical complexity involved in building Bitcoin-powered financial products while preserving the controls required for reliable financial operations.

## 3. Core Philosophy and Design Principles

### Bitcoin-first infrastructure

Bitcoin is the foundation of the platform. AFRIK supports on-chain Bitcoin operations and Lightning Network transactions rather than treating Bitcoin as merely a balance displayed inside an application.

### Ledger integrity

The authoritative ledger is central to the platform. Financial operations must be represented through controlled and traceable ledger movements.

External provider responses, payment callbacks, and interface state must not independently determine authoritative wallet balances.

### Separation of responsibilities

Bitcoin custody, financial accounting, compliance orchestration, provider execution, and user interfaces have distinct responsibilities.

This separation reduces coupling and makes the system easier to extend, test, secure, and operate.

### Provider neutrality

Local payouts use a provider-adapter architecture. The core payout workflows can work with different external providers without embedding provider-specific logic throughout the wallet.

### Market adaptability

Countries have different currencies, payout methods, recipient requirements, compliance obligations, and provider capabilities.

AFRIK is designed to accommodate these differences through configurable payout corridors and provider integrations.

### API-first architecture

The platform exposes structured APIs for customers, developers, and administrators. This allows different applications and services to use the same financial infrastructure without duplicating custody or accounting logic.

### Security and traceability

Authentication, authorization, API scopes, environment restrictions, request logs, operational audits, and transaction lifecycle controls are treated as core infrastructure requirements.

## 4. Bitcoin Layer 1 and Layer 2 Wallet Infrastructure

AFRIK combines Bitcoin's base layer with the Lightning Network to support different transaction requirements.

### Bitcoin Layer 1: On-chain wallet infrastructure

Bitcoin Layer 1 provides the foundation for on-chain Bitcoin custody and settlement.

The core wallet infrastructure includes:

- Bitcoin address generation and management.
- Deposit address workflows.
- On-chain deposit monitoring and transaction tracking.
- Bitcoin withdrawal workflows.
- Transaction authorization and validation.
- Wallet balance management.
- Ledger recording and reconciliation.
- Bitcoin Core RPC integration.

Layer 1 provides the on-chain transaction foundation for Bitcoin deposits and withdrawals.

### Bitcoin Layer 2: Lightning Network infrastructure

The Lightning Network provides a payment layer built on top of Bitcoin.

AFRIK includes Lightning-related wallet and payment infrastructure for:

- Lightning invoice workflows.
- Lightning payment operations.
- Payment status tracking.
- Lightning wallet funding workflows.
- Transaction recording.
- Integration with the wallet's accounting and balance infrastructure.

Lightning enables faster payment experiences without requiring every payment to be settled individually on the Bitcoin blockchain.

### Why both layers matter

| Capability | Bitcoin Layer 1 | Lightning Layer 2 |
|---|---|---|
| Primary purpose | On-chain Bitcoin transactions | Faster Bitcoin payments |
| Settlement model | Bitcoin blockchain | Lightning payment network |
| Typical use | Deposits and withdrawals | Everyday transfers and payments |
| Transaction handling | On-chain transaction lifecycle | Invoice and payment lifecycle |
| Accounting | AFRIK authoritative ledger | AFRIK authoritative ledger |

Both layers operate within the broader AFRIK wallet infrastructure and are subject to controlled financial recording.

## 5. AFRIK Financial Ledger

The ledger is one of the most important components of AFRIK.

A financial platform cannot rely on frontend calculations, provider responses, or individual service components as its source of truth for customer balances.

AFRIK maintains a central accounting foundation for financial operations.

The ledger is responsible for representing financial movements associated with wallet operations, including:

- Bitcoin deposits.
- Bitcoin withdrawals.
- Lightning transactions.
- Wallet balance changes.
- Local payout transactions.
- Settlement-related movements.
- Reconciliation and transaction lifecycle records.

### Ledger principles

1. Financial movements must be traceable.
2. Wallet balances must be derived from authoritative financial records and the platform's balance rules.
3. External providers must not independently dictate customer wallet balances.
4. Transaction state changes must follow controlled lifecycle rules.
5. Duplicate callbacks and repeated processing must not create duplicate financial effects.
6. Financial operations must remain auditable.

The ledger provides the accounting foundation needed to support more complex financial products and transaction flows.

## 6. Local Payouts Infrastructure

Bitcoin adoption becomes more practical when users can access the value of their Bitcoin through the local financial systems available to them.

AFRIK therefore includes a provider-neutral Local Payouts middleware.

This layer coordinates the process of converting Bitcoin value into supported local fiat payouts.

It is deliberately separated from the core Bitcoin custody layer.

### Payout architecture

The Local Payouts infrastructure is designed around several components:

- **Payout corridors:** Define supported countries, currencies, and payout capabilities.
- **Recipient requirements:** Define the information required to execute a payout in a particular market.
- **Provider adapters:** Connect AFRIK to external financial service providers.
- **Provider configuration:** Manages provider-specific configuration and environment credentials.
- **Payout orchestration:** Coordinates payout creation, validation, execution, and status transitions.
- **Webhook processing:** Handles external provider callbacks.
- **Reconciliation:** Compares internal transaction records with external provider outcomes.
- **Compliance orchestration:** Supports the controls required before and during payout execution.

### Provider-neutral design

Each external financial provider integrates through a defined adapter contract.

This allows additional providers to be introduced without rebuilding the wallet's custody and accounting infrastructure.

Providers may have different APIs, authentication mechanisms, recipient requirements, transaction states, settlement processes, and response formats.

AFRIK isolates these differences within their respective adapters.

The payout middleware provides a consistent internal workflow regardless of which approved provider executes the transaction.

### Local payout lifecycle

A typical local payout workflow follows this sequence:

1. A customer requests a local payout.
2. The system validates the customer and applicable compliance requirements.
3. The requested payout corridor is checked.
4. Recipient information is validated against the corridor's requirements.
5. The payout amount and applicable conversion configuration are evaluated.
6. The transaction is authorized and coordinated through the payout middleware.
7. The appropriate provider adapter communicates with the external financial provider.
8. Provider responses and callbacks are processed.
9. The transaction lifecycle is updated.
10. Reconciliation verifies the internal transaction record against the provider outcome.
11. The financial ledger records the appropriate movements according to the transaction outcome.

### Multi-market capabilities

The architecture is designed to support additional markets through configuration and provider integrations.

A new market may require:

- Country and currency configuration.
- Payout corridor definitions.
- Recipient field requirements.
- Conversion-rate configuration.
- Provider credentials.
- Provider adapter implementation.
- Compliance policies.
- Webhook configuration.
- Settlement and reconciliation rules.

A configured or tested market must not automatically be treated as production-approved. Production activation requires separate operational, provider, compliance, and settlement verification.

### API interfaces

New integrations should use the provider-neutral payout interfaces:

- Customer API: `/api/payout-corridors` and `/api/payouts/*`
- Developer API: `/api/v1/local-payouts*`

These interfaces provide a consistent entry point for applications that need local payout capabilities.

## 7. API Infrastructure

AFRIK exposes separate API surfaces for customers, developers, and administrators.

These interfaces provide controlled access to the platform's underlying financial capabilities.

### Customer API

The Customer API supports customer-facing financial operations, including:

- Registration and authentication.
- Customer profile management.
- Email verification.
- Security and two-factor authentication workflows.
- Wallet information and balances.
- Bitcoin deposits and withdrawals.
- Lightning operations.
- Transaction history.
- KYC and compliance workflows.
- Local payout corridors.
- Local payout operations.

### Developer API

The Developer API allows external applications and businesses to integrate with AFRIK.

It includes infrastructure for:

- Developer application ownership.
- API key management.
- API scopes and permissions.
- Environment and network restrictions.
- Authenticated API requests.
- Request logging.
- Integration with supported wallet and payout capabilities.

The developer access model is designed to isolate applications and restrict access according to assigned permissions.

### Administration API

The Administration API provides controlled access to platform management and operational functions.

It supports areas including:

- Platform settings.
- Provider configuration.
- Payout market management.
- Currency and corridor configuration.
- Risk and compliance controls.
- Operational management.
- Audit and monitoring workflows.

Administrative capabilities are separated from ordinary customer and developer operations.

## 8. AFRIK System Architecture

AFRIK is organized around three principal architectural layers:

1. **AFRIK Core:** The Bitcoin custody and financial accounting foundation.
2. **AFRIK Middleware:** The transaction orchestration and integration layer.
3. **AFRIK API:** The controlled access layer for applications, developers, customers, and administrators.

Each layer has a defined responsibility. This separation allows AFRIK to support complex financial workflows without coupling external integrations directly to Bitcoin custody or allowing applications to bypass the core financial controls.

### Architecture sketch

```mermaid
flowchart TB

    subgraph API["LAYER 3: AFRIK API"]
        direction TB
        CUSTOMER["Customer API"]
        DEVELOPER["Developer API"]
        ADMIN["Administration API"]
        SECURITY["Authentication, Authorization, API Scopes and Request Logging"]

        CUSTOMER --> SECURITY
        DEVELOPER --> SECURITY
        ADMIN --> SECURITY
    end

    subgraph MIDDLEWARE["LAYER 2: AFRIK MIDDLEWARE"]
        direction TB
        TX["Transaction Orchestration"]
        PAYOUT["Local Payouts Middleware"]
        CORRIDORS["Country, Currency and Corridor Configuration"]
        RECIPIENT["Recipient Validation and Requirements"]
        ADAPTERS["Provider Adapter Contracts"]
        WEBHOOKS["Webhooks, Lifecycle Management and Reconciliation"]
        COMPLIANCE["Compliance and Risk Orchestration"]

        TX --> PAYOUT
        PAYOUT --> CORRIDORS
        PAYOUT --> RECIPIENT
        PAYOUT --> ADAPTERS
        ADAPTERS --> WEBHOOKS
        COMPLIANCE --> TX
    end

    subgraph CORE["LAYER 1: AFRIK CORE"]
        direction TB
        WALLET["Custodial Wallet Management"]
        LEDGER["Authoritative Financial Ledger"]
        L1["Bitcoin Layer 1"]
        L2["Bitcoin Layer 2: Lightning"]
        BTCNODE["Bitcoin Core Integration"]
        LNNODE["Lightning Node Integration"]

        WALLET --> LEDGER
        L1 --> BTCNODE
        L2 --> LNNODE
    end

    subgraph EXTERNAL["EXTERNAL INFRASTRUCTURE"]
        direction TB
        PROVIDERS["Approved External Financial Providers"]
        BITCOIN["Bitcoin Network"]
        LIGHTNING["Lightning Network"]
    end

    SECURITY --> TX
    TX --> WALLET
    TX --> LEDGER
    TX --> L1
    TX --> L2

    WEBHOOKS --> LEDGER
    ADAPTERS <--> PROVIDERS
    BTCNODE <--> BITCOIN
    LNNODE <--> LIGHTNING
```

### Layer 1: AFRIK Core

The core is the foundation of the entire platform.

It owns the custodial Bitcoin wallet infrastructure and authoritative financial accounting.

Its responsibilities include:

- Customer wallet management.
- Bitcoin custody workflows.
- Bitcoin Layer 1 operations.
- Lightning Layer 2 operations.
- Address and invoice workflows.
- Wallet balances.
- Transaction records.
- Financial ledger operations.
- Controlled Bitcoin transaction execution.

The core must remain independent of individual external payout providers and presentation-layer applications.

### Layer 2: AFRIK Middleware

The middleware connects the core financial infrastructure to external financial systems and coordinates complex transaction workflows.

Its responsibilities include:

- Transaction orchestration.
- Local payout processing.
- Market and corridor configuration.
- Recipient requirements.
- Provider routing and adapters.
- External provider communication.
- Webhook processing.
- Transaction lifecycle management.
- Reconciliation.
- Compliance and risk orchestration.

The middleware is the integration boundary between AFRIK's internal financial infrastructure and external financial services.

It allows AFRIK to introduce new markets and providers without redesigning the Bitcoin wallet core.

### Layer 3: AFRIK API

The API layer provides controlled access to AFRIK's capabilities.

It exposes separate interfaces for:

- Customer operations.
- Developer integrations.
- Administrative operations.

Its responsibilities include:

- Authentication.
- Authorization.
- API scopes and permissions.
- Request validation.
- API access controls.
- Request logging.
- Controlled access to wallet and financial services.

Applications interact with AFRIK through these interfaces rather than directly manipulating custody, ledger records, or external provider execution.

### Architectural principle

**API → Middleware → Core**

Requests enter through the API layer, pass through the appropriate authorization and orchestration workflows, and reach the core financial infrastructure when required.

Transaction results follow controlled processing and accounting paths back through the platform.

This architecture preserves clear ownership of financial records and allows each layer to evolve independently.

## 9. Security, Compliance and Transaction Controls

AFRIK is designed for financial workloads where incorrect authorization, duplicate processing, inconsistent balances, or uncontrolled provider execution can have serious consequences.

Security and transaction integrity are architectural concerns, not optional additions.

### Authentication and authorization

- Customer authentication.
- Developer API authentication.
- Application ownership controls.
- API scope enforcement.
- Administrative access controls.
- Protected operational endpoints.

### API security

- API request logging.
- Developer request tracking.
- Environment restrictions.
- Network restriction support.
- Route-level middleware controls.
- API route security documentation.

### Local payout security

- Provider-specific environment isolation.
- Recipient requirement validation.
- Controlled payout lifecycle transitions.
- Webhook lifecycle handling.
- Provider result normalization.
- Reconciliation support.

### Operational security

The project includes a security toolkit for reviewing application configuration, route baselines, and host-level security conditions.

The application audit checks route registration and selected security configuration conditions. The host audit checks selected server-level security properties.

These audits are diagnostic tools. They do not automatically secure the host, configure the firewall, or validate every external infrastructure dependency.

### Production security requirements

Before enabling real financial execution, operators must verify:

- HTTPS and secure session cookie configuration.
- Production logging levels and retention.
- PostgreSQL transport security where supported.
- Reverse proxy and trusted proxy configuration.
- Security headers at the application or web server layer.
- Firewall and SSH configuration.
- Intrusion prevention or equivalent controls.
- Backup and restoration procedures.
- Bitcoin Core and Lightning node security.
- External provider credentials and payout execution controls.

Passing automated application tests is not equivalent to completing a production security review.

## 10. Built for Complex Financial Transactions

AFRIK is designed to support more than simple send and receive operations.

Financial systems often require multiple components to work together before a transaction can be considered complete.

Consider a Bitcoin-to-local-fiat payout:

1. A customer requests a local payout.
2. The system validates the customer and relevant compliance requirements.
3. The requested payout corridor is checked.
4. Recipient details are validated against the corridor's requirements.
5. The payout amount and applicable conversion configuration are evaluated.
6. The transaction is authorized and coordinated through the payout middleware.
7. The appropriate provider adapter communicates with the external financial provider.
8. Provider responses and callbacks are processed.
9. The transaction lifecycle is updated.
10. Reconciliation verifies the internal transaction record against the provider outcome.
11. The financial ledger records the appropriate movements according to the transaction outcome.

This type of workflow requires consistent transaction state, reliable error handling, duplicate-event protection, traceability, and clear ownership of financial records.

AFRIK's architecture is designed to provide these foundations.

### Other complex workflows

The same infrastructure principles apply to:

- Bitcoin deposit monitoring.
- On-chain withdrawals.
- Lightning invoice payments.
- Lightning funding workflows.
- Provider payout execution.
- Asynchronous webhook processing.
- Transaction reconciliation.
- Developer API access.
- Multi-market payout configuration.
- Administrative financial operations.

The objective is to make these workflows reusable and predictable rather than implementing separate financial logic in every application.

## 11. Technology and Engineering Foundation

AFRIK is built on a Laravel and PHP backend with PostgreSQL as its relational database foundation.

Its infrastructure combines application-level financial workflows with integrations to external Bitcoin and payment systems.

Core engineering technologies and integration areas include:

- PHP and Laravel.
- PostgreSQL.
- Bitcoin Core RPC.
- Lightning Network node integration.
- RESTful APIs.
- API authentication and authorization.
- Provider adapter integrations.
- Webhook processing.
- Automated PHP testing.
- Python-based security auditing tools.
- Postman API collections.

The application is structured to support maintainable service boundaries, middleware, provider adapters, API controllers, models, and automated regression tests.

## 12. Testing and Verification

AFRIK has undergone extensive automated testing across its wallet, API, payout, security, and integration workflows.

The latest reported full application regression result for the reviewed baseline is:

| Verification | Result |
|---|---:|
| Laravel tests passed | 571 |
| Assertions | 3,878 |
| Registered application routes | 212 |
| Registered API routes | 209 |
| Python security toolkit tests passed | 9 |
| Application security audit critical findings | 0 |
| Application security audit high findings | 0 |

The test suite covers multiple areas of the platform, including wallet operations, API workflows, payout processing, provider lifecycle behavior, environment isolation, webhook handling, and other financial infrastructure components.

### Important verification distinction

Automated tests demonstrate that the tested application behavior passes under the configured test conditions.

They do not independently establish that:

- A production Bitcoin node is correctly configured.
- A production Lightning node is operational.
- Live external provider credentials are valid.
- Real-world payout settlement has succeeded.
- Every market is approved for production.
- The production host is fully hardened.
- Backup restoration has been successfully demonstrated.

These require separate operational verification.

## 13. Project Documentation

The repository includes supporting documentation for developers, operators, and integration teams.

| Document | Purpose |
|---|---|
| `docs/API_REFERENCE.md` | API entry point and integration conventions. |
| `docs/AFRIK_API_ROUTE_INVENTORY.md` | Registered API routes, handlers, and middleware. |
| `docs/USER_API.md` | Customer authentication and wallet API details. |
| `docs/DEVELOPER_API.md` | Developer API v1 and developer integration details. |
| `docs/ADMIN_API.md` | Administration API documentation. |
| `docs/PLATFORM_ADMIN_API.md` | Platform administration capabilities. |
| `docs/MULTI_MARKET_PAYOUTS.md` | Multi-market payout architecture. |
| `docs/PROVIDER_INTEGRATION.md` | Provider adapter integration requirements. |
| `docs/DEPLOYMENT.md` | Deployment guidance. |
| `docs/PRODUCTION_OPERATIONS.md` | Production operations guidance. |
| `docs/SECURITY_HARDENING.md` | Application and security hardening guidance. |
| `docs/API_ROUTE_SECURITY_MATRIX.md` | Route-level security and middleware matrix. |
| `docs/GO_LIVE_READINESS_AUDIT.md` | Production readiness and go-live checks. |

Postman collections are also included for customer, developer, and platform API exploration and testing.

## 14. Local Development Setup

### Requirements

Install the runtime dependencies required by the project, including:

- A supported PHP version for the Laravel application.
- Composer.
- PostgreSQL.
- Required PHP extensions listed in `composer.json`.
- Bitcoin Core, if working on Bitcoin node integrations.
- A Lightning node, if working on Lightning integrations.

### Installation

Clone the repository:

```bash
git clone <AFRIK_REPOSITORY_URL>
cd afrik-wallet-core
```

Install PHP dependencies:

```bash
composer install
```

Create the environment configuration:

```bash
cp .env.example .env
```

Generate the Laravel application key:

```bash
php artisan key:generate
```

Configure the PostgreSQL connection and other required application settings in `.env`.

Review migration status before running migrations:

```bash
php artisan migrate:status
```

Preview pending migrations:

```bash
php artisan migrate --pretend
```

Run migrations only against an appropriately prepared development or test database:

```bash
php artisan migrate
```

Clear cached application configuration:

```bash
php artisan optimize:clear
```

Run the test suite:

```bash
php artisan test
```

### Integration safety

Bitcoin RPC, Lightning operations, real payout execution, and external provider credentials must remain disabled until their respective environments have been configured and verified.

Never use a production financial database as a test database.

## 15. Production Deployment and Operational Safety

AFRIK handles financial infrastructure. Production deployment must therefore be treated as a controlled release process.

Before enabling real financial operations:

1. Verify the production host and operating system.
2. Configure HTTPS and secure session cookies.
3. Configure PostgreSQL security and connection requirements.
4. Verify Bitcoin Core connectivity and RPC restrictions.
5. Verify Lightning node connectivity and operational readiness.
6. Configure external provider credentials independently for the appropriate environments.
7. Verify payout corridor configuration.
8. Validate recipient requirements and compliance policies.
9. Test external provider callbacks and transaction lifecycle behavior.
10. Verify reconciliation and failure handling.
11. Configure logging, retention, and monitoring.
12. Verify firewall, SSH, reverse proxy, and intrusion-prevention controls.
13. Test backup creation and restoration.
14. Perform controlled end-to-end transaction testing.
15. Approve production financial execution through an explicit operational release process.

### Database and financial data protection

Never run the following destructive commands against production:

```bash
php artisan migrate:fresh
php artisan migrate:refresh
php artisan db:wipe
```

Do not overwrite production:

- `.env`
- PostgreSQL data.
- Bitcoin Core data.
- Lightning node data.
- Wallet records.
- Financial ledger records.
- Application storage containing operational data.

Production patches must preserve existing application data and should be backed up before installation.

### Release principle

A successful code deployment is not the same as financial production readiness.

AFRIK should only process real financial transactions after the relevant infrastructure, security, provider, compliance, reconciliation, and recovery checks have been completed.

## 16. Extensibility and Future Infrastructure

AFRIK is designed to grow beyond a single country, provider, or application.

Its modular architecture provides a foundation for future capabilities such as:

- Additional African payout corridors.
- Additional local financial service providers.
- More currency and recipient configurations.
- Expanded Bitcoin and Lightning services.
- More developer API capabilities.
- Additional compliance and risk workflows.
- More advanced financial reconciliation.
- Business and merchant integrations.
- High-volume transaction processing.
- More comprehensive operational monitoring.
- Additional financial services built on Bitcoin.

Future integrations should follow the existing architecture boundaries.

New financial providers should implement the provider adapter contract. New financial operations should use the appropriate orchestration and ledger workflows. New applications should integrate through the exposed APIs rather than duplicating custody, accounting, or provider execution logic.

This allows AFRIK to expand while preserving a consistent financial infrastructure foundation.

## 17. AFRIK's Vision

AFRIK is being built to help make Bitcoin useful in African markets.

The long-term opportunity is to connect Bitcoin's global financial network with the payment systems, currencies, businesses, and everyday financial needs of African users.

A user should be able to interact with Bitcoin without needing to understand the complexity of blockchain infrastructure, node operations, payment routing, external provider APIs, or settlement systems.

Developers should be able to build financial products without having to independently recreate the difficult infrastructure required for custody, transaction accounting, and local payout integrations.

Businesses should be able to build on top of a consistent financial infrastructure layer that supports Bitcoin and local financial systems.

AFRIK provides the foundation for that vision.

**AFRIK is more than a wallet. It is the financial infrastructure layer for building Bitcoin-powered products and services across Africa.**

## 18. Project Status

AFRIK has completed substantial implementation and automated verification work across its custodial wallet infrastructure, Bitcoin Layer 1 and Lightning workflows, financial ledger, API surfaces, Local Payouts middleware, external integration architecture, and security tooling.

The latest reported full regression baseline is **571 passing tests and 3,878 assertions**, with **209 registered API routes**.

Local payout capabilities are designed around provider-neutral integration contracts and configurable market corridors. Production availability must be established independently for each market and provider through operational, compliance, and settlement verification.

The next major milestone is completing production hosting and infrastructure verification, followed by controlled live operational testing.

---

**AFRIK**

*Bitcoin infrastructure built for Africa.*

*Custody. Payments. Financial infrastructure. Local access.*

## Developer API network environments

Normal AFRIK customer and core wallet operations default to Bitcoin Mainnet and Lightning Mainnet. Developer sandbox API keys are bound exclusively to Bitcoin Testnet4 and Testnet4 LND. Developer live API keys are bound exclusively to Bitcoin Mainnet and Mainnet LND, and require approved developer live access. The two VPS Bitcoin Core nodes and LND daemons are configured independently. See [Developer Network Environments](docs/DEVELOPER_NETWORK_ENVIRONMENTS.md) for the network policy, configuration, runtime safeguards, Lightning restrictions, and deployment checks.

## Admin configuration

See [Admin Provider and Developer Environment Configuration](docs/ADMIN_PROVIDER_AND_DEVELOPER_ENVIRONMENTS.md) for adapter credentials, environment-specific secrets, adapter-scoped transaction limits and developer Sandbox/Live readiness controls.


## Mainnet default and node operations

See [Mainnet Default and Node Operations](docs/MAINNET_DEFAULT_NODE_OPERATIONS.md) for the customer Mainnet default, isolated developer sandbox network policy, read-only node diagnostics, and deployment verification steps.
