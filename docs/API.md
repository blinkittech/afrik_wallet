# API Route Inventory

This document reflects the route definitions in `routes/api.php`. The routes are mounted under `/api` by Laravel.

## Provider webhook

| Method | Path | Purpose |
|---|---|---|
| POST | `/api/webhooks/campay/btc-mobile-money` | CamPay callback for BTC-to-Mobile-Money payout processing |

The webhook is outside developer-key middleware. The controller performs provider-specific verification. Do not expose or bypass its signature/token checks.

## Developer API v1

All routes under `/api/v1` require a valid developer secret key in the `Authorization: Bearer` header. The key must be active, tied to an active developer account, configured for the deployment's Bitcoin network, and eligible for the requested environment. Live network use is compliance-gated.

| Method | Path | Required scope |
|---|---|---|
| GET | `/api/v1/me` | Authenticated key |
| GET | `/api/v1/wallet` | `wallet:read` |
| GET | `/api/v1/wallet/balance` | `wallet:read` |
| POST | `/api/v1/wallet/address` | `wallet:receive` |
| GET | `/api/v1/transactions` | `transactions:read` |
| GET | `/api/v1/deposits` | `deposits:read` |
| GET | `/api/v1/deposits/{deposit}` | `deposits:read` |
| GET | `/api/v1/requests` | `requests:read` |
| GET | `/api/v1/usage` | `usage:read` |
| POST | `/api/v1/payment-requests` | `payment_requests:write` |
| GET | `/api/v1/payment-requests` | `payment_requests:read` |
| GET | `/api/v1/payment-requests/{paymentRequest}` | `payment_requests:read` |
| POST | `/api/v1/payouts` | `payouts:write` |
| GET | `/api/v1/payouts` | `payouts:read` |
| GET | `/api/v1/payouts/{payout}` | `payouts:read` |
| POST | `/api/v1/payouts/{payout}/authorize` | `payouts:write` |
| GET | `/api/v1/lightning/status` | `lightning:read` |
| GET | `/api/v1/lightning/balance` | `lightning:read` |
| POST | `/api/v1/lightning/invoices` | `lightning:receive` |
| GET | `/api/v1/lightning/payments` | `lightning:read` |
| GET | `/api/v1/lightning/requests/{reference}` | `lightning:read` |
| GET | `/api/v1/lightning/payments/{payment}` | `lightning:read` |
| POST | `/api/v1/lightning/payments` | `lightning:pay` |
| POST | `/api/v1/lightning/payments/{payment}/authorize` | `lightning:pay` |
| POST | `/api/v1/lightning/invoices/{payment}/cancel` | `lightning:receive` |
| POST | `/api/v1/mobile-money/quotes` | `mobile_money:quote` |
| GET | `/api/v1/mobile-money/requests/{reference}` | `mobile_money:read` |
| GET | `/api/v1/mobile-money/payouts` | `mobile_money:read` |
| GET | `/api/v1/mobile-money/payouts/{payout}` | `mobile_money:read` |
| POST | `/api/v1/mobile-money/payouts/{payout}/authorize` | `mobile_money:authorize` |

## Authentication and request controls

The API middleware:

- Validates the bearer secret against the stored SHA-256 hash.
- Checks key expiry, revocation, and network binding.
- Requires an active developer account.
- Requires explicit live-access approval for the configured `main` network.
- Requires the associated user to have verified email, completed profile, and enabled two-factor authentication.
- Enforces scopes on individual routes.
- Applies a per-key request rate limit.
- Logs API request metadata without storing authorization headers or request bodies.

The developer dashboard that originally created and managed keys is not included in this backend-only extraction. CLI provisioning is provided through `afrik:developer:activate`, `afrik:developer-key:create`, and `afrik:developer-key:revoke`. The creation command includes the Mobile Money scopes required by the routes. It stores only a SHA-256 hash of the secret and blocks mainnet key creation unless live compliance is approved and `--confirm-live` is supplied. Never store or insert a plaintext API secret. Only its SHA-256 hash belongs in `developer_api_keys.secret_hash`.

## Financial endpoint behavior

Read the relevant controller and service before integrating any endpoint that can create or authorize a financial operation. In particular:

- Payout creation and payout authorization are separate actions.
- Outgoing Lightning payments are prepared before authorization.
- Mobile Money quotes and payout authorization are distinct operations.
- Use the same idempotency key when retrying an operation whose result is uncertain.
- Do not infer settlement from an HTTP response alone. Query the operation and let reconciliation verify the external result.
- The exact validation payloads and response fields are defined by the API controller methods.

## Scope note

The current API is a developer API. It is not a general customer authentication API for a browser or native mobile application. The repository does not include customer login, registration, password reset, session, or mobile bearer-token routes.
