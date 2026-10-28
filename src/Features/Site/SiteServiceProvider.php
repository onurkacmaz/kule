<?php

namespace Features\Site;

use Illuminate\Contracts\Foundation\CachesRoutes;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * The public pages of the API host: the product page at / and the layout the
 * Paddle checkout page shares with it.
 */
class SiteServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/Config/site.php', 'site');
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/Resources/views', 'site');

        // Pages, not API endpoints: the API's Content-Security-Policy and
        // auditing do not apply to them.
        if (! ($this->app instanceof CachesRoutes && $this->app->routesAreCached())) {
            Route::middleware('web')->group(__DIR__.'/Routes/web.php');
        }
    }
}
