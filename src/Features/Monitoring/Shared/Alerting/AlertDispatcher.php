<?php

namespace Features\Monitoring\Shared\Alerting;

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Illuminate\Support\Collection;

/**
 * Routes alerts to notification channels: the channels a monitor picked, or
 * the organization's default channels when it picked none.
 */
class AlertDispatcher
{
    public function dispatch(Alert $alert): void
    {
        if ($alert->monitorId === null) {
            return;
        }

        /** @var Monitor|null $monitor */
        $monitor = Monitor::query()->withoutOrganization()->withTrashed()->find($alert->monitorId);

        if (! $monitor) {
            return;
        }

        $this->send($alert, $this->channelsFor($monitor));
    }

    /**
     * Queue the alert on the given channels, skipping the ones that are off
     * or do not want this kind of alert.
     *
     * @param  iterable<NotificationChannel>  $channels
     */
    public function send(Alert $alert, iterable $channels): void
    {
        foreach ($channels as $channel) {
            if ($channel->is_enabled && $channel->organization_id === $alert->organizationId && $channel->accepts($alert->kind)) {
                DeliverAlertJob::dispatch($channel->id, $alert);
            }
        }
    }

    /**
     * @return Collection<int, NotificationChannel>
     */
    public function channelsFor(Monitor $monitor): Collection
    {
        $assigned = $monitor->notificationChannels()->withoutOrganization()->get();

        if ($assigned->isNotEmpty()) {
            return $assigned;
        }

        return NotificationChannel::query()
            ->forOrganization($monitor->organization_id)
            ->where('is_default', true)
            ->orderBy('created_at')
            ->get();
    }
}
