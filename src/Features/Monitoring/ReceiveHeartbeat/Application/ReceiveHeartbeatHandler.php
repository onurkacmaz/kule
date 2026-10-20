<?php

namespace Features\Monitoring\ReceiveHeartbeat\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Enums\MonitorType;
use Features\Monitoring\Shared\Support\CheckResult;
use Features\Monitoring\Shared\Support\MonitorStatusRecorder;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\IpUtils;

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

        // Same matching as the boilerplate's ip.whitelist middleware, but the
        // allow-list belongs to each monitor.
        $allowedIps = $monitor->allowed_ips ?? [];

        if ($allowedIps !== [] && (! $command->ip || ! IpUtils::checkIp($command->ip, $allowedIps))) {
            throw new InvalidArgumentException('This IP address is not allowed to send heartbeats for this monitor.', 403);
        }

        if ($monitor->is_paused) {
            return false;
        }

        $monitor->forceFill([
            'last_heartbeat_at' => now(),
            'next_check_at' => $monitor->nextCheckFrom(now()),
        ])->save();

        $this->recorder->record($monitor, CheckResult::up());

        return true;
    }
}
