<?php

namespace Features\StatusPage\TlsAllowed\Providers;

use Illuminate\Contracts\Foundation\CachesRoutes;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class TlsAllowedServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Called by the proxy on every new host, not by an API client: no
        // "api" group, so no auditing, sessions or cookies.
        if (! ($this->app instanceof CachesRoutes && $this->app->routesAreCached())) {
            Route::middleware('throttle:60,1')->group(__DIR__.'/../Routes/web.php');
        }
    }
}
