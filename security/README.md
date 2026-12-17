# AFRIK Security Toolkit

This is an independent, read-only Python security verification and monitoring toolkit for the AFRIK backend. The source audit report is available at `docs/AFRIK_SECURITY_AUDIT_2026-12-17.md`.

## Safety boundary

The toolkit does not modify AFRIK routes, API request/response contracts, authentication flows, wallet state, ledger records, Bitcoin Core RPC configuration, LND credentials, payout settings, or financial execution switches. It does not connect to the database and does not sign or broadcast transactions.

Python is used for independent verification, release gating, safe API access probes, log alerting, and orchestration of established security scanners. Runtime authorization and financial controls remain enforced by AFRIK itself and the host/network security layers.

## Requirements

- Python 3.10 or newer.
- PHP and the project's installed Composer dependencies for route-contract inspection.
- Optional external tools: Composer, Semgrep, Gitleaks, Trivy.
- No third-party Python packages are required.

## Commands

From the AFRIK repository root:

```bash
python3 security/afrik_security.py audit --root .
python3 security/afrik_security.py audit --root . --json security/reports/audit.json
python3 security/afrik_security.py audit --root . --tools
python3 -m unittest discover -s security/tests -v
python3 security/package_release.py --root . --output /tmp/afrik-clean-release.zip
```

The audit checks repository hygiene, deployment configuration, security invariants, route protection and route-contract drift. The route baseline is captured from the supplied AFRIK source archive. An intentional route change must be reviewed separately and must never be accepted merely to make the security audit pass.

## Safe API access probe

The probe sends only unauthenticated GET requests to protected endpoints. It does not submit forms, create accounts, change settings, trigger transactions, or send credentials.

```bash
python3 security/afrik_security.py probe --base-url https://YOUR-AFRIK-API-HOST
```

Run against staging first. Production use is limited to these read-only access-denial checks and should be approved by the operator.

## Read-only VPS audit

Run this directly on the AFRIK VPS after connecting through SSH:

```bash
python3 security/host_audit.py --root /path/to/afrik
```

It checks firewall and Fail2ban availability, wildcard listeners on sensitive database/node ports, `.env` permissions, and effective SSH settings. It never changes firewall rules, SSH configuration, services, node settings or application files. Review findings before making host changes, and keep a tested SSH recovery path.

## Redacted log monitor

```bash
python3 security/afrik_security.py monitor --log storage/logs/laravel.log --follow
```

The monitor emits structured alerts without printing the original log line, because log entries can contain personal data or sensitive operational context. It does not block IP addresses or alter financial operations.

## External scanners

```bash
composer audit --no-interaction
semgrep scan --config p/php .
gitleaks detect --source . --redact
trivy fs --scanners vuln,secret,misconfig --severity HIGH,CRITICAL .
```

The `--tools` option runs whichever of these executables are installed and reports missing tools as skipped. Install and update scanners through their official distribution channels, then retain their reports as release evidence.

## Deployment requirements to verify

- `APP_ENV=production`, `APP_DEBUG=false`, a valid private `APP_KEY`.
- HTTPS enforced at the reverse proxy and `APP_URL=https://...`.
- `SESSION_SECURE_COOKIE=true`, `SESSION_HTTP_ONLY=true`.
- Production log level and retention configured to avoid unnecessary sensitive data retention.
- PostgreSQL TLS verification configured according to the database provider.
- Trusted proxies configured only for the actual reverse-proxy addresses.
- Bitcoin Core RPC and LND REST are private and authenticated, never exposed publicly.
- Secrets are stored outside the source tree with restrictive permissions.
- Runtime logs and backup directories are excluded from source control and release archives.
- Backups are encrypted, access-controlled, and restore-tested.

## Important limitations

A clean static audit is not a penetration test and does not prove production security. Dependency advisories require a live Composer/OSV/Trivy scan. API authorization must be verified with dedicated test identities and a staging database. Infrastructure controls must be verified on the actual host. Do not run destructive tests, fuzz financial POST endpoints, or simulate broadcasts/payments against production.
