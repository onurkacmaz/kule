<?php

namespace Features\Mcp\Auth\Application;

use App\Models\Organization;
use App\Models\User;
use Features\Mcp\Infrastructure\Eloquent\McpConnection;
use Features\Mcp\Operations\OperationCatalog;
use Features\Subscription\Shared\Support\McpEligibility;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final readonly class AuthorizeConsent
{
    public function __construct(
        private McpEligibility $eligibility,
        private OperationCatalog $catalog,
    ) {}

    /** @return list<string> */
    public function permissions(User $actor, Organization $organization): array
    {
        abort_if($actor->trashed() || $organization->trashed(), 403);
        abort_unless($organization->isOwner($actor) || $organization->hasUser($actor), 403);
        abort_unless($this->eligibility->allows($organization), 402);

        $permissions = ['monitors.read', 'reports.read'];

        if ($organization->userHasPermission($actor, 'monitors.manage')) {
            $permissions[] = 'monitors.write';
        }

        foreach ($this->catalog->all() as $operation) {
            if (($operation['role'] ?? null) === 'admin' && ! $organization->isAdmin($actor)
                || ($operation['role'] ?? null) === 'owner' && ! $organization->isOwner($actor)
                || isset($operation['permission']) && ! $organization->userHasPermission($actor, $operation['permission'])) {
                continue;
            }

            $permissions[] = $operation['scope'];
        }

        return array_values(array_unique($permissions));
    }

    /**
     * The OAuth adapter supplies the authenticated user, validated client
     * metadata and server-side transaction ID after the user grants consent.
     *
     * @param  list<string>  $permissions
     */
    public function approve(
        User $actor,
        string $organizationId,
        string $transactionId,
        string $clientId,
        string $clientName,
        array $permissions,
    ): McpConnection {
        Validator::make([
            'organization_id' => $organizationId,
            'transaction_id' => $transactionId,
            'client_id' => $clientId,
            'client_name' => $clientName,
            'permissions' => $permissions,
        ], [
            'organization_id' => ['required', 'uuid'],
            'transaction_id' => ['required', 'uuid'],
            'client_id' => ['required', 'string', 'max:255'],
            'client_name' => ['required', 'string', 'max:255'],
            'permissions' => ['required', 'array', 'list', 'min:1', 'max:64'],
            'permissions.*' => ['required', 'string', 'max:80', 'distinct:strict'],
        ])->validate();

        $organization = Organization::query()->findOrFail($organizationId);
        $allowed = $this->permissions($actor, $organization);
        abort_if(array_diff($permissions, $allowed) !== [], 403);

        $connection = new McpConnection([
            'user_id' => $actor->id,
            'organization_id' => $organization->id,
            'oauth_client_id' => $clientId,
            'client_name' => $clientName,
            'permissions' => $permissions,
        ]);
        $connection->authorization_transaction_id = $transactionId;

        try {
            DB::transaction(fn () => $connection->save());
        } catch (UniqueConstraintViolationException $exception) {
            if (McpConnection::query()->where('authorization_transaction_id', $transactionId)->exists()) {
                abort(409);
            }

            throw $exception;
        }

        return $connection;
    }
}
