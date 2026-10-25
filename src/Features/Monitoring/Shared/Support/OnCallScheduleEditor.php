<?php

namespace Features\Monitoring\Shared\Support;

use App\Models\Organization;
use Features\Monitoring\Infrastructure\Eloquent\Models\OnCallSchedule;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class OnCallScheduleEditor
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'max:255'],
            'timezone' => ['sometimes', 'timezone:all'],
            'rotation' => [$required, Rule::in(array_keys(OnCallSchedule::ROTATIONS))],
            'starts_at' => [$required, 'date'],
            'participants' => [$required, 'array', 'min:1', 'max:50'],
            'participants.*' => ['required', 'uuid'],
        ];
    }

    /**
     * @throws ValidationException
     */
    public function save(Organization $organization, OnCallSchedule $schedule, array $data, ?string $userId = null): OnCallSchedule
    {
        if (isset($data['participants'])) {
            TeamMembers::ensureMembers($organization, array_values(array_unique($data['participants'])), 'participants');
        }

        $schedule->fill(Arr::only($data, ['name', 'timezone', 'rotation', 'starts_at', 'participants']));
        $schedule->organization_id = $organization->id;
        $schedule->created_by ??= $userId;
        $schedule->save();

        return $schedule->fresh();
    }

    public function delete(OnCallSchedule $schedule): void
    {
        $schedule->delete();
    }
}
