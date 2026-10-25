<?php

namespace Features\Monitoring\ReceiveHeartbeat\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Enums\MonitorType;
use Features\Monitoring\Shared\Support\CheckResult;
use Features\Monitoring\Shared\Support\MonitorStatusRecorder;
use Infrastructure\Security\Middleware\IpWhitelist;
use InvalidArgumentException;

class ReceiveHeartbeatHandler
{
    public function __construct(
        private readonly MonitorStatusRecorder $recorder
    ) {}

    /**
     * Record a ping. Returns false when the monitor is paused and the ping
     * was ignored.
     *
     * @throws InvalidArgumentException
     */
    public function __invoke(ReceiveHeartbeat $command): bool
    {
        /** @var Monitor $monitor */
        $monitor = Monitor::query()
            ->withoutOrganization()
            ->where('type', MonitorType::HEARTBEAT->value)
            ->where('heartbeat_token', $command->token)
            ->whereHas('organization', fn ($query) => $query->where('is_active', true))
            ->firstOrFail();

        // The allow-list belongs to each monitor; ip.whitelist only takes lists
        // written in the route.
        if (! IpWhitelist::allows($command->ip, $monitor->allowed_ips ?? [])) {
            throw new InvalidArgumentException('This IP address is not allowed to send heartbeats for this monitor.', 403);
        }

        if ($monitor->is_paused) {
            return false;
        }

        if ($command->event === 'start') {
            // A run that takes too long is checked as soon as its time is up.
            $deadline = $monitor->heartbeat_max_duration_seconds ? now()->addSeconds($monitor->heartbeat_max_duration_seconds) : null;

            $monitor->forceFill([
                'last_run_started_at' => now(),
                'next_check_at' => $deadline && $monitor->next_check_at?->gt($deadline) ? $deadline : $monitor->next_check_at,
            ])->save();

            return true;
        }

        // Whole seconds: the start is stored to the second.
        $durationMs = $monitor->runIsInProgress() ? (now()->getTimestamp() - $monitor->last_run_started_at->getTimestamp()) * 1000 : null;
        $failed = $command->event === 'fail' || ($command->exitCode !== null && $command->exitCode !== 0);

        $monitor->forceFill([
            'last_heartbeat_at' => now(),
            'next_check_at' => $monitor->nextCheckFrom(now()),
            'last_run_duration_ms' => $durationMs ?? $monitor->last_run_duration_ms,
            'last_run_exit_code' => $command->exitCode ?? ($failed ? 1 : 0),
        ])->save();

        $this->recorder->record($monitor, $failed
            ? CheckResult::down($command->exitCode !== null
                ? sprintf('The job failed with exit code %d.', $command->exitCode)
                : 'The job reported a failure.', null, $durationMs)
            : CheckResult::up(null, $durationMs));

        return true;
    }
}
