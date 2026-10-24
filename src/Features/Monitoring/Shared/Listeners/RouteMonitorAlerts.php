<?php

namespace Features\Monitoring\Shared\Listeners;

use App\Models\Organization;
use Features\Monitoring\Shared\Alerting\Alert;
use Features\Monitoring\Shared\Alerting\AlertDispatcher;
use Features\Monitoring\Shared\Enums\AlertKind;
use Features\Monitoring\Shared\Events\MonitorRecovered;
use Features\Monitoring\Shared\Events\MonitorWentDown;
use Features\Monitoring\Shared\Support\OrganizationPreferences;
use Illuminate\Events\Dispatcher;

/**
 * Sends monitor state changes to the notification channels (the team's
 * e-mails are sent by SendMonitorStatusNotifications).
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

    private function preferences(string $organizationId): ?OrganizationPreferences
    {
        $organization = Organization::query()->find($organizationId);

        return $organization ? new OrganizationPreferences($organization) : null;
    }
}
