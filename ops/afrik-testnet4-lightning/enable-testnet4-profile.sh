#!/usr/bin/env bash
set -Eeuo pipefail

if [[ ${EUID} -ne 0 ]]; then
  echo 'Run as root: sudo bash enable-testnet4-profile.sh /absolute/path/to/afrik/.env' >&2
  exit 1
fi
APP_ENV="${1:-}"
[[ -n "$APP_ENV" && -f "$APP_ENV" ]] || { echo 'Pass the exact AFRIK .env path.' >&2; exit 1; }
APP_ENV="$(readlink -f "$APP_ENV")"

# Do not enable the API profile until the independent Testnet4 LND is fully usable.
VERIFY_DIR="$(cd "$(dirname "$0")" && pwd)"
bash "$VERIFY_DIR/verify-testnet4-lnd.sh"

INFO="$("${LNCLI_BIN:-/usr/local/bin/lncli}" --lnddir=/var/lib/lnd-testnet4 --network=testnet4 --rpcserver=127.0.0.1:20009 --tlscertpath=/var/lib/lnd-testnet4/tls.cert --macaroonpath=/var/lib/lnd-testnet4/data/chain/bitcoin/testnet4/admin.macaroon getinfo)"
printf '%s\n' "$INFO" | python3 -c 'import json,sys; d=json.load(sys.stdin); assert d.get("chains", [{}])[0].get("network") == "testnet4"; assert d.get("synced_to_chain") is True; assert int(d.get("num_peers",0)) > 0; assert int(d.get("num_active_channels",0)) > 0' || {
  echo 'Refusing to enable Testnet4 Lightning. Require Testnet4 sync, at least one peer and one active channel.' >&2
  exit 1
}

STAMP="$(date +%Y%m%d-%H%M%S)"
cp -a "$APP_ENV" "$APP_ENV.backup-testnet4-enable-$STAMP"
TMP="$(mktemp "${APP_ENV}.XXXXXX")"
awk '
  BEGIN { found=0 }
  index($0,"LND_TESTNET4_ENABLED=")==1 { print "LND_TESTNET4_ENABLED=true"; found=1; next }
  { print }
  END { if (!found) print "LND_TESTNET4_ENABLED=true" }
' "$APP_ENV" > "$TMP"
chown --reference="$APP_ENV" "$TMP"
chmod --reference="$APP_ENV" "$TMP"
mv -f "$TMP" "$APP_ENV"
echo 'LND_TESTNET4_ENABLED=true. Clear Laravel config cache before accepting sandbox Lightning traffic.'
