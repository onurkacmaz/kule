<?php

namespace Features\Monitoring\CreateMonitor\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Enums\MonitorType;
use Features\Monitoring\Shared\Support\MonitorChannels;
use Features\Monitoring\Shared\Support\MonitoringLimits;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class CreateMonitorHandler
{
    /**
     * @throws InvalidArgumentException|ValidationException
     */
    public function __invoke(CreateMonitor $command): Monitor
    {
        $limits = new MonitoringLimits($command->organization);
        $isHeartbeat = $command->type === MonitorType::HEARTBEAT;
        $isInbound = $command->type === MonitorType::INBOUND;

        if ($isHeartbeat && ! $limits->hasFeature(MonitoringLimits::FEATURE_HEARTBEAT_MONITORS)) {
            throw new InvalidArgumentException('Heartbeat monitors are not included in your plan.', 402);
        }

        if ($command->type === MonitorType::BROWSER) {
            if (! $limits->hasFeature(MonitoringLimits::FEATURE_BROWSER_CHECKS)) {
                throw new InvalidArgumentException('Browser monitors are not included in your plan.', 402);
            }

            if ($limits->hasReached('browser_monitors')) {
                throw new InvalidArgumentException(__('You have reached the limit for :resource.', ['resource' => __('browser monitors')]), 429);
            }
        }

        if ($command->type === MonitorType::API_FLOW && ! $limits->hasFeature(MonitoringLimits::FEATURE_MULTI_STEP_CHECKS)) {
            throw new InvalidArgumentException('Multi-step API checks are not included in your plan.', 403);
        }

        $channelIds = $command->attributes['notification_channel_ids'] ?? null;
        MonitorChannels::validate($command->organization->id, $channelIds);
        MonitorChannels::validatePolicy($command->organization->id, $command->attributes['escalation_policy_id'] ?? null);
        MonitorChannels::validateParent($command->organization->id, null, $command->attributes['parent_monitor_id'] ?? null);

        $monitor = new Monitor([
            ...Arr::except($command->attributes, ['notification_channel_ids']),
            'organization_id' => $command->organization->id,
            'created_by' => $command->creator->id,
            'type' => $command->type,
            'interval_seconds' => $command->attributes['interval_seconds']
                ?? max((int) config('monitoring.defaults.min_interval_seconds', 300), $limits->minIntervalSeconds()),
        ]);

        if ($isHeartbeat || $isInbound) {
            $monitor->url = null;
            // A missed ping or a firing alert is already a failure; do not wait
            // for a second one.
            $monitor->failure_threshold = $command->attributes['failure_threshold'] ?? 1;

            if ($isHeartbeat) {
                $monitor->heartbeat_token = Str::random(48);
                $monitor->next_check_at = $monitor->nextCheckFrom(now());
            } else {
                $monitor->inbound_token = Str::random(64);
                // Alerts push their own results; nothing polls this monitor.
                $monitor->next_check_at = null;
            }
        } else {
            if (! in_array($command->type, [MonitorType::HTTP, MonitorType::HEARTBEAT], true)) {
                $monitor->url = null;
                $monitor->dns_record_type = $command->type === MonitorType::DNS ? ($command->attributes['dns_record_type'] ?? 'A') : null;
            }

            if ($command->type === MonitorType::SMTP) {
                $monitor->port = $command->attributes['port'] ?? 25;
                $monitor->smtp_security = $command->attributes['smtp_security'] ?? 'starttls';
            }

            if ($command->type === MonitorType::GRPC) {
                $monitor->grpc_tls = $command->attributes['grpc_tls'] ?? true;
            }

            // Check new monitors on the next scheduler run.
            $monitor->next_check_at = now();
        }

        DB::transaction(function () use ($monitor, $channelIds): void {
            $monitor->save();
            MonitorChannels::sync($monitor, $channelIds);
        });

        return $monitor->fresh('notificationChannels');
    }
}
