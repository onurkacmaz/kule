<?php

namespace Features\Monitoring\Shared\Listeners;

use App\Models\Organization;
use App\Models\User;
use Features\Monitoring\Shared\Events\MonitorRecovered;
use Features\Monitoring\Shared\Events\MonitorWentDown;
use Features\Monitoring\Shared\Events\SuppressedOutageReleased;
use Features\Monitoring\Shared\Notifications\MonitorDownNotification;
use Features\Monitoring\Shared\Notifications\MonitorRecoveredNotification;
use Features\Monitoring\Shared\Support\OrganizationPreferences;
use Features\Monitoring\Shared\Support\TeamRecipients;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;

/**
 * E-mails the people on call (owner, admins and members allowed to manage
 * incidents) when a monitor changes state, unless the organization turned
 * e-mail notifications off in its settings. Suppressed incidents (dependency,
 * flapping) are e-mailed only once they are released.
 */
class SendMonitorStatusNotifications
{
    public function subscribe(Dispatcher $events): array
    {
        return [
            MonitorWentDown::class => 'handleDown',
            MonitorRecovered::class => 'handleRecovered',
            SuppressedOutageReleased::class => 'handleReleased',
        ];
    }

    public function handleDown(MonitorWentDown $event): void
    {
        if ($event->incident->isSuppressed()) {
            return;
        }

        $organization = Organization::query()->find($event->monitor->organization_id);

        if (! $organization) {
            return;
        }

        $preferences = new OrganizationPreferences($organization);

        if (! $preferences->wantsEmail()) {
            return;
        }

        Notification::send(
            $this->recipients($organization),
            new MonitorDownNotification($event->monitor, $event->incident, $preferences->formatDateTime($event->incident->started_at)),
        );
    }

    public function handleRecovered(MonitorRecovered $event): void
    {
        if ($event->incident?->isSuppressed()) {
            return;
        }

        $organization = Organization::query()->find($event->monitor->organization_id);

        if (! $organization) {
            return;
        }

        $preferences = new OrganizationPreferences($organization);

        if (! $preferences->wantsEmail()) {
            return;
        }

        Notification::send(
            $this->recipients($organization),
            new MonitorRecoveredNotification($event->monitor, $event->incident, $preferences->formatDateTime($event->incident?->resolved_at ?? now())),
        );
    }

    public function handleReleased(SuppressedOutageReleased $event): void
    {
        $this->handleDown(new MonitorWentDown($event->monitor, $event->incident));
    }

    /**
     * @return Collection<int, User>
     */
    private function recipients(Organization $organization): Collection
    {
        return TeamRecipients::for($organization);
    }
}
