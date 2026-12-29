<?php

namespace App\Providers;

use App\Middleware\Contracts\Payments\PayoutSettlementGateway;
use App\Middleware\Contracts\Nodes\BitcoinNode;
use App\Middleware\Contracts\Nodes\LightningNode;
use App\Middleware\Contracts\Providers\PayoutProvider;
use App\Middleware\Payments\Payouts\Adapters\BtcMobileMoneySettlementGatewayAdapter;
use App\Middleware\Providers\Adapters\BitcoinCore\BitcoinCoreNodeAdapter;
use App\Middleware\Providers\Adapters\CamPay\CamPayApiClient;
use App\Middleware\Providers\Adapters\Graph\GraphApiClient;
use App\Middleware\Providers\Adapters\Graph\GraphNipPayoutAdapter;
use App\Middleware\Providers\Adapters\Lnd\LndNodeAdapter;
use App\Middleware\Providers\Registry\PayoutProviderRegistry as MiddlewarePayoutProviderRegistry;
use App\Models\BitcoinPayout;
use App\Models\BitcoinTransaction;
use App\Models\LightningPayment;
use App\Models\User;
use App\Observers\BitcoinNotificationObserver;
use App\Observers\LightningNotificationObserver;
use App\Observers\BtcMobileMoneyPayoutObserver;
use App\Models\BtcMobileMoneyPayout;
use App\Services\Bitcoin\BitcoinRpcClient;
use App\Middleware\Payments\Payouts\BtcMobileMoneySettlementService;
use App\Middleware\Payments\Payouts\PayoutSettlementService;
use App\Services\Lightning\LndRestClient;
use App\Services\Settings\RuntimeSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;
use LogicException;

class AppServiceProvider extends ServiceProvider
{
    /** Register application services and code-approved Middleware adapters. */
    public function register(): void
    {
        // Keep the existing Bitcoin Core and LND transports. Middleware adapters
        // remain the only contracts consumed by application services.
        $this->app->singleton(BitcoinRpcClient::class);
        $this->app->singleton(LndRestClient::class);
        $this->app->singleton(BitcoinCoreNodeAdapter::class);
        $this->app->singleton(LndNodeAdapter::class);
        $this->app->bind(BitcoinNode::class, BitcoinCoreNodeAdapter::class);
        $this->app->bind(LightningNode::class, LndNodeAdapter::class);

        $this->app->singleton(CamPayApiClient::class);
        $this->app->singleton(GraphApiClient::class);
        $this->app->singleton(GraphNipPayoutAdapter::class);
        $this->app->singleton(MiddlewarePayoutProviderRegistry::class, function ($app): MiddlewarePayoutProviderRegistry {
            $registry = new MiddlewarePayoutProviderRegistry();
            $configuredProviders = (array) config('middleware.payout_providers', []);

            foreach ($configuredProviders as $identifier => $definition) {
                $adapterClass = is_array($definition) ? ($definition['adapter'] ?? null) : null;
                if (! is_string($adapterClass) || ! class_exists($adapterClass)) {
                    throw new LogicException("Payout adapter [{$identifier}] has an invalid or unavailable class registration.");
                }

                $adapter = $app->make($adapterClass);
                if (! $adapter instanceof PayoutProvider) {
                    throw new LogicException("Payout adapter [{$identifier}] must implement the Middleware PayoutProvider contract.");
                }

                if (strtolower(trim($adapter->identifier())) !== strtolower(trim((string) $identifier))) {
                    throw new LogicException("Payout adapter registration [{$identifier}] does not match its adapter identifier.");
                }

                $registry->register($adapter);
            }

            return $registry;
        });

        $this->app->singleton(BtcMobileMoneySettlementGatewayAdapter::class, function ($app) {
            return new BtcMobileMoneySettlementGatewayAdapter(
                $app->make(BtcMobileMoneySettlementService::class),
                $app->make(PayoutSettlementService::class),
            );
        });
        $this->app->bind(PayoutSettlementGateway::class, BtcMobileMoneySettlementGatewayAdapter::class);
    }

    /** Bootstrap application authentication and model observers. */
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

        BtcMobileMoneyPayout::observe(BtcMobileMoneyPayoutObserver::class);
        BitcoinTransaction::observe(BitcoinNotificationObserver::class);
        BitcoinPayout::observe(BitcoinNotificationObserver::class);
        LightningPayment::observe(LightningNotificationObserver::class);

        // Apply allowlisted DB-backed business settings. RuntimeSettings safely
        // skips this when the database is unavailable or migrations are pending.
        $this->app->make(RuntimeSettings::class)->apply();

        // Queue workers are long-lived. Refresh the allowlisted DB-backed
        // settings before each job so admin changes reach background execution.
        Queue::before(function (): void {
            app(RuntimeSettings::class)->apply();
        });
    }
}
