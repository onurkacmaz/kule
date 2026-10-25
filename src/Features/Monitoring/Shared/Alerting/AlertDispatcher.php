<?php

namespace Features\Monitoring\Shared\Alerting;

use App\Models\Organization;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Features\Monitoring\Shared\Enums\AlertKind;
use Features\Monitoring\Shared\Notifications\MonitorAlertNotification;
use Features\Monitoring\Shared\Support\OrganizationPreferences;
use Features\Monitoring\Shared\Support\TeamRecipients;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;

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

        // Planned work is not an outage.
        if (! $monitor || ($alert->kind->isAboutAvailability() && $monitor->isUnderMaintenance())) {
            return;
        }

        $this->send($alert, $this->channelsFor($monitor));
    }

    /**
     * Alerts that have no dedicated e-mail (expirations, slow monitors...):
     * e-mail the team, unless the organization turned e-mails off, and route
     * them to the channels.
     */
    public function dispatchToTeamAndChannels(Alert $alert): void
    {
        $organization = Organization::query()->find($alert->organizationId);

        if (! $organization) {
            return;
        }

        if ((new OrganizationPreferences($organization))->wantsEmail()) {
            Notification::send(TeamRecipients::for($organization), new MonitorAlertNotification($alert));
        }

        $this->dispatch($alert);
    }

    /**
     * Queue the alert on the given channels, skipping the ones that are off,
     * do not want this kind of alert, or are in their quiet hours (only
     * critical alerts and tests go through then).
     *
     * @param  iterable<NotificationChannel>  $channels
     */
    public function send(Alert $alert, iterable $channels): void
    {
        $urgent = $alert->kind->severity() === 'critical' || $alert->kind === AlertKind::TEST;

        foreach ($channels as $channel) {
            if ($channel->is_enabled && $channel->organization_id === $alert->organizationId && $channel->accepts($alert->kind) && ($urgent || ! $channel->isQuiet())) {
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
