# AFRIK Testnet4 Lightning Sandbox Isolation

## Purpose

AFRIK keeps the developer sandbox Lightning environment on Bitcoin Testnet4 and keeps approved live developer access on Bitcoin Mainnet. The server selects the network from the immutable developer API key binding. Clients cannot supply a network override.

The Testnet4 LND daemon is a separate process with its own data directory, TLS certificate, wallet seed, macaroons, RPC/REST listeners and P2P port. It uses the existing Testnet4 Bitcoin Core service and does not share the Mainnet LND data directory or credentials.

## Offline-first workflow

1. Extract this phase package on the offline development machine.
2. Run `install-offline.sh /path/to/offline/afrik-wallet-core`.
3. Run the focused Developer Lightning tests and the complete AFRIK test suite.
4. Run `package-online.sh /path/to/offline/afrik-wallet-core /path/to/output/afrik-testnet4-lightning-online.zip` only after the tests pass.
5. Transfer the generated online ZIP to the production VPS.
6. Run its `install-online.sh` against the production AFRIK application directory.
7. Install the separate Testnet4 LND daemon using `ops/afrik-testnet4-lightning/setup-testnet4-lnd.sh` and the exact production `.env` path.
8. Initialize a new Testnet4 LND wallet, verify sync/peers/channels, then enable the AFRIK Testnet4 profile.

The application patch installer does not run migrations. It does not modify Mainnet LND or Bitcoin Core configuration.

## Required existing server components

This phase reuses the existing server components only:

- `/usr/local/bin/lnd`
- `/usr/local/bin/lncli`
- Existing `lnd` service account and group
- Existing Mainnet `lnd.service`
- Existing Testnet4 `bitcoind.service`
- Existing Testnet4 Bitcoin Core RPC at `127.0.0.1:48332`
- Existing Testnet4 ZMQ endpoints `127.0.0.1:48334` and `127.0.0.1:48335`

The installer checks the binary path, executable permissions and whether the existing `lnd` service account can execute it. If a custom path is required, use `LND_BIN=/absolute/path/to/lnd` and `LNCLI_BIN=/absolute/path/to/lncli` as environment overrides. It never downloads or installs another LND binary.

## Testnet4 Bitcoin Core environment

These values must already exist in the production AFRIK `.env` and must match `/etc/bitcoin/bitcoin.conf`:

```dotenv
BITCOIN_TESTNET4_RPC_ENABLED=true
BITCOIN_TESTNET4_RPC_URL=http://127.0.0.1:48332
BITCOIN_TESTNET4_RPC_USER=afrik_testnet4
BITCOIN_TESTNET4_RPC_PASSWORD=THE_EXISTING_TESTNET4_RPC_PASSWORD
BITCOIN_TESTNET4_RPC_WALLET=custody_testnet4
```

Do not change the Mainnet RPC credentials. Do not paste the Testnet4 RPC password into chat or terminal output.

## Install the separate Testnet4 LND service

From the installed online package, run:

```bash
sudo env LND_BIN=/usr/local/bin/lnd LNCLI_BIN=/usr/local/bin/lncli \
  bash ops/afrik-testnet4-lightning/setup-testnet4-lnd.sh /absolute/path/to/afrik/.env
```

The script creates:

- Service: `lnd-testnet4.service`
- Config: `/etc/lnd/lnd-testnet4.conf`
- Data: `/var/lib/lnd-testnet4`
- P2P: `0.0.0.0:19735`
- gRPC: `127.0.0.1:20009`
- REST: `127.0.0.1:18080`

The Mainnet service `lnd.service`, its config, wallet, TLS certificate and macaroons are not changed or restarted. The installer backs up the AFRIK `.env` and any pre-existing Testnet4-specific config/service files before replacing them. It deliberately leaves `LND_TESTNET4_ENABLED=false`.

If the VPS firewall is enabled, allow inbound TCP port `19735` for Testnet4 LND peer connectivity. Do not expose REST `18080` or gRPC `20009` publicly.

## Initialize a completely separate Testnet4 wallet

After the service starts, create a new wallet. Do not reuse or import the Mainnet LND seed.

```bash
sudo -u lnd /usr/local/bin/lncli \
  --lnddir=/var/lib/lnd-testnet4 \
  --network=testnet4 \
  --rpcserver=127.0.0.1:20009 \
  --tlscertpath=/var/lib/lnd-testnet4/tls.cert \
  create
```

Keep the new Testnet4 seed in secure offline storage. It is not the Mainnet seed. After a VPS restart, if this LND instance is waiting for wallet unlock, run:

```bash
sudo -u lnd /usr/local/bin/lncli \
  --lnddir=/var/lib/lnd-testnet4 \
  --network=testnet4 \
  --rpcserver=127.0.0.1:20009 \
  --tlscertpath=/var/lib/lnd-testnet4/tls.cert \
  --macaroonpath=/var/lib/lnd-testnet4/data/chain/bitcoin/testnet4/admin.macaroon \
  unlock
```

## Verify before enabling sandbox Lightning

```bash
sudo bash ops/afrik-testnet4-lightning/verify-testnet4-lnd.sh
```

The verifier checks the Testnet4 service, wallet credentials, LND chain identity and chain synchronization. It reports connected peers and active channels. A node that is synchronized but has no active channels is not ready to execute Lightning payments.

Once the node is synchronized, has at least one connected peer and at least one active channel, enable the AFRIK profile:

```bash
sudo bash ops/afrik-testnet4-lightning/enable-testnet4-profile.sh /absolute/path/to/afrik/.env
```

Then clear Laravel's cached configuration from the AFRIK project directory:

```bash
cd /absolute/path/to/afrik
php artisan optimize:clear
```

The enable script refuses to set `LND_TESTNET4_ENABLED=true` unless the independent Testnet4 LND reports Testnet4, chain sync, at least one peer and at least one active channel.

## AFRIK Testnet4 LND environment profile

The server installer writes these values and keeps the profile disabled until readiness checks pass:

```dotenv
LND_TESTNET4_ENABLED=false
LND_TESTNET4_REST_HOST=127.0.0.1
LND_TESTNET4_REST_PORT=18080
LND_TESTNET4_REST_TIMEOUT=15
LND_TESTNET4_TLS_CERT_PATH=/var/lib/lnd-testnet4/tls.cert
LND_TESTNET4_MACAROON_PATH=/var/lib/lnd-testnet4/data/chain/bitcoin/testnet4/admin.macaroon
```

Optional transaction limits already have safe defaults in `config/bitcoin.php` and can be set explicitly:

```dotenv
LND_TESTNET4_MAX_INVOICE_SATS=100000000
LND_TESTNET4_MAX_PAYMENT_SATS=100000000
LND_TESTNET4_MAX_PAYMENT_FEE_SATS=5000
LND_TESTNET4_PAYMENT_TIMEOUT_SECONDS=60
LND_TESTNET4_PAYMENT_FEE_ESTIMATE_TIMEOUT_SECONDS=15
LND_TESTNET4_INVOICE_EXPIRY_SECONDS=1800
```

## Network isolation enforced by AFRIK

- A `main` developer key resolves to the Mainnet LND profile and requires approved live API access.
- A `testnet4` developer key resolves to the Testnet4 LND profile and does not require live approval.
- A key whose Lightning network binding disagrees with its Bitcoin network binding is denied.
- Payment history, payment details, cancellation, invoice refresh, idempotency recovery and request-status lookups are filtered by the key's immutable network.
- Mainnet and Testnet4 use distinct Bitcoin Core RPC profiles and distinct LND credentials.
- The application restores the previous runtime Lightning profile after each key-scoped operation.
- Admin Lightning operations and system health diagnostics report Mainnet and Testnet4 profiles separately. Runtime settings expose each profile's enabled state and local endpoint, without exposing credentials or macaroon paths.

## Rollback

The LND installer creates a timestamped backup under `/var/backups/afrik-testnet4-lnd-*`. To disable the Testnet4 service without affecting Mainnet:

```bash
sudo systemctl disable --now lnd-testnet4.service
```

Set `LND_TESTNET4_ENABLED=false` in the AFRIK `.env`, then run `php artisan optimize:clear`. Do not remove `/var/lib/lnd-testnet4` unless the Testnet4 wallet data has been intentionally backed up and is no longer needed.
