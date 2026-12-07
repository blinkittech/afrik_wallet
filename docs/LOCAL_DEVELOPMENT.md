# Local Development Guide

This guide explains how to prepare, configure, run, and verify Afrik
Wallet Core on a local development machine.

Afrik Wallet Core is an independent, API-only financial infrastructure
service. It provides Bitcoin wallet and payment operations, Lightning
integration, a double-entry ledger, developer API access, and supported
Mobile Money workflows. It does not provide a customer-facing website or
dashboard.

> **Safety:** Use a dedicated local development database and sandbox
> provider credentials. Keep Bitcoin operations on the configured
> sandbox network (`testnet4`) unless a separately approved operational
> procedure explicitly requires otherwise. Never place production
> secrets, API keys, private keys, recovery codes, or provider
> credentials in source control or chat.

## 1. Requirements

Install and make available:

-   PHP 8.3 or the version required by `composer.json`.
-   Composer.
-   PostgreSQL.
-   The PHP extensions required by the application and its Composer
    dependencies. Check `composer.json` and the output of `php -m` if
    Composer reports a missing extension.
-   Node.js and npm only if the repository contains frontend build
    assets that you need to compile. Afrik Wallet Core is API-only, so a
    frontend build may not be required.
-   Git.
-   Access to sandbox services used by the features you intend to
    exercise, such as Bitcoin Core, LND, or CamPay sandbox.

Check your installed versions:

``` bash
php -v
composer --version
psql --version
git --version
```

If the project has a `package.json` and you need its assets, also check:

``` bash
node --version
npm --version
```

## 2. Get the source code

Clone the repository using the repository URL supplied by your team:

``` bash
git clone <repository-url> afrik-wallet-core
cd afrik-wallet-core
```

If the source is already on your machine, change into its root directory
instead:

``` bash
cd /path/to/afrik-wallet-core
```

Confirm that you are in the Laravel project root:

``` bash
ls -la
```

You should see files such as `artisan`, `composer.json`, and the `app`,
`bootstrap`, `config`, `database`, and `routes` directories.

## 3. Install PHP dependencies

From the project root, run:

``` bash
composer install
```

Do not use `composer update` as a routine setup step. `composer install`
respects the committed lock file and installs the dependency versions
selected for this project.

If Composer reports missing PHP extensions, install the required
extensions for your PHP version and rerun `composer install`.

## 4. Create the local environment file

Create `.env` from the example file:

``` bash
cp .env.example .env
```

If `.env.example` is not present, inspect the repository's deployment or
environment documentation and create `.env` using the variables actually
read by the application. Do not guess variable names.

Generate the Laravel application key:

``` bash
php artisan key:generate
```

Keep `.env` local. It must not be committed to Git.

## 5. Configure PostgreSQL

Create a dedicated local database and database user. For example, using
the PostgreSQL administrator account:

``` sql
CREATE USER afrik_wallet_dev WITH PASSWORD 'replace-with-a-local-password';
CREATE DATABASE afrik_wallet_core_dev OWNER afrik_wallet_dev;
```

You can run these statements from the PostgreSQL prompt:

``` bash
sudo -u postgres psql
```

Then enter the SQL statements above and exit with:

``` sql
\q
```

Update the database settings in `.env` to match the variable names used
by this Laravel application. A conventional Laravel PostgreSQL
configuration looks like:

``` dotenv
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=afrik_wallet_core_dev
DB_USERNAME=afrik_wallet_dev
DB_PASSWORD=replace-with-a-local-password
```

These are conventional Laravel variable names. Confirm the actual names
and defaults in the repository's `.env.example` and
`config/database.php` before relying on them.

Check that PostgreSQL is running and that the configured user can
connect:

``` bash
pg_isready
psql -h 127.0.0.1 -U afrik_wallet_dev -d afrik_wallet_core_dev
```

Exit `psql` with `\q`.

## 6. Configure application services

Review `.env.example` and the relevant configuration files before
setting service credentials. Configure only the integrations you need
for your current development task.

### Bitcoin Core

Afrik Wallet Core integrates with Bitcoin Core through authenticated
JSON-RPC. Configure the RPC endpoint, credentials, wallet settings, and
network using the exact variable names supported by the repository.

For ordinary development and API testing, use the configured sandbox
network. The current project sandbox network is `testnet4`. Verify the
effective value in the application's Bitcoin configuration before
running wallet or deposit operations.

Never use mainnet credentials or enable mainnet broadcasts as part of
routine local setup.

### Lightning

The application supports an LND integration. Configure the LND REST
endpoint and authentication material using the exact variables and
credential format expected by the implementation.

Keep credentials outside source control. Do not paste macaroons or other
LND secrets into logs, issue trackers, or chat.

### CamPay and Mobile Money

Configure CamPay sandbox credentials and callback settings only if you
are developing or testing the BTC-to-XAF Mobile Money corridor.

Use sandbox credentials and the documented sandbox callback URL. Do not
enable live payout credentials or initiate live Mobile Money transfers
during local development.

### Mail, queues, cache, and other services

Review the project's `.env.example` and configuration files for mail,
queue, cache, logging, and any other service dependencies. Choose local
or sandbox drivers where supported.

Do not assume that an integration is optional merely because its
credentials are absent. Check the relevant service implementation and
tests to understand whether the feature fails closed, is disabled, or
requires the service to be available.

## 7. Prepare the database

After configuring `.env`, verify that Laravel can read the
configuration:

``` bash
php artisan config:clear
php artisan about
```

Run the migrations against the dedicated local development database:

``` bash
php artisan migrate
```

If the project provides seeders for development or sandbox data, inspect
them before running:

``` bash
php artisan db:seed --help
```

Then run only the seeders intended for local development. Do not assume
that every seeder is safe for every environment.

**Do not run `php artisan migrate:fresh` against a database containing
data you need.** It drops existing tables. Use it only against a
disposable, explicitly identified test database when the test procedure
requires it.

## 8. Start the Laravel application

Start the local API server:

``` bash
php artisan serve
```

By default, Laravel usually serves the application at:

``` text
http://127.0.0.1:8000
```

If your environment uses a different host or port, specify it
explicitly:

``` bash
php artisan serve --host=127.0.0.1 --port=8000
```

The Laravel `/up` endpoint, if enabled in this application, can be used
for a basic process health check:

``` bash
curl -i http://127.0.0.1:8000/up
```

A successful `/up` response confirms that Laravel is responding. It does
not prove that PostgreSQL, Bitcoin Core, LND, CamPay, queues, or
scheduled jobs are healthy.

## 9. Run queues and scheduled tasks

If the application uses queued jobs, open a second terminal in the
project root and run:

``` bash
php artisan queue:work
```

For local scheduler testing, run Laravel's scheduler worker in another
terminal:

``` bash
php artisan schedule:work
```

Alternatively, run the scheduler once:

``` bash
php artisan schedule:run
```

Review `routes/console.php` and the application's scheduling
configuration to see which tasks are registered. Do not run jobs that
could initiate real financial activity unless the environment and
provider credentials are confirmed to be sandbox-only.

## 10. Developer API access

The Developer API is separate from customer authentication. It uses
developer API keys and the permissions/scopes assigned to those keys.

Before a user can use the Developer API, the account must satisfy the
application's developer eligibility requirements. In the current access
model, this includes verified email, completed profile, enabled
two-factor authentication, and an active Developer Account.

Sandbox access and live access are separate. Live access must remain
pending until the required compliance review has been completed and an
administrator has explicitly approved it.

### Inspect the available key commands

Use Artisan to confirm the command names and options registered in the
current checkout:

``` bash
php artisan list --raw | grep -E 'afrik:developer-key|afrik:developer'
```

Inspect the key creation command:

``` bash
php artisan help afrik:developer-key:create
```

Inspect the key revocation command:

``` bash
php artisan help afrik:developer-key:revoke
```

### Create a sandbox API key

After the developer account is eligible and active, create a sandbox key
using the command's documented syntax. For example, a key with a limited
set of read scopes may be created with:

``` bash
php artisan afrik:developer-key:create <user_id> "Local Development Key" wallet:read transactions:read deposits:read requests:read usage:read --expires=90
```

Replace `<user_id>` with the intended local developer account ID. Add
only the scopes required for the work being tested. Use the exact scope
names accepted by the current command.

The key secret is displayed only when it is created. Copy it directly
into a secure local secret store or a temporary environment variable. Do
not commit it, include it in screenshots, or paste it into chat.

For example, in a Bash terminal, set a temporary variable without
putting the key in shell history:

``` bash
read -rsp "Developer API key: " AFRIK_API_KEY
echo
export AFRIK_API_KEY
```

When finished, remove it from the current shell:

``` bash
unset AFRIK_API_KEY
```

### Revoke a key

If a key is exposed, no longer needed, or should be invalidated, revoke
it using the key ID:

``` bash
php artisan afrik:developer-key:revoke <api_key_id>
```

Confirm the prompt only after checking that the selected key is the one
intended for revocation. Inspect `--help` for any supported options.

## 11. Authenticate from the terminal

First confirm the authentication header expected by the API-key
middleware in this checkout. Inspect the middleware and the routes that
apply it. Do not assume that `Authorization: Bearer` and `X-API-Key` are
interchangeable.

Once confirmed, set the base URL:

``` bash
export AFRIK_API_BASE_URL="http://127.0.0.1:8000"
```

Use the exact header expected by the middleware. If the implementation
expects a Bearer token, a request will have this form:

``` bash
curl -i \
  -H "Accept: application/json" \
  -H "Authorization: Bearer ${AFRIK_API_KEY}" \
  "${AFRIK_API_BASE_URL}/api/v1/..."
```

If the implementation expects `X-API-Key`, use this form instead:

``` bash
curl -i \
  -H "Accept: application/json" \
  -H "X-API-Key: ${AFRIK_API_KEY}" \
  "${AFRIK_API_BASE_URL}/api/v1/..."
```

The `/api/v1/...` path above is a placeholder. Use a real route
registered by this application. Find the available routes with:

``` bash
php artisan route:list --path=api
```

For a compact route list:

``` bash
php artisan route:list --path=api -v
```

Use `Accept: application/json` so API errors are returned in JSON format
where supported.

## 12. Run automated tests

Before running tests, inspect the test configuration:

``` bash
cat phpunit.xml
```

Also inspect `.env.testing`, if present, and the test database settings.
Tests must use a dedicated test database or an explicitly configured
isolated test environment, never a database containing development or
production data.

Check available test commands:

``` bash
php artisan test --help
```

Run the test suite:

``` bash
php artisan test
```

Or run PHPUnit directly:

``` bash
vendor/bin/phpunit
```

Run a specific test file when debugging:

``` bash
php artisan test tests/Feature/ExampleTest.php
```

Use the actual test file path present in the repository.

If tests report a missing SQLite driver, do not silently switch the
application's default PostgreSQL configuration or point tests at a
valuable database. Either install the required PHP SQLite extension for
the test configuration or configure the suite to use a dedicated
PostgreSQL test database, according to the project's supported test
setup.

## 13. Useful development commands

Run these from the project root:

``` bash
# Show application and environment information
php artisan about

# List API routes
php artisan route:list --path=api

# List registered Artisan commands
php artisan list

# Clear cached configuration
php artisan config:clear

# Clear route cache
php artisan route:clear

# Clear application cache
php artisan cache:clear

# Inspect migration status
php artisan migrate:status

# Run pending migrations
php artisan migrate

# Run automated tests
php artisan test
```

Use `php artisan help <command>` before running unfamiliar
project-specific commands.

## 14. Troubleshooting

### Composer reports a missing extension

Check the PHP extensions loaded by the CLI:

``` bash
php -m
```

Install the missing extension for the same PHP version used by Composer,
then rerun:

``` bash
composer install
```

### Laravel cannot connect to PostgreSQL

Check that PostgreSQL is running:

``` bash
pg_isready
```

Verify the host, port, database, username, and password in `.env`.
Confirm the database exists and that the configured database user has
access. Then clear cached configuration:

``` bash
php artisan config:clear
```

### Environment changes do not take effect

Clear cached configuration and restart the local server or queue worker:

``` bash
php artisan optimize:clear
```

Long-running queue workers must be restarted after relevant code or
configuration changes.

### API requests return 401 or 403

Check that:

-   The API key is valid, active, and not expired or revoked.
-   The request uses the exact authentication header expected by the
    middleware.
-   The key has the scope required by the endpoint.
-   The developer account remains eligible and active.
-   The request is being sent to the correct local base URL.

Do not solve an authentication failure by creating a full-scope key
without first identifying the missing permission.

### Bitcoin or Lightning calls fail

Check the configured endpoint, network, wallet availability,
credentials, and provider connectivity. Confirm that the application's
configured network matches the node network. Never switch to mainnet as
a troubleshooting shortcut.

### Queue jobs are not being processed

Confirm that a queue worker is running and that the configured queue
connection is correct. Inspect application logs and failed jobs:

``` bash
php artisan queue:failed
```

Use the repository's documented queue connection and retry policy. For
financial or provider-facing jobs, investigate the provider's
transaction state before retrying an uncertain operation.

### Scheduled tasks are not running

Inspect the scheduled task definitions and run:

``` bash
php artisan schedule:list
php artisan schedule:run
```

For continuous local scheduler execution, use:

``` bash
php artisan schedule:work
```

## 15. Local development safety checklist

Before testing a feature, confirm:

-   [ ] You are in the intended Afrik Wallet Core checkout.
-   [ ] `.env` contains local or sandbox credentials only.
-   [ ] PostgreSQL points to the dedicated local development database.
-   [ ] The effective Bitcoin network is `testnet4`.
-   [ ] LND and CamPay settings point to sandbox services where
    applicable.
-   [ ] The API key is a sandbox key with only the required scopes.
-   [ ] The key secret is stored locally and is not committed.
-   [ ] Queue workers and scheduled tasks are understood before starting
    them.
-   [ ] Automated tests use an isolated test database.
-   [ ] No live payout, mainnet broadcast, or production provider
    operation is being triggered.

## 16. Before opening a pull request

Run the relevant test suite and inspect the changes:

``` bash
php artisan test
git status --short
git diff --check
git diff
```

Update the documentation whenever routes, scopes, configuration
variables, Artisan commands, scheduled tasks, or provider workflows
change.
