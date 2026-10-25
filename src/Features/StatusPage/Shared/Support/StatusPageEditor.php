<?php

namespace Features\StatusPage\Shared\Support;

use App\Models\Organization;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Support\MonitoringLimits;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Illuminate\Support\Arr;
use InvalidArgumentException;

/**
 * Applies validated changes to a status page.
 */
final class StatusPageEditor
{
    public function __construct(
        private readonly StatusPagePlanReconciler $reconciler
    ) {}

    /**
     * @throws InvalidArgumentException
     */
    public function apply(Organization $organization, StatusPage $page, array $data): StatusPage
    {
        $wasPublic = $page->exists && $page->getOriginal('is_public');

        $page->fill(Arr::only($data, ['title', 'slug', 'description', 'is_public', 'language']));
        $page->organization_id = $organization->id;

        // Pages unpublished after a downgrade stay private until the plan allows them.
        if ($page->is_public && ! $wasPublic && ! $this->reconciler->canPublish($organization, $page)) {
            throw new InvalidArgumentException('Your plan does not allow more public status pages.', 402);
        }

        if (array_key_exists('branding', $data)) {
            $branding = array_filter((array) $data['branding'], fn ($value) => $value !== null && $value !== '');

            // Custom branding is a paid feature; removing it is always allowed.
            if ($branding !== [] && ! (new MonitoringLimits($organization))->hasFeature(MonitoringLimits::FEATURE_STATUS_PAGE_BRANDING)) {
                throw new InvalidArgumentException('Custom branding is not included in your plan.', 402);
            }

            $page->logo_url = $branding['logo_url'] ?? null;
            $page->accent_color = $branding['accent_color'] ?? null;
        }

        if (array_key_exists('password', $data)) {
            // Making a page private is a paid feature; opening it is always allowed.
            if ($data['password'] !== null && ! (new MonitoringLimits($organization))->hasFeature(MonitoringLimits::FEATURE_STATUS_PAGE_PRIVATE)) {
                throw new InvalidArgumentException('Password-protected status pages are not included in your plan.', 402);
            }

            $page->password = $data['password'];
        }

        $monitorIds = array_key_exists('monitor_ids', $data) ? array_values($data['monitor_ids']) : null;
        $groupOf = [];

        if (array_key_exists('groups', $data)) {
            $monitorIds = [];

            foreach ($data['groups'] as $group) {
                $name = trim((string) ($group['name'] ?? '')) ?: null;

                foreach ($group['monitor_ids'] as $id) {
                    if (! in_array($id, $monitorIds, true)) {
                        $monitorIds[] = $id;
                        $groupOf[$id] = $name;
                    }
                }
            }
        }

        if ($monitorIds !== null) {
            $known = Monitor::query()->forOrganization($organization->id)->whereIn('id', $monitorIds)->pluck('id')->all();
            $unknown = array_values(array_diff($monitorIds, $known));

            if ($unknown !== []) {
                throw new InvalidArgumentException(__('Unknown monitors: :monitors.', ['monitors' => implode(', ', $unknown)]), 422);
            }
        }

        $page->save();

        if ($monitorIds !== null) {
            $page->monitors()->sync(
                collect($monitorIds)->mapWithKeys(fn (string $id, int $index) => [$id => ['sort_order' => $index, 'group_name' => $groupOf[$id] ?? null]])->all()
            );
        }

        StatusPageCache::forget($page->id);

        return $page->fresh('monitors');
    }
}
