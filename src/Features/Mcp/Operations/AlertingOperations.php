<?php

namespace Features\Mcp\Operations;

use Features\Monitoring\Infrastructure\Eloquent\Models\EscalationPolicy;
use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Features\Monitoring\Infrastructure\Eloquent\Models\OnCallOverride;
use Features\Monitoring\Infrastructure\Eloquent\Models\OnCallSchedule;

final class AlertingOperations
{
    // Provider configuration and delivery errors may contain credentials.
    private const array CHANNEL_FIELDS = [
        'id', 'name', 'type', 'events.*', 'is_default', 'is_enabled',
        'quiet_hours.start', 'quiet_hours.end', 'quiet_hours.timezone',
        'monitors_count', 'last_delivery.at', 'last_delivery.status', 'created_at', 'updated_at',
    ];

    private const array SCHEDULE_FIELDS = [
        'id', 'name', 'timezone', 'rotation', 'starts_at',
        'participants.*.id', 'participants.*.name',
        'shifts.*.user_id', 'shifts.*.user_name', 'shifts.*.starts_at', 'shifts.*.ends_at', 'shifts.*.override_id',
        'overrides.*.id', 'overrides.*.user_id', 'overrides.*.user_name',
        'overrides.*.starts_at', 'overrides.*.ends_at', 'overrides.*.note', 'created_at', 'updated_at',
    ];

    private const array POLICY_FIELDS = [
        'id', 'name', 'steps.*.delay_minutes', 'steps.*.channel_ids.*', 'steps.*.user_ids.*',
        'steps.*.schedule_ids.*', 'monitors_count', 'created_at', 'updated_at',
    ];

    private const array CHANNEL_SETTINGS = [
        'events' => 'array', 'quiet_hours' => 'object', 'is_default' => 'boolean', 'is_enabled' => 'boolean',
    ];

    private const array SCHEDULE_SETTINGS = [
        'timezone' => 'string', 'rotation' => 'string', 'starts_at' => 'string', 'participants' => 'array',
    ];

    private const array REPORT_SETTINGS = ['data.weekly_report', 'data.monthly_report'];

    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        return [
            'list_notification_channels' => [
                'description' => 'List the connected organization’s alert delivery channels and check their enabled and last-delivery states.',
                'scope' => 'notifications.read',
                'route' => 'api.v1.notification-channels.index',
                'input' => [],
                'output' => self::paths('data.*', self::CHANNEL_FIELDS),
            ],
            'get_notification_channel' => [
                'description' => 'Get an alert channel, subscribed events, quiet hours, and delivery state.',
                'scope' => 'notifications.read',
                'route' => 'api.v1.notification-channels.show',
                'input' => ['notification_channel_id' => 'uuid!'],
                'params' => ['notificationChannel' => 'notification_channel_id'],
                'output' => self::paths('data', self::CHANNEL_FIELDS),
            ],
            'create_notification_channel' => [
                'description' => 'Request a notification channel with its delivery type and configuration. Quiet hours accept start, end, and timezone.',
                'scope' => 'notifications.write',
                'route' => 'api.v1.notification-channels.store',
                'input' => ['name' => 'string!', 'type' => 'string!', 'config' => 'object', ...self::CHANNEL_SETTINGS],
                'output' => self::paths('data', self::CHANNEL_FIELDS),
                'permission' => 'alerting.manage',
                'approval' => true,
            ],
            'update_notification_channel' => [
                'description' => 'Request changes to a channel’s destination, routing, or delivery settings. Kule keeps the existing channel type.',
                'scope' => 'notifications.write',
                'route' => 'api.v1.notification-channels.update',
                'input' => [
                    'notification_channel_id' => 'uuid!', 'name' => 'string', 'config' => 'object', ...self::CHANNEL_SETTINGS,
                ],
                'params' => ['notificationChannel' => 'notification_channel_id'],
                'output' => self::paths('data', self::CHANNEL_FIELDS),
                'permission' => 'alerting.manage',
                'targets' => ['notification_channel_id' => NotificationChannel::class],
                'approval' => true,
            ],
            'rename_notification_channel' => [
                'description' => 'Rename an alert channel. The delivery destination and settings are preserved.',
                'scope' => 'notifications.write',
                'route' => 'api.v1.notification-channels.update',
                'input' => ['notification_channel_id' => 'uuid!', 'name' => 'string!'],
                'params' => ['notificationChannel' => 'notification_channel_id'],
                'output' => self::paths('data', self::CHANNEL_FIELDS),
                'permission' => 'alerting.manage',
            ],
            'delete_notification_channel' => [
                'description' => 'Request deletion of an alert channel.',
                'scope' => 'notifications.write',
                'route' => 'api.v1.notification-channels.destroy',
                'input' => ['notification_channel_id' => 'uuid!'],
                'params' => ['notificationChannel' => 'notification_channel_id'],
                'output' => [],
                'permission' => 'alerting.manage',
                'targets' => ['notification_channel_id' => NotificationChannel::class],
                'approval' => true,
            ],
            'test_notification_channel' => [
                'description' => 'Request delivery of a real test alert to the configured destination. Some providers create and resolve a test incident.',
                'scope' => 'notifications.write',
                'route' => 'api.v1.notification-channels.test',
                'input' => ['notification_channel_id' => 'uuid!'],
                'params' => ['notificationChannel' => 'notification_channel_id'],
                'output' => self::paths('data', self::CHANNEL_FIELDS),
                'permission' => 'alerting.manage',
                'targets' => ['notification_channel_id' => NotificationChannel::class],
                'approval' => true,
            ],
            'get_monitoring_settings' => [
                'description' => 'Get the organization’s weekly and monthly monitoring report delivery preferences.',
                'scope' => 'notifications.read',
                'route' => 'api.v1.monitoring.settings.show',
                'input' => [],
                'output' => self::REPORT_SETTINGS,
            ],
            'update_monitoring_settings' => [
                'description' => 'Update weekly and monthly monitoring report preferences for the organization.',
                'scope' => 'notifications.write',
                'route' => 'api.v1.monitoring.settings.update',
                'input' => ['weekly_report' => 'boolean', 'monthly_report' => 'boolean'],
                'output' => self::REPORT_SETTINGS,
                'role' => 'admin',
            ],
            'manage_device_push' => [
                'description' => 'Open Kule’s notification settings to grant or revoke push notification access on this device.',
                'scope' => 'notifications.read',
                'handoff' => '/settings/notifications',
                'input' => [],
                'output' => [],
            ],
            'list_on_call_schedules' => [
                'description' => 'List on-call schedules, participants, shifts, and overrides for the connected organization.',
                'scope' => 'on_call.read',
                'route' => 'api.v1.on-call-schedules.index',
                'input' => [],
                'output' => self::paths('data.*', self::SCHEDULE_FIELDS),
            ],
            'get_on_call_schedule' => [
                'description' => 'Get one on-call schedule, with its rotation, upcoming shifts, and overrides.',
                'scope' => 'on_call.read',
                'route' => 'api.v1.on-call-schedules.show',
                'input' => ['on_call_schedule_id' => 'uuid!'],
                'params' => ['onCallSchedule' => 'on_call_schedule_id'],
                'output' => self::paths('data', self::SCHEDULE_FIELDS),
            ],
            'get_current_on_call' => [
                'description' => 'Find the current shift or first upcoming shift for an on-call schedule, taking overrides into account.',
                'scope' => 'on_call.read',
                'route' => 'api.v1.on-call-schedules.show',
                'input' => ['on_call_schedule_id' => 'uuid!'],
                'params' => ['onCallSchedule' => 'on_call_schedule_id'],
                'output' => [
                    'data.id', 'data.name', 'data.timezone', 'data.shifts.0.user_id', 'data.shifts.0.user_name',
                    'data.shifts.0.starts_at', 'data.shifts.0.ends_at', 'data.shifts.0.override_id',
                ],
            ],
            'create_on_call_schedule' => [
                'description' => 'Request an on-call schedule with a daily or weekly rotation, ISO 8601 start, and participant user IDs in rotation order.',
                'scope' => 'on_call.write',
                'route' => 'api.v1.on-call-schedules.store',
                'input' => [
                    'name' => 'string!', 'timezone' => 'string', 'rotation' => 'string!',
                    'starts_at' => 'string!', 'participants' => 'array!',
                ],
                'output' => self::paths('data', self::SCHEDULE_FIELDS),
                'permission' => 'alerting.manage',
                'approval' => true,
            ],
            'update_on_call_schedule' => [
                'description' => 'Request changes to an on-call rotation or participants. These changes can alter who receives alerts.',
                'scope' => 'on_call.write',
                'route' => 'api.v1.on-call-schedules.update',
                'input' => ['on_call_schedule_id' => 'uuid!', 'name' => 'string', ...self::SCHEDULE_SETTINGS],
                'params' => ['onCallSchedule' => 'on_call_schedule_id'],
                'output' => self::paths('data', self::SCHEDULE_FIELDS),
                'permission' => 'alerting.manage',
                'targets' => ['on_call_schedule_id' => OnCallSchedule::class],
                'approval' => true,
            ],
            'rename_on_call_schedule' => [
                'description' => 'Change the displayed name of an on-call schedule.',
                'scope' => 'on_call.write',
                'route' => 'api.v1.on-call-schedules.update',
                'input' => ['on_call_schedule_id' => 'uuid!', 'name' => 'string!'],
                'params' => ['onCallSchedule' => 'on_call_schedule_id'],
                'output' => self::paths('data', self::SCHEDULE_FIELDS),
                'permission' => 'alerting.manage',
            ],
            'delete_on_call_schedule' => [
                'description' => 'Request deletion of an on-call schedule.',
                'scope' => 'on_call.write',
                'route' => 'api.v1.on-call-schedules.destroy',
                'input' => ['on_call_schedule_id' => 'uuid!'],
                'params' => ['onCallSchedule' => 'on_call_schedule_id'],
                'output' => [],
                'permission' => 'alerting.manage',
                'targets' => ['on_call_schedule_id' => OnCallSchedule::class],
                'approval' => true,
            ],
            'create_on_call_override' => [
                'description' => 'Request temporary on-call coverage by another team member between two ISO 8601 timestamps.',
                'scope' => 'on_call.write',
                'route' => 'api.v1.on-call-schedules.overrides.store',
                'input' => [
                    'on_call_schedule_id' => 'uuid!', 'user_id' => 'uuid!',
                    'starts_at' => 'string!', 'ends_at' => 'string!', 'note' => 'string',
                ],
                'params' => ['onCallSchedule' => 'on_call_schedule_id'],
                'output' => self::paths('data', self::SCHEDULE_FIELDS),
                'permission' => 'alerting.manage',
                'targets' => ['on_call_schedule_id' => OnCallSchedule::class],
                'approval' => true,
            ],
            'delete_on_call_override' => [
                'description' => 'Request removal of temporary on-call coverage, restoring the regular rotation.',
                'scope' => 'on_call.write',
                'route' => 'api.v1.on-call-schedules.overrides.destroy',
                'input' => ['on_call_schedule_id' => 'uuid!', 'override_id' => 'uuid!'],
                'params' => ['onCallSchedule' => 'on_call_schedule_id', 'override' => 'override_id'],
                'output' => [],
                'permission' => 'alerting.manage',
                'targets' => ['on_call_schedule_id' => OnCallSchedule::class, 'override_id' => OnCallOverride::class],
                'approval' => true,
            ],
            'manage_on_call_calendar' => [
                'description' => 'Open Kule to view, copy, or regenerate a private calendar subscription link.',
                'scope' => 'on_call.write',
                'handoff' => '/settings/on-call',
                'input' => [],
                'output' => [],
                'permission' => 'alerting.manage',
            ],
            'list_escalation_policies' => [
                'description' => 'List escalation policies and their steps, including routing to channels, members, and schedules.',
                'scope' => 'escalation.read',
                'route' => 'api.v1.escalation-policies.index',
                'input' => [],
                'output' => self::paths('data.*', self::POLICY_FIELDS),
            ],
            'get_escalation_policy' => [
                'description' => 'Get the alert timing and targets in an escalation policy.',
                'scope' => 'escalation.read',
                'route' => 'api.v1.escalation-policies.show',
                'input' => ['escalation_policy_id' => 'uuid!'],
                'params' => ['escalationPolicy' => 'escalation_policy_id'],
                'output' => self::paths('data', self::POLICY_FIELDS),
            ],
            'create_escalation_policy' => [
                'description' => 'Request a new escalation policy with ordered steps. Each step has delay_minutes and one or more channel_ids, user_ids, or schedule_ids.',
                'scope' => 'escalation.write',
                'route' => 'api.v1.escalation-policies.store',
                'input' => ['name' => 'string!', 'steps' => 'array!'],
                'output' => self::paths('data', self::POLICY_FIELDS),
                'permission' => 'alerting.manage',
                'approval' => true,
            ],
            'update_escalation_policy' => [
                'description' => 'Request changes to escalation timing or to the channels, schedules, and members that receive alerts.',
                'scope' => 'escalation.write',
                'route' => 'api.v1.escalation-policies.update',
                'input' => ['escalation_policy_id' => 'uuid!', 'name' => 'string', 'steps' => 'array'],
                'params' => ['escalationPolicy' => 'escalation_policy_id'],
                'output' => self::paths('data', self::POLICY_FIELDS),
                'permission' => 'alerting.manage',
                'targets' => ['escalation_policy_id' => EscalationPolicy::class],
                'approval' => true,
            ],
            'rename_escalation_policy' => [
                'description' => 'Change the displayed name of an escalation policy.',
                'scope' => 'escalation.write',
                'route' => 'api.v1.escalation-policies.update',
                'input' => ['escalation_policy_id' => 'uuid!', 'name' => 'string!'],
                'params' => ['escalationPolicy' => 'escalation_policy_id'],
                'output' => self::paths('data', self::POLICY_FIELDS),
                'permission' => 'alerting.manage',
            ],
            'delete_escalation_policy' => [
                'description' => 'Request deletion of an escalation policy.',
                'scope' => 'escalation.write',
                'route' => 'api.v1.escalation-policies.destroy',
                'input' => ['escalation_policy_id' => 'uuid!'],
                'params' => ['escalationPolicy' => 'escalation_policy_id'],
                'output' => [],
                'permission' => 'alerting.manage',
                'targets' => ['escalation_policy_id' => EscalationPolicy::class],
                'approval' => true,
            ],
        ];
    }

    /**
     * @param  list<string>  $fields
     * @return list<string>
     */
    private static function paths(string $prefix, array $fields): array
    {
        return array_map(static fn (string $field): string => $prefix.'.'.$field, $fields);
    }
}
