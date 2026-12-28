# CamPay Production environment configuration

AFRIK stores each CamPay environment's endpoint and credentials in the encrypted `payout_provider_environments` record. The Admin-managed Production values are authoritative. Deployment variables in Laravel configuration are only a migration fallback when an Admin value is not present. Sandbox remains separately configured and cannot inherit Production credentials.

## Production API settings

Use the production API host issued by CamPay. The current official CamPay Python SDK identifies `https://www.campay.net` as the Production host and uses the `/api/` route prefix for token, balance, withdrawal, and transaction operations.

The Admin environment form should contain the host only, without an endpoint path:

```text
https://www.campay.net
```

Configure either an API token, or both App Username and App Password. Save the Webhook Key supplied for the same CamPay application.

## API routes used by AFRIK

- `POST /api/token/` for username/password token exchange.
- `GET /api/balance/` for a read-only connectivity and account-access test.
- `POST /api/withdraw/` for an authorized payout.
- `GET /api/transaction/{reference}/` for payout status reconciliation.

AFRIK sends the CamPay `Authorization: Token <token>` header. The connection test never creates a payout.

CamPay's official SDK documentation states that API withdrawal must be enabled in the CamPay application settings before disbursement requests can be used. A successful balance test therefore verifies API authentication and balance access, but the CamPay application must separately have withdrawal permission enabled before live payouts are attempted.

## Deployment configuration fallback

For older deployments that have not yet populated Admin environment settings, the following variables can be used as fallback values:

```dotenv
CAMPAY_BASE_URL=https://www.campay.net
CAMPAY_TOKEN=
CAMPAY_USERNAME=
CAMPAY_PASSWORD=
CAMPAY_WEBHOOK_KEY=
CAMPAY_TIMEOUT=15
FIAT_PAYOUTS_ENABLED=true
FIAT_PAYOUT_DEFAULT_PROVIDER=campay
```

After changing `.env`, refresh Laravel configuration:

```bash
php artisan optimize:clear
php artisan config:cache
```

## Verification and activation

1. Save the CamPay Production host and credentials in AFRIK Admin.
2. Run **Test Production connection**.
3. If it fails, inspect `storage/logs/laravel.log` for `failure_stage` and `http_status`. Authentication failures and balance-permission failures are now distinguished.
4. Enable API withdrawal in the CamPay application settings, as required by CamPay.
5. Only after the connection test succeeds, enable CamPay in AFRIK and select it as the default provider if appropriate.

Never commit `.env` or disclose API tokens, passwords, or webhook secrets in logs or support messages.
