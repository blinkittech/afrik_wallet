# Architecture

AFRIK Wallet Core is an API-only custodial wallet and payment application. The application separates identity, API authorization, financial rules, provider integrations, and scheduled operations.

## Request boundaries

### Customer API

- Uses the existing `User` model and UUID primary key.
- Uses opaque bearer tokens. Only SHA-256 token hashes are stored.
- Wallet and financial routes require verified email, completed profile, and enabled 2FA.
- Sensitive outgoing operations require transaction-specific authorization, including a fresh TOTP step where configured.
- Customer API requests never select a payout provider.

### Developer API

- Lives under `/api/v1`.
- Uses scoped Developer API keys, not user bearer tokens.
- Keys are hashed at rest, expire, can be revoked, and are bound to the configured Bitcoin network.
- Each endpoint requires its declared scope, apart from `/api/v1/me`, which reports the key's account context.
- Mainnet keys require active Developer Mode and explicit live-compliance approval.
- Requests are rate-limited and logged.

### Administrator API

- Uses the existing User identity and bearer-token authentication.
- Requires completed account readiness and the administrator capability.
- Provider configuration, compliance decisions, KYC review, IP blocks, and operational actions are separate from Developer API access.
- Sensitive administrator actions are audited.

### Provider webhooks

- Public callback routes do not use customer or Developer API bearer tokens.
- Each provider adapter verifies its own signature and normalizes its callback.
- Middleware validates provider identity, payout reference, amount, currency, operator, recipient, and final state before asking Core to settle.
- Duplicate and out-of-order callbacks must not reverse a terminal financial state.

## Core

`app/Core` is reserved for custodial wallet-core contracts and wallet invariants. The wallet core is the authority for:

- Ledger and balance invariants.
- Bitcoin wallet balances and ledger integrity.
- Bitcoin and Lightning wallet deposit/withdrawal rules.
- Wallet-level reservations and transaction-state invariants.
- Amount, ownership, and authorization validation.

Core must not import Middleware classes, fiat exchange-rate services, provider SDKs, payout-provider identifiers, country-specific policies, or raw provider payloads.

## Middleware

`app/Middleware` owns external execution and integration boundaries:

- Provider contracts, adapter registration, and capability discovery.
- Provider selection and activation.
- Provider-specific transport, authentication, and credentials.
- Request/response normalization.
- Webhook verification and normalization.
- Provider status checks, reconciliation, and operator workflows.
- Country, currency, and operator policy.

Middleware selects the provider. It normalizes provider results, manages local-fiat quotes and payout lifecycles, and coordinates approved wallet/ledger operations. The customer and Developer APIs do not choose adapters.

See [Core and Middleware boundaries](CORE_MIDDLEWARE_BOUNDARIES.md).

## Application services

Application services under `app/Services` provide wallet-core and supporting application services:

- `Bitcoin/`: Bitcoin Core RPC, deposit scanning, wallet addresses, BTC balances, and Bitcoin withdrawals.
- `Lightning/`: LND transport and wallet invoice/payment operations.
- `Ledger/`: authoritative double-entry ledger services.
- `Developer/`: Developer API request handling and webhook delivery.
- `Security/`: TOTP and recovery-code operations.

Local-fiat pricing, payout quote calculation, provider execution, external funding coordination, and payout settlement orchestration live under `app/Middleware`. Middleware must use approved wallet/ledger services and must never become a second source of truth for BTC balances.

Bitcoin Core and LND currently have authenticated service clients, but they are not yet registered as generalized Middleware adapter catalogues. See the product readiness checklist before describing them as such.

## Identity and relationships

- `users.id` is UUID.
- Tables that reference a user use UUID foreign keys. The relational column is normally `user_id`.
- The existing User identity is shared by customer wallet access, Developer Mode, and administrator privileges.
- Developer access is an additional capability. It does not replace customer identity or administrator authorization.

## Payment lifecycle principles

- Use integer satoshis for BTC amounts.
- Use immutable references and idempotency keys for financial requests.
- Reserve funds before execution where the workflow requires it.
- Treat provider timeouts and ambiguous outcomes as unknown, not failed.
- Do not blindly retry an uncertain provider operation.
- Post balanced ledger entries through the ledger service.
- Reconcile provider/node state before releasing reservations or refunding funds.

## Background processing

`routes/console.php` schedules deposit scanning, Bitcoin payout processing and reconciliation, notifications, Mobile Money recovery, Lightning reconciliation, Developer webhook recovery, request-log retention, and payment-request expiry.

Production requires:
- A scheduler invoking `php artisan schedule:run` every minute.
- Queue workers supervised by a process manager when queue-backed jobs are enabled.
- Monitoring of failed jobs and stale financial states.
- A tested database backup and restore procedure.

A command being scheduled in source does not prove that cron or a queue worker is running on the deployed server.

## External integrations

Bitcoin Core, LND, exchange-rate services, and Mobile Money providers are external dependencies. Keep them disabled in local setup unless a dedicated test environment is available. Automated tests must mock external network calls and must never use live funds or production credentials.
