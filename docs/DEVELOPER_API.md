# AFRIK Developer API v1

Build Bitcoin payment and wallet integrations using AFRIK infrastructure.

## 1. Overview

The AFRIK Developer API provides programmatic access to Bitcoin wallet operations, receiving addresses, transaction history, payment requests, Bitcoin payouts, Lightning operations, and provider-neutral local-fiat payouts.

All API responses use JSON.

### Base URL

The API base URL is:

```text
https://YOUR-AFRIK-DOMAIN/api/v1
```

The API host is the deployment's configured `APP_URL`, followed by `/api/v1`.

### Network configuration

API keys are bound to the Bitcoin network configured for the deployment.

Sandbox and live access are not interchangeable:
- Test network credentials cannot access mainnet resources.
- Live access requires a compliance application and explicit administrator approval.
- Live API operations remain unavailable until approval is granted.
- A separate deployment or base URL should only be used where AFRIK has configured one.

## 2. Authentication

Every API request must include a valid secret API key:

```http
Authorization: Bearer YOUR_SECRET_API_KEY
Accept: application/json
Content-Type: application/json
```

Activate Developer Mode and manage scoped keys through the authenticated User API. First call `POST /api/developer/activate`, then create a least-privilege key with `POST /api/developer/api-keys`. The response includes the full secret once. List keys with `GET /api/developer/api-keys`, rotate with `POST /api/developer/api-keys/{id}/rotate`, and revoke with `POST /api/developer/api-keys/{id}/revoke`. The full key secret is never returned again.

Keep secret keys on your backend. Never expose them in browser JavaScript, mobile application bundles, public repositories, or client-side source code.

AFRIK stores a hash of the secret and displays it only when it is generated. If you lose it, generate a replacement.

### API key lifecycle

Keys can be:
- Created with a name, permissions, and expiry.
- Rotated to generate a replacement.
- Revoked when no longer required.

Rotating a key does not automatically revoke the previous key. Revoke the old key after your integration has been updated and verified.

## 3. Permissions and scopes

Each API key is limited to its assigned scopes.

| Scope | Permission |
|---|---|
| `wallet:read` | Read wallet details and balances |
| `wallet:receive` | Request a Bitcoin receiving address |
| `transactions:read` | Read transaction history |
| `requests:read` | Read API request history |
| `usage:read` | Read API usage statistics |
| `deposits:read` | Read Bitcoin deposits |
| `payment_requests:read` | List and retrieve payment requests |
| `payment_requests:write` | Create payment requests |
| `payouts:read` | List and retrieve Bitcoin payouts |
| `payouts:write` | Create and authorize Bitcoin payouts |
| `lightning:read` | Read Lightning payment status and history |
| `lightning:receive` | Create incoming Lightning invoices |
| `lightning:pay` | Prepare and authorize outgoing Lightning payments |
| `mobile_money:quote` | Create Cameroon BTC-to-XAF local-fiat quotes |
| `mobile_money:read` | Read Mobile Money payout status and history |
| `mobile_money:authorize` | Authorize Mobile Money payout workflows |
| `local_payouts:read` | Read enabled provider-neutral payout corridors and payout status |
| `local_payouts:quote` | Create local-fiat payout quotes and resolve supported beneficiaries |
| `local_payouts:authorize` | Authorize local-fiat payouts with account 2FA |

A request without the required scope is rejected.

## 4. Rate limits

The Developer API currently permits **60 requests per minute per API key**.

Payout authorization has an additional limit of five authorization attempts per payout/API-key combination.

Use appropriate retry handling. Do not repeatedly retry invalid authentication, permission, or validation requests.

## 5. General response format

Successful responses generally follow this structure:

```json
{
  "success": true,
  "data": {}
}
```

Collection endpoints return pagination metadata:

```json
{
  "success": true,
  "data": [],
  "meta": {
    "current_page": 1,
    "last_page": 1,
    "per_page": 20,
    "total": 0
  }
}
```

Errors generally follow this structure:

```json
{
  "success": false,
  "error": {
    "code": "error_code",
    "message": "A description of the error."
  }
}
```

Some validation errors also include a `details` object.

## 6. Endpoints

All paths below are relative to `/api/v1`.

### Account

#### Retrieve authenticated developer

```http
GET /me
```

Required authentication: API key.

Returns the authenticated user's account details, key prefix, network, and assigned scopes.

### Wallet

#### Retrieve wallet

```http
GET /wallet
```

Scope: `wallet:read`

#### Retrieve wallet balance

```http
GET /wallet/balance
```

Scope: `wallet:read`

#### Request a Bitcoin receiving address

```http
POST /wallet/address
```

Scope: `wallet:receive`

Use this endpoint to obtain a Bitcoin receiving address associated with the authenticated account.

### Transactions

#### List transactions

```http
GET /transactions
```

Scope: `transactions:read`

Supported query parameters:

| Parameter | Description |
|---|---|
| `type` | `deposit`, `withdrawal`, or `mobile_money` |
| `status` | Filter by transaction status |
| `search` | Search transactions |
| `per_page` | Results per page, from 1 to 100 |

Example:

```http
GET /transactions?type=deposit&per_page=20
```

### Deposits

#### List Bitcoin deposits

```http
GET /deposits
```

Scope: `deposits:read`

Query parameters:

| Parameter | Description |
|---|---|
| `status` | Filter by deposit status |
| `txid` | Filter by 64-character Bitcoin transaction ID |
| `per_page` | Results per page, from 1 to 100 |

Example:

```http
GET /deposits?status=credited&per_page=20
```

#### Retrieve a deposit

```http
GET /deposits/{deposit}
```

Scope: `deposits:read`

The deposit identifier is numeric.

Deposit statuses include:

- `detected`
- `confirming`
- `confirmed`
- `credited`
- `orphaned`
- `reorg_review`

A confirmed deposit is not necessarily credited yet. Only credited deposits have completed the account crediting process. A reorganization can move a previously credited deposit into review.

### API request history and usage

#### Retrieve API request history

```http
GET /requests
```

Scope: `requests:read`

#### Retrieve API usage statistics

```http
GET /usage
```

Scope: `usage:read`

### Payment requests

Payment requests create dedicated Bitcoin receiving addresses and track payments against a requested amount.

#### Create a payment request

```http
POST /payment-requests
```

Scope: `payment_requests:write`

Required header:

```http
Idempotency-Key: invoice-2026-0001
```

Request body:

```json
{
  "amount_sats": 100000,
  "reference": "invoice-2026-0001",
  "description": "User invoice",
  "expires_in_minutes": 60
}
```

Fields:

| Field | Required | Description |
|---|---|---|
| `amount_sats` | Yes | Requested amount in satoshis; minimum 1 |
| `reference` | No | Your reference, maximum 120 characters |
| `description` | No | Description, maximum 500 characters |
| `expires_in_minutes` | No | Expiry between 5 and 1,440 minutes |

The idempotency key must contain 8 to 120 letters, numbers, dots, underscores, colons, or hyphens.

Reusing the same key and same request details returns the existing request. Reusing the key with different details results in a conflict.

A successful new request returns HTTP `201`. An idempotent replay returns HTTP `200`.

#### List payment requests

```http
GET /payment-requests
```

Scope: `payment_requests:read`

Query parameters:

- `status`
- `reference`
- `per_page` (1 to 100)

Supported statuses:

- `pending`
- `detected`
- `partially_paid`
- `completed`
- `expired`
- `underpaid`
- `overpaid`
- `review_required`

#### Retrieve a payment request

```http
GET /payment-requests/{paymentRequest}
```

Scope: `payment_requests:read`

The identifier is the payment request UUID.

The response includes the request details and associated deposit history.

Payment accounting distinguishes:
- Credited amount: deposits credited to the account.
- Pending amount: detected, confirming, or confirmed deposits not yet credited.
- Total observed amount: credited plus pending amount.

Pending deposits should not be treated as settled funds.

### Bitcoin payouts

Bitcoin payouts send BTC to an external Bitcoin address. They are separate from Mobile Money payouts.

Payout creation does not directly broadcast a transaction. The API creates a payout request, which must be authorized and is subsequently handled by AFRIK's payout processing system.

Payouts require Google Authenticator 2FA and must be enabled by the deployment configuration.

#### Create a Bitcoin payout

```http
POST /payouts
```

Scope: `payouts:write`

Required header:

```http
Idempotency-Key: payout-2026-0001
```

Request body:

```json
{
  "recipient_address": "YOUR_BITCOIN_ADDRESS",
  "amount_sats": 100000
}
```

Fields:

| Field | Required | Description |
|---|---|---|
| `recipient_address` | Yes | Destination Bitcoin address |
| `amount_sats` | Yes | Amount in satoshis; minimum 1 |

The idempotency key must contain 8 to 120 valid characters.

A matching replay returns the existing payout. Reusing a key with different payout details returns HTTP `409`.

New payout requests begin in `pending_2fa`.

The response includes the estimated fee and total debit. Fees are estimates and may be subject to the configured payout fee controls.

#### Authorize a Bitcoin payout

```http
POST /payouts/{payout}/authorize
```

Scope: `payouts:write`

Request body:

```json
{
  "code": "123456"
}
```

The `code` is the current six-digit Google Authenticator code.

Authorization is subject to:
- Payout availability being enabled.
- An active Developer Mode account.
- A valid, unexpired payout authorization challenge.
- Google Authenticator being enabled.
- A valid, unused TOTP code.
- Available funds and payout reservation checks.

Authorization challenges expire after five minutes. Five invalid authorization attempts expire the challenge. Do not repeatedly submit the same authenticator code.

A successfully authorized payout is processed by AFRIK's internal payout processor. Authorization does not mean that the Bitcoin transaction has already been broadcast or confirmed.

#### List Bitcoin payouts

```http
GET /payouts
```

Scope: `payouts:read`

Query parameters:

- `status`
- `per_page` (1 to 100)

Supported statuses:

- `pending_2fa`
- `authorized`
- `queued`
- `broadcast_unknown`
- `broadcast`
- `confirmed`
- `failed`
- `expired`
- `cancelled`

#### Retrieve a Bitcoin payout

```http
GET /payouts/{payout}
```

Scope: `payouts:read`

The payout identifier is numeric.

## 7. Webhooks

Webhooks notify your application when supported events occur.

Create and manage webhook subscriptions through the authenticated User API under `/api/developer/webhooks`. The endpoint list, delivery history, secret rotation, and private destination checks are described in [User API](USER_API.md). Webhook destinations must use publicly reachable HTTPS on port 443. Private addresses, literal IP destinations, reserved hostnames, and redirects are not permitted.

### Supported event types

| Event | Meaning |
|---|---|
| `wallet.deposit.confirmed` | A Bitcoin deposit has been credited |
| `payment.received` | A Developer API payment request received its expected funds |
| `wallet.lightning.deposit.confirmed` | An incoming Lightning payment has been credited |
| `lightning.payment.succeeded` | An outgoing Lightning payment succeeded |
| `lightning.payment.failed` | An outgoing Lightning payment failed |
| `payout.authorized` | A Developer API Bitcoin payout was authorized |
| `payout.broadcast` | A Developer API Bitcoin payout was broadcast |
| `payout.confirmed` | A Developer API Bitcoin payout was confirmed |
| `payout.failed` | A Developer API Bitcoin payout failed |
| `mobile_money.payout.settled` | A Cameroon Mobile Money payout settled |
| `mobile_money.payout.failed` | A Cameroon Mobile Money payout failed |

The deposit event name is `wallet.deposit.confirmed`, but dispatch occurs after the deposit is credited. Do not treat it as an uncredited confirmation notification.

Payout lifecycle webhook events apply to Developer API payouts associated with a configured webhook record. Other payout workflows are not automatically enrolled in Developer API webhook delivery.

### Webhook headers

Each delivery includes:

```http
Content-Type: application/json
AFRIK-Webhook-ID: EVENT_UUID
AFRIK-Webhook-Type: payout.broadcast
AFRIK-Webhook-Network: test
AFRIK-Webhook-Timestamp: UNIX_TIMESTAMP
AFRIK-Webhook-Signature: v1=SIGNATURE
```

`AFRIK-Webhook-Network` identifies the AFRIK webhook environment, such as `test` or `main`. The event payload's `network` field identifies the Bitcoin network, such as `testnet4`.

### Signature verification

AFRIK signs the exact JSON request body using HMAC-SHA256.

The signed message is:

```text
TIMESTAMP.RAW_REQUEST_BODY
```

The signature is:

```text
v1=hex(HMAC-SHA256(message, signing_secret))
```

Verify the signature against the unmodified raw request body. Do not decode and re-encode JSON before verification.

Example PHP verification:

```php
$timestamp = $_SERVER['HTTP_AFRIK_WEBHOOK_TIMESTAMP'] ?? '';
$signatureHeader = $_SERVER['HTTP_AFRIK_WEBHOOK_SIGNATURE'] ?? '';
$rawBody = file_get_contents('php://input');

$secret = getenv('AFRIK_WEBHOOK_SECRET');

if (
    ! is_string($secret) ||
    $secret === '' ||
    ! is_string($timestamp) ||
    ! preg_match('/^\d+$/', $timestamp) ||
    ! is_string($signatureHeader) ||
    ! preg_match('/^v1=([a-f0-9]{64})$/i', $signatureHeader, $matches)
) {
    http_response_code(400);
    exit;
}

$expected = hash_hmac(
    'sha256',
    $timestamp . '.' . $rawBody,
    $secret
);

if (! hash_equals($expected, strtolower($matches[1]))) {
    http_response_code(401);
    exit;
}

$event = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
```

Your application should also implement an appropriate timestamp freshness policy and event-ID deduplication. A valid signature alone does not prevent replay.

### Webhook event structure

Events use a common envelope:

```json
{
  "id": "EVENT_UUID",
  "type": "payout.broadcast",
  "created_at": "2026-10-30T12:00:00+00:00",
  "livemode": false,
  "data": {
    "object": {}
  }
}
```

The event-specific object is contained in `data.object`.

For payout events, the object contains payout identifiers, reference, amount and fee values, network, status, timestamps, transaction ID, and confirmation information where applicable.

Sensitive internal metadata, authenticator codes, private keys, and signed transactions are not included.

### Delivery and retries

Webhook delivery is asynchronous.

AFRIK retries unsuccessful deliveries using the following delay schedule:

| Attempt | Delay before retry |
|---|---:|
| 1 | 30 seconds |
| 2 | 120 seconds |
| 3 | 300 seconds |
| 4 | 900 seconds |

A delivery has a maximum of five attempts. A successful HTTP response is recorded as delivered.

Delivery is at-least-once, not exactly-once. Your application must store processed event IDs and ignore duplicate events.

Return a successful HTTP status promptly after safely recording the event. Perform longer business processing asynchronously in your own system.

## 8. Error handling

Common HTTP statuses include:

| HTTP status | Meaning |
|---|---|
| `200` | Successful request or idempotent replay |
| `201` | Resource created |
| `400` | Invalid request or idempotency key |
| `401` | Missing or invalid API key |
| `403` | Insufficient permission or access not approved |
| `404` | Resource not found or not accessible |
| `409` | Idempotency or state conflict |
| `422` | Validation or business-rule rejection |
| `429` | Rate limit exceeded |
| `500` | Unexpected server error |
| `503` | Service or feature temporarily unavailable |

Always inspect the JSON error code and message. Do not assume that every failure is safe to retry.

For transient failures, use bounded exponential backoff. For idempotent create operations, retry with the original `Idempotency-Key`.

## 9. Integration security checklist

- Keep secret API keys on your server.
- Use HTTPS for API and webhook communication.
- Assign only the scopes your integration needs.
- Verify webhook signatures against the raw request body.
- Deduplicate webhook events by event ID.
- Use idempotency keys for payment-request and payout creation.
- Store satoshi amounts as integers.
- Do not treat pending deposits as credited funds.
- Do not treat payout authorization as successful broadcast.
- Reconcile payout status using the payout retrieval endpoint.
- Rotate compromised keys and revoke credentials that are no longer required.

## 10. Support

Provision, rotate, and revoke keys through the authenticated User API. Use the Developer API endpoints to inspect request and usage data, and `/api/developer/webhooks` to manage webhook delivery subscriptions.

For access or integration issues, contact AFRIK support through the support channel provided by your account.
## Cameroon Mobile Money API

The Developer API exposes Cameroon BTC-to-XAF local-fiat payouts for MTN and Orange Cameroon. This release supports internal AFRIK wallet funding from either the configured on-chain Bitcoin wallet or the configured Lightning wallet. External user-funded address/invoice collection is not exposed through this API.

All endpoints are relative to `/api/v1`:

| Method | Endpoint | Scope |
|---|---|---|
| `POST` | `/mobile-money/quotes` | `mobile_money:quote` |
| `GET` | `/mobile-money/payouts` | `mobile_money:read` |
| `GET` | `/mobile-money/payouts/{payout}` | `mobile_money:read` |
| `POST` | `/mobile-money/payouts/{payout}/authorize` | `mobile_money:authorize` |

### Create a quote

```http
POST /api/v1/mobile-money/quotes
Authorization: Bearer YOUR_SECRET_KEY
Idempotency-Key: order-2026-000001
Content-Type: application/json
```

```json
{
  "operator": "MTN",
  "phone": "237670000000",
  "amount_mode": "XAF",
  "amount_xaf": "5000",
  "wallet_source": "onchain"
}
```

`operator` is `MTN` or `ORANGE`. `phone` must be a Cameroon number with country code `237`. `amount_mode` is `BTC` or `XAF`; provide `amount_btc` for BTC mode or `amount_xaf` for XAF mode. `wallet_source` is optional and defaults to `onchain`; allowed values are `onchain` and `lightning`. AFRIK selects the internal funding source. Clients cannot set or override the funding source.

The response contains the immutable quote, satoshi debit, gross XAF, provider/platform fees, net XAF payout, recipient and expiry. Creating a quote does not debit the wallet.

### Authorize and submit

```http
POST /api/v1/mobile-money/payouts/123/authorize
Authorization: Bearer YOUR_SECRET_KEY
Content-Type: application/json
```

```json
{ "code": "123456" }
```

A fresh six-digit Google Authenticator code is required. AFRIK checks available ledger balance after all outstanding reservations, commits the user BTC debit, and only then queues the CamPay payout dispatch. Do not retry authorization with a new quote or a new idempotency key if the response is lost. Retrieve the original payout and inspect its state.

### Status handling

- `pending_2fa`: quote awaits user authorization.
- `processing`: authorization and ledger debit have committed, payout processing is underway.
- `provider_unknown`: provider submission or status is uncertain. The payout must be reconciled and must not be resubmitted.
- `settled`: CamPay's verified successful result has been reconciled.
- `failed`: CamPay's verified failure has been reconciled and the compensating BTC ledger refund has been posted where a debit was previously recorded.
- `expired`: an uncompleted quote or funding request has expired.

HTTP `202` means accepted for processing, not successful delivery. Poll `GET /mobile-money/payouts/{payout}` until a terminal state. A terminal `settled` state is the only confirmation of successful delivery exposed by this flow.

The quote idempotency claim is stored independently from payment records. Reusing a key with different details returns `409`. A repeated identical request returns the original payout when it has been created. An unresolved claim returns `409` and must be investigated rather than bypassed with a new key.

### Corridor availability

These legacy Mobile Money endpoints are limited to the Cameroon XAF corridor. Other configured markets must use the provider-neutral local-fiat payout API described above.

---

## Provider-neutral local-fiat payout API

New multi-market integrations should use the canonical local-fiat API rather than the legacy Cameroon-only `/mobile-money/*` endpoints. These endpoints use the same configured corridor registry, FX rates, fee configuration, quote expiry, TOTP authorization, KYC, transaction limits, risk review, ledger debit, provider dispatch and reconciliation as the AFRIK customer API. A Developer API key cannot bypass any of those controls.

| Method | Endpoint | Scope |
|---|---|---|
| `GET` | `/api/v1/payout-corridors` | `local_payouts:read` |
| `GET` | `/api/v1/payouts/ng/banks` | `local_payouts:read` |
| `POST` | `/api/v1/payouts/ng/resolve-account` | `local_payouts:quote` |
| `POST` | `/api/v1/payouts/quotes` | `local_payouts:quote` |
| `GET` | `/api/v1/local-payouts` | `local_payouts:read` |
| `GET` | `/api/v1/local-payouts/{payout}` | `local_payouts:read` |
| `POST` | `/api/v1/local-payouts/{payout}/authorize` | `local_payouts:authorize` |

The corridor catalogue is the live allowlist. Do not hardcode countries, currencies, operators, rails or recipient fields. Nigerian bank discovery and account resolution are available through the scoped endpoints above when the Graph/NIP corridor is configured. They do not enable the corridor or enable Graph production.

Quote request fields: `country_code`, `currency_code`, `payout_rail`, optional `operator` (empty for operatorless rails), optional `recipient_reference`, `recipient_details`, `amount_mode` (`BTC` or the corridor currency), `amount` as a decimal string, and optional `wallet_source` (`onchain` or `lightning`). Set a client `Idempotency-Key` containing 8 to 120 letters, digits, dots, underscores, colons or hyphens. AFRIK deterministically scopes the key to the developer application (or individual legacy key) and account. An identical retry returns the existing quote. Reusing the key with a different payload returns HTTP 409.

Example quote:

```http
POST /api/v1/payouts/quotes
Authorization: Bearer YOUR_SECRET_KEY
Idempotency-Key: order-2026-000001
Content-Type: application/json
```

```json
{
  "country_code": "CM",
  "currency_code": "XAF",
  "payout_rail": "mobile_money",
  "operator": "MTN",
  "recipient_details": {"phone": "237670000000"},
  "amount_mode": "XAF",
  "amount": "10000",
  "wallet_source": "onchain"
}
```

The response returns integer satoshis and fiat minor-unit amounts, the fees, recipient details, provider-neutral reference, quote expiry and current lifecycle status. The quote does not debit the wallet. Authorize with the owning AFRIK account's current six-digit authenticator code:

```http
POST /api/v1/local-payouts/123/authorize
Authorization: Bearer YOUR_SECRET_KEY
Content-Type: application/json
```

```json
{"code":"123456"}
```

The list and detail routes are isolated to the API key's developer app. Legacy account-level keys are isolated to the individual key. A different app or key cannot read or authorize the record. On-chain payouts are bound to the API key's Bitcoin network. Lightning payouts are bound to the key's configured Lightning network.

`processing`, `provider_unknown` and `compliance_review` are non-terminal. Always read the payout detail endpoint after authorization and do not submit a second quote because a request timed out. Only `settled` confirms successful provider delivery. `failed` is terminal only after AFRIK has reconciled the provider outcome and any required refund.

## Multiple applications and app-scoped credentials

A DeveloperAccount can own multiple independent DeveloperApps. Create and manage them through `/api/developer/apps`. Each app owns its API keys, webhook endpoints, usage view, payment requests, and dedicated receiving addresses.

Use the nested app routes for key and webhook management. Keys are issued per app and per environment. Test keys cannot call live operations. Live keys require an approved DeveloperAccount compliance application. A secret is displayed only once when created or rotated. The database stores the SHA-256 secret hash, not the plaintext secret.

App webhook endpoints are managed under `/api/developer/apps/{app}/webhooks`. Their signing secret is unique to the endpoint and encrypted at rest. Delivery retries reuse the original event ID. The receiver should deduplicate on `AFRIK-Webhook-ID`.

To verify a webhook, calculate HMAC-SHA256 over `AFRIK-Webhook-Timestamp + "." + raw_request_body` using the endpoint signing secret. Compare the result to the `v1=` value in `AFRIK-Webhook-Signature` using a constant-time comparison. See [Provider integration](PROVIDER_INTEGRATION.md) and this guide's webhook section for the maintained provider and webhook integration guidance. The [API reference](API_REFERENCE.md) lists the registered callback route.

Legacy account-level keys and webhooks are retained for backwards compatibility. Newly created apps do not inherit legacy credentials or webhook endpoints.
