#!/usr/bin/env python3
"""Read-only Ubuntu/Linux host security checks for AFRIK deployment nodes."""
from __future__ import annotations
import argparse
import json
import os
import re
import shutil
import stat
import subprocess
from pathlib import Path
from typing import Any

SENSITIVE_PORTS = {"3306": "MySQL", "5432": "PostgreSQL", "6379": "Redis", "27017": "MongoDB", "8332": "Bitcoin Core RPC", "10009": "LND gRPC", "8080": "LND REST"}


def command(args: list[str], timeout: int = 8) -> tuple[int, str]:
    if not shutil.which(args[0]):
        return 127, "not installed"
    try:
        result = subprocess.run(args, capture_output=True, text=True, timeout=timeout)
        return result.returncode, (result.stdout + result.stderr).strip()
    except Exception as exc:
        return 126, type(exc).__name__


def finding(items: list[dict[str, str]], severity: str, code: str, message: str) -> None:
    items.append({"severity": severity, "code": code, "message": message})


def parse_listeners(output: str) -> list[tuple[str, str]]:
    found = []
    for line in output.splitlines():
        match = re.search(r"(?:\*|0\.0\.0\.0|\[::\]|::):([0-9]+)\s", line)
        if match:
            found.append((match.group(1), line.strip()))
    return found


def audit(root: Path) -> dict[str, Any]:
    items: list[dict[str, str]] = []
    checks: dict[str, Any] = {"platform": os.uname().sysname, "python": os.sys.version.split()[0]}
    if Path("/etc/os-release").exists():
        release = Path("/etc/os-release").read_text(errors="replace")
        checks["os_release"] = next((x.split("=", 1)[1].strip('"') for x in release.splitlines() if x.startswith("PRETTY_NAME=")), "unknown")

    code, ufw = command(["ufw", "status", "verbose"])
    checks["ufw"] = ufw.splitlines()[0] if ufw else "unavailable"
    if code == 127 or "Status: inactive" in ufw:
        finding(items, "HIGH", "HOST-001", "UFW is unavailable or inactive. Confirm an equivalent host/cloud firewall is active before exposing the service.")
    elif "Status: active" in ufw:
        finding(items, "INFO", "HOST-002", "UFW reports active.")

    code, fail2ban = command(["fail2ban-client", "ping"])
    checks["fail2ban"] = fail2ban or ("active" if code == 0 else "unavailable")
    if code != 0:
        finding(items, "MEDIUM", "HOST-003", "Fail2ban is not confirmed active. Use a reviewed intrusion-prevention policy or an equivalent control.")

    env_file = root / ".env"

    code, listeners = command(["ss", "-lntup"])
    if code == 0:
        exposed = []
        dynamic_ports = dict(SENSITIVE_PORTS)
        if env_file.exists():
            for line in env_file.read_text(errors="replace").splitlines():
                if "=" not in line or line.lstrip().startswith("#"):
                    continue
                key, value = line.split("=", 1)
                key = key.strip()
                value = value.strip().strip('"').strip("'")
                if key in {"LND_REST_PORT", "LND_GRPC_PORT", "BITCOIN_RPC_PORT", "DB_PORT", "REDIS_PORT"} and value.isdigit():
                    service = {"LND_REST_PORT": "LND REST", "LND_GRPC_PORT": "LND gRPC", "BITCOIN_RPC_PORT": "Bitcoin Core RPC", "DB_PORT": "Database", "REDIS_PORT": "Redis"}[key]
                    dynamic_ports[value] = service
        for port, line in parse_listeners(listeners):
            if port in dynamic_ports:
                exposed.append((port, dynamic_ports[port]))
        checks["sensitive_public_listeners"] = sorted(set(exposed))
        for port, service in sorted(set(exposed)):
            finding(items, "CRITICAL", "HOST-PORT-" + port, f"{service} appears bound to a wildcard/public listener. Restrict it to loopback or a private trusted interface.")
    else:
        finding(items, "MEDIUM", "HOST-004", "Could not inspect listening sockets with ss.")

    env_file = root / ".env"
    if env_file.exists():
        mode = stat.S_IMODE(env_file.stat().st_mode)
        checks["env_file_mode"] = oct(mode)
        if mode & 0o077:
            finding(items, "CRITICAL", "HOST-005", ".env is readable by group or other users. Restrict it to the application owner (normally mode 0600).")
    else:
        finding(items, "INFO", "HOST-006", "No .env file found under the supplied project root.")

    sshd = shutil.which("sshd")
    if sshd:
        code, effective = command([sshd, "-T"], timeout=8)
        if code == 0:
            settings = {}
            for key in ("permitrootlogin", "passwordauthentication", "pubkeyauthentication", "x11forwarding"):
                m = re.search(rf"(?m)^{key}\s+(\S+)", effective)
                settings[key] = m.group(1) if m else "unknown"
            checks["ssh_effective_settings"] = settings
            if settings.get("permitrootlogin") not in {"no", "prohibit-password"}:
                finding(items, "HIGH", "HOST-SSH-001", "SSH root login is not disabled or key-only. Review before changing, to avoid locking out administrators.")
            if settings.get("passwordauthentication") != "no":
                finding(items, "MEDIUM", "HOST-SSH-002", "SSH password authentication is enabled. Prefer key-based access after confirming recovery access.")
        else:
            finding(items, "LOW", "HOST-SSH-003", "Could not read effective SSH daemon configuration.")
    else:
        finding(items, "INFO", "HOST-SSH-004", "sshd is not installed or not in PATH; this may be a container rather than the host.")

    checks["project_root"] = str(root.resolve())
    checks["automatic_changes"] = False
    return {"checks": checks, "findings": items, "summary": {level: sum(1 for x in items if x["severity"] == level) for level in ("CRITICAL", "HIGH", "MEDIUM", "LOW", "INFO")}}


def main() -> int:
    parser = argparse.ArgumentParser(description="Read-only AFRIK host security audit")
    parser.add_argument("--root", default=".")
    parser.add_argument("--json")
    args = parser.parse_args()
    report = audit(Path(args.root))
    print("AFRIK host security audit")
    print(json.dumps(report["checks"], indent=2))
    for item in report["findings"]:
        print(f"[{item['severity']}] {item['code']}: {item['message']}")
    print("Summary:", json.dumps(report["summary"], sort_keys=True))
    if args.json:
        out = Path(args.json)
        out.parent.mkdir(parents=True, exist_ok=True)
        out.write_text(json.dumps(report, indent=2) + "\n")
    return 1 if report["summary"]["CRITICAL"] or report["summary"]["HIGH"] else 0

if __name__ == "__main__":
    raise SystemExit(main())
