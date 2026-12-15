<?php

namespace Features\Mcp\Tools;

use App\Models\User;
use Features\Mcp\Connections\Application\AuthorizeConnection;
use Features\Mcp\Connections\Application\AuthorizeToolCall;
use Features\Mcp\Connections\Application\ConnectionCapabilities;
use Features\Mcp\Infrastructure\Eloquent\McpConnection;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class GetCapabilitiesTool extends Tool
{
    protected string $name = 'get_capabilities';

    protected string $title = 'Get connection capabilities';

    protected string $description = 'List the permissions granted to this connection and the tools, resources and prompts it can use right now.';

    public function shouldRegister(HttpRequest $http, AuthorizeConnection $authorize): bool
    {
        $actor = $http->attributes->get(KuleReadTool::ACTOR_ATTRIBUTE);
        $connection = $http->attributes->get(KuleReadTool::CONNECTION_ATTRIBUTE);

        if (! $actor instanceof User || ! is_string($connection)) {
            return false;
        }

        try {
            $authorize($actor, $connection);

            return true;
        } catch (HttpExceptionInterface) {
            return false;
        }
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    public function handle(
        Request $request,
        HttpRequest $http,
        AuthorizeToolCall $authorize,
        ConnectionCapabilities $capabilities,
    ): ResponseFactory {
        $actor = $http->attributes->get(KuleReadTool::ACTOR_ATTRIBUTE);
        $connection = $http->attributes->get(KuleReadTool::CONNECTION_ATTRIBUTE);

        if (! $actor instanceof User || ! is_string($connection)) {
            return $this->failed('authentication_required');
        }

        try {
            $organization = $authorize($actor, $connection);
            $model = McpConnection::query()
                ->where('organization_id', $organization->id)
                ->where('user_id', $actor->id)
                ->whereNull('revoked_at')
                ->findOrFail($connection);
            $result = $capabilities($organization, $actor, $model);
            $authorize->recordUse($actor, $connection);

            return Response::structured(['data' => $result]);
        } catch (HttpExceptionInterface $error) {
            return $this->failed(match ($error->getStatusCode()) {
                402 => 'payment_required',
                403 => 'permission_denied',
                404 => 'resource_not_found',
                429 => 'rate_limit_exceeded',
                default => 'operation_unavailable',
            });
        } catch (Throwable $error) {
            Log::warning('Kule MCP tool failed', ['tool' => $this->name, 'exception' => $error::class]);

            return $this->failed('internal_error');
        }
    }

    private function failed(string $code): ResponseFactory
    {
        $result = ['error' => ['code' => $code]];

        return Response::make(Response::error(json_encode($result, JSON_THROW_ON_ERROR)))->withStructuredContent($result);
    }
}
