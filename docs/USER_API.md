# User Authentication and Custodial Wallet API

The user-facing API is stateless and JSON-only. It uses the existing `App\\Models\\User` identity. It is separate from Developer API key authentication.

## Identity and database

- `users.id` is a UUID primary key.
- Every user reference in wallet, profile, ledger, transaction, payout, Lightning, local-fiat payout, Developer API, activity, and compliance tables is a UUID foreign key to `users.id`.
- User attribution fields such as `reviewed_by`, `uploaded_by`, `blocked_by`, `suspended_by`, and `live_reviewed_by` are UUID foreign keys.
- Existing table names and `user_id` column names are retained where applicable.
- API bearer tokens and authentication challenges are stored as hashes on the existing `users` row. No token or challenge tables are created.
- A user has one active API bearer token. A successful new login replaces the previous token.
- Phone numbers are collected in E.164 format and stored in `user_profiles.phone_e164`. Collection is not phone verification. No phone OTP provider is configured.

## Authentication conventions

Authenticated requests use:

```http
Authorization: Bearer YOUR_ACCESS_TOKEN
Accept: application/json
Content-Type: application/json
```

Access tokens expire after 30 days. The database stores only a SHA-256 hash. Logout, password changes, and password resets revoke the active token. Invalid or expired tokens receive HTTP `401`.

Validation failures use HTTP `422` with Laravel's JSON validation error structure. Business-rule failures return a stable `error.code` and a suitable HTTP status.

## Registration and onboarding

### Register

`POST /api/auth/register`

```json
{
  "email": "person@example.com",
  "phone": "+237670000123",
  "password": "a-long-password",
  "password_confirmation": "a-long-password"
}
```

Email, phone, and password are required. Passwords must contain at least 12 characters. `name` is optional. Registration creates a UUID user, creates the user's phone profile, sends a signed email-verification link, and returns an onboarding bearer token.

### Verify email

`GET /api/auth/email/verify/{id}/{hash}`

The emailed URL is signed and expires after 60 minutes. The endpoint is public because the signature and email hash identify the verification request. It returns JSON and does not render a browser page.

### Complete profile

`PUT /api/auth/profile`

```json
{
  "name": "Example User",
  "phone": "+237670000123",
  "country_code": "CM",
  "city": "Douala",
  "address_line_1": "Example Street",
  "address_line_2": null,
  "postal_code": null
}
```

Requires a valid onboarding bearer token. `country_code`, `city`, and `address_line_1` are required. `name` and `phone` are optional on updates. A supplied phone must remain unique in E.164 format. Updating a phone number does not verify ownership because no phone OTP provider is configured.

### Set up two-factor authentication

`POST /api/auth/two-factor/setup`

Requires verified email and completed profile. Returns an authenticator secret and QR data URI. Keep the secret private and do not log it.

### Confirm two-factor authentication

`POST /api/auth/two-factor/confirm`

```json
{ "code": "123456" }
```

On success, enables Google Authenticator and returns ten recovery codes once. Store the recovery codes securely. Each recovery code can be used only once.

## Login and two-factor challenge

### Login

`POST /api/auth/login`

```json
{
  "email": "person@example.com",
  "password": "a-long-password"
}
```

If 2FA is not enabled, returns an onboarding bearer token. Wallet operations remain blocked until email verification, profile completion, and 2FA enrollment are complete.

If 2FA is enabled, returns HTTP `202` and a short-lived `challenge_token` instead of an access token.

### Complete the challenge

`POST /api/auth/two-factor/challenge`

```json
{
  "challenge_token": "CHALLENGE_FROM_LOGIN",
  "code": "123456"
}
```

The code may be a current six-digit TOTP or an unused recovery code. Challenges expire after five minutes and allow at most five failed attempts. TOTP time steps are checked for replay and cannot be reused for a second authentication or financial authorization.

## Account endpoints

| Method | Endpoint | Purpose |
|---|---|---|
| `GET` | `/api/auth/me` | Current user and onboarding state |
| `POST` | `/api/auth/logout` | Revoke active bearer token |
| `POST` | `/api/auth/email/resend` | Resend verification link |
| `POST` | `/api/auth/password/forgot` | Request password reset email |
| `POST` | `/api/auth/password/reset` | Reset password using email and reset token |
| `POST` | `/api/auth/password/change` | Change password using current password |
| `GET` | `/api/activity` | Read the authenticated user's own activity history |
| `POST` | `/api/auth/two-factor/recovery-codes` | Rotate recovery codes using password and fresh TOTP |
| `POST` | `/api/auth/two-factor/disable` | Disable 2FA using password and fresh TOTP, revokes token |

The password-reset email action uses `APP_PASSWORD_RESET_URL`, defaulting to `afrik://auth/password/reset`. Configure this to a deep link handled by your mobile or integrating client. The reset itself is completed by `POST /api/auth/password/reset`; the API does not render a browser reset page.

## Wallet access requirements

All wallet, Bitcoin, Lightning, and local-fiat payout endpoints require:

1. A valid, unexpired API bearer token.
2. Verified email.
3. Completed profile.
4. Enabled two-factor authentication.

## Bitcoin wallet endpoints

| Method | Endpoint | Purpose |
|---|---|---|
| `GET` | `/api/wallet` | Wallet and current receiving address |
| `GET` | `/api/wallet/balance` | Posted, reserved, and available BTC balance |
| `POST` | `/api/wallet/address` | Get or create receiving address through Bitcoin Core |
| `GET` | `/api/bitcoin/deposits` | List the authenticated customer's Layer 1 deposits |
| `GET` | `/api/bitcoin/deposits/{id}` | Retrieve one Layer 1 deposit |
| `GET` | `/api/transactions` | Combined on-chain, Lightning, and local-fiat payout history |

Deposit listing accepts `status`, `txid`, and `per_page` (1 to 100). Deposit detail and listing are restricted to the authenticated customer and the configured Bitcoin network. Responses omit internal metadata and wallet secrets. A credited deposit may later enter `reorg_review`; this does not automatically reverse the ledger credit.

Transaction history accepts `per_page`, `type`, `status`, and `search` query parameters. Supported types include `deposit`, `withdrawal`, `mobile_money`, `lightning_receive`, and `lightning_send`.

## Bitcoin withdrawals

Bitcoin withdrawals use a prepare, authorize, execute, and reconcile lifecycle. The API does not broadcast a transaction directly from the user's request.

| Method | Endpoint | Purpose |
|---|---|---|
| `POST` | `/api/bitcoin/payouts` | Validate address, estimate fee, and prepare payout |
| `GET` | `/api/bitcoin/payouts` | List the user's payouts |
| `GET` | `/api/bitcoin/payouts/{id}` | Read payout status |
| `POST` | `/api/bitcoin/payouts/{id}/authorize` | Authorize with a fresh TOTP code and reserve funds |
| `POST` | `/api/bitcoin/payouts/{id}/cancel` | Cancel a payout still awaiting authorization |

Create payload:

```json
{
  "recipient_address": "BITCOIN_ADDRESS",
  "amount_btc": "0.00100000"
}
```

Send an `Idempotency-Key` header for safe retry behavior. If omitted, the server generates a unique key. Authorize payload:

```json
{ "code": "123456" }
```

After authorization, the scheduled payout processor performs execution and reconciliation. A successful authorization response is not proof of broadcast or settlement. Do not submit another payout when an earlier provider or node outcome is uncertain.

Payouts are unavailable unless the configured payout gates are enabled. Keep mainnet broadcasts disabled during development.

## Lightning wallet endpoints

| Method | Endpoint | Purpose |
|---|---|---|
| `POST` | `/api/lightning/invoices` | Create a fixed-amount incoming invoice |
| `POST` | `/api/lightning/payments` | Decode and prepare an outgoing invoice |
| `GET` | `/api/lightning/payments` | List Lightning payments |
| `GET` | `/api/lightning/payments/{id}` | Read payment status |
| `POST` | `/api/lightning/payments/{id}/authorize` | Authorize and send outgoing payment with TOTP |
| `POST` | `/api/lightning/payments/{id}/refresh` | Refresh payment state from LND |
| `POST` | `/api/lightning/invoices/{id}/cancel` | Cancel an unsettled incoming invoice |

Both Lightning creation endpoints require an `Idempotency-Key` header containing a UUID. Reusing the key with the same request returns the original record. Reusing it with a different payload is rejected. If invoice creation returns an uncertain result, keep the same key and check the returned payment reference. Do not retry with a new key.

Create invoice payload:

```json
{ "amount_sats": 10000, "memo": "Wallet deposit" }
```

Prepare outgoing payment payload:

```json
{ "payment_request": "LIGHTNING_INVOICE" }
```

Authorize payload:

```json
{ "code": "123456" }
```

Outgoing payments require a fresh TOTP time step and reserve the maximum permitted fee before submission. Unknown outcomes remain reserved for reconciliation. Check the payment status before retrying.

## Cameroon BTC-to-XAF local-fiat payout endpoints

The implemented local-fiat payout corridor is Cameroon BTC-to-XAF. These endpoints do not imply other African corridors are implemented.

| Method | Endpoint | Purpose |
|---|---|---|
| `GET` | `/api/mobile-money/rates` | Current BTC/USD and USD/XAF rate snapshot |
| `POST` | `/api/mobile-money/quotes/preview` | Non-persistent amount preview |
| `POST` | `/api/mobile-money/quotes` | Create an immutable quote |
| `GET` | `/api/mobile-money/payouts` | List the user's local-fiat payout transfers |
| `GET` | `/api/mobile-money/payouts/{id}` | Read transfer and funding status |
| `POST` | `/api/mobile-money/payouts/{id}/authorize` | Authorize funding or payout with TOTP |

Quote payload. Supply an `Idempotency-Key` header containing a UUID. Repeating the same key and payload returns the original quote; reusing it with a different payload returns a conflict.

```json
{
  "operator": "MTN",
  "phone": "+237670000123",
  "amount_mode": "XAF",
  "amount": "10000",
  "wallet_source": "onchain",
  "funding_source": "internal"
}
```

`operator` supports `MTN` and `ORANGE`. `amount_mode` supports `BTC` and `XAF`. `wallet_source` supports `onchain` and `lightning`. `funding_source` supports `internal` and `external`.

Authorize payload:

```json
{ "code": "123456" }
```

Provider callbacks, settlement, and reconciliation determine final status. An accepted request or HTTP success response is not proof of settlement. If a provider result is unknown, do not submit a duplicate payout or release funds without reconciliation.

## Canonical provider-neutral local-fiat payouts

The canonical payout API stores the payout lifecycle in `PayoutTransaction` and does not require a legacy `BtcMobileMoneyPayout` projection. It accepts any corridor returned by `GET /api/payout-corridors`, provided its code-owned market, provider adapter, database approval, deployment switch and currency FX rate are enabled. The shipped production configuration currently activates only Cameroon/XAF. Canonical payouts use internal BTC wallet funding. External funding remains on the legacy `/api/mobile-money/*` flow until its funding evidence and recovery lifecycle are generalized.

See [API reference](API_REFERENCE.md) and [Production operations](PRODUCTION_OPERATIONS.md) for the canonical local-fiat payout route inventory, lifecycle, idempotency, and uncertain-provider handling. The customer endpoints are `GET /api/payout-corridors`, `POST /api/payouts/quotes`, `GET /api/payouts`, `GET /api/payouts/{id}`, and `POST /api/payouts/{id}/authorize`. The payout list supports status, country, currency and rail filters, plus pagination. See [N9NE integration guide](N9NE_INTEGRATION.md) for the complete frontend contract.

## Provider webhook

`POST /api/webhooks/campay/btc-mobile-money`

This endpoint is public and performs its own provider-level verification. It is deliberately excluded from the IP-block middleware so provider signature and payload verification remain authoritative.

## Developer Mode management

Developer Mode is an additional capability on the same User identity. The user API supports activation, scoped API-key management, compliance applications, private document upload/download, and webhook management:

| Method | Endpoint | Purpose |
|---|---|---|
| `GET` | `/api/developer` | Developer account and latest application status |
| `POST` | `/api/developer/activate` | Activate sandbox Developer Mode |
| `GET` | `/api/developer/api-keys` | List own keys without secret material |
| `POST` | `/api/developer/api-keys` | Create a scoped key, secret shown once |
| `POST` | `/api/developer/api-keys/{id}/rotate` | Create replacement key, old key remains active |
| `POST` | `/api/developer/api-keys/{id}/revoke` | Revoke a key |
| `DELETE` | `/api/developer/api-keys/{id}` | Permanently delete a test key only |
| `GET` | `/api/developer/compliance` | Read live-access application status |
| `POST` | `/api/developer/compliance/applications` | Submit a live-access application |
| `POST` | `/api/developer/compliance/additional-information` | Submit requested information |
| `POST` | `/api/developer/compliance/documents` | Upload a private compliance document |
| `GET` | `/api/developer/compliance/documents/{id}/download` | Download an owned private document |
| `GET` | `/api/developer/webhooks` | List webhook endpoints |
| `POST` | `/api/developer/webhooks` | Create a webhook endpoint, signing secret shown once |
| `POST` | `/api/developer/webhooks/{id}/toggle` | Enable or disable an endpoint |
| `POST` | `/api/developer/webhooks/{id}/rotate-secret` | Rotate signing secret, shown once |
| `GET` | `/api/developer/webhooks/{id}/deliveries` | Read delivery history |
| `DELETE` | `/api/developer/webhooks/{id}` | Delete endpoint while retaining delivery history |

These routes require a valid user bearer token, verified email, completed profile, and enabled 2FA. Live keys and live webhooks require approved live compliance access.

The Developer API itself remains under `/api/v1`. It uses scoped Developer API keys, not user bearer tokens. See [Developer API](DEVELOPER_API.md) for integration authentication and endpoint scopes.

Administrator review and IP-block operations are documented in [Administrator API](ADMIN_API.md).

## Testing safety

Use the isolated PostgreSQL test database configured in `phpunit.xml`. Mock Bitcoin Core, LND, market-rate, and local-fiat payout provider calls in automated tests. Never use production credentials, live funds, or production RPC endpoints in tests.
