<?php

namespace Features\Monitoring\Shared\Resources;

use Carbon\CarbonImmutable;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Enums\MonitorType;
use Features\Monitoring\Shared\Jobs\CheckExpirationsJob;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;

/**
 * @mixin Monitor
 */
class MonitorResource extends JsonResource
{
    private ?array $stats = null;

    private ?array $uptime = null;

    /**
     * Include availability statistics in the payload.
     */
    public function withStats(array $stats): static
    {
        $this->stats = $stats;

        return $this;
    }

    /**
     * Include daily availability in the payload.
     */
    public function withUptime(array $uptime): static
    {
        $this->uptime = $uptime;

        return $this;
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $isHeartbeat = $this->isHeartbeat();
        $isInbound = $this->isInbound();

        return [
            'id' => $this->id,
            'organization_id' => $this->organization_id,
            'name' => $this->name,
            'type' => $this->type->value,
            'url' => $this->url,
            'method' => $this->method,
            'expected_status' => $this->expected_status,
            'keyword' => $this->keyword,
            'request_headers' => $this->when($this->isHttp(), fn () => (object) ($this->request_headers ?? [])),
            'request_body' => $this->when($this->isHttp(), fn () => $this->request_body),
            // Credentials are never shown back: only what kind is set.
            'request_auth' => $this->when($this->isHttp(), fn () => $this->request_auth === null ? null : [
                'type' => $this->request_auth['type'],
                'username' => $this->request_auth['username'] ?? null,
            ]),
            'follow_redirects' => $this->when($this->isHttp(), fn () => $this->follow_redirects),
            'assertions' => $this->when($this->isHttp(), fn () => $this->assertions ?? []),
            'steps' => $this->when($this->isApiFlow(), fn () => $this->steps ?? []),
            'timeout_seconds' => $this->timeout_seconds,
            'interval_seconds' => $this->interval_seconds,
            'failure_threshold' => $this->failure_threshold,
            'degraded_threshold_ms' => $this->when($this->isHttp() || $this->isApiFlow(), fn () => $this->degraded_threshold_ms),
            'tcp' => $this->when($this->type === MonitorType::TCP, fn () => ['host' => $this->host, 'port' => $this->port]),
            'smtp' => $this->when($this->type === MonitorType::SMTP, fn () => [
                'host' => $this->host,
                'port' => $this->port,
                'security' => $this->smtp_security,
            ]),
            'udp' => $this->when($this->type === MonitorType::UDP, fn () => [
                'host' => $this->host,
                'port' => $this->port,
                'payload' => $this->udp_payload,
                'expect' => $this->udp_expect,
            ]),
            'grpc' => $this->when($this->type === MonitorType::GRPC, fn () => [
                'host' => $this->host,
                'port' => $this->port,
                'service' => $this->grpc_service,
                'tls' => (bool) $this->grpc_tls,
            ]),
            'ping' => $this->when($this->type === MonitorType::PING, fn () => ['host' => $this->host]),
            'dns' => $this->when($this->type === MonitorType::DNS, fn () => [
                'host' => $this->host,
                'record_type' => $this->dns_record_type,
                'expected_value' => $this->dns_expected_value,
            ]),
            // Secret fill values are never shown back; the flag says the step fills a secret.
            'browser_steps' => $this->when($this->isBrowser(), fn () => array_map(
                fn (array $step): array => ($step['type'] ?? null) === 'fill' && ($step['secret'] ?? false)
                    ? Arr::except($step, ['value'])
                    : Arr::except($step, ['secret']),
                (array) ($this->browser_steps ?? []),
            )),
            'heartbeat' => $this->when($isHeartbeat, fn () => [
                'url' => $this->heartbeatUrl(),
                'grace_seconds' => $this->heartbeat_grace_seconds,
                'allowed_ips' => $this->allowed_ips ?? [],
                'last_received_at' => $this->last_heartbeat_at,
                'max_duration_seconds' => $this->heartbeat_max_duration_seconds,
                'last_run' => $this->last_run_started_at === null ? null : [
                    'started_at' => $this->last_run_started_at,
                    'running' => $this->runIsInProgress(),
                    'duration_ms' => $this->runIsInProgress() ? null : $this->last_run_duration_ms,
                    'exit_code' => $this->runIsInProgress() ? null : $this->last_run_exit_code,
                ],
            ]),
            'inbound' => $this->when($isInbound, fn () => [
                'url' => $this->inboundUrl(),
                'provider' => $this->inbound_provider,
                // The secret is write-only: only whether one is set is shown.
                'secret_set' => $this->inbound_secret !== null,
                'allowed_ips' => $this->allowed_ips ?? [],
            ]),
            'certificate' => $this->when($this->isHttps(), fn () => [
                'alert_days' => $this->certificate_alert_days,
                'expires_at' => $this->certificate_expires_at,
                'days_left' => $this->certificate_expires_at ? CheckExpirationsJob::daysLeft(CarbonImmutable::instance($this->certificate_expires_at)) : null,
                'issuer' => $this->certificate_issuer,
                'checked_at' => $this->certificate_checked_at,
                'error' => $this->certificate_error === null ? null : __($this->certificate_error),
            ]),
            'domain' => $this->when($this->isHttps(), fn () => [
                'alert_days' => $this->domain_alert_days,
                'expires_at' => $this->domain_expires_at,
                'days_left' => $this->domain_expires_at ? CheckExpirationsJob::daysLeft(CarbonImmutable::instance($this->domain_expires_at)) : null,
                'registrar' => $this->domain_registrar,
                'checked_at' => $this->domain_checked_at,
                'error' => $this->domain_error === null ? null : __($this->domain_error),
            ]),
            'regions' => $this->when(! $isHeartbeat && ! $isInbound, fn () => $this->regions),
            'escalation_policy_id' => $this->escalation_policy_id,
            'parent_monitor_id' => $this->parent_monitor_id,
            'flapping_since' => $this->flapping_since,
            'slowdown_alerts' => $this->when(! $isHeartbeat && ! $isInbound, fn () => (bool) $this->slowdown_alerts),
            'tags' => $this->tags ?? [],
            'slo_target' => $this->slo_target === null ? null : (float) $this->slo_target,
            'notification_channel_ids' => $this->whenLoaded('notificationChannels', fn () => $this->notificationChannels->pluck('id')->values()),
            'status' => $this->status->value,
            'is_paused' => $this->is_paused,
            'consecutive_failures' => $this->consecutive_failures,
            'last_checked_at' => $this->last_checked_at,
            'next_check_at' => $this->next_check_at,
            'last_status_change_at' => $this->last_status_change_at,
            'created_by' => $this->created_by,
            'stats' => $this->when($this->stats !== null, fn () => $this->stats),
            'uptime' => $this->when($this->uptime !== null, fn () => $this->uptime),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
