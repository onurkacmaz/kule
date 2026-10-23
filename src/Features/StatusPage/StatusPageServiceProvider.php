<?php

namespace Features\StatusPage;

use App\Models\Organization;
use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\IncidentUpdate;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\StatusPage\CreateStatusPage\Providers\CreateStatusPageServiceProvider;
use Features\StatusPage\DeleteStatusPage\Providers\DeleteStatusPageServiceProvider;
use Features\StatusPage\GetPublicStatusPage\Providers\GetPublicStatusPageServiceProvider;
use Features\StatusPage\GetStatusPage\Providers\GetStatusPageServiceProvider;
use Features\StatusPage\GetStatusPages\Providers\GetStatusPagesServiceProvider;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Features\StatusPage\Shared\Support\StatusPageCache;
use Features\StatusPage\Shared\Support\StatusPagePlanReconciler;
use Features\StatusPage\UpdateStatusPage\Providers\UpdateStatusPageServiceProvider;
use Features\Subscription\Shared\Events\OrganizationSubscriptionChanged;
use Features\Subscription\Shared\Support\UsageTracker;
use Features\Tenant\DeleteOrganization\Events\OrganizationDeleted;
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
        $this->loadJsonTranslationsFrom(__DIR__.'/lang');
        UsageTracker::registerCounter('status_pages', fn (Organization $organization) => StatusPage::query()->forOrganization($organization->id)->count());

        Event::listen(OrganizationDeleted::class, function (OrganizationDeleted $event): void {
            StatusPage::query()->forOrganization($event->organization->id)->delete();
        });

        Event::listen(OrganizationSubscriptionChanged::class, fn (OrganizationSubscriptionChanged $event) => app(StatusPagePlanReconciler::class)->reconcile($event->organization));

        // Status changes show on the public pages right away.
        Monitor::saved(function (Monitor $monitor): void {
            if ($monitor->wasChanged(['status', 'name', 'is_paused'])) {
                StatusPageCache::forgetForMonitor($monitor->id);
            }
        });
        Monitor::deleted(fn (Monitor $monitor) => StatusPageCache::forgetForMonitor($monitor->id));

        // So do the incidents' titles and the updates posted on them.
        Incident::saved(function (Incident $incident): void {
            if ($incident->wasChanged('title')) {
                StatusPageCache::forgetForMonitor($incident->monitor_id);
            }
        });
        $forgetUpdate = function (IncidentUpdate $update): void {
            $monitorId = Incident::query()->withoutOrganization()->whereKey($update->incident_id)->value('monitor_id');

            if ($monitorId !== null) {
                StatusPageCache::forgetForMonitor($monitorId);
            }
        };
        IncidentUpdate::saved($forgetUpdate);
        IncidentUpdate::deleted($forgetUpdate);

        RateLimiter::for('status-page', fn (Request $request) => Limit::perMinute(60)->by('status-page:'.$request->ip()));
    }
}
