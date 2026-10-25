<?php

namespace Features\StatusPage\Shared\Resources;

use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Features\StatusPage\Shared\Support\CustomDomains\CustomDomainManager;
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
            'language' => $this->language,
            'is_private' => $this->isPrivate(),
            'subscribers_count' => $this->whenCounted('subscribers'),
            'public_url' => $this->publicUrl(),
            'branding' => [
                'logo_url' => $this->logo_url,
                'accent_color' => $this->accent_color,
            ],
            'custom_domain' => $this->custom_domain === null ? null : [
                'domain' => $this->custom_domain,
                'status' => $this->custom_domain_status?->value,
                'error' => $this->custom_domain_error === null ? null : __($this->custom_domain_error),
                'dns_records' => app(CustomDomainManager::class)->dnsRecords($this->resource),
                'checked_at' => $this->custom_domain_checked_at,
                'verified_at' => $this->custom_domain_verified_at,
            ],
            'monitors' => $this->whenLoaded('monitors', fn () => $this->monitors->map(fn ($monitor) => [
                'id' => $monitor->id,
                'name' => $monitor->name,
                'sort_order' => $monitor->pivot->sort_order,
                'group' => $monitor->pivot->group_name,
            ])->values()),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
