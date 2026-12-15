<?php

namespace Features\Mcp\Resources;

use App\Models\Organization;
use App\Models\User;
use Features\Mcp\Connections\Application\AuthorizeConnection;
use Features\Mcp\Connections\Application\AuthorizeToolCall;
use Features\Mcp\Operations\ExecuteOperation;
use Features\Mcp\Operations\OperationCatalog;
use Features\Mcp\Tools\KuleReadTool;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Resource;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

abstract class KuleResource extends Resource
{
    protected string $mimeType = 'application/json';

    /** The connection permission required to read this resource. Null allows any permissioned connection. */
    protected ?string $permission = null;

    public function requiredPermission(): ?string
    {
        return $this->permission;
    }

    public function shouldRegister(HttpRequest $request, AuthorizeConnection $authorize): bool
    {
        $actor = $request->attributes->get(KuleReadTool::ACTOR_ATTRIBUTE);
        $connection = $request->attributes->get(KuleReadTool::CONNECTION_ATTRIBUTE);

        if (! $actor instanceof User || ! is_string($connection)) {
            return false;
        }

        try {
            $authorize($actor, $connection, $this->permission);

            return true;
        } catch (HttpExceptionInterface) {
            return false;
        }
    }

    public function handle(Request $request, HttpRequest $http, AuthorizeToolCall $authorize): Response
    {
        $actor = $http->attributes->get(KuleReadTool::ACTOR_ATTRIBUTE);
        $connection = $http->attributes->get(KuleReadTool::CONNECTION_ATTRIBUTE);

        if (! $actor instanceof User || ! is_string($connection)) {
            return $this->failed('authentication_required');
        }

        try {
            $organization = $authorize($actor, $connection, $this->permission);
        } catch (HttpExceptionInterface $error) {
            return $this->failed(match ($error->getStatusCode()) {
                402 => 'payment_required',
                403 => 'permission_denied',
                429 => 'rate_limit_exceeded',
                default => 'operation_unavailable',
            });
        }

        try {
            $data = $this->data($organization, $actor, $connection, $request);
        } catch (ValidationException $error) {
            return $this->failed('validation_failed', ['fields' => array_keys($error->errors())]);
        } catch (HttpExceptionInterface $error) {
            return $this->failed(match ($error->getStatusCode()) {
                402 => 'payment_required',
                403 => 'permission_denied',
                404 => 'resource_not_found',
                409 => 'operation_conflict',
                413 => 'payload_too_large',
                422 => 'validation_failed',
                429 => 'rate_limit_exceeded',
                default => 'operation_unavailable',
            });
        } catch (ModelNotFoundException) {
            return $this->failed('resource_not_found');
        } catch (Throwable $error) {
            Log::warning('Kule MCP resource failed', ['resource' => $this->name(), 'exception' => $error::class]);

            return $this->failed('internal_error');
        }

        $authorize->recordUse($actor, $connection);

        return Response::json($data);
    }

    /**
     * @return array<string, mixed>
     */
    abstract protected function data(Organization $organization, User $actor, string $connectionId, Request $request): array;

    /**
     * Run a declared catalog read operation through its existing route or handler
     * and projection, so resources never expose more fields than the MCP tools do.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    protected function operation(string $name, Organization $organization, User $actor, array $arguments = []): array
    {
        $operation = app(OperationCatalog::class)->find($name);
        abort_if($operation === null, 500);
        abort_unless(
            str_ends_with((string) ($operation['scope'] ?? ''), '.read')
                && ! isset($operation['handoff'])
                && ! ($operation['approval'] ?? false),
            500,
        );

        $execute = app(ExecuteOperation::class);
        abort_unless($execute->allowsRole($actor, $organization, $operation), 403);

        return $execute->perform($operation, $organization, $actor, $execute->arguments($operation, $arguments));
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function failed(string $code, array $details = []): Response
    {
        return Response::error(json_encode(['error' => ['code' => $code, ...$details]], JSON_THROW_ON_ERROR));
    }
}
