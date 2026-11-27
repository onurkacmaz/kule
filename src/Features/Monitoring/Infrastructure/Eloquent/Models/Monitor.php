<?php

namespace Features\Monitoring\Infrastructure\Eloquent\Models;

use App\Models\User;
use Carbon\Carbon;
use Features\Monitoring\Infrastructure\Eloquent\Factories\MonitorFactory;
use Features\Monitoring\Shared\Enums\MonitorStatus;
use Features\Monitoring\Shared\Enums\MonitorType;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Infrastructure\Tenant\Traits\BelongsToOrganizationTrait;

/**
 * @property string $id
 * @property string $organization_id
 * @property string|null $created_by
 * @property string $name
 * @property MonitorType $type
 * @property string|null $url
 * @property string $method
 * @property int|null $expected_status
 * @property string|null $keyword
 * @property int $timeout_seconds
 * @property int $interval_seconds
 * @property int $failure_threshold
 * @property string|null $heartbeat_token
 * @property int $heartbeat_grace_seconds
 * @property string|null $inbound_token
 * @property string|null $inbound_provider
 * @property string|null $inbound_secret
 * @property array|null $allowed_ips
 * @property MonitorStatus $status
 * @property int $consecutive_failures
 * @property bool $is_paused
 * @property Carbon|null $last_checked_at
 * @property Carbon|null $next_check_at
 * @property Carbon|null $last_status_change_at
 * @property Carbon|null $last_heartbeat_at
 * @property array<string, string>|null $request_headers
 * @property string|null $request_body
 * @property array{type: string, username?: string, password?: string, token?: string}|null $request_auth
 * @property bool $follow_redirects
 * @property list<array{source: string, property?: string|null, comparison: string, target?: string|null}>|null $assertions
 * @property list<array<string, mixed>>|null $steps
 * @property string|null $host
 * @property int|null $port
 * @property string|null $dns_record_type
 * @property string|null $dns_expected_value
 * @property string|null $smtp_security
 * @property string|null $udp_payload
 * @property string|null $udp_expect
 * @property string|null $grpc_service
 * @property bool $grpc_tls
 * @property list<array<string, mixed>>|null $browser_steps
 * @property list<string>|null $regions
 * @property string|null $escalation_policy_id
 * @property list<string>|null $tags
 * @property string|null $slo_target
 * @property int|null $degraded_threshold_ms
 * @property int $consecutive_slow_checks
 * @property int|null $certificate_alert_days
 * @property Carbon|null $certificate_expires_at
 * @property string|null $certificate_issuer
 * @property Carbon|null $certificate_checked_at
 * @property string|null $certificate_error
 * @property int|null $certificate_alerted_days
 * @property int|null $domain_alert_days
 * @property Carbon|null $domain_expires_at
 * @property string|null $domain_registrar
 * @property Carbon|null $domain_checked_at
 * @property string|null $domain_error
 * @property int|null $domain_alerted_days
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property Carbon|null $deleted_at
 */
class Monitor extends Model
{
    use BelongsToOrganizationTrait, HasFactory, HasUuids, SoftDeletes;

    protected static function newFactory(): MonitorFactory
    {
        return MonitorFactory::new();
    }

    public const int MAX_DEPENDENCY_DEPTH = 5;

    protected $fillable = [
        'organization_id',
        'created_by',
        'name',
        'type',
        'url',
        'method',
        'expected_status',
        'keyword',
        'timeout_seconds',
        'interval_seconds',
        'failure_threshold',
        'heartbeat_token',
        'heartbeat_grace_seconds',
        'inbound_token',
        'inbound_provider',
        'inbound_secret',
        'allowed_ips',
        'status',
        'consecutive_failures',
        'is_paused',
        'last_checked_at',
        'next_check_at',
        'last_status_change_at',
        'last_heartbeat_at',
        'certificate_alert_days',
        'domain_alert_days',
        'degraded_threshold_ms',
        'request_headers',
        'request_body',
        'request_auth',
        'follow_redirects',
        'assertions',
        'steps',
        'host',
        'port',
        'dns_record_type',
        'dns_expected_value',
        'smtp_security',
        'udp_payload',
        'udp_expect',
        'grpc_service',
        'grpc_tls',
        'browser_steps',
        'regions',
        'escalation_policy_id',
        'tags',
        'slo_target',
        'parent_monitor_id',
        'flapping_since',
        'heartbeat_max_duration_seconds',
        'last_run_started_at',
        'last_run_duration_ms',
        'last_run_exit_code',
        'slowdown_alerts',
    ];

    protected $attributes = [
        'type' => 'http',
        'method' => 'GET',
        'status' => 'pending',
        'timeout_seconds' => 10,
        'interval_seconds' => 300,
        'failure_threshold' => 2,
        'heartbeat_grace_seconds' => 60,
        'consecutive_failures' => 0,
        'is_paused' => false,
        'certificate_alert_days' => 14,
        'follow_redirects' => false,
        'smtp_security' => 'starttls',
        'grpc_tls' => true,
    ];

    protected function casts(): array
    {
        return [
            'type' => MonitorType::class,
            'status' => MonitorStatus::class,
            'expected_status' => 'integer',
            'timeout_seconds' => 'integer',
            'interval_seconds' => 'integer',
            'failure_threshold' => 'integer',
            'heartbeat_grace_seconds' => 'integer',
            'inbound_secret' => 'encrypted',
            'allowed_ips' => 'array',
            'consecutive_failures' => 'integer',
            'is_paused' => 'boolean',
            'last_checked_at' => 'datetime',
            'next_check_at' => 'datetime',
            'last_status_change_at' => 'datetime',
            'last_heartbeat_at' => 'datetime',
            'request_headers' => 'array',
            'request_auth' => 'encrypted:array',
            'follow_redirects' => 'boolean',
            'assertions' => 'array',
            'steps' => 'encrypted:array',
            'port' => 'integer',
            'grpc_tls' => 'boolean',
            // Steps may carry secret fill values: encrypted at rest.
            'browser_steps' => 'encrypted:array',
            'regions' => 'array',
            'tags' => 'array',
            'degraded_threshold_ms' => 'integer',
            'consecutive_slow_checks' => 'integer',
            'certificate_alert_days' => 'integer',
            'certificate_expires_at' => 'datetime',
            'certificate_checked_at' => 'datetime',
            'certificate_alerted_days' => 'integer',
            'domain_alert_days' => 'integer',
            'domain_expires_at' => 'datetime',
            'domain_checked_at' => 'datetime',
            'domain_alerted_days' => 'integer',
            'flapping_since' => 'datetime',
            'heartbeat_max_duration_seconds' => 'integer',
            'last_run_started_at' => 'datetime',
            'last_run_duration_ms' => 'integer',
            'last_run_exit_code' => 'integer',
            'slowdown_alerts' => 'boolean',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function checks(): HasMany
    {
        return $this->hasMany(MonitorCheck::class);
    }

    public function incidents(): HasMany
    {
        return $this->hasMany(Incident::class);
    }

    /**
     * The channels the monitor's alerts go to; none means the organization's
     * default channels.
     */
    public function notificationChannels(): BelongsToMany
    {
        return $this->belongsToMany(NotificationChannel::class, 'monitor_notification_channel');
    }

    public function escalationPolicy(): BelongsTo
    {
        return $this->belongsTo(EscalationPolicy::class);
    }

    public function maintenanceWindows(): BelongsToMany
    {
        return $this->belongsToMany(MaintenanceWindow::class, 'maintenance_window_monitor');
    }

    /**
     * Whether a maintenance window covers the monitor right now.
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_monitor_id');
    }

    /**
     * The closest monitor up the dependency chain that is down, if any.
     */
    public function downAncestor(): ?self
    {
        $seen = [$this->id];
        $parentId = $this->parent_monitor_id;

        while ($parentId !== null && ! in_array($parentId, $seen, true) && count($seen) <= self::MAX_DEPENDENCY_DEPTH) {
            /** @var self|null $parent */
            $parent = self::query()->withoutOrganization()->where('organization_id', $this->organization_id)->find($parentId);

            if (! $parent) {
                return null;
            }

            if ($parent->status === MonitorStatus::DOWN && ! $parent->is_paused) {
                return $parent;
            }

            $seen[] = $parent->id;
            $parentId = $parent->parent_monitor_id;
        }

        return null;
    }

    /**
     * Whether a heartbeat run that pinged /start is past its maximum duration.
     */
    public function runIsOverdue(): bool
    {
        return $this->heartbeat_max_duration_seconds !== null
            && $this->runIsInProgress()
            && $this->last_run_started_at->lte(now()->subSeconds($this->heartbeat_max_duration_seconds));
    }

    public function runIsInProgress(): bool
    {
        return $this->last_run_started_at !== null
            && ($this->last_heartbeat_at === null || $this->last_run_started_at->gt($this->last_heartbeat_at));
    }

    public function isUnderMaintenance(): bool
    {
        return $this->maintenanceWindows()->withoutOrganization()->active()->exists();
    }

    public function isHeartbeat(): bool
    {
        return $this->type === MonitorType::HEARTBEAT;
    }

    public function isBrowser(): bool
    {
        return $this->type === MonitorType::BROWSER;
    }

    public function isInbound(): bool
    {
        return $this->type === MonitorType::INBOUND;
    }

    /**
     * What the monitor watches, as shown in alerts; heartbeats and inbound
     * monitors have no target of their own.
     */
    public function target(): ?string
    {
        return match ($this->type) {
            MonitorType::HEARTBEAT, MonitorType::INBOUND => null,
            MonitorType::TCP, MonitorType::SMTP, MonitorType::UDP, MonitorType::GRPC => "{$this->host}:{$this->port}",
            MonitorType::DNS => "{$this->dns_record_type} {$this->host}",
            MonitorType::PING => $this->host,
            MonitorType::BROWSER => $this->browserTarget(),
            default => $this->url,
        };
    }

    /**
     * The page a browser monitor starts at, for alerts and lists.
     */
    public function browserTarget(): ?string
    {
        foreach ((array) ($this->browser_steps ?? []) as $step) {
            if (($step['type'] ?? null) === 'goto' && isset($step['url'])) {
                return parse_url((string) $step['url'], PHP_URL_HOST) ?: null;
            }
        }

        return null;
    }

    public function isHttp(): bool
    {
        return $this->type === MonitorType::HTTP;
    }

    public function isApiFlow(): bool
    {
        return $this->type === MonitorType::API_FLOW;
    }

    public static function normalizeTag(string $tag): string
    {
        return mb_strtolower(trim($tag));
    }

    /**
     * Tags are kept lower case and without duplicates.
     *
     * @param  list<string>|null  $tags
     */
    public function setTagsAttribute(?array $tags): void
    {
        $this->attributes['tags'] = $tags === null || $tags === []
            ? null
            : json_encode(array_values(array_unique(array_map(self::normalizeTag(...), $tags))));
    }

    public function isHttps(): bool
    {
        return $this->isHttp() && str_starts_with(strtolower((string) $this->url), 'https://');
    }

    public function heartbeatUrl(): ?string
    {
        if (! $this->isHeartbeat() || ! $this->heartbeat_token) {
            return null;
        }

        return rtrim((string) config('app.url'), '/').'/api/v1/heartbeats/'.$this->heartbeat_token;
    }

    /**
     * The URL an external tool posts its alerts to; the token is the credential.
     */
    public function inboundUrl(): ?string
    {
        if (! $this->isInbound() || ! $this->inbound_token) {
            return null;
        }

        return rtrim((string) config('app.url'), '/').'/api/v1/inbound/'.$this->inbound_token;
    }

    /**
     * When a monitor with the given settings must be checked next, counted
     * from $from. Heartbeat monitors get their grace period on top: they are
     * only "checked" once a ping is overdue.
     */
    public function nextCheckFrom(Carbon $from): Carbon
    {
        $seconds = $this->interval_seconds + ($this->isHeartbeat() ? $this->heartbeat_grace_seconds : 0);

        return $from->copy()->addSeconds($seconds);
    }
}
