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
     * @param  list<string>|null  $channelIds
     */
    public static function sync(Monitor $monitor, ?array $channelIds): void
    {
        $monitor->notificationChannels()->sync($channelIds ?? []);
    }
}
