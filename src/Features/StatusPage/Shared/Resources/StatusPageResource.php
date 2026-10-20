<?php

namespace Features\StatusPage\Shared\Resources;

use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin StatusPage
 */
class StatusPageResource extends JsonResource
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
            'title' => $this->title,
            'slug' => $this->slug,
            'description' => $this->description,
            'is_public' => $this->is_public,
            'public_url' => $this->publicUrl(),
            'branding' => [
                'logo_url' => $this->logo_url,
                'accent_color' => $this->accent_color,
            ],
            'monitors' => $this->whenLoaded('monitors', fn () => $this->monitors->map(fn ($monitor) => [
                'id' => $monitor->id,
                'name' => $monitor->name,
                'sort_order' => $monitor->pivot->sort_order,
            ])->values()),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
