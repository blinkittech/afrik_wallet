<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Auth;
use Illuminate\Http\Request;
use App\Models\User;
use App\Models\BitcoinPayout;
use App\Models\BitcoinTransaction;
use App\Observers\BitcoinNotificationObserver;
use App\Services\Providers\FiatPayoutProvider;
use App\Services\Providers\CamPayProvider;
use App\Middleware\Providers\Adapters\CamPay\CamPayPayoutAdapter;
use App\Middleware\Providers\Registry\PayoutProviderRegistry as MiddlewarePayoutProviderRegistry;
use App\Core\Contracts\Payments\PayoutSettlementGateway;
use App\Middleware\Contracts\Payments\PayoutSettlement;
use App\Core\Payments\Adapters\CorePayoutSettlementAdapter;
use App\Services\Bitcoin\BtcMobileMoneySettlementService;
use App\Services\Providers\FiatPayoutProviderRegistry;


class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(FiatPayoutProviderRegistry::class, function ($app) {
            $registry = new FiatPayoutProviderRegistry();
            $registry->register($app->make(CamPayPayoutAdapter::class));
            return $registry;
        });

        $this->app->bind(FiatPayoutProvider::class, function ($app) {
            return $app->make(FiatPayoutProviderRegistry::class)->default();
        });

        $this->app->singleton(MiddlewarePayoutProviderRegistry::class, function ($app) {
            return new MiddlewarePayoutProviderRegistry($app->make(FiatPayoutProviderRegistry::class));
        });

        $this->app->singleton(CorePayoutSettlementAdapter::class, function ($app) {
            return new CorePayoutSettlementAdapter($app->make(BtcMobileMoneySettlementService::class));
        });
        $this->app->bind(PayoutSettlementGateway::class, CorePayoutSettlementAdapter::class);
        $this->app->bind(PayoutSettlement::class, CorePayoutSettlementAdapter::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Auth::viaRequest('api', function (Request $request): ?User {
            $plainToken = $request->bearerToken();
            if (! is_string($plainToken) || $plainToken === '') {
                return null;
            }

            $user = User::query()
                ->where('api_token_hash', hash('sha256', $plainToken))
                ->first();

            if (! $user || ! $user->api_token_expires_at || $user->api_token_expires_at->isPast()) {
                return null;
            }

            return $user;
        });

        BitcoinTransaction::observe(BitcoinNotificationObserver::class);
        BitcoinPayout::observe(BitcoinNotificationObserver::class);
    }
}
