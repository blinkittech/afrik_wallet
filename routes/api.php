<?php

use App\Http\Controllers\Api\UserAuthController;
use App\Http\Controllers\Api\UserWalletController;
use App\Http\Controllers\Api\UserBitcoinDepositController;
use App\Http\Controllers\Api\UserBitcoinPayoutController;
use App\Http\Controllers\Api\UserLightningController;
use App\Http\Controllers\Api\UserMobileMoneyController;
use App\Http\Controllers\Api\UserActivityController;
use App\Http\Controllers\Api\CustomerKycController;
use App\Http\Controllers\Api\Admin\CustomerKycController as AdminCustomerKycController;
use App\Http\Controllers\Api\Admin\PayoutRiskAssessmentController;
use App\Http\Controllers\Api\Admin\PayoutProviderConfigurationController;
use App\Http\Controllers\Api\Admin\CountryPayoutCompliancePolicyController;
use App\Http\Controllers\Api\DeveloperAppController;
use App\Http\Controllers\Api\DeveloperAccountController;
use App\Http\Controllers\Api\DeveloperComplianceController;
use App\Http\Controllers\Api\DeveloperWebhookController;
use App\Http\Controllers\Api\Admin\DeveloperComplianceController as AdminDeveloperComplianceController;
use App\Http\Controllers\Api\Admin\IpBlockController as AdminIpBlockController;
use App\Http\Controllers\Api\Admin\UserController as AdminUserController;
use App\Http\Controllers\Api\Admin\ActivityLogController as AdminActivityLogController;
use App\Http\Middleware\EnsureAdminUser;
use App\Http\Middleware\AuthenticateUserApiToken;
use App\Http\Middleware\EnsureUserAccountReady;

use App\Http\Controllers\Api\V1\DeveloperController;
use App\Http\Controllers\Api\V1\TransactionsController;
use App\Http\Controllers\Api\V1\WalletController;
use App\Http\Controllers\Webhooks\FiatPayoutWebhookController;
use App\Http\Middleware\EnsureDeveloperApiKey;
use App\Http\Middleware\EnsureDeveloperApiScope;
use App\Http\Middleware\LogDeveloperApiRequest;
use App\Http\Controllers\Api\V1\DeveloperMonitoringController;
use App\Http\Controllers\Api\V1\DeveloperDepositsController;
use App\Http\Controllers\Api\V1\DeveloperPaymentRequestsController;
use App\Http\Controllers\Api\V1\DeveloperPayoutsController;
use App\Http\Controllers\Api\V1\DeveloperLightningController;
use App\Http\Controllers\Api\V1\DeveloperMobileMoneyController;
use App\Http\Controllers\Api\V1\DeveloperLocalPayoutsController;

use Illuminate\Support\Facades\Route;

use App\Http\Controllers\Api\Internal\BitcoinCollectionSessionsController;
use App\Http\Controllers\Api\Internal\BitcoinCollectionLinksController;
use App\Http\Middleware\EnsureN9neInternalRequest;


// Private N9NE-to-AFRIK collection middleware. Never expose this credential to browsers or plugins.
Route::prefix('internal/collections')
    ->middleware([EnsureN9neInternalRequest::class, 'throttle:120,1'])
    ->name('api.internal.collections.')
    ->group(function (): void {
        Route::post('/sessions', [BitcoinCollectionSessionsController::class, 'store'])->name('sessions.store');
        Route::get('/sessions/{uuid}', [BitcoinCollectionSessionsController::class, 'show'])->whereUuid('uuid')->name('sessions.show');
        Route::post('/links', [BitcoinCollectionLinksController::class, 'store'])->name('links.store');
        Route::get('/links', [BitcoinCollectionLinksController::class, 'index'])->name('links.index');
        Route::get('/links/{uuid}', [BitcoinCollectionLinksController::class, 'show'])->whereUuid('uuid')->name('links.show');
        Route::post('/links/{uuid}/disable', [BitcoinCollectionLinksController::class, 'disable'])->whereUuid('uuid')->name('links.disable');
        Route::post('/links/{uuid}/sessions', [BitcoinCollectionLinksController::class, 'createSession'])->whereUuid('uuid')->name('links.sessions.store');
    });

/*
|--------------------------------------------------------------------------
| User authentication and custodial wallet API
|--------------------------------------------------------------------------
| User identity is the UUID primary key on users. These bearer tokens are
| separate from Developer API keys and do not require a new token table.
*/
Route::prefix('auth')->name('api.auth.')->group(function (): void {
    Route::post('/register', [UserAuthController::class, 'register'])->middleware('throttle:5,1')->name('register');
    Route::post('/login', [UserAuthController::class, 'login'])->middleware('throttle:10,1')->name('login');
    Route::post('/password/forgot', [UserAuthController::class, 'forgotPassword'])->middleware('throttle:3,1')->name('password.forgot');
    Route::post('/password/reset', [UserAuthController::class, 'resetPassword'])->middleware('throttle:5,1')->name('password.reset');
    Route::get('/email/verify/{uuid}/{hash}', [UserAuthController::class, 'verifyEmail'])->whereUuid('uuid')->middleware(['signed:relative', 'throttle:6,1'])->name('email.verify');
    Route::post('/two-factor/challenge', [UserAuthController::class, 'completeTwoFactorChallenge'])->middleware('throttle:10,1')->name('two-factor.challenge');

    Route::middleware([AuthenticateUserApiToken::class, 'throttle:120,1'])->group(function (): void {
        Route::get('/me', [UserAuthController::class, 'me'])->name('me');
        Route::post('/logout', [UserAuthController::class, 'logout'])->name('logout');
        Route::post('/password/change', [UserAuthController::class, 'changePassword'])->name('password.change');
        Route::post('/email/resend', [UserAuthController::class, 'resendVerification'])->middleware('throttle:3,1')->name('email.resend');
        Route::put('/profile', [UserAuthController::class, 'completeProfile'])->name('profile.complete');
        Route::get('/kyc', [CustomerKycController::class, 'show'])->name('kyc.show');
        Route::put('/kyc/profile', [CustomerKycController::class, 'saveIdentity'])->name('kyc.profile');
        Route::post('/kyc/documents', [CustomerKycController::class, 'uploadDocument'])->name('kyc.documents.store');
        Route::post('/kyc/submit', [CustomerKycController::class, 'submit'])->name('kyc.submit');
        Route::post('/kyc/additional-information', [CustomerKycController::class, 'submitAdditionalInformation'])->name('kyc.additional-information');
        Route::post('/two-factor/setup', [UserAuthController::class, 'setupTwoFactor'])->name('two-factor.setup');
        Route::post('/two-factor/confirm', [UserAuthController::class, 'confirmTwoFactor'])->middleware('throttle:5,1')->name('two-factor.confirm');
        Route::post('/two-factor/recovery-codes', [UserAuthController::class, 'regenerateRecoveryCodes'])->middleware('throttle:5,1')->name('two-factor.recovery-codes');
        Route::post('/two-factor/disable', [UserAuthController::class, 'disableTwoFactor'])->middleware('throttle:5,1')->name('two-factor.disable');

    });
});

Route::middleware([AuthenticateUserApiToken::class, 'throttle:120,1'])->group(function (): void {
    Route::get('/activity', [UserActivityController::class, 'index']);
});

Route::middleware([AuthenticateUserApiToken::class, EnsureUserAccountReady::class, 'throttle:120,1'])->group(function (): void {
    // Customer settings and eligibility snapshots.
    Route::get('/settings/transaction-limits', [\App\Http\Controllers\Api\CustomerTransactionLimitsController::class, 'show']);

    // Custodial Bitcoin wallet and transaction history.
    Route::get('/wallet', [UserWalletController::class, 'show']);
    Route::get('/wallet/balance', [UserWalletController::class, 'balance']);
    Route::post('/wallet/address', [UserWalletController::class, 'address']);
    Route::post('/wallet/xpub', [UserWalletController::class, 'xpub'])->middleware('throttle:5,5');
    Route::get('/transactions', [UserWalletController::class, 'transactions']);
    Route::get('/bitcoin/deposits', [UserBitcoinDepositController::class, 'index']);
    Route::get('/bitcoin/deposits/{deposit}', [UserBitcoinDepositController::class, 'show'])->whereNumber('deposit');

    // Bitcoin withdrawals use a prepare, TOTP authorize, and scheduled execute lifecycle.
    Route::get('/bitcoin/payouts/fee-estimate', [UserBitcoinPayoutController::class, 'feeEstimate']);
    Route::get('/bitcoin/payouts', [UserBitcoinPayoutController::class, 'index']);
    Route::post('/bitcoin/payouts', [UserBitcoinPayoutController::class, 'store']);
    Route::get('/bitcoin/payouts/{payout}', [UserBitcoinPayoutController::class, 'show'])->whereNumber('payout');
    Route::post('/bitcoin/payouts/{payout}/authorize', [UserBitcoinPayoutController::class, 'authorize'])->whereNumber('payout');
    Route::post('/bitcoin/payouts/{payout}/cancel', [UserBitcoinPayoutController::class, 'cancel'])->whereNumber('payout');

    // Lightning receive and send workflows.
    Route::get('/lightning/payments', [UserLightningController::class, 'index']);
    Route::post('/lightning/invoices', [UserLightningController::class, 'createInvoice']);
    Route::post('/lightning/payments', [UserLightningController::class, 'preparePayment']);
    Route::get('/lightning/payments/{payment}', [UserLightningController::class, 'show'])->whereNumber('payment');
    Route::post('/lightning/payments/{payment}/authorize', [UserLightningController::class, 'authorizePayment'])->whereNumber('payment');
    Route::post('/lightning/payments/{payment}/cancel', [UserLightningController::class, 'cancelPayment'])->whereNumber('payment');
    Route::post('/lightning/payments/{payment}/refresh', [UserLightningController::class, 'refresh'])->whereNumber('payment');
    Route::post('/lightning/invoices/{payment}/cancel', [UserLightningController::class, 'cancelInvoice'])->whereNumber('payment');

    // Nigeria NIP beneficiary discovery and validation, executed by Middleware only.
    Route::get('/payouts/ng/banks', [\App\Http\Controllers\Api\GraphNipController::class, 'banks']);
    Route::post('/payouts/ng/resolve-account', [\App\Http\Controllers\Api\GraphNipController::class, 'resolveAccount'])->middleware('throttle:20,1');

    // Customer-facing payout corridor catalogue, derived from active Middleware capabilities.
    Route::get('/payout-corridors', [\App\Http\Controllers\Api\UserPayoutCorridorController::class, 'index']);

    // Canonical provider-neutral fiat payout lifecycle. Only configured corridors are accepted.
    Route::post('/payouts/quotes', [\App\Http\Controllers\Api\UserPayoutTransactionController::class, 'quote']);
    Route::get('/payouts', [\App\Http\Controllers\Api\UserPayoutTransactionController::class, 'index']);
    Route::get('/payouts/{payout}', [\App\Http\Controllers\Api\UserPayoutTransactionController::class, 'show'])->whereNumber('payout');
    Route::post('/payouts/{payout}/authorize', [\App\Http\Controllers\Api\UserPayoutTransactionController::class, 'authorize'])->whereNumber('payout');

    // Cameroon BTC-to-XAF Mobile Money workflows.
    Route::get('/mobile-money/rates', [UserMobileMoneyController::class, 'rates']);
    Route::post('/mobile-money/quotes/preview', [UserMobileMoneyController::class, 'preview']);
    Route::post('/mobile-money/quotes', [UserMobileMoneyController::class, 'quote']);
    Route::get('/mobile-money/payouts', [UserMobileMoneyController::class, 'index']);
    Route::get('/mobile-money/payouts/{payout}', [UserMobileMoneyController::class, 'show'])->whereNumber('payout');
    Route::post('/mobile-money/payouts/{payout}/authorize', [UserMobileMoneyController::class, 'authorize'])->whereNumber('payout');
});

/*
|--------------------------------------------------------------------------
| Developer account, key management, and compliance API
|--------------------------------------------------------------------------
*/
Route::middleware([AuthenticateUserApiToken::class, EnsureUserAccountReady::class, 'throttle:120,1'])
    ->prefix('developer')
    ->name('api.developer.')
    ->group(function (): void {
        Route::get('/', [DeveloperAccountController::class, 'show'])->name('show');
        Route::post('/activate', [DeveloperAccountController::class, 'activate'])->name('activate');
        Route::get('/scopes', [DeveloperAppController::class, 'scopes'])->name('scopes.index');
        Route::get('/apps', [DeveloperAppController::class, 'index'])->name('apps.index');
        Route::post('/apps', [DeveloperAppController::class, 'store'])->name('apps.store');
        Route::get('/apps/{app}', [DeveloperAppController::class, 'show'])->whereNumber('app')->name('apps.show');
        Route::patch('/apps/{app}', [DeveloperAppController::class, 'update'])->whereNumber('app')->name('apps.update');
        Route::patch('/apps/{app}/status', [DeveloperAppController::class, 'status'])->whereNumber('app')->name('apps.status');
        Route::get('/apps/{app}/usage', [DeveloperAppController::class, 'usage'])->whereNumber('app')->name('apps.usage');
        Route::get('/apps/{app}/keys', [DeveloperAppController::class, 'keys'])->whereNumber('app')->name('apps.keys.index');
        Route::get('/apps/{app}/webhooks', function (\Illuminate\Http\Request $request, int $app) { $request->merge(['app_id' => $app]); return app(DeveloperWebhookController::class)->index($request); })->whereNumber('app')->name('apps.webhooks.index');
        Route::post('/apps/{app}/webhooks', function (\Illuminate\Http\Request $request, int $app) { $request->merge(['app_id' => $app]); return app(DeveloperWebhookController::class)->store($request, app(\App\Services\Activity\ActivityLogger::class)); })->whereNumber('app')->name('apps.webhooks.store');
        Route::patch('/apps/{app}/webhooks/{webhook}', function (\Illuminate\Http\Request $request, int $app, int $webhook) { $request->merge(['app_id' => $app]); return app(DeveloperWebhookController::class)->update($request, $webhook, app(\App\Services\Activity\ActivityLogger::class)); })->whereNumber('app')->whereNumber('webhook')->name('apps.webhooks.update');
        Route::post('/apps/{app}/webhooks/{webhook}/toggle', function (\Illuminate\Http\Request $request, int $app, int $webhook) { $request->merge(['app_id' => $app]); return app(DeveloperWebhookController::class)->toggle($request, $webhook, app(\App\Services\Activity\ActivityLogger::class)); })->whereNumber('app')->whereNumber('webhook')->name('apps.webhooks.toggle');
        Route::post('/apps/{app}/webhooks/{webhook}/rotate-secret', function (\Illuminate\Http\Request $request, int $app, int $webhook) { $request->merge(['app_id' => $app]); return app(DeveloperWebhookController::class)->rotateSecret($request, $webhook, app(\App\Services\Activity\ActivityLogger::class)); })->whereNumber('app')->whereNumber('webhook')->name('apps.webhooks.rotate-secret');
        Route::get('/apps/{app}/webhooks/{webhook}/deliveries', function (\Illuminate\Http\Request $request, int $app, int $webhook) { $request->merge(['app_id' => $app]); return app(DeveloperWebhookController::class)->deliveries($request, $webhook); })->whereNumber('app')->whereNumber('webhook')->name('apps.webhooks.deliveries');
        Route::post('/apps/{app}/webhooks/{webhook}/deliveries/{delivery}/retry', function (\Illuminate\Http\Request $request, int $app, int $webhook, int $delivery) { $request->merge(['app_id' => $app]); return app(DeveloperWebhookController::class)->retryDelivery($request, $webhook, $delivery, app(\App\Services\Activity\ActivityLogger::class)); })->whereNumber('app')->whereNumber('webhook')->whereNumber('delivery')->name('apps.webhooks.deliveries.retry');
        Route::delete('/apps/{app}/webhooks/{webhook}', function (\Illuminate\Http\Request $request, int $app, int $webhook) { $request->merge(['app_id' => $app]); return app(DeveloperWebhookController::class)->destroy($request, $webhook, app(\App\Services\Activity\ActivityLogger::class)); })->whereNumber('app')->whereNumber('webhook')->name('apps.webhooks.destroy');
        Route::post('/apps/{app}/keys', [DeveloperAppController::class, 'createKey'])->whereNumber('app')->name('apps.keys.store');
        Route::patch('/apps/{app}/keys/{key}', [DeveloperAppController::class, 'updateKey'])->whereNumber('app')->whereNumber('key')->name('apps.keys.update');
        Route::post('/apps/{app}/keys/{key}/rotate', [DeveloperAppController::class, 'rotateKey'])->whereNumber('app')->whereNumber('key')->name('apps.keys.rotate');
        Route::post('/apps/{app}/keys/{key}/revoke', [DeveloperAppController::class, 'revokeKey'])->whereNumber('app')->whereNumber('key')->name('apps.keys.revoke');

        Route::get('/api-keys', [DeveloperAccountController::class, 'keys'])->name('api-keys.index');
        Route::post('/api-keys', [DeveloperAccountController::class, 'createKey'])->name('api-keys.store');
        Route::post('/api-keys/{apiKey}/rotate', [DeveloperAccountController::class, 'rotateKey'])->whereNumber('apiKey')->name('api-keys.rotate');
        Route::post('/api-keys/{apiKey}/revoke', [DeveloperAccountController::class, 'revokeKey'])->whereNumber('apiKey')->name('api-keys.revoke');
        Route::delete('/api-keys/{apiKey}', [DeveloperAccountController::class, 'deleteTestKey'])->whereNumber('apiKey')->name('api-keys.destroy');

        Route::get('/webhooks', [DeveloperWebhookController::class, 'index'])->name('webhooks.index');
        Route::post('/webhooks', [DeveloperWebhookController::class, 'store'])->name('webhooks.store');
        Route::post('/webhooks/{webhook}/toggle', [DeveloperWebhookController::class, 'toggle'])->whereNumber('webhook')->name('webhooks.toggle');
        Route::post('/webhooks/{webhook}/rotate-secret', [DeveloperWebhookController::class, 'rotateSecret'])->whereNumber('webhook')->name('webhooks.rotate-secret');
        Route::get('/webhooks/{webhook}/deliveries', [DeveloperWebhookController::class, 'deliveries'])->whereNumber('webhook')->name('webhooks.deliveries');
        Route::delete('/webhooks/{webhook}', [DeveloperWebhookController::class, 'destroy'])->whereNumber('webhook')->name('webhooks.destroy');

        Route::get('/compliance', [DeveloperComplianceController::class, 'show'])->name('compliance.show');
        Route::post('/compliance/applications', [DeveloperComplianceController::class, 'store'])->name('compliance.applications.store');
        Route::post('/compliance/additional-information', [DeveloperComplianceController::class, 'submitAdditionalInformation'])->name('compliance.additional-information');
        Route::post('/compliance/documents', [DeveloperComplianceController::class, 'uploadDocument'])->name('compliance.documents.store');
        Route::get('/compliance/documents/{document}/download', [DeveloperComplianceController::class, 'downloadDocument'])->whereNumber('document')->name('compliance.documents.download');
    });

/*
|--------------------------------------------------------------------------
| Administrator API
|--------------------------------------------------------------------------
| Administrator access is an additional capability on the existing User
| identity. It does not replace user authentication or Developer API keys.
*/

Route::middleware([AuthenticateUserApiToken::class, EnsureUserAccountReady::class, EnsureAdminUser::class, 'throttle:120,1'])
    ->prefix('admin')
    ->name('api.admin.')
    ->group(function (): void {
        Route::get('/me/permissions', [\App\Http\Controllers\Api\Admin\AdminRoleController::class, 'mine'])->name('me.permissions');
        Route::get('/dashboard', [\App\Http\Controllers\Api\Admin\PlatformReportingController::class, 'overview'])->middleware('admin.permission:dashboard.read')->name('dashboard');
        Route::get('/ledger/balances', [\App\Http\Controllers\Api\Admin\PlatformReportingController::class, 'balances'])->middleware('admin.permission:ledger.read')->name('ledger.balances');
        Route::get('/ledger/transactions', [\App\Http\Controllers\Api\Admin\PlatformReportingController::class, 'transactions'])->middleware('admin.permission:ledger.read')->name('ledger.transactions.index');
        Route::get('/ledger/transactions/{ledgerTransaction}', [\App\Http\Controllers\Api\Admin\PlatformReportingController::class, 'show'])->whereNumber('ledgerTransaction')->middleware('admin.permission:ledger.read')->name('ledger.transactions.show');
        Route::get('/operations/bitcoin', [\App\Http\Controllers\Api\Admin\BitcoinOperationsController::class, 'show'])->middleware('admin.permission:bitcoin.operations.read')->name('operations.bitcoin');
        Route::get('/operations/lightning', [\App\Http\Controllers\Api\Admin\LightningOperationsController::class, 'show'])->middleware('admin.permission:lightning.operations.read')->name('operations.lightning');
        Route::get('/bitcoin-collections/review', [\App\Http\Controllers\Api\Admin\BitcoinCollectionReviewController::class, 'index'])->middleware('admin.permission:bitcoin_collections.read')->name('bitcoin-collections.review.index');
        Route::post('/bitcoin-collections/{uuid}/approve-late-payment', [\App\Http\Controllers\Api\Admin\BitcoinCollectionReviewController::class, 'approve'])->whereUuid('uuid')->middleware(['admin.permission:bitcoin_collections.review', 'throttle:10,1'])->name('bitcoin-collections.review.approve');
        Route::get('/permissions', [\App\Http\Controllers\Api\Admin\AdminRoleController::class, 'permissions'])->middleware('admin.permission:roles.read')->name('permissions.index');
        Route::get('/roles', [\App\Http\Controllers\Api\Admin\AdminRoleController::class, 'index'])->middleware('admin.permission:roles.read')->name('roles.index');
        Route::get('/roles/{role}', [\App\Http\Controllers\Api\Admin\AdminRoleController::class, 'show'])->middleware('admin.permission:roles.read')->name('roles.show');
        Route::post('/roles', [\App\Http\Controllers\Api\Admin\AdminRoleController::class, 'store'])->middleware('admin.permission:roles.manage')->name('roles.store');
        Route::patch('/roles/{role}', [\App\Http\Controllers\Api\Admin\AdminRoleController::class, 'update'])->middleware('admin.permission:roles.manage')->name('roles.update');
        Route::delete('/roles/{role}', [\App\Http\Controllers\Api\Admin\AdminRoleController::class, 'destroy'])->middleware('admin.permission:roles.manage')->name('roles.destroy');
        Route::get('/users/{user}/roles', [\App\Http\Controllers\Api\Admin\AdminRoleController::class, 'userRoles'])->whereUuid('user')->middleware('admin.permission:roles.read')->name('users.roles.show');
        Route::put('/users/{user}/roles', [\App\Http\Controllers\Api\Admin\AdminRoleController::class, 'syncUserRoles'])->whereUuid('user')->middleware('admin.permission:roles.manage')->name('users.roles.sync');

        Route::middleware('admin.permission:users.read')->group(function (): void {
            Route::get('/users', [AdminUserController::class, 'index'])->name('users.index');
            Route::get('/users/{user}', [AdminUserController::class, 'show'])->whereUuid('user')->name('users.show');
        });
        Route::patch('/users/{user}/account-status', [AdminUserController::class, 'updateAccountStatus'])
            ->whereUuid('user')->middleware(['admin.permission:users.manage', 'throttle:10,1'])->name('users.account-status');

        Route::middleware('admin.permission:payouts.read')->group(function (): void {
            Route::get('/payout-transactions', [\App\Http\Controllers\Api\Admin\PayoutTransactionController::class, 'index'])->name('payout-transactions.index');
            Route::get('/payout-transactions/{payout}', [\App\Http\Controllers\Api\Admin\PayoutTransactionController::class, 'show'])->whereNumber('payout')->name('payout-transactions.show');
        });
        Route::middleware('admin.permission:payouts.operate')->group(function (): void {
            Route::post('/payout-transactions/{payout}/provider-reference', [\App\Http\Controllers\Api\Admin\PayoutTransactionOperationsController::class, 'linkProviderReference'])->whereNumber('payout')->middleware('throttle:10,1')->name('payout-transactions.provider-reference');
            Route::post('/payout-transactions/{payout}/release-unknown-reservation', [\App\Http\Controllers\Api\Admin\PayoutTransactionOperationsController::class, 'releaseUnknownReservation'])->whereNumber('payout')->middleware('throttle:5,1')->name('payout-transactions.release-unknown-reservation');
            Route::post('/payout-transactions/{payout}/reconcile', [\App\Http\Controllers\Api\Admin\PayoutTransactionOperationsController::class, 'reconcile'])->whereNumber('payout')->middleware('throttle:10,1')->name('payout-transactions.reconcile');
        });

        Route::get('/payment-providers', [PayoutProviderConfigurationController::class, 'index'])->middleware('admin.permission:providers.read')->name('payment-providers.index');
        Route::post('/payment-providers', [PayoutProviderConfigurationController::class, 'store'])->middleware(['admin.permission:providers.manage', 'throttle:10,1'])->name('payment-providers.store');
        Route::get('/payment-providers/{providerIdentifier}/diagnostics', [PayoutProviderConfigurationController::class, 'diagnostics'])->where('providerIdentifier', '[a-z0-9_-]+')->middleware('admin.permission:providers.read')->name('payment-providers.diagnostics');
        Route::patch('/payment-providers/{providerIdentifier}', [PayoutProviderConfigurationController::class, 'update'])->where('providerIdentifier', '[a-z0-9_-]+')->middleware('admin.permission:providers.manage')->name('payment-providers.update');

        Route::get('/developer-environments', [\App\Http\Controllers\Api\Admin\DeveloperEnvironmentConfigurationController::class, 'index'])->middleware('admin.permission:developer_environments.read')->name('developer-environments.index');
        Route::put('/developer-environments/{environment}', [\App\Http\Controllers\Api\Admin\DeveloperEnvironmentConfigurationController::class, 'update'])->where('environment', 'sandbox|live')->middleware(['admin.permission:developer_environments.manage', 'throttle:10,1'])->name('developer-environments.update');
        Route::post('/developer-environments/{environment}/test', [\App\Http\Controllers\Api\Admin\DeveloperEnvironmentConfigurationController::class, 'test'])->where('environment', 'sandbox|live')->middleware(['admin.permission:developer_environments.manage', 'throttle:5,1'])->name('developer-environments.test');

        Route::get('/payout-markets', [\App\Http\Controllers\Api\Admin\PayoutMarketConfigurationController::class, 'index'])->middleware('admin.permission:providers.read')->name('payout-markets.index');
        Route::put('/payout-markets', [\App\Http\Controllers\Api\Admin\PayoutMarketConfigurationController::class, 'saveMarket'])->middleware('admin.permission:providers.manage')->name('payout-markets.save');
        Route::post('/payout-markets/{country}/disable', [\App\Http\Controllers\Api\Admin\PayoutMarketConfigurationController::class, 'disableMarket'])->where('country', '[A-Za-z]{2}')->middleware('admin.permission:providers.manage')->name('payout-markets.disable');
        Route::put('/payout-markets/currencies', [\App\Http\Controllers\Api\Admin\PayoutMarketConfigurationController::class, 'saveCurrency'])->middleware('admin.permission:providers.manage')->name('payout-markets.currencies.save');
        Route::post('/payout-markets/{country}/currencies/{currency}/disable', [\App\Http\Controllers\Api\Admin\PayoutMarketConfigurationController::class, 'disableCurrency'])->where('country', '[A-Za-z]{2}')->whereNumber('currency')->middleware('admin.permission:providers.manage')->name('payout-markets.currencies.disable');
        Route::post('/payout-markets/rates', [\App\Http\Controllers\Api\Admin\PayoutMarketConfigurationController::class, 'saveRate'])->middleware('admin.permission:providers.manage')->name('payout-markets.rates.save');
        Route::put('/payment-providers/{providerIdentifier}/environment', [\App\Http\Controllers\Api\Admin\PayoutMarketConfigurationController::class, 'saveEnvironment'])->where('providerIdentifier', '[a-z0-9_-]+')->middleware('admin.permission:providers.manage')->name('payment-providers.environment.save');
        Route::post('/payment-providers/{providerIdentifier}/environment/test', [\App\Http\Controllers\Api\Admin\PayoutMarketConfigurationController::class, 'testEnvironment'])->where('providerIdentifier', '[a-z0-9_-]+')->middleware(['admin.permission:providers.manage', 'throttle:30,1'])->name('payment-providers.environment.test');

        Route::get('/settings', [\App\Http\Controllers\Api\Admin\RuntimeSettingsController::class, 'index'])->middleware('admin.permission:settings.read')->name('settings.index');
        Route::patch('/settings', [\App\Http\Controllers\Api\Admin\RuntimeSettingsController::class, 'update'])->middleware(['admin.permission:settings.manage', 'throttle:10,1'])->name('settings.update');

        Route::get('/system/health', [\App\Http\Controllers\Api\Admin\SystemHealthController::class, 'show'])->middleware('admin.permission:system.health.read')->name('system.health');
        Route::post('/system/diagnostics', [\App\Http\Controllers\Api\Admin\SystemHealthController::class, 'diagnose'])->middleware(['admin.permission:system.diagnostics.run', 'throttle:5,1'])->name('system.diagnostics');

        Route::get('/compliance/market-risk-policies', [\App\Http\Controllers\Api\Admin\PayoutMarketRiskPolicyController::class, 'index'])->middleware('admin.permission:payout_policy.read')->name('compliance.market-risk-policies.index');
        Route::get('/compliance/markets/{country}/{currency}/risk-policy', [\App\Http\Controllers\Api\Admin\PayoutMarketRiskPolicyController::class, 'show'])->where('country', '[A-Za-z]{2}')->where('currency', '[A-Za-z0-9_]{2,8}')->middleware('admin.permission:payout_policy.read')->name('compliance.market-risk-policy.show');
        Route::put('/compliance/markets/{country}/{currency}/risk-policy', [\App\Http\Controllers\Api\Admin\PayoutMarketRiskPolicyController::class, 'update'])->where('country', '[A-Za-z]{2}')->where('currency', '[A-Za-z0-9_]{2,8}')->middleware('admin.permission:payout_policy.manage')->name('compliance.market-risk-policy.update');

        Route::get('/compliance/transaction-limits', [\App\Http\Controllers\Api\Admin\TransactionLimitPolicyController::class, 'index'])->middleware('admin.permission:payout_policy.read')->name('compliance.transaction-limits.index');
        Route::post('/compliance/transaction-limits', [\App\Http\Controllers\Api\Admin\TransactionLimitPolicyController::class, 'store'])->middleware('admin.permission:payout_policy.manage')->name('compliance.transaction-limits.store');
        Route::patch('/compliance/transaction-limits/{policy}', [\App\Http\Controllers\Api\Admin\TransactionLimitPolicyController::class, 'update'])->whereNumber('policy')->middleware('admin.permission:payout_policy.manage')->name('compliance.transaction-limits.update');

        Route::get('/compliance/countries/{country}/payout-policy', [CountryPayoutCompliancePolicyController::class, 'show'])->where('country', '[A-Za-z]{2}')->middleware('admin.permission:payout_policy.read')->name('compliance.country-payout-policy.show');
        Route::put('/compliance/countries/{country}/payout-policy', [CountryPayoutCompliancePolicyController::class, 'update'])->where('country', '[A-Za-z]{2}')->middleware('admin.permission:payout_policy.manage')->name('compliance.country-payout-policy.update');

        Route::get('/compliance/payout-risk-assessments', [PayoutRiskAssessmentController::class, 'index'])->middleware('admin.permission:payout_risk.read')->name('compliance.payout-risk.index');
        Route::get('/compliance/payout-risk-assessments/{assessment}', [PayoutRiskAssessmentController::class, 'show'])->whereNumber('assessment')->middleware('admin.permission:payout_risk.read')->name('compliance.payout-risk.show');
        Route::post('/compliance/payout-risk-assessments/{assessment}/decision', [PayoutRiskAssessmentController::class, 'decide'])->whereNumber('assessment')->middleware('admin.permission:payout_risk.review')->name('compliance.payout-risk.decide');

        Route::get('/compliance/risk-assessments', [PayoutRiskAssessmentController::class, 'index'])->middleware('admin.permission:payout_risk.read')->name('compliance.risk.index');
        Route::get('/compliance/risk-assessments/{assessment}', [PayoutRiskAssessmentController::class, 'show'])->whereNumber('assessment')->middleware('admin.permission:payout_risk.read')->name('compliance.risk.show');
        Route::post('/compliance/risk-assessments/{assessment}/decision', [PayoutRiskAssessmentController::class, 'decide'])->whereNumber('assessment')->middleware('admin.permission:payout_risk.review')->name('compliance.risk.decide');

        Route::middleware('admin.permission:kyc.read')->group(function (): void {
            Route::get('/kyc/applications', [AdminCustomerKycController::class, 'index'])->name('kyc.index');
            Route::get('/kyc/applications/{profile}', [AdminCustomerKycController::class, 'show'])->whereNumber('profile')->name('kyc.show');
            Route::get('/kyc/applications/{profile}/documents/{document}/download', [AdminCustomerKycController::class, 'downloadDocument'])->whereNumber('profile')->whereNumber('document')->name('kyc.documents.download');
        });
        Route::middleware('admin.permission:kyc.review')->group(function (): void {
            Route::post('/kyc/applications/{profile}/start-review', [AdminCustomerKycController::class, 'startReview'])->whereNumber('profile')->name('kyc.start-review');
            Route::post('/kyc/applications/{profile}/request-information', [AdminCustomerKycController::class, 'requestInformation'])->whereNumber('profile')->name('kyc.request-information');
            Route::post('/kyc/applications/{profile}/approve', [AdminCustomerKycController::class, 'approve'])->whereNumber('profile')->name('kyc.approve');
            Route::post('/kyc/applications/{profile}/reject', [AdminCustomerKycController::class, 'reject'])->whereNumber('profile')->name('kyc.reject');
            Route::post('/kyc/applications/{profile}/suspend', [AdminCustomerKycController::class, 'suspend'])->whereNumber('profile')->name('kyc.suspend');
            Route::post('/kyc/applications/{profile}/reinstate', [AdminCustomerKycController::class, 'reinstate'])->whereNumber('profile')->name('kyc.reinstate');
            Route::post('/kyc/applications/{profile}/revoke', [AdminCustomerKycController::class, 'revoke'])->whereNumber('profile')->name('kyc.revoke');
            Route::post('/kyc/applications/{profile}/documents/{document}/review', [AdminCustomerKycController::class, 'reviewDocument'])->whereNumber('profile')->whereNumber('document')->name('kyc.documents.review');
        });

        Route::get('/activity-logs', [AdminActivityLogController::class, 'index'])->middleware('admin.permission:activity_logs.read')->name('activity-logs.index');
        Route::get('/activity-logs/{activityLog}', [AdminActivityLogController::class, 'show'])->whereNumber('activityLog')->middleware('admin.permission:activity_logs.read')->name('activity-logs.show');

        Route::middleware('admin.permission:developer_compliance.read')->group(function (): void {
            Route::get('/developer/compliance/applications', [AdminDeveloperComplianceController::class, 'index'])->name('developer.compliance.index');
            Route::get('/developer/compliance/applications/{application}', [AdminDeveloperComplianceController::class, 'show'])->whereNumber('application')->name('developer.compliance.show');
            Route::get('/developer/compliance/applications/{application}/documents/{document}/download', [AdminDeveloperComplianceController::class, 'downloadDocument'])->whereNumber('application')->whereNumber('document')->name('developer.compliance.documents.download');
        });
        Route::middleware('admin.permission:developer_compliance.review')->group(function (): void {
            Route::post('/developer/compliance/applications/{application}/start-review', [AdminDeveloperComplianceController::class, 'startReview'])->whereNumber('application')->name('developer.compliance.start-review');
            Route::post('/developer/compliance/applications/{application}/request-information', [AdminDeveloperComplianceController::class, 'requestInformation'])->whereNumber('application')->name('developer.compliance.request-information');
            Route::post('/developer/compliance/applications/{application}/approve', [AdminDeveloperComplianceController::class, 'approve'])->whereNumber('application')->name('developer.compliance.approve');
            Route::post('/developer/compliance/applications/{application}/reject', [AdminDeveloperComplianceController::class, 'reject'])->whereNumber('application')->name('developer.compliance.reject');
            Route::post('/developer/compliance/applications/{application}/documents/{document}/review', [AdminDeveloperComplianceController::class, 'reviewDocument'])->whereNumber('application')->whereNumber('document')->name('developer.compliance.documents.review');
        });

        Route::get('/ip-blocks', [AdminIpBlockController::class, 'index'])->middleware('admin.permission:ip_blocks.read')->name('ip-blocks.index');
        Route::post('/ip-blocks', [AdminIpBlockController::class, 'store'])->middleware('admin.permission:ip_blocks.manage')->name('ip-blocks.store');
        Route::post('/ip-blocks/{ipBlock}/toggle', [AdminIpBlockController::class, 'toggle'])->whereNumber('ipBlock')->middleware('admin.permission:ip_blocks.manage')->name('ip-blocks.toggle');
        Route::delete('/ip-blocks/{ipBlock}', [AdminIpBlockController::class, 'destroy'])->whereNumber('ipBlock')->middleware('admin.permission:ip_blocks.manage')->name('ip-blocks.destroy');
    });

/*
|--------------------------------------------------------------------------
| Provider webhooks
|--------------------------------------------------------------------------
|
| Provider callbacks remain public endpoints and retain their own
| provider-level verification logic.
|
*/

Route::post(
    '/webhooks/{providerIdentifier}/btc-mobile-money',
    FiatPayoutWebhookController::class
)->where('providerIdentifier', '[a-z0-9_-]+')
  ->middleware('throttle:300,1')
  ->name('webhooks.fiat-payouts.btc-mobile-money');

/*
|--------------------------------------------------------------------------
| AFRIK Developer API v1
|--------------------------------------------------------------------------
|
| API keys are scoped to the currently configured Bitcoin network.
| Financial operations remain subject to explicit scopes, compliance gates,
| authorization checks, payout controls, and scheduled reconciliation.
|
*/

Route::prefix('v1')
    ->middleware([
        EnsureDeveloperApiKey::class,
        LogDeveloperApiRequest::class,
    ])
    ->name('api.v1.')
    ->group(function (): void {
        Route::get('/me', [DeveloperController::class, 'me']);

        Route::get('/wallet', [WalletController::class, 'show'])
            ->middleware(EnsureDeveloperApiScope::class . ':wallet:read');

        Route::get('/wallet/balance', [WalletController::class, 'balance'])
            ->middleware(EnsureDeveloperApiScope::class . ':wallet:read');

        Route::post('/wallet/address', [WalletController::class, 'receiveAddress'])
            ->middleware(EnsureDeveloperApiScope::class . ':wallet:receive');

        Route::get('/transactions', [TransactionsController::class, 'index'])
            ->middleware(EnsureDeveloperApiScope::class . ':transactions:read');

        Route::get('/deposits', [
            DeveloperDepositsController::class,
            'index',
        ])->middleware(EnsureDeveloperApiScope::class . ':deposits:read');

        Route::get('/deposits/{deposit}', [
            DeveloperDepositsController::class,
            'show',
        ])
            ->whereNumber('deposit')
            ->middleware(EnsureDeveloperApiScope::class . ':deposits:read');


            // Request
        Route::get('/requests', [
            DeveloperMonitoringController::class,
            'requests',
        ])->middleware(EnsureDeveloperApiScope::class . ':requests:read');

        Route::get('/usage', [
            DeveloperMonitoringController::class,
            'usage',
        ])->middleware(EnsureDeveloperApiScope::class . ':usage:read');

        // Developer Payment Requests

        Route::post('/payment-requests', [
            DeveloperPaymentRequestsController::class,
            'store',
        ])->middleware(
            EnsureDeveloperApiScope::class . ':payment_requests:write'
        );

        Route::get('/payment-requests', [
            DeveloperPaymentRequestsController::class,
            'index',
        ])->middleware(
            EnsureDeveloperApiScope::class . ':payment_requests:read'
        );

        Route::get('/payment-requests/{paymentRequest}', [
            DeveloperPaymentRequestsController::class,
            'show',
        ])
            ->whereUuid('paymentRequest')
            ->middleware(
                EnsureDeveloperApiScope::class . ':payment_requests:read'
            );
        // Developer Bitcoin Payouts

        Route::post('/payouts', [
            DeveloperPayoutsController::class,
            'store',
        ])->middleware(
            EnsureDeveloperApiScope::class . ':payouts:write'
        );

        Route::get('/payouts', [
            DeveloperPayoutsController::class,
            'index',
        ])->middleware(
            EnsureDeveloperApiScope::class . ':payouts:read'
        );

        Route::get('/payouts/{payout}', [
            DeveloperPayoutsController::class,
            'show',
        ])
            ->whereNumber('payout')
            ->middleware(
                EnsureDeveloperApiScope::class . ':payouts:read'
            );

        Route::post('/payouts/{payout}/authorize', [
            DeveloperPayoutsController::class,
            'authorize',
        ])
            ->whereNumber('payout')
            ->middleware(
                EnsureDeveloperApiScope::class . ':payouts:write'
            );

        // Lightning wallet and payment operations. Outgoing payments are
        // prepared first and require a separate Google Authenticator step.
        Route::get('/lightning/status', [DeveloperLightningController::class, 'status'])
            ->middleware(EnsureDeveloperApiScope::class . ':lightning:read');

        Route::get('/lightning/balance', [DeveloperLightningController::class, 'balance'])
            ->middleware(EnsureDeveloperApiScope::class . ':lightning:read');

        Route::post('/lightning/invoices', [DeveloperLightningController::class, 'createInvoice'])
            ->middleware(EnsureDeveloperApiScope::class . ':lightning:receive');

        Route::get('/lightning/payments', [DeveloperLightningController::class, 'index'])
            ->middleware(EnsureDeveloperApiScope::class . ':lightning:read');

        Route::get('/lightning/requests/{reference}', [DeveloperLightningController::class, 'requestStatus'])
            ->whereUuid('reference')
            ->middleware(EnsureDeveloperApiScope::class . ':lightning:read');

        Route::get('/lightning/payments/{payment}', [DeveloperLightningController::class, 'show'])
            ->whereNumber('payment')
            ->middleware(EnsureDeveloperApiScope::class . ':lightning:read');

        Route::post('/lightning/payments', [DeveloperLightningController::class, 'preparePayment'])
            ->middleware(EnsureDeveloperApiScope::class . ':lightning:pay');

        Route::post('/lightning/payments/{payment}/authorize', [DeveloperLightningController::class, 'authorizePayment'])
            ->whereNumber('payment')
            ->middleware(EnsureDeveloperApiScope::class . ':lightning:pay');

        Route::post('/lightning/payments/{payment}/cancel', [DeveloperLightningController::class, 'cancelPayment'])
            ->whereNumber('payment')
            ->middleware(EnsureDeveloperApiScope::class . ':lightning:pay');

        Route::post('/lightning/invoices/{payment}/cancel', [DeveloperLightningController::class, 'cancelInvoice'])
            ->whereNumber('payment')
            ->middleware(EnsureDeveloperApiScope::class . ':lightning:receive');

        // Provider-neutral local-fiat payouts. These routes are isolated by developer app/key metadata.
        Route::get('/payout-corridors', [DeveloperLocalPayoutsController::class, 'corridors'])
            ->middleware(EnsureDeveloperApiScope::class . ':local_payouts:read');
        Route::get('/payouts/ng/banks', [\App\Http\Controllers\Api\GraphNipController::class, 'banks'])
            ->middleware(EnsureDeveloperApiScope::class . ':local_payouts:read');
        Route::post('/payouts/ng/resolve-account', [\App\Http\Controllers\Api\GraphNipController::class, 'resolveAccount'])
            ->middleware([EnsureDeveloperApiScope::class . ':local_payouts:quote', 'throttle:20,1']);
        Route::post('/payouts/quotes', [DeveloperLocalPayoutsController::class, 'quote'])
            ->middleware(EnsureDeveloperApiScope::class . ':local_payouts:quote');
        Route::get('/local-payouts', [DeveloperLocalPayoutsController::class, 'index'])
            ->middleware(EnsureDeveloperApiScope::class . ':local_payouts:read');
        Route::get('/local-payouts/{payout}', [DeveloperLocalPayoutsController::class, 'show'])
            ->whereNumber('payout')->middleware(EnsureDeveloperApiScope::class . ':local_payouts:read');
        Route::post('/local-payouts/{payout}/authorize', [DeveloperLocalPayoutsController::class, 'authorize'])
            ->whereNumber('payout')->middleware(EnsureDeveloperApiScope::class . ':local_payouts:authorize');

        // Cameroon BTC-to-XAF Mobile Money payouts. Only internal wallet
        // funding is exposed through the Developer API in this release.
        Route::post('/mobile-money/quotes', [DeveloperMobileMoneyController::class, 'quote'])
            ->middleware(EnsureDeveloperApiScope::class . ':mobile_money:quote');

        Route::get('/mobile-money/requests/{reference}', [DeveloperMobileMoneyController::class, 'requestStatus'])
            ->whereUuid('reference')
            ->middleware(EnsureDeveloperApiScope::class . ':mobile_money:read');

        Route::get('/mobile-money/payouts', [DeveloperMobileMoneyController::class, 'index'])
            ->middleware(EnsureDeveloperApiScope::class . ':mobile_money:read');

        Route::get('/mobile-money/payouts/{payout}', [DeveloperMobileMoneyController::class, 'show'])
            ->whereNumber('payout')
            ->middleware(EnsureDeveloperApiScope::class . ':mobile_money:read');

        Route::post('/mobile-money/payouts/{payout}/authorize', [DeveloperMobileMoneyController::class, 'authorize'])
            ->whereNumber('payout')
            ->middleware(EnsureDeveloperApiScope::class . ':mobile_money:authorize');
    });
