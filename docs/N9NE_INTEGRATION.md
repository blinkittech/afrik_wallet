# N9NE customer application integration guide

This document is the implementation contract for the N9NE customer portal consuming AFRIK. AFRIK remains the system of record for identity, BTC custody, wallet balances, payout quotes, compliance decisions, transaction limits, provider routing, settlement and refunds. N9NE is a client application. It must not calculate authoritative payout fees, write ledger balances, call payment providers, or infer settlement from an HTTP success response. N9NE customer sessions must use the customer bearer-token routes documented below, not `/api/v1/*` Developer API keys. The versioned Developer API is a separate product surface for third-party integrations.

## Base URL and authentication

Use the deployed AFRIK API origin as `AFRIK_API_BASE_URL`, with `/api` as the API prefix. Customer authentication uses the AFRIK user bearer token. This token is not a Developer API key.

Send on authenticated requests:

```http
Authorization: Bearer {customer_api_token}
Accept: application/json
Content-Type: application/json
```

N9NE should keep the token server-side in its authenticated session, or in an encrypted server-side session store. Do not put it in browser local storage, HTML, URLs, analytics events, or application logs. Browser requests should go through N9NE's own authenticated backend/session boundary where possible.

AFRIK customer endpoints are rate limited. Authenticated customer API groups use 120 requests per minute unless a more restrictive route-specific limit applies. Login, registration, 2FA and sensitive actions have lower limits.

## Customer journey endpoints

| Purpose | Method | AFRIK endpoint |
|---|---|---|
| Register | POST | `/api/auth/register` |
| Login | POST | `/api/auth/login` |
| Complete 2FA login challenge | POST | `/api/auth/two-factor/challenge` |
| Current customer | GET | `/api/auth/me` |
| Logout | POST | `/api/auth/logout` |
| Complete profile | PUT | `/api/auth/profile` |
| Read KYC profile/status | GET | `/api/auth/kyc` |
| Save KYC identity | PUT | `/api/auth/kyc/profile` |
| Upload KYC document | POST multipart | `/api/auth/kyc/documents` |
| Submit KYC | POST | `/api/auth/kyc/submit` |
| Submit requested KYC information | POST | `/api/auth/kyc/additional-information` |
| Start 2FA setup | POST | `/api/auth/two-factor/setup` |
| Confirm 2FA setup | POST | `/api/auth/two-factor/confirm` |
| Regenerate recovery codes | POST | `/api/auth/two-factor/recovery-codes` |
| Disable 2FA | POST | `/api/auth/two-factor/disable` |
| Wallet overview | GET | `/api/wallet` |
| Wallet balance | GET | `/api/wallet/balance` |
| Generate/retrieve BTC address | POST | `/api/wallet/address` |
| Unified transaction history | GET | `/api/transactions` |
| BTC deposits | GET | `/api/bitcoin/deposits` |
| BTC deposit detail | GET | `/api/bitcoin/deposits/{deposit}` |
| BTC withdrawal fee estimate | GET | `/api/bitcoin/payouts/fee-estimate` |
| Prepare BTC withdrawal | POST | `/api/bitcoin/payouts` |
| List BTC withdrawals | GET | `/api/bitcoin/payouts` |
| BTC withdrawal detail | GET | `/api/bitcoin/payouts/{payout}` |
| Authorize BTC withdrawal | POST | `/api/bitcoin/payouts/{payout}/authorize` |
| Cancel pre-authorized BTC withdrawal | POST | `/api/bitcoin/payouts/{payout}/cancel` |
| Create Lightning invoice | POST | `/api/lightning/invoices` |
| List Lightning payments | GET | `/api/lightning/payments` |
| Prepare Lightning payment | POST | `/api/lightning/payments` |
| Lightning payment detail | GET | `/api/lightning/payments/{payment}` |
| Authorize Lightning payment | POST | `/api/lightning/payments/{payment}/authorize` |
| Cancel pre-authorized Lightning payment | POST | `/api/lightning/payments/{payment}/cancel` |
| Refresh Lightning payment | POST | `/api/lightning/payments/{payment}/refresh` |
| Cancel Lightning invoice | POST | `/api/lightning/invoices/{payment}/cancel` |
| Transaction-limit and eligibility snapshot | GET | `/api/settings/transaction-limits` |
| Available local-fiat corridors | GET | `/api/payout-corridors` |
| Create local-fiat payout quote | POST | `/api/payouts/quotes` |
| List local-fiat payouts | GET | `/api/payouts` |
| Local-fiat payout detail/status | GET | `/api/payouts/{payout}` |
| Authorize local-fiat payout | POST | `/api/payouts/{payout}/authorize` |

All wallet, deposit, withdrawal, Lightning, transaction-limit and payout routes require a valid customer bearer token and an account that has completed AFRIK's required readiness checks. Authentication/profile/KYC/2FA setup routes have their own middleware requirements as represented by the route table above.

## Local-fiat payout user experience

N9NE must build the payout form dynamically from `GET /api/payout-corridors`. Do not hardcode a country list, currency precision, operator list, payout rail or recipient fields in the N9NE frontend. The catalogue is the live allowlist of corridors that AFRIK currently considers executable.

### 1. Discover corridors

```http
GET /api/payout-corridors
```

Response envelope:

```json
{
  "success": true,
  "data": {
    "available": true,
    "corridors": [
      {
        "country_code": "CM",
        "country_name": "Cameroon",
        "currency_code": "XAF",
        "currency_name": "Central African CFA franc",
        "minor_unit_exponent": 0,
        "payout_rail": "mobile_money",
        "operators": ["MTN", "ORANGE"],
        "providers": ["campay"],
        "recipient_fields": {}
      }
    ]
  }
}
```

The object above illustrates the response shape. The actual `recipient_fields` and remaining catalogue metadata must be read from the live API response. If `available` is false or `corridors` is empty, show that local-fiat payouts are currently unavailable. Do not show disabled or hardcoded future countries.

Use each corridor's recipient field schema to render the form. Honor `required`, labels, maximum lengths and the field schema supplied by AFRIK. The client may provide convenience formatting, but AFRIK remains authoritative and validates the final request.

### 2. Request a quote

```http
POST /api/payouts/quotes
Idempotency-Key: 9d30c7aa-30a1-4a4a-9f4e-7d7f19d60f81
```

Cameroon example:

```json
{
  "country_code": "CM",
  "currency_code": "XAF",
  "payout_rail": "mobile_money",
  "operator": "MTN",
  "recipient_details": {
    "phone": "237670000000"
  },
  "amount_mode": "XAF",
  "amount": "10000",
  "wallet_source": "onchain"
}
```

`amount_mode` must be `BTC` or the selected corridor's currency code. `amount` must be a decimal string, not a JavaScript floating-point number. `wallet_source` is optional and accepts `onchain` or `lightning`, defaulting to `onchain`.

A valid UUID `Idempotency-Key` header is required. Generate one UUID idempotency key for each user quote submission and retain it for retries of that exact submission. If the customer changes any request field, generate a new UUID. Reusing the same key with a different payload returns HTTP 409.

Success response shape:

```json
{
  "success": true,
  "message": "Quote created. Authorize it with Google Authenticator before provider submission.",
  "data": {
    "id": 123,
    "reference": "AFRIK-EXAMPLE",
    "country_code": "CM",
    "currency_code": "XAF",
    "currency_name": "XAF",
    "currency_minor_unit_exponent": 0,
    "payout_rail": "mobile_money",
    "operator": "MTN",
    "recipient_reference": "237670000000",
    "recipient_details": {"phone": "237670000000"},
    "amount_sats": 20000,
    "gross_amount_minor": 10000,
    "recipient_amount_minor": 9900,
    "provider_fee_minor": 100,
    "platform_fee_minor": 0,
    "pricing": {
      "btc_usd_rate": "90000.00",
      "usd_currency_rate": "600.000",
      "currency_code": "XAF",
      "currency_minor_unit_exponent": 0
    },
    "status": "pending_2fa",
    "provider": "campay",
    "quote_expires_at": "2026-12-19T09:00:00+01:00",
    "created_at": "2026-12-19T08:55:00+01:00"
  }
}
```

The example uses illustrative values and timestamps. AFRIK's actual response includes the complete pricing snapshot and nullable lifecycle fields. Display the exact values returned by AFRIK. Amount fields ending in `_minor` are integer minor units of `currency_code`; `amount_sats` is integer satoshis. Format fiat amounts using `currency_minor_unit_exponent`.

The quote is immutable and expires at `quote_expires_at`. Do not locally recalculate the quote, modify its fees, or reuse it after expiry. Request a new quote when expired or when the customer changes the amount, recipient or corridor.

### 3. Confirm and authorize with 2FA

```http
POST /api/payouts/123/authorize
```

Body:

```json
{"code":"123456"}
```

The code is the customer's current six-digit authenticator code. Never log it or retain it after the request.

Possible outcomes include:

- HTTP 200 with `status: settled` or `status: failed`, terminal outcomes.
- HTTP 202 with `status: processing`, `provider_unknown`, or `compliance_review`, non-terminal outcomes.
- HTTP 202 with `error.code: payout_result_unknown`, where AFRIK is reconciling an uncertain result.
- HTTP 422 for invalid/expired quote, invalid TOTP, policy, KYC, or limit validation.
- HTTP 429 when the authorization attempt limit is reached.

A 200 or 202 response is not a generic success indicator for the user interface. Always read `data.status`. In particular, `provider_unknown` means do not ask the customer to retry or create another payout. BTC remains held while AFRIK reconciles the provider outcome.

### 4. Show payout history and refresh status

```http
GET /api/payouts?per_page=20&page=1
GET /api/payouts?status=processing&country_code=CM&currency_code=XAF&payout_rail=mobile_money
GET /api/payouts/123
```

Supported list filters:

- `status`: `quoted`, `pending_2fa`, `processing`, `provider_unknown`, `settled`, `failed`, `expired`, `awaiting_payment`, `amount_mismatch`, `funding_review`, `compliance_review`.
- `country_code`: two-letter ISO country code.
- `currency_code`: three-letter ISO currency code.
- `payout_rail`: configured rail slug.
- `per_page`: 1 to 50, default 20.
- `page`: positive page number.

The list response uses Laravel pagination metadata under `data`, with each item in `data.data`. The detail response uses the payout object directly under `data`. Poll the detail endpoint at a conservative interval while a payout is non-terminal, and stop polling when it reaches `settled`, `failed` or `expired`. Do not poll aggressively or treat an absent update as a failure.

### 5. Customer-facing status mapping

| AFRIK status | N9NE display guidance |
|---|---|
| `quoted` | Quote created, awaiting authorization |
| `pending_2fa` | Awaiting authenticator confirmation |
| `processing` | Processing payout |
| `provider_unknown` | Processing confirmation, do not retry |
| `compliance_review` | Under compliance review |
| `settled` | Completed |
| `failed` | Failed, show safe `failure_reason` if present |
| `expired` | Quote expired, request a new quote |
| `awaiting_payment` | Awaiting funding, only relevant if that funding lifecycle is exposed for the corridor |
| `amount_mismatch` | Funding amount under review |
| `funding_review` | Funding under review |

Only `settled` is a successful completed payout. A provider acceptance, a queued job, or an HTTP 200/202 is not proof of final settlement.

## N9NE display and data rules

- Wallet balances and transaction records must come from AFRIK wallet/ledger APIs. Never calculate a spendable balance by summing client-side history.
- Show BTC values in sats and BTC, and use the valuation fields returned by AFRIK when displaying USD equivalents.
- For fiat payout quotes, display `recipient_amount_minor`, `currency_code`, and currency precision, alongside BTC debit and fees. Do not confuse `gross_amount_minor` with the amount the recipient receives.
- Do not expose provider credentials, raw provider responses, webhook payloads, or internal middleware diagnostics in N9NE.
- Do not allow users to edit or delete an authorized payout. The canonical payout quote has no customer cancellation endpoint after creation; an un-authorized quote expires automatically.
- Use `GET /api/transactions` for the unified customer activity view. Use `/api/payouts` for canonical payout-specific filtering and detail.
- Treat 401 as an expired/invalid session and require re-authentication. Treat 403 as an account-readiness or permission restriction. Treat 409 as an idempotency conflict. Treat 422 as validation/policy feedback. Treat 429 according to `Retry-After`. Treat 5xx/connection timeouts as uncertain until the existing payout detail endpoint confirms state.

## Implementation sequence for N9NE

1. Build the AFRIK API client behind N9NE's backend service layer. Configure the API origin through environment configuration.
2. Implement customer authentication and secure server-side token/session handling.
3. Build the wallet overview and unified transaction history using AFRIK response values.
4. Build dynamic payout corridor discovery and schema-driven recipient forms.
5. Implement quote creation with UUID idempotency keys and immutable quote display.
6. Implement TOTP authorization and explicit status-aware response handling.
7. Implement payout history filters and detail refresh for non-terminal states.
8. Test unauthorized access, user isolation, duplicate submissions, key/payload mismatch, expired quote, invalid TOTP, insufficient BTC, KYC/limit blocks, provider timeout, delayed webhook, confirmed failure/refund and final settlement.

The currently enabled production corridor remains Cameroon/XAF through CamPay. The generic API supports future configured corridors, but N9NE must display only what the live corridor catalogue returns. Nigeria/NGN in the integration examples is not currently an active production corridor.

## N9NE administrator integration

N9NE administrator screens must use AFRIK's administrator API, never customer wallet endpoints, for platform-wide information. Authenticate server-to-server using a dedicated administrator bearer identity stored only in N9NE's encrypted server-side configuration. Do not expose the administrator token to browser JavaScript.

| N9NE workspace | AFRIK endpoint | Permission |
|---|---|---|
| Platform overview | `GET /api/admin/dashboard` | `dashboard.read` |
| Global ledger balances | `GET /api/admin/ledger/balances` | `ledger.read` |
| Global ledger journal search | `GET /api/admin/ledger/transactions` | `ledger.read` |
| Global ledger journal detail | `GET /api/admin/ledger/transactions/{id}` | `ledger.read` |
| Bitcoin operations | `GET /api/admin/operations/bitcoin` | `bitcoin.operations.read` |
| Lightning operations | `GET /api/admin/operations/lightning` | `lightning.operations.read` |
| Payout operations and reconciliation | `/api/admin/payout-transactions/*` | `payouts.read` / `payouts.operate` |
| Market, FX and provider configuration | `/api/admin/payout-markets*`, `/api/admin/payment-providers*` | `providers.read` / `providers.manage` |
| Runtime controls | `/api/admin/settings` | `settings.read` / `settings.manage` |
| Customer KYC review | `/api/admin/kyc/*` | `kyc.read` / `kyc.review` |
| Developer live-access review | `/api/admin/developer/compliance/*` | `developer_compliance.read` / `developer_compliance.review` |

AFRIK remains the authority for all data and decisions. N9NE may format and filter the returned data, but must not derive platform balances from a single customer's wallet, edit ledger entries, or infer provider settlement from an HTTP success response. Node operation endpoints are read-only snapshots.

### Nigeria NIP bank beneficiary flow

The customer API exposes the Graph bank directory and account-name resolution for the Nigeria bank-transfer form:

| Purpose | Method | Endpoint |
|---|---|---|
| Load Nigerian bank directory | `GET` | `/api/payouts/ng/banks` |
| Resolve a 10-digit account | `POST` | `/api/payouts/ng/resolve-account` |

Account resolution request:

```json
{
  "account_number": "0123456789",
  "bank_code": "058",
  "account_type": "personal"
}
```

Successful response returns `account_number`, `bank_code`, `beneficiary_name` and `account_type`. Only use the returned beneficiary name in the confirmation screen. The account resolution endpoint is throttled. Provider credentials and Graph sandbox/production selection are never supplied by N9NE.

The Nigeria Graph adapter implements the `NG` / `NGN` `nip_bank_transfer` rail and supports operatorless corridor routing. A Nigeria corridor is not automatically available just because bank discovery works. An administrator must configure and approve the NG market, NGN currency/rail schema and FX rate, enable the Graph provider in the selected environment, and verify the corridor appears in `GET /api/payout-corridors`. Keep production disabled until all Graph operational acceptance gates, including fee semantics and reconciliation, are explicitly cleared.
