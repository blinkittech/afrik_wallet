<?php

use App\Http\Controllers\Api\V1\DeveloperController;
use App\Http\Controllers\Api\V1\CustomerAuthController;
use App\Http\Controllers\Api\V1\CustomerWalletController;
use App\Http\Controllers\Api\V1\TransactionsController;
use App\Http\Controllers\Api\V1\WalletController;
use App\Http\Controllers\CamPayBtcMobileMoneyWebhookController;
use App\Http\Middleware\EnsureDeveloperApiKey;
use App\Http\Middleware\EnsureDeveloperApiScope;
use App\Http\Middleware\LogDeveloperApiRequest;
use App\Http\Controllers\Api\V1\DeveloperMonitoringController;
use App\Http\Controllers\Api\V1\DeveloperDepositsController;
use App\Http\Controllers\Api\V1\DeveloperPaymentRequestsController;
use App\Http\Controllers\Api\V1\DeveloperPayoutsController;
use App\Http\Controllers\Api\V1\DeveloperLightningController;
use App\Http\Controllers\Api\V1\DeveloperMobileMoneyController;

use Illuminate\Support\Facades\Route;


/*
|--------------------------------------------------------------------------
| Customer authentication and wallet API
|--------------------------------------------------------------------------
| Customer bearer tokens authenticate the same users that own the existing
| wallets and ledger accounts. Financial routes require verified email, a
| completed profile and enabled Google Authenticator.
*/

Route::prefix('auth')->name('api.auth.')->group(function (): void {
    Route::post('/register', [CustomerAuthController::class, 'register'])->middleware('throttle:5,1')->name('register');
    Route::post('/login', [CustomerAuthController::class, 'login'])->middleware('throttle:10,1')->name('login');
    Route::post('/two-factor/challenge', [CustomerAuthController::class, 'verifyTwoFactorChallenge'])->middleware('throttle:5,1')->name('two-factor.challenge');
    Route::get('/email/verify/{id}/{hash}', [CustomerAuthController::class, 'verifyEmail'])->middleware(['signed', 'throttle:10,1'])->name('email.verify');
    Route::post('/password/forgot', [CustomerAuthController::class, 'forgotPassword'])->middleware('throttle:5,1')->name('password.forgot');
    Route::post('/password/reset', [CustomerAuthController::class, 'resetPassword'])->middleware('throttle:5,1')->name('password.reset');

    Route::middleware('customer.token')->group(function (): void {
        Route::get('/me', [CustomerAuthController::class, 'me'])->name('me');
        Route::post('/logout', [CustomerAuthController::class, 'logout'])->name('logout');
        Route::post('/email/resend', [CustomerAuthController::class, 'resendVerification'])->middleware('throttle:3,1')->name('email.resend');
        Route::post('/profile', [CustomerAuthController::class, 'completeProfile'])->middleware('throttle:5,1')->name('profile.complete');
        Route::put('/profile', [CustomerAuthController::class, 'updateProfile'])->middleware('throttle:10,1')->name('profile.update');
        Route::put('/password', [CustomerAuthController::class, 'changePassword'])->middleware('throttle:5,1')->name('password.change');
        Route::post('/two-factor/setup', [CustomerAuthController::class, 'setupTwoFactor'])->middleware('throttle:5,1')->name('two-factor.setup');
        Route::post('/two-factor/confirm', [CustomerAuthController::class, 'confirmTwoFactor'])->middleware('throttle:5,1')->name('two-factor.confirm');
        Route::get('/two-factor/recovery-codes', [CustomerAuthController::class, 'recoveryCodes'])->name('two-factor.recovery-codes');
        Route::post('/two-factor/recovery-codes/regenerate', [CustomerAuthController::class, 'regenerateRecoveryCodes'])->middleware('throttle:5,1')->name('two-factor.recovery-codes.regenerate');
        Route::post('/two-factor/disable', [CustomerAuthController::class, 'disableTwoFactor'])->middleware('throttle:5,1')->name('two-factor.disable');

    });
});

Route::middleware(['customer.token', 'customer.ready'])
    ->prefix('customer')
    ->name('api.customer.')
    ->group(function (): void {
        Route::get('/wallet', [CustomerWalletController::class, 'show'])->name('wallet.show');
        Route::get('/wallet/balance', [CustomerWalletController::class, 'balance'])->name('wallet.balance');
        Route::post('/wallet/address', [CustomerWalletController::class, 'receiveAddress'])->middleware('throttle:5,1')->name('wallet.address');
        Route::get('/transactions', [CustomerWalletController::class, 'transactions'])->name('transactions.index');
        Route::get('/deposits', [CustomerWalletController::class, 'deposits'])->name('deposits.index');
        Route::get('/deposits/{deposit}', [CustomerWalletController::class, 'showDeposit'])->whereNumber('deposit')->name('deposits.show');
        Route::get('/transactions/{type}/{reference}', [CustomerWalletController::class, 'showTransaction'])
            ->whereIn('type', ['deposit', 'withdrawal', 'mobile_money', 'lightning_receive', 'lightning_send'])
            ->name('transactions.show');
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
    '/webhooks/campay/btc-mobile-money',
    CamPayBtcMobileMoneyWebhookController::class
)->name('webhooks.campay.btc-mobile-money');

/*
|--------------------------------------------------------------------------
| AFRIK Developer API v1
|--------------------------------------------------------------------------
|
| API keys are scoped to the currently configured Bitcoin network.
| Payout endpoints require their dedicated authorization and financial controls.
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

        Route::post('/lightning/invoices/{payment}/cancel', [DeveloperLightningController::class, 'cancelInvoice'])
            ->whereNumber('payment')
            ->middleware(EnsureDeveloperApiScope::class . ':lightning:receive');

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
