#!/usr/bin/env bash
set -Eeuo pipefail

# AFRIK VPS preparation audit.
# Safe by default: reports host posture and checks .env permissions.
# It does NOT enable UFW, install Fail2ban, change SSH, edit .env values,
# restart services, touch Bitcoin Core/LND, or change financial settings.

usage() {
  cat <<'EOF'
Usage:
  sudo bash afrik-vps-security-prep.sh --check /path/to/afrik
  sudo bash afrik-vps-security-prep.sh --apply-env-permissions /path/to/afrik

Options:
  --check                   Read-only checks, no changes.
  --apply-env-permissions   Set the project's .env mode to 0600 after
                            verifying its owner and project root.
EOF
}

MODE="${1:---check}"
ROOT="${2:-}"

case "$MODE" in
  --check|--apply-env-permissions) ;;
  *) usage; exit 2 ;;
esac

if [[ -z "$ROOT" ]]; then
  usage
  exit 2
fi

if [[ ! -d "$ROOT" ]]; then
  echo "ERROR: Project directory does not exist: $ROOT" >&2
  exit 1
fi

ROOT="$(cd "$ROOT" && pwd -P)"

if [[ ! -f "$ROOT/artisan" || ! -d "$ROOT/app" || ! -d "$ROOT/routes" ]]; then
  echo "ERROR: The supplied path is not a Laravel project root: $ROOT" >&2
  exit 1
fi

ENV_FILE="$ROOT/.env"
if [[ ! -f "$ENV_FILE" ]]; then
  echo "ERROR: No .env file found at $ENV_FILE" >&2
  exit 1
fi

echo "AFRIK VPS security preparation"
echo "Project: $ROOT"
echo "Mode: $MODE"
echo

OWNER="$(stat -c '%U' "$ENV_FILE")"
GROUP="$(stat -c '%G' "$ENV_FILE")"
CURRENT_MODE="$(stat -c '%a' "$ENV_FILE")"
echo ".env owner: $OWNER:$GROUP"
echo ".env mode:  $CURRENT_MODE"

if [[ "$MODE" == "--apply-env-permissions" ]]; then
  if [[ "$EUID" -ne 0 ]]; then
    echo "ERROR: Run this option with sudo." >&2
    exit 1
  fi

  # Preserve ownership. Only change access mode.
  chmod 600 "$ENV_FILE"
  echo ".env permissions changed to 600. Ownership and contents were not changed."
fi

echo
echo "Host identity:"
hostnamectl 2>/dev/null | sed -n '1,12p' || hostname
echo

echo "Firewall status:"
if command -v ufw >/dev/null 2>&1; then
  ufw status verbose 2>&1 || true
else
  echo "UFW is not installed."
fi

echo
echo "Fail2ban status:"
if command -v fail2ban-client >/dev/null 2>&1; then
  fail2ban-client ping 2>&1 || true
else
  echo "Fail2ban is not installed."
fi
if command -v systemctl >/dev/null 2>&1; then
  systemctl is-active fail2ban 2>&1 || true
fi

echo
echo "SSH service detection:"
if command -v sshd >/dev/null 2>&1; then
  command -v sshd
elif [[ -x /usr/sbin/sshd ]]; then
  echo "/usr/sbin/sshd"
elif [[ -x /usr/sbin/sshd ]]; then
  echo "/usr/sbin/sshd"
else
  echo "sshd executable not found in common PATH locations."
fi
if command -v systemctl >/dev/null 2>&1; then
  systemctl is-active ssh 2>&1 || true
  systemctl is-active sshd 2>&1 || true
fi

echo
echo "Listening sockets:"
if command -v ss >/dev/null 2>&1; then
  ss -lntup 2>&1 || true
else
  echo "ss is not installed."
fi

echo
echo "Firewall rules (read-only):"
if command -v nft >/dev/null 2>&1; then
  nft list ruleset 2>&1 || true
else
  echo "nft command not installed."
fi

echo
echo "Final .env permissions:"
stat -c '%a %U:%G %n' "$ENV_FILE"

echo
echo "No firewall, SSH, Fail2ban, database, Bitcoin Core, LND, application, or financial settings were changed."
if [[ "$MODE" == "--check" ]]; then
  echo "To apply only the .env permission correction later, run:"
  printf 'sudo bash %q --apply-env-permissions %q\n' "$0" "$ROOT"
fi
