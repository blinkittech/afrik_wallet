<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use App\Models\BitcoinPayout;
use App\Models\BitcoinTransaction;
use App\Observers\BitcoinNotificationObserver;
use App\Services\Providers\FiatPayoutProvider;
use App\Services\Providers\CamPayProvider;


class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(FiatPayoutProvider::class, CamPayProvider::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        BitcoinTransaction::observe(BitcoinNotificationObserver::class);
        BitcoinPayout::observe(BitcoinNotificationObserver::class);
    }
}
