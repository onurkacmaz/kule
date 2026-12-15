<?php

namespace Features\Mcp\Connections\Application;

use App\Models\Organization;
use App\Models\User;
use Features\Mcp\Infrastructure\Eloquent\McpConnection;
use Features\Mcp\Operations\ExecuteOperation;
use Features\Mcp\Operations\OperationCatalog;
use Features\Mcp\Prompts\KulePrompt;
use Features\Mcp\Prompts\PromptCatalog;
use Features\Mcp\Resources\KuleResource;
use Features\Mcp\Resources\ResourceCatalog;
use Laravel\Mcp\Server\Contracts\HasUriTemplate;

final readonly class ConnectionCapabilities
{
    private const array BUILT_IN_TOOLS = [
        [
            'name' => 'list_monitors',
            'description' => 'List monitors by name, status, type, tag, pause state, or upcoming certificate or domain expiration.',
            'permission' => 'monitors.read',
            'read_only' => true,
        ],
        [
            'name' => 'get_monitor',
            'description' => 'Get monitor status, check settings, uptime statistics for 24 hours, 7 days and 30 days, and optional SLO metrics.',
            'permission' => 'monitors.read',
            'read_only' => true,
        ],
        [
            'name' => 'get_report_overview',
            'description' => 'Summarize availability, response times and incidents with an optional previous-period comparison. Dates use the organization time zone.',
            'permission' => 'reports.read',
            'read_only' => true,
        ],
        [
            'name' => 'get_sla_report',
            'description' => 'Report monthly uptime, incidents, downtime and whether each monitor met its SLO. The month is in the organization time zone.',
            'permission' => 'reports.read',
            'read_only' => true,
        ],
        [
            'name' => 'get_operation_status',
            'description' => 'Read the result of an approval requested by this Kule connection.',
            'permission' => null,
            'read_only' => true,
        ],
        [
            'name' => 'get_capabilities',
            'description' => 'List the permissions granted to this connection and the tools, resources and prompts it can use right now.',
            'permission' => null,
            'read_only' => true,
        ],
    ];

    public function __construct(
        private OperationCatalog $operations,
        private ExecuteOperation $access,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function __invoke(Organization $organization, User $actor, McpConnection $connection): array
    {
        $permissions = array_values($connection->permissions ?? []);
        $resources = $this->resources($permissions);

        return [
            'organization' => [
                'id' => $organization->id,
                'name' => $organization->name,
            ],
            'user' => [
                'id' => $actor->id,
                'name' => $actor->name,
            ],
            'connection' => [
                'id' => $connection->id,
                'client_name' => $connection->client_name,
                'permissions' => $permissions,
                'read_only' => $permissions !== [] && collect($permissions)->every(
                    fn (string $permission): bool => str_ends_with($permission, '.read'),
                ),
                'last_used_at' => $connection->last_used_at?->toISOString(),
                'created_at' => $connection->created_at?->toISOString(),
            ],
            'tools' => $this->tools($organization, $actor, $permissions),
            'resources' => $resources['resources'],
            'resource_templates' => $resources['templates'],
            'prompts' => $this->prompts($permissions),
        ];
    }

    /**
     * @param  list<string>  $permissions
     * @return list<array<string, mixed>>
     */
    private function tools(Organization $organization, User $actor, array $permissions): array
    {
        $tools = [];

        foreach (self::BUILT_IN_TOOLS as $tool) {
            if ($tool['permission'] !== null && ! in_array($tool['permission'], $permissions, true)) {
                continue;
            }

            $tools[$tool['name']] = [
                'name' => $tool['name'],
                'title' => $this->title($tool['name']),
                'description' => $tool['description'],
                'permission' => $tool['permission'],
                'read_only' => $tool['read_only'],
                'requires_approval' => false,
                'requires_user_action' => false,
            ];
        }

        foreach ($this->operations->all() as $name => $operation) {
            if (! in_array($operation['scope'], $permissions, true)
                || ! $this->access->allowsRole($actor, $organization, $operation)) {
                continue;
            }

            $readOnly = str_ends_with($operation['scope'], '.read') && ! ($operation['approval'] ?? false);

            $tools[$name] = [
                'name' => $name,
                'title' => $this->title($name),
                'description' => $operation['description'],
                'permission' => $operation['scope'],
                'read_only' => $readOnly,
                'requires_approval' => (bool) ($operation['approval'] ?? false),
                'requires_user_action' => isset($operation['handoff']),
            ];
        }

        return array_values($tools);
    }

    /**
     * @param  list<string>  $permissions
     * @return array{resources: list<array<string, mixed>>, templates: list<array<string, mixed>>}
     */
    private function resources(array $permissions): array
    {
        $resources = [];
        $templates = [];

        foreach (ResourceCatalog::all() as $class) {
            /** @var KuleResource $resource */
            $resource = app($class);
            $permission = $resource->requiredPermission();

            if ($permission !== null && ! in_array($permission, $permissions, true)) {
                continue;
            }

            if ($resource instanceof HasUriTemplate) {
                $templates[] = $resource->toArray();
            } else {
                $resources[] = $resource->toArray();
            }
        }

        return ['resources' => $resources, 'templates' => $templates];
    }

    /**
     * @param  list<string>  $permissions
     * @return list<array<string, mixed>>
     */
    private function prompts(array $permissions): array
    {
        $prompts = [];

        foreach (PromptCatalog::all() as $class) {
            /** @var KulePrompt $prompt */
            $prompt = app($class);

            if (! in_array($prompt->requiredPermission(), $permissions, true)) {
                continue;
            }

            $prompts[] = $prompt->toArray();
        }

        return $prompts;
    }

    private function title(string $name): string
    {
        return ucfirst(str_replace('_', ' ', $name));
    }
}
