<?php

namespace Features\Monitoring\BulkUpdateMonitors\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Support\PlanReconciler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Infrastructure\Tenant\TenantContext;

#[Group('Monitors')]
class BulkUpdateMonitorsController
{
    public const array ACTIONS = ['pause', 'resume', 'delete', 'add_tags', 'remove_tags'];

    /**
     * Pause, resume, delete or tag several monitors at once.
     *
     * Monitors the plan does not let run again are left paused and listed in
     * `skipped` with the reason.
     */
    public function __invoke(Request $request, PlanReconciler $reconciler): JsonResponse
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(self::ACTIONS)],
            'monitor_ids' => ['required', 'array', 'min:1', 'max:100'],
            'monitor_ids.*' => ['required', 'uuid', 'distinct'],
            'tags' => ['required_if:action,add_tags,remove_tags', 'array', 'max:10'],
            'tags.*' => ['required', 'string', 'max:30', 'regex:/^[\pL\pN][\pL\pN _.-]*$/u'],
        ]);

        $organization = TenantContext::getOrganization();
        $monitors = Monitor::query()->forOrganization($organization->id)->whereIn('id', $data['monitor_ids'])->orderBy('name')->get();
        $tags = array_map(Monitor::normalizeTag(...), $data['tags'] ?? []);
        $updated = [];
        $skipped = [];

        foreach ($monitors as $monitor) {
            switch ($data['action']) {
                case 'pause':
                    $monitor->forceFill(['is_paused' => true])->save();
                    break;
                case 'resume':
                    if (! $monitor->is_paused) {
                        break;
                    }
                    if ($refusal = $reconciler->resumeRefusal($organization, $monitor)) {
                        $skipped[] = ['id' => $monitor->id, 'reason' => __($refusal)];

                        continue 2;
                    }
                    $monitor->forceFill([
                        'is_paused' => false,
                        'next_check_at' => $monitor->isHeartbeat() ? $monitor->nextCheckFrom(now()) : now(),
                    ])->save();
                    break;
                case 'delete':
                    $monitor->delete();
                    break;
                case 'add_tags':
                    $monitor->tags = array_slice([...($monitor->tags ?? []), ...$tags], 0, 10);
                    $monitor->save();
                    break;
                case 'remove_tags':
                    $monitor->tags = array_values(array_diff($monitor->tags ?? [], $tags));
                    $monitor->save();
                    break;
            }

            $updated[] = $monitor->id;
        }

        return response()->json([
            'status' => 'success',
            'message' => __('Monitors updated successfully'),
            'data' => ['updated' => $updated, 'skipped' => $skipped],
        ]);
    }
}
