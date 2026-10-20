<?php

namespace Features\Monitoring;

use App\Models\Organization;
use Features\Compliance\GdprDownload\Application\GdprDownloadHandler;
use Features\Compliance\GdprExport\Application\GdprExportHandler;
use Features\Monitoring\AcknowledgeIncident\Providers\AcknowledgeIncidentServiceProvider;
use Features\Monitoring\CreateMonitor\Providers\CreateMonitorServiceProvider;
use Features\Monitoring\DeleteMonitor\Providers\DeleteMonitorServiceProvider;
use Features\Monitoring\GetIncident\Providers\GetIncidentServiceProvider;
use Features\Monitoring\GetIncidents\Providers\GetIncidentsServiceProvider;
use Features\Monitoring\GetMonitor\Providers\GetMonitorServiceProvider;
use Features\Monitoring\GetMonitorChecks\Providers\GetMonitorChecksServiceProvider;
use Features\Monitoring\GetMonitoringUsage\Providers\GetMonitoringUsageServiceProvider;
use Features\Monitoring\GetMonitors\Providers\GetMonitorsServiceProvider;
use Features\Monitoring\GetMonitorUptime\Providers\GetMonitorUptimeServiceProvider;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Middleware\EnforceResourceQuota;
use Features\Monitoring\Infrastructure\Middleware\RequireOrganizationPermission;
use Features\Monitoring\PauseMonitor\Providers\PauseMonitorServiceProvider;
use Features\Monitoring\ReceiveHeartbeat\Providers\ReceiveHeartbeatServiceProvider;
use Features\Monitoring\ResumeMonitor\Providers\ResumeMonitorServiceProvider;
use Features\Monitoring\Shared\Commands\DispatchDueChecks;
use Features\Monitoring\Shared\Commands\PruneMonitorChecks;
use Features\Monitoring\Shared\Compliance\MonitoringGdprDownloadHandler;
use Features\Monitoring\Shared\Compliance\MonitoringGdprExportHandler;
use Features\Monitoring\Shared\Listeners\AuditMonitoringEvents;
use Features\Monitoring\Shared\Listeners\DispatchMonitoringWebhooks;
use Features\Monitoring\Shared\Listeners\RetireMonitorsOfDeletedOrganization;
use Features\Monitoring\Shared\Listeners\SendMonitorStatusNotifications;
use Features\Monitoring\Shared\Support\ResourceCounters;
use Features\Monitoring\UpdateMonitor\Providers\UpdateMonitorServiceProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Uptime monitoring: monitors, checks, heartbeats and incidents.
 *
 * Everything the module needs from the boilerplate is wired here, without
 * changing the boilerplate's own code.
 */
class MonitoringServiceProvider extends ServiceProvider
{
    private const string UUID_PATTERN = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/Config/monitoring.php', 'monitoring');

        $this->loadMigrationsFrom([
            __DIR__.'/Infrastructure/Eloquent/Migrations',
        ]);

        // Same convention as the boilerplate's AppServiceProvider: malformed
        // identifiers are a 404, not a database error.
        Route::patterns([
            'monitor' => self::UUID_PATTERN,
            'incident' => self::UUID_PATTERN,
        ]);

        // The boilerplate's GDPR exporter has no extension point.
        $this->app->bind(GdprExportHandler::class, MonitoringGdprExportHandler::class);
        $this->app->bind(GdprDownloadHandler::class, MonitoringGdprDownloadHandler::class);

        $this->app->register(CreateMonitorServiceProvider::class);
        $this->app->register(GetMonitorsServiceProvider::class);
        $this->app->register(GetMonitorServiceProvider::class);
        $this->app->register(UpdateMonitorServiceProvider::class);
        $this->app->register(DeleteMonitorServiceProvider::class);
        $this->app->register(PauseMonitorServiceProvider::class);
        $this->app->register(ResumeMonitorServiceProvider::class);
        $this->app->register(GetMonitorChecksServiceProvider::class);
        $this->app->register(GetMonitorUptimeServiceProvider::class);
        $this->app->register(ReceiveHeartbeatServiceProvider::class);
        $this->app->register(GetIncidentsServiceProvider::class);
        $this->app->register(GetIncidentServiceProvider::class);
        $this->app->register(AcknowledgeIncidentServiceProvider::class);
        $this->app->register(GetMonitoringUsageServiceProvider::class);
    }

    public function boot(): void
    {
        $this->registerMiddleware();
        $this->registerRateLimiters();

        ResourceCounters::register('monitors', fn (Organization $organization) => Monitor::query()->forOrganization($organization->id)->count());

        Event::subscribe(DispatchMonitoringWebhooks::class);
        Event::subscribe(SendMonitorStatusNotifications::class);
        Event::subscribe(AuditMonitoringEvents::class);
        Event::listen('eloquent.deleted: '.Organization::class, RetireMonitorsOfDeletedOrganization::class);

        // Advertise the new events next to the boilerplate's ones.
        config(['webhooks.events' => array_values(array_unique([
            ...config('webhooks.events', []),
            ...DispatchMonitoringWebhooks::EVENTS,
        ]))]);

        if ($this->app->runningInConsole()) {
            $this->commands([
                DispatchDueChecks::class,
                PruneMonitorChecks::class,
            ]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('monitors:dispatch')->everyMinute()->withoutOverlapping()->onOneServer();
            $schedule->command('monitors:prune-checks')->daily()->withoutOverlapping()->onOneServer();
        });
    }

    private function registerMiddleware(): void
    {
        /** @var Router $router */
        $router = $this->app['router'];

        $router->aliasMiddleware('tenant.permission', RequireOrganizationPermission::class);
        $router->aliasMiddleware('quota', EnforceResourceQuota::class);
    }

    private function registerRateLimiters(): void
    {
        RateLimiter::for('heartbeat', function (Request $request) {
            return [
                Limit::perMinute(30)->by('heartbeat:token:'.$request->route('token')),
                Limit::perMinute(300)->by('heartbeat:ip:'.$request->ip()),
            ];
        });
    }
}
