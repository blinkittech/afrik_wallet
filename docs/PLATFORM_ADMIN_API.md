# AFRIK platform administrator API additions

Base prefix: `/api/admin`. Authentication is the existing AFRIK user bearer token for an active administrator whose email, profile and 2FA readiness requirements are satisfied. Each endpoint also enforces its named administrator permission.

## Platform overview

`GET /api/admin/dashboard`

Returns customer and administrator counts, wallet and Developer account counts, Bitcoin deposit and payout counts, Lightning payment counts, canonical local-fiat payout counts, status groupings, and posted ledger balances grouped by account type, asset and network.

## Financial ledger

`GET /api/admin/ledger/balances`

Returns journal-derived balances only. No node balance is mixed into the accounting ledger.

`GET /api/admin/ledger/transactions?reference=&type=&asset=BTC&network=mainnet&user_id=&from=&to=&per_page=25`

Returns paginated posted journals. `reference` is a partial match. The date range is inclusive of the supplied timestamps. `per_page` is 1 through 100.

`GET /api/admin/ledger/transactions/{id}`

Returns the posted journal with every entry's account identity, account type, direction and integer amount. BTC amounts are satoshis.

## Bitcoin node

`GET /api/admin/operations/bitcoin`

Returns Bitcoin Core chain sync state, chain height, header height, verification progress, network metadata, and a safe wallet balance snapshot when wallet RPC is available. Wallet balances are decimal BTC strings. It never returns private key material or arbitrary RPC output.

## Lightning node

`GET /api/admin/operations/lightning`

Returns LND identity and sync state, on-chain wallet balances, channel balances, pending channel count and a safe channel inventory. Monetary values are integer sats. It does not expose macaroons, TLS files or payment secrets.

## Read-only guarantee

Every endpoint in this addition is GET-only. No endpoint broadcasts transactions, submits payouts, sends Lightning payments, changes channel state, or mutates the ledger. Node connectivity failures are sanitized and returned as HTTP 503. A disabled node integration returns `status=not_configured` without attempting a connection.

## Permissions

The migration `2026_12_19_180000_add_platform_reporting_and_node_read_permissions.php` creates `ledger.read`, `bitcoin.operations.read`, and `lightning.operations.read`, then assigns them to built-in super_admin, administrator, operations and auditor roles. Custom roles require explicit permission assignment.
