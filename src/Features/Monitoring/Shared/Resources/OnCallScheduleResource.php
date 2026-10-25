<?php

namespace Features\Monitoring\Shared\Resources;

use App\Models\User;
use Features\Monitoring\Infrastructure\Eloquent\Models\OnCallSchedule;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin OnCallSchedule
 */
class OnCallScheduleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $shifts = $this->shifts(4);
        $names = User::query()->whereIn('id', $this->participants ?? [])->pluck('name', 'id');

        return [
            'id' => $this->id,
            'organization_id' => $this->organization_id,
            'name' => $this->name,
            'timezone' => $this->timezone,
            'rotation' => $this->rotation,
            'starts_at' => $this->starts_at,
            'participants' => collect($this->participants ?? [])->map(fn (string $id) => ['id' => $id, 'name' => $names[$id] ?? null])->values(),
            // The shift on now and the next three.
            'shifts' => array_map(fn (array $shift) => [
                'user_id' => $shift['user_id'],
                'user_name' => $names[$shift['user_id']] ?? null,
                'starts_at' => $shift['starts_at']->toIso8601String(),
                'ends_at' => $shift['ends_at']->toIso8601String(),
            ], $shifts),
            'created_by' => $this->created_by,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
