# AFRIK Developer Network Environments

AFRIK customer/core operations default to Bitcoin Mainnet (`main`) and Lightning Mainnet (`mainnet`).

AFRIK developer credentials are permanently bound to one Bitcoin network:

- Developer sandbox credentials: `testnet4` only.
- Developer live credentials: `main` only, and only after the developer account has approved live access.

The default customer/core connection is always Mainnet. Testnet4 is never a global application default and is selected only by a developer sandbox API key or an explicit operator diagnostic for the sandbox environment.

The network is selected from the authenticated API key on the server. A request body, query parameter, header, application setting, or publishable key(API KEY) cannot override it. Key rotation preserves the original network. A developer who receives live approval must create a separate live key. Existing sandbox keys remain Testnet4.

## Configure the two existing VPS nodes

Configure both profiles in the AFRIK `.env`. Use the RPC endpoints, credentials, and wallet names already provisioned on the VPS. Keep RPC bound to loopback or a private network and never expose it publicly.

```dotenv
# Existing Testnet4 node, used by sandbox API keys.
BITCOIN_TESTNET4_RPC_ENABLED=true
BITCOIN_TESTNET4_RPC_URL=http://127.0.0.1:48332
BITCOIN_TESTNET4_RPC_USER=CHANGE_ME_TESTNET4_RPC_USER
BITCOIN_TESTNET4_RPC_PASSWORD=CHANGE_ME_TESTNET4_RPC_PASSWORD
BITCOIN_TESTNET4_RPC_WALLET=CHANGE_ME_TESTNET4_WALLET
BITCOIN_TESTNET4_RPC_TIMEOUT=20

# Existing production Mainnet node, used only by approved live API keys.
BITCOIN_MAINNET_RPC_ENABLED=true
BITCOIN_MAINNET_RPC_URL=http://127.0.0.1:8332
BITCOIN_MAINNET_RPC_USER=CHANGE_ME_MAINNET_RPC_USER
BITCOIN_MAINNET_RPC_PASSWORD=CHANGE_ME_MAINNET_RPC_PASSWORD
BITCOIN_MAINNET_RPC_WALLET=CHANGE_ME_MAINNET_WALLET
BITCOIN_MAINNET_RPC_TIMEOUT=20
```

The port and wallet examples above are illustrative defaults only. Set the actual ports and wallet names already in use on the VPS. Mainnet profile values take precedence for normal customer/core operations. Testnet4 values are read only for sandbox developer API keys. Legacy `BITCOIN_RPC_*` values are used as Mainnet fallbacks only when `BITCOIN_NETWORK=main`, so Testnet4 credentials cannot accidentally become the customer default.

`BITCOIN_NETWORK` no longer selects the customer/core network. The customer/core network is pinned to Mainnet. Developer API networks are selected exclusively from each key's immutable network binding.

## Runtime safety

For each developer API request that reaches Bitcoin Core, AFRIK first calls `getblockchaininfo` on the selected profile and verifies the returned `chain` is exactly the API key's immutable network. The request is stopped on a missing profile, missing credentials, RPC failure, or chain mismatch. The verification is cached only for the current HTTP request.

Lightning is independently gated. A Testnet4 Bitcoin key can use only the separately configured Testnet4 LND profile, and a Mainnet key can use only Mainnet LND. Sandbox Lightning stays unavailable until the Testnet4 LND node reports the expected network, has at least one active channel, and passes the isolated invoice/payment checks. A synced node with zero active channels is not ready for Lightning settlement. No Mainnet LND fallback is permitted.

## Testnet4 LND funding and channel readiness

The Testnet4 LND service may be running and synced while still having no spendable Lightning liquidity. Generate a Testnet4 on-chain address using the separate Testnet4 LND directory and credentials:

```bash
sudo -u lnd /usr/local/bin/lncli \
  --lnddir=/var/lib/lnd-testnet4 \
  --network=testnet4 \
  --rpcserver=127.0.0.1:20009 \
  --tlscertpath=/var/lib/lnd-testnet4/tls.cert \
  --macaroonpath=/var/lib/lnd-testnet4/data/chain/bitcoin/testnet4/admin.macaroon \
  newaddress p2wkh
```

Send Testnet4 coins from a testnet faucet to that address. Do not send Mainnet funds. Check the Testnet4 LND wallet balance with the same command options followed by `walletbalance`. Use only Testnet4 funds to connect to a Testnet4 peer and open a modest channel. Wait for the funding transaction to confirm and verify that `listchannels` reports at least one active channel. Receiving Lightning payments also requires inbound liquidity from the peer or a suitable channel arrangement.

Only after the Testnet4 chain, wallet, peer and channel checks pass should the operator run the AFRIK Testnet4 profile enablement script. Keep `LND_TESTNET4_ENABLED=false` until that script confirms readiness. Do not change, stop or restart the Mainnet `lnd.service` as part of Testnet4 setup.

## Activation checklist

1. Configure both profiles with the real VPS RPC values.
2. Confirm both nodes are reachable from the AFRIK application host.
3. Confirm Testnet4 RPC `getblockchaininfo` returns `chain: testnet4`.
4. Confirm Mainnet RPC `getblockchaininfo` returns `chain: main`.
5. Ensure the configured wallets exist and are loaded on their corresponding nodes.
6. Run the AFRIK developer network feature tests and the full regression suite.
7. Test a sandbox address and transaction using a sandbox key, then verify its transaction on Testnet4 only.
8. Verify an unapproved account cannot create or authenticate a Mainnet key.
9. Approve a test developer account, issue a separate live key, and verify Mainnet operations using that key only.
10. Verify the old sandbox key still reports and uses `testnet4`.
11. Schedule deposit scanning for both profiles: `php artisan bitcoin:scan-deposits --network=testnet4` and `php artisan bitcoin:scan-deposits --network=main`.
12. Schedule payout processing for both profiles: `php artisan bitcoin:payouts:process --network=testnet4` and `php artisan bitcoin:payouts:process --network=main`, plus the matching `bitcoin:payouts:reconcile --network=...` commands. Keep the existing execution hold and broadcast safety switches in force until the separate network tests pass.

Do not issue developer live credentials until Mainnet RPC, Mainnet LND, compliance approval, and the complete test suite have been verified. Normal AFRIK customer operations remain Mainnet by default.
