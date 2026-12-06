<?php

namespace Features\Auth\Shared\Resources;

use Features\Auth\Shared\Infrastructure\Eloquent\Models\Passkey;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Passkey
 */
class PasskeyResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'created_at' => $this->created_at,
            'last_used_at' => $this->last_used_at,
        ];
    }
}
