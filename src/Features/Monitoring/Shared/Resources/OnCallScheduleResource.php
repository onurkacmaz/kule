<?php

namespace Features\Monitoring\Shared\Resources;

use App\Models\User;
use Features\Monitoring\Infrastructure\Eloquent\Models\OnCallOverride;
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
        $shifts = $this->timeline(4);
        $overrides = $this->overrides()->where('ends_at', '>', now())->limit(50)->get();
        $names = User::query()->whereIn('id', [...($this->participants ?? []), ...$overrides->pluck('user_id')])->pluck('name', 'id');

        return [
            'id' => $this->id,
            'organization_id' => $this->organization_id,
            'name' => $this->name,
            'timezone' => $this->timezone,
            'rotation' => $this->rotation,
            'starts_at' => $this->starts_at,
            'participants' => collect($this->participants ?? [])->map(fn (string $id) => ['id' => $id, 'name' => $names[$id] ?? null])->values(),
            // The shift on now and the next three, overrides in place.
            'shifts' => array_map(fn (array $shift) => [
                'user_id' => $shift['user_id'],
                'user_name' => $names[$shift['user_id']] ?? null,
                'starts_at' => $shift['starts_at']->toIso8601String(),
                'ends_at' => $shift['ends_at']->toIso8601String(),
                'override_id' => $shift['override_id'],
            ], $shifts),
            // Overrides running now or ahead.
            'overrides' => $overrides->map(fn (OnCallOverride $override) => [
                'id' => $override->id,
                'user_id' => $override->user_id,
                'user_name' => $names[$override->user_id] ?? null,
                'starts_at' => $override->starts_at,
                'ends_at' => $override->ends_at,
                'note' => $override->note,
                'created_by' => $override->created_by,
            ])->values(),
            'created_by' => $this->created_by,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
