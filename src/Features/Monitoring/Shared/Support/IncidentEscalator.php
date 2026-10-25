<?php

namespace Features\Monitoring\Shared\Support;

use App\Models\Organization;
use App\Models\User;
use Features\Monitoring\Infrastructure\Eloquent\Models\EscalationPolicy;
use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Features\Monitoring\Infrastructure\Eloquent\Models\OnCallSchedule;
use Features\Monitoring\Shared\Alerting\Alert;
use Features\Monitoring\Shared\Alerting\DeliverAlertJob;
use Features\Monitoring\Shared\Enums\AlertKind;
use Features\Monitoring\Shared\Notifications\MonitorAlertNotification;
use Illuminate\Support\Facades\Notification;

/**
 * Walks an open, unacknowledged incident through the escalation policy of
 * its monitor: every step whose delay has passed is notified once.
 */
class IncidentEscalator
{
    /**
     * @return int the number of steps notified now
     */
    public function escalate(Incident $incident): int
    {
        if (! $incident->isOpen() || $incident->acknowledged_at !== null || $incident->isSuppressed()) {
            return 0;
        }

        /** @var Monitor|null $monitor */
        $monitor = Monitor::query()->withoutOrganization()->withTrashed()->find($incident->monitor_id);
        $policy = $monitor?->escalation_policy_id
            ? EscalationPolicy::query()->withoutOrganization()->find($monitor->escalation_policy_id)
            : null;
        $organization = $monitor ? Organization::query()->find($monitor->organization_id) : null;

        if (! $monitor || ! $policy || ! $organization || $monitor->isUnderMaintenance()) {
            return 0;
        }

        $steps = array_values($policy->steps ?? []);
        $notified = 0;

        for ($index = $incident->escalation_step; $index < count($steps); $index++) {
            $step = $steps[$index];

            if ($incident->started_at->copy()->addMinutes((int) $step['delay_minutes'])->isFuture()) {
                break;
            }

            $this->notify($organization, $monitor, $incident, $step, $index + 1);
            $incident->forceFill(['escalation_step' => $index + 1, 'last_escalated_at' => now()])->save();
            $notified++;
        }

        return $notified;
    }

    /**
     * @param  array{delay_minutes: int, channel_ids?: list<string>, user_ids?: list<string>, schedule_ids?: list<string>}  $step
     */
    private function notify(Organization $organization, Monitor $monitor, Incident $incident, array $step, int $level): void
    {
        $preferences = new OrganizationPreferences($organization);
        $alert = Alert::forMonitor(AlertKind::INCIDENT_ESCALATED, $monitor, $incident, $preferences->formatDateTime($incident->started_at), [
            'cause' => $incident->cause,
            'level' => $level,
            'unacknowledged_seconds' => $incident->durationInSeconds(),
        ]);

        // Channels a step names explicitly get the escalation whatever alerts they subscribed to.
        NotificationChannel::query()
            ->forOrganization($organization->id)
            ->whereIn('id', $step['channel_ids'] ?? [])
            ->where('is_enabled', true)
            ->each(fn (NotificationChannel $channel) => DeliverAlertJob::dispatch($channel->id, $alert));

        $userIds = collect($step['user_ids'] ?? [])
            ->merge(OnCallSchedule::query()->forOrganization($organization->id)->whereIn('id', $step['schedule_ids'] ?? [])->get()
                ->map(fn (OnCallSchedule $schedule) => $schedule->currentUserId()))
            ->filter()
            ->unique();

        $members = $organization->users()->pluck('users.id')->push($organization->owner_id)->all();
        $users = User::query()->whereIn('id', $userIds->intersect($members)->values())->get();

        if ($users->isNotEmpty()) {
            Notification::send($users, new MonitorAlertNotification($alert));
        }
    }
}
