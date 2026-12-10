# AFRIK Lightning integration operations

## Scope

AFRIK now supports two Lightning flows: fixed-value Lightning invoice funding for BTC-to-Cameroon-Mobile-Money payouts, and generic user Lightning wallet receive/send. The BTC-to-Mobile-Money Lightning flow retains its existing wallet/network eligibility rules. The generic Lightning wallet records activity in `lightning_payments` and uses a BTC wallet and user liability ledger account on the configured LND network. If Bitcoin Core and LND are configured for different networks, their balances remain separate. No cross-network balance aggregation is performed.

For the generic wallet implementation, read `LIGHTNING-WALLET-IMPLEMENTATION.md` for the complete setup and rollout instructions.

## Configuration

Start with Lightning disabled:

```dotenv
LND_ENABLED=false
LND_NETWORK=mainnet
LND_REST_HOST=127.0.0.1
LND_REST_PORT=8080
LND_REST_TIMEOUT=15
LND_TLS_CERT_PATH=/var/lib/lnd/tls.cert
LND_MACAROON_PATH=/var/lib/lnd/afrik-invoices.macaroon
LND_INVOICE_EXPIRY_SECONDS=1800
```

`LND_NETWORK` is configured independently from `BITCOIN_NETWORK`. The current intended arrangement is Bitcoin Core on `testnet4` and LND on `mainnet`. Do not change either setting merely to make them match. The generic Lightning wallet checks Bitcoin Core `getblockchaininfo` against `BITCOIN_NETWORK` and checks LND `getinfo` against `LND_NETWORK`, including `synced_to_chain=true`. Lightning payments and balances are kept on the LND network and are not merged with the on-chain testnet balance.

The LND REST listener must remain loopback-only. The PHP process must be able to read the TLS certificate and a dedicated, least-privilege macaroon with invoice create/read and router payment send/track permissions. Do not use the admin macaroon, expose REST/gRPC publicly, or place macaroon contents in `.env`.

The client verifies TLS using the configured certificate path and rejects non-loopback REST hosts.

## Database

The migration `2026_11_05_000000_add_lightning_funding_to_btc_mobile_money_payouts.php` adds invoice identity, payment request, msat amount, invoice state, expiry, settlement time, and failure details to `btc_mobile_money_payouts`. The generic wallet migration `2026_11_05_010000_create_lightning_payments_table.php` stores incoming and outgoing BOLT11 payment lifecycle records.

Check migration status before applying it:

```bash
php artisan migrate:status | grep lightning_funding
php artisan migrate --pretend
```

If the migration is already applied, do not run or recreate it. Back up the database before any schema change.

## Payment lifecycle

1. The user requests a BTC-to-Mobile-Money quote and selects Lightning.
2. The backend confirms Lightning is enabled and its configured network matches the Bitcoin wallet network.
3. The user authorizes the exact quote with Google Authenticator.
4. AFRIK creates one fixed-value invoice and stores its payment hash and payment request.
5. The scheduled reconciliation command looks up the invoice at LND.
6. AFRIK verifies the returned payment hash and actual amount paid in millisatoshis.
7. A verified receipt is posted as a balanced journal:
   - Debit `BTC:LIGHTNING:CUSTODY:{network}`.
   - Credit the user's existing `BTC:USER:{user_id}:{network}` liability account.
8. Only a timely, exactly matched payment that can be safely reserved is handed to the existing CamPay submission flow.

The ledger journal reference is derived from the Lightning payment hash. Existing journals are checked for matching metadata and both expected double-entry lines before the flow is allowed to continue.

## Generic Lightning wallet lifecycle

1. A user creates a fixed-amount receive invoice from `/wallet/bitcoin/lightning`.
2. AFRIK stores the invoice payment hash and BOLT11 request in `lightning_payments` and displays its QR code.
3. The scheduled generic wallet reconciler queries LND. Only an exact `SETTLED` invoice with the matching payment hash and exact millisatoshi amount is credited.
4. The user pastes a fixed-amount BOLT11 invoice to send. AFRIK decodes it with LND, checks network and expiry, and shows the amount and maximum fee.
5. Google Authenticator authorization is required. AFRIK reserves the amount plus maximum routing fee before calling LND.
6. `SendPaymentV2` is used for the payment. `TrackPaymentV2` reconciles in-flight or uncertain results. A payment is never automatically submitted again after an uncertain result.
7. A successful payment debits the user's BTC liability for the amount plus the actual fee. The Lightning custody asset is credited for the payment amount and the routing fee is credited to the Lightning fee revenue account.
8. Lightning receive/send records appear in the Lightning wallet balance and transaction history for the configured LND network. On-chain balances remain separate when configured on another network.

Unknown and in-flight outgoing payments retain their reservation. Do not manually release those reservations until LND reports a terminal state and AFRIK has posted the corresponding ledger journal. The initial implementation supports fixed-amount BOLT11 invoices in whole satoshis only. Lightning Address, LNURL, amountless invoices, keysend, and spontaneous payments are not included.

## Exception handling

- A hash or amount mismatch is marked for review. No CamPay payout is submitted.
- A late settlement is credited to the user's BTC liability and held for review. No CamPay payout is submitted.
- If the user balance cannot be safely reserved after crediting, the payment remains in funding review.
- If CamPay's submission result is uncertain, AFRIK retains the reservation and moves the payout to `provider_unknown`. It does not automatically submit a second withdrawal.
- If the application process dies after LND creates an invoice but before its payment hash is persisted, the invoice may be orphaned. Operations must reconcile LND invoices by memo/reference.
- If the application process dies after the verified reservation commits but before CamPay's response is persisted, the payout is marked `provider_unknown` after the recovery threshold. It is not resubmitted automatically.

## Accounting and liquidity

The Lightning custody asset account is separate from the Bitcoin Core on-chain custody account. Its balance must be reconciled to LND channel balances, pending HTLCs, channel fees, and operational node accounting.

A working LND node does not imply usable inbound or outbound liquidity. The previous integration review recorded no active channels at that checkpoint. Verify the current node state and arrange the required liquidity before user rollout.

## Commands and checks

The scheduled reconciliation commands are:

```bash
php artisan bitcoin:mobile-money:lightning-reconcile --limit=50
php artisan bitcoin:lightning-wallet:reconcile --limit=50
```

Both run every minute and exit without querying LND while `LND_ENABLED=false`.

Before enabling Lightning, run:

```bash
php -l app/Services/Lightning/LndRestClient.php
php -l app/Services/Lightning/LightningMobileMoneyFundingService.php
php -l app/Services/Lightning/LightningWalletService.php
php -l app/Console/Commands/ReconcileLightningInvoices.php
php -l app/Console/Commands/ReconcileLightningWalletPayments.php
php -l app/Services/Ledger/LedgerService.php
php -l app/Services/Bitcoin/BitcoinUserBalanceService.php
php -l app/Services/Bitcoin/BtcMobileMoneyQuoteService.php
php -l app/Http/Controllers/Bitcoin/MobileMoneyPayoutController.php
php artisan optimize:clear
php artisan route:list
php artisan list | grep lightning-reconcile
php artisan test
```

Run controlled testnet invoice, settlement, late-payment, mismatch, duplicate-reconciliation, ledger, and CamPay sandbox tests before considering mainnet. Do not test with user funds.

## Rollback

Set `LND_ENABLED=false` first. Remove the scheduler entry and revert the code changes only after checking for active Lightning-funded payout records. Do not drop invoice columns that contain records. Schema rollback requires a separate backup and data-retention decision.

## Developer API invoice recovery

The Developer Lightning API records an idempotency claim before asking LND to create an invoice. The opaque request UUID is included in the invoice memo and in the local `lightning_payments.metadata.developer_api.request_id` field. If the LND response is lost after the local payment record is created, the API service attempts to recover the record by that request UUID. `GET /api/v1/lightning/requests/{reference}` also performs a local recovery lookup before returning the request state.

If LND accepted an invoice but the local payment record was never committed, the request remains `unknown`. AFRIK deliberately does not issue a second LND invoice on retry. This prevents duplicate invoice creation but requires operational reconciliation against LND before the request can be closed. Do not create a new idempotency key to work around an unknown invoice request.
