# CamPay Production environment configuration

CamPay Production uses the encrypted administrator-managed environment record as its primary source of truth. Configure the Production API base URL and either the API token or both API username and password in AFRIK Admin under the CamPay Production environment. The webhook signing key is stored in the same encrypted settings record.

The adapter reads the saved `payout_provider_environments` record for both connection verification and live payout requests. Deployment `CAMPAY_*` configuration is retained only as a migration fallback when a corresponding value has not been saved in the administrator-managed record. Once a value is saved in Admin, it takes precedence over the deployment fallback.

The API base URL must be the exact HTTPS base URL issued for your CamPay account. Do not append `/balance/`, `/token/`, or `/withdraw/`. AFRIK's connection test requests `/balance/` using the configured authentication method. CamPay may require API withdrawal to be enabled on the provider application before live disbursements are accepted.

After saving or changing the Production endpoint or credentials:

1. Keep the Production environment enabled and active.
2. Run **Test Production connection**.
3. Confirm the test returns success.
4. Enable CamPay in the provider catalogue and optionally make it the default.

Any change to the effective endpoint, API token, username, password, or webhook key invalidates the previous verification. A successful test is required again before the provider can be enabled. The same resolved configuration and fingerprint are used by the connection test, activation gate, and runtime provider registry.

Secrets are encrypted at rest and are never returned by the environment configuration API. Do not commit `.env` or disclose credentials in logs, screenshots, or support messages.
