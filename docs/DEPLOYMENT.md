# Deployment

This document is a deployment checklist for the API service. Production deployment must be reviewed separately for custody, compliance, financial risk, and provider readiness.

## Runtime requirements

- Supported PHP version and extensions for the locked Composer dependencies.
- Composer dependencies installed from `composer.lock`.
- PostgreSQL with a dedicated application role.
- TLS termination at Nginx or an equivalent reverse proxy.
- PHP-FPM or another supported PHP application runtime.
- Queue worker supervision when queued jobs are enabled.
- A scheduler invoking `php artisan schedule:run` every minute.
- Backups, monitoring, log retention, secrets management, and incident response.

## Release procedure

1. Build and test the release in a non-production environment.
2. Review source changes and migration SQL.
3. Back up PostgreSQL and verify that the backup can be restored.
4. Confirm `.env` points to the intended database and provider environment.
5. Keep financial execution disabled until explicit approval.
6. Deploy code and install Composer dependencies with the locked file.
7. Clear and rebuild Laravel caches as appropriate.
8. Run reviewed forward migrations with `php artisan migrate --force`.
9. Verify API routes, health, scheduler, queue workers, and application logs.
10. Run controlled integration checks before enabling any live financial operation.

## Commands

```bash
composer install --no-dev --prefer-dist --optimize-autoloader
php artisan optimize:clear
php artisan route:list --path=api
php artisan schedule:list
php artisan migrate --force
```

Do not run `migrate:fresh`, `db:wipe`, or broad rollback commands on production. This release's UUID schema is intended to be installed from scratch in a new database. Do not try to convert a populated legacy database by running fresh migrations over it.

## Scheduler and queue workers

Configure cron to invoke `php artisan schedule:run` every minute. Run `php artisan queue:work` under a process supervisor when queue-backed jobs are required. Restart workers after deploying code changes.

## Financial safety defaults

Keep Bitcoin payouts, Bitcoin broadcasts, LND payments, and Mobile Money payouts disabled until custody controls, compliance, network configuration, fee limits, provider callbacks, idempotency, ledger posting, reconciliation, and operational procedures have been reviewed and approved.

Never place RPC passwords, LND macaroons, TLS private keys, API secrets, or provider credentials in source control. Use environment secrets or a dedicated secrets manager.
