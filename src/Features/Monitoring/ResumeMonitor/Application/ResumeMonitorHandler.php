<?php

namespace Features\Monitoring\ResumeMonitor\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Support\PlanReconciler;
use InvalidArgumentException;

class ResumeMonitorHandler
{
    public function __construct(
        private readonly PlanReconciler $reconciler
    ) {}

    /**
     * @throws InvalidArgumentException when the plan does not cover the monitor (402)
     */
    public function __invoke(ResumeMonitor $command): Monitor
    {
        /** @var Monitor $monitor */
        $monitor = Monitor::query()->forOrganization($command->organization->id)->findOrFail($command->monitorId);

        if (! $monitor->is_paused) {
            return $monitor;
        }

        // Monitors paused after a downgrade stay paused until the plan allows them.
        if ($refusal = $this->reconciler->resumeRefusal($command->organization, $monitor)) {
            throw new InvalidArgumentException($refusal, 402);
        }

        $monitor->forceFill([
            'is_paused' => false,
            // HTTP monitors are checked right away; heartbeats get a full
            // interval to send their first ping.
            'next_check_at' => $monitor->isHeartbeat() ? $monitor->nextCheckFrom(now()) : now(),
        ])->save();

        return $monitor;
    }
}
