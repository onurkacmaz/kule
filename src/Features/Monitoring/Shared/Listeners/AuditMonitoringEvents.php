<?php

namespace Features\Monitoring\Shared\Listeners;

use Features\Audit\Infrastructure\Support\AuditLogger;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Events\MonitorRecovered;
use Features\Monitoring\Shared\Events\MonitorWentDown;
use Illuminate\Events\Dispatcher;
use Infrastructure\Tenant\TenantContext;

/**
 * Records state changes, which happen without a user request, in the
 * organization's audit trail.
 */
class AuditMonitoringEvents
{
    public function __construct(
        private readonly AuditLogger $auditLogger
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
        $this->log($event->monitor, 'monitor.down', [
            'incident_id' => $event->incident->id,
            'cause' => $event->incident->cause,
        ]);
    }

    public function handleRecovered(MonitorRecovered $event): void
    {
        $this->log($event->monitor, 'monitor.up', [
            'incident_id' => $event->incident?->id,
            'downtime_seconds' => $event->incident?->durationInSeconds(),
        ]);
    }

    private function log(Monitor $monitor, string $action, array $metadata): void
    {
        // The audit logger reads the organization from the tenant context,
        // which is empty in queued jobs and public endpoints.
        $previous = TenantContext::getOrganization();
        TenantContext::setOrganization($monitor->organization()->first());

        try {
            rescue(fn () => $this->auditLogger->action($action, $monitor, $metadata));
        } finally {
            TenantContext::setOrganization($previous);
        }
    }
}
