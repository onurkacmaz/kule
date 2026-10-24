<?php

namespace Features\Monitoring\Shared\Support;

use App\Models\Organization;
use Features\Monitoring\Infrastructure\Eloquent\Models\EscalationPolicy;
use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Features\Monitoring\Infrastructure\Eloquent\Models\OnCallSchedule;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

final class EscalationPolicyEditor
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'max:255'],
            'steps' => [$required, 'array', 'min:1', 'max:5'],
            'steps.*.delay_minutes' => ['required', 'integer', 'between:0,1440'],
            'steps.*.channel_ids' => ['sometimes', 'array', 'max:10'],
            'steps.*.channel_ids.*' => ['required', 'uuid'],
            'steps.*.user_ids' => ['sometimes', 'array', 'max:20'],
            'steps.*.user_ids.*' => ['required', 'uuid'],
            'steps.*.schedule_ids' => ['sometimes', 'array', 'max:5'],
            'steps.*.schedule_ids.*' => ['required', 'uuid'],
        ];
    }

    /**
     * @throws ValidationException
     */
    public function save(Organization $organization, EscalationPolicy $policy, array $data, ?string $userId = null): EscalationPolicy
    {
        if (isset($data['steps'])) {
            $steps = [];

            foreach (array_values($data['steps']) as $index => $step) {
                $step = [
                    'delay_minutes' => (int) $step['delay_minutes'],
                    'channel_ids' => array_values(array_unique($step['channel_ids'] ?? [])),
                    'user_ids' => array_values(array_unique($step['user_ids'] ?? [])),
                    'schedule_ids' => array_values(array_unique($step['schedule_ids'] ?? [])),
                ];

                if ($step['channel_ids'] === [] && $step['user_ids'] === [] && $step['schedule_ids'] === []) {
                    throw ValidationException::withMessages(["steps.{$index}" => __('Each step must notify someone.')]);
                }

                if ($index > 0 && $step['delay_minutes'] <= $steps[$index - 1]['delay_minutes']) {
                    throw ValidationException::withMessages(["steps.{$index}.delay_minutes" => __('Each step must come after the previous one.')]);
                }

                TeamMembers::ensureOwned(NotificationChannel::class, $organization->id, $step['channel_ids'], "steps.{$index}.channel_ids");
                TeamMembers::ensureOwned(OnCallSchedule::class, $organization->id, $step['schedule_ids'], "steps.{$index}.schedule_ids");
                TeamMembers::ensureMembers($organization, $step['user_ids'], "steps.{$index}.user_ids");

                $steps[] = $step;
            }

            $data['steps'] = $steps;
        }

        $policy->fill(Arr::only($data, ['name', 'steps']));
        $policy->organization_id = $organization->id;
        $policy->created_by ??= $userId;
        $policy->save();

        return $policy->fresh()->loadCount('monitors');
    }

    public function delete(EscalationPolicy $policy): void
    {
        $policy->delete();
    }
}
