<?php

namespace Features\Monitoring\Shared\Commands;

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Shared\Enums\IncidentStatus;
use Features\Monitoring\Shared\Support\IncidentEscalator;
use Illuminate\Console\Command;

class EscalateIncidents extends Command
{
    protected $signature = 'incidents:escalate';

    protected $description = 'Notify the next steps of the escalation policies of unacknowledged incidents';

    public function handle(IncidentEscalator $escalator): int
    {
        $steps = 0;

        Incident::query()
            ->withoutOrganization()
            ->where('status', IncidentStatus::OPEN->value)
            ->whereNull('acknowledged_at')
            // The relation returns deleted monitors too; nobody is paged for one.
            ->whereHas('monitor', fn ($query) => $query->withoutOrganization()->withoutTrashed()->whereNotNull('escalation_policy_id'))
            ->each(function (Incident $incident) use ($escalator, &$steps): void {
                $steps += $escalator->escalate($incident);
            });

        $this->info("Notified {$steps} escalation step(s).");

        return self::SUCCESS;
    }
}
