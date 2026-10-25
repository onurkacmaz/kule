<?php

namespace Features\Monitoring\Shared\Resources;

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Incident
 */
class IncidentResource extends JsonResource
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
            'organization_id' => $this->organization_id,
            'monitor' => $this->whenLoaded('monitor', fn () => [
                'id' => $this->monitor->id,
                'name' => $this->monitor->name,
                'url' => $this->monitor->url,
            ]),
            'monitor_id' => $this->monitor_id,
            'title' => $this->title,
            'status' => $this->status->value,
            'cause' => $this->cause,
            'started_at' => $this->started_at,
            'resolved_at' => $this->resolved_at,
            'duration_seconds' => $this->durationInSeconds(),
            'acknowledged_by' => $this->acknowledged_by,
            'acknowledged_at' => $this->acknowledged_at,
            'acknowledgement_note' => $this->acknowledgement_note,
            'escalation_step' => $this->escalation_step,
            // Nobody was alerted: "dependency" (suppressed_by_monitor_id was down) or "flapping".
            'suppressed_reason' => $this->suppressed_reason,
            'suppressed_by_monitor_id' => $this->suppressed_by_monitor_id,
            'last_escalated_at' => $this->last_escalated_at,
            'postmortem' => $this->postmortem,
            'postmortem_published_at' => $this->postmortem_published_at,
            'updates' => IncidentUpdateResource::collection($this->whenLoaded('updates')),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
