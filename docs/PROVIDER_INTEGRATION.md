# AFRIK provider integration and routing

## Ownership

Payout adapter registration, activation, default routing, capability discovery, provider request/response translation, webhook verification, and provider reconciliation belong to `App\Middleware`.

Core receives only `PayoutExecutionOutcome`. It does not resolve adapters or consume provider identifiers, provider references, or raw provider payloads.

## Adapter registration

Adapters implement Middleware contracts under `App\Middleware\Contracts\Providers` and are registered explicitly in `App\Providers\AppServiceProvider` through `PayoutProviderRegistry::register()`.

Database records do not contain PHP class names and cannot instantiate arbitrary classes. Adding a provider requires a reviewed adapter implementation and an explicit container registration. A corresponding provider configuration record must also be inserted by a reviewed migration.

## Database configuration

`payout_provider_configurations` owns:

- provider activation (`enabled`)
- default routing (`is_default`)
- declared country, currency, and operator capabilities
- encrypted reserved provider settings (`settings`)
- last administrator and reason for configuration changes

Only one provider should be marked as default. The administrator update operation clears the previous default inside a transaction before assigning a new one.

The deployment setting `FIAT_PAYOUTS_ENABLED` remains a global kill switch. A provider is eligible for new dispatch only when both the global switch and its database `enabled` value are true.

Existing payouts retain their assigned provider. Disabling a provider blocks new dispatch but does not prevent webhook verification or reconciliation of already-claimed payouts. The reconciliation command continues to process existing payout references while skipping recovery dispatch for unclaimed payouts when no default provider is enabled.

## Credentials

CamPay credentials remain in the deployment secret store (`CAMPAY_TOKEN`, or `CAMPAY_USERNAME` and `CAMPAY_PASSWORD`, plus `CAMPAY_WEBHOOK_KEY`). They are not returned by the administrator API. The encrypted `settings` field is reserved for future provider-specific settings and is not currently used to override deployment credentials.

## Administrator API

- `GET /api/admin/payment-providers`
- `PATCH /api/admin/payment-providers/{providerIdentifier}`

The PATCH request accepts `enabled`, `make_default`, and a required `reason`. It does not accept adapter class names, credentials, or capability overrides. Requests use the existing administrator authentication middleware and are written to the activity log.

Example:

```json
{
  "enabled": true,
  "make_default": true,
  "reason": "Approved provider activation after operational verification."
}
```

## Operational rollout

1. Back up the production database and source tree.
2. Deploy the code patch.
3. Run the new migration against the intended database only.
4. Inspect `payout_provider_configurations` and confirm the CamPay row reflects the expected enablement and default state.
5. Confirm `FIAT_PAYOUTS_ENABLED` and the CamPay deployment credentials are correct without printing secret values.
6. Run PHPUnit, which is configured to use `afrik_wallet_test`.
7. Do not run payout dispatches or test-money operations against production as part of the migration.
