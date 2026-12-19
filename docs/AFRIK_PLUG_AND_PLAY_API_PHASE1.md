# AFRIK Plug-and-Play API Configuration, Phase 1

Baseline: `afrik-wallet-core(20261219-105302).zip` (reported baseline: 556 tests, 3,804 assertions).

## Included in this increment

- Provider catalogue responses now include safe adapter diagnostics when the adapter implements `PayoutProviderDiagnostics`.
- Provider catalogue responses include sandbox/production environment status, active/enabled flags, base URL, configured-setting names, and change metadata. Secret values are never returned.
- Added a permission-protected per-provider diagnostics endpoint: `GET /api/admin/payment-providers/{providerIdentifier}/diagnostics`.
- Added country market deactivation: `POST /api/admin/payout-markets/{country}/disable`. The country record is retained to preserve historical references.
- Added currency/rail deactivation: `POST /api/admin/payout-markets/{country}/currencies/{currency}/disable`. The currency record is retained.
- Added feature coverage for safe diagnostics and country deactivation.

## Important architecture findings still requiring completion

This increment is not the final plug-and-play acceptance. The following source-level constraints remain and must be resolved before N9NE integration:

1. `config/middleware.php` still declares the currently installed adapter classes and static market definitions. New adapter code must be registered through a reviewed extension mechanism, while market/corridor configuration must be database-driven.
2. `PayoutProviderRegistry` still uses `services.{provider}.enabled` as a deployment kill switch and intersects database routing with code-declared capabilities. Preserve a fail-closed emergency kill switch, but remove the requirement for routine activation to require a provider-specific `.env` switch.
3. `PayoutMarketConfigurationController::saveEnvironment` still contains a fixed settings allow-list and a Graph-specific activation branch. Replace this with adapter-declared environment schemas and required-setting validation.
4. CamPay currently reads shared provider credentials and a deployment-configured base URL. Its runtime transport must consume the selected persisted sandbox/production environment just as the Graph transport does.
5. Graph currently contains NG/NGN/NIP-specific assumptions in its adapter and account resolution. Those belong in the adapter implementation and its capability/recipient schema, not shared payout logic. They are not made generic merely by adding a market row.
6. `BtcLocalFiatQuoteService`, legacy BTC mobile-money services, risk/KYC compatibility paths, and some API routes still contain CM/XAF/CamPay-specific legacy flows. These must be separated from the canonical provider-neutral payout lifecycle without breaking historical transactions.
7. The admin portal UI has not been built in this increment. It should be implemented only after the API schema and adapter configuration contracts are finalized.

## Verification limitation

PHP syntax checks passed for the changed PHP files. The feature suite could not run in the build container because the installed PHP CLI lacks PHPUnit-required extensions `dom`, `mbstring`, and `xmlwriter`. Run the targeted test and full suite on the AFRIK development server after installation.
