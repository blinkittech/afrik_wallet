# Local Development Guide

This guide explains how to install, configure, run, and verify **Afrik Wallet Core** in a local development environment.

## About Afrik Wallet Core

Afrik is an African-native custodial Bitcoin wallet and payment platform built to make Bitcoin practical for everyday use across Africa.

Afrik Wallet Core is the financial infrastructure that powers its wallet and payment capabilities. It provides the backend services responsible for Bitcoin wallet operations, Lightning Network payments, customer financial accounting, transaction processing, Developer API access, and supported Mobile Money workflows.

The platform brings these capabilities together through a unified financial architecture, allowing customer-facing applications and authorized integrations to access Afrik's wallet and payment services.

The Core repository is API-only. It does not include the customer-facing website, wallet dashboard, or administrative dashboard.

**Development safety:** Use a dedicated local PostgreSQL database and sandbox provider credentials. Keep Bitcoin operations on the configured sandbox network, currently `testnet4`, unless a separately approved operational procedure explicitly requires otherwise. Never commit production secrets, API keys, private keys, recovery codes, or provider credentials to source control.

## 1. Requirements

Install and make available:

- PHP 8.3 or the version required by `composer.json`.
- Composer.
- PostgreSQL.
- The PHP extensions required by the application and its Composer dependencies.
- Git.
- Access to sandbox infrastructure required by the features you intend to develop or test, such as Bitcoin Core, LND, or CamPay sandbox.
- Node.js and npm only if the repository contains frontend build assets that you need to compile. Afrik Wallet Core is API-only, so a frontend build may not be necessary.

Check your installed versions:

```bash
php -v
composer --version
psql --version
git --version
```

If the repository contains a `package.json` and you need its assets, also check:

```bash
node --version
npm --version
```

If Composer reports missing extensions, inspect the required dependencies in `composer.json` and the extensions loaded by your PHP CLI installation:

```bash
php -m
```

## 2. Get the source code

Clone the repository using the repository URL supplied by your team:

```bash
git clone <repository-url> afrik-wallet-core
cd afrik-wallet-core
```

If the source code is already available locally, navigate to its root directory:

```bash
cd /path/to/afrik-wallet-core
```

Confirm that you are inside the Laravel project root:

```bash
ls -la
```

You should find files and directories such as:

- `artisan`
- `composer.json`
- `app/`
- `bootstrap/`
- `config/`
- `database/`
- `routes/`

These form the foundation of the Afrik Wallet Core application.

## 3. Install PHP dependencies

From the project root, install the dependencies:

```bash
composer install
```

Use `composer install` for normal project setup. It respects the committed `composer.lock` file and installs the dependency versions selected for the project.

Avoid using `composer update` as a routine installation command because it can change dependency versions.

If Composer reports a missing PHP extension, install the required extension for your PHP version and rerun:

```bash
composer install
```

## 4. Configure the application environment

Create your local environment file:

```bash
cp .env.example .env
```

If `.env.example` is unavailable, inspect the application's configuration files and deployment documentation to identify the environment variables actually used by the implementation. Do not invent configuration variable names.

Generate the Laravel application key:

```bash
php artisan key:generate
```

Keep `.env` local and ensure it is excluded from Git.

The local environment should contain development or sandbox credentials only. Never copy production credentials into a local development environment.

## 5. Configure PostgreSQL

Afrik Wallet Core uses PostgreSQL for persistent application and financial records.

Create a dedicated local database and database user.

For example:

```sql
CREATE USER afrik_wallet_dev WITH PASSWORD 'replace-with-a-local-password';
CREATE DATABASE afrik_wallet_core_dev OWNER afrik_wallet_dev;
```

You can open the PostgreSQL administrator prompt using:

```bash
sudo -u postgres psql
```

Execute the SQL statements, then exit:

```sql
\q
```

Update the database configuration in `.env` to match the variable names supported by the application.

A conventional Laravel PostgreSQL configuration looks like this:

```dotenv
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=afrik_wallet_core_dev
DB_USERNAME=afrik_wallet_dev
DB_PASSWORD=replace-with-a-local-password
```

Confirm the actual configuration names and defaults in:

- `.env.example`
- `config/database.php`

Check that PostgreSQL is running:

```bash
pg_isready
```

Verify that the configured user can connect:

```bash
psql -h 127.0.0.1 -U afrik_wallet_dev -d afrik_wallet_core_dev
```

Exit the PostgreSQL prompt with:

```sql
\q
```

Use this database exclusively for local development. Do not point a local development installation at a production financial database.

## 6. Configure Bitcoin and payment infrastructure

Afrik connects its internal wallet and payment services to external infrastructure. Configure only the integrations required for the feature you are developing.

### Bitcoin Core

Afrik integrates directly with Bitcoin Core through authenticated JSON-RPC.

The integration supports the Bitcoin Layer 1 operations implemented by the application, including wallet interaction, address management, transaction monitoring, and broadcasting.

Configure the following using the exact environment variables supported by the repository:

- Bitcoin Core RPC endpoint.
- RPC username and password or the configured authentication mechanism.
- Wallet configuration.
- Bitcoin network.
- Any additional settings required by the Bitcoin services.

The current documented sandbox network is `testnet4`.

Verify the effective network configuration before running deposit scanning, address generation, or transaction operations.

Do not use mainnet credentials or enable mainnet broadcasts during routine local development.

### Lightning Network

Afrik supports Lightning Network operations through LND.

Configure the LND REST endpoint and authentication material using the exact variable names and credential format expected by the implementation.

Keep macaroons and other LND credentials outside source control.

Do not expose Lightning credentials in application logs, screenshots, issue trackers, or chat.

Use the appropriate sandbox or development node for local testing.

### Mobile Money

Afrik connects Bitcoin wallet functionality with supported local payment services.

The currently documented Mobile Money implementation supports the Cameroon BTC-to-XAF payout corridor through the configured provider integration.

Configure CamPay sandbox credentials and callback settings only when developing or testing this workflow.

Use sandbox credentials and the documented sandbox callback URL.

Do not configure live payout credentials or initiate real Mobile Money transfers during ordinary local development.

Provider configuration must match the implementation in the repository. Do not assume that every provider, country, or currency corridor is already supported.

### Mail, queues, cache, and other services

Review `.env.example` and the relevant configuration files for:

- Mail delivery.
- Queue connections.
- Cache drivers.
- Application logging.
- Webhook delivery.
- Other external service dependencies.

Use local or sandbox drivers wherever supported.

Do not assume an integration is optional simply because its credentials are missing. Inspect the relevant service implementation and tests to understand whether the feature is disabled, fails closed, or requires an available external service.

## 7. Prepare the database

After configuring `.env`, verify that Laravel can load the application configuration:

```bash
php artisan config:clear
php artisan about
```

Run the database migrations:

```bash
php artisan migrate
```

If development or sandbox seeders are available, inspect them before executing:

```bash
php artisan db:seed --help
```

Run only seeders intended for your local development environment.

Afrik's database contains important financial records, including wallet accounts, ledger entries, transactions, and provider references. Treat database operations with appropriate care.

**Important:** Do not run `php artisan migrate:fresh` against a database containing records you need. This command drops existing tables. Use it only against a disposable, explicitly identified test database when the test procedure requires it.

## 8. Start Afrik Wallet Core

Start the local Laravel application:

```bash
php artisan serve
```

By default, Laravel usually makes the application available at:

```text
http://127.0.0.1:8000
```

To specify the host and port explicitly:

```bash
php artisan serve --host=127.0.0.1 --port=8000
```

If the application has Laravel's `/up` health endpoint enabled, test it with:

```bash
curl -i http://127.0.0.1:8000/up
```

A successful response confirms that Laravel is responding to HTTP requests.

It does not establish that PostgreSQL, Bitcoin Core, LND, Mobile Money providers, queues, or scheduled financial operations are healthy. Those dependencies must be checked separately.

## 9. Run queues and scheduled processes

Afrik uses background processing and scheduled tasks for operations such as deposit scanning, transaction monitoring, reconciliation, and webhook delivery.

If the application uses queued jobs, open another terminal in the project root and run:

```bash
php artisan queue:work
```

For local scheduler testing, open another terminal and run:

```bash
php artisan schedule:work
```

Alternatively, execute the scheduler once:

```bash
php artisan schedule:run
```

Inspect `routes/console.php` and the application's scheduling configuration to identify registered tasks.

Understand what each scheduled task does before running it. Some processes interact with external financial infrastructure.

Do not execute jobs that could initiate real financial activity unless the environment, network, and provider credentials have been verified as sandbox-only.

For financial operations, background workers must follow the application's idempotency and reconciliation rules. An uncertain provider operation must be investigated before retrying.

## 10. Developer API access

Afrik provides a Developer API as an integration interface for applications and businesses that need to access supported wallet and payment capabilities.

The Developer API is separate from the customer-facing wallet experience and customer authentication.

Developer API access is controlled through API keys, assigned permissions, account eligibility, and the applicable environment approval requirements.

### Developer account eligibility

Under the current access model, a user must satisfy the applicable eligibility requirements before accessing the Developer API.

These include:

- Verified email address.
- Completed user profile.
- Enabled two-factor authentication.
- Active Developer Account.

Developer access does not automatically grant live financial access.

Sandbox and live access are separate. Live access must remain pending until the required compliance review has been completed and an authorized administrator has explicitly approved it.

### Inspect available Artisan commands

Confirm which developer commands are registered in the current checkout:

```bash
php artisan list --raw | grep -E 'afrik:developer-key|afrik:developer'
```

Inspect the key creation command:

```bash
php artisan help afrik:developer-key:create
```

Inspect the revocation command:

```bash
php artisan help afrik:developer-key:revoke
```

### Create a sandbox API key

After the developer account is eligible and active, create a sandbox key using the syntax supported by the registered command.

For example:

```bash
php artisan afrik:developer-key:create <user_id> "Local Development Key" wallet:read transactions:read deposits:read requests:read usage:read --expires=90
```

Replace `<user_id>` with the intended local developer account ID.

Assign only the scopes required by the integration being developed. Avoid granting unnecessary write or payment permissions.

The API key secret is displayed only when the key is created. Store it securely in a local secret store or a temporary environment variable.

Never commit API key secrets to Git or include them in screenshots, logs, or chat messages.

For temporary Bash usage, read the key without displaying it:

```bash
read -rsp "Developer API key: " AFRIK_API_KEY
echo
export AFRIK_API_KEY
```

When finished, remove it from the current shell:

```bash
unset AFRIK_API_KEY
```

### Revoke an API key

If an API key is exposed, no longer needed, or should be invalidated, revoke it using its key ID:

```bash
php artisan afrik:developer-key:revoke <api_key_id>
```

Verify that the selected key is the intended key before confirming the operation.

Inspect the command's help output for supported options.

## 11. Authenticate with the Developer API

Before sending requests, confirm the authentication header expected by the API-key middleware in the current checkout.

Inspect the relevant middleware and route definitions. Do not assume that `Authorization: Bearer` and `X-API-Key` are interchangeable.

Set the local API base URL:

```bash
export AFRIK_API_BASE_URL="http://127.0.0.1:8000"
```

If the implementation expects a Bearer token, requests should use:

```bash
curl -i \
  -H "Accept: application/json" \
  -H "Authorization: Bearer ${AFRIK_API_KEY}" \
  "${AFRIK_API_BASE_URL}/api/v1/..."
```

If the implementation expects `X-API-Key`, use:

```bash
curl -i \
  -H "Accept: application/json" \
  -H "X-API-Key: ${AFRIK_API_KEY}" \
  "${AFRIK_API_BASE_URL}/api/v1/..."
```

The `/api/v1/...` path is a placeholder. Use an actual route registered by the application.

List the API routes:

```bash
php artisan route:list --path=api
```

For additional middleware details:

```bash
php artisan route:list --path=api -v
```

Use the required scopes for each endpoint. A valid API key without the required permission must not be treated as authorized for that operation.

## 12. Run automated tests

Automated tests help verify the integrity of Afrik's wallet services, API access, ledger operations, transaction workflows, and external provider integrations.

Before running tests, inspect the test configuration:

```bash
cat phpunit.xml
```

Also inspect `.env.testing`, if present, and identify the database connection used by the test suite.

Tests must use an isolated test database or an explicitly configured test environment. Never run destructive tests against a development or production database containing records you need.

Inspect the available test options:

```bash
php artisan test --help
```

Run the complete test suite:

```bash
php artisan test
```

Alternatively, run PHPUnit directly:

```bash
vendor/bin/phpunit
```

To run a specific test file:

```bash
php artisan test tests/Feature/ExampleTest.php
```

Replace the example path with an actual test file in the repository.

### PostgreSQL and SQLite test configuration

If tests report a missing SQLite driver, do not silently change the application's default PostgreSQL configuration or point tests at a valuable database.

Choose one of the supported approaches:

1. Install the required PHP SQLite extension for the PHP version running the test suite.
2. Configure the test suite to use a dedicated PostgreSQL test database, if supported by the project's test setup.

The test database must remain isolated from local development and production financial data.

## 13. Useful development commands

The following commands are useful when working on Afrik Wallet Core.

```bash
# Display application and environment information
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

# Clear Laravel optimization caches
php artisan optimize:clear

# Inspect migration status
php artisan migrate:status

# Run pending migrations
php artisan migrate

# Run automated tests
php artisan test
```

Before executing an unfamiliar project-specific command, inspect its available options:

```bash
php artisan help <command>
```

## 14. Troubleshooting

### Composer reports a missing extension

Inspect the extensions loaded by the PHP CLI:

```bash
php -m
```

Install the missing extension for the same PHP version used by Composer.

Then rerun:

```bash
composer install
```

### Laravel cannot connect to PostgreSQL

Check whether PostgreSQL is running:

```bash
pg_isready
```

Verify the following settings in `.env`:

- Database host.
- Database port.
- Database name.
- Database username.
- Database password.

Confirm that the database exists and that the configured user has permission to connect.

After changing the environment configuration, clear Laravel's cached configuration:

```bash
php artisan config:clear
```

### Environment changes do not take effect

Clear the Laravel optimization caches:

```bash
php artisan optimize:clear
```

Restart the local application server and any long-running queue workers.

### Developer API requests return 401 or 403

Check that:

- The API key exists and is active.
- The key has not expired or been revoked.
- The request uses the authentication header expected by the middleware.
- The API key contains the scope required by the endpoint.
- The associated Developer Account is active.
- The user satisfies the required account eligibility checks.
- The request is being sent to the correct local API base URL.

Do not solve an authorization failure by creating a full-permission API key without first identifying the missing scope or eligibility requirement.

### Bitcoin or Lightning operations fail

Check:

- The configured node endpoint.
- Network compatibility.
- Wallet availability.
- Authentication credentials.
- Provider connectivity.
- Relevant application logs.

Verify that the configured Bitcoin network matches the connected Bitcoin Core node.

Do not switch to mainnet as a troubleshooting shortcut.

### Queue jobs are not processed

Confirm that a queue worker is running and that the configured queue connection is correct.

Inspect application logs and failed jobs:

```bash
php artisan queue:failed
```

Use the repository's documented queue connection and retry policy.

For financial or provider-facing jobs, investigate the external operation's actual state before retrying. A timeout does not establish that the original operation failed.

### Scheduled tasks are not running

Inspect registered scheduled tasks:

```bash
php artisan schedule:list
```

Run the scheduler once:

```bash
php artisan schedule:run
```

For continuous local scheduler execution:

```bash
php artisan schedule:work
```

Confirm that the relevant tasks are registered and that their dependencies are available.

## 15. Local development safety checklist

Before testing a wallet or payment feature, verify the following:

- [ ] You are working in the intended Afrik Wallet Core repository.
- [ ] `.env` contains local or sandbox credentials only.
- [ ] PostgreSQL points to the dedicated local development database.
- [ ] The effective Bitcoin network is `testnet4`.
- [ ] Bitcoin Core credentials and wallet configuration are correct.
- [ ] LND settings point to the intended development or sandbox node.
- [ ] Mobile Money settings use sandbox credentials where applicable.
- [ ] The Developer API key is a sandbox key.
- [ ] The API key contains only the scopes required for the test.
- [ ] API key secrets are stored securely and excluded from Git.
- [ ] Queue workers and scheduled tasks are understood before execution.
- [ ] Automated tests use an isolated test database.
- [ ] No mainnet broadcast, live payout, or production provider operation can be triggered by the test.

## 16. Before opening a pull request

Run the relevant automated tests and inspect the proposed changes:

```bash
php artisan test
git status --short
git diff --check
git diff
```

Before submitting the changes, verify that the implementation and documentation remain consistent.

Update the relevant documentation whenever changes affect:

- Wallet functionality.
- Bitcoin or Lightning operations.
- Ledger accounting and balance rules.
- Mobile Money payment workflows.
- Developer API routes or permissions.
- Environment variables and provider configuration.
- Artisan commands.
- Queue jobs and scheduled processes.
- Reconciliation and transaction settlement behavior.

## Final development principle

Afrik is a custodial Bitcoin wallet and payment platform. Its financial integrity depends on the correct coordination of wallet operations, internal ledger accounting, external payment infrastructure, and transaction reconciliation.

Development work must preserve the distinction between a requested operation, an external provider response, and a verified financial settlement.

Customer balances must be changed through the application's established financial services and ledger workflows, never through direct database modifications or unverified provider responses.