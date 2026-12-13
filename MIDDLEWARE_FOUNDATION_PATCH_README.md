# Afrik Middleware Foundation Patch

## Scope

This patch introduces the first Middleware/Core integration boundary while preserving the existing payout implementation.

### Added

- `App\\Middleware\\Contracts\\Providers\\PayoutProvider`, a Middleware-facing provider contract that remains compatible with the existing provider interface.
- `App\\Middleware\\Providers\\Adapters\\CamPay\\CamPayPayoutAdapter`, a thin adapter that delegates to the existing CamPay implementation and preserves webhook verification and response normalization.
- `App\\Middleware\\Providers\\Registry\\PayoutProviderRegistry`, a Middleware facade over the existing provider registry. There remains one provider catalogue and one source of provider enablement.
- `App\\Middleware\\Capabilities\\CameroonPayoutCapabilities`, exposing the initial CM/XAF/MTN/ORANGE market capability catalogue.
- `config/middleware.php`, containing initial market defaults. Provider credentials and provider enablement remain in `config/services.php`.
- `App\\Core\\Contracts\\Payments\\PayoutSettlementGateway` and `App\\Core\\Payments\\Adapters\\CorePayoutSettlementAdapter`, exposing the existing audited settlement service through a Core contract.
- `App\\Middleware\\Contracts\\Payments\\PayoutSettlement`, the Middleware-facing settlement boundary.
- A focused feature-level unit test for market capabilities, provider resolution and Core contract bindings.

### Existing behaviour preserved

- Existing payout services continue to consume `App\\Services\\Providers\\FiatPayoutProvider` and the existing provider registry.
- The existing CamPay API implementation remains in `app/Services/Providers/CamPayProvider.php`.
- The existing settlement implementation remains the sole owner of BTC payout debit, settlement and refund ledger operations.
- No migrations, payout flags, credentials, routes or production settings are changed.
- CamPay remains the only registered provider. No Tranzak implementation is registered or enabled.

## Apply on the VPS

1. Upload and extract this patch from the project root. Review the file list before extraction.
2. Ensure the archive does not overwrite local modifications. The only existing application file changed by this patch is `app/Providers/AppServiceProvider.php`.
3. Run:

```bash
php artisan optimize:clear
php artisan test --filter=MiddlewareFoundationTest
```

4. Then run the existing provider-focused tests:

```bash
php artisan test --filter=Providers
```

5. Confirm the test environment still targets `afrik_wallet_test` before any broader test run. Do not run tests against the production database.

## Notes

The source archive did not include `vendor/`, so the patch was checked with PHP syntax linting only in the preparation environment. PHPUnit results must be obtained on the VPS and reviewed before proceeding.
