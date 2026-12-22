#!/usr/bin/env bash
set -Eeuo pipefail

LND_DIR="/var/lib/lnd-testnet4"
LNCLI_BIN="${LNCLI_BIN:-$(command -v lncli 2>/dev/null || true)}"
LNCLI_BIN="${LNCLI_BIN:-/usr/local/bin/lncli}"
TLS_CERT="$LND_DIR/tls.cert"
MACAROON="$LND_DIR/data/chain/bitcoin/testnet4/admin.macaroon"
RPC_SERVER="127.0.0.1:20009"

fail() { echo "ERROR: $*" >&2; exit 1; }
[[ -x "$LNCLI_BIN" ]] || fail "lncli is not executable: $LNCLI_BIN"
systemctl is-active --quiet bitcoind.service || fail 'Testnet4 Bitcoin Core is not active.'
systemctl is-active --quiet lnd-testnet4.service || fail 'lnd-testnet4.service is not active.'
[[ -r "$TLS_CERT" ]] || fail "Testnet4 TLS certificate is not readable: $TLS_CERT"
[[ -r "$MACAROON" ]] || fail "Testnet4 admin macaroon is not readable: $MACAROON. Initialize the Testnet4 wallet first."

INFO="$("$LNCLI_BIN" --lnddir="$LND_DIR" --network=testnet4 --rpcserver="$RPC_SERVER" --tlscertpath="$TLS_CERT" --macaroonpath="$MACAROON" getinfo)"
printf '%s\n' "$INFO" | python3 -c '
import json,sys
try:
    d=json.load(sys.stdin)
except Exception as e:
    print("Could not parse lncli getinfo JSON:", e, file=sys.stderr); sys.exit(2)
chains=d.get("chains") or []
network=(chains[0].get("network") if chains else "")
synced=bool(d.get("synced_to_chain", False))
peers=int(d.get("num_peers", 0))
channels=int(d.get("num_active_channels", 0))
print("LND network:", network)
print("Synced to chain:", synced)
print("Connected peers:", peers)
print("Active channels:", channels)
if network != "testnet4":
    print("FAIL: LND is not on Testnet4", file=sys.stderr); sys.exit(3)
if not synced:
    print("WAIT: LND has not synchronized to the Testnet4 chain", file=sys.stderr); sys.exit(4)
if peers < 1:
    print("WAIT: LND has no connected peers yet")
if channels < 1:
    print("WAIT: no active Lightning channels. Payment execution is not ready.")
if peers > 0 and channels > 0:
    print("READY: chain sync, peer connectivity and at least one active channel are present.")
'

if command -v ss >/dev/null 2>&1; then
  echo
  echo 'Testnet4 LND listeners:'
  ss -lntp 2>/dev/null | grep -E ':(19735|20009|18080)[[:space:]]' || true
fi

echo
echo 'Mainnet LND status was not changed by this verifier:'
systemctl is-active lnd.service || true
