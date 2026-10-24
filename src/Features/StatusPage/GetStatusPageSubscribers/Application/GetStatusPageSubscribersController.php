<?php

namespace Features\StatusPage\GetStatusPageSubscribers\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Infrastructure\Http\Pagination;
use Infrastructure\Tenant\TenantContext;

#[Group('Status Pages')]
class GetStatusPageSubscribersController
{
    /**
     * List the e-mail subscribers of a status page, newest first.
     */
    public function __invoke(Request $request, string $statusPageId): JsonResponse
    {
        $page = StatusPage::query()->forOrganization(TenantContext::getOrganizationId())->findOrFail($statusPageId);

        $subscribers = $page->subscribers()->latest()->paginate(Pagination::perPage($request), ['id', 'email', 'confirmed_at', 'created_at'], 'page', Pagination::page($request));

        return response()->json([
            'status' => 'success',
            'message' => __('Subscribers fetched successfully'),
            'data' => $subscribers->items(),
            'meta' => [
                'current_page' => $subscribers->currentPage(),
                'last_page' => $subscribers->lastPage(),
                'per_page' => $subscribers->perPage(),
                'total' => $subscribers->total(),
                'from' => $subscribers->firstItem(),
                'to' => $subscribers->lastItem(),
            ],
        ]);
    }
}
