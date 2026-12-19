# API route security matrix

This matrix is generated from the registered route table in this source snapshot (186 API routes). It is a route-level access inventory, not a substitute for controller authorization and validation.

## Customer identity and authentication

| Method | Endpoint | Required access |
|---|---|---|
| `POST` | `/api/auth/email/resend` | Customer bearer |
| `GET` | `/api/auth/email/verify/{uuid}/{hash}` | Public / signed URL |
| `GET` | `/api/auth/kyc` | Customer bearer |
| `POST` | `/api/auth/kyc/additional-information` | Customer bearer |
| `POST` | `/api/auth/kyc/documents` | Customer bearer |
| `PUT` | `/api/auth/kyc/profile` | Customer bearer |
| `POST` | `/api/auth/kyc/submit` | Customer bearer |
| `POST` | `/api/auth/login` | Public / signed URL |
| `POST` | `/api/auth/logout` | Customer bearer |
| `GET` | `/api/auth/me` | Customer bearer |
| `POST` | `/api/auth/password/change` | Customer bearer |
| `POST` | `/api/auth/password/forgot` | Public / signed URL |
| `POST` | `/api/auth/password/reset` | Public / signed URL |
| `PUT` | `/api/auth/profile` | Customer bearer |
| `POST` | `/api/auth/register` | Public / signed URL |
| `POST` | `/api/auth/two-factor/challenge` | Public / signed URL |
| `POST` | `/api/auth/two-factor/confirm` | Customer bearer |
| `POST` | `/api/auth/two-factor/disable` | Customer bearer |
| `POST` | `/api/auth/two-factor/recovery-codes` | Customer bearer |
| `POST` | `/api/auth/two-factor/setup` | Customer bearer |

## Customer wallet API

| Method | Endpoint | Required access |
|---|---|---|
| `GET` | `/api/activity` | Customer bearer |
| `GET` | `/api/bitcoin/deposits` | Customer bearer + ready account |
| `GET` | `/api/bitcoin/deposits/{deposit}` | Customer bearer + ready account |
| `GET` | `/api/bitcoin/payouts` | Customer bearer + ready account |
| `POST` | `/api/bitcoin/payouts` | Customer bearer + ready account |
| `GET` | `/api/bitcoin/payouts/{payout}` | Customer bearer + ready account |
| `POST` | `/api/bitcoin/payouts/{payout}/authorize` | Customer bearer + ready account |
| `POST` | `/api/bitcoin/payouts/{payout}/cancel` | Customer bearer + ready account |
| `GET` | `/api/developer` | Customer bearer + ready account |
| `POST` | `/api/lightning/invoices` | Customer bearer + ready account |
| `POST` | `/api/lightning/invoices/{payment}/cancel` | Customer bearer + ready account |
| `GET` | `/api/lightning/payments` | Customer bearer + ready account |
| `POST` | `/api/lightning/payments` | Customer bearer + ready account |
| `GET` | `/api/lightning/payments/{payment}` | Customer bearer + ready account |
| `POST` | `/api/lightning/payments/{payment}/authorize` | Customer bearer + ready account |
| `POST` | `/api/lightning/payments/{payment}/cancel` | Customer bearer + ready account |
| `POST` | `/api/lightning/payments/{payment}/refresh` | Customer bearer + ready account |
| `GET` | `/api/mobile-money/payouts` | Customer bearer + ready account |
| `GET` | `/api/mobile-money/payouts/{payout}` | Customer bearer + ready account |
| `POST` | `/api/mobile-money/payouts/{payout}/authorize` | Customer bearer + ready account |
| `POST` | `/api/mobile-money/quotes` | Customer bearer + ready account |
| `POST` | `/api/mobile-money/quotes/preview` | Customer bearer + ready account |
| `GET` | `/api/mobile-money/rates` | Customer bearer + ready account |
| `GET` | `/api/payouts` | Customer bearer + ready account |
| `POST` | `/api/payouts/quotes` | Customer bearer + ready account |
| `GET` | `/api/payouts/{payout}` | Customer bearer + ready account |
| `POST` | `/api/payouts/{payout}/authorize` | Customer bearer + ready account |
| `GET` | `/api/settings/transaction-limits` | Customer bearer + ready account |
| `GET` | `/api/transactions` | Customer bearer + ready account |
| `GET` | `/api/wallet` | Customer bearer + ready account |
| `POST` | `/api/wallet/address` | Customer bearer + ready account |
| `GET` | `/api/wallet/balance` | Customer bearer + ready account |

## Developer account and portal API

| Method | Endpoint | Required access |
|---|---|---|
| `POST` | `/api/developer/activate` | Customer bearer + ready account |
| `GET` | `/api/developer/api-keys` | Customer bearer + ready account |
| `POST` | `/api/developer/api-keys` | Customer bearer + ready account |
| `DELETE` | `/api/developer/api-keys/{apiKey}` | Customer bearer + ready account |
| `POST` | `/api/developer/api-keys/{apiKey}/revoke` | Customer bearer + ready account |
| `POST` | `/api/developer/api-keys/{apiKey}/rotate` | Customer bearer + ready account |
| `GET` | `/api/developer/apps` | Customer bearer + ready account |
| `POST` | `/api/developer/apps` | Customer bearer + ready account |
| `GET` | `/api/developer/apps/{app}` | Customer bearer + ready account |
| `PATCH` | `/api/developer/apps/{app}` | Customer bearer + ready account |
| `GET` | `/api/developer/apps/{app}/keys` | Customer bearer + ready account |
| `POST` | `/api/developer/apps/{app}/keys` | Customer bearer + ready account |
| `PATCH` | `/api/developer/apps/{app}/keys/{key}` | Customer bearer + ready account |
| `POST` | `/api/developer/apps/{app}/keys/{key}/revoke` | Customer bearer + ready account |
| `POST` | `/api/developer/apps/{app}/keys/{key}/rotate` | Customer bearer + ready account |
| `PATCH` | `/api/developer/apps/{app}/status` | Customer bearer + ready account |
| `GET` | `/api/developer/apps/{app}/usage` | Customer bearer + ready account |
| `GET` | `/api/developer/apps/{app}/webhooks` | Customer bearer + ready account |
| `POST` | `/api/developer/apps/{app}/webhooks` | Customer bearer + ready account |
| `PATCH` | `/api/developer/apps/{app}/webhooks/{webhook}` | Customer bearer + ready account |
| `DELETE` | `/api/developer/apps/{app}/webhooks/{webhook}` | Customer bearer + ready account |
| `GET` | `/api/developer/apps/{app}/webhooks/{webhook}/deliveries` | Customer bearer + ready account |
| `POST` | `/api/developer/apps/{app}/webhooks/{webhook}/deliveries/{delivery}/retry` | Customer bearer + ready account |
| `POST` | `/api/developer/apps/{app}/webhooks/{webhook}/rotate-secret` | Customer bearer + ready account |
| `POST` | `/api/developer/apps/{app}/webhooks/{webhook}/toggle` | Customer bearer + ready account |
| `GET` | `/api/developer/compliance` | Customer bearer + ready account |
| `POST` | `/api/developer/compliance/additional-information` | Customer bearer + ready account |
| `POST` | `/api/developer/compliance/applications` | Customer bearer + ready account |
| `POST` | `/api/developer/compliance/documents` | Customer bearer + ready account |
| `GET` | `/api/developer/compliance/documents/{document}/download` | Customer bearer + ready account |
| `GET` | `/api/developer/scopes` | Customer bearer + ready account |
| `GET` | `/api/developer/webhooks` | Customer bearer + ready account |
| `POST` | `/api/developer/webhooks` | Customer bearer + ready account |
| `DELETE` | `/api/developer/webhooks/{webhook}` | Customer bearer + ready account |
| `GET` | `/api/developer/webhooks/{webhook}/deliveries` | Customer bearer + ready account |
| `POST` | `/api/developer/webhooks/{webhook}/rotate-secret` | Customer bearer + ready account |
| `POST` | `/api/developer/webhooks/{webhook}/toggle` | Customer bearer + ready account |

## Versioned Developer API v1

| `GET` | `/api/v1/payout-corridors` | Developer API key, app/key isolation, `local_payouts:read` |
| `GET` | `/api/v1/payouts/ng/banks` | Developer API key, `local_payouts:read`, provider environment configuration |
| `POST` | `/api/v1/payouts/ng/resolve-account` | Developer API key, `local_payouts:quote`, 20/minute throttle, provider environment configuration |
| `POST` | `/api/v1/payouts/quotes` | Developer API key, app/key isolation, `local_payouts:quote`, scoped idempotency |
| `GET` | `/api/v1/local-payouts` | Developer API key, app/key isolation, `local_payouts:read` |
| `GET` | `/api/v1/local-payouts/{payout}` | Developer API key, app/key isolation, `local_payouts:read` |
| `POST` | `/api/v1/local-payouts/{payout}/authorize` | Developer API key, app/key isolation, `local_payouts:authorize`, TOTP, rate limit, canonical compliance and ledger controls |


| Method | Endpoint | Required access |
|---|---|---|
| `GET` | `/api/v1/deposits` | Developer API key |
| `GET` | `/api/v1/deposits/{deposit}` | Developer API key |
| `GET` | `/api/v1/lightning/balance` | Developer API key |
| `POST` | `/api/v1/lightning/invoices` | Developer API key |
| `POST` | `/api/v1/lightning/invoices/{payment}/cancel` | Developer API key |
| `GET` | `/api/v1/lightning/payments` | Developer API key |
| `POST` | `/api/v1/lightning/payments` | Developer API key |
| `GET` | `/api/v1/lightning/payments/{payment}` | Developer API key |
| `POST` | `/api/v1/lightning/payments/{payment}/authorize` | Developer API key |
| `POST` | `/api/v1/lightning/payments/{payment}/cancel` | Developer API key |
| `GET` | `/api/v1/lightning/requests/{reference}` | Developer API key |
| `GET` | `/api/v1/lightning/status` | Developer API key |
| `GET` | `/api/v1/me` | Developer API key |
| `GET` | `/api/v1/mobile-money/payouts` | Developer API key |
| `GET` | `/api/v1/mobile-money/payouts/{payout}` | Developer API key |
| `POST` | `/api/v1/mobile-money/payouts/{payout}/authorize` | Developer API key |
| `POST` | `/api/v1/mobile-money/quotes` | Developer API key |
| `GET` | `/api/v1/mobile-money/requests/{reference}` | Developer API key |
| `POST` | `/api/v1/payment-requests` | Developer API key |
| `GET` | `/api/v1/payment-requests` | Developer API key |
| `GET` | `/api/v1/payment-requests/{paymentRequest}` | Developer API key |
| `POST` | `/api/v1/payouts` | Developer API key |
| `GET` | `/api/v1/payouts` | Developer API key |
| `GET` | `/api/v1/payouts/{payout}` | Developer API key |
| `POST` | `/api/v1/payouts/{payout}/authorize` | Developer API key |
| `GET` | `/api/v1/requests` | Developer API key |
| `GET` | `/api/v1/transactions` | Developer API key |
| `GET` | `/api/v1/usage` | Developer API key |
| `GET` | `/api/v1/wallet` | Developer API key |
| `POST` | `/api/v1/wallet/address` | Developer API key |
| `GET` | `/api/v1/wallet/balance` | Developer API key |

## Administrator API

| Method | Endpoint | Required access |
|---|---|---|
| `GET` | `/api/admin/activity-logs` | Admin bearer (`activity_logs.read`) |
| `GET` | `/api/admin/activity-logs/{activityLog}` | Admin bearer (`activity_logs.read`) |
| `GET` | `/api/admin/compliance/countries/{country}/payout-policy` | Admin bearer (`payout_policy.read`) |
| `PUT` | `/api/admin/compliance/countries/{country}/payout-policy` | Admin bearer (`payout_policy.manage`) |
| `GET` | `/api/admin/compliance/payout-risk-assessments` | Admin bearer (`payout_risk.read`) |
| `GET` | `/api/admin/compliance/payout-risk-assessments/{assessment}` | Admin bearer (`payout_risk.read`) |
| `POST` | `/api/admin/compliance/payout-risk-assessments/{assessment}/decision` | Admin bearer (`payout_risk.review`) |
| `GET` | `/api/admin/compliance/risk-assessments` | Admin bearer (`payout_risk.read`) |
| `GET` | `/api/admin/compliance/risk-assessments/{assessment}` | Admin bearer (`payout_risk.read`) |
| `POST` | `/api/admin/compliance/risk-assessments/{assessment}/decision` | Admin bearer (`payout_risk.review`) |
| `GET` | `/api/admin/compliance/transaction-limits` | Admin bearer (`payout_policy.read`) |
| `POST` | `/api/admin/compliance/transaction-limits` | Admin bearer (`payout_policy.manage`) |
| `PATCH` | `/api/admin/compliance/transaction-limits/{policy}` | Admin bearer (`payout_policy.manage`) |
| `GET` | `/api/admin/developer/compliance/applications` | Admin bearer (`developer_compliance.read`) |
| `GET` | `/api/admin/developer/compliance/applications/{application}` | Admin bearer (`developer_compliance.read`) |
| `POST` | `/api/admin/developer/compliance/applications/{application}/approve` | Admin bearer (`developer_compliance.review`) |
| `GET` | `/api/admin/developer/compliance/applications/{application}/documents/{document}/download` | Admin bearer (`developer_compliance.read`) |
| `POST` | `/api/admin/developer/compliance/applications/{application}/documents/{document}/review` | Admin bearer (`developer_compliance.review`) |
| `POST` | `/api/admin/developer/compliance/applications/{application}/reject` | Admin bearer (`developer_compliance.review`) |
| `POST` | `/api/admin/developer/compliance/applications/{application}/request-information` | Admin bearer (`developer_compliance.review`) |
| `POST` | `/api/admin/developer/compliance/applications/{application}/start-review` | Admin bearer (`developer_compliance.review`) |
| `GET` | `/api/admin/ip-blocks` | Admin bearer (`ip_blocks.read`) |
| `POST` | `/api/admin/ip-blocks` | Admin bearer (`ip_blocks.manage`) |
| `DELETE` | `/api/admin/ip-blocks/{ipBlock}` | Admin bearer (`ip_blocks.manage`) |
| `POST` | `/api/admin/ip-blocks/{ipBlock}/toggle` | Admin bearer (`ip_blocks.manage`) |
| `GET` | `/api/admin/kyc/applications` | Admin bearer (`kyc.read`) |
| `GET` | `/api/admin/kyc/applications/{profile}` | Admin bearer (`kyc.read`) |
| `POST` | `/api/admin/kyc/applications/{profile}/approve` | Admin bearer (`kyc.review`) |
| `GET` | `/api/admin/kyc/applications/{profile}/documents/{document}/download` | Admin bearer (`kyc.read`) |
| `POST` | `/api/admin/kyc/applications/{profile}/documents/{document}/review` | Admin bearer (`kyc.review`) |
| `POST` | `/api/admin/kyc/applications/{profile}/reinstate` | Admin bearer (`kyc.review`) |
| `POST` | `/api/admin/kyc/applications/{profile}/reject` | Admin bearer (`kyc.review`) |
| `POST` | `/api/admin/kyc/applications/{profile}/request-information` | Admin bearer (`kyc.review`) |
| `POST` | `/api/admin/kyc/applications/{profile}/revoke` | Admin bearer (`kyc.review`) |
| `POST` | `/api/admin/kyc/applications/{profile}/start-review` | Admin bearer (`kyc.review`) |
| `POST` | `/api/admin/kyc/applications/{profile}/suspend` | Admin bearer (`kyc.review`) |
| `GET` | `/api/admin/me/permissions` | Admin bearer |
| `GET` | `/api/admin/payment-providers` | Admin bearer (`providers.read`) |
| `GET` | `/api/admin/payout-markets` | Admin bearer (`providers.read`) |
| `PUT` | `/api/admin/payout-markets` | Admin bearer (`providers.manage`) |
| `PUT` | `/api/admin/payout-markets/currencies` | Admin bearer (`providers.manage`) |
| `POST` | `/api/admin/payout-markets/rates` | Admin bearer (`providers.manage`) |
| `PUT` | `/api/admin/payment-providers/{providerIdentifier}/environment` | Admin bearer (`providers.manage`) |
| `PATCH` | `/api/admin/payment-providers/{providerIdentifier}` | Admin bearer (`providers.manage`) |
| `GET` | `/api/admin/payout-transactions` | Admin bearer (`payouts.read`) |
| `GET` | `/api/admin/payout-transactions/{payout}` | Admin bearer (`payouts.read`) |
| `POST` | `/api/admin/payout-transactions/{payout}/provider-reference` | Admin bearer (`payouts.operate`) |
| `POST` | `/api/admin/payout-transactions/{payout}/reconcile` | Admin bearer (`payouts.operate`) |
| `POST` | `/api/admin/payout-transactions/{payout}/release-unknown-reservation` | Admin bearer (`payouts.operate`) |
| `GET` | `/api/admin/permissions` | Admin bearer (`roles.read`) |
| `GET` | `/api/admin/roles` | Admin bearer (`roles.read`) |
| `POST` | `/api/admin/roles` | Admin bearer (`roles.manage`) |
| `GET` | `/api/admin/roles/{role}` | Admin bearer (`roles.read`) |
| `PATCH` | `/api/admin/roles/{role}` | Admin bearer (`roles.manage`) |
| `DELETE` | `/api/admin/roles/{role}` | Admin bearer (`roles.manage`) |
| `GET` | `/api/admin/settings` | Admin bearer (`settings.read`) |
| `PATCH` | `/api/admin/settings` | Admin bearer (`settings.manage`) |
| `POST` | `/api/admin/system/diagnostics` | Admin bearer (`system.diagnostics.run`) |
| `GET` | `/api/admin/system/health` | Admin bearer (`system.health.read`) |
| `GET` | `/api/admin/users` | Admin bearer (`users.read`) |
| `GET` | `/api/admin/users/{user}` | Admin bearer (`users.read`) |
| `PATCH` | `/api/admin/users/{user}/account-status` | Admin bearer (`users.manage`) |
| `GET` | `/api/admin/users/{user}/roles` | Admin bearer (`roles.read`) |
| `PUT` | `/api/admin/users/{user}/roles` | Admin bearer (`roles.manage`) |

## Provider webhooks

| Method | Endpoint | Required access |
|---|---|---|
| `POST` | `/api/webhooks/{providerIdentifier}/btc-mobile-money` | Provider signature verification, canonical provider-reference match, authenticated provider status lookup, 300/min source-IP throttle |

## Important distinctions

- Customer bearer tokens and Developer API keys are different credentials, even though both are sent using the HTTP Bearer authorization scheme.
- Developer API keys are associated with an existing user and an application where configured. Sandbox/test keys and mainnet/live keys are network-bound.
- Mainnet Developer API access requires explicit live-compliance approval.
- Administrator access is not a separate login identity. It is an elevated capability on an existing user account and is further restricted by permission middleware.
- Provider webhooks are not customer or developer endpoints. The callback handler verifies the provider signature, requires the previously recorded canonical provider reference, queries the provider status API, and refuses to change payout state when the provider lookup is unavailable or disagrees with the callback. The route is throttled at 300 requests per minute per source IP.


## Platform reporting and node operations

| Method | Endpoint | Required access |
|---|---|---|
| `GET` | `/api/admin/dashboard` | Admin bearer (`dashboard.read`) |
| `GET` | `/api/admin/ledger/balances` | Admin bearer (`ledger.read`) |
| `GET` | `/api/admin/ledger/transactions` | Admin bearer (`ledger.read`) |
| `GET` | `/api/admin/ledger/transactions/{ledgerTransaction}` | Admin bearer (`ledger.read`) |
| `GET` | `/api/admin/operations/bitcoin` | Admin bearer (`bitcoin.operations.read`) |
| `GET` | `/api/admin/operations/lightning` | Admin bearer (`lightning.operations.read`) |
