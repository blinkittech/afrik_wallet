# AFRIK API reference

**AFRIK is the custodial Bitcoin wallet and financial system of record.** N9NE is a separate customer-facing portal that consumes these APIs. Custody, Bitcoin/Lightning execution, balances, payout authorization, ledger accounting and settlement remain in AFRIK.

## Live route inventory

The current source registers **209 API routes** (212 application routes in total). The complete route list, handler and middleware stack is generated from Laravel itself: [AFRIK API route inventory](AFRIK_API_ROUTE_INVENTORY.md). Do not rely on older hand-maintained route counts.

## Base URL and authentication

All API routes are relative to the AFRIK host and use the `/api` prefix. Replace `https://api.example.com` with the deployed AFRIK API origin.

- **Customer and N9NE:** customer bearer token obtained through `/api/auth/login` and, when enabled, `/api/auth/two-factor/challenge`.
- **Developer portal:** customer bearer token, account readiness and developer account authorization.
- **External Developer API v1:** developer API key, app/key isolation, network restrictions, live-access approval and endpoint-specific scopes.
- **Administrator:** customer bearer token, account readiness, administrator entitlement and route-specific permission.
- **Public/signed:** registration, login, password recovery, signed email verification and 2FA challenge use their own route protections.
- **Provider callbacks:** provider-specific authentication/signature validation. Never call callback routes as ordinary customer endpoints.

Send `Accept: application/json`. For JSON requests, send `Content-Type: application/json`. Use `Authorization: Bearer <token>` for bearer-authenticated endpoints.

## Core customer API groups

| Area | Main endpoints |
|---|---|
| Identity and onboarding | `/api/auth/*` |
| Customer profile, KYC and 2FA | `/api/auth/profile`, `/api/auth/kyc/*`, `/api/auth/two-factor/*` |
| Wallet and transactions | `/api/wallet`, `/api/wallet/balance`, `/api/wallet/address`, `/api/transactions`, `/api/activity` |
| Bitcoin deposits and withdrawals | `/api/bitcoin/deposits/*`, `/api/bitcoin/payouts/*` |
| Lightning | `/api/lightning/invoices`, `/api/lightning/payments/*` |
| Local payout corridor discovery and execution | `/api/payout-corridors`, `/api/payouts/quotes`, `/api/payouts`, `/api/payouts/{payout}/*` |
| Transaction limits | `/api/settings/transaction-limits` |

## N9NE local payout integration

N9NE must discover active corridors from `GET /api/payout-corridors`. Do not hardcode country, currency, rail, provider or recipient fields. Submit quote requests to `POST /api/payouts/quotes` with a UUID `Idempotency-Key`, show the immutable quote returned by AFRIK, and authorize through `POST /api/payouts/{payout}/authorize` using the required 2FA flow. Read payout status from `GET /api/payouts` and `GET /api/payouts/{payout}`.

Only corridors returned by AFRIK are available. The currently approved/active production corridor remains Cameroon, XAF, Mobile Money rail through CamPay. The Graph NIP/Nigeria adapter and test corridor do not constitute production activation or provider certification.

See `N9NE_INTEGRATION.md` for the request/response contract and state handling. Amounts ending in `_minor` are integer minor units of the returned currency; `amount_sats` is integer satoshis. Never recalculate fees or balances in N9NE.

## Developer and administrator APIs

- `DEVELOPER_API.md` documents external Developer API v1, key scopes, app isolation, webhooks and compliance.
- `ADMIN_API.md` and `PLATFORM_ADMIN_API.md` document administration, payout market configuration, risk/compliance, provider environment settings and operational APIs.
- `AFRIK_API_ROUTE_INVENTORY.md` is the authoritative full method/path/handler/middleware list.

## Financial safety requirements

- AFRIK's BTC ledger is authoritative. Provider responses never set customer balances.
- Quote and authorization requests must use idempotency keys as documented. Reuse a key only for the same logical request.
- An accepted authorization is not proof of provider settlement. Read the canonical payout status and reconcile uncertain outcomes.
- A provider submission with an unknown outcome remains reserved until reconciled. Do not create a replacement payout to work around an unknown status.
- Keep live financial execution disabled until provider, custody, compliance and operational gates are independently approved.

## Postman collections

- `AFRIK-Platform-API.postman_collection.json` for all 209 registered API routes.
- `AFRIK-Customer-API.postman_collection.json` for customer/N9NE API requests with illustrative onboarding and payout payloads.
- `AFRIK-Developer-API.postman_collection.json` for external Developer API v1.
- `AFRIK-Admin-Operations.postman_collection.json` for administrator operations.
