<?php

namespace Features\Monitoring\Shared\Listeners;

use App\Models\Organization;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Alerting\Alert;
use Features\Monitoring\Shared\Alerting\AlertDispatcher;
use Features\Monitoring\Shared\Enums\AlertKind;
use Features\Monitoring\Shared\Events\MonitorDegraded;
use Features\Monitoring\Shared\Events\MonitorPerformanceRecovered;
use Features\Monitoring\Shared\Events\MonitorRecovered;
use Features\Monitoring\Shared\Events\MonitorWentDown;
use Features\Monitoring\Shared\Support\OrganizationPreferences;
use Illuminate\Events\Dispatcher;

/**
 * Sends monitor state changes to the notification channels. The team's
 * e-mails about outages are sent by SendMonitorStatusNotifications; slow
 * monitors are e-mailed from here.
 */
class RouteMonitorAlerts
{
    public function __construct(
        private readonly AlertDispatcher $dispatcher
    ) {}

    public function subscribe(Dispatcher $events): array
    {
        return [
            MonitorWentDown::class => 'handleDown',
            MonitorRecovered::class => 'handleRecovered',
            MonitorDegraded::class => 'handleDegraded',
            MonitorPerformanceRecovered::class => 'handlePerformanceRecovered',
        ];
    }

    public function handleDown(MonitorWentDown $event): void
    {
        $preferences = $this->preferences($event->monitor->organization_id);

        if (! $preferences) {
            return;
        }

        $this->dispatcher->dispatch(Alert::forMonitor(
            AlertKind::MONITOR_DOWN,
            $event->monitor,
            $event->incident,
            $preferences->formatDateTime($event->incident->started_at),
            ['cause' => $event->incident->cause],
        ));
    }

    public function handleRecovered(MonitorRecovered $event): void
    {
        $preferences = $this->preferences($event->monitor->organization_id);

        if (! $preferences) {
            return;
        }

        $this->dispatcher->dispatch(Alert::forMonitor(
            AlertKind::MONITOR_UP,
            $event->monitor,
            $event->incident,
            $preferences->formatDateTime($event->incident?->resolved_at ?? now()),
            ['downtime_seconds' => $event->incident?->durationInSeconds()],
        ));
    }

    public function handleDegraded(MonitorDegraded $event): void
    {
        $this->speedAlert(AlertKind::MONITOR_DEGRADED, $event->monitor, $event->responseTimeMs);
    }

    public function handlePerformanceRecovered(MonitorPerformanceRecovered $event): void
    {
        $this->speedAlert(AlertKind::MONITOR_PERFORMANCE_RESTORED, $event->monitor, $event->responseTimeMs);
    }

    private function speedAlert(AlertKind $kind, Monitor $monitor, int $responseTimeMs): void
    {
        $preferences = $this->preferences($monitor->organization_id);

        if (! $preferences) {
            return;
        }

        $this->dispatcher->dispatchToTeamAndChannels(Alert::forMonitor(
            $kind,
            $monitor,
            null,
            $preferences->formatDateTime(now()),
            ['response_time_ms' => $responseTimeMs, 'threshold_ms' => $monitor->degraded_threshold_ms],
            "degraded:{$monitor->id}",
        ));
    }

    private function preferences(string $organizationId): ?OrganizationPreferences
    {
        $organization = Organization::query()->find($organizationId);

        return $organization ? new OrganizationPreferences($organization) : null;
    }
}
