<?php

namespace Features\Monitoring\UpdateMonitor\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Support\MonitorChannels;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UpdateMonitorHandler
{
    /**
     * Settings whose change makes the next check due right away.
     */
    private const array CHECK_SETTINGS = ['url', 'method', 'expected_status', 'keyword', 'timeout_seconds', 'interval_seconds'];

    /**
     * @throws ValidationException
     */
    public function __invoke(UpdateMonitor $command): Monitor
    {
        /** @var Monitor $monitor */
        $monitor = Monitor::query()->forOrganization($command->organization->id)->findOrFail($command->monitorId);

        $changesChannels = array_key_exists('notification_channel_ids', $command->data);
        $channelIds = $command->data['notification_channel_ids'] ?? null;

        if ($changesChannels) {
            MonitorChannels::validate($command->organization->id, $channelIds);
        }

        $monitor->fill(Arr::except($command->data, ['notification_channel_ids']));

        // Another host has its own certificate and registration.
        if ($monitor->isDirty('url')) {
            $monitor->forceFill([
                'certificate_expires_at' => null, 'certificate_issuer' => null, 'certificate_checked_at' => null, 'certificate_error' => null, 'certificate_alerted_days' => null,
                'domain_expires_at' => null, 'domain_registrar' => null, 'domain_checked_at' => null, 'domain_error' => null, 'domain_alerted_days' => null,
            ]);
        }

        if (! $monitor->is_paused) {
            if ($monitor->isHeartbeat() && $monitor->isDirty(['interval_seconds', 'heartbeat_grace_seconds'])) {
                $monitor->next_check_at = $monitor->nextCheckFrom($monitor->last_heartbeat_at ?? now());
            } elseif (! $monitor->isHeartbeat() && $monitor->isDirty(self::CHECK_SETTINGS)) {
                $monitor->next_check_at = now();
            }
        }

        DB::transaction(function () use ($monitor, $changesChannels, $channelIds): void {
            $monitor->save();

            if ($changesChannels) {
                MonitorChannels::sync($monitor, $channelIds);
            }
        });

        return $monitor->fresh('notificationChannels');
    }
}
