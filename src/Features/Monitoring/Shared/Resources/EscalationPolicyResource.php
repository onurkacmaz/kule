<?php

namespace Features\Monitoring\Shared\Resources;

use Features\Monitoring\Infrastructure\Eloquent\Models\EscalationPolicy;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin EscalationPolicy
 */
class EscalationPolicyResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'organization_id' => $this->organization_id,
            'name' => $this->name,
            'steps' => $this->steps,
            'monitors_count' => $this->whenCounted('monitors'),
            'created_by' => $this->created_by,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
