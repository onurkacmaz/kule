<?php

namespace Features\Monitoring\Shared\Listeners;

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Events\IncidentAcknowledged;
use Features\Monitoring\Shared\Events\MonitorDegraded;
use Features\Monitoring\Shared\Events\MonitorPerformanceRecovered;
use Features\Monitoring\Shared\Events\MonitorRecovered;
use Features\Monitoring\Shared\Events\MonitorWentDown;
use Features\Webhooks\Shared\Support\WebhookDispatcher;
use Illuminate\Events\Dispatcher;

/**
 * Translates monitoring events into the boilerplate's outgoing webhooks.
 */
class DispatchMonitoringWebhooks
{
    public const array EVENTS = [
        'monitor.down',
        'monitor.up',
        'monitor.degraded',
        'monitor.performance_restored',
        'incident.acknowledged',
        'certificate.expiring',
        'domain.expiring',
    ];

    public function __construct(
        private readonly WebhookDispatcher $dispatcher
    ) {}

    public function subscribe(Dispatcher $events): array
    {
        return [
            MonitorWentDown::class => 'handleDown',
            MonitorRecovered::class => 'handleRecovered',
            IncidentAcknowledged::class => 'handleAcknowledged',
            MonitorDegraded::class => 'handleDegraded',
            MonitorPerformanceRecovered::class => 'handlePerformanceRecovered',
        ];
    }

    public function handleDegraded(MonitorDegraded $event): void
    {
        $this->dispatcher->dispatch($event->monitor->organization_id, 'monitor.degraded', [
            'monitor' => $this->monitor($event->monitor),
            'response_time_ms' => $event->responseTimeMs,
            'threshold_ms' => $event->monitor->degraded_threshold_ms,
        ]);
    }

    public function handlePerformanceRecovered(MonitorPerformanceRecovered $event): void
    {
        $this->dispatcher->dispatch($event->monitor->organization_id, 'monitor.performance_restored', [
            'monitor' => $this->monitor($event->monitor),
            'response_time_ms' => $event->responseTimeMs,
            'threshold_ms' => $event->monitor->degraded_threshold_ms,
        ]);
    }

    public function handleDown(MonitorWentDown $event): void
    {
        $this->dispatcher->dispatch($event->monitor->organization_id, 'monitor.down', [
            'monitor' => $this->monitor($event->monitor),
            'incident' => $this->incident($event->incident),
        ]);
    }

    public function handleRecovered(MonitorRecovered $event): void
    {
        $this->dispatcher->dispatch($event->monitor->organization_id, 'monitor.up', [
            'monitor' => $this->monitor($event->monitor),
            'incident' => $event->incident ? $this->incident($event->incident) : null,
        ]);
    }

    public function handleAcknowledged(IncidentAcknowledged $event): void
    {
        $this->dispatcher->dispatch($event->incident->organization_id, 'incident.acknowledged', [
            'monitor' => $this->monitor($event->incident->monitor),
            'incident' => $this->incident($event->incident),
            'acknowledged_by' => $event->user?->id,
        ]);
    }

    private function monitor(Monitor $monitor): array
    {
        return [
            'id' => $monitor->id,
            'name' => $monitor->name,
            'type' => $monitor->type->value,
            'url' => $monitor->url,
            'status' => $monitor->status->value,
        ];
    }

    private function incident(Incident $incident): array
    {
        return [
            'id' => $incident->id,
            'status' => $incident->status->value,
            'cause' => $incident->cause,
            'started_at' => $incident->started_at->toIso8601String(),
            'resolved_at' => $incident->resolved_at?->toIso8601String(),
            'acknowledged_at' => $incident->acknowledged_at?->toIso8601String(),
            'duration_seconds' => $incident->durationInSeconds(),
        ];
    }
}
