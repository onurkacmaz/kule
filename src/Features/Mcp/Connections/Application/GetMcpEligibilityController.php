<?php

namespace Features\Mcp\Connections\Application;

use Features\Subscription\Shared\Support\McpEligibility;
use Illuminate\Http\JsonResponse;
use Infrastructure\Tenant\TenantContext;

class GetMcpEligibilityController
{
    public function __invoke(McpEligibility $eligibility): JsonResponse
    {
        $organization = TenantContext::getOrganization();
        abort_if($organization === null, 403);

        return response()->json([
            'data' => [
                'eligible' => $eligibility->allows($organization),
                'available' => (bool) config('kule-mcp.enabled'),
                'server_url' => config('kule-mcp.enabled') ? config('kule-mcp.origin').'/mcp' : null,
            ],
        ]);
    }
}
