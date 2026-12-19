#!/usr/bin/env python3
"""AFRIK read-only security audit, API access probe and log alert utility.

This tool does not change AFRIK API routes, request/response contracts, wallet
state, ledger records, node configuration, or financial execution settings.
It is deliberately read-only. External scanners are invoked only when asked.
"""
from __future__ import annotations

import argparse
import json
import os
import re
import shutil
import subprocess
import sys
import time
import urllib.error
import urllib.request
from dataclasses import asdict, dataclass
from pathlib import Path
from typing import Any

PUBLIC_AUTH_ROUTES = {
    "api/auth/register",
    "api/auth/login",
    "api/auth/password/forgot",
    "api/auth/password/reset",
    "api/auth/email/verify/{uuid}/{hash}",
    "api/auth/two-factor/challenge",
}
PUBLIC_WEBHOOK_PREFIX = "api/webhooks/"
ADMIN_PERMISSION_EXCEPTIONS = {"api/admin/me/permissions"}
PROBE_PATHS = [
    "/api/auth/me",
    "/api/wallet",
    "/api/admin/system/health",
    "/api/v1/me",
]

@dataclass
class Finding:
    severity: str
    code: str
    message: str
    evidence: str = ""

class Audit:
    def __init__(self, root: Path):
        self.root = root.resolve()
        self.findings: list[Finding] = []
        self.stats: dict[str, Any] = {}

    def add(self, severity: str, code: str, message: str, evidence: str = "") -> None:
        self.findings.append(Finding(severity, code, message, evidence))

    def run(self) -> dict[str, Any]:
        self.check_repository_hygiene()
        self.check_environment_configuration()
        self.check_security_invariants()
        self.check_route_contract()
        self.check_deployment_configuration()
        return {
            "project": "AFRIK",
            "root": str(self.root),
            "stats": self.stats,
            "findings": [asdict(x) for x in self.findings],
            "summary": {
                level: sum(1 for x in self.findings if x.severity == level)
                for level in ("CRITICAL", "HIGH", "MEDIUM", "LOW", "INFO")
            },
        }

    def check_repository_hygiene(self) -> None:
        gitignore = self.root / ".gitignore"
        if not gitignore.exists():
            self.add("HIGH", "REPO-001", "Root .gitignore is missing. Environment files, logs, backups and generated artifacts are not protected by repository ignore rules.")
        else:
            rules = gitignore.read_text(errors="replace")
            for required in (".env", "/storage/logs/*", "/storage/app/*", "/vendor/"):
                if required not in rules:
                    self.add("MEDIUM", "REPO-002", f".gitignore is missing an expected exclusion: {required}")

        if not (self.root / ".env.example").exists():
            self.add("MEDIUM", "REPO-003", "Root .env.example is missing. Deployment configuration cannot be reviewed against a canonical safe template.")

        sensitive_candidates: list[str] = []
        for base in (self.root / "storage/logs", self.root / "storage/app", self.root / "storage/framework"):
            if not base.exists():
                continue
            for p in base.rglob("*"):
                if not p.is_file():
                    continue
                rel = p.relative_to(self.root).as_posix()
                # The installer keeps its own rollback snapshot in private storage.
                # It is excluded from release archives by package_release.py.
                if rel.startswith("storage/app/private/afrik-security-patch-backups/") or rel.startswith("storage/app/private/afrik-security-docs-backups/") or rel.startswith("storage/app/private/afrik-application-security-backups/"):
                    continue
                # Standard Laravel storage/logs/*.log files are expected runtime output.
                # They are ignored by .gitignore and excluded by package_release.py.
                # Keep flagging logs elsewhere, as well as backup/database/key artifacts.
                if rel.startswith("storage/logs/") and p.suffix.lower() == ".log":
                    continue
                if p.suffix.lower() in {".log", ".sql", ".dump", ".bak", ".backup", ".pem", ".key", ".p12", ".pfx", ".sqlite", ".sqlite3", ".db"}:
                    sensitive_candidates.append(rel)
                if "/backup" in rel.lower() or "-backup-" in rel.lower() or "backups/" in rel.lower():
                    sensitive_candidates.append(rel)
        sensitive_candidates = sorted(set(sensitive_candidates))
        self.stats["runtime_artifacts_found"] = len(sensitive_candidates)
        if sensitive_candidates:
            self.add("HIGH", "REPO-004", "Runtime logs, backup material or database/key artifacts are present inside the source tree. Keep these out of source control and release archives.", "; ".join(sensitive_candidates[:20]))

        env_file = self.root / ".env"
        if env_file.exists():
            mode = env_file.stat().st_mode & 0o777
            if mode & 0o077:
                self.add("HIGH", "REPO-005", f".env permissions are {oct(mode)}. Restrict it to the application owner (normally 0600 or stricter).")
            else:
                self.add("INFO", "REPO-006", ".env exists and its filesystem mode is not group/world accessible.")
        else:
            self.add("INFO", "REPO-007", "No .env file exists in this source snapshot, so runtime secrets were not inspected.")

    def parse_env(self) -> dict[str, str]:
        path = self.root / ".env"
        values: dict[str, str] = {}
        if not path.exists():
            return values
        for line in path.read_text(errors="replace").splitlines():
            line = line.strip()
            if not line or line.startswith("#") or "=" not in line:
                continue
            key, value = line.split("=", 1)
            values[key.strip()] = value.strip().strip('"').strip("'")
        return values

    def check_environment_configuration(self) -> None:
        env = self.parse_env()
        if not env:
            return
        if env.get("APP_ENV", "").lower() == "production":
            if env.get("APP_DEBUG", "true").lower() not in {"false", "0", "no", "off"}:
                self.add("CRITICAL", "ENV-001", "APP_DEBUG is enabled in production. Disable debug output immediately.")
            if not env.get("APP_KEY"):
                self.add("CRITICAL", "ENV-002", "APP_KEY is missing in production.")
            if env.get("SESSION_SECURE_COOKIE", "").lower() not in {"true", "1", "yes", "on"}:
                self.add("HIGH", "ENV-003", "SESSION_SECURE_COOKIE is not explicitly enabled for production HTTPS.")
            if env.get("SESSION_HTTP_ONLY", "true").lower() not in {"true", "1", "yes", "on"}:
                self.add("HIGH", "ENV-004", "SESSION_HTTP_ONLY is disabled.")
            if env.get("LOG_LEVEL", "debug").lower() in {"debug", "info"}:
                self.add("MEDIUM", "ENV-005", "Production LOG_LEVEL is verbose. Prefer warning or error and apply retention controls.")
            if env.get("DB_CONNECTION", "pgsql").lower() == "pgsql" and env.get("DB_SSLMODE", "prefer").lower() not in {"verify-full", "verify-ca"}:
                self.add("MEDIUM", "ENV-006", "PostgreSQL TLS verification is not explicitly set to verify-ca or verify-full. Confirm the database network and certificate requirements.")
            if not env.get("APP_URL", "").lower().startswith("https://"):
                self.add("HIGH", "ENV-007", "Production APP_URL is not HTTPS.")
        self.stats["environment_file_present"] = True

    def check_security_invariants(self) -> None:
        checks = {
            "customer token hash": ("app/Providers/AppServiceProvider.php", "hash('sha256', $plainToken)"),
            "developer key hash comparison": ("app/Http/Middleware/EnsureDeveloperApiKey.php", "hash_equals"),
            "developer scope enforcement": ("app/Http/Middleware/EnsureDeveloperApiScope.php", "allowsScope"),
            "TOTP replay protection": ("app/Http/Controllers/Api/UserAuthController.php", "two_factor_last_used_at_step"),
            "provider webhook signature verification": ("app/Middleware/Payments/Payouts/PayoutWebhookOrchestrator.php", "verifyWebhook"),
            "canonical payout settlement": ("app/Middleware/Payments/Payouts/PayoutWebhookOrchestrator.php", "settlement->settle"),
            "ledger transaction locking": ("app/Services/Ledger/LedgerJournalPoster.php", "lockForUpdate"),
        }
        for label, (relative, needle) in checks.items():
            path = self.root / relative
            if not path.exists() or needle not in path.read_text(errors="replace"):
                self.add("HIGH", "CORE-" + re.sub(r"[^A-Z0-9]+", "-", label.upper()).strip("-"), f"Expected source-level control could not be verified: {label}.", relative)
        auth = self.root / "app/Http/Controllers/Api/UserAuthController.php"
        auth_routes = self.root / "routes/api.php"
        if auth.exists() and auth_routes.exists():
            auth_source = auth.read_text(errors="replace")
            route_source = auth_routes.read_text(errors="replace")
            confirm_route = next((line for line in route_source.splitlines() if "two-factor/confirm" in line), "")
            if (
                "function confirmTwoFactor" in auth_source
                and "two_factor_last_used_at_step" in auth_source
                and "throttle:5,1" not in confirm_route
            ):
                self.add("MEDIUM", "AUTH-001", "2FA enrollment confirmation does not have a dedicated route-level attempt limit.", "Add a route-specific throttle without changing the request or response contract.")
        developer_middleware = self.root / "app/Http/Middleware/EnsureDeveloperApiKey.php"
        if developer_middleware.exists():
            developer_source = developer_middleware.read_text(errors="replace")
            rate_check = developer_source.find("RateLimiter::tooManyAttempts($invalidKeyRate")
            key_lookup = developer_source.find("DeveloperApiKey::query()")
            ip_bucket = "invalidKeyRateKey(Request $request)" in developer_source and "hash('sha256', (string) $request->ip())" in developer_source
            invalid_hit = "RateLimiter::hit($rateKey, self::INVALID_KEY_DECAY_SECONDS)" in developer_source
            if not (ip_bucket and invalid_hit and rate_check >= 0 and key_lookup > rate_check):
                self.add("MEDIUM", "AUTH-003", "Invalid Developer API keys are not rate-limited by source IP before key-table lookup, or the limiter implementation could not be verified.", "Apply a bounded IP-keyed limiter to invalid credentials. Never log or persist bearer values.")
        turnstile = self.root / "app/Services/Security/TurnstileService.php"
        if turnstile.exists():
            references = []
            for base in (self.root / "app", self.root / "routes"):
                for p in base.rglob("*.php"):
                    if p == turnstile:
                        continue
                    if "TurnstileService" in p.read_text(errors="replace"):
                        references.append(p.relative_to(self.root).as_posix())
            if not references:
                self.add("INFO", "AUTH-002", "Turnstile verification service exists but is not wired into current routes/controllers. This is not an API defect by itself; perimeter bot protection can be added without changing API payload contracts.")

    def check_route_contract(self) -> None:
        artisan = self.root / "artisan"
        if not artisan.exists():
            self.add("HIGH", "ROUTE-001", "Laravel artisan entrypoint is missing; route contract cannot be inspected.")
            return
        try:
            result = subprocess.run(
                ["php", "artisan", "route:list", "--json"], cwd=self.root,
                capture_output=True, text=True, timeout=90,
                env={**os.environ, "APP_ENV": "local", "APP_DEBUG": "false"},
            )
            if result.returncode != 0:
                self.add("HIGH", "ROUTE-002", "Laravel route:list failed; route protection could not be verified.", result.stderr[-1200:])
                return
            routes = json.loads(result.stdout)
        except (OSError, subprocess.TimeoutExpired, json.JSONDecodeError) as exc:
            self.add("HIGH", "ROUTE-003", "Unable to execute or parse Laravel route:list.", str(exc))
            return
        self.stats["registered_routes"] = len(routes)
        api_routes = [r for r in routes if str(r.get("uri", "")).startswith("api/")]
        self.stats["api_routes"] = len(api_routes)
        baseline_path = self.root / "security/route_baseline.json"
        if baseline_path.exists():
            baseline = json.loads(baseline_path.read_text())
            expected = baseline.get("routes", [])
            def normalize(items: list[dict[str, Any]]) -> list[dict[str, Any]]:
                return sorted(({
                    "domain": x.get("domain"), "method": x.get("method"), "uri": x.get("uri"),
                    "name": x.get("name"), "action": x.get("action"), "middleware": x.get("middleware", []),
                } for x in items), key=lambda x:(x["uri"] or "",x["method"] or "",x["action"] or ""))
            if normalize(routes) != normalize(expected):
                self.add("HIGH", "ROUTE-004", "Registered route contract differs from the captured source baseline. Review the diff before accepting any security patch or API change.", f"baseline={len(expected)}, current={len(routes)}")
            else:
                self.add("INFO", "ROUTE-005", "Registered routes match the captured source baseline, including the reviewed middleware declarations.", f"{len(routes)} routes")
        else:
            self.add("MEDIUM", "ROUTE-006", "Route baseline file is missing; route contract drift cannot be detected.")

        for route in api_routes:
            uri = str(route.get("uri", ""))
            method = str(route.get("method", ""))
            action = str(route.get("action", ""))
            middleware = " ".join(route.get("middleware", []))
            if uri.startswith("api/v1/"):
                if "EnsureDeveloperApiKey" not in middleware:
                    self.add("CRITICAL", "ROUTE-DEV-001", "Developer API route is missing developer-key authentication.", f"{method} {uri}")
                if uri != "api/v1/me" and "EnsureDeveloperApiScope" not in middleware:
                    self.add("HIGH", "ROUTE-DEV-002", "Developer API route is missing explicit scope middleware.", f"{method} {uri}")
            elif uri.startswith("api/admin/"):
                if "AuthenticateUserApiToken" not in middleware or "EnsureAdminUser" not in middleware:
                    self.add("CRITICAL", "ROUTE-ADMIN-001", "Administrator route is missing customer-token or administrator authentication middleware.", f"{method} {uri}")
                if uri not in ADMIN_PERMISSION_EXCEPTIONS and "admin.permission:" not in middleware:
                    self.add("HIGH", "ROUTE-ADMIN-002", "Administrator route is missing an explicit permission middleware.", f"{method} {uri}")
            elif uri.startswith(PUBLIC_WEBHOOK_PREFIX):
                if "FiatPayoutWebhookController" not in action:
                    self.add("CRITICAL", "ROUTE-WEBHOOK-001", "Public webhook route does not use the provider-neutral webhook controller.", f"{method} {uri}")
            elif uri.startswith("api/auth/") and uri in PUBLIC_AUTH_ROUTES:
                pass
            else:
                if "AuthenticateUserApiToken" not in middleware:
                    self.add("CRITICAL", "ROUTE-CUSTOMER-001", "Customer API route is not protected by customer bearer-token authentication.", f"{method} {uri}")

    def check_deployment_configuration(self) -> None:
        session = self.root / "config/session.php"
        if session.exists():
            src = session.read_text(errors="replace")
            if "'http_only' => env('SESSION_HTTP_ONLY', true)" not in src:
                self.add("MEDIUM", "DEPLOY-001", "Session HttpOnly default could not be confirmed.")
            if "'secure' => env('SESSION_SECURE_COOKIE')" in src:
                self.add("MEDIUM", "DEPLOY-002", "Secure session cookies depend on deployment configuration. Set SESSION_SECURE_COOKIE=true behind HTTPS.")
        logging = self.root / "config/logging.php"
        if logging.exists() and "env('LOG_LEVEL', 'debug')" in logging.read_text(errors="replace"):
            self.add("MEDIUM", "DEPLOY-003", "Logging defaults to debug unless overridden. Set production LOG_LEVEL=warning or error and use daily rotation/retention.")
        database = self.root / "config/database.php"
        if database.exists() and "'sslmode' => env('DB_SSLMODE', 'prefer')" in database.read_text(errors="replace"):
            self.add("MEDIUM", "DEPLOY-004", "PostgreSQL sslmode defaults to prefer. Production deployments should explicitly configure certificate verification when supported by the database service.")
        bootstrap = self.root / "bootstrap/app.php"
        if bootstrap.exists() and "SecurityHeaders" not in bootstrap.read_text(errors="replace"):
            self.add("LOW", "DEPLOY-007", "No application security-header middleware was found in the bootstrap. Confirm equivalent headers are applied by the reverse proxy/web server for API responses.")
        if bootstrap.exists() and "trustProxies" not in bootstrap.read_text(errors="replace"):
            self.add("MEDIUM", "DEPLOY-005", "Trusted proxy configuration is not explicit in bootstrap/app.php. Verify request IP handling behind the actual reverse proxy before relying on IP-based blocks or rate limits.")
        self.add("INFO", "DEPLOY-006", "The audit does not modify Bitcoin Core RPC, LND, database, firewall, reverse-proxy or production execution settings.")

def run_external_tools(root: Path) -> int:
    commands = [
        ("composer audit", ["composer", "audit", "--no-interaction"]),
        ("Semgrep PHP rules", ["semgrep", "scan", "--config", "p/php", "--error", str(root)]),
        ("Gitleaks", ["gitleaks", "detect", "--source", str(root), "--no-git", "--redact", "--exit-code", "1"]),
        ("Trivy filesystem", ["trivy", "fs", "--scanners", "vuln,secret,misconfig", "--severity", "HIGH,CRITICAL", str(root)]),
    ]
    failed = 0
    for label, command in commands:
        if not shutil.which(command[0]):
            print(f"[SKIP] {label}: executable not installed")
            continue
        print(f"[RUN ] {label}")
        result = subprocess.run(command, cwd=root)
        if result.returncode != 0:
            failed += 1
            print(f"[FAIL] {label}: exit {result.returncode}")
        else:
            print(f"[PASS] {label}")
    return 1 if failed else 0

def probe_api(base_url: str, timeout: int = 8) -> int:
    base = base_url.rstrip("/")
    failed = 0
    for path in PROBE_PATHS:
        request = urllib.request.Request(base + path, method="GET", headers={"Accept": "application/json", "User-Agent": "AFRIK-Security-Probe/1.0"})
        try:
            with urllib.request.urlopen(request, timeout=timeout) as response:
                status = response.status
        except urllib.error.HTTPError as exc:
            status = exc.code
        except Exception as exc:
            print(f"[ERROR] {path}: {type(exc).__name__}: {exc}")
            failed += 1
            continue
        if status in (401, 403):
            print(f"[PASS] unauthenticated request denied: GET {path} -> {status}")
        else:
            print(f"[FAIL] expected 401/403: GET {path} -> {status}")
            failed += 1
    return 1 if failed else 0

LOG_PATTERNS = [
    ("CRITICAL", re.compile(r"(?i)private key|macaroon leaked|unauthorized bitcoin broadcast|credential compromise"), "Potential custody credential or unauthorized execution event"),
    ("HIGH", re.compile(r"(?i)webhook rejected because provider authentication failed|invalid webhook signature"), "Provider webhook authentication failure"),
    ("HIGH", re.compile(r"(?i)developer api key.*invalid|invalid_api_key|insufficient_scope"), "Developer API authentication or scope failure"),
    ("MEDIUM", re.compile(r"(?i)SQLSTATE|uncaught exception|production.ERROR|local.ERROR"), "Application error requiring review"),
]

def monitor_log(path: Path, follow: bool, from_start: bool) -> int:
    if not path.exists():
        print(f"Log file does not exist: {path}", file=sys.stderr)
        return 2
    with path.open("r", errors="replace") as handle:
        if not from_start:
            handle.seek(0, os.SEEK_END)
        try:
            while True:
                line = handle.readline()
                if not line:
                    if not follow:
                        break
                    time.sleep(1)
                    continue
                for severity, pattern, description in LOG_PATTERNS:
                    if pattern.search(line):
                        # Never print the raw log line. It may contain personal data or secrets.
                        print(json.dumps({"severity": severity, "description": description, "log": str(path), "detected_at": time.strftime("%Y-%m-%dT%H:%M:%S%z")}), flush=True)
                        break
        except KeyboardInterrupt:
            return 0
    return 0

def main() -> int:
    parser = argparse.ArgumentParser(description="AFRIK read-only security audit and monitoring toolkit")
    sub = parser.add_subparsers(dest="command", required=True)
    audit_parser = sub.add_parser("audit", help="Run source, route and deployment configuration checks")
    audit_parser.add_argument("--root", default=".")
    audit_parser.add_argument("--json", dest="json_path")
    audit_parser.add_argument("--tools", action="store_true", help="Also run installed Composer/Semgrep/Gitleaks/Trivy tools")
    audit_parser.add_argument("--fail-on", choices=["CRITICAL", "HIGH", "MEDIUM", "LOW", "never"], default="HIGH")
    probe_parser = sub.add_parser("probe", help="Read-only unauthenticated API access checks")
    probe_parser.add_argument("--base-url", required=True)
    probe_parser.add_argument("--timeout", type=int, default=8)
    monitor_parser = sub.add_parser("monitor", help="Watch Laravel logs and emit redacted security alerts")
    monitor_parser.add_argument("--log", default="storage/logs/laravel.log")
    monitor_parser.add_argument("--follow", action="store_true")
    monitor_parser.add_argument("--from-start", action="store_true")
    args = parser.parse_args()

    if args.command == "audit":
        root = Path(args.root).resolve()
        report = Audit(root).run()
        print(f"AFRIK security audit: {root}")
        print(f"Registered routes: {report['stats'].get('registered_routes', 'not available')}, API routes: {report['stats'].get('api_routes', 'not available')}")
        for finding in report["findings"]:
            suffix = f" | {finding['evidence']}" if finding["evidence"] else ""
            print(f"[{finding['severity']}] {finding['code']}: {finding['message']}{suffix}")
        print("Summary:", json.dumps(report["summary"], sort_keys=True))
        if args.json_path:
            out = Path(args.json_path)
            out.parent.mkdir(parents=True, exist_ok=True)
            out.write_text(json.dumps(report, indent=2) + "\n")
            print(f"Report written to {out}")
        tool_status = run_external_tools(root) if args.tools else 0
        rank = {"CRITICAL": 4, "HIGH": 3, "MEDIUM": 2, "LOW": 1, "INFO": 0, "never": 99}
        threshold = rank[args.fail_on]
        policy_failed = any(rank[f["severity"]] >= threshold for f in report["findings"])
        return 1 if policy_failed or tool_status else 0
    if args.command == "probe":
        return probe_api(args.base_url, args.timeout)
    if args.command == "monitor":
        return monitor_log(Path(args.log), args.follow, args.from_start)
    return 2

if __name__ == "__main__":
    raise SystemExit(main())
