# Afrik Wallet API Route Inventory

This document describes the API routes defined in `routes/api.php`. Laravel mounts these routes under the `/api` prefix.

Afrik is an African-native custodial Bitcoin wallet and payment platform supporting Bitcoin Layer 1, Lightning Network, and the implemented Cameroon BTC-to-XAF Mobile Money corridor.

The API exposes wallet and payment capabilities to authorized applications and integrations. It provides controlled access to wallet information, balances, deposit addresses, transactions, payment requests, withdrawals, Lightning operations, and Mobile Money services.

The Developer API is an integration layer within the Afrik wallet ecosystem. It does not replace the customer-facing wallet experience or the platform's internal identity and custody controls.

## 1. Provider webhook

The following route receives payment-provider notifications for the Cameroon BTC-to-Mobile-Money corridor.

| Method | Path | Purpose |
|---|---|---|
| POST | `/api/webhooks/campay/btc-mobile-money` | Receives CamPay callbacks for BTC-to-Mobile-Money payout processing. |

This webhook is outside Developer API key middleware. The receiving controller is responsible for provider-specific callback verification.

**Security requirements:**

- Provider signature or token verification must not be bypassed.
- Callback processing must be protected against replay and duplicate delivery.
- Financial state changes must be verified against the relevant provider transaction.
- Webhook receipt alone must not be treated as proof of successful settlement.
- Callback processing must preserve transaction references and reconciliation records.

## 2. Developer API v1

Afrik exposes its versioned Developer API under:

`/api/v1`

These endpoints allow authorized applications and businesses to integrate with Afrik's custodial wallet and payment capabilities.

All routes in this section require a valid Developer API secret key through the `Authorization: Bearer` header.

The key must be active, associated with an active Developer Account, bound to the deployment's Bitcoin network, and eligible for the requested environment.

Live network access is subject to compliance approval and explicit administrative authorization.

### 2.1 Wallet and account

These endpoints provide access to the wallet associated with the authenticated developer account.

| Method | Path | Required scope |
|---|---|---|
| GET | `/api/v1/me` | Authenticated key |
| GET | `/api/v1/wallet` | `wallet:read` |
| GET | `/api/v1/wallet/balance` | `wallet:read` |
| POST | `/api/v1/wallet/address` | `wallet:receive` |

The wallet endpoints provide access to wallet information, balance information, and deposit address generation.

Afrik maintains customer financial balances through its internal accounting system. A customer ledger balance must not be confused with the underlying platform's on-chain Bitcoin wallet balance.

### 2.2 Transactions and deposits

These endpoints expose transaction history and incoming Bitcoin deposit information.

| Method | Path | Required scope |
|---|---|---|
| GET | `/api/v1/transactions` | `transactions:read` |
| GET | `/api/v1/deposits` | `deposits:read` |
| GET | `/api/v1/deposits/{deposit}` | `deposits:read` |

Afrik monitors incoming Bitcoin transactions and tracks their confirmation progress.

Deposit detection, confirmation, and customer ledger crediting are separate stages. An observed on-chain transaction must not automatically be treated as an available customer balance.

### 2.3 Requests and API usage

These endpoints provide access to request records and API usage information.

| Method | Path | Required scope |
|---|---|---|
| GET | `/api/v1/requests` | `requests:read` |
| GET | `/api/v1/usage` | `usage:read` |

### 2.4 Payment requests

Payment requests allow integrating applications to create and retrieve payment requests through Afrik.

| Method | Path | Required scope |
|---|---|---|
| POST | `/api/v1/payment-requests` | `payment_requests:write` |
| GET | `/api/v1/payment-requests` | `payment_requests:read` |
| GET | `/api/v1/payment-requests/{paymentRequest}` | `payment_requests:read` |

### 2.5 Bitcoin payouts

These endpoints expose Bitcoin payout creation, retrieval, and authorization.

| Method | Path | Required scope |
|---|---|---|
| POST | `/api/v1/payouts` | `payouts:write` |
| GET | `/api/v1/payouts` | `payouts:read` |
| GET | `/api/v1/payouts/{payout}` | `payouts:read` |
| POST | `/api/v1/payouts/{payout}/authorize` | `payouts:write` |

Payout creation and payout authorization are separate operations.

Afrik applies financial validation, authorization, and balance controls before a payout can proceed. The precise execution and settlement behavior is determined by the payout service and its configured network controls.

### 2.6 Lightning Network

These endpoints provide access to Afrik's Lightning Network integration.

| Method | Path | Required scope |
|---|---|---|
| GET | `/api/v1/lightning/status` | `lightning:read` |
| GET | `/api/v1/lightning/balance` | `lightning:read` |
| POST | `/api/v1/lightning/invoices` | `lightning:receive` |
| GET | `/api/v1/lightning/payments` | `lightning:read` |
| GET | `/api/v1/lightning/requests/{reference}` | `lightning:read` |
| GET | `/api/v1/lightning/payments/{payment}` | `lightning:read` |
| POST | `/api/v1/lightning/payments` | `lightning:pay` |
| POST | `/api/v1/lightning/payments/{payment}/authorize` | `lightning:pay` |
| POST | `/api/v1/lightning/invoices/{payment}/cancel` | `lightning:receive` |

Afrik supports Lightning invoice and payment workflows through its LND integration.

Invoice creation, payment authorization, payment execution, and settlement are distinct stages. Integrating applications should use the relevant status endpoints to establish the actual payment state.

### 2.7 Mobile Money

The current Mobile Money implementation supports the Cameroon BTC-to-XAF corridor.

| Method | Path | Required scope |
|---|---|---|
| POST | `/api/v1/mobile-money/quotes` | `mobile_money:quote` |
| GET | `/api/v1/mobile-money/requests/{reference}` | `mobile_money:read` |
| GET | `/api/v1/mobile-money/payouts` | `mobile_money:read` |
| GET | `/api/v1/mobile-money/payouts/{payout}` | `mobile_money:read` |
| POST | `/api/v1/mobile-money/payouts/{payout}/authorize` | `mobile_money:authorize` |

The Mobile Money integration connects Bitcoin payment operations with the supported local currency payout corridor.

Quotes and payout authorization are separate operations. Provider processing, callback verification, settlement, and reconciliation determine the final financial outcome.

The presence of these routes does not imply that all African countries, currencies, or Mobile Money providers are currently supported.

## 3. Authentication and request controls

Afrik protects Developer API access through dedicated authentication and authorization middleware.

The middleware:

- Validates the bearer secret against the stored SHA-256 hash.
- Checks API key expiry and revocation status.
- Verifies the key's Bitcoin network binding.
- Requires an active Developer Account.
- Requires explicit live-access approval for the configured `main` network.
- Requires the associated user to have verified email, completed profile, and enabled two-factor authentication.
- Enforces the required scope on individual routes.
- Applies per-key request rate limits.
- Logs API request metadata without storing authorization headers or request bodies.

### Developer access provisioning

The current backend provides CLI commands for Developer Account activation and API key management:

```bash
php artisan afrik:developer:activate USER_ID
```

Create a scoped API key:

```bash
php artisan afrik:developer-key:create USER_ID "Afrik Integration" wallet:read transactions:read deposits:read --expires=90
```

Revoke an API key:

```bash
php artisan afrik:developer-key:revoke API_KEY_ID
```

The key creation command displays the plaintext secret once and stores its SHA-256 hash.

Never manually insert a plaintext API secret into `developer_api_keys.secret_hash`.

Live API key creation is restricted. It requires approved live compliance status and the explicit `--confirm-live` flag.

The Developer dashboard is not included in this API-only backend. Developer provisioning and key management are currently performed through the available Artisan commands.

## 4. Custodial wallet accounting

Afrik's financial ledger is responsible for recording customer financial activity.

The following concepts must remain distinct:

| Term | Meaning |
|---|---|
| Ledger balance | Customer balance calculated from posted ledger entries. |
| Available balance | Funds currently eligible for a new financial operation. |
| Reserved balance | Funds committed to an operation that has not completed. |
| Pending balance | Funds awaiting confirmation, provider processing, or settlement. |
| On-chain wallet balance | Bitcoin reported by the underlying platform wallet infrastructure. |

A customer's ledger balance is not necessarily equivalent to an individual Bitcoin address balance or a specific set of UTXOs.

All financial operations must preserve ledger integrity, authorization requirements, idempotency, and reconciliation.

## 5. Financial endpoint behavior

Before integrating any endpoint capable of creating or authorizing a financial operation, review its controller, service, validation rules, and transaction lifecycle.

Important behavior:

- Bitcoin payout creation and payout authorization are separate actions.
- Outgoing Lightning payments are prepared before authorization.
- Mobile Money quotes and payout authorization are distinct operations.
- Financial operations must use the idempotency mechanism required by the endpoint.
- When retrying an uncertain operation, use the same idempotency key. Never create a new key simply to force a retry.
- Do not release reserved funds or issue refunds until the original provider operation's state has been established.
- An HTTP success response does not independently prove that a payment has settled.
- Provider and network outcomes must be verified and reconciled before final ledger settlement.

The exact request validation rules, payload structures, response fields, and state transitions are defined by the corresponding API controllers and services.

## 6. API scope and customer authentication boundary

The current API is Afrik's Developer API. It allows authorized applications to integrate with supported custodial wallet and payment operations.

It is not a general customer authentication API.

This backend does not currently expose general-purpose customer:

- Registration.
- Login.
- Password reset.
- Session management.
- Email verification.
- Profile completion.
- Two-factor authentication setup.

Customer identity and the customer-facing wallet experience are separate application responsibilities.

Developer API access is an additional integration capability. It does not replace customer identity, wallet ownership, or administrative privileges.

## 7. Route verification

The running Laravel application is the authoritative source for registered routes and middleware.

Inspect all API routes:

```bash
php artisan route:list --path=api -v
```

Inspect a particular route:

```bash
php artisan route:list --path=api/v1 -v
```

When routes, scopes, authentication middleware, or provider integrations change, update this inventory alongside the implementation and its tests.