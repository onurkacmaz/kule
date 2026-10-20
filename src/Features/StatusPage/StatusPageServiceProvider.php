<?php

namespace Features\StatusPage;

use App\Models\Organization;
use Features\Monitoring\Shared\Support\ResourceCounters;
use Features\StatusPage\CreateStatusPage\Providers\CreateStatusPageServiceProvider;
use Features\StatusPage\DeleteStatusPage\Providers\DeleteStatusPageServiceProvider;
use Features\StatusPage\GetPublicStatusPage\Providers\GetPublicStatusPageServiceProvider;
use Features\StatusPage\GetStatusPage\Providers\GetStatusPageServiceProvider;
use Features\StatusPage\GetStatusPages\Providers\GetStatusPagesServiceProvider;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Features\StatusPage\UpdateStatusPage\Providers\UpdateStatusPageServiceProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Public status pages built from the organization's monitors.
 */
class StatusPageServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->loadMigrationsFrom([
            __DIR__.'/Infrastructure/Eloquent/Migrations',
        ]);

        Route::pattern('statusPage', '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}');

        $this->app->register(CreateStatusPageServiceProvider::class);
        $this->app->register(GetStatusPagesServiceProvider::class);
        $this->app->register(GetStatusPageServiceProvider::class);
        $this->app->register(UpdateStatusPageServiceProvider::class);
        $this->app->register(DeleteStatusPageServiceProvider::class);
        $this->app->register(GetPublicStatusPageServiceProvider::class);
    }

    public function boot(): void
    {
        ResourceCounters::register('status_pages', fn (Organization $organization) => StatusPage::query()->forOrganization($organization->id)->count());

        Event::listen('eloquent.deleted: '.Organization::class, function (Organization $organization): void {
            StatusPage::query()->forOrganization($organization->id)->delete();
        });

        RateLimiter::for('status-page', fn (Request $request) => Limit::perMinute(60)->by('status-page:'.$request->ip()));
    }
}
