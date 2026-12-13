# PostgreSQL databases

The application uses PostgreSQL. Do not use SQLite as a substitute for the production schema because the application relies on PostgreSQL-specific query behavior and JSON operations.

## Create a development database

Example using a PostgreSQL administrator account:

```sql
CREATE ROLE afrik_app LOGIN PASSWORD 'CHANGE_THIS_LOCALLY';
CREATE DATABASE afrik_wallet_core OWNER afrik_app;
```

Configure `.env`:

```dotenv
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=afrik_wallet_core
DB_USERNAME=afrik_app
DB_PASSWORD=CHANGE_THIS_LOCALLY
```

Then run:

```bash
php artisan config:clear
php artisan migrate
```

## UUID identity schema

`users.id` is a UUID primary key. Related tables preserve the `user_id` column name where applicable, but those columns are UUID foreign keys to `users.id`. User attribution fields are UUIDs too. No numeric compatibility ID is required because the project is installed from a clean schema.

The migrations are ordered so referenced tables and user identities exist before their foreign keys are added. Use the complete migration set on a new empty database.

## Test database

The supplied `phpunit.xml` forces the test database name to `afrik_wallet_test` and the PostgreSQL connection. Create a separate role/database or grant the test role access to a dedicated database:

```sql
CREATE DATABASE afrik_wallet_test OWNER afrik_app;
```

Before running tests, verify the effective test connection and ensure it is not production:

```bash
php artisan config:clear
php artisan test --list-tests
```

Then run the test suite:

```bash
php artisan test
```

Do not run test migrations against a database containing real user balances, ledger entries, payout records, provider references, or other production data.

## Rebuilding an isolated database

For a disposable local development or test database only:

```bash
php artisan migrate:fresh
```

This drops every table in the configured database. Verify the database name and environment before executing it. Never use `migrate:fresh` against production.

## Backup

Use PostgreSQL-native backups before deployment changes:

```bash
pg_dump --format=custom --file="afrik-pre-change.dump" "$DB_DATABASE"
```

Restore into a separate database and verify application invariants before considering a production recovery complete.
