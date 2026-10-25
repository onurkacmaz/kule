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
use Features\Monitoring\Shared\Events\MonitorStartedFlapping;
use Features\Monitoring\Shared\Events\MonitorStoppedFlapping;
use Features\Monitoring\Shared\Events\MonitorWentDown;
use Features\Monitoring\Shared\Events\SuppressedOutageReleased;
use Features\Monitoring\Shared\Support\MonitorStatusRecorder;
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
            MonitorStartedFlapping::class => 'handleStartedFlapping',
            MonitorStoppedFlapping::class => 'handleStoppedFlapping',
            SuppressedOutageReleased::class => 'handleReleased',
        ];
    }

    public function handleDown(MonitorWentDown $event): void
    {
        if ($event->incident->isSuppressed()) {
            return;
        }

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
        if ($event->incident?->isSuppressed()) {
            return;
        }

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

    public function handleStartedFlapping(MonitorStartedFlapping $event): void
    {
        $preferences = $this->preferences($event->monitor->organization_id);

        if (! $preferences) {
            return;
        }

        $this->dispatcher->dispatchToTeamAndChannels(Alert::forMonitor(
            AlertKind::MONITOR_FLAPPING,
            $event->monitor,
            null,
            $preferences->formatDateTime(now()),
            ['incidents' => MonitorStatusRecorder::FLAPPING_INCIDENTS, 'window_minutes' => MonitorStatusRecorder::FLAPPING_WINDOW_MINUTES],
            "flapping:{$event->monitor->id}",
        ));
    }

    /**
     * A monitor that stopped flapping while up says so; one that is down is
     * a real outage, released by SuppressedOutageReleased instead.
     */
    public function handleStoppedFlapping(MonitorStoppedFlapping $event): void
    {
        $preferences = $this->preferences($event->monitor->organization_id);

        if (! $preferences || $event->incident !== null) {
            return;
        }

        $this->dispatcher->dispatchToTeamAndChannels(Alert::forMonitor(
            AlertKind::MONITOR_STABLE,
            $event->monitor,
            null,
            $preferences->formatDateTime(now()),
            [],
            "flapping:{$event->monitor->id}",
        ));
    }

    public function handleReleased(SuppressedOutageReleased $event): void
    {
        $this->handleDown(new MonitorWentDown($event->monitor, $event->incident));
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
