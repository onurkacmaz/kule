<?php

namespace Features\StatusPage\GetPublicStatusPageByDomain\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\StatusPage\Shared\Support\PublicStatusPageAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Status Pages')]
class GetPublicStatusPageByDomainController
{
    /**
     * Get a public status page by its custom domain.
     *
     * No authentication is required. Answers like the slug endpoint, for
     * active custom domains only.
     *
     * @unauthenticated
     */
    public function __invoke(Request $request, string $domain, GetPublicStatusPageByDomainHandler $handler): JsonResponse
    {
        $page = $handler(
            command: new GetPublicStatusPageByDomain(
                domain: $domain,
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
