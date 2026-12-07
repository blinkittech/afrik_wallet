# Core Architecture

## Architecture overview

Afrik Wallet Core is the financial infrastructure behind Afrik, an African-native custodial Bitcoin wallet and payment platform.

Its architecture separates payment orchestration from financial authority. The Core Engine coordinates wallet and payment operations across supported payment rails, while the Financial Controller enforces balance integrity, transaction accounting, reservations, settlement rules, and financial controls.

This separation ensures that external payment providers and blockchain services cannot independently determine customer balances. The internal financial ledger remains the authoritative record of customer financial positions.

## Responsibility split

### 1. Core Engine

The Core Engine coordinates the operations that power the Afrik wallet experience.

It receives authenticated requests, validates product-level inputs, selects the appropriate service and payment rail, communicates with external providers, and manages transaction workflows from initiation through completion or reconciliation.

Its responsibilities include:

- Coordinating Bitcoin on-chain wallet operations.
- Managing Lightning Network invoice and payment workflows.
- Initiating supported Bitcoin-to-Mobile Money operations.
- Communicating with external payment providers through service adapters.
- Managing transaction and payment request lifecycles.
- Enforcing operation-level validation and idempotency requirements.
- Dispatching asynchronous jobs and scheduled processes.
- Exposing wallet and payment functionality through the Developer API.

Main implementation areas:

- `app/Services/Bitcoin`
- `app/Services/Lightning`
- `app/Services/Developer`
- `app/Services/Providers`
- `app/Http/Controllers/Api/V1`
- `app/Jobs`
- `app/Console/Commands`

The Core Engine coordinates financial operations, but it does not independently determine or modify customer financial balances.

### 2. Financial Controller

The Financial Controller is a logical financial authority implemented through cooperating services, ledger models, and transaction controls. It is not a single UI controller or standalone class.

It protects the integrity of customer wallet balances and ensures that financial operations are recorded consistently, regardless of whether they originate from Bitcoin Layer 1, Lightning, or Mobile Money.

Its responsibilities include:

- Maintaining the authoritative record of customer financial balances.
- Calculating available, reserved, and pending balances.
- Reserving funds before operations that require financial commitment.
- Releasing reservations only after verified outcomes.
- Recording balanced double-entry ledger transactions.
- Enforcing idempotency and preventing duplicate financial effects.
- Verifying settlement conditions before completing financial transitions.
- Maintaining financial audit records and transaction history.
- Supporting reconciliation between internal records and external payment systems.

Main implementation areas:

- `app/Services/Ledger/LedgerService.php`
- `app/Services/Bitcoin/BitcoinCustomerBalanceService.php`
- `app/Services/Bitcoin/BitcoinBalanceService.php`
- `app/Services/Bitcoin/BitcoinPayoutReservationService.php`
- `app/Services/Bitcoin/BtcMobileMoneySettlementService.php`
- `app/Services/Bitcoin/BitcoinPayoutExecutionService.php`
- `app/Services/Lightning/LightningWalletService.php`
- `app/Models/LedgerAccount.php`
- `app/Models/LedgerEntry.php`
- `app/Models/LedgerTransaction.php`

**Financial authority principle:** Customer wallet balances are derived from Afrik's internal ledger. External providers, blockchain nodes, API responses, and payment callbacks provide transaction evidence, but they do not independently determine a customer's ledger balance.

A customer's ledger balance must also be distinguished from the Bitcoin held in the platform's underlying on-chain or Lightning infrastructure. These are related financial positions, but they are not interchangeable.

## Transaction lifecycle

Afrik uses a controlled transaction lifecycle to protect customer funds and maintain consistency between internal accounting and external payment systems.

1. **Operation request:** An authenticated customer-facing application or authorized Developer API client submits a wallet or payment operation.

2. **Authentication and access control:** API middleware authenticates the developer key, checks its validity, expiry, revocation status, network eligibility, permissions, and rate limits, then attaches the associated developer identity.

3. **Operation validation:** The Core Engine validates the requested operation, including its parameters, supported payment rail, account eligibility, and idempotency reference where required.

4. **Financial validation:** Financial controls verify the relevant wallet account, network, available balance, transaction limits, authorization requirements, and applicable policies.

5. **Fund reservation:** Where the workflow requires it, the Financial Controller reserves the required funds before an irreversible external action is initiated.

6. **External execution:** The appropriate service adapter communicates with Bitcoin Core, LND, or the supported Cameroon Mobile Money provider.

7. **Outcome verification:** Afrik verifies the result against the expected transaction, invoice, payment hash, amount, network, or provider reference.

8. **Ledger processing:** Verified financial outcomes are posted to the ledger. Where the outcome remains uncertain, the relevant reservation and transaction state are retained pending reconciliation.

9. **Reconciliation:** Background jobs and scheduled processes refresh asynchronous or uncertain outcomes using authoritative blockchain or provider information. Financial transitions are completed only when the required evidence is available.

10. **Activity and notifications:** Supported transaction state changes are recorded in activity logs and communicated through configured Developer API webhook events.

This lifecycle separates request acceptance, external execution, and financial settlement. An accepted request does not automatically mean that a payment has settled or that a customer's balance should be credited or released.

## Non-negotiable financial invariants

The following rules protect the integrity of Afrik's custodial wallet infrastructure:

- **Integer monetary representation:** Bitcoin amounts are represented as integer satoshis. Floating-point arithmetic must not be used for financial BTC calculations.
- **Balanced accounting:** Ledger postings must balance and must be recorded idempotently.
- **Available balance integrity:** Customer available balances must account for active reservations and other applicable ledger restrictions.
- **Duplicate prevention:** Repeated requests with the same applicable idempotency reference must not create duplicate financial effects.
- **Provider uncertainty:** A provider timeout or network interruption is not proof that an operation failed.
- **No blind retries:** An uncertain Bitcoin broadcast, Lightning payment, or Mobile Money payout must not trigger a blind retry, refund, or reservation release.
- **Authenticated callbacks:** External callbacks must be authenticated and matched against the expected transaction or provider operation.
- **Verified settlement:** A provider success response alone does not establish completed customer settlement. The corresponding financial state and ledger posting must also be verified.
- **Reconciliation:** Differences between internal ledger records and external network or provider records must be investigated and resolved through controlled reconciliation, not direct balance modification.

## External dependencies

Afrik relies on the following infrastructure to support its wallet and payment operations.

| Component | Responsibility |
|---|---|
| PostgreSQL | Persistent storage for customer-related financial records, wallets, transactions, ledger entries, provider references, and Developer API records |
| Bitcoin Core | Bitcoin Layer 1 wallet, address, transaction, network, and broadcast RPC operations |
| LND | Lightning Network invoice and payment operations |
| Cameroon Mobile Money providers | Local currency payout integration supporting the implemented Cameroon corridor, including MYN and Orange where configured |
| Laravel Queue | Asynchronous transaction processing, background jobs, and webhook delivery |
| Laravel Scheduler | Scheduled deposit scanning, transaction monitoring, and reconciliation cycles |

External dependencies provide network access, transaction execution, or payment processing. Afrik remains responsible for validating their responses and maintaining its internal financial records.

## Presentation and administrative control plane

Afrik Wallet Core is an API-only financial backend. It provides the services and interfaces required to power wallet functionality and payment operations, rather than a complete customer-facing or administrative application.

The repository deliberately excludes:

- Blade templates and customer dashboard views.
- Customer-facing registration, login, and profile interfaces.
- Administrator screens and administrative dashboard controllers.
- Frontend bundles, CSS, and JavaScript UI assets.
- Web-based administrative routes and presentation components.

The customer-facing wallet experience is a separate application responsibility. It consumes the appropriate backend interfaces to present wallet balances, deposits, withdrawals, transaction history, and supported payment services.

The administrative control plane is also a separate responsibility. Trusted administrative tooling must provide the controls required for developer provisioning, compliance review, live-access approval, and other privileged operational actions.

### Live-access and compliance boundary

Developer access and live financial access are separate capabilities.

Sandbox access must remain independent of production financial operations. Live Developer API access must remain blocked until the required compliance application has been reviewed and explicitly approved by an authorized administrator.

Administrative provisioning must enforce this approval requirement. Creating a developer account or issuing a sandbox key must never implicitly authorize live financial access.

The separation between the wallet engine, financial authority, and administrative control plane allows Afrik to evolve its customer applications and operational tooling without compromising the integrity of its underlying financial infrastructure.