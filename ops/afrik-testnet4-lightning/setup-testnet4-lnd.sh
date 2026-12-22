#!/usr/bin/env bash
set -Eeuo pipefail

# Installs a second LND daemon for Testnet4. Never edits or restarts Mainnet LND.
if [[ ${EUID} -ne 0 ]]; then
  echo 'Run as root: sudo bash setup-testnet4-lnd.sh /absolute/path/to/afrik/.env' >&2
  exit 1
fi

APP_ENV="${1:-}"
if [[ -z "$APP_ENV" || ! -f "$APP_ENV" ]]; then
  echo 'Pass the exact AFRIK .env path as the first argument.' >&2
  exit 1
fi
APP_ENV="$(readlink -f "$APP_ENV")"

LND_BIN="${LND_BIN:-$(command -v lnd 2>/dev/null || true)}"
LNCLI_BIN="${LNCLI_BIN:-$(command -v lncli 2>/dev/null || true)}"
LND_BIN="${LND_BIN:-/usr/local/bin/lnd}"
LNCLI_BIN="${LNCLI_BIN:-/usr/local/bin/lncli}"
SERVICE_USER="${SERVICE_USER:-lnd}"
SERVICE_GROUP="${SERVICE_GROUP:-lnd}"
DATA_DIR="/var/lib/lnd-testnet4"
CONFIG_FILE="/etc/lnd/lnd-testnet4.conf"
SERVICE_FILE="/etc/systemd/system/lnd-testnet4.service"
BITCOIN_CONFIG="/etc/bitcoin/bitcoin.conf"
BITCOIN_CLI_BIN="${BITCOIN_CLI_BIN:-/opt/bitcoin/bin/bitcoin-cli}"

fail() { echo "ERROR: $*" >&2; exit 1; }

# Check both the root executable bit and access from the existing LND service user.
[[ -f "$LND_BIN" ]] || fail "LND binary not found at '$LND_BIN'. Set LND_BIN to the exact existing binary path."
[[ -x "$LND_BIN" ]] || fail "LND binary exists but is not executable: $LND_BIN. No permissions were changed."
[[ -f "$LNCLI_BIN" ]] || fail "lncli not found at '$LNCLI_BIN'. Set LNCLI_BIN to the exact existing CLI path."
[[ -x "$LNCLI_BIN" ]] || fail "lncli exists but is not executable: $LNCLI_BIN. No permissions were changed."
id "$SERVICE_USER" >/dev/null 2>&1 || fail "Existing service user '$SERVICE_USER' was not found."
getent group "$SERVICE_GROUP" >/dev/null 2>&1 || fail "Existing service group '$SERVICE_GROUP' was not found."
command -v runuser >/dev/null 2>&1 || fail 'runuser is required for safe service-user validation.'
runuser -u "$SERVICE_USER" -- test -x "$LND_BIN" || fail "The existing '$SERVICE_USER' account cannot execute $LND_BIN."
runuser -u "$SERVICE_USER" -- test -x "$LNCLI_BIN" || fail "The existing '$SERVICE_USER' account cannot execute $LNCLI_BIN."
LND_HELP="$(runuser -u "$SERVICE_USER" -- "$LND_BIN" --help 2>&1 || true)"
grep -q 'bitcoin.testnet4' <<< "$LND_HELP" || fail "The existing LND binary does not advertise Testnet4 support. No Mainnet service was changed."
unset LND_HELP

LND_VERSION="$(runuser -u "$SERVICE_USER" -- "$LND_BIN" --version 2>&1 | head -n 1)"
echo "Using existing LND binary: $LND_BIN ($LND_VERSION)"
echo "Using existing lncli binary: $LNCLI_BIN"

systemctl is-active --quiet bitcoind.service || fail 'Existing Testnet4 Bitcoin Core service bitcoind.service is not active.'
[[ -f "$BITCOIN_CONFIG" ]] || fail "Testnet4 Bitcoin Core config not found: $BITCOIN_CONFIG"
grep -Eq '^testnet4[[:space:]]*=[[:space:]]*1[[:space:]]*$' "$BITCOIN_CONFIG" || fail 'bitcoin.conf does not declare testnet4=1.'
grep -Eq '^zmqpubrawblock=tcp://127\.0\.0\.1:48334[[:space:]]*$' "$BITCOIN_CONFIG" || fail 'Testnet4 ZMQ raw block endpoint 48334 is missing.'
grep -Eq '^zmqpubrawtx=tcp://127\.0\.0\.1:48335[[:space:]]*$' "$BITCOIN_CONFIG" || fail 'Testnet4 ZMQ raw transaction endpoint 48335 is missing.'

extract_env() {
  local key="$1"
  awk -v key="$key" '
    index($0, key "=") == 1 {
      value = substr($0, length(key) + 2)
      if (substr(value, 1, 1) == "\"" && substr(value, length(value), 1) == "\"") value = substr(value, 2, length(value)-2)
      else if (substr(value, 1, 1) == "\047" && substr(value, length(value), 1) == "\047") value = substr(value, 2, length(value)-2)
      print value
      exit
    }
  ' "$APP_ENV"
}
RPC_USER="$(extract_env BITCOIN_TESTNET4_RPC_USER)"
RPC_PASS="$(extract_env BITCOIN_TESTNET4_RPC_PASSWORD)"
RPC_URL="$(extract_env BITCOIN_TESTNET4_RPC_URL)"
[[ "$RPC_URL" == 'http://127.0.0.1:48332' ]] || fail 'BITCOIN_TESTNET4_RPC_URL must be http://127.0.0.1:48332.'
[[ "$RPC_USER" == 'afrik_testnet4' ]] || fail 'BITCOIN_TESTNET4_RPC_USER must be afrik_testnet4.'
[[ -n "$RPC_PASS" ]] || fail 'BITCOIN_TESTNET4_RPC_PASSWORD is missing from AFRIK .env.'
[[ "$RPC_PASS" != *$'\n'* && "$RPC_PASS" != *$'\r'* && "$RPC_PASS" != *'#'* ]] || fail 'Testnet4 RPC password contains unsupported config characters. Use the existing hex-generated credential.'
[[ -x "$BITCOIN_CLI_BIN" ]] || fail "Existing Bitcoin Core CLI is not executable: $BITCOIN_CLI_BIN"
command -v python3 >/dev/null 2>&1 || fail 'python3 is required to verify Bitcoin Core chain identity.'

# Authenticate through a mode-0600 temporary client config so the RPC password
# never appears in command-line arguments or process listings.
TMP_RPC_CONFIG="$(mktemp /run/afrik-testnet4-rpc.XXXXXX)"
chmod 600 "$TMP_RPC_CONFIG"
trap 'rm -f "$TMP_RPC_CONFIG"' EXIT
cat > "$TMP_RPC_CONFIG" <<EOF_RPC
rpcuser=$RPC_USER
rpcpassword=$RPC_PASS
EOF_RPC
RPC_INFO="$(timeout 20 "$BITCOIN_CLI_BIN" -datadir=/var/lib/bitcoin -conf="$TMP_RPC_CONFIG" -rpcport=48332 -rpcwait getblockchaininfo)" || fail 'Unable to query the existing Testnet4 Bitcoin Core RPC.'
printf '%s\n' "$RPC_INFO" | python3 -c 'import json,sys; d=json.load(sys.stdin); assert d.get("chain") == "testnet4", "Bitcoin Core RPC is not Testnet4"; assert d.get("initialblockdownload") is False, "Bitcoin Core Testnet4 is not fully synchronized"' || fail 'Bitcoin Core did not report a synchronized Testnet4 chain.'
rm -f "$TMP_RPC_CONFIG"
trap - EXIT

# Preserve the Mainnet service state and PID. This script never calls any action on lnd.service.
MAINNET_WAS_ACTIVE=0
MAINNET_PID_BEFORE="$(systemctl show -p MainPID --value lnd.service 2>/dev/null || echo 0)"
if systemctl is-active --quiet lnd.service; then MAINNET_WAS_ACTIVE=1; fi

STAMP="$(date +%Y%m%d-%H%M%S)"
BACKUP_DIR="/var/backups/afrik-testnet4-lnd-$STAMP"
mkdir -p "$BACKUP_DIR"
chmod 700 "$BACKUP_DIR"
cp -a "$APP_ENV" "$BACKUP_DIR/afrik.env"
[[ ! -f "$CONFIG_FILE" ]] || cp -a "$CONFIG_FILE" "$BACKUP_DIR/lnd-testnet4.conf"
[[ ! -f "$SERVICE_FILE" ]] || cp -a "$SERVICE_FILE" "$BACKUP_DIR/lnd-testnet4.service"

mkdir -p "$DATA_DIR/data" "$DATA_DIR/logs" /etc/lnd
chown -R "$SERVICE_USER:$SERVICE_GROUP" "$DATA_DIR"
chmod 700 "$DATA_DIR" "$DATA_DIR/data" "$DATA_DIR/logs"

TMP_CONFIG="$(mktemp /etc/lnd/lnd-testnet4.conf.XXXXXX)"
trap 'rm -f "$TMP_CONFIG"' EXIT
cat > "$TMP_CONFIG" <<EOF_CONFIG
[Application Options]
datadir=$DATA_DIR/data
logdir=$DATA_DIR/logs
tlscertpath=$DATA_DIR/tls.cert
tlskeypath=$DATA_DIR/tls.key
adminmacaroonpath=$DATA_DIR/data/chain/bitcoin/testnet4/admin.macaroon
readonlymacaroonpath=$DATA_DIR/data/chain/bitcoin/testnet4/readonly.macaroon
invoicemacaroonpath=$DATA_DIR/data/chain/bitcoin/testnet4/invoice.macaroon
listen=0.0.0.0:19735
rpclisten=127.0.0.1:20009
restlisten=127.0.0.1:18080

[Bitcoin]
bitcoin.testnet4=true
bitcoin.node=bitcoind

[Bitcoind]
bitcoind.rpchost=127.0.0.1:48332
bitcoind.rpcuser=$RPC_USER
bitcoind.rpcpass=$RPC_PASS
bitcoind.zmqpubrawblock=tcp://127.0.0.1:48334
bitcoind.zmqpubrawtx=tcp://127.0.0.1:48335
EOF_CONFIG
chmod 640 "$TMP_CONFIG"
chown root:"$SERVICE_GROUP" "$TMP_CONFIG"
mv -f "$TMP_CONFIG" "$CONFIG_FILE"
trap - EXIT

TMP_SERVICE="$(mktemp /etc/systemd/system/lnd-testnet4.service.XXXXXX)"
cat > "$TMP_SERVICE" <<EOF_SERVICE
[Unit]
Description=AFRIK Lightning Network Daemon (Bitcoin Testnet4)
Documentation=https://docs.lightning.engineering/
After=network-online.target bitcoind.service
Wants=network-online.target
Requires=bitcoind.service

[Service]
Type=simple
User=$SERVICE_USER
Group=$SERVICE_GROUP
WorkingDirectory=$DATA_DIR
UMask=0077
ExecStart=$LND_BIN --configfile=$CONFIG_FILE
Restart=on-failure
RestartSec=10
LimitNOFILE=65536

[Install]
WantedBy=multi-user.target
EOF_SERVICE
chmod 644 "$TMP_SERVICE"
mv -f "$TMP_SERVICE" "$SERVICE_FILE"

upsert_env() {
  local key="$1" value="$2" tmp
  tmp="$(mktemp "${APP_ENV}.XXXXXX")"
  awk -v key="$key" -v value="$value" '
    BEGIN { found=0 }
    index($0, key "=") == 1 { print key "=" value; found=1; next }
    { print }
    END { if (!found) print key "=" value }
  ' "$APP_ENV" > "$tmp"
  chown --reference="$APP_ENV" "$tmp"
  chmod --reference="$APP_ENV" "$tmp"
  mv -f "$tmp" "$APP_ENV"
}

# Keep the profile disabled until wallet creation, sync, peer and channel checks pass.
upsert_env LND_TESTNET4_ENABLED false
upsert_env LND_TESTNET4_REST_HOST 127.0.0.1
upsert_env LND_TESTNET4_REST_PORT 18080
upsert_env LND_TESTNET4_REST_TIMEOUT 15
upsert_env LND_TESTNET4_TLS_CERT_PATH "$DATA_DIR/tls.cert"
upsert_env LND_TESTNET4_MACAROON_PATH "$DATA_DIR/data/chain/bitcoin/testnet4/admin.macaroon"

systemctl daemon-reload
systemctl enable --now lnd-testnet4.service
sleep 3
if ! systemctl is-active --quiet lnd-testnet4.service; then
  journalctl -u lnd-testnet4.service -n 80 --no-pager >&2 || true
  fail 'lnd-testnet4.service did not remain active.'
fi

MAINNET_PID_AFTER="$(systemctl show -p MainPID --value lnd.service 2>/dev/null || echo 0)"
MAINNET_ACTIVE_AFTER=0
if systemctl is-active --quiet lnd.service; then MAINNET_ACTIVE_AFTER=1; fi
if [[ "$MAINNET_WAS_ACTIVE" -ne "$MAINNET_ACTIVE_AFTER" || "$MAINNET_PID_BEFORE" != "$MAINNET_PID_AFTER" ]]; then
  echo 'WARNING: Mainnet LND state/PID changed during this operation. This script did not issue any command to lnd.service.' >&2
fi

echo
echo 'Separate Testnet4 LND service installed.'
echo "LND binary: $LND_BIN"
echo "lncli:      $LNCLI_BIN"
echo "Service:    lnd-testnet4.service"
echo "Config:     $CONFIG_FILE"
echo "Data:       $DATA_DIR"
echo 'P2P:        0.0.0.0:19735'
echo 'gRPC:       127.0.0.1:20009'
echo 'REST:       127.0.0.1:18080'
echo 'AFRIK LND_TESTNET4_ENABLED remains false.'
echo "Backup:     $BACKUP_DIR"
echo
echo 'Next: initialize a NEW Testnet4 wallet using the command in README.md.'
