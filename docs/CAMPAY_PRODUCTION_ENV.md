# CamPay production environment configuration

CamPay Production connection details are deployment-managed. When AFRIK selects the `production` environment, the adapter reads the production endpoint and credentials from Laravel configuration loaded from `.env`. The encrypted `payout_provider_environments` record remains the control plane for whether Production is enabled and active, and for verification/audit state. Sandbox continues to use its separately saved encrypted database configuration.

Configure these values in the AFRIK application's `.env` file:

```dotenv
CAMPAY_ENABLED=true
CAMPAY_BASE_URL=https://your-campay-production-api-host
CAMPAY_TOKEN=your-production-api-token
CAMPAY_USERNAME=
CAMPAY_PASSWORD=
CAMPAY_WEBHOOK_KEY=your-production-webhook-signing-key
CAMPAY_TIMEOUT=15
FIAT_PAYOUTS_ENABLED=true
FIAT_PAYOUT_DEFAULT_PROVIDER=campay
```

Use the exact production API base URL and credentials issued by CamPay. Do not include `/balance/`, `/token/`, or `/withdraw/` in `CAMPAY_BASE_URL`. If CamPay issued username/password authentication instead of a token, leave `CAMPAY_TOKEN` empty and set both `CAMPAY_USERNAME` and `CAMPAY_PASSWORD`. A webhook key is required for authenticated callbacks when CamPay supplies one.

After editing `.env`, refresh Laravel's cached configuration:

```bash
php artisan optimize:clear
php artisan config:cache
```

In AFRIK Admin, keep the CamPay Production environment enabled and active. Run **Test Production connection** again. A successful test is bound to the effective `.env` endpoint and credentials. Changing any of those values invalidates the prior verification, so the test must be repeated before the provider can process live payouts.

The Production values saved in the admin environment form are intentionally not used as the source of truth for CamPay Production after this change. Sandbox remains database-managed and isolated. Never commit `.env` or disclose its secret values in logs, screenshots, or support messages.
