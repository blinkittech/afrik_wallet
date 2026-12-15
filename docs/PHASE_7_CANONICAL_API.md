# Canonical fiat payout API

These endpoints are available to an authenticated, account-ready customer. They create canonical `PayoutTransaction` records and do not create legacy `BtcMobileMoneyPayout` rows.

The only currently enabled corridor is CM / XAF / `mobile_money` with `MTN` or `ORANGE`. Quote creation is rejected if the global fiat payout switch, CamPay deployment switch, provider catalogue approval or corridor capability is unavailable.

## Create a quote

`POST /api/payouts/quotes`

Headers:

```http
Authorization: Bearer <customer-token>
Idempotency-Key: <uuid>
Content-Type: application/json
```

Body:

```json
{
  "country_code": "CM",
  "currency_code": "XAF",
  "payout_rail": "mobile_money",
  "operator": "MTN",
  "recipient_reference": "237670000000",
  "amount_mode": "XAF",
  "amount": "25000",
  "wallet_source": "onchain"
}
```

`amount_mode` is `BTC` or `XAF`. `wallet_source` is `onchain` or `lightning`, subject to the configured wallet network. The canonical quote endpoint currently supports internal BTC wallet funding only. External funding remains on the existing `/api/mobile-money/quotes` flow.

The response contains the canonical payout ID, reference, corridor, recipient amount, BTC satoshis, fees, status and quote expiry. Monetary values are integer minor units or satoshis.

The idempotency key is bound to the authenticated user and a hash of the normalized request. Reusing it with a different request returns HTTP 409.

## List and inspect payouts

- `GET /api/payouts`
- `GET /api/payouts/{payout}`

Only canonical-only payouts owned by the authenticated customer are returned by these endpoints.

## Authorize

`POST /api/payouts/{payout}/authorize`

Body:

```json
{
  "code": "123456"
}
```

A valid, unused Google Authenticator code is required. The API performs compliance/risk checks, reserves the applicable limits, verifies available BTC and posts the double-entry debit before asking the provider to submit. A provider timeout returns an uncertain state. Do not submit a second payout; check `GET /api/payouts/{payout}` while AFRIK reconciles the original provider reference.

## Legacy compatibility

The existing `/api/mobile-money/*` endpoints remain available for the current external funding and compatibility workflows. Do not mix payout IDs between the legacy and canonical endpoints.
