<?php

namespace Features\Mcp\Connections\Application;

use Features\Mcp\Infrastructure\Eloquent\McpConnection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Infrastructure\Tenant\TenantContext;

class ManageConnectionsController
{
    public function index(Request $request): JsonResponse
    {
        return response()->json($this->connections($request)
            ->latest()
            ->orderBy('id')
            ->paginate(25)
            ->through($this->present(...)));
    }

    public function show(Request $request, string $connection): JsonResponse
    {
        return response()->json(['data' => $this->present($this->connections($request)->findOrFail($connection))]);
    }

    public function update(Request $request, string $connection): JsonResponse
    {
        $data = $request->validate([
            'permissions' => ['present', 'array', 'list', 'max:64'],
            'permissions.*' => ['required', 'string', 'max:80', 'distinct:strict'],
        ]);

        $updated = DB::transaction(function () use ($request, $connection, $data) {
            $record = $this->connections($request)->lockForUpdate()->findOrFail($connection);
            abort_if($record->revoked_at !== null, 409);

            if (array_diff($data['permissions'], $record->permissions) !== []) {
                throw ValidationException::withMessages([
                    'permissions' => __('Adding permissions requires reconnecting the application.'),
                ]);
            }

            $record->update(['permissions' => $data['permissions']]);

            return $record;
        });

        return response()->json(['data' => $this->present($updated)]);
    }

    public function destroy(Request $request, string $connection): Response
    {
        DB::transaction(function () use ($request, $connection): void {
            $record = $this->connections($request)->lockForUpdate()->findOrFail($connection);

            if ($record->revoked_at !== null) {
                return;
            }

            $record->forceFill(['revoked_at' => now()])->save();
            $tokens = DB::table('mcp_passport_access_tokens')->select('token_id')->where('connection_id', $record->id);
            $codes = DB::table('mcp_passport_auth_codes')->select('code_id')->where('connection_id', $record->id);
            DB::table('oauth_access_tokens')->whereIn('id', clone $tokens)->update(['revoked' => true]);
            DB::table('oauth_refresh_tokens')->whereIn('access_token_id', $tokens)->update(['revoked' => true]);
            DB::table('oauth_auth_codes')->whereIn('id', $codes)->update(['revoked' => true]);
        });

        return response()->noContent();
    }

    /** @return Builder<McpConnection> */
    private function connections(Request $request): Builder
    {
        return McpConnection::query()
            ->where('organization_id', TenantContext::getOrganizationId())
            ->where('user_id', $request->user()->getAuthIdentifier());
    }

    /** @return array<string, mixed> */
    private function present(McpConnection $connection): array
    {
        return [
            'id' => $connection->id,
            'client_name' => $connection->client_name,
            'permissions' => $connection->permissions,
            'last_used_at' => $connection->last_used_at?->toISOString(),
            'revoked_at' => $connection->revoked_at?->toISOString(),
            'created_at' => $connection->created_at?->toISOString(),
        ];
    }
}
