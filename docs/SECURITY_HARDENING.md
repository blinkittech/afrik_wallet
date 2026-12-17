# AFRIK Security Hardening

## Scope and compatibility guarantee

This security package adds independent Python verification and monitoring. It does not replace Laravel security controls and does not change the AFRIK API workflow.

The package does not change:

- API routes, route names, HTTP methods, middleware assignments, request validation, or response contracts.
- Customer authentication, developer API-key authentication, scopes, or administrator permissions.
- Bitcoin Core RPC, LND connectivity, wallet custody, ledger accounting, reservations, settlement, reconciliation, or transaction execution.
- Database schema, migrations, production secrets, or runtime financial settings.

The route contract captured in `security/route_baseline.json` contains 183 registered routes, including 180 API routes. The Python audit compares the live Laravel route table with this baseline and checks the authentication and permission boundaries. Any intentional route change requires a separate API review and an explicit baseline update.

## Current source audit observations

The supplied source has existing controls for hashed customer tokens, hashed developer API secrets, developer scopes, TOTP replay prevention, administrator permissions, API throttling, IP blocks, provider webhook signature verification, and ledger-backed settlement.

Inbound payout callbacks now require an authenticated provider status lookup to agree with the callback before the canonical payout can advance. The callback cannot create or replace the canonical provider reference, and provider lookup failures are retryable without changing payout or ledger state. The public callback route has an explicit source-IP rate limit. Outbound Developer webhook delivery retains encrypted endpoint secrets, HMAC signatures, stable event identifiers, retry deduplication, HTTPS-only destinations, public DNS validation, address pinning, TLS verification, and redirect blocking.

The source audit also identified items that need attention before production release:

| Priority | Finding | Required action |
|---|---|---|
| High | Runtime logs and historical patch/adapter backups are inside the source tree and archive. | Keep runtime logs and backup directories out of source control and release archives. Preserve operational logs according to retention policy, do not delete production evidence as part of a code deployment. |
| Medium | The root `.env.example` was missing. | Use the supplied safe template as a reviewed starting point. Never copy real credentials into it. |
| Medium | The 2FA enrollment confirmation endpoint inherits the general authenticated API throttle. | Apply a stricter reverse-proxy/WAF rate limit to this exact endpoint without changing its payload or workflow, then verify with staging tests. |
| Medium | Invalid Developer API key attempts are rejected before the per-key limiter and are not recorded by the developer request logger. | Apply edge rate limiting and security event collection by source IP for `/api/v1/*`, especially invalid credentials. Do not log bearer secrets. |
| Medium | Secure session cookies depend on environment configuration. | Set `SESSION_SECURE_COOKIE=true` and `SESSION_HTTP_ONLY=true` in HTTPS production deployments. |
| Medium | Logging defaults to a verbose level unless overridden. | Set production `LOG_LEVEL=warning` or `error`, use rotation and retention, and redact sensitive context. |
| Medium | PostgreSQL TLS defaults to `prefer`. | Configure certificate verification (`verify-ca` or `verify-full`) when supported by the database service. |
| Medium | Trusted proxy configuration is not explicit in the source bootstrap. | Configure only the actual reverse-proxy addresses. This is necessary for reliable client IP rate limits and IP-block decisions. Do not trust arbitrary forwarded headers. |
| Info | A Turnstile verification service exists but is not wired into the current API routes/controllers. | If bot protection is required, prefer perimeter challenges that do not change AFRIK API request contracts. |

These are source and configuration observations, not proof of a remotely exploitable vulnerability. Confirm deployment-specific controls against the actual staging and production topology.

## Python security toolkit

The toolkit is in `security/` and uses Python's standard library.

### Source and route audit

```bash
python3 security/afrik_security.py audit --root .
python3 security/afrik_security.py audit --root . --json security/reports/audit.json
```

### External vulnerability scanners

Install and run the official tools in a controlled development or CI environment:

```bash
composer audit --no-interaction
semgrep scan --config p/php .
gitleaks detect --source . --redact
trivy fs --scanners vuln,secret,misconfig --severity HIGH,CRITICAL .
```

Or ask the toolkit to run whichever tools are installed:

```bash
python3 security/afrik_security.py audit --root . --tools
```

### Python toolkit tests

```bash
python3 -m unittest discover -s security/tests -v
```

### Safe API access probe

This sends only unauthenticated GET requests to four protected endpoints. It does not create accounts, submit transactions, change settings, or send credentials.

```bash
python3 security/afrik_security.py probe --base-url https://YOUR-AFRIK-API-HOST
```

Run this against staging first. Production use requires operator approval.

### Read-only VPS audit

Run this on the actual AFRIK VPS over SSH:

```bash
python3 security/host_audit.py --root /path/to/afrik
```

It checks firewall/Fail2ban status, public listeners on sensitive database and node ports, `.env` permissions, and effective SSH settings. It does not apply changes. Do not expose or paste full host configuration outputs containing secrets.

### Redacted application log monitoring

```bash
python3 security/afrik_security.py monitor --log storage/logs/laravel.log --follow
```

The monitor emits alert categories without printing original log lines. It is a supplementary signal, not a replacement for centralized logging, database audit records, host intrusion detection, or incident response.

## Deployment hardening checklist

- [ ] `APP_ENV=production` and `APP_DEBUG=false`.
- [ ] A unique, securely generated `APP_KEY`, not committed to source control.
- [ ] HTTPS enforced, with `APP_URL` using HTTPS.
- [ ] `SESSION_SECURE_COOKIE=true` and `SESSION_HTTP_ONLY=true`.
- [ ] Production log level, rotation, retention, and redaction configured.
- [ ] PostgreSQL TLS certificate verification enabled where supported.
- [ ] Trusted proxy list restricted to the actual proxy addresses.
- [ ] Edge rate limits for authentication, 2FA confirmation, and invalid developer-key attempts.
- [ ] CORS, if required for a separate product frontend, restricted to exact approved origins. Never use a wildcard with credentialed requests.
- [ ] Bitcoin Core RPC and LND REST are private and authenticated, not publicly exposed.
- [ ] Application and database service accounts follow least privilege.
- [ ] Secrets are stored outside the source tree and have restrictive filesystem permissions.
- [ ] Logs, database dumps, private files, and historical patch backups are excluded from release archives.
- [ ] Backups are encrypted, access-controlled, and restore-tested.
- [ ] Host firewall, SSH hardening, intrusion detection, package updates, and monitoring are reviewed on the actual VPS.
- [ ] Staging API security and regression suites pass before deployment.

## Validation limitations for this source review

The supplied audit environment did not have Composer or the PHP PostgreSQL PDO driver installed. Consequently, Composer dependency advisories and the database-backed PHPUnit suite could not be executed here. PHP syntax checks, Laravel route registration, route protection inspection, and the Python toolkit tests were executed. This is not a penetration-test certification.

Do not run fuzzing, destructive tests, migrations, transaction replay tests, Bitcoin broadcasts, Lightning payments, or real payout tests against production.
