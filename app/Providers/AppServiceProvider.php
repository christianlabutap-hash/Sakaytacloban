<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

/**
 * Application service provider.
 *
 * The prototype registers nothing extra: services are resolved automatically
 * from their constructors, and data access is the TransportationDataProvider.
 */
class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
