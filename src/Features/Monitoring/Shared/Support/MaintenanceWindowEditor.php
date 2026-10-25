<?php

namespace Features\Monitoring\Shared\Support;

use App\Models\Organization;
use Features\Monitoring\Infrastructure\Eloquent\Models\MaintenanceWindow;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\StatusPage\Shared\Support\StatusPageCache;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Creates, updates and deletes maintenance windows, and makes the status
 * pages of their monitors show the change.
 */
final class MaintenanceWindowEditor
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'title' => [$required, 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'starts_at' => [$required, 'date'],
            'ends_at' => [$required, 'date', 'after:starts_at'],
            'monitor_ids' => [$required, 'array', 'min:1', 'max:100'],
            'monitor_ids.*' => ['required', 'uuid', 'distinct'],
        ];
    }

    /**
     * @throws ValidationException
     */
    public function save(Organization $organization, MaintenanceWindow $window, array $data, ?string $userId = null): MaintenanceWindow
    {
        $window->fill(Arr::only($data, ['title', 'description', 'starts_at', 'ends_at']));
        $window->organization_id = $organization->id;
        $window->created_by ??= $userId;

        if ($window->ends_at->lte($window->starts_at)) {
            throw ValidationException::withMessages(['ends_at' => __('The maintenance must end after it starts.')]);
        }

        if ($window->starts_at->diffInDays($window->ends_at) > 31) {
            throw ValidationException::withMessages(['ends_at' => __('A maintenance window can last 31 days at most.')]);
        }

        $monitorIds = array_key_exists('monitor_ids', $data) ? array_values($data['monitor_ids']) : null;

        if ($monitorIds !== null) {
            $known = Monitor::query()->forOrganization($organization->id)->whereIn('id', $monitorIds)->pluck('id')->all();
            $unknown = array_values(array_diff($monitorIds, $known));

            if ($unknown !== []) {
                throw ValidationException::withMessages(['monitor_ids' => __('Unknown monitors: :monitors.', ['monitors' => implode(', ', $unknown)])]);
            }
        }

        $previous = $window->exists ? $window->monitors()->pluck('monitors.id')->all() : [];

        DB::transaction(function () use ($window, $monitorIds): void {
            $window->save();

            if ($monitorIds !== null) {
                $window->monitors()->sync($monitorIds);
            }
        });

        $this->forgetStatusPages([...$previous, ...($monitorIds ?? [])]);

        return $window->fresh('monitors');
    }

    public function delete(MaintenanceWindow $window): void
    {
        $monitorIds = $window->monitors()->pluck('monitors.id')->all();
        $window->delete();
        $this->forgetStatusPages($monitorIds);
    }

    /**
     * @param  list<string>  $monitorIds
     */
    private function forgetStatusPages(array $monitorIds): void
    {
        foreach (array_unique($monitorIds) as $monitorId) {
            StatusPageCache::forgetForMonitor($monitorId);
        }
    }
}
