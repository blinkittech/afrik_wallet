# Phase 1 Bitcoin Layer 1 deposits, source review

Review basis: the `afrik-wallet-core(7).zip` source archive and the Phase 1 acceptance checklist in `AFRIK Platform Completion.md`.

## Source findings

The source already contains:

- Shared customer and Developer receiving-address generation through `BitcoinDepositAddressService`.
- Configured-network checks and Bitcoin Core wallet ownership verification for generated addresses.
- Durable address-generation attempts, label-based recovery after interrupted RPC calls, and fail-closed handling of ambiguous recovery state.
- Wallet-scoped incremental `listsinceblock` scanning with a persisted per-network scan cursor.
- Confirmation refresh through wallet-scoped `gettransaction` for known uncredited deposits.
- Output-level identity using network, transaction ID, and `vout`, allowing distinct outputs in one transaction to be recorded independently.
- Idempotent ledger credit delegation and activity logging.
- Removed-output handling that marks uncredited deposits orphaned and credited deposits for reorganisation review without automatically reversing a posted credit.
- Developer deposit list/detail endpoints with user, network, scope, and pagination restrictions.
- Customer wallet and combined transaction-history endpoints.

## Changes in this patch

The customer API previously exposed deposits only through combined transaction history. It did not expose a dedicated customer deposit list or individual deposit detail endpoint. This patch adds:

- `GET /api/bitcoin/deposits`
- `GET /api/bitcoin/deposits/{deposit}`

Both endpoints use the authenticated customer's identity and configured Bitcoin network, support status/transaction filtering and pagination for the list, and omit internal metadata. Feature tests cover listing, detail, ownership isolation, network isolation, status filtering, and pagination.

The scanner test suite also gains an explicit multiple-output test proving that two outputs sharing a transaction ID are recorded and credited as separate deposit records.

## Verification status

- PHP syntax validation: passed for all 290 PHP files under `app`, `routes`, `database`, and `tests` in this archive after the patch.
- PHPUnit regression: not run in this review environment. The archive has no `vendor` directory, the runtime has no PostgreSQL or SQLite PDO driver, and no Composer executable/cache is available here. Do not interpret the source review or syntax validation as a passing test suite.
- Bitcoin Core connectivity, wallet-scoped RPC behaviour, live confirmation progression, and real reorganisation behaviour remain deployment-level checks. They must be verified on an isolated Bitcoin test network, never by initiating real-money activity during ordinary regression.

## Remaining Phase 1 evidence

Run the focused tests and full regression suite against the isolated `afrik_wallet_test` PostgreSQL database after installing dependencies and enabling `pdo_pgsql`. Then verify the RPC integration against a disposable/test Bitcoin Core wallet on the configured test network. Do not run the suite against the production database or perform a mainnet deposit/withdrawal as part of this check.
