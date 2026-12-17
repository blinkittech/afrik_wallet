# Security Policy

## 1. Security Commitment

AFRIK Wallet Core is custodial financial infrastructure designed to manage Bitcoin wallets, customer balances, deposits, withdrawals, Lightning transactions, payment requests, and supported fiat payout operations.

Because the platform operates within a custodial environment, security is fundamental to its architecture and operational procedures.

The project follows a security-first approach built around:

- Protection of customer funds and financial data.
- Strict authentication and authorization.
- Controlled access to wallet and payment operations.
- Ledger integrity and financial transaction consistency.
- Cryptographic protection of credentials and sensitive information.
- Transaction authorization and execution controls.
- Independent verification of external payment outcomes.
- Comprehensive auditability and operational accountability.

Security controls must not be weakened to simplify integrations, bypass operational restrictions, or accelerate transaction processing.

## 2. Supported Security Architecture

Deployments must maintain appropriate separation between the application, financial infrastructure, and external service providers.

### Application security

Production deployments should:

- Serve all application traffic over HTTPS.
- Enforce authenticated access to protected endpoints.
- Apply API-key authentication and permission-based scope enforcement.
- Restrict privileged operations to authorized users and approved workflows.
- Validate all incoming requests and reject unauthorized or malformed operations.
- Apply rate limiting and appropriate abuse protection.
- Maintain secure session, authentication, and authorization controls.
- Keep application dependencies and runtime components updated.

### Infrastructure security

Production infrastructure should:

- Restrict Bitcoin Core and Lightning Network Daemon connectivity to private, trusted network paths.
- Prevent public exposure of Bitcoin RPC and Lightning administrative interfaces.
- Restrict database connectivity to authorized application and administrative services.
- Apply least-privilege access to servers, processes, service accounts, and deployment credentials.
- Protect application configuration and secrets from unauthorized access.
- Maintain appropriate system monitoring, backups, and recovery procedures.

Bitcoin Core, Lightning infrastructure, database services, and external payment providers must be treated as sensitive financial infrastructure.

## 3. Custodial Wallet and Fund Protection

Customer funds must be managed through the application's established wallet, ledger, authorization, and transaction-processing controls.

The following safeguards are mandatory:

- Customer balances must be derived from authoritative ledger records.
- Financial transactions must preserve double-entry accounting principles.
- Ledger entries must not be silently modified or deleted to correct financial discrepancies.
- Wallet operations must be associated with the appropriate customer and network.
- Deposit addresses must be verified against the configured Bitcoin wallet before being accepted.
- Network mismatches must prevent wallet and transaction operations.
- Available balances must account for existing reservations and pending financial obligations.
- Withdrawal and payout operations must enforce the required authorization and balance controls.
- Transaction execution must not bypass established validation and approval procedures.

Any financial adjustment, correction, reversal, or reconciliation must be traceable and supported by an auditable record.

## 4. Transaction Authorization and Execution

Financial operations must follow their designated authorization and execution workflows.

Depending on the operation, these controls include:

- Authentication of the requesting account or API credential.
- Verification of the required API permissions.
- Account and operational eligibility checks.
- Balance and reservation validation.
- Two-factor authorization where required.
- Transaction-specific authorization.
- Provider response verification.
- Idempotency enforcement.
- Final transaction state validation.

API authentication alone must not be treated as sufficient authorization to execute every financial operation.

Privileged operations must not be made available merely because an authenticated API key exists.

### Withdrawal and payout safeguards

Bitcoin withdrawals, Lightning payments, and fiat payout operations must respect their respective execution controls.

In particular:

- Payout initiation and payout execution must remain separate where the workflow requires it.
- Funds must be reserved and released according to the transaction lifecycle.
- Duplicate execution must be prevented through idempotency controls.
- Failed or rejected operations must follow the appropriate reservation release or reversal procedure.
- Operations with uncertain external outcomes must not be automatically treated as successful or failed.

## 5. Ledger Integrity and Reconciliation

The ledger is a critical financial record and must remain consistent with the application's transaction state.

The following principles apply:

1. Posted financial entries must be immutable through ordinary application workflows.
2. Financial transactions must be atomic where multiple ledger records are required.
3. Reservation, settlement, release, and reversal operations must be traceable.
4. Duplicate financial processing must be prevented.
5. Ledger balances must be reconciled against relevant wallet and provider records.
6. Discrepancies must be investigated before corrective financial actions are performed.

### Uncertain external outcomes

An external provider may accept a request without returning a definitive response to the application.

Examples include:

- Bitcoin transaction broadcast timeouts.
- Lightning payment response interruptions.
- External payout-provider timeouts.
- Webhook delivery failures.
- Delayed or conflicting provider status updates.

In these situations, the transaction must remain in an appropriate pending, processing, or reconciliation-required state until its outcome can be authoritatively established.

The application must not assume that a timeout means a transaction failed.

Likewise, it must not assume that an accepted request means a transaction has settled.

Automatic retries must respect idempotency and the provider's transaction semantics.

## 6. Bitcoin and Lightning Network Security

Bitcoin Core and Lightning Network Daemon credentials grant access to sensitive financial operations and must be protected accordingly.

### Bitcoin Core

- RPC authentication must be enabled.
- RPC access must be restricted to trusted application infrastructure.
- Wallet-scoped operations must use the intended wallet context.
- Network verification must be performed before network-sensitive operations.
- Deposit address generation must verify address ownership.
- Private wallet credentials and RPC authentication details must never be exposed through application responses or logs.

### Lightning Network

- LND macaroons must be protected and granted only the permissions required by their intended operations.
- LND TLS credentials and private keys must remain confidential.
- Lightning operations must verify the configured network compatibility.
- Invoice creation, payment authorization, and payment execution must follow their designated workflows.
- Payment status must be established through authoritative Lightning payment records.
- Replayed, duplicated, or unauthorized payment operations must be rejected.

Bitcoin and Lightning network mismatches must fail safely.

## 7. API Keys, Authentication, and Access Control

Developer API credentials are sensitive authentication material.

The application must enforce:

- Secure API-key generation.
- Secure storage of API-key hashes rather than plaintext secrets.
- Scope-based permission enforcement.
- API-key expiration and revocation.
- Account status and eligibility verification.
- Network restrictions.
- Rate limiting and request monitoring.
- Secure handling of authentication failures.

API secrets must only be disclosed through the intended credential-generation process.

Lost or compromised credentials must be revoked and replaced.

Administrative access must be restricted to authorized personnel and must not be granted through ordinary developer permissions.

## 8. Two-Factor Authentication

Two-factor authentication is an important safeguard for sensitive account and financial operations.

Where required:

- TOTP verification must be enforced.
- Recovery codes must be securely hashed and consumed according to their intended single-use behaviour.
- Replayed authentication challenges must be rejected.
- Repeated invalid attempts must be subject to security controls.
- Two-factor status must be checked before allowing protected operations.
- Sensitive security changes must be recorded in the audit trail.

Two-factor authentication must not be bypassed through alternative application routes or API integrations.

## 9. External Payment Providers and Webhooks

External payment providers must be treated as independent systems whose responses require validation.

The application must:

- Authenticate incoming provider webhook signature tokens and reject invalid notifications.
- Treat callback fields separately from the signature token. Do not rely on the token alone as proof that every callback field is authentic.
- Resolve callbacks only against an already-recorded canonical provider reference. A callback must not attach an unconfirmed provider reference to a payout.
- Independently query the provider transaction-status endpoint before accepting a payout status transition.
- Require the provider lookup to agree on provider transaction reference, status, currency, operator where supplied, and the authorized recipient amount for final success or failure states.
- If provider status cannot be independently verified, defer processing and return a retryable failure. Do not settle, refund, release reservations, or change payout state.
- Prevent duplicate financial processing through canonical payout state checks and idempotent ledger settlement.
- Maintain traceability between internal transactions and provider references.
- Rate-limit the public provider callback endpoint and handle delayed, duplicated, missing, and out-of-order notifications safely.

The current CamPay callback signature is a signed JWT token supplied separately from the callback fields. AFRIK therefore verifies the signature and then checks the transaction through CamPay's authenticated status API before allowing a financial state transition. A provider notification must not independently authorize an arbitrary customer balance adjustment.

Developer webhook deliveries are signed with HMAC-SHA256 over the timestamp and exact serialized request body. The event ID remains stable across retries so receivers can deduplicate at-least-once delivery. Delivery destinations must use HTTPS and pass public-address validation with the resolved address pinned for the outbound request.

## 10. Audit Logging and Monitoring

Financial and security-sensitive activities must be auditable.

Important events include:

- Authentication and authorization failures.
- API-key creation, revocation, and usage.
- Wallet creation and address generation.
- Deposit detection and confirmation updates.
- Ledger postings and reversals.
- Payment requests and payout operations.
- Transaction authorization and execution.
- Two-factor authentication changes.
- Password and account security changes.
- Provider communication and reconciliation events.
- Administrative actions and security configuration changes.

Audit records must provide sufficient information to investigate activity without exposing secrets or unnecessarily sensitive customer information.

Production monitoring should identify suspicious access patterns, repeated failures, unexpected transaction states, and financial inconsistencies.

## 11. Secrets and Sensitive Information

The following information must never be committed to source control, exposed in public repositories, or included in unredacted application logs:

- `.env` files and production environment values.
- Bitcoin Core RPC usernames and passwords.
- LND macaroons.
- LND TLS certificates and private keys.
- Bitcoin private keys, seed phrases, and wallet recovery material.
- API secret keys and authentication tokens.
- Payment provider credentials and access tokens.
- Webhook signing secrets.
- Database credentials.
- Customer personal information and confidential financial records.

Secrets should be stored using an appropriate secrets manager or protected environment configuration.

Production secrets must be accessible only to the services and personnel that require them.

If a secret is exposed, it must be treated as compromised and rotated or revoked as appropriate.

## 12. Deployment Defaults and Operational Restrictions

The sample environment is designed to prevent accidental activation of financial execution capabilities.

The following operations are disabled by default:

- Bitcoin payout execution.
- Bitcoin transaction broadcasting.
- Lightning operations.
- Middleware-backed external payout execution.

Production operators must explicitly configure and authorize each supported capability before activation.

Enabling an integration must not automatically authorize live financial operations.

Where live access requires compliance review or administrative approval, the application must enforce that approval before issuing or accepting live credentials and executing live operations.

Test and sandbox access must remain separate from approved live access.

## 13. Backup, Recovery, and Business Continuity

Custodial deployments must maintain appropriate recovery procedures for critical application and financial records.

These procedures should cover:

- Database backups and restoration.
- Ledger integrity verification.
- Recovery of application configuration.
- Secure backup of required wallet and infrastructure recovery material.
- Restoration of application services.
- Recovery from interrupted financial operations.
- Post-recovery transaction reconciliation.

Backup material must receive protection equivalent to the original sensitive data.

Restoration procedures must not result in duplicate financial execution or inconsistent customer balances.

## 14. Security Incident Response

Any suspected compromise involving customer funds, wallet credentials, authentication material, financial records, or payment infrastructure must be treated as a security incident.

The response should include:

1. Identifying and assessing the affected systems and credentials.
2. Restricting compromised access where necessary.
3. Revoking or rotating affected credentials.
4. Preserving relevant audit and application records.
5. Assessing possible exposure or unauthorized financial activity.
6. Reconciling affected transactions and ledger records.
7. Restoring secure operations only after appropriate verification.
8. Documenting the incident, impact, and corrective actions.

Where customer funds or personal information may be affected, appropriate internal escalation and applicable notification obligations must be followed.

## 15. Vulnerability Reporting

Security vulnerabilities must be reported privately to the project maintainers.

Do not disclose exploitable vulnerabilities through public GitHub issues, public discussions, or other public channels before the maintainers have had an opportunity to investigate.

A vulnerability report should include:

- A clear description of the vulnerability.
- The affected component or application area.
- A minimal reproduction where possible.
- The potential security or financial impact.
- Any relevant logs or evidence, with sensitive information removed.

Never include production credentials, API secrets, macaroons, private keys, seed phrases, customer information, or other confidential material in a vulnerability report.

The maintainers should assess reported vulnerabilities, determine their impact, and coordinate appropriate remediation and disclosure.

## 16. Security Principles

All contributors, maintainers, integrators, and deployment operators are expected to respect the following principles:

- Customer funds take priority over convenience.
- Authorization must precede financial execution.
- Ledger integrity must be preserved.
- External outcomes must be independently verified.
- Unknown transaction outcomes must be reconciled, not guessed.
- Sensitive credentials must remain confidential.
- Privileged access must follow least-privilege principles.
- Financial and security-sensitive activities must be auditable.
- Test environments must remain separated from live financial operations.
- Security controls must not be bypassed to force successful transactions.

**AFRIK Wallet Core is custodial financial infrastructure. Every component that can affect customer funds, financial records, wallet access, or transaction execution must operate within these security principles.**


## 17. Security Verification Toolkit and Deployment Hardening

AFRIK includes an independent Python security toolkit under `security/`. It is an
additional verification and monitoring layer. It does not replace the application's
authentication, authorization, ledger, wallet, or transaction-execution controls.

### 17.1 Toolkit capabilities

The toolkit provides:

- Source and deployment configuration checks.
- Verification of the registered route count and route middleware against the
  reviewed baseline in `security/route_baseline.json`.
- Read-only host inspection for firewall status, Fail2ban visibility, sensitive
  wildcard listeners, `.env` file permissions, and SSH configuration visibility.
- A safe API probe that sends unauthenticated GET requests to protected endpoints.
- Redacted application-log monitoring.
- Release packaging checks for secrets, logs, private storage, and backup material.
- Python unit tests for the toolkit's own security policies and parsers.

The application also applies a dedicated five-attempts-per-minute throttle to the
2FA enrollment confirmation endpoint. Invalid Developer API credentials are
rate-limited to 60 attempts per minute per Laravel-resolved client IP before the
key-table lookup. The existing 60-requests-per-minute valid-key limit remains
separate and unchanged. Bearer credentials are not written to logs or limiter keys.

When AFRIK is behind a reverse proxy, configure Laravel to trust only the actual
proxy addresses before relying on `Request::ip()` as the originating client IP.
Without that deployment-specific configuration, Laravel may see the proxy address
as the client address. Never trust arbitrary forwarded-IP headers.

Run from the repository root:

```bash
python3 -m unittest discover -s security/tests -v
python3 security/afrik_security.py audit --root .
python3 security/afrik_security.py audit --root . --json security/reports/audit.json
python3 security/host_audit.py --root .
```

The optional API probe is limited to unauthenticated GET requests:

```bash
python3 security/afrik_security.py probe --base-url https://YOUR-AFRIK-STAGING-HOST
```

Use staging first. The probe must not be expanded to financial POST requests or
operations that create accounts, change settings, reserve funds, broadcast Bitcoin
transactions, or submit Lightning payments.

### 17.2 Deployment configuration controls

Production deployments must explicitly review and configure:

| Control | Required posture |
|---|---|
| Application environment | `APP_ENV=production` and `APP_DEBUG=false` |
| HTTPS | Enforce HTTPS at the application edge and use an HTTPS `APP_URL` |
| Session cookies | Set `SESSION_SECURE_COOKIE=true` and `SESSION_HTTP_ONLY=true` for HTTPS deployments |
| Logging | Set `LOG_LEVEL=warning` or `error`, with rotation, retention, and redaction |
| PostgreSQL TLS | Use certificate verification such as `verify-ca` or `verify-full` when supported by the database service |
| Trusted proxies | Trust only the actual reverse-proxy addresses, never arbitrary forwarded headers |
| Rate limiting | Apply controls to authentication, 2FA enrollment confirmation, and invalid Developer API credential attempts |
| Security headers | Verify appropriate headers at the application edge or reverse proxy |
| Secrets | Keep `.env` and credentials out of source control, restrict file permissions, and rotate exposed secrets |
| Release hygiene | Exclude runtime logs, database dumps, private storage, and historical patch backups from release archives |
| Host access | Review firewall, SSH, intrusion detection, package updates, and sensitive network listeners on the actual VPS |

The application audit has previously identified review items involving 2FA confirmation
rate limiting, invalid Developer API key attempts, session cookie configuration,
logging defaults, PostgreSQL TLS mode, trusted-proxy configuration, and security
response headers. These are deployment/source review observations, not proof that a
specific live deployment is exploitable. Verify the current source and actual
deployment before marking any item complete.

Do not change API request or response contracts merely to add perimeter protection.
Where edge rate limits or bot protection are used, ensure they preserve the existing
AFRIK API workflow and correctly identify client IP addresses through explicitly
trusted proxies.

### 17.3 VPS audit and safe preparation

Run the host audit on the actual VPS, not only on a developer workstation or local
container:

```bash
sudo python3 security/host_audit.py --root /absolute/path/to/afrik
```

The host audit is read-only. It reports what it can observe with the invoking
privileges. A missing command, permission error, container boundary, or unavailable
service is an inconclusive result, not proof that a control is absent on the physical
host or cloud perimeter.

Do not enable UFW or change SSH settings until the operator has confirmed the current
SSH port, required inbound application ports, IPv4 and IPv6 exposure, cloud-provider
firewall rules, and a tested recovery path. Firewall changes can lock out the
administrator or interrupt production services.

The `.env` file should normally be readable only by its owning service account, for
example mode `0600`, with ownership preserved. Check the actual production file
before applying a permission change:

```bash
stat -c '%a %U:%G %n' /absolute/path/to/afrik/.env
sudo chmod 600 /absolute/path/to/afrik/.env
```

The permission command changes file access mode only. It does not edit environment
values. Apply it only after confirming the intended project path and owner.

### 17.4 Audit interpretation and limitations

A clean toolkit report does not certify the security of the live deployment. Host
audits depend on available privileges and tools. Source audits cannot establish
whether a cloud firewall, reverse proxy, database TLS endpoint, or SSH policy is
correctly configured.

External scanners such as Composer audit, Semgrep, Gitleaks, and Trivy should be
installed and run in a controlled development or CI environment:

```bash
composer audit --no-interaction
semgrep scan --config p/php .
gitleaks detect --source . --redact
trivy fs --scanners vuln,secret,misconfig --severity HIGH,CRITICAL .
```

Record which tools actually ran and which were skipped. Do not report a skipped scan
as passing.

Do not run destructive tests, fuzz financial POST endpoints, replay live transactions,
run migrations, broadcast Bitcoin transactions, or submit Lightning payments against
production as part of routine security verification. Use isolated test infrastructure
and staging identities for those tests.

### 17.5 Security invariants

Security hardening must preserve these AFRIK invariants:

- The custodial wallet core and its ledger remain authoritative for customer funds.
- External integrations remain behind the middleware boundary.
- Provider responses cannot independently set customer balances or settle ledger entries.
- Authentication, scopes, permissions, idempotency, reservations, settlement, and
  reconciliation workflows must not be bypassed.
- Security tooling must not hold wallet signing authority, write directly to the
  financial database, or release financial reservations.
- Security changes must be additive, reviewed, and regression-tested before deployment.
