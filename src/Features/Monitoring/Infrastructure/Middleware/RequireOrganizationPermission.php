<?php

namespace Features\Monitoring\Infrastructure\Middleware;

use Closure;
use Features\Monitoring\Shared\Support\MonitoringPermissions;
use Illuminate\Http\Request;
use Infrastructure\Http\ApiError;
use Infrastructure\Tenant\TenantContext;
use Symfony\Component\HttpFoundation\Response;

class RequireOrganizationPermission
{
    /**
     * Ensure the authenticated user holds the permission (by slug) in the
     * current organization. Owners and admins always pass.
     *
     * Usage: ->middleware('tenant.permission:monitors.manage')
     */
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $organization = TenantContext::getOrganization();
        $user = $request->user();

        if (! $organization || ! $user) {
            return ApiError::make('Organization context is required. Please provide X-Organization-Id header.', 403);
        }

        if (! MonitoringPermissions::allows($organization, $user, $permission)) {
            return ApiError::make('You do not have permission to perform this action.', 403, [
                'permission' => $permission,
            ]);
        }

        return $next($request);
    }
}
