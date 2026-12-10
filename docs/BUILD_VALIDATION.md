# Build validation record

This document records checks performed against the complete rewritten source tree.

## Checks completed

- PHP syntax validation passed for 207 PHP files under `app`, `bootstrap`, `config`, `database`, `routes`, and `tests`.
- Laravel registered 103 API routes.
- Every registered API controller action was checked for an existing class and method.
- The Laravel scheduler command list loaded.
- The `afrik:admin:grant` command was discovered by Artisan.
- Direct Google Authenticator TOTP verification passed against the installed Google2FA library and returned the expected 30-second counter. Recovery-code generation, hashing, and single-use consumption also passed through the bootstrapped Laravel application.
- `composer.json` parsed as valid JSON.
- Static review confirmed that no browser routes, Blade controllers, view resources, npm build assets, or alternate identity-model code remain in the application source.
- Static migration review confirmed that `users.id` is UUID typed and user foreign keys retain their existing column names with UUID types.

## Checks not completed in this environment

The full PHPUnit suite and database migrations were not executed. The PHP runtime available during this source preparation does not have the required `dom`, `mbstring`, `xmlwriter`, or PostgreSQL PDO driver extensions, and no isolated PostgreSQL test database is available here.

The project test configuration expects a dedicated PostgreSQL database named `afrik_test` by default. Install the PHP extensions required by Composer and Laravel, create that isolated database, configure the test connection, and run:

```bash
php artisan test
```

Do not point the test configuration at production or a database containing real balances.

## External financial systems

No live Bitcoin Core RPC, LND, Mobile Money provider, webhook destination, production database, VPS, or firewall was contacted or modified during this rewrite. External provider integrations must remain disabled or sandboxed until the complete test suite and a separate operational review have passed.
