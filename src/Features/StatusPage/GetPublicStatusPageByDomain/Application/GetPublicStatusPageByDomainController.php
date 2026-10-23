<?php

namespace Features\StatusPage\GetPublicStatusPageByDomain\Application;

use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;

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
    public function __invoke(string $domain, GetPublicStatusPageByDomainHandler $handler): JsonResponse
    {
        $page = $handler(
            command: new GetPublicStatusPageByDomain(
                domain: $domain,
            )
        );

        return response()->json([
            'status' => 'success',
            'message' => __('Status page fetched successfully'),
            'data' => $page,
        ]);
    }
}
