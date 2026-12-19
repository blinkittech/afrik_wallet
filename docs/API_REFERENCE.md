# AFRIK API reference

> Route inventory generated from this source archive using Laravel route registration. It documents **186 API routes**. The route table is authoritative for method, path, controller action, and middleware. Request validation and response fields are implemented in the referenced controller and Form Request classes. This document intentionally does not invent payload fields where the implementation does not declare them.

## Base URL

All routes are relative to the deployed application host. The API prefix is `/api`. For example: `https://api.example.com/api/wallet`.

## Authentication models

- **Customer bearer token:** obtained through `/api/auth/login` and the 2FA challenge flow.
- **Developer API key:** supplied as a bearer token to `/api/v1`. Developer keys use the generated `prefix.secret` format and are limited by key network, application status, account eligibility, live approval and scopes.
- **Administrator:** uses the existing customer bearer identity, account readiness, administrator entitlement and route-specific permission.
- **Public/signed:** registration, login, password recovery, email verification, 2FA challenge, and provider webhook routes have route-specific protections.

## Conventions

- Send `Accept: application/json` on API requests. Send `Content-Type: application/json` for JSON bodies.
- Authenticated routes use `Authorization: Bearer <token>`.
- Use `Idempotency-Key` where a create/financial endpoint documents it. Reuse the same key when safely retrying the same logical request.
- Amounts are integer minor units or explicitly named units such as `amount_sats`, `amount_btc`, `gross_amount_minor`, and `recipient_amount_minor`. Never infer units from a generic `amount` field.
- A successful authorization response does not mean a Bitcoin transaction or provider payout has settled. Read the resource status and reconciliation result.
- `GET|HEAD` is shown as `GET` below.

## Customer identity and authentication

| Method | Endpoint | Access | Handler |
|---|---|---|---|
| `POST` | `/api/auth/email/resend` | Customer bearer | `UserAuthController@resendVerification` |
| `GET` | `/api/auth/email/verify/{uuid}/{hash}` | Public / signed URL | `UserAuthController@verifyEmail` |
| `GET` | `/api/auth/kyc` | Customer bearer | `CustomerKycController@show` |
| `POST` | `/api/auth/kyc/additional-information` | Customer bearer | `CustomerKycController@submitAdditionalInformation` |
| `POST` | `/api/auth/kyc/documents` | Customer bearer | `CustomerKycController@uploadDocument` |
| `PUT` | `/api/auth/kyc/profile` | Customer bearer | `CustomerKycController@saveIdentity` |
| `POST` | `/api/auth/kyc/submit` | Customer bearer | `CustomerKycController@submit` |
| `POST` | `/api/auth/login` | Public / signed URL | `UserAuthController@login` |
| `POST` | `/api/auth/logout` | Customer bearer | `UserAuthController@logout` |
| `GET` | `/api/auth/me` | Customer bearer | `UserAuthController@me` |
| `POST` | `/api/auth/password/change` | Customer bearer | `UserAuthController@changePassword` |
| `POST` | `/api/auth/password/forgot` | Public / signed URL | `UserAuthController@forgotPassword` |
| `POST` | `/api/auth/password/reset` | Public / signed URL | `UserAuthController@resetPassword` |
| `PUT` | `/api/auth/profile` | Customer bearer | `UserAuthController@completeProfile` |
| `POST` | `/api/auth/register` | Public / signed URL | `UserAuthController@register` |
| `POST` | `/api/auth/two-factor/challenge` | Public / signed URL | `UserAuthController@completeTwoFactorChallenge` |
| `POST` | `/api/auth/two-factor/confirm` | Customer bearer | `UserAuthController@confirmTwoFactor` |
| `POST` | `/api/auth/two-factor/disable` | Customer bearer | `UserAuthController@disableTwoFactor` |
| `POST` | `/api/auth/two-factor/recovery-codes` | Customer bearer | `UserAuthController@regenerateRecoveryCodes` |
| `POST` | `/api/auth/two-factor/setup` | Customer bearer | `UserAuthController@setupTwoFactor` |

## Customer wallet API

| Method | Endpoint | Access | Handler |
|---|---|---|---|
| `GET` | `/api/activity` | Customer bearer | `UserActivityController@index` |
| `GET` | `/api/bitcoin/deposits` | Customer bearer + ready account | `UserBitcoinDepositController@index` |
| `GET` | `/api/bitcoin/deposits/{deposit}` | Customer bearer + ready account | `UserBitcoinDepositController@show` |
| `GET` | `/api/bitcoin/payouts` | Customer bearer + ready account | `UserBitcoinPayoutController@index` |
| `POST` | `/api/bitcoin/payouts` | Customer bearer + ready account | `UserBitcoinPayoutController@store` |
| `GET` | `/api/bitcoin/payouts/{payout}` | Customer bearer + ready account | `UserBitcoinPayoutController@show` |
| `POST` | `/api/bitcoin/payouts/{payout}/authorize` | Customer bearer + ready account | `UserBitcoinPayoutController@authorize` |
| `POST` | `/api/bitcoin/payouts/{payout}/cancel` | Customer bearer + ready account | `UserBitcoinPayoutController@cancel` |
| `GET` | `/api/developer` | Customer bearer + ready account | `DeveloperAccountController@show` |
| `POST` | `/api/lightning/invoices` | Customer bearer + ready account | `UserLightningController@createInvoice` |
| `POST` | `/api/lightning/invoices/{payment}/cancel` | Customer bearer + ready account | `UserLightningController@cancelInvoice` |
| `GET` | `/api/lightning/payments` | Customer bearer + ready account | `UserLightningController@index` |
| `POST` | `/api/lightning/payments` | Customer bearer + ready account | `UserLightningController@preparePayment` |
| `GET` | `/api/lightning/payments/{payment}` | Customer bearer + ready account | `UserLightningController@show` |
| `POST` | `/api/lightning/payments/{payment}/authorize` | Customer bearer + ready account | `UserLightningController@authorizePayment` |
| `POST` | `/api/lightning/payments/{payment}/cancel` | Customer bearer + ready account | `UserLightningController@cancelPayment` |
| `POST` | `/api/lightning/payments/{payment}/refresh` | Customer bearer + ready account | `UserLightningController@refresh` |
| `GET` | `/api/mobile-money/payouts` | Customer bearer + ready account | `UserMobileMoneyController@index` |
| `GET` | `/api/mobile-money/payouts/{payout}` | Customer bearer + ready account | `UserMobileMoneyController@show` |
| `POST` | `/api/mobile-money/payouts/{payout}/authorize` | Customer bearer + ready account | `UserMobileMoneyController@authorize` |
| `POST` | `/api/mobile-money/quotes` | Customer bearer + ready account | `UserMobileMoneyController@quote` |
| `POST` | `/api/mobile-money/quotes/preview` | Customer bearer + ready account | `UserMobileMoneyController@preview` |
| `GET` | `/api/mobile-money/rates` | Customer bearer + ready account | `UserMobileMoneyController@rates` |
| `GET` | `/api/payout-corridors` | Customer bearer + ready account | `UserPayoutCorridorController@index` |
| `GET` | `/api/payouts/ng/banks` | Customer bearer + ready account | `GraphNipController@banks` |
| `POST` | `/api/payouts/ng/resolve-account` | Customer bearer + ready account | `GraphNipController@resolveAccount` |
| `GET` | `/api/payouts` | Customer bearer + ready account | `UserPayoutTransactionController@index` |
| `POST` | `/api/payouts/quotes` | Customer bearer + ready account | `UserPayoutTransactionController@quote` |
| `GET` | `/api/payouts/{payout}` | Customer bearer + ready account | `UserPayoutTransactionController@show` |
| `POST` | `/api/payouts/{payout}/authorize` | Customer bearer + ready account | `UserPayoutTransactionController@authorize` |
| `GET` | `/api/settings/transaction-limits` | Customer bearer + ready account | `CustomerTransactionLimitsController@show` |
| `GET` | `/api/transactions` | Customer bearer + ready account | `UserWalletController@transactions` |
| `GET` | `/api/wallet` | Customer bearer + ready account | `UserWalletController@show` |
| `POST` | `/api/wallet/address` | Customer bearer + ready account | `UserWalletController@address` |
| `GET` | `/api/wallet/balance` | Customer bearer + ready account | `UserWalletController@balance` |

## Multi-market local-fiat payout API

`GET /api/payout-corridors` returns only corridors that are fully executable at the time of the request. A corridor must be enabled in `middleware.markets`, have a configured currency FX rate, and intersect with a registered and enabled provider adapter. The response includes country/currency metadata, minor-unit precision, payout rail, operators, provider identifiers and the configured recipient field schema. Each corridor uses `providers` (an array) and `recipient_fields` (a schema object).

`POST /api/payouts/quotes` accepts the selected corridor and recipient details:

```json
{
  "country_code": "CM",
  "currency_code": "XAF",
  "payout_rail": "mobile_money",
  "operator": "MTN",
  "recipient_details": {
    "phone": "237670000000"
  },
  "amount_mode": "XAF",
  "amount": "10000",
  "wallet_source": "onchain"
}
```

`amount_mode` must be `BTC` or the corridor currency code. Fiat input precision is limited to the configured ISO currency minor-unit exponent. `recipient_details` is restricted to the code-owned market schema. The API requires an `Idempotency-Key` UUID and returns the immutable quote with integer minor-unit amounts and the captured BTC/USD and USD/fiat pricing snapshot.

`GET /api/payouts` supports `status`, `country_code`, `currency_code`, `payout_rail`, `per_page` (1 to 50) and `page` filters. Invalid filters return HTTP 422. The canonical payout endpoints require a customer bearer token and a ready account.

The legacy `/api/mobile-money/*` routes remain available for the Cameroon compatibility workflow. New country integrations must use the canonical `/api/payouts/*` lifecycle. See [Multi-market payout configuration](MULTI_MARKET_PAYOUTS.md) for the market and adapter onboarding process.

## Developer account and portal API

| Method | Endpoint | Access | Handler |
|---|---|---|---|
| `POST` | `/api/developer/activate` | Customer bearer + ready account | `DeveloperAccountController@activate` |
| `GET` | `/api/developer/api-keys` | Customer bearer + ready account | `DeveloperAccountController@keys` |
| `POST` | `/api/developer/api-keys` | Customer bearer + ready account | `DeveloperAccountController@createKey` |
| `DELETE` | `/api/developer/api-keys/{apiKey}` | Customer bearer + ready account | `DeveloperAccountController@deleteTestKey` |
| `POST` | `/api/developer/api-keys/{apiKey}/revoke` | Customer bearer + ready account | `DeveloperAccountController@revokeKey` |
| `POST` | `/api/developer/api-keys/{apiKey}/rotate` | Customer bearer + ready account | `DeveloperAccountController@rotateKey` |
| `GET` | `/api/developer/apps` | Customer bearer + ready account | `DeveloperAppController@index` |
| `POST` | `/api/developer/apps` | Customer bearer + ready account | `DeveloperAppController@store` |
| `GET` | `/api/developer/apps/{app}` | Customer bearer + ready account | `DeveloperAppController@show` |
| `PATCH` | `/api/developer/apps/{app}` | Customer bearer + ready account | `DeveloperAppController@update` |
| `GET` | `/api/developer/apps/{app}/keys` | Customer bearer + ready account | `DeveloperAppController@keys` |
| `POST` | `/api/developer/apps/{app}/keys` | Customer bearer + ready account | `DeveloperAppController@createKey` |
| `PATCH` | `/api/developer/apps/{app}/keys/{key}` | Customer bearer + ready account | `DeveloperAppController@updateKey` |
| `POST` | `/api/developer/apps/{app}/keys/{key}/revoke` | Customer bearer + ready account | `DeveloperAppController@revokeKey` |
| `POST` | `/api/developer/apps/{app}/keys/{key}/rotate` | Customer bearer + ready account | `DeveloperAppController@rotateKey` |
| `PATCH` | `/api/developer/apps/{app}/status` | Customer bearer + ready account | `DeveloperAppController@status` |
| `GET` | `/api/developer/apps/{app}/usage` | Customer bearer + ready account | `DeveloperAppController@usage` |
| `GET` | `/api/developer/apps/{app}/webhooks` | Customer bearer + ready account | `Framework/controller closure` |
| `POST` | `/api/developer/apps/{app}/webhooks` | Customer bearer + ready account | `Framework/controller closure` |
| `PATCH` | `/api/developer/apps/{app}/webhooks/{webhook}` | Customer bearer + ready account | `Framework/controller closure` |
| `DELETE` | `/api/developer/apps/{app}/webhooks/{webhook}` | Customer bearer + ready account | `Framework/controller closure` |
| `GET` | `/api/developer/apps/{app}/webhooks/{webhook}/deliveries` | Customer bearer + ready account | `Framework/controller closure` |
| `POST` | `/api/developer/apps/{app}/webhooks/{webhook}/deliveries/{delivery}/retry` | Customer bearer + ready account | `Framework/controller closure` |
| `POST` | `/api/developer/apps/{app}/webhooks/{webhook}/rotate-secret` | Customer bearer + ready account | `Framework/controller closure` |
| `POST` | `/api/developer/apps/{app}/webhooks/{webhook}/toggle` | Customer bearer + ready account | `Framework/controller closure` |
| `GET` | `/api/developer/compliance` | Customer bearer + ready account | `DeveloperComplianceController@show` |
| `POST` | `/api/developer/compliance/additional-information` | Customer bearer + ready account | `DeveloperComplianceController@submitAdditionalInformation` |
| `POST` | `/api/developer/compliance/applications` | Customer bearer + ready account | `DeveloperComplianceController@store` |
| `POST` | `/api/developer/compliance/documents` | Customer bearer + ready account | `DeveloperComplianceController@uploadDocument` |
| `GET` | `/api/developer/compliance/documents/{document}/download` | Customer bearer + ready account | `DeveloperComplianceController@downloadDocument` |
| `GET` | `/api/developer/scopes` | Customer bearer + ready account | `DeveloperAppController@scopes` |
| `GET` | `/api/developer/webhooks` | Customer bearer + ready account | `DeveloperWebhookController@index` |
| `POST` | `/api/developer/webhooks` | Customer bearer + ready account | `DeveloperWebhookController@store` |
| `DELETE` | `/api/developer/webhooks/{webhook}` | Customer bearer + ready account | `DeveloperWebhookController@destroy` |
| `GET` | `/api/developer/webhooks/{webhook}/deliveries` | Customer bearer + ready account | `DeveloperWebhookController@deliveries` |
| `POST` | `/api/developer/webhooks/{webhook}/rotate-secret` | Customer bearer + ready account | `DeveloperWebhookController@rotateSecret` |
| `POST` | `/api/developer/webhooks/{webhook}/toggle` | Customer bearer + ready account | `DeveloperWebhookController@toggle` |

## Versioned Developer API v1

Provider-neutral local-fiat payout routes:

| `GET` | `/api/v1/payout-corridors` | Developer key + `local_payouts:read` | `DeveloperLocalPayoutsController@corridors` |
| `GET` | `/api/v1/payouts/ng/banks` | Developer key + `local_payouts:read` | `GraphNipController@banks` |
| `POST` | `/api/v1/payouts/ng/resolve-account` | Developer key + `local_payouts:quote` | `GraphNipController@resolveAccount` |
| `POST` | `/api/v1/payouts/quotes` | Developer key + `local_payouts:quote` | `DeveloperLocalPayoutsController@quote` |
| `GET` | `/api/v1/local-payouts` | Developer key + `local_payouts:read` | `DeveloperLocalPayoutsController@index` |
| `GET` | `/api/v1/local-payouts/{payout}` | Developer key + `local_payouts:read` | `DeveloperLocalPayoutsController@show` |
| `POST` | `/api/v1/local-payouts/{payout}/authorize` | Developer key + `local_payouts:authorize` | `DeveloperLocalPayoutsController@authorize` |


| Method | Endpoint | Access | Handler |
|---|---|---|---|
| `GET` | `/api/v1/deposits` | Developer API key | `DeveloperDepositsController@index` |
| `GET` | `/api/v1/deposits/{deposit}` | Developer API key | `DeveloperDepositsController@show` |
| `GET` | `/api/v1/lightning/balance` | Developer API key | `DeveloperLightningController@balance` |
| `POST` | `/api/v1/lightning/invoices` | Developer API key | `DeveloperLightningController@createInvoice` |
| `POST` | `/api/v1/lightning/invoices/{payment}/cancel` | Developer API key | `DeveloperLightningController@cancelInvoice` |
| `GET` | `/api/v1/lightning/payments` | Developer API key | `DeveloperLightningController@index` |
| `POST` | `/api/v1/lightning/payments` | Developer API key | `DeveloperLightningController@preparePayment` |
| `GET` | `/api/v1/lightning/payments/{payment}` | Developer API key | `DeveloperLightningController@show` |
| `POST` | `/api/v1/lightning/payments/{payment}/authorize` | Developer API key | `DeveloperLightningController@authorizePayment` |
| `POST` | `/api/v1/lightning/payments/{payment}/cancel` | Developer API key | `DeveloperLightningController@cancelPayment` |
| `GET` | `/api/v1/lightning/requests/{reference}` | Developer API key | `DeveloperLightningController@requestStatus` |
| `GET` | `/api/v1/lightning/status` | Developer API key | `DeveloperLightningController@status` |
| `GET` | `/api/v1/me` | Developer API key | `DeveloperController@me` |
| `GET` | `/api/v1/mobile-money/payouts` | Developer API key | `DeveloperMobileMoneyController@index` |
| `GET` | `/api/v1/mobile-money/payouts/{payout}` | Developer API key | `DeveloperMobileMoneyController@show` |
| `POST` | `/api/v1/mobile-money/payouts/{payout}/authorize` | Developer API key | `DeveloperMobileMoneyController@authorize` |
| `POST` | `/api/v1/mobile-money/quotes` | Developer API key | `DeveloperMobileMoneyController@quote` |
| `GET` | `/api/v1/mobile-money/requests/{reference}` | Developer API key | `DeveloperMobileMoneyController@requestStatus` |
| `POST` | `/api/v1/payment-requests` | Developer API key | `DeveloperPaymentRequestsController@store` |
| `GET` | `/api/v1/payment-requests` | Developer API key | `DeveloperPaymentRequestsController@index` |
| `GET` | `/api/v1/payment-requests/{paymentRequest}` | Developer API key | `DeveloperPaymentRequestsController@show` |
| `POST` | `/api/v1/payouts` | Developer API key | `DeveloperPayoutsController@store` |
| `GET` | `/api/v1/payouts` | Developer API key | `DeveloperPayoutsController@index` |
| `GET` | `/api/v1/payouts/{payout}` | Developer API key | `DeveloperPayoutsController@show` |
| `POST` | `/api/v1/payouts/{payout}/authorize` | Developer API key | `DeveloperPayoutsController@authorize` |
| `GET` | `/api/v1/requests` | Developer API key | `DeveloperMonitoringController@requests` |
| `GET` | `/api/v1/transactions` | Developer API key | `TransactionsController@index` |
| `GET` | `/api/v1/usage` | Developer API key | `DeveloperMonitoringController@usage` |
| `GET` | `/api/v1/wallet` | Developer API key | `WalletController@show` |
| `POST` | `/api/v1/wallet/address` | Developer API key | `WalletController@receiveAddress` |
| `GET` | `/api/v1/wallet/balance` | Developer API key | `WalletController@balance` |

## Administrator API

| Method | Endpoint | Access | Handler |
|---|---|---|---|
| `GET` | `/api/admin/activity-logs` | Admin bearer (`activity_logs.read`) | `ActivityLogController@index` |
| `GET` | `/api/admin/activity-logs/{activityLog}` | Admin bearer (`activity_logs.read`) | `ActivityLogController@show` |
| `GET` | `/api/admin/compliance/countries/{country}/payout-policy` | Admin bearer (`payout_policy.read`) | `CountryPayoutCompliancePolicyController@show` |
| `PUT` | `/api/admin/compliance/countries/{country}/payout-policy` | Admin bearer (`payout_policy.manage`) | `CountryPayoutCompliancePolicyController@update` |
| `GET` | `/api/admin/compliance/payout-risk-assessments` | Admin bearer (`payout_risk.read`) | `PayoutRiskAssessmentController@index` |
| `GET` | `/api/admin/compliance/payout-risk-assessments/{assessment}` | Admin bearer (`payout_risk.read`) | `PayoutRiskAssessmentController@show` |
| `POST` | `/api/admin/compliance/payout-risk-assessments/{assessment}/decision` | Admin bearer (`payout_risk.review`) | `PayoutRiskAssessmentController@decide` |
| `GET` | `/api/admin/compliance/risk-assessments` | Admin bearer (`payout_risk.read`) | `PayoutRiskAssessmentController@index` |
| `GET` | `/api/admin/compliance/risk-assessments/{assessment}` | Admin bearer (`payout_risk.read`) | `PayoutRiskAssessmentController@show` |
| `POST` | `/api/admin/compliance/risk-assessments/{assessment}/decision` | Admin bearer (`payout_risk.review`) | `PayoutRiskAssessmentController@decide` |
| `GET` | `/api/admin/compliance/transaction-limits` | Admin bearer (`payout_policy.read`) | `TransactionLimitPolicyController@index` |
| `POST` | `/api/admin/compliance/transaction-limits` | Admin bearer (`payout_policy.manage`) | `TransactionLimitPolicyController@store` |
| `PATCH` | `/api/admin/compliance/transaction-limits/{policy}` | Admin bearer (`payout_policy.manage`) | `TransactionLimitPolicyController@update` |
| `GET` | `/api/admin/developer/compliance/applications` | Admin bearer (`developer_compliance.read`) | `DeveloperComplianceController@index` |
| `GET` | `/api/admin/developer/compliance/applications/{application}` | Admin bearer (`developer_compliance.read`) | `DeveloperComplianceController@show` |
| `POST` | `/api/admin/developer/compliance/applications/{application}/approve` | Admin bearer (`developer_compliance.review`) | `DeveloperComplianceController@approve` |
| `GET` | `/api/admin/developer/compliance/applications/{application}/documents/{document}/download` | Admin bearer (`developer_compliance.read`) | `DeveloperComplianceController@downloadDocument` |
| `POST` | `/api/admin/developer/compliance/applications/{application}/documents/{document}/review` | Admin bearer (`developer_compliance.review`) | `DeveloperComplianceController@reviewDocument` |
| `POST` | `/api/admin/developer/compliance/applications/{application}/reject` | Admin bearer (`developer_compliance.review`) | `DeveloperComplianceController@reject` |
| `POST` | `/api/admin/developer/compliance/applications/{application}/request-information` | Admin bearer (`developer_compliance.review`) | `DeveloperComplianceController@requestInformation` |
| `POST` | `/api/admin/developer/compliance/applications/{application}/start-review` | Admin bearer (`developer_compliance.review`) | `DeveloperComplianceController@startReview` |
| `GET` | `/api/admin/ip-blocks` | Admin bearer (`ip_blocks.read`) | `IpBlockController@index` |
| `POST` | `/api/admin/ip-blocks` | Admin bearer (`ip_blocks.manage`) | `IpBlockController@store` |
| `DELETE` | `/api/admin/ip-blocks/{ipBlock}` | Admin bearer (`ip_blocks.manage`) | `IpBlockController@destroy` |
| `POST` | `/api/admin/ip-blocks/{ipBlock}/toggle` | Admin bearer (`ip_blocks.manage`) | `IpBlockController@toggle` |
| `GET` | `/api/admin/kyc/applications` | Admin bearer (`kyc.read`) | `CustomerKycController@index` |
| `GET` | `/api/admin/kyc/applications/{profile}` | Admin bearer (`kyc.read`) | `CustomerKycController@show` |
| `POST` | `/api/admin/kyc/applications/{profile}/approve` | Admin bearer (`kyc.review`) | `CustomerKycController@approve` |
| `GET` | `/api/admin/kyc/applications/{profile}/documents/{document}/download` | Admin bearer (`kyc.read`) | `CustomerKycController@downloadDocument` |
| `POST` | `/api/admin/kyc/applications/{profile}/documents/{document}/review` | Admin bearer (`kyc.review`) | `CustomerKycController@reviewDocument` |
| `POST` | `/api/admin/kyc/applications/{profile}/reinstate` | Admin bearer (`kyc.review`) | `CustomerKycController@reinstate` |
| `POST` | `/api/admin/kyc/applications/{profile}/reject` | Admin bearer (`kyc.review`) | `CustomerKycController@reject` |
| `POST` | `/api/admin/kyc/applications/{profile}/request-information` | Admin bearer (`kyc.review`) | `CustomerKycController@requestInformation` |
| `POST` | `/api/admin/kyc/applications/{profile}/revoke` | Admin bearer (`kyc.review`) | `CustomerKycController@revoke` |
| `POST` | `/api/admin/kyc/applications/{profile}/start-review` | Admin bearer (`kyc.review`) | `CustomerKycController@startReview` |
| `POST` | `/api/admin/kyc/applications/{profile}/suspend` | Admin bearer (`kyc.review`) | `CustomerKycController@suspend` |
| `GET` | `/api/admin/me/permissions` | Admin bearer | `AdminRoleController@mine` |
| `GET` | `/api/admin/payment-providers` | Admin bearer (`providers.read`) | `PayoutProviderConfigurationController@index` |
| `GET` | `/api/admin/payout-markets` | Admin bearer (`providers.read`) | `PayoutMarketConfigurationController@index` |
| `PUT` | `/api/admin/payout-markets` | Admin bearer (`providers.manage`) | `PayoutMarketConfigurationController@saveMarket` |
| `PUT` | `/api/admin/payout-markets/currencies` | Admin bearer (`providers.manage`) | `PayoutMarketConfigurationController@saveCurrency` |
| `POST` | `/api/admin/payout-markets/rates` | Admin bearer (`providers.manage`) | `PayoutMarketConfigurationController@saveRate` |
| `PUT` | `/api/admin/payment-providers/{providerIdentifier}/environment` | Admin bearer (`providers.manage`) | `PayoutMarketConfigurationController@saveEnvironment` |
| `PATCH` | `/api/admin/payment-providers/{providerIdentifier}` | Admin bearer (`providers.manage`) | `PayoutProviderConfigurationController@update` |
| `GET` | `/api/admin/payout-transactions` | Admin bearer (`payouts.read`) | `PayoutTransactionController@index` |
| `GET` | `/api/admin/payout-transactions/{payout}` | Admin bearer (`payouts.read`) | `PayoutTransactionController@show` |
| `POST` | `/api/admin/payout-transactions/{payout}/provider-reference` | Admin bearer (`payouts.operate`) | `PayoutTransactionOperationsController@linkProviderReference` |
| `POST` | `/api/admin/payout-transactions/{payout}/reconcile` | Admin bearer (`payouts.operate`) | `PayoutTransactionOperationsController@reconcile` |
| `POST` | `/api/admin/payout-transactions/{payout}/release-unknown-reservation` | Admin bearer (`payouts.operate`) | `PayoutTransactionOperationsController@releaseUnknownReservation` |
| `GET` | `/api/admin/permissions` | Admin bearer (`roles.read`) | `AdminRoleController@permissions` |
| `GET` | `/api/admin/roles` | Admin bearer (`roles.read`) | `AdminRoleController@index` |
| `POST` | `/api/admin/roles` | Admin bearer (`roles.manage`) | `AdminRoleController@store` |
| `GET` | `/api/admin/roles/{role}` | Admin bearer (`roles.read`) | `AdminRoleController@show` |
| `PATCH` | `/api/admin/roles/{role}` | Admin bearer (`roles.manage`) | `AdminRoleController@update` |
| `DELETE` | `/api/admin/roles/{role}` | Admin bearer (`roles.manage`) | `AdminRoleController@destroy` |
| `GET` | `/api/admin/settings` | Admin bearer (`settings.read`) | `RuntimeSettingsController@index` |
| `PATCH` | `/api/admin/settings` | Admin bearer (`settings.manage`) | `RuntimeSettingsController@update` |
| `POST` | `/api/admin/system/diagnostics` | Admin bearer (`system.diagnostics.run`) | `SystemHealthController@diagnose` |
| `GET` | `/api/admin/system/health` | Admin bearer (`system.health.read`) | `SystemHealthController@show` |
| `GET` | `/api/admin/users` | Admin bearer (`users.read`) | `UserController@index` |
| `GET` | `/api/admin/users/{user}` | Admin bearer (`users.read`) | `UserController@show` |
| `PATCH` | `/api/admin/users/{user}/account-status` | Admin bearer (`users.manage`) | `UserController@updateAccountStatus` |
| `GET` | `/api/admin/users/{user}/roles` | Admin bearer (`roles.read`) | `AdminRoleController@userRoles` |
| `PUT` | `/api/admin/users/{user}/roles` | Admin bearer (`roles.manage`) | `AdminRoleController@syncUserRoles` |

## Payout provider configuration

The administrator provider catalogue is backed by the Middleware adapter registry and `payout_provider_configurations`.

- `GET /api/admin/payment-providers` requires `providers.read`. It returns registered adapters, enabled/default state, configured and adapter-supported country/currency/operator lists, payout rails, and safe credential-presence indicators.
- `PATCH /api/admin/payment-providers/{providerIdentifier}` requires `providers.manage`. It accepts activation, default selection, capability narrowing, and credential updates for adapters that implement `ConfigurablePayoutProvider`.

CamPay currently exposes these credential keys: `token`, `username`, `password`, and `webhook_key`.

Example:

```json
{
  "credentials": {
    "token": "REPLACE_WITH_PROVIDER_TOKEN",
    "webhook_key": "REPLACE_WITH_WEBHOOK_SIGNING_KEY"
  },
  "reason": "Configure provider credentials for the approved payout corridor."
}
```

Credential values are encrypted at rest in the provider configuration's `settings` field. API responses expose only configured/not-configured booleans and never return secret values. A field can be cleared by explicitly sending `null`. The adapter must be registered in code before it can be configured. Database capability settings can narrow, but cannot expand, the adapter's implemented countries, currencies, operators, or rails.

See [Provider integration and self-hosted configuration](PROVIDER_INTEGRATION.md) for the complete current contract and deployment gates.

## Provider webhooks

| Method | Endpoint | Access | Handler |
|---|---|---|---|
| `POST` | `/api/webhooks/{providerIdentifier}/btc-mobile-money` | Provider callback, signature/authentication handled by webhook controller | `Framework/controller closure` |

## Related implementation guides

- [Customer authentication and wallet API](USER_API.md)
- [Developer API v1](DEVELOPER_API.md)
- [Administrator API](ADMIN_API.md)
- [API route security matrix](API_ROUTE_SECURITY_MATRIX.md)
- [API testing](API_TESTING.md)
- [Lightning integration](LIGHTNING-INTEGRATION.md)
- [Provider registry](PROVIDER_INTEGRATION.md)


## Platform reporting and node operations (Phase 13)

| Method | Endpoint | Access | Purpose |
|---|---|---|---|
| `GET` | `/api/admin/dashboard` | Admin bearer + `dashboard.read` | Platform counts, payout status counts and posted ledger balances |
| `GET` | `/api/admin/ledger/balances` | Admin bearer + `ledger.read` | Journal-derived balances by account type, asset and network |
| `GET` | `/api/admin/ledger/transactions` | Admin bearer + `ledger.read` | Filtered and paginated posted global journals |
| `GET` | `/api/admin/ledger/transactions/{id}` | Admin bearer + `ledger.read` | Posted journal detail and entries |
| `GET` | `/api/admin/operations/bitcoin` | Admin bearer + `bitcoin.operations.read` | Read-only Bitcoin Core chain, network and wallet snapshot |
| `GET` | `/api/admin/operations/lightning` | Admin bearer + `lightning.operations.read` | Read-only LND node, balance and channel snapshot |

These operations endpoints are read-only. They never submit transactions, payments, payouts, or ledger mutations. See [Platform administrator API](PLATFORM_ADMIN_API.md) and [Administrator API](ADMIN_API.md).
