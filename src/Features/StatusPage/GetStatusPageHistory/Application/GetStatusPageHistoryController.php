<?php

namespace Features\StatusPage\GetStatusPageHistory\Application;

use App\Models\Organization;
use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Shared\Support\OrganizationPreferences;
use Features\StatusPage\Shared\Support\PublicStatusPageAccess;
use Features\StatusPage\Shared\Support\PublicStatusPageBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Status Pages')]
class GetStatusPageHistoryController
{
    public const int PER_PAGE = 20;

    /**
     * Incident history of a public status page.
     *
     * Every incident of the page's monitors, newest first, 20 per `page`.
     * Password-protected pages need the `X-Status-Page-Token` header.
     *
     * @unauthenticated
     */
    public function __invoke(Request $request, string $slug, PublicStatusPageBuilder $builder): JsonResponse
    {
        $page = PublicStatusPageAccess::bySlug($slug);
        PublicStatusPageAccess::ensureAllowed($page, $request->header(PublicStatusPageAccess::TOKEN_HEADER));

        $preferences = new OrganizationPreferences(Organization::query()->findOrFail($page->organization_id));
        $names = $page->monitors()->withoutOrganization()->withTrashed()->pluck('monitors.name', 'monitors.id');
        $incidents = Incident::query()
            ->withoutOrganization()
            ->whereIn('monitor_id', $names->keys())
            ->with(['updates' => fn ($query) => $query->withoutOrganization()])
            ->latest('started_at')
            ->paginate(self::PER_PAGE);

        return response()->json([
            'status' => 'success',
            'message' => __('Incident history fetched successfully'),
            'data' => [
                'title' => $page->title,
                'slug' => $page->slug,
                'timezone' => $preferences->timezone(),
                'language' => $page->language ?? $preferences->locale(),
                'incidents' => $builder->publicIncidents($incidents->items(), $names),
            ],
            'meta' => [
                'current_page' => $incidents->currentPage(),
                'last_page' => $incidents->lastPage(),
                'total' => $incidents->total(),
            ],
        ]);
    }
}
