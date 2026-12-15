<?php

namespace Features\Mcp\Operations;

use Features\Monitoring\Infrastructure\Eloquent\Models\EscalationPolicy;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;

final class MonitorOperations
{
    private const array MONITOR_FIELDS = [
        'data.id', 'data.name', 'data.type', 'data.status', 'data.is_paused',
        'data.tags.*', 'data.interval_seconds', 'data.timeout_seconds', 'data.failure_threshold',
        'data.slo_target', 'data.last_checked_at', 'data.next_check_at',
    ];

    private const array MONITOR_INPUT = [
        'url' => 'string',
        'method' => 'string',
        'expected_status' => 'integer',
        'keyword' => 'string',
        'timeout_seconds' => 'integer',
        'interval_seconds' => 'integer',
        'failure_threshold' => 'integer',
        'heartbeat_grace_seconds' => 'integer',
        'heartbeat_max_duration_seconds' => 'integer',
        'inbound_provider' => 'string',
        'inbound_secret' => 'string',
        'allowed_ips' => 'array',
        'slowdown_alerts' => 'boolean',
        'parent_monitor_id' => 'uuid?',
        'tags' => 'array',
        'slo_target' => 'number?',
        'regions' => 'array',
        'host' => 'string',
        'port' => 'integer',
        'smtp_security' => 'string',
        'udp_payload' => 'string',
        'udp_expect' => 'string',
        'grpc_service' => 'string',
        'grpc_tls' => 'boolean',
        'dns_record_type' => 'string',
        'dns_expected_value' => 'string',
        'request_headers' => 'object',
        'request_body' => 'string',
        'request_auth' => 'object',
        'follow_redirects' => 'boolean',
        'assertions' => 'array',
        'degraded_threshold_ms' => 'integer',
        'certificate_alert_days' => 'integer',
        'domain_alert_days' => 'integer',
        'steps' => 'array',
        'browser_steps' => 'array',
    ];

    private const array CHECK_FIELDS = [
        'data.*.id', 'data.*.monitor_id', 'data.*.status', 'data.*.status_code',
        'data.*.response_time_ms', 'data.*.region', 'data.*.checked_at', 'data.*.has_screenshot',
    ];

    private const array PAGINATION_FIELDS = [
        'meta.current_page', 'meta.last_page', 'meta.per_page', 'meta.total', 'meta.from', 'meta.to',
    ];

    private const array REPORT_FILTERS = [
        'from' => 'string', 'to' => 'string', 'tag' => 'string', 'monitor' => 'uuid',
    ];

    private const array REPORT_PAGINATION = [
        'page' => 'integer', 'per_page' => 'integer',
    ];

    private const array REPORT_PERIOD = [
        'data.range.from', 'data.range.to', 'data.range.days', 'data.range.timezone',
        'data.range.data_from', 'data.range.retention_days',
    ];

    private const array REPORT_TOTALS = [
        'data.totals.monitors', 'data.totals.checks', 'data.totals.uptime_percentage',
        'data.totals.incidents', 'data.totals.downtime_seconds', 'data.totals.mtta_seconds',
        'data.totals.mttr_seconds', 'data.totals.acknowledged_percentage', 'data.totals.p95_ms',
    ];

    private const array REPORT_PAGE = [
        'data.pagination.page', 'data.pagination.per_page', 'data.pagination.total', 'data.pagination.next_page',
    ];

    private const array REPORT_ROWS = [
        'data.monitors.*.monitor_id', 'data.monitors.*.name', 'data.monitors.*.uptime_percentage',
        'data.monitors.*.checks', 'data.monitors.*.failed_checks', 'data.monitors.*.avg_response_time_ms',
        'data.monitors.*.p95_ms', 'data.monitors.*.incidents', 'data.monitors.*.downtime_seconds',
        'data.monitors.*.mtta_seconds', 'data.monitors.*.mttr_seconds', 'data.monitors.*.slo_target', 'data.monitors.*.slo_met',
    ];

    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        return [
            'create_monitor' => [
                'description' => 'Create a monitor. Supply the desired monitor type and its settings. Kule applies current plan limits and URL validation.',
                'scope' => 'monitors.write',
                'permission' => 'monitors.manage',
                'route' => 'api.v1.monitors.store',
                'input' => ['name' => 'string!', 'type' => 'string', ...self::MONITOR_INPUT],
                'output' => self::MONITOR_FIELDS,
            ],
            'update_monitor' => [
                'description' => 'Update the supplied settings for an existing monitor without changing its type. Use set_monitor_alert_routing for delivery changes.',
                'scope' => 'monitors.write',
                'permission' => 'monitors.manage',
                'route' => 'api.v1.monitors.update',
                'params' => ['monitor' => 'monitor_id'],
                'input' => ['monitor_id' => 'uuid!', 'name' => 'string', ...self::MONITOR_INPUT],
                'output' => self::MONITOR_FIELDS,
            ],
            'set_monitor_alert_routing' => [
                'description' => 'Change a monitor notification channel list or escalation policy. Kule asks for confirmation before applying the change.',
                'scope' => 'monitors.write',
                'permission' => 'monitors.manage',
                'route' => 'api.v1.monitors.update',
                'params' => ['monitor' => 'monitor_id'],
                'input' => ['monitor_id' => 'uuid!', 'notification_channel_ids' => 'array', 'escalation_policy_id' => 'uuid?'],
                'output' => [...self::MONITOR_FIELDS, 'data.notification_channel_ids.*', 'data.escalation_policy_id'],
                'targets' => [
                    'monitor_id' => Monitor::class,
                    'notification_channel_ids' => NotificationChannel::class,
                    'escalation_policy_id' => EscalationPolicy::class,
                ],
                'approval' => true,
            ],
            'pause_monitor' => [
                'description' => 'Pause the scheduled checks for one monitor.',
                'scope' => 'monitors.write',
                'permission' => 'monitors.manage',
                'route' => 'api.v1.monitors.pause',
                'params' => ['monitor' => 'monitor_id'],
                'input' => ['monitor_id' => 'uuid!'],
                'output' => self::MONITOR_FIELDS,
            ],
            'resume_monitor' => [
                'description' => 'Resume the scheduled checks for one paused monitor. Current plan limits apply.',
                'scope' => 'monitors.write',
                'permission' => 'monitors.manage',
                'route' => 'api.v1.monitors.resume',
                'params' => ['monitor' => 'monitor_id'],
                'input' => ['monitor_id' => 'uuid!'],
                'output' => self::MONITOR_FIELDS,
            ],
            'delete_monitor' => [
                'description' => 'Request confirmation in Kule to delete a monitor.',
                'scope' => 'monitors.write',
                'permission' => 'monitors.manage',
                'route' => 'api.v1.monitors.destroy',
                'params' => ['monitor' => 'monitor_id'],
                'input' => ['monitor_id' => 'uuid!'],
                'output' => [],
                'targets' => ['monitor_id' => Monitor::class],
                'approval' => true,
            ],
            'bulk_update_monitors' => [
                'description' => 'Request confirmation for pause, resume, delete, add_tags or remove_tags on up to 100 explicit monitor IDs.',
                'scope' => 'monitors.write',
                'permission' => 'monitors.manage',
                'route' => 'api.v1.monitors.bulk',
                'input' => ['action' => 'string!', 'monitor_ids' => 'array!', 'tags' => 'array'],
                'output' => ['data.updated.*', 'data.skipped.*.id', 'data.skipped.*.reason'],
                'targets' => ['monitor_ids' => Monitor::class],
                'approval' => true,
            ],
            'import_monitors' => [
                'description' => 'Request confirmation to import a CSV with name and url columns. Use Kule directly when importing from an account that requires credentials.',
                'scope' => 'monitors.write',
                'permission' => 'monitors.manage',
                'route' => 'api.v1.monitors.import',
                'input' => ['content' => 'string!'],
                'defaults' => ['source' => 'csv'],
                'output' => ['data.created.*', 'data.skipped.*.row'],
                'approval' => true,
            ],
            'open_provider_monitor_import' => [
                'description' => 'Open Kule to import monitors from UptimeRobot without sharing its API key with your assistant.',
                'scope' => 'monitors.write',
                'permission' => 'monitors.manage',
                'input' => [],
                'handoff' => '/monitors',
            ],
            'get_monitor_checks' => [
                'description' => 'List recent check outcomes for a monitor, with status, response time, region and screenshot availability.',
                'scope' => 'monitors.read',
                'route' => 'api.v1.monitors.checks',
                'params' => ['monitor' => 'monitor_id'],
                'input' => ['monitor_id' => 'uuid!', 'status' => 'string', 'page' => 'integer', 'per_page' => 'integer'],
                'output' => [...self::CHECK_FIELDS, ...self::PAGINATION_FIELDS],
            ],
            'get_check_screenshot' => [
                'description' => 'Open Kule to review a browser check screenshot in your authenticated session.',
                'scope' => 'monitors.read',
                'input' => [],
                'handoff' => '/monitors',
            ],
            'get_monitor_uptime' => [
                'description' => 'Get aggregate and daily monitor uptime for the last 1 to 90 days in the organization time zone.',
                'scope' => 'monitors.read',
                'route' => 'api.v1.monitors.uptime',
                'params' => ['monitor' => 'monitor_id'],
                'input' => ['monitor_id' => 'uuid!', 'days' => 'integer'],
                'output' => [
                    'data.monitor_id', 'data.timezone', 'data.uptime_percentage', 'data.checks', 'data.failed',
                    'data.days.*.date', 'data.days.*.checks', 'data.days.*.failed',
                    'data.days.*.uptime_percentage', 'data.days.*.avg_response_time_ms',
                ],
            ],
            'get_monitor_performance' => [
                'description' => 'Get response time percentiles for one monitor for period 24h, 7d or 30d.',
                'scope' => 'monitors.read',
                'handler' => MonitorReportAnalysis::class,
                'handler_method' => 'monitorPerformance',
                'input' => ['monitor_id' => 'uuid!', 'period' => 'string'],
                'output' => [
                    'data.period', 'data.bucket_hours', 'data.regions.*',
                    'data.summary.checks', 'data.summary.p50', 'data.summary.p95', 'data.summary.p99',
                    'data.buckets.*.starts_at', 'data.buckets.*.checks', 'data.buckets.*.p50',
                    'data.buckets.*.p95', 'data.buckets.*.p99', 'data.buckets.*.regions.*.region',
                    'data.buckets.*.regions.*.checks',
                    'data.buckets.*.regions.*.p50', 'data.buckets.*.regions.*.p95', 'data.buckets.*.regions.*.p99',
                ],
            ],
            'get_dashboard_overview' => [
                'description' => 'Count the organization monitors by current health and show how many are paused. Paused monitors are excluded from the health counts.',
                'scope' => 'monitors.read',
                'handler' => MonitorDashboardOverview::class,
                'input' => [],
                'output' => ['data.total', 'data.paused', 'data.pending', 'data.up', 'data.degraded', 'data.down'],
            ],
            'compare_periods' => [
                'description' => 'Compare uptime, latency and incidents in the selected period and its immediately preceding period of the same length.',
                'scope' => 'reports.read',
                'route' => 'api.v1.reports.overview',
                'input' => self::REPORT_FILTERS,
                'defaults' => ['compare' => true, 'format' => 'json'],
                'output' => [
                    ...self::REPORT_PERIOD, ...self::REPORT_TOTALS, 'data.previous.from', 'data.previous.to',
                    'data.previous_totals.monitors', 'data.previous_totals.checks',
                    'data.previous_totals.uptime_percentage', 'data.previous_totals.incidents',
                    'data.previous_totals.downtime_seconds', 'data.previous_totals.mtta_seconds',
                    'data.previous_totals.mttr_seconds', 'data.previous_totals.acknowledged_percentage', 'data.previous_totals.p95_ms',
                ],
            ],
            'get_worst_performing_monitors' => [
                'description' => 'Rank monitors from worst to best by uptime_percentage (default), p95_ms or downtime_seconds. Monitors with an unknown value for the selected metric are omitted.',
                'scope' => 'reports.read',
                'handler' => MonitorReportAnalysis::class,
                'handler_method' => 'worstPerforming',
                'input' => [...self::REPORT_FILTERS, ...self::REPORT_PAGINATION, 'sort_by' => 'string'],
                'output' => ['data.sort_by', ...self::REPORT_PERIOD, ...self::REPORT_TOTALS, ...self::REPORT_ROWS, ...self::REPORT_PAGE],
            ],
            'get_downtime_breakdown' => [
                'description' => 'Show downtime per monitor, longest downtime first, for the selected date range.',
                'scope' => 'reports.read',
                'handler' => MonitorReportAnalysis::class,
                'handler_method' => 'downtime',
                'input' => [...self::REPORT_FILTERS, ...self::REPORT_PAGINATION],
                'output' => [...self::REPORT_PERIOD, ...self::REPORT_TOTALS, ...self::REPORT_ROWS, ...self::REPORT_PAGE],
            ],
            'get_incident_summary' => [
                'description' => 'Summarize incidents in the selected date range: count, downtime, MTTA, MTTR, acknowledgement rate, the same totals for the preceding period, incident causes by category, the five noisiest monitors and who acknowledged incidents.',
                'scope' => 'reports.read',
                'route' => 'api.v1.reports.overview',
                'input' => self::REPORT_FILTERS,
                'defaults' => ['compare' => true, 'format' => 'json'],
                'output' => [
                    ...self::REPORT_PERIOD, 'data.previous.from', 'data.previous.to',
                    'data.totals.incidents', 'data.totals.downtime_seconds', 'data.totals.mtta_seconds',
                    'data.totals.mttr_seconds', 'data.totals.acknowledged_percentage',
                    'data.previous_totals.incidents', 'data.previous_totals.downtime_seconds',
                    'data.previous_totals.mtta_seconds', 'data.previous_totals.mttr_seconds',
                    'data.previous_totals.acknowledged_percentage',
                    'data.causes.*.category', 'data.causes.*.incidents',
                    'data.noisiest.*.monitor_id', 'data.noisiest.*.name', 'data.noisiest.*.incidents',
                    'data.noisiest.*.downtime_seconds',
                    'data.responders.*.name', 'data.responders.*.acknowledged', 'data.responders.*.after_hours',
                    'data.responders.*.mtta_seconds',
                ],
            ],
            'get_performance_trends' => [
                'description' => 'Show daily uptime, latency percentiles and failures for the selected date range. Results are paginated by day.',
                'scope' => 'reports.read',
                'handler' => MonitorReportAnalysis::class,
                'handler_method' => 'performanceTrends',
                'input' => [...self::REPORT_FILTERS, ...self::REPORT_PAGINATION],
                'output' => [
                    ...self::REPORT_PERIOD, ...self::REPORT_TOTALS, ...self::REPORT_PAGE,
                    'data.daily.*.date', 'data.daily.*.checks', 'data.daily.*.failed',
                    'data.daily.*.uptime_percentage', 'data.daily.*.p50', 'data.daily.*.p95', 'data.daily.*.p99',
                    'data.daily.*.incidents', 'data.daily.*.downtime_seconds',
                    'data.daily.*.failures.http_5xx', 'data.daily.*.failures.http_4xx',
                    'data.daily.*.failures.no_response', 'data.daily.*.failures.other',
                ],
            ],
            'export_report' => [
                'description' => 'Get a Kule download link for a selected CSV or PDF report. Open the link in your signed-in Kule browser.',
                'scope' => 'reports.read',
                'handler' => ReportExportLink::class,
                'input' => ['format' => 'string!', ...self::REPORT_FILTERS],
                'output' => ['data.download_url', 'data.format'],
            ],
            'get_monitoring_settings' => [
                'description' => 'Read whether Kule sends the weekly report and monthly report to the organization.',
                'scope' => 'monitors.read',
                'route' => 'api.v1.monitoring.settings.show',
                'input' => [],
                'output' => ['data.weekly_report', 'data.monthly_report'],
            ],
            'update_monitoring_settings' => [
                'description' => 'Enable or disable weekly and monthly report emails for the organization.',
                'scope' => 'monitors.write',
                'role' => 'admin',
                'route' => 'api.v1.monitoring.settings.update',
                'input' => ['weekly_report' => 'boolean', 'monthly_report' => 'boolean'],
                'output' => ['data.weekly_report', 'data.monthly_report'],
            ],
            'get_monitoring_usage' => [
                'description' => 'Read monitoring usage and quotas, available check types, regions and check history retention.',
                'scope' => 'monitors.read',
                'route' => 'api.v1.monitoring.usage',
                'input' => [],
                'output' => [
                    'data.monitors.current', 'data.monitors.limit', 'data.monitors.remaining',
                    'data.browser_monitors.current', 'data.browser_monitors.limit', 'data.browser_monitors.remaining',
                    'data.status_pages.current', 'data.status_pages.limit', 'data.status_pages.remaining',
                    'data.notification_channels.current', 'data.notification_channels.limit', 'data.notification_channels.remaining',
                    'data.available_types.*', 'data.checks_this_month', 'data.min_interval_seconds',
                    'data.check_retention_days', 'data.ping_available', 'data.browser_available',
                    'data.regions.*.id', 'data.regions.*.name',
                    'data.features.heartbeat_monitors', 'data.features.browser_checks', 'data.features.multi_step_checks',
                    'data.features.status_page_branding', 'data.features.status_page_custom_domain', 'data.features.advanced_alert_channels',
                    'data.features.status_page_subscribers', 'data.features.status_page_private',
                    'data.features.ai_incident_summary', 'data.ai_available',
                ],
            ],
        ];
    }
}
