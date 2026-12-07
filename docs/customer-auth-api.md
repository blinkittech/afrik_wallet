# AFRIK Wallet Core, Customer Authentication API

This document describes the customer authentication and customer wallet-read endpoints added to the existing core. These endpoints authenticate the existing `users.uuid` identity. They do not create a second wallet owner, ledger, or balance store.

## Authentication model

- Customer access tokens are opaque bearer tokens. The database stores only a SHA-256 hash of the secret.
- Tokens expire after 30 days. Logout revokes the current token. Password changes, password resets, and 2FA disable revoke all customer tokens.
- A newly registered or non-2FA account receives an onboarding token. It is only useful for account setup. Wallet routes remain blocked until email is verified, the profile is complete, and Google Authenticator is enabled.
- Accounts with 2FA enabled receive a short-lived, single-use login challenge after password verification. The challenge lasts five minutes and allows at most five attempts.
- TOTP verification uses the existing `TwoFactorService`, including its 30-second time-step matching and shared replay protection. The same time step cannot be reused for another protected action.
- Recovery codes are hashed before storage and encrypted at rest through the existing `User` model cast. Plain recovery codes are returned only when 2FA is enabled or recovery codes are regenerated.
- Authentication and security events are written through the existing `ActivityLogger`. Passwords, TOTP values, recovery codes, and bearer tokens are not logged.

## Standard headers

Authenticated requests use:

```http
Authorization: Bearer {token_id}|{token_secret}
Accept: application/json
Content-Type: application/json
```

The token returned by the API already contains the `id|secret` format. Send it unchanged after `Bearer`.

## Registration and sign-in

| Method | Endpoint | Authentication | Purpose |
|---|---|---|---|
| POST | `/api/auth/register` | Public | Create customer account, send email verification, issue onboarding token |
| POST | `/api/auth/login` | Public | Verify email and password, then issue onboarding token or 2FA challenge |
| POST | `/api/auth/two-factor/challenge` | Challenge token in body | Complete login with TOTP or recovery code |
| GET | `/api/auth/email/verify/{id}/{hash}` | Signed, 24-hour link | Verify email address |
| POST | `/api/auth/email/resend` | Customer bearer token | Resend verification message |
| POST | `/api/auth/password/forgot` | Public | Request password reset email, with generic response |
| POST | `/api/auth/password/reset` | Reset token | Set a new password and revoke all existing customer tokens |

### Register

```json
{
  "name": "Customer Name",
  "email": "customer@example.com",
  "password": "StrongPass12345",
  "password_confirmation": "StrongPass12345"
}
```

Returns `201` with `data.user`, `data.onboarding_token`, `data.token_type`, `data.expires_at`, and `data.next_steps`.

### Login

```json
{
  "email": "customer@example.com",
  "password": "StrongPass12345"
}
```

For an account without enabled 2FA, returns an onboarding token and `requires_two_factor_setup: true`. For an account with enabled 2FA, returns `202` with a five-minute `challenge_token` and `requires_two_factor: true`.

### Complete login challenge

```json
{
  "challenge_token": "64-character-challenge-token",
  "code": "123456"
}
```

`code` may be a six-digit authenticator code or one unused recovery code. Success returns an `access_token`. Challenges are single-use, expire after five minutes, and stop accepting attempts after five failures.

## Email, profile, password, and 2FA

| Method | Endpoint | Authentication | Purpose |
|---|---|---|---|
| GET | `/api/auth/me` | Customer bearer token | Current customer and onboarding status |
| POST | `/api/auth/profile` | Customer bearer token | Complete required profile |
| PUT | `/api/auth/profile` | Customer bearer token | Update profile fields |
| PUT | `/api/auth/password` | Customer bearer token | Change password, revoke old tokens and issue a replacement token |
| POST | `/api/auth/two-factor/setup` | Customer bearer token | Generate TOTP secret and QR data URI |
| POST | `/api/auth/two-factor/confirm` | Customer bearer token | Confirm TOTP and enable 2FA |
| GET | `/api/auth/two-factor/recovery-codes` | Customer bearer token | Return remaining recovery-code count only |
| POST | `/api/auth/two-factor/recovery-codes/regenerate` | Customer bearer token | Verify current TOTP and replace all recovery codes |
| POST | `/api/auth/two-factor/disable` | Customer bearer token | Require password and fresh TOTP, disable 2FA and revoke all tokens |
| POST | `/api/auth/logout` | Customer bearer token | Revoke current token |

Profile completion requires `phone_e164`, `country_code`, `city`, and `address_line_1`. `address_line_2` and `postal_code` are optional. Phone numbers use international E.164 format.

The setup endpoint returns `secret` and `qr_code_data_uri`. The secret must be treated as sensitive and must not be logged or exposed to another user. Confirmation accepts a six-digit `code`. On success, the API returns ten recovery codes once.

Password policy requires at least ten characters, including letters and numbers. Password reset returns a generic response to avoid revealing whether an email address is registered. The reset email uses `APP_FRONTEND_URL` for the frontend reset page. The frontend submits the token, email, new password, and password confirmation to `/api/auth/password/reset`.

## Customer wallet read API

Every route below requires all three account checks: verified email, completed profile, and enabled Google Authenticator. These routes use the same `User` record, wallet tables, and ledger-aware services as the existing financial engine.

| Method | Endpoint | Purpose |
|---|---|---|
| GET | `/api/customer/wallet` | Current BTC wallet and active receiving address, if one exists |
| GET | `/api/customer/wallet/balance` | Ledger-aware total, reserved, available, and pending BTC balances |
| POST | `/api/customer/wallet/address` | Get or create a Bitcoin deposit address |
| GET | `/api/customer/transactions` | Combined transaction history, including Bitcoin, Mobile Money, and Lightning records |
| GET | `/api/customer/transactions/{type}/{reference}` | Retrieve an owned transaction by type and reference |
| GET | `/api/customer/deposits` | Paginated Bitcoin deposit history |
| GET | `/api/customer/deposits/{deposit}` | Retrieve one owned Bitcoin deposit |

Transaction `type` is one of `deposit`, `withdrawal`, `mobile_money`, `lightning_receive`, or `lightning_send`. List filters are `type`, `status`, `search`, and `per_page` (1 to 100, default 20). Deposit filters are `status`, `txid`, and `per_page` (1 to 100, default 20).

The deposit-address endpoint calls the existing Bitcoin deposit address service. It requires Bitcoin Core to be available and on the configured network. Do not use it as an infrastructure check when the Bitcoin Core connection is intentionally offline. Cover it with mocked RPC responses in automated tests.

## Existing Developer API

The Developer API remains separate and unchanged under `/api/v1`. It continues to authenticate with developer API keys, scopes, network binding, live-access approval, rate limits, request logging, idempotency, and financial authorization. Its routes cover wallet, balance, receive address, transactions, deposits, monitoring, payment requests, Bitcoin payouts, Lightning, and Mobile Money. The CamPay callback remains at `/api/webhooks/campay/btc-mobile-money` with provider-level signature verification.

Customer bearer tokens must never be treated as Developer API keys, and Developer API keys must never be treated as customer login tokens.

## Deliberate limitations of this patch

This archive does not contain the browser controllers and views referenced by `routes/web.php`. The Laravel bootstrap therefore continues to load `routes/api.php` and does not activate the incomplete browser route file. The web route transaction constraint was corrected, and middleware aliases needed by the web route file were registered, but the browser UI is not complete.

This patch does not add customer-facing Bitcoin withdrawal creation, Lightning send/receive, or Mobile Money payout routes. The existing core has financial services for these operations, but customer-facing creation flows and their idempotency boundaries are absent from this archive. The existing Developer API implementations remain available. Do not expose these services through new customer routes until the customer idempotency, authorization, request reconciliation, and response contracts have been implemented and tested.
