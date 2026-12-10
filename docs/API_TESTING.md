# API testing

The API can be tested with PHPUnit feature tests and HTTP clients such as curl or Postman. Automated tests use the dedicated PostgreSQL database configured in `phpunit.xml`.

## Automated tests

Create the isolated test database first. Then run:

```bash
php artisan config:clear
php artisan test tests/Feature/Api
php artisan test tests/Feature/Developer
php artisan test tests/Feature/Bitcoin
php artisan test tests/Feature/Lightning
php artisan test tests/Feature/Ledger
php artisan test tests/Unit
php artisan test
```

The tests must not point at production. Mock Bitcoin Core, LND, exchange-rate and Mobile Money provider requests. Tests that exercise deposit-address generation must not call a real Bitcoin node.

## Safe HTTP smoke test

Start the API with all financial integrations disabled:

```bash
php artisan serve --host=127.0.0.1 --port=8000
```

Check health and route registration:

```bash
curl -i http://127.0.0.1:8000/up
php artisan route:list --path=api
```

## Registration

```bash
curl -i -X POST http://127.0.0.1:8000/api/auth/register \
  -H 'Accept: application/json' \
  -H 'Content-Type: application/json' \
  -d '{"email":"api-test@example.test","phone":"+237670000123","password":"StrongPassword123!","password_confirmation":"StrongPassword123!"}'
```

The response contains an onboarding bearer token. In a local environment with `MAIL_MAILER=log`, inspect the local log output for the signed email-verification URL. Do not share the token or verification URL publicly.

## Authenticated onboarding

Use the returned token in the `Authorization: Bearer` header to complete the profile and enroll 2FA. Follow the payloads and required order in [User API](USER_API.md).

## Financial endpoints

Do not call address generation, payout authorization, Lightning payment, or Mobile Money payout endpoints against live infrastructure during a smoke test. Use mocked feature tests or an isolated Bitcoin/LND/provider sandbox. A successful HTTP response does not establish settlement.
