# Architecture

AFRIK Wallet Core is an API-only custodial wallet engine. User authentication, Developer API access, provider callbacks, financial services, and scheduled operations are separate application boundaries.

## Request paths

### User API

- Uses the existing `User` model and UUID primary key.
- Uses opaque bearer tokens. Only SHA-256 token hashes are stored on the user row.
- Requires verified email, completed profile, and enabled 2FA for wallet and payment operations.
- Uses TOTP and single-use recovery codes for authentication and financial authorization.
- Does not use session authentication or browser routes.

### Developer API

- Lives under `/api/v1`.
- Uses scoped Developer API keys, not user bearer tokens.
- Applies key/network checks, scope enforcement, per-key rate limiting, and request logging.
- Live access remains gated by compliance review and explicit administrator approval.

### Provider webhooks

Provider callbacks are public routes with provider-specific signature and payload verification. They do not authenticate with user bearer tokens or Developer API keys.

## Financial services

The API controllers validate and shape requests. Financial state transitions are performed by services:

- `Bitcoin/`: Bitcoin Core RPC, deposit scanning, address generation, payouts, and BTC-to-XAF Mobile Money.
- `Lightning/`: LND REST, invoice creation, outgoing payments, and reconciliation.
- `Ledger/`: double-entry journal creation and validation.
- `Developer/`: Developer API payment requests, scopes, request logging, and webhook delivery.
- `Providers/`: provider contracts and adapters.
- `Security/`: TOTP and recovery-code operations.

Controllers must not directly edit financial balances. Balances are calculated from posted ledger entries. Reservation, authorization, posting, settlement, and reconciliation rules belong in the existing services.

## Identity and relationships

`users.id` is UUID. Tables that reference a user use UUID foreign keys. The relational column is normally still named `user_id`. Eloquent relationships use the default `user_id` foreign key and `id` owner key unless explicitly stated otherwise.

## Payment lifecycle principles

- Use integer satoshis for BTC amounts.
- Use immutable references and idempotency keys for financial requests.
- Reserve funds before execution where the workflow requires it.
- Treat provider timeouts and ambiguous outcomes as unknown, not failed.
- Do not blindly retry an uncertain provider operation.
- Post balanced ledger entries through the ledger service.
- Reconcile provider/node state before releasing reservations or refunding funds.

## Background processing

`routes/console.php` schedules deposit scanning, payout processing, reconciliation, notifications, Mobile Money recovery, Lightning reconciliation, and Developer webhook recovery. The scheduler must run once per minute in a production deployment. Queue workers must be supervised when queued jobs are enabled.

## External integrations

Bitcoin Core, LND, exchange-rate services, and Mobile Money providers are external dependencies. Keep them disabled in local setup unless a dedicated test environment is available. Automated tests must mock external network calls and must never use live funds or production credentials.
