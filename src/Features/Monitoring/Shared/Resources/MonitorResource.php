<?php

namespace Features\Monitoring\Shared\Resources;

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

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

        return [
            'id' => $this->id,
            'organization_id' => $this->organization_id,
            'name' => $this->name,
            'type' => $this->type->value,
            'url' => $this->url,
            'method' => $this->method,
            'expected_status' => $this->expected_status,
            'keyword' => $this->keyword,
            'timeout_seconds' => $this->timeout_seconds,
            'interval_seconds' => $this->interval_seconds,
            'failure_threshold' => $this->failure_threshold,
            'heartbeat' => $this->when($isHeartbeat, fn () => [
                'url' => $this->heartbeatUrl(),
                'grace_seconds' => $this->heartbeat_grace_seconds,
                'allowed_ips' => $this->allowed_ips ?? [],
                'last_received_at' => $this->last_heartbeat_at,
            ]),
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
