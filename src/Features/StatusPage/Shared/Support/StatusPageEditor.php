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
    /**
     * @throws InvalidArgumentException
     */
    public function apply(Organization $organization, StatusPage $page, array $data): StatusPage
    {
        $page->fill(Arr::only($data, ['title', 'slug', 'description', 'is_public']));
        $page->organization_id = $organization->id;

        if (array_key_exists('branding', $data)) {
            $branding = array_filter((array) $data['branding'], fn ($value) => $value !== null && $value !== '');

            // Custom branding is a paid feature; removing it is always allowed.
            if ($branding !== [] && ! (new MonitoringLimits($organization))->hasFeature(MonitoringLimits::FEATURE_STATUS_PAGE_BRANDING)) {
                throw new InvalidArgumentException('Custom branding is not included in your plan.', 402);
            }

            $page->logo_url = $branding['logo_url'] ?? null;
            $page->accent_color = $branding['accent_color'] ?? null;
        }

        $monitorIds = array_key_exists('monitor_ids', $data) ? array_values($data['monitor_ids']) : null;

        if ($monitorIds !== null) {
            $known = Monitor::query()->forOrganization($organization->id)->whereIn('id', $monitorIds)->pluck('id')->all();
            $unknown = array_values(array_diff($monitorIds, $known));

            if ($unknown !== []) {
                throw new InvalidArgumentException('Unknown monitors: '.implode(', ', $unknown).'.', 422);
            }
        }

        $page->save();

        if ($monitorIds !== null) {
            $page->monitors()->sync(
                collect($monitorIds)->mapWithKeys(fn (string $id, int $index) => [$id => ['sort_order' => $index]])->all()
            );
        }

        StatusPageCache::forget($page->id);

        return $page->fresh('monitors');
    }
}
