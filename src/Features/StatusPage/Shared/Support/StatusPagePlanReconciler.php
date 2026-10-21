<?php

namespace Features\StatusPage\Shared\Support;

use App\Models\Organization;
use Features\Monitoring\Shared\Support\MonitoringLimits;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;

/**
 * Keeps the number of public status pages within the organization's plan:
 * after a downgrade, the most recent public pages are unpublished (not
 * deleted), and pages cannot be published again beyond the limit.
 */
class StatusPagePlanReconciler
{
    /**
     * @return list<string> the unpublished pages
     */
    public function reconcile(Organization $organization): array
    {
        $maximum = (new MonitoringLimits($organization))->limit('status_pages');

        if ($maximum < 0) {
            return [];
        }

        $unpublished = StatusPage::query()
            ->forOrganization($organization->id)
            ->where('is_public', true)
            ->oldest()
            ->orderBy('id')
            ->get()
            ->slice($maximum)
            ->each(function (StatusPage $page): void {
                $page->forceFill(['is_public' => false])->save();
                StatusPageCache::forget($page->id);
            });

        return $unpublished->pluck('id')->values()->all();
    }

    /**
     * Whether another page of the organization can be made public.
     */
    public function canPublish(Organization $organization, StatusPage $page): bool
    {
        $maximum = (new MonitoringLimits($organization))->limit('status_pages');

        if ($maximum < 0) {
            return true;
        }

        $public = StatusPage::query()
            ->forOrganization($organization->id)
            ->where('is_public', true)
            ->when($page->exists, fn ($query) => $query->whereKeyNot($page->getKey()))
            ->count();

        return $public < $maximum;
    }
}
