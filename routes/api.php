<?php

use App\Http\Controllers\Api\V1\DeveloperController;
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
