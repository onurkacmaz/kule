<?php

namespace Features\StatusPage;

use App\Models\Organization;
use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\IncidentUpdate;
use Features\Monitoring\Infrastructure\Eloquent\Models\MaintenanceWindow;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\StatusPage\CancelStatusPageSubscription\Providers\CancelStatusPageSubscriptionServiceProvider;
use Features\StatusPage\ConfirmStatusPageSubscription\Providers\ConfirmStatusPageSubscriptionServiceProvider;
use Features\StatusPage\CreateStatusPage\Providers\CreateStatusPageServiceProvider;
use Features\StatusPage\DeleteStatusPage\Providers\DeleteStatusPageServiceProvider;
use Features\StatusPage\DeleteStatusPageSubscriber\Providers\DeleteStatusPageSubscriberServiceProvider;
use Features\StatusPage\GetPublicStatusPage\Providers\GetPublicStatusPageServiceProvider;
use Features\StatusPage\GetPublicStatusPageByDomain\Providers\GetPublicStatusPageByDomainServiceProvider;
use Features\StatusPage\GetStatusPage\Providers\GetStatusPageServiceProvider;
use Features\StatusPage\GetStatusPageBadge\Providers\GetStatusPageBadgeServiceProvider;
use Features\StatusPage\GetStatusPageFeed\Providers\GetStatusPageFeedServiceProvider;
use Features\StatusPage\GetStatusPageHistory\Providers\GetStatusPageHistoryServiceProvider;
use Features\StatusPage\GetStatusPages\Providers\GetStatusPagesServiceProvider;
use Features\StatusPage\GetStatusPageSubscribers\Providers\GetStatusPageSubscribersServiceProvider;
use Features\StatusPage\GetStatusPageWidget\Providers\GetStatusPageWidgetServiceProvider;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Features\StatusPage\RemoveCustomDomain\Providers\RemoveCustomDomainServiceProvider;
use Features\StatusPage\SetCustomDomain\Providers\SetCustomDomainServiceProvider;
use Features\StatusPage\Shared\Commands\CheckCustomDomains;
use Features\StatusPage\Shared\Listeners\NotifyStatusPageSubscribers;
use Features\StatusPage\Shared\Support\CustomDomains\CaddyProvisioner;
use Features\StatusPage\Shared\Support\CustomDomains\CustomDomainManager;
use Features\StatusPage\Shared\Support\CustomDomains\CustomDomainProvisioner;
use Features\StatusPage\Shared\Support\CustomDomains\DnsResolver;
use Features\StatusPage\Shared\Support\CustomDomains\LaravelCloudProvisioner;
use Features\StatusPage\Shared\Support\CustomDomains\UnmanagedProvisioner;
use Features\StatusPage\Shared\Support\StatusPageCache;
use Features\StatusPage\Shared\Support\StatusPagePlanReconciler;
use Features\StatusPage\SubscribeToStatusPage\Providers\SubscribeToStatusPageServiceProvider;
use Features\StatusPage\TlsAllowed\Providers\TlsAllowedServiceProvider;
use Features\StatusPage\UnlockStatusPage\Providers\UnlockStatusPageServiceProvider;
use Features\StatusPage\UpdateStatusPage\Providers\UpdateStatusPageServiceProvider;
use Features\StatusPage\VerifyCustomDomain\Providers\VerifyCustomDomainServiceProvider;
use Features\Subscription\Shared\Events\OrganizationSubscriptionChanged;
use Features\Subscription\Shared\Support\UsageTracker;
use Features\Tenant\DeleteOrganization\Events\OrganizationDeleted;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
        $this->mergeConfigFrom(__DIR__.'/Config/status_pages.php', 'status_pages');

        $this->loadMigrationsFrom([
            __DIR__.'/Infrastructure/Eloquent/Migrations',
        ]);

        Route::pattern('subscriber', '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}');
        Route::pattern('statusPage', '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}');

        $this->app->register(CreateStatusPageServiceProvider::class);
        $this->app->register(GetStatusPagesServiceProvider::class);
        $this->app->register(GetStatusPageServiceProvider::class);
        $this->app->register(UpdateStatusPageServiceProvider::class);
        $this->app->register(DeleteStatusPageServiceProvider::class);
        $this->app->register(GetPublicStatusPageServiceProvider::class);
        $this->app->register(GetStatusPageHistoryServiceProvider::class);
        $this->app->register(GetStatusPageFeedServiceProvider::class);
        $this->app->register(GetStatusPageWidgetServiceProvider::class);
        $this->app->register(GetPublicStatusPageByDomainServiceProvider::class);
        $this->app->register(SetCustomDomainServiceProvider::class);
        $this->app->register(RemoveCustomDomainServiceProvider::class);
        $this->app->register(VerifyCustomDomainServiceProvider::class);
        $this->app->register(UnlockStatusPageServiceProvider::class);
        $this->app->register(SubscribeToStatusPageServiceProvider::class);
        $this->app->register(ConfirmStatusPageSubscriptionServiceProvider::class);
        $this->app->register(CancelStatusPageSubscriptionServiceProvider::class);
        $this->app->register(GetStatusPageBadgeServiceProvider::class);
        $this->app->register(TlsAllowedServiceProvider::class);
        $this->app->register(GetStatusPageSubscribersServiceProvider::class);
        $this->app->register(DeleteStatusPageSubscriberServiceProvider::class);

        $this->app->bind(CustomDomainProvisioner::class, function () {
            $config = config('status_pages.custom_domains');

            return match ($config['provisioner'] ?? 'none') {
                'laravel_cloud' => new LaravelCloudProvisioner(
                    baseUrl: (string) $config['laravel_cloud']['base_url'],
                    token: (string) $config['laravel_cloud']['token'],
                    environmentId: (string) $config['laravel_cloud']['environment'],
                ),
                'caddy' => new CaddyProvisioner(app(DnsResolver::class), CustomDomainManager::cnameTarget()),
                default => new UnmanagedProvisioner,
            };
        });
    }

    public function boot(): void
    {
        $this->loadJsonTranslationsFrom(__DIR__.'/lang');
        UsageTracker::registerCounter('status_pages', fn (Organization $organization) => StatusPage::query()->forOrganization($organization->id)->count());

        Event::listen(OrganizationDeleted::class, function (OrganizationDeleted $event): void {
            // Free the custom domains first: a mass delete fires no model events.
            StatusPage::query()->forOrganization($event->organization->id)->whereNotNull('custom_domain')
                ->each(fn (StatusPage $page) => app(CustomDomainManager::class)->remove($page));

            StatusPage::query()->forOrganization($event->organization->id)->delete();
        });

        Event::listen(OrganizationSubscriptionChanged::class, function (OrganizationSubscriptionChanged $event): void {
            app(StatusPagePlanReconciler::class)->reconcile($event->organization);
            app(CustomDomainManager::class)->reconcile($event->organization);
        });

        if ($this->app->runningInConsole()) {
            $this->commands([CheckCustomDomains::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('status-pages:check-domains')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
        });

        // Status changes show on the public pages right away.
        Monitor::saved(function (Monitor $monitor): void {
            if ($monitor->wasChanged(['status', 'name', 'is_paused'])) {
                StatusPageCache::forgetForMonitor($monitor->id);
            }
        });
        Monitor::deleted(fn (Monitor $monitor) => StatusPageCache::forgetForMonitor($monitor->id));

        // So do the incidents' titles and the updates posted on them.
        Incident::saved(function (Incident $incident): void {
            if ($incident->wasChanged(['title', 'postmortem', 'postmortem_published_at'])) {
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
        RateLimiter::for('status-page-unlock', fn (Request $request) => Limit::perMinute(10)->by('status-page-unlock:'.$request->ip().':'.$request->route('slug')));
        RateLimiter::for('status-page-subscribe', fn (Request $request) => Limit::perMinute(5)->by('status-page-subscribe:'.$request->ip()));
        RateLimiter::for('status-page-badge', fn (Request $request) => Limit::perMinute(300)->by('status-page-badge:'.$request->ip()));

        // Subscribers hear about incidents, their updates and planned maintenance.
        Event::subscribe(NotifyStatusPageSubscribers::class);
        IncidentUpdate::created(fn (IncidentUpdate $update) => app(NotifyStatusPageSubscribers::class)->handleUpdate($update));
        MaintenanceWindow::created(fn (MaintenanceWindow $window) => DB::afterCommit(fn () => app(NotifyStatusPageSubscribers::class)->handleMaintenance($window)));
        RateLimiter::for('custom-domain-check', fn (Request $request) => Limit::perMinute(6)->by('custom-domain-check:'.$request->route('statusPage')));
    }
}
