<?php

namespace Features\StatusPage\GetStatusPageSubscribers\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPageSubscriber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Infrastructure\Http\Pagination;
use Infrastructure\Tenant\TenantContext;

#[Group('Status Pages')]
class GetStatusPageSubscribersController
{
    /**
     * List the subscribers of a status page, newest first. Webhooks only show their host.
     */
    public function __invoke(Request $request, string $statusPageId): JsonResponse
    {
        $page = StatusPage::query()->forOrganization(TenantContext::getOrganizationId())->findOrFail($statusPageId);

        $subscribers = $page->subscribers()->latest()->paginate(Pagination::perPage($request), ['id', 'channel', 'email', 'webhook_url', 'confirmed_at', 'created_at'], 'page', Pagination::page($request));

        return response()->json([
            'status' => 'success',
            'message' => __('Subscribers fetched successfully'),
            'data' => collect($subscribers->items())->map(fn (StatusPageSubscriber $subscriber) => [
                'id' => $subscriber->id,
                'channel' => $subscriber->channel,
                'email' => $subscriber->email,
                'webhook_url' => $subscriber->maskedWebhookUrl(),
                'confirmed_at' => $subscriber->confirmed_at,
                'created_at' => $subscriber->created_at,
            ])->all(),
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
