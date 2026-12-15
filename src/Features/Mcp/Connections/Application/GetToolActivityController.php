<?php

namespace Features\Mcp\Connections\Application;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Infrastructure\Tenant\TenantContext;

final class GetToolActivityController
{
    public function __invoke(Request $request): JsonResponse
    {
        return response()->json(DB::table('mcp_tool_calls as activity')
            ->join('mcp_connections as connections', 'connections.id', '=', 'activity.connection_id')
            ->where('connections.organization_id', TenantContext::getOrganizationId())
            ->where('connections.user_id', $request->user()->getAuthIdentifier())
            ->select([
                'activity.id', 'connections.client_name', 'activity.tool',
                'activity.outcome', 'activity.duration_ms', 'activity.created_at',
            ])
            ->orderByDesc('activity.id')
            ->paginate(25));
    }
}
