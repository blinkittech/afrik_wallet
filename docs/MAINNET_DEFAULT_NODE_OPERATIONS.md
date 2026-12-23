# Mainnet Default and Node Operations

## Network policy

AFRIK customer and core wallet operations use Bitcoin Mainnet (`main`) and Lightning Mainnet (`mainnet`) by default.

Developer API network selection is separate and immutable per API key:

- Sandbox key: Bitcoin Testnet4 and Testnet4 LND.
- Live key: Bitcoin Mainnet and Mainnet LND, after developer live-access approval.
- A sandbox key cannot select Mainnet through a request parameter, header, or payload.
- A Testnet4 node is never promoted as a fallback for customer or live operations.

The global customer defaults are pinned to Mainnet in `config/bitcoin.php`. `BITCOIN_MAINNET_*` and `LND_*` configure the live nodes. `BITCOIN_TESTNET4_*` and `LND_TESTNET4_*` configure the isolated sandbox nodes. The Testnet4 profiles are disabled unless their explicit enable flags are true.

## Live node operations

The administrator endpoints are read-only:

- `GET /api/admin/operations/bitcoin` queries the explicit Mainnet Bitcoin profile, verifies that Core reports `chain=main`, and reads the configured Mainnet custody wallet.
- `GET /api/admin/operations/lightning` queries the Mainnet LND profile as its primary result and reports Testnet4 separately under `profiles.testnet4`.
- `GET /api/admin/system/health` reports configuration readiness without external node probes.
- `POST /api/admin/system/diagnostics` performs live read-only RPC and LND connectivity checks.

A Mainnet node is reported as online only when the RPC responds and the reported chain matches Mainnet. A chain mismatch is reported explicitly and is never presented as a healthy Mainnet node. Lightning is online only when LND responds, reports Mainnet, and is synchronized to chain.

The node endpoints return a `last_checked_at` timestamp. They do not submit Bitcoin transactions, broadcast payouts, create Lightning invoices, send payments, modify channels, or expose private keys or macaroons.

## Deployment checks

After installing a code update:

1. Confirm the Mainnet and Testnet4 credentials remain separate in `.env`.
2. Confirm Mainnet RPC points to `127.0.0.1:8332` and the Mainnet LND REST endpoint points to the configured local Mainnet service.
3. Confirm Testnet4 RPC points to its own local port and Testnet4 LND uses its own certificate and macaroon paths.
4. Run `php artisan config:clear` followed by `php artisan config:cache`.
5. Run the authenticated admin node operations endpoints and the system diagnostics endpoint.
6. Confirm Mainnet reports `chain=main` and Mainnet LND reports `network=mainnet`.
7. Confirm a sandbox developer key still selects only Testnet4, and an unapproved developer account cannot use a Mainnet live key.

Do not turn on Bitcoin payout broadcasting or remove the payout execution hold as part of node monitoring. Node availability and transaction-execution authorization are separate controls.

A successful code deployment or a running systemd process is not, by itself, proof that AFRIK is fully operational. The authenticated RPC checks, network identity checks, LND synchronization, wallet availability, ledger reconciliation, and the regression suite must all pass.
