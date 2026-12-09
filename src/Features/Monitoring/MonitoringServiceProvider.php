<?php

namespace Features\Monitoring;

use App\Models\Organization;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\PlanSeeder;
use Features\Compliance\Shared\Support\UserDataExporter;
use Features\Monitoring\AcknowledgeIncident\Providers\AcknowledgeIncidentServiceProvider;
use Features\Monitoring\AcknowledgeIncidentByLink\Providers\AcknowledgeIncidentByLinkServiceProvider;
use Features\Monitoring\BulkUpdateMonitors\Providers\BulkUpdateMonitorsServiceProvider;
use Features\Monitoring\CreateEscalationPolicy\Providers\CreateEscalationPolicyServiceProvider;
use Features\Monitoring\CreateMaintenanceWindow\Providers\CreateMaintenanceWindowServiceProvider;
use Features\Monitoring\CreateMonitor\Providers\CreateMonitorServiceProvider;
use Features\Monitoring\CreateNotificationChannel\Providers\CreateNotificationChannelServiceProvider;
use Features\Monitoring\CreateOnCallOverride\Providers\CreateOnCallOverrideServiceProvider;
use Features\Monitoring\CreateOnCallSchedule\Providers\CreateOnCallScheduleServiceProvider;
use Features\Monitoring\CreatePushSubscription\Providers\CreatePushSubscriptionServiceProvider;
use Features\Monitoring\DeleteEscalationPolicy\Providers\DeleteEscalationPolicyServiceProvider;
use Features\Monitoring\DeleteIncidentUpdate\Providers\DeleteIncidentUpdateServiceProvider;
use Features\Monitoring\DeleteMaintenanceWindow\Providers\DeleteMaintenanceWindowServiceProvider;
use Features\Monitoring\DeleteMonitor\Providers\DeleteMonitorServiceProvider;
use Features\Monitoring\DeleteNotificationChannel\Providers\DeleteNotificationChannelServiceProvider;
use Features\Monitoring\DeleteOnCallOverride\Providers\DeleteOnCallOverrideServiceProvider;
use Features\Monitoring\DeleteOnCallSchedule\Providers\DeleteOnCallScheduleServiceProvider;
use Features\Monitoring\DeletePushSubscription\Providers\DeletePushSubscriptionServiceProvider;
use Features\Monitoring\DraftIncidentPostmortem\Providers\DraftIncidentPostmortemServiceProvider;
use Features\Monitoring\EditIncidentUpdate\Providers\EditIncidentUpdateServiceProvider;
use Features\Monitoring\GetCheckScreenshot\Providers\GetCheckScreenshotServiceProvider;
use Features\Monitoring\GetEscalationPolicies\Providers\GetEscalationPoliciesServiceProvider;
use Features\Monitoring\GetEscalationPolicy\Providers\GetEscalationPolicyServiceProvider;
use Features\Monitoring\GetIncident\Providers\GetIncidentServiceProvider;
use Features\Monitoring\GetIncidents\Providers\GetIncidentsServiceProvider;
use Features\Monitoring\GetMaintenanceWindow\Providers\GetMaintenanceWindowServiceProvider;
use Features\Monitoring\GetMaintenanceWindows\Providers\GetMaintenanceWindowsServiceProvider;
use Features\Monitoring\GetMonitor\Providers\GetMonitorServiceProvider;
use Features\Monitoring\GetMonitorChecks\Providers\GetMonitorChecksServiceProvider;
use Features\Monitoring\GetMonitoringSettings\Providers\GetMonitoringSettingsServiceProvider;
use Features\Monitoring\GetMonitoringUsage\Providers\GetMonitoringUsageServiceProvider;
use Features\Monitoring\GetMonitorPerformance\Providers\GetMonitorPerformanceServiceProvider;
use Features\Monitoring\GetMonitors\Providers\GetMonitorsServiceProvider;
use Features\Monitoring\GetMonitorUptime\Providers\GetMonitorUptimeServiceProvider;
use Features\Monitoring\GetNotificationChannel\Providers\GetNotificationChannelServiceProvider;
use Features\Monitoring\GetNotificationChannels\Providers\GetNotificationChannelsServiceProvider;
use Features\Monitoring\GetOnCallIcalLink\Providers\GetOnCallIcalLinkServiceProvider;
use Features\Monitoring\GetOnCallSchedule\Providers\GetOnCallScheduleServiceProvider;
use Features\Monitoring\GetOnCallScheduleIcal\Providers\GetOnCallScheduleIcalServiceProvider;
use Features\Monitoring\GetOnCallSchedules\Providers\GetOnCallSchedulesServiceProvider;
use Features\Monitoring\GetPushConfig\Providers\GetPushConfigServiceProvider;
use Features\Monitoring\GetReportOverview\Providers\GetReportOverviewServiceProvider;
use Features\Monitoring\GetSlaReport\Providers\GetSlaReportServiceProvider;
use Features\Monitoring\ImportMonitors\Providers\ImportMonitorsServiceProvider;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Features\Monitoring\Infrastructure\Seeders\MonitoringSeeder;
use Features\Monitoring\PauseMonitor\Providers\PauseMonitorServiceProvider;
use Features\Monitoring\PostIncidentUpdate\Providers\PostIncidentUpdateServiceProvider;
use Features\Monitoring\PublishPostmortem\Providers\PublishPostmortemServiceProvider;
use Features\Monitoring\ReceiveHeartbeat\Providers\ReceiveHeartbeatServiceProvider;
use Features\Monitoring\ReceiveInboundAlert\Providers\ReceiveInboundAlertServiceProvider;
use Features\Monitoring\RenameIncident\Providers\RenameIncidentServiceProvider;
use Features\Monitoring\ResumeMonitor\Providers\ResumeMonitorServiceProvider;
use Features\Monitoring\RotateOnCallIcalToken\Providers\RotateOnCallIcalTokenServiceProvider;
use Features\Monitoring\Shared\Commands\CheckExpirations;
use Features\Monitoring\Shared\Commands\DetectSlowdowns;
use Features\Monitoring\Shared\Commands\DiagnosePing;
use Features\Monitoring\Shared\Commands\DispatchDueChecks;
use Features\Monitoring\Shared\Commands\EscalateIncidents;
use Features\Monitoring\Shared\Commands\GenerateWebPushKeys;
use Features\Monitoring\Shared\Commands\PruneMonitorChecks;
use Features\Monitoring\Shared\Commands\ReviewSuppressedAlerts;
use Features\Monitoring\Shared\Commands\RollupMonitorChecks;
use Features\Monitoring\Shared\Commands\SendMonthlyReports;
use Features\Monitoring\Shared\Commands\SendWeeklyReports;
use Features\Monitoring\Shared\Compliance\MonitoringDataExporter;
use Features\Monitoring\Shared\Enums\MonitorType;
use Features\Monitoring\Shared\Listeners\AuditMonitoringEvents;
use Features\Monitoring\Shared\Listeners\DispatchMonitoringWebhooks;
use Features\Monitoring\Shared\Listeners\ReconcileMonitorsWithPlan;
use Features\Monitoring\Shared\Listeners\RetireMonitorsOfDeletedOrganization;
use Features\Monitoring\Shared\Listeners\RouteMonitorAlerts;
use Features\Monitoring\Shared\Listeners\SendMonitorStatusNotifications;
use Features\Monitoring\Shared\Support\WebPushClient;
use Features\Monitoring\TestNotificationChannel\Providers\TestNotificationChannelServiceProvider;
use Features\Monitoring\UpdateEscalationPolicy\Providers\UpdateEscalationPolicyServiceProvider;
use Features\Monitoring\UpdateMaintenanceWindow\Providers\UpdateMaintenanceWindowServiceProvider;
use Features\Monitoring\UpdateMonitor\Providers\UpdateMonitorServiceProvider;
use Features\Monitoring\UpdateMonitoringSettings\Providers\UpdateMonitoringSettingsServiceProvider;
use Features\Monitoring\UpdateNotificationChannel\Providers\UpdateNotificationChannelServiceProvider;
use Features\Monitoring\UpdateOnCallSchedule\Providers\UpdateOnCallScheduleServiceProvider;
use Features\Subscription\Shared\Events\OrganizationSubscriptionChanged;
use Features\Subscription\Shared\Support\ResourceLimits;
use Features\Subscription\Shared\Support\UsageTracker;
use Features\Tenant\DeleteOrganization\Events\OrganizationDeleted;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Minishlink\WebPush\WebPush;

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
        $this->mergeConfigFrom(__DIR__.'/Config/ai.php', 'monitoring.ai');

        $this->loadMigrationsFrom([
            __DIR__.'/Infrastructure/Eloquent/Migrations',
        ]);

        // Same convention as the boilerplate's AppServiceProvider: malformed
        // identifiers are a 404, not a database error.
        Route::patterns([
            'monitor' => self::UUID_PATTERN,
            'check' => self::UUID_PATTERN,
            'incident' => self::UUID_PATTERN,
            'incidentUpdate' => self::UUID_PATTERN,
            'notificationChannel' => self::UUID_PATTERN,
            'maintenanceWindow' => self::UUID_PATTERN,
            'onCallSchedule' => self::UUID_PATTERN,
            'escalationPolicy' => self::UUID_PATTERN,
            'pushSubscription' => self::UUID_PATTERN,
        ]);

        // The Web Push sender of the push channel driver, bound so the tests
        // can swap it out.
        $this->app->bind(WebPush::class, fn () => WebPushClient::make());

        $this->app->tag([MonitoringDataExporter::class], UserDataExporter::CONTRIBUTORS);
        $this->app->tag([MonitoringSeeder::class], DatabaseSeeder::MODULE_SEEDERS);

        $this->app->register(CreateMonitorServiceProvider::class);
        $this->app->register(BulkUpdateMonitorsServiceProvider::class);
        $this->app->register(ImportMonitorsServiceProvider::class);
        $this->app->register(GetSlaReportServiceProvider::class);
        $this->app->register(GetReportOverviewServiceProvider::class);
        $this->app->register(GetMonitorsServiceProvider::class);
        $this->app->register(GetMonitorServiceProvider::class);
        $this->app->register(UpdateMonitorServiceProvider::class);
        $this->app->register(DeleteMonitorServiceProvider::class);
        $this->app->register(PauseMonitorServiceProvider::class);
        $this->app->register(ResumeMonitorServiceProvider::class);
        $this->app->register(GetMonitorChecksServiceProvider::class);
        $this->app->register(GetCheckScreenshotServiceProvider::class);
        $this->app->register(GetMonitorUptimeServiceProvider::class);
        $this->app->register(ReceiveHeartbeatServiceProvider::class);
        $this->app->register(ReceiveInboundAlertServiceProvider::class);
        $this->app->register(GetIncidentsServiceProvider::class);
        $this->app->register(GetIncidentServiceProvider::class);
        $this->app->register(AcknowledgeIncidentServiceProvider::class);
        $this->app->register(RenameIncidentServiceProvider::class);
        $this->app->register(PostIncidentUpdateServiceProvider::class);
        $this->app->register(EditIncidentUpdateServiceProvider::class);
        $this->app->register(DeleteIncidentUpdateServiceProvider::class);
        $this->app->register(GetMonitoringUsageServiceProvider::class);
        $this->app->register(GetMonitoringSettingsServiceProvider::class);
        $this->app->register(UpdateMonitoringSettingsServiceProvider::class);
        $this->app->register(GetNotificationChannelsServiceProvider::class);
        $this->app->register(GetNotificationChannelServiceProvider::class);
        $this->app->register(CreateNotificationChannelServiceProvider::class);
        $this->app->register(UpdateNotificationChannelServiceProvider::class);
        $this->app->register(DeleteNotificationChannelServiceProvider::class);
        $this->app->register(TestNotificationChannelServiceProvider::class);
        $this->app->register(GetMaintenanceWindowsServiceProvider::class);
        $this->app->register(GetMaintenanceWindowServiceProvider::class);
        $this->app->register(CreateMaintenanceWindowServiceProvider::class);
        $this->app->register(UpdateMaintenanceWindowServiceProvider::class);
        $this->app->register(DeleteMaintenanceWindowServiceProvider::class);
        $this->app->register(GetOnCallSchedulesServiceProvider::class);
        $this->app->register(GetOnCallScheduleServiceProvider::class);
        $this->app->register(GetOnCallScheduleIcalServiceProvider::class);
        $this->app->register(GetPushConfigServiceProvider::class);
        $this->app->register(CreateOnCallScheduleServiceProvider::class);
        $this->app->register(CreatePushSubscriptionServiceProvider::class);
        $this->app->register(UpdateOnCallScheduleServiceProvider::class);
        $this->app->register(RotateOnCallIcalTokenServiceProvider::class);
        $this->app->register(GetOnCallIcalLinkServiceProvider::class);
        $this->app->register(DeleteOnCallScheduleServiceProvider::class);
        $this->app->register(DeletePushSubscriptionServiceProvider::class);
        $this->app->register(CreateOnCallOverrideServiceProvider::class);
        $this->app->register(DeleteOnCallOverrideServiceProvider::class);
        $this->app->register(AcknowledgeIncidentByLinkServiceProvider::class);
        $this->app->register(GetMonitorPerformanceServiceProvider::class);
        $this->app->register(GetEscalationPoliciesServiceProvider::class);
        $this->app->register(GetEscalationPolicyServiceProvider::class);
        $this->app->register(CreateEscalationPolicyServiceProvider::class);
        $this->app->register(UpdateEscalationPolicyServiceProvider::class);
        $this->app->register(DeleteEscalationPolicyServiceProvider::class);
        $this->app->register(PublishPostmortemServiceProvider::class);
        $this->app->register(DraftIncidentPostmortemServiceProvider::class);
    }

    public function boot(): void
    {
        $this->loadJsonTranslationsFrom(__DIR__.'/lang');
        $this->registerRateLimiters();
        $this->registerPlanCatalogue();

        UsageTracker::registerCounter('monitors', fn (Organization $organization) => Monitor::query()->forOrganization($organization->id)->count());
        UsageTracker::registerCounter('browser_monitors', fn (Organization $organization) => Monitor::query()->forOrganization($organization->id)->where('type', MonitorType::BROWSER->value)->count());
        UsageTracker::registerCounter('notification_channels', fn (Organization $organization) => NotificationChannel::query()->forOrganization($organization->id)->count());

        Event::subscribe(DispatchMonitoringWebhooks::class);
        Event::subscribe(SendMonitorStatusNotifications::class);
        Event::subscribe(RouteMonitorAlerts::class);
        Event::subscribe(AuditMonitoringEvents::class);
        Event::listen(OrganizationDeleted::class, RetireMonitorsOfDeletedOrganization::class);
        Event::listen(OrganizationSubscriptionChanged::class, ReconcileMonitorsWithPlan::class);

        // Advertise the new events next to the boilerplate's ones.
        config(['webhooks.events' => array_values(array_unique([
            ...config('webhooks.events', []),
            ...DispatchMonitoringWebhooks::EVENTS,
        ]))]);

        if ($this->app->runningInConsole()) {
            $this->commands([
                DispatchDueChecks::class,
                PruneMonitorChecks::class,
                RollupMonitorChecks::class,
                SendMonthlyReports::class,
                CheckExpirations::class,
                EscalateIncidents::class,
                SendWeeklyReports::class,
                ReviewSuppressedAlerts::class,
                DetectSlowdowns::class,
                DiagnosePing::class,
                GenerateWebPushKeys::class,
            ]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('monitors:dispatch')->everyMinute()->withoutOverlapping()->onOneServer();
            $schedule->command('monitors:prune-checks')->daily()->withoutOverlapping()->onOneServer();
            $schedule->command('monitors:weekly-reports')->hourly()->withoutOverlapping()->onOneServer();
            $schedule->command('monitors:rollup-checks')->everyTenMinutes()->withoutOverlapping()->onOneServer();
            $schedule->command('monitors:monthly-reports')->hourly()->withoutOverlapping()->onOneServer();
            $schedule->command('incidents:escalate')->everyMinute()->withoutOverlapping()->onOneServer();
            $schedule->command('monitors:detect-slowdowns')->hourly()->withoutOverlapping()->onOneServer();
            $schedule->command('incidents:review-suppressed')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
            $schedule->command('monitors:check-expirations')->hourly()->withoutOverlapping()->onOneServer();
        });
    }

    /**
     * The module's limits: the fallback of plans that do not define them, and
     * what the plan seeder adds to the boilerplate's plans.
     */
    private function registerPlanCatalogue(): void
    {
        foreach (config('monitoring.defaults', []) as $resource => $limit) {
            ResourceLimits::registerDefault($resource, $limit);
        }

        foreach (config('monitoring.plans', []) as $slug => $catalogue) {
            PlanSeeder::extend($slug, $catalogue['limits'] ?? [], $catalogue['features'] ?? []);
        }
    }

    private function registerRateLimiters(): void
    {
        RateLimiter::for('heartbeat', function (Request $request) {
            return [
                Limit::perMinute(30)->by('heartbeat:token:'.$request->route('token')),
                Limit::perMinute(300)->by('heartbeat:ip:'.$request->ip()),
            ];
        });

        RateLimiter::for('inbound', function (Request $request) {
            return [
                Limit::perMinute(30)->by('inbound:token:'.$request->route('token')),
                Limit::perMinute(300)->by('inbound:ip:'.$request->ip()),
            ];
        });

        RateLimiter::for('incident-acknowledgement-link', fn (Request $request) => Limit::perMinute(20)->by('incident-acknowledgement-link:'.$request->ip()));

        RateLimiter::for('notification-channel-test', fn (Request $request) => Limit::perMinute(6)->by('notification-channel-test:'.$request->route('notificationChannel')));
    }
}
