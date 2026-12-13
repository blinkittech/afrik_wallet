<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Auth;
use Illuminate\Http\Request;
use App\Models\User;
use App\Models\BitcoinPayout;
use App\Models\BitcoinTransaction;
use App\Observers\BitcoinNotificationObserver;
use App\Middleware\Contracts\Nodes\BitcoinNode;
use App\Middleware\Contracts\Nodes\LightningNode;
use App\Middleware\Providers\Adapters\BitcoinCore\BitcoinCoreNodeAdapter;
use App\Middleware\Providers\Adapters\Lnd\LndNodeAdapter;
use App\Services\Bitcoin\BitcoinRpcClient;
use App\Services\Lightning\LndRestClient;
use App\Middleware\Providers\Adapters\CamPay\CamPayApiClient;
use App\Middleware\Providers\Adapters\CamPay\CamPayPayoutAdapter;
use App\Middleware\Providers\Registry\PayoutProviderRegistry as MiddlewarePayoutProviderRegistry;
use App\Core\Contracts\Payments\PayoutSettlementGateway;
use App\Middleware\Payments\Payouts\Adapters\BtcMobileMoneySettlementGatewayAdapter;
use App\Services\Bitcoin\BtcMobileMoneySettlementService;


class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Middleware owns adapter registration and resolution. The provider API
        // client contains only CamPay transport/authentication implementation.
        // Node adapters are Middleware-owned. Legacy transport clients remain
        // injectable for backwards-compatible unit tests and console tooling.
        $this->app->singleton(BitcoinRpcClient::class);
        $this->app->singleton(LndRestClient::class);
        $this->app->singleton(BitcoinCoreNodeAdapter::class);
        $this->app->singleton(LndNodeAdapter::class);
        $this->app->bind(BitcoinNode::class, BitcoinCoreNodeAdapter::class);
        $this->app->bind(LightningNode::class, LndNodeAdapter::class);

        $this->app->singleton(CamPayApiClient::class);
        $this->app->singleton(MiddlewarePayoutProviderRegistry::class, function ($app) {
            $registry = new MiddlewarePayoutProviderRegistry();
            $registry->register($app->make(CamPayPayoutAdapter::class));
            return $registry;
        });

        $this->app->singleton(BtcMobileMoneySettlementGatewayAdapter::class, function ($app) {
            return new BtcMobileMoneySettlementGatewayAdapter($app->make(BtcMobileMoneySettlementService::class));
        });
        $this->app->bind(PayoutSettlementGateway::class, BtcMobileMoneySettlementGatewayAdapter::class);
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
