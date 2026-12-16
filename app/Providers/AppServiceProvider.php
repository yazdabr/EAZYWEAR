<?php

namespace App\Providers;

use App\Services\Traffic\Contracts\CountryResolver;
use App\Services\Traffic\LocalGeoIpResolver;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(CountryResolver::class, function () {
            return new LocalGeoIpResolver(
                (string) config('traffic.geoip_path', ''),
                (string) config('traffic.geoip_binary_path', '')
            );
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
