# PostgreSQL setup and testing

Afrik Wallet Core uses PostgreSQL for its financial ledger and transaction-history queries. Use separate databases for local application work and automated tests.

- Application database: `afrik_wallet`
- Automated test database: `afrik_test`
- Application/test role: `afrik_wallet_user`

Do not point either database at a production financial database.

## 1. Create the PostgreSQL role and databases

On Ubuntu/Debian with PostgreSQL installed, open a PostgreSQL administrator session:

```bash
sudo -u postgres psql
```

Create a dedicated application role. Set its password interactively so it is not saved in shell history:

```sql
CREATE ROLE afrik_wallet_user LOGIN;
\password afrik_wallet_user
```

Create the two databases owned by that role:

```sql
CREATE DATABASE afrik_wallet OWNER afrik_wallet_user ENCODING 'UTF8';
CREATE DATABASE afrik_test OWNER afrik_wallet_user ENCODING 'UTF8';
```

Verify and exit:

```sql
\du afrik_wallet_user
\l afrik_wallet
\l afrik_test
\q
```

If the role or databases already exist, inspect them rather than dropping or recreating them. Do not use `DROP DATABASE` as a setup shortcut.

## 2. Configure Laravel

Copy `.env.example` to `.env` if this has not already been done, then configure:

```dotenv
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=afrik_wallet
DB_USERNAME=afrik_wallet_user
DB_PASSWORD=YOUR_DATABASE_PASSWORD
DB_SSLMODE=prefer
```

Keep the real password only in the local `.env`. Never commit `.env` or share its contents.

Install dependencies and generate the application key if not already done:

```bash
composer install
php artisan key:generate
```

Check the configured connection and migrate the application database:

```bash
php artisan migrate:status
php artisan migrate --database=pgsql
php artisan migrate:status
```

The migration command above uses `afrik_wallet` from `.env`. It does not create or modify the test database.

## 3. Verify the test database connection

The PHPUnit configuration forces `DB_CONNECTION=pgsql`, `DB_DATABASE=afrik_test`, and an empty `DB_URL`. The other connection settings, including host, username, and password, come from the local environment.

Check that the test database is reachable using the same role:

```bash
PGPASSWORD='YOUR_DATABASE_PASSWORD' psql \
  -h 127.0.0.1 -p 5432 \
  -U afrik_wallet_user -d afrik_test \
  -c 'SELECT current_database(), current_user, version();'
```

Avoid putting a real password directly in shell history. Prefer `psql`'s interactive password prompt or a temporary `PGPASSFILE` with restrictive permissions.

## 4. Run the automated tests

The test base class permits Laravel's `RefreshDatabase` trait to reset the database only when all of these conditions are true:

- `APP_ENV=testing`
- The active connection is `pgsql`
- The database name is exactly `afrik_test`

Run:

```bash
php artisan test
```

The test suite can create/drop tables in `afrik_test` through Laravel's test database refresh process. It must never be configured to use `afrik_wallet` or a production database.

To run one test file:

```bash
php artisan test tests/Feature/Ledger/LedgerServiceTest.php
```

To run unit tests only:

```bash
php artisan test --testsuite=Unit
```

To run feature tests only:

```bash
php artisan test --testsuite=Feature
```

## 5. PostgreSQL PHP extension

PHP must have PDO PostgreSQL support enabled. Verify with:

```bash
php -m | grep -E 'PDO|pdo_pgsql|pgsql'
```

Expected modules include `PDO` and `pdo_pgsql`. On Ubuntu/Debian, install the extension matching the active PHP version, for example:

```bash
sudo apt update
sudo apt install php-pgsql
```

Restart PHP-FPM or the relevant PHP service after installation if needed.

## 6. Safety notes

- Never run `migrate:fresh`, `db:wipe`, or destructive test commands against production.
- Do not enable Bitcoin broadcast or CamPay payout execution for database tests.
- Keep Bitcoin Core, LND, and provider credentials out of the repository.
- Financial integration tests should use mocks/fakes or dedicated regtest/sandbox services.
- A passing automated suite does not by itself certify external settlement, custody, or production readiness.
