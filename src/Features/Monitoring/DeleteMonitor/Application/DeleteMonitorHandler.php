<?php

namespace Features\Monitoring\DeleteMonitor\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Enums\IncidentStatus;
use Illuminate\Support\Facades\DB;

class DeleteMonitorHandler
{
    public function __invoke(DeleteMonitor $command): void
    {
        DB::transaction(function () use ($command): void {
            $monitor = Monitor::query()->forOrganization($command->organization->id)->findOrFail($command->monitorId);

            // Nothing checks a deleted monitor, so an open incident would never see it recover and
            // would stay ongoing (and keep escalating) for good: it ends with the monitor. The
            // history is kept; no recovery alert goes out, the site did not recover.
            Incident::query()->withoutOrganization()
                ->where('monitor_id', $monitor->id)
                ->where('status', IncidentStatus::OPEN->value)
                ->update(['status' => IncidentStatus::RESOLVED->value, 'resolved_at' => now()]);

            $monitor->delete();
        });
    }
}
