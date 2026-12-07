# Core Architecture

## Responsibility split

Afrik Wallet Core separates business orchestration from financial authority.

### Core Engine

The Core Engine coordinates the requested operation. It selects the appropriate service and payment rail, validates the operation's product-level inputs, invokes provider adapters, and manages the workflow state.

Main implementation areas:

- `app/Services/Bitcoin`
- `app/Services/Lightning`
- `app/Services/Developer`
- `app/Services/Providers`
- `app/Http/Controllers/Api/V1`
- `app/Jobs`
- `app/Console/Commands`

### Financial Controller

The Financial Controller is a logical responsibility implemented by cooperating services and ledger models. It is not a single UI controller class.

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

Its responsibilities include balance authority, reservation and release, double-entry posting, idempotency, settlement checks, and financial audit records.

## Transaction lifecycle

1. An authenticated API client submits an operation.
2. API middleware authenticates the developer key, checks its state and network eligibility, enforces rate limits, and attaches the developer identity.
3. The Core Engine validates the request and creates or retrieves the operation using its idempotency reference where required.
4. Financial controls verify the account, network, available balance, limits, authorization, and policy requirements.
5. Funds are reserved before an irreversible external action where the workflow requires it.
6. The relevant adapter communicates with Bitcoin Core, LND, or Cameroon Mobile Payout.
7. The result is verified against the expected transaction, invoice, payment hash, amount, or provider reference.
8. The ledger posts the financial result, or the reservation remains in place pending reconciliation.
9. Background reconciliation refreshes uncertain or asynchronous outcomes and completes only verified transitions.
10. Activity logs and developer webhook events communicate supported state changes.

## Non-negotiable financial invariants

- Monetary BTC amounts are represented as integer satoshis.
- Ledger postings must balance and be idempotent.
- Customer available balance must account for active reservations.
- A duplicate request must not create a second financial effect.
- Provider timeouts are not proof of provider failure.
- An uncertain broadcast or payout must not trigger a blind retry, refund, or reservation release.
- External callbacks must be authenticated and checked against the expected operation.
- A provider success is not a completed customer settlement until the corresponding financial posting is verified.

## External dependencies

| Component | Purpose |
|---|---|
| PostgreSQL | Persistent accounts, wallets, transactions, ledger and API records |
| Bitcoin Core | On-chain wallet, address, transaction and broadcast RPC |
| LND | Lightning invoice and payment operations |
| Cameroon Momo | Cameroon Mobile Money payout integration | MYN |ORANGE
| Laravel queue | Asynchronous jobs and webhook delivery |
| Laravel scheduler | Deposit scanning and reconciliation cycles |

## Deliberately excluded presentation layer

This repository does not contain Blade templates, dashboard controllers, administrator screens, frontend bundles, CSS, JavaScript UI code, or web routes.

The administrator screens that originally provisioned developer keys and reviewed live-access compliance are not included. Deployments must provide a trusted administrative control plane for those actions. Live access must remain blocked unless the compliance approval gate is satisfied.
