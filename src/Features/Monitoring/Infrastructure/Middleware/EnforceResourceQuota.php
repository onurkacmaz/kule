<?php

namespace Features\Monitoring\Infrastructure\Middleware;

use Closure;
use Features\Monitoring\Shared\Support\MonitoringLimits;
use Illuminate\Http\Request;
use Infrastructure\Http\ApiError;
use Infrastructure\Tenant\TenantContext;
use Symfony\Component\HttpFoundation\Response;

class EnforceResourceQuota
{
    /**
     * Refuse to create a resource once the organization reached its plan's
     * limit for it. Same contract as the boilerplate's `limit:<resource>`
     * middleware, which counts the same way (UsageTracker counters), but a
     * plan without the limit falls back to `monitoring.defaults` instead of
     * being unlimited.
     *
     * Usage: ->middleware('quota:monitors')
     */
    public function handle(Request $request, Closure $next, string $resource): Response
    {
        $organization = TenantContext::getOrganization();

        if (! $organization) {
            return ApiError::make('Organization context is required.', 403);
        }

        $limits = new MonitoringLimits($organization);

        if ($limits->hasReached($resource)) {
            $summary = $limits->summary($resource);

            return ApiError::make("You have reached the limit for {$resource}.", 429, [
                'resource' => $resource,
                'current' => $summary['current'],
                'limit' => $summary['limit'],
                'upgrade_required' => true,
            ]);
        }

        return $next($request);
    }
}
