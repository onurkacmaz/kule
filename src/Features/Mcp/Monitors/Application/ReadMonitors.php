<?php

namespace Features\Mcp\Monitors\Application;

use App\Models\User;
use Features\Mcp\Connections\Application\AuthorizeToolCall;
use Features\Monitoring\GetMonitor\Application\GetMonitor;
use Features\Monitoring\GetMonitor\Application\GetMonitorHandler;
use Features\Monitoring\GetMonitors\Application\GetMonitors;
use Features\Monitoring\GetMonitors\Application\GetMonitorsHandler;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Enums\MonitorStatus;
use Features\Monitoring\Shared\Enums\MonitorType;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final readonly class ReadMonitors
{
    private const string PERMISSION = 'monitors.read';

    private const array PERIOD_FIELDS = ['checks', 'failed', 'uptime_percentage', 'avg_response_time_ms'];

    private const array STAT_FIELDS = [
        'last_24h' => self::PERIOD_FIELDS,
        'last_7d' => self::PERIOD_FIELDS,
        'last_30d' => self::PERIOD_FIELDS,
        'response_time_percentiles_7d' => ['p50', 'p95', 'p99'],
        'slo' => [
            'target', 'period_days', 'allowed_downtime_seconds', 'downtime_seconds',
            'remaining_seconds', 'budget_used_percentage', 'met',
        ],
    ];

    public function __construct(
        private AuthorizeToolCall $authorize,
        private GetMonitorsHandler $listHandler,
        private GetMonitorHandler $getHandler,
    ) {}

    /**
     * Search matches monitor names only. Target URLs can contain credentials.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function list(User $actor, string $connectionId, array $arguments = []): array
    {
        $organization = ($this->authorize)($actor, $connectionId, self::PERMISSION);
        $data = Validator::make($arguments, [
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'status' => ['sometimes', Rule::enum(MonitorStatus::class)],
            'type' => ['sometimes', Rule::enum(MonitorType::class)],
            'paused' => ['sometimes', 'boolean'],
            'tag' => ['sometimes', 'string', 'max:30'],
            'expiring_within' => ['sometimes', 'integer', 'between:1,120'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:2147483647'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ])->validate();

        $monitors = ($this->listHandler)(new GetMonitors(
            organization: $organization,
            search: $data['search'] ?? null,
            status: $data['status'] ?? null,
            type: $data['type'] ?? null,
            paused: isset($data['paused']) ? (bool) $data['paused'] : null,
            tag: $data['tag'] ?? null,
            expiringWithin: isset($data['expiring_within']) ? (int) $data['expiring_within'] : null,
            page: (int) ($data['page'] ?? 1),
            perPage: (int) ($data['per_page'] ?? 25),
            searchTargets: false,
        ));

        $this->authorize->recordUse($actor, $connectionId);

        return [
            'monitors' => array_map(self::present(...), $monitors->items()),
            'pagination' => [
                'page' => $monitors->currentPage(),
                'per_page' => $monitors->perPage(),
                'total' => $monitors->total(),
                'next_page' => $monitors->hasMorePages() ? $monitors->currentPage() + 1 : null,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function get(User $actor, string $connectionId, array $arguments): array
    {
        $organization = ($this->authorize)($actor, $connectionId, self::PERMISSION);
        $data = Validator::make($arguments, [
            'monitor_id' => ['required', 'uuid'],
        ])->validate();

        [$monitor, $stats] = ($this->getHandler)(new GetMonitor($organization, $data['monitor_id']));

        $this->authorize->recordUse($actor, $connectionId);

        return [...self::present($monitor), 'stats' => self::stats($stats)];
    }

    /**
     * @param  array<string, mixed>  $stats
     * @return array<string, mixed>
     */
    public static function stats(array $stats): array
    {
        $metrics = [];

        foreach (self::STAT_FIELDS as $section => $fields) {
            if (isset($stats[$section])) {
                $metrics[$section] = Arr::only($stats[$section], $fields);
            }
        }

        return $metrics;
    }

    /**
     * @return array<string, mixed>
     */
    public static function present(Monitor $monitor): array
    {
        return [
            'id' => $monitor->id,
            'name' => $monitor->name,
            'type' => $monitor->type->value,
            'status' => $monitor->status->value,
            'is_paused' => $monitor->is_paused,
            'tags' => $monitor->tags ?? [],
            'interval_seconds' => $monitor->interval_seconds,
            'timeout_seconds' => $monitor->timeout_seconds,
            'failure_threshold' => $monitor->failure_threshold,
            'consecutive_failures' => $monitor->consecutive_failures,
            'slo_target' => $monitor->slo_target === null ? null : (float) $monitor->slo_target,
            'last_checked_at' => $monitor->last_checked_at?->toISOString(),
            'next_check_at' => $monitor->next_check_at?->toISOString(),
            'last_status_change_at' => $monitor->last_status_change_at?->toISOString(),
            'certificate_expires_at' => $monitor->certificate_expires_at?->toISOString(),
            'domain_expires_at' => $monitor->domain_expires_at?->toISOString(),
        ];
    }
}
