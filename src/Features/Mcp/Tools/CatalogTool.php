<?php

namespace Features\Mcp\Tools;

use App\Models\User;
use Features\Mcp\Operations\ExecuteOperation;
use Features\Mcp\Operations\RunCatalogTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class CatalogTool extends Tool
{
    public function __construct(string $name, private readonly array $operation)
    {
        $this->name = $name;
        $this->title = ucfirst(str_replace('_', ' ', $name));
        $this->description = $operation['description'];
    }

    public function shouldRegister(HttpRequest $request, ExecuteOperation $execute): bool
    {
        $actor = $request->attributes->get(KuleReadTool::ACTOR_ATTRIBUTE);
        $connection = $request->attributes->get(KuleReadTool::CONNECTION_ATTRIBUTE);
        if (! $actor instanceof User || ! is_string($connection)) {
            return false;
        }

        try {
            $execute->authorize($actor, $connection, $this->operation);

            return true;
        } catch (HttpExceptionInterface) {
            return false;
        }
    }

    public function schema(JsonSchema $schema): array
    {
        $fields = [];
        foreach ($this->operation['input'] ?? [] as $field => $type) {
            $spec = match (rtrim($type, '!?')) {
                'uuid' => $schema->string()->format('uuid'),
                'integer' => $schema->integer(),
                'number' => $schema->number(),
                'boolean' => $schema->boolean(),
                'array' => $schema->array(),
                'object' => $schema->object(),
                default => $schema->string(),
            };

            if (str_contains($type, '?')) {
                $spec->nullable();
            }

            $fields[$field] = str_ends_with($type, '!') ? $spec->required() : $spec;
        }

        if (RunCatalogTool::requiresIdempotency($this->operation)) {
            $fields['idempotency_key'] = $schema->string()->format('uuid')->required()
                ->description('Generate a UUID for this change and reuse it if retrying the same change.');
        }

        return $fields;
    }

    public function handle(Request $request, HttpRequest $http, RunCatalogTool $run): ResponseFactory
    {
        $actor = $http->attributes->get(KuleReadTool::ACTOR_ATTRIBUTE);
        $connection = $http->attributes->get(KuleReadTool::CONNECTION_ATTRIBUTE);

        if (! $actor instanceof User || ! is_string($connection)) {
            return $this->failed('authentication_required');
        }

        try {
            return Response::structured(['data' => $run($actor, $connection, $this->name(), $this->operation, $request->all())]);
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
        } catch (Throwable $error) {
            Log::warning('Kule MCP tool failed', ['tool' => $this->name(), 'exception' => $error::class]);

            return $this->failed('internal_error');
        }
    }

    public function toArray(): array
    {
        $result = parent::toArray();
        $readOnly = str_ends_with($this->operation['scope'], '.read') && ! ($this->operation['approval'] ?? false);
        $result['annotations'] = [
            ...$result['annotations'],
            'readOnlyHint' => $readOnly,
            'destructiveHint' => ! $readOnly,
            'idempotentHint' => $readOnly,
            'openWorldHint' => ! $readOnly,
        ];

        return $result;
    }

    private function failed(string $code, array $details = []): ResponseFactory
    {
        $result = ['error' => ['code' => $code, ...$details]];

        return Response::make(Response::error(json_encode($result, JSON_THROW_ON_ERROR)))->withStructuredContent($result);
    }
}
