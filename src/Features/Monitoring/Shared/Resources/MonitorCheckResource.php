<?php

namespace Features\Monitoring\Shared\Resources;

use Features\Monitoring\Infrastructure\Eloquent\Models\MonitorCheck;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin MonitorCheck
 */
class MonitorCheckResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'monitor_id' => $this->monitor_id,
            'status' => $this->status->value,
            'status_code' => $this->status_code,
            'response_time_ms' => $this->response_time_ms,
            'steps' => $this->steps,
            'error' => $this->error,
            'response' => $this->response_headers === null && $this->response_body === null ? null : [
                'headers' => (object) ($this->response_headers ?? []),
                'body' => $this->response_body,
            ],
            // The screenshot itself is a separate, authenticated endpoint.
            'has_screenshot' => $this->screenshot_path !== null,
            'region' => $this->region,
            'checked_at' => $this->checked_at,
        ];
    }
}
