<?php

namespace Features\Monitoring\ReceiveInboundAlert\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Enums\IncidentStatus;
use Features\Monitoring\Shared\Enums\MonitorStatus;
use Features\Monitoring\Shared\Enums\MonitorType;
use Features\Monitoring\Shared\Support\CheckResult;
use Features\Monitoring\Shared\Support\Inbound\InboundAdapters;
use Features\Monitoring\Shared\Support\Inbound\InboundState;
use Features\Monitoring\Shared\Support\MonitorStatusRecorder;
use Infrastructure\Security\Middleware\IpWhitelist;
use InvalidArgumentException;

class ReceiveInboundAlertHandler
{
    public function __construct(
        private readonly MonitorStatusRecorder $recorder
    ) {}

    /**
     * Record an external alert. Returns the response status: "recorded" when
     * the monitor changed state, "ignored" when it was already up, or
     * "paused" when the alert was dropped.
     */
    public function __invoke(ReceiveInboundAlert $command): string
    {
        /** @var Monitor $monitor */
        $monitor = Monitor::query()
            ->withoutOrganization()
            ->where('type', MonitorType::INBOUND->value)
            ->where('inbound_token', $command->token)
            ->whereHas('organization', fn ($query) => $query->where('is_active', true))
            ->firstOrFail();

        // The allow-list belongs to each monitor; ip.whitelist only takes lists
        // written in the route.
        if (! IpWhitelist::allows($command->ip, $monitor->allowed_ips ?? [])) {
            throw new InvalidArgumentException('This IP address is not allowed to send alerts for this monitor.', 403);
        }

        if ($monitor->is_paused) {
            return 'paused';
        }

        $adapter = InboundAdapters::for($monitor->inbound_provider ?? 'generic');
        $signal = $adapter->parse($command->request, $monitor->inbound_secret);

        if ($signal->state === InboundState::FIRING) {
            // The recorder opens one incident while the monitor stays down:
            // provider retries are idempotent.
            $this->recorder->record($monitor, CheckResult::down($signal->title)
                ->withResponse([], $signal->detail ?? ''));

            return 'recorded';
        }

        $open = Incident::query()->withoutOrganization()
            ->where('monitor_id', $monitor->id)
            ->where('status', IncidentStatus::OPEN->value)
            ->exists();

        // A resolution without an outage is a no-op, not a phantom incident.
        if ($monitor->status !== MonitorStatus::DOWN && ! $open) {
            return 'ignored';
        }

        $this->recorder->record($monitor, CheckResult::up());

        return 'recorded';
    }
}
