# Local development

AFRIK Wallet Core is a Laravel JSON API. It does not include Blade views, a browser dashboard, or frontend build assets.

## Requirements

- PHP `^8.3` with the extensions required by Laravel and Composer.
- Composer.
- PostgreSQL.
- Bitcoin Core for on-chain operations, optional for API/authentication development.
- LND for Lightning operations, optional for API/authentication development.
- Provider sandbox credentials for the implemented Cameroon Mobile Money corridor, optional for authentication and ledger unit tests.

## Setup

```bash
git clone YOUR_REPOSITORY_URL afrik-wallet-core
cd afrik-wallet-core
composer install
cp .env.example .env
php artisan key:generate
```

Create an empty PostgreSQL database and configure `DB_*` in `.env`. The user primary key and all user foreign keys are UUIDs. This schema is intended to be migrated from scratch on a new empty database.

Keep all external integrations disabled while bringing up the API. Confirm `.env.example` for the exact supported variable names. At minimum, keep Bitcoin payouts, Bitcoin broadcasts, LND, and Mobile Money payouts disabled.

```bash
php artisan config:clear
php artisan migrate
php artisan about
php artisan route:list --path=api
php artisan schedule:list
```

Start the API:

```bash
php artisan serve --host=127.0.0.1 --port=8000
```

Health check:

```bash
curl -i http://127.0.0.1:8000/up
```

The health endpoint proves only that Laravel responds. It does not test database reachability, Bitcoin Core, LND, provider connectivity, queues, or settlement.

## Background processes

Run workers only when the feature under test requires them:

```bash
php artisan queue:work
```

The scheduler is normally invoked once per minute:

```bash
php artisan schedule:work
```

Inspect scheduled commands first:

```bash
php artisan schedule:list
```

## API documentation

- [User Authentication and Custodial Wallet API](USER_API.md)
- [Complete API route reference](API_REFERENCE.md)
- [Administrator API](ADMIN_API.md)
- [Provider integration](PROVIDER_INTEGRATION.md)
- [Developer API](DEVELOPER_API.md)
- [API testing](API_TESTING.md)
- [Architecture](ARCHITECTURE.md)
- [Core and Middleware boundaries](CORE_MIDDLEWARE_BOUNDARIES.md)
- [Product readiness](PRODUCT_READINESS.md)

Do not place production credentials in local test environments. Do not run test suites or integration experiments against production. AFRIK already has an established Bitcoin Core RPC integration in its configured environment. This documentation refresh does not require offline RPC testing, node replacement, wallet recreation, or changes to the existing Bitcoin node configuration.
