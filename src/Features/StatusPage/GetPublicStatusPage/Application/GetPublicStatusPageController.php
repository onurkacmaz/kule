<?php

namespace Features\StatusPage\GetPublicStatusPage\Application;

use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;

#[Group('Status Pages')]
class GetPublicStatusPageController
{
    /**
     * Get a public status page.
     *
     * No authentication is required. The overall status is `operational`,
     * `partial_outage`, `major_outage` or `unknown`.
     *
     * @unauthenticated
     */
    public function __invoke(string $slug, GetPublicStatusPageHandler $handler): JsonResponse
    {
        $page = $handler(
            command: new GetPublicStatusPage(
                slug: $slug,
            )
        );

        return response()->json([
            'status' => 'success',
            'message' => __('Status page fetched successfully'),
            'data' => $page,
        ]);
    }
}
