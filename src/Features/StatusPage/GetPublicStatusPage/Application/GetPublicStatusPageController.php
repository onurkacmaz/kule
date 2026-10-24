<?php

namespace Features\StatusPage\GetPublicStatusPage\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\StatusPage\Shared\Support\PublicStatusPageAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Status Pages')]
class GetPublicStatusPageController
{
    /**
     * Get a public status page.
     *
     * No authentication is required. The overall status is `operational`,
     * `maintenance`, `degraded_performance`, `partial_outage`, `major_outage`
     * or `unknown`. A password-protected page answers `401` with
     * `password_required` unless the request carries the token of
     * `POST …/unlock` in `X-Status-Page-Token`.
     *
     * @unauthenticated
     */
    public function __invoke(Request $request, string $slug, GetPublicStatusPageHandler $handler): JsonResponse
    {
        $page = $handler(
            command: new GetPublicStatusPage(
                slug: $slug,
                token: $request->header(PublicStatusPageAccess::TOKEN_HEADER),
            )
        );

        return response()->json([
            'status' => 'success',
            'message' => __('Status page fetched successfully'),
            'data' => $page,
        ]);
    }
}
