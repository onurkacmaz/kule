<?php

namespace Features\Monitoring\Shared\Resources;

use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin NotificationChannel
 */
class NotificationChannelResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * Credentials are never shown in full: webhook URLs keep their host and
     * tokens their last four characters.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'organization_id' => $this->organization_id,
            'name' => $this->name,
            'type' => $this->type->value,
            'config' => self::mask($this->resource),
            'events' => $this->events,
            'is_default' => $this->is_default,
            'quiet_hours' => $this->quiet_hours,
            'is_enabled' => $this->is_enabled,
            'disabled_reason' => $this->disabled_reason,
            'monitors_count' => $this->whenCounted('monitors'),
            'last_delivery' => $this->last_delivery_at === null ? null : [
                'at' => $this->last_delivery_at,
                'status' => $this->last_delivery_status,
                'error' => $this->last_delivery_error,
            ],
            'created_by' => $this->created_by,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function mask(NotificationChannel $channel): array
    {
        $config = (array) $channel->config;

        foreach ($channel->type->secretKeys() as $key) {
            if (! isset($config[$key]) || ! is_string($config[$key])) {
                continue;
            }

            $value = $config[$key];
            $tail = strlen($value) > 8 ? substr($value, -4) : '';

            $config[$key] = str_starts_with($value, 'https://')
                ? 'https://'.parse_url($value, PHP_URL_HOST).'/…'.$tail
                : '••••'.$tail;
        }

        return $config;
    }
}
