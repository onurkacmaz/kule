<?php

namespace Features\Monitoring\Shared\Support;

use Features\Monitoring\Infrastructure\Eloquent\Models\EscalationPolicy;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Illuminate\Validation\ValidationException;

/**
 * The notification channels a monitor picked.
 */
final class MonitorChannels
{
    /**
     * Make sure the channels belong to the monitor's organization.
     *
     * @param  list<string>|null  $channelIds
     *
     * @throws ValidationException
     */
    public static function validate(string $organizationId, ?array $channelIds): void
    {
        if (! $channelIds) {
            return;
        }

        $known = NotificationChannel::query()->forOrganization($organizationId)->whereIn('id', $channelIds)->pluck('id')->all();
        $unknown = array_values(array_diff($channelIds, $known));

        if ($unknown !== []) {
            throw ValidationException::withMessages([
                'notification_channel_ids' => __('Unknown notification channels: :channels.', ['channels' => implode(', ', $unknown)]),
            ]);
        }
    }

    /**
     * @throws ValidationException
     */
    public static function validatePolicy(string $organizationId, ?string $policyId): void
    {
        if ($policyId !== null && ! EscalationPolicy::query()->forOrganization($organizationId)->whereKey($policyId)->exists()) {
            throw ValidationException::withMessages(['escalation_policy_id' => __('Unknown escalation policy.')]);
        }
    }

    /**
     * The parent must be another monitor of the organization, and cannot
     * depend on the monitor itself.
     *
     * @throws ValidationException
     */
    public static function validateParent(string $organizationId, ?string $monitorId, ?string $parentId): void
    {
        if ($parentId === null) {
            return;
        }

        $fail = fn (string $message) => throw ValidationException::withMessages(['parent_monitor_id' => $message]);

        if ($parentId === $monitorId) {
            $fail(__('A monitor cannot depend on itself.'));
        }

        $depth = 0;
        $current = Monitor::query()->forOrganization($organizationId)->find($parentId) ?? $fail(__('Unknown monitor.'));

        while ($current?->parent_monitor_id !== null) {
            if ($current->parent_monitor_id === $monitorId) {
                $fail(__('This monitor already depends on :monitor.', ['monitor' => $current->name]));
            }

            if (++$depth >= Monitor::MAX_DEPENDENCY_DEPTH) {
                $fail(__('Dependencies can be :depth levels deep at most.', ['depth' => Monitor::MAX_DEPENDENCY_DEPTH]));
            }

            $current = Monitor::query()->forOrganization($organizationId)->find($current->parent_monitor_id);
        }
    }

    /**
     * @param  list<string>|null  $channelIds
     */
    public static function sync(Monitor $monitor, ?array $channelIds): void
    {
        $monitor->notificationChannels()->sync($channelIds ?? []);
    }
}
