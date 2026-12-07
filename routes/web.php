<?php

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\EmailVerificationController;
use App\Http\Controllers\Auth\ProfileCompletionController;
use App\Http\Controllers\Auth\RecoveryCodesController;
use App\Http\Controllers\Auth\RegistrationController;
use App\Http\Controllers\Auth\TwoFactorChallengeController;
use App\Http\Controllers\Auth\TwoFactorSetupController;
use App\Http\Controllers\BitcoinDepositController;
// use App\Http\Controllers\Web\BitcoinDashboardController;

use App\Http\Controllers\Admin\BitcoinOverviewController as AdminBitcoinOverviewController;
use App\Http\Controllers\Admin\BitcoinPayoutController as AdminBitcoinPayoutController;
use App\Http\Controllers\Admin\BitcoinDepositController as AdminBitcoinDepositController;
use App\Http\Controllers\Admin\UserController as AdminUserController;
use App\Http\Controllers\Admin\ActivityLogController as AdminActivityLogController;
use App\Http\Controllers\Admin\DeveloperComplianceController as AdminDeveloperComplianceController;

use App\Http\Controllers\BitcoinPayoutController;
// use App\Http\Controllers\BitcoinPayoutHistoryController;

use App\Http\Controllers\WalletController;
use App\Http\Controllers\Bitcoin\TransactionController;
use App\Http\Controllers\Bitcoin\MobileMoneyPayoutController;
use App\Http\Controllers\Bitcoin\LightningWalletController;

use App\Http\Controllers\Account\ActivityController;
use App\Http\Controllers\Account\PasswordController;
use App\Http\Controllers\Account\ProfileController;
use App\Http\Controllers\Account\SecurityController;
use App\Http\Controllers\Auth\PasswordResetController;

use App\Http\Controllers\Web\DashboardController;
use App\Http\Controllers\Developer\DeveloperController;
use App\Http\Controllers\Developer\DeveloperApiKeyController;
use App\Http\Controllers\Developer\DeveloperActivationController;
use App\Http\Controllers\Developer\DeveloperComplianceApplicationController;
use App\Http\Controllers\Developer\DeveloperComplianceDocumentController;
use App\Http\Controllers\Developer\DeveloperWebhookController;
use App\Http\Controllers\BtcChartController;
use App\Http\Controllers\Admin\IpBlockController;



use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Public Routes
|--------------------------------------------------------------------------
*/

Route::get('/', function () {
    return auth()->check()
        ? redirect()->route('dashboard')
        : view('welcome');
});

Route::view('/docs/api', 'docs.api')
    ->name('docs.api');

/*
|--------------------------------------------------------------------------
| Guest Authentication Routes
|--------------------------------------------------------------------------
*/

Route::middleware('guest')->group(function () {

    Route::get('/register', [RegistrationController::class, 'create'])
        ->name('register');

    Route::post('/register', [RegistrationController::class, 'store'])
        ->middleware('throttle:5,1')
        ->name('register.store');

    Route::get('/login', [AuthenticatedSessionController::class, 'create'])
        ->name('login');

    Route::post('/login', [AuthenticatedSessionController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('login.store');

    /*
    |--------------------------------------------------------------------------
    | Password Reset
    |--------------------------------------------------------------------------
    */

    Route::get('/forgot-password', [PasswordResetController::class, 'create'])
        ->name('password.request');

    Route::post('/forgot-password', [PasswordResetController::class, 'store'])
        ->middleware('throttle:5,1')
        ->name('password.email');

    Route::get('/reset-password/{token}', [PasswordResetController::class, 'edit'])
        ->name('password.reset');

    Route::post('/reset-password', [PasswordResetController::class, 'update'])
        ->middleware('throttle:5,1')
        ->name('password.store');

});

/*
|--------------------------------------------------------------------------
| Email Verification
|--------------------------------------------------------------------------
*/

Route::get('/email/verify', [EmailVerificationController::class, 'notice'])
    ->name('verification.notice');

Route::get('/email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])
    ->middleware(['signed', 'throttle:10,1'])
    ->name('verification.verify');

/*
|--------------------------------------------------------------------------
| Profile Completion
|--------------------------------------------------------------------------
*/

Route::middleware(['signed', 'throttle:5,1'])->group(function () {

    Route::get('/profile/complete/{user}', [ProfileCompletionController::class, 'show'])
        ->name('profile.complete.show');

    Route::post('/profile/complete/{user}', [ProfileCompletionController::class, 'store'])
        ->name('profile.complete.store');

});

/*
|--------------------------------------------------------------------------
| Pending Authentication: Two-Factor Authentication
|--------------------------------------------------------------------------
*/

Route::middleware('pending.auth')
    ->prefix('authentication')
    ->group(function () {

        Route::get('/two-factor/setup', [TwoFactorSetupController::class, 'show'])
            ->name('two-factor.setup');

        Route::post('/two-factor/setup', [TwoFactorSetupController::class, 'confirm'])
            ->middleware('throttle:10,1')
            ->name('two-factor.setup.confirm');

        Route::get('/two-factor/challenge', [TwoFactorChallengeController::class, 'show'])
            ->name('two-factor.challenge');

        Route::post('/two-factor/challenge', [TwoFactorChallengeController::class, 'verify'])
            ->middleware('throttle:10,1')
            ->name('two-factor.challenge.verify');

    });

/*
|--------------------------------------------------------------------------
| Authenticated Application Routes
|--------------------------------------------------------------------------
|
| All routes below require:
| - Authentication
| - Verified email
| - Completed profile
| - Two-factor authentication
|
*/

Route::middleware([
    'auth',
    'auth.session',
    'verified',
    'profile.complete',
    'two.factor',
])->group(function () {
    /*
    |--------------------------------------------------------------------------
    | Dashboard
    |--------------------------------------------------------------------------
    */

    Route::get('/dashboard', DashboardController::class)
        ->name('dashboard');

    /*
    |--------------------------------------------------------------------------
    | Customer Wallet and Transactions
    |--------------------------------------------------------------------------
    */

    Route::get('/wallet', [WalletController::class, 'index'])
        ->name('wallet.index');

    Route::get('/transactions', [TransactionController::class, 'index'])
        ->name('transactions.index');

    Route::get('/transactions/{type}/{reference}', [TransactionController::class, 'show'])
        ->whereIn('type', ['deposit', 'withdrawal', 'mobile_money', 'lightning_receive', 'lightning_send'])
        ->name('transactions.show');

    /*
    |--------------------------------------------------------------------------
    | Security
    |--------------------------------------------------------------------------
    */

    Route::get('/security/recovery-codes', [RecoveryCodesController::class, 'show'])
        ->name('two-factor.recovery');

    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])
        ->name('logout');

    /*
    |--------------------------------------------------------------------------
    | Bitcoin Wallet
    |--------------------------------------------------------------------------
    */

    Route::prefix('wallet/bitcoin')->group(function () {


        // Lightning Wallet Routes

        Route::get('/lightning', [LightningWalletController::class, 'show'])
            ->name('wallet.bitcoin.lightning');
        Route::post('/lightning/receive', [LightningWalletController::class, 'createReceive'])
            ->middleware('throttle:10,1')
            ->name('wallet.bitcoin.lightning.receive');
        Route::post('/lightning/send/review', [LightningWalletController::class, 'prepareSend'])
            ->middleware('throttle:10,1')
            ->name('wallet.bitcoin.lightning.send.review');
        Route::post('/lightning/send/{payment}/authorize', [LightningWalletController::class, 'authorizeSend'])
            ->whereNumber('payment')
            ->middleware('throttle:5,5')
            ->name('wallet.bitcoin.lightning.send.authorize');

        // Incoming Lightning invoice details
        Route::get('/lightning/invoices/{payment}', [
            LightningWalletController::class,
            'showInvoice',
        ])->whereNumber('payment')
            ->name('wallet.bitcoin.lightning.invoices.show');

        // Cancel an incoming Lightning invoice
        Route::post('/lightning/invoices/{payment}/cancel', [
            LightningWalletController::class,
            'cancelReceive',
        ])->whereNumber('payment')
            ->middleware('throttle:5,1')
            ->name('wallet.bitcoin.lightning.invoices.cancel');

        // Refresh incoming invoice status
        Route::get('/lightning/invoices/{payment}/status', [
            LightningWalletController::class,
            'receiveStatus',
        ])->whereNumber('payment')
            ->middleware('throttle:30,1')
            ->name('wallet.bitcoin.lightning.invoices.status');


    // BTC Deposit and Payout Routes
        Route::get('/deposit', [BitcoinDepositController::class, 'show'])
            ->name('wallet.bitcoin.deposit');

        Route::post('/deposit/address', [BitcoinDepositController::class, 'generate'])
            ->middleware('throttle:5,1')
            ->name('wallet.bitcoin.deposit.address');


        Route::get('/send', [BitcoinPayoutController::class, 'show'])
        ->name('wallet.bitcoin.send');

        Route::post('/send/review', [BitcoinPayoutController::class, 'review'])
            ->middleware('throttle:10,1')
            ->name('wallet.bitcoin.send.review.create');

        Route::get('/send/{payout}/review', [BitcoinPayoutController::class, 'showReview'])
            ->name('wallet.bitcoin.send.review');

        Route::post('/send/{payout}/authorize', [BitcoinPayoutController::class, 'authorize'])
            ->middleware('throttle:5,5')
            ->name('wallet.bitcoin.send.authorize');

        Route::get('/send/{payout}/status', [BitcoinPayoutController::class, 'status'])
            ->name('wallet.bitcoin.send.status');

            // Momo 

        Route::get('/mobile-money', [MobileMoneyPayoutController::class, 'show'])
            ->name('wallet.bitcoin.mobile-money.create');

        Route::post('/mobile-money/preview', [MobileMoneyPayoutController::class, 'preview'])
            ->middleware('throttle:30,1')
            ->name('wallet.bitcoin.mobile-money.preview');

        Route::post('/mobile-money/quote', [MobileMoneyPayoutController::class, 'quote'])
            ->middleware('throttle:10,1')
            ->name('wallet.bitcoin.mobile-money.quote');

        Route::get('/mobile-money/{payout}/review', [MobileMoneyPayoutController::class, 'review'])
            ->name('wallet.bitcoin.mobile-money.review');

        Route::post('/mobile-money/{payout}/authorize', [MobileMoneyPayoutController::class, 'authorize'])
            // This is a per-user authorization flow. Keep a generous request
            // ceiling here, while the controller applies the stricter
            // five-failed-TOTP-attempt lock per payout.
            ->middleware('throttle:30,1')
            ->name('wallet.bitcoin.mobile-money.authorize');

        Route::get('/mobile-money/{payout}/status', [MobileMoneyPayoutController::class, 'status'])
            ->name('wallet.bitcoin.mobile-money.status');

        // Route::get('/payouts', [BitcoinPayoutHistoryController::class, 'index'])
        // ->name('wallet.bitcoin.payouts.history');

        // Route::get('/payouts/{payout}', [BitcoinPayoutHistoryController::class, 'show'])
        //     ->whereNumber('payout')
        //     ->name('wallet.bitcoin.payouts.show');

    });


    /*
    |--------------------------------------------------------------------------
    | Profile and acount security
    |--------------------------------------------------------------------------
    */
    Route::get('/account/profile', [ProfileController::class, 'show'])
        ->name('account.profile');

    Route::put('/account/profile', [ProfileController::class, 'update'])
        ->middleware('throttle:10,1')
        ->name('account.profile.update');

    Route::get('/account/security', [SecurityController::class, 'show'])
        ->name('account.security');

    Route::put('/account/security/password', [PasswordController::class, 'update'])
        ->middleware('throttle:5,1')
        ->name('account.password.update');

    Route::post('/account/security/recovery-codes/regenerate', [SecurityController::class, 'regenerateRecoveryCodes'])
        ->middleware('throttle:5,1')
        ->name('account.security.recovery-codes.regenerate');

    Route::get('/account/activity', [ActivityController::class, 'index'])
        ->name('account.activity');

    /*
    |--------------------------------------------------------------------------
    | Developer Platform
    |--------------------------------------------------------------------------
    */

    Route::prefix('developers')
        ->name('developers.')
        ->group(function (): void {
            Route::get('/', [DeveloperController::class, 'index'])
                ->name('index');

            Route::post('/activate', [DeveloperActivationController::class, 'activate'])
                ->middleware('throttle:5,1')
                ->name('activate');

            Route::post('/api-keys', [DeveloperApiKeyController::class, 'store'])
                ->middleware('throttle:5,1')
                ->name('api-keys.store');

            Route::post('/api-keys/{apiKey}/revoke', [DeveloperApiKeyController::class, 'revoke'])
                ->whereNumber('apiKey')
                ->middleware('throttle:10,1')
                ->name('api-keys.revoke');

            Route::delete('/api-keys/{apiKey}', [
                DeveloperApiKeyController::class,
                'destroy',
            ])
                ->whereNumber('apiKey')
                ->middleware('throttle:10,1')
                ->name('api-keys.destroy');

            Route::get('/live-access/apply', [
                    DeveloperComplianceApplicationController::class,
                    'create',
                ])->name('live-access.create');

            Route::post('/live-access/apply', [
                    DeveloperComplianceApplicationController::class,
                    'store',
                ])->middleware('throttle:5,1')->name('live-access.store');

            Route::post('/live-access/additional-information', [
                DeveloperComplianceApplicationController::class,
                'submitAdditionalInformation',
            ])->middleware('throttle:5,1')->name('live-access.additional-information');

            Route::post('/live-access/documents', [
                DeveloperComplianceDocumentController::class,
                'store',
            ])->middleware('throttle:10,1')->name('live-access.documents.store');

            Route::get('/live-access/documents/{document}/download', [
                DeveloperComplianceDocumentController::class,
                'download',
            ])->whereNumber('document')
                ->name('live-access.documents.download');

            
            // Webhook management
            Route::post('/webhooks', [
                DeveloperWebhookController::class,
                'store',
            ])
                ->middleware('throttle:10,1')
                ->name('webhooks.store');

            Route::post('/webhooks/{webhook}/toggle', [
                DeveloperWebhookController::class,
                'toggle',
            ])
                ->whereNumber('webhook')
                ->middleware('throttle:10,1')
                ->name('webhooks.toggle');

            Route::post('/webhooks/{webhook}/rotate-secret', [
                DeveloperWebhookController::class,
                'rotateSecret',
            ])
                ->whereNumber('webhook')
                ->middleware('throttle:5,1')
                ->name('webhooks.rotate-secret');

            Route::delete('/webhooks/{webhook}', [
                DeveloperWebhookController::class,
                'destroy',
            ])
                ->whereNumber('webhook')
                ->middleware('throttle:10,1')
                ->name('webhooks.destroy');

            
            Route::post('/api-keys/{apiKey}/rotate', [
                DeveloperApiKeyController::class,
                'rotate',
            ])
                ->whereNumber('apiKey')
                ->middleware('throttle:5,1')
                ->name('api-keys.rotate');


            Route::get('/documentation', function () {
                abort_unless(
                    auth()->check(),
                    403
                );

                abort_unless(
                    is_file(base_path('docs/DEVELOPER_API.md')),
                    404
                );

                return view('developers.documentation');
            })->name('documentation');
            
        });

        

        Route::get('/market/btc-chart', [BtcChartController::class, 'index'])
            ->name('market.btc-chart');

    /*
    |--------------------------------------------------------------------------
    | Administration
    |--------------------------------------------------------------------------
    */

    Route::middleware('admin')
        ->prefix('admin')
        ->name('admin.')
        ->group(function () {

            Route::get('/bitcoin/overview', [AdminBitcoinOverviewController::class, 'index'])
                ->name('bitcoin.overview');

            Route::get('/bitcoin/payouts', [AdminBitcoinPayoutController::class, 'index'])
                ->name('bitcoin.payouts.index');

            Route::get('/bitcoin/payouts/{payout}', [AdminBitcoinPayoutController::class, 'show'])
                ->whereNumber('payout')
                ->name('bitcoin.payouts.show');

            Route::get('/bitcoin/deposits', [AdminBitcoinDepositController::class, 'index'])
                ->name('bitcoin.deposits.index');

            Route::get('/bitcoin/deposits/{deposit}', [AdminBitcoinDepositController::class, 'show'])
                ->whereNumber('deposit')
                ->name('bitcoin.deposits.show');
                
            Route::get('/users', [AdminUserController::class, 'index'])
                ->name('users.index');

            Route::get('/users/{user}', [AdminUserController::class, 'show'])
                ->whereNumber('user')
                ->name('users.show');

            Route::get('/activity-logs', [AdminActivityLogController::class, 'index'])
                ->name('activity-logs.index');

            Route::get('/activity-logs/{activityLog}', [AdminActivityLogController::class, 'show'])
                ->whereNumber('activityLog')
                ->name('activity-logs.show');

            /* Developer live API compliance review */
            Route::prefix('developer-compliance')
                ->name('developer-compliance.')
                ->controller(AdminDeveloperComplianceController::class)
                ->group(function (): void {
                    Route::get('/', 'index')->name('index');
                    Route::get('/{application}', 'show')->whereNumber('application')->name('show');
                    Route::post('/{application}/start-review', 'startReview')->whereNumber('application')->name('start-review');
                    Route::post('/{application}/request-information', 'requestInformation')->whereNumber('application')->name('request-information');
                    Route::post('/{application}/approve', 'approve')->whereNumber('application')->name('approve');
                    Route::post('/{application}/reject', 'reject')->whereNumber('application')->name('reject');
                    Route::post('/{application}/documents/{document}/review', 'reviewDocument')
                        ->whereNumber('application')->whereNumber('document')->name('documents.review');
                });

            /*
            |--------------------------------------------------------------------------
            | IP Access Control
            |--------------------------------------------------------------------------
            */

            Route::prefix('security/ip-blocks')
                ->name('security.ip-blocks.')
                ->controller(IpBlockController::class)
                ->group(function () {

                    Route::get('/', 'index')
                        ->name('index');

                    Route::post('/', 'store')
                        ->middleware('throttle:10,1')
                        ->name('store');

                    Route::delete('/{ipBlock}', 'destroy')
                        ->whereNumber('ipBlock')
                        ->name('destroy');

                    Route::post('/{ipBlock}/toggle', 'toggle')
                        ->whereNumber('ipBlock')
                        ->middleware('throttle:10,1')
                        ->name('toggle');
                });

    });

});
