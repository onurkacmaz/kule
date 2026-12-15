<?php

namespace Features\Mcp\Operations;

use App\Models\Organization;
use App\Models\User;
use Features\Mcp\Connections\Application\AuthorizeConnection;
use Features\Mcp\Connections\Application\AuthorizeToolCall;
use Illuminate\Support\Facades\Validator;

final readonly class ExecuteOperation
{
    public function __construct(
        private AuthorizeConnection $connection,
        private AuthorizeToolCall $rateLimitedConnection,
        private NamedOperation $runner,
        private ProjectOperationOutput $project,
    ) {}

    public function authorize(User $actor, string $connectionId, array $operation, bool $meter = false): Organization
    {
        $authorize = $meter ? $this->rateLimitedConnection : $this->connection;
        $organization = $authorize($actor, $connectionId, $operation['scope']);
        abort_unless($this->allowsRole($actor, $organization, $operation), 403);

        return $organization;
    }

    /**
     * Whether the member's current role and permissions allow this operation.
     * The connection scope and organization membership are checked separately.
     */
    public function allowsRole(User $actor, Organization $organization, array $operation): bool
    {
        if (($operation['role'] ?? null) === 'admin' && ! $organization->isAdmin($actor)) {
            return false;
        }

        if (($operation['role'] ?? null) === 'owner' && ! $organization->isOwner($actor)) {
            return false;
        }

        return ! isset($operation['permission']) || $organization->userHasPermission($actor, $operation['permission']);
    }

    public function arguments(array $operation, array $arguments): array
    {
        $rules = [];
        foreach ($operation['input'] ?? [] as $field => $type) {
            $required = str_ends_with($type, '!');
            $nullable = str_contains($type, '?');
            $type = rtrim($type, '!?');
            $rule = match ($type) {
                'object', 'array' => 'array',
                'number' => 'numeric',
                default => $type,
            };
            $rules[$field] = [$required ? 'required' : 'sometimes', $rule];
            if ($nullable) {
                $rules[$field][] = 'nullable';
            }
            if ($type === 'array') {
                $rules[$field][] = 'list';
                $rules[$field][] = 'max:1000';
            }
        }

        if (strlen(json_encode($arguments, JSON_THROW_ON_ERROR)) > 262144) {
            abort(413);
        }

        return array_replace(Validator::make($arguments, $rules)->validate(), $operation['defaults'] ?? []);
    }

    public function perform(array $operation, Organization $organization, User $actor, array $arguments): array
    {
        if (isset($operation['handoff'])) {
            $path = $operation['handoff'];
            abort_unless(str_starts_with($path, '/') && ! str_starts_with($path, '//'), 409);
            $root = rtrim((string) config('app.frontend_url'), '/');
            abort_if($root === '', 503);

            return ['status' => 'user_action_required', 'url' => $root.$path];
        }

        $raw = $this->runner->run($operation, $organization, $actor, $arguments);

        return ['status' => 'completed', ...($this->project)($raw, $operation['output'] ?? [])];
    }
}
