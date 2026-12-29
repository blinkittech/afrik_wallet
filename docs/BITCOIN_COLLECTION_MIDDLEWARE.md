# Bitcoin Collection Middleware

This feature adds exact-amount Bitcoin collection sessions and fixed-amount collection links without changing AFRIK Core wallet behavior.

## Ownership and boundaries

- AFRIK Core remains authoritative for custody, Bitcoin node operations, address generation primitives, deposit scanning, confirmation, and the BTC ledger.
- AFRIK Middleware owns collection links, payment sessions, fiat/BTC quotes, fee snapshots, collection lifecycle, and fee accounting.
- N9NE is the only customer and merchant-facing integration layer. It calls AFRIK's private collection endpoints server-to-server.
- N9NE remains database-free. Collection records and accounting journals are stored in AFRIK.
- WooCommerce must call N9NE only. It must not call AFRIK directly.

The new `BitcoinCollectionSession` model uses a unique address created by the existing `DeveloperPaymentRequestAddressService`. The address-generation primitive and Bitcoin Core adapters are not modified. Personal and payment-link collections are mainnet-only. WooCommerce sessions inherit `main` or `testnet4` from the N9NE Developer API key.

## Amount and fee policy

Collections accept exact fiat amounts. The shared platform fee is configured in basis points:

- `0` means no fee until configured.
- `100` means 1%.
- `250` means 2.5%.
- `10000` basis points equals 100%, but the setting is capped at 5000 basis points (50%).

The fee is rounded up to the currency's smallest unit and added on top of the requested amount. The quote stores the requested amount, fee, total amount, fiat rate, BTC/USD rate, BTC amount, fee rate, and expiry. The payer sends one Bitcoin payment for the total. Once the full amount is credited through AFRIK's existing confirmed-deposit ledger flow, Middleware posts a second balanced journal:

- Debit the collection owner's BTC liability by the fee satoshis.
- Credit `BTC:REVENUE:COLLECTION_FEES:{network}` by the same amount.

No second on-chain transaction is created. The fee journal reference is deterministic per collection session, making retries idempotent. Partial payments do not settle the fee until the full gross amount is credited. Overpayments retain the same snapshotted fee. Late payments remain monitored and are marked for review, while the fee is allocated after the full gross amount is verified.

The initial configured fee is zero. Administrators can change `services.bitcoin_collections.fee_bps` through the existing AFRIK Runtime Settings API. Existing sessions retain their fee snapshot.

## Expiry and address behavior

The quote window is fixed at 30 minutes. A quote/session expires, not the Bitcoin address. AFRIK continues scanning the unique address after expiry. A payment first detected after expiry is marked `review_required`; it is not discarded. Its full gross credit and fee journal are retained, but WooCommerce does not receive `payment.received` until an administrator approves the late payment. Reorganisation cases remain blocked until the reorg flag is cleared. The scheduled command `app:expire-bitcoin-collection-sessions` updates unused expired sessions.

Each payer/browser session opening a fixed-amount link receives a new payment session and unique address. N9NE reuses the same idempotency key for refreshes in the same browser session until that quote expires. A later attempt gets a new address.

## Private N9NE integration

Set the same high-entropy secret in both AFRIK and N9NE environments:

```dotenv
N9NE_AFRIK_INTERNAL_TOKEN=<shared-random-secret>
```

Keep this token server-side. Never expose it in browser JavaScript, public pages, WooCommerce settings, or plugin code.

AFRIK private routes:

- `POST /api/internal/collections/sessions`
- `GET /api/internal/collections/sessions/{uuid}`
- `POST /api/internal/collections/links`
- `GET /api/internal/collections/links?owner_user_id={uuid}`
- `GET /api/internal/collections/links/{uuid}`
- `POST /api/internal/collections/links/{uuid}/disable`
- `POST /api/internal/collections/links/{uuid}/sessions`

All routes require `X-N9NE-Internal-Token`. Creation routes require `Idempotency-Key`. A WooCommerce request to `POST /api/internal/collections/sessions` must include `developer_api_key_id`; AFRIK independently verifies that the key is active, belongs to the owner and active application, has `payment_requests:write`, matches the requested network, and uses an administrator-enabled environment. `developer_app_id` is optional and, if supplied, must match the application attached to that key. N9NE must not be treated as the authority for a caller-selected network.

## Late-payment operations

Administrators with `bitcoin_collections.read` can inspect pending collection reviews through `GET /api/admin/bitcoin-collections/review`. Administrators with `bitcoin_collections.review` can approve a fully credited late collection through `POST /api/admin/bitcoin-collections/{uuid}/approve-late-payment`, with a required review note. AFRIK rechecks credited deposits and open reorganisation flags under a row lock before approving. Approval records the administrator and note, preserves the fee journal, and releases the idempotent merchant `payment.received` webhook. Partial late payments and collections with an unresolved reorganisation cannot be approved through this endpoint.

## Currency rates

USD uses an identity USD/USD rate. Other fiat currencies require an active AFRIK payout market rate or a configured entry in `FIAT_EXCHANGE_RATES_JSON`. XAF can use the existing admin-managed USD/XAF rate. A currency without a valid rate cannot be quoted.

## N9NE merchant API facade

N9NE exposes:

- `POST /api/v1/payment-sessions`
- `GET /api/v1/payment-sessions/{uuid}`

The caller authenticates with its N9NE Developer API key. The key's environment selects mainnet or Testnet4. The key must have `payment_requests:write` to create sessions and `payment_requests:read` to retrieve them. `Idempotency-Key` is mandatory for creation. N9NE validates the key with AFRIK `/api/v1/me` and passes the resolved AFRIK `api_key_id` from `/api/v1/me` as `developer_api_key_id` to the private collection endpoint. AFRIK independently revalidates the key, scope, owner, application and environment before generating an address.

The API request body uses `amount` and `currency`, not satoshis. N9NE returns a hosted `checkout_url`, exact fiat breakdown, BTC amount, unique address, status, and expiry.
