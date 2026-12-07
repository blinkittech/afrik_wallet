# AFRIK Wallet Core customer-auth integration package

This is an installable overlay for the exact AFRIK Wallet Core source archive supplied for this integration. It adds customer authentication and wallet-read API files to the existing core. It does not replace the wallet, ledger, Bitcoin, Lightning, Mobile Money, CamPay, or Developer API engines.

## One-command installation

Upload this ZIP to the server. From the existing AFRIK Laravel project root, run this single command, replacing the ZIP filename/path if needed:

```bash
unzip -oq /path/to/afrik-wallet-core-customer-auth-integration.zip -d /tmp/afrik-customer-auth-patch && bash /tmp/afrik-customer-auth-patch/install-afrik-customer-auth.sh "$PWD"
```

The installer:
- Verifies the project root and exact baseline fingerprints for `composer.json`, `bootstrap/app.php`, `routes/api.php`, and `app/Models/User.php`.
- Stops without changing files if the core revision differs or a customer-auth implementation already exists.
- Backs up the existing files it will replace under `.afrik-patch-backups/customer-auth-TIMESTAMP/`.
- Copies only the project-relative patch payload into the existing Laravel project.
- Does not modify `.env`, `vendor`, storage data, database records, wallet/ledger services, Bitcoin/LND settings, or existing financial service classes.

If the fingerprint check fails, do not force-copy the files. Your local branch has changes compared with the uploaded source, and the three merged files must be reviewed before applying.

## After installation

Run from the Laravel project root:

```bash
composer dump-autoload
php artisan optimize:clear
php artisan migrate --force
php artisan route:list --path=api
php artisan test tests/Feature/Customer
php artisan test
```

Before running migrations, take a database backup. The migration is additive and creates only the customer token and customer authentication challenge tables. Never run `php artisan migrate:fresh` against an existing custodial wallet database.

The customer integration tests use the dedicated PostgreSQL test database configured by the project's `phpunit.xml`. Confirm it is not production before running tests. External Bitcoin Core address generation is mocked in the test suite. No live Bitcoin Core, LND, or CamPay connection is required.

## What is included

- Customer registration/login/logout.
- Email verification and password reset/change.
- Profile completion and update.
- Google Authenticator setup/confirmation, TOTP challenge and recovery codes.
- Hashed, expiring customer bearer tokens.
- Customer wallet, balance, receive-address, transaction-history and deposit-read routes.
- Middleware aliases and feature tests for the customer authentication and wallet integration.

The customer wallet endpoints authenticate the same `users.uuid` identity that owns the existing wallets and ledger accounts. No second wallet, ledger, or balance system is created.

The existing Developer API remains under `/api/v1` with its existing API-key authentication, scopes, network binding, and compliance/live-access checks. Customer tokens are not Developer API keys.

This patch does not add customer financial write endpoints for Bitcoin withdrawals, Lightning sends, or Mobile Money payouts. Those require separate customer request/idempotency contracts that call the existing reservation, ledger debit, TOTP authorization, provider dispatch and reconciliation services. Do not expose Developer API write controllers to customer tokens.

The archive does not activate the incomplete browser `web.php` routes. Browser controllers and views missing from the supplied core are not invented by this package.
