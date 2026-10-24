<?php

namespace Features\Monitoring\Shared\Alerting;

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Enums\AlertKind;

/**
 * Something to tell the team about, independent of where it is delivered.
 *
 * It only holds plain values, so it can be queued, and is written in the
 * organization's language when a channel delivers it (AlertPresenter).
 */
final readonly class Alert
{
    /**
     * @param  string  $occurredAt  when it happened, formatted for the organization
     * @param  array<string, scalar|null>  $details  facts that depend on the kind (cause, days left...)
     */
    public function __construct(
        public AlertKind $kind,
        public string $organizationId,
        public ?string $monitorId,
        public ?string $monitorName,
        public ?string $target,
        public ?string $incidentId,
        public string $occurredAt,
        public array $details = [],
        public ?string $dedupKey = null,
    ) {}

    /**
     * @param  array<string, scalar|null>  $details
     */
    public static function forMonitor(AlertKind $kind, Monitor $monitor, ?Incident $incident, string $occurredAt, array $details = [], ?string $dedupKey = null): self
    {
        return new self(
            kind: $kind,
            organizationId: $monitor->organization_id,
            monitorId: $monitor->id,
            monitorName: $monitor->name,
            target: $monitor->target(),
            incidentId: $incident?->id,
            occurredAt: $occurredAt,
            details: $details,
            dedupKey: $dedupKey ?? ($incident ? "incident:{$incident->id}" : "monitor:{$monitor->id}"),
        );
    }

    /**
     * Identifies the problem across alerts, so incident tools group the
     * alert that opens it with the one that resolves it.
     */
    public function dedupKey(): string
    {
        return $this->dedupKey ?? ($this->incidentId ? "incident:{$this->incidentId}" : "monitor:{$this->monitorId}");
    }
}
