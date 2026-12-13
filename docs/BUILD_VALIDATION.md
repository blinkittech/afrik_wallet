# Build validation record

## Latest user-confirmed VPS regression baseline before Stage 4A

The user ran the following commands on the VPS after Stage 3D:

```bash
php vendor/bin/phpunit tests/Feature/Bitcoin/BtcMobileMoneyDebitAndIdempotencyTest.php
php vendor/bin/phpunit tests/Feature/Bitcoin
php vendor/bin/phpunit
```

Reported results:

- Mobile Money debit/idempotency: 15 tests, 95 assertions.
- Bitcoin feature tests: 24 tests, 173 assertions.
- Full suite: 261 tests, 1,259 assertions.

This is the baseline before applying Stage 4A. It is not a claim that the Stage 4A changes have passed PHPUnit.

## Stage 4A source checks performed during patch preparation

- PHP syntax validation passed for 267 PHP files under `app`, `bootstrap`, `config`, `database`, `routes`, and `tests`.
- The Core source tree was statically checked for Middleware imports after correcting the settlement contract direction.
- The uploaded source did not contain `vendor/`, so PHPUnit and database tests could not be executed in this environment.
- No live Bitcoin Core, LND, CamPay, production database, webhook destination, VPS, or firewall was contacted or modified.

## Test database

The checked-in `phpunit.xml` forces:

- `APP_ENV=testing`
- `DB_CONNECTION=pgsql`
- `DB_DATABASE=afrik_wallet_test`

Create and use a dedicated PostgreSQL test database. Never point PHPUnit or test migrations at production or a database containing real customer balances.

After applying Stage 4A, run the commands in `README-STAGE4A.md` and record the actual VPS output.

## External financial systems

PHP syntax and PHPUnit tests do not prove that production Bitcoin Core RPC, LND, CamPay, email delivery, queues, cron, database backups, or financial settlement are healthy. Those require separate controlled verification and evidence.
