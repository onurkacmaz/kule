<?php

namespace Features\Mcp\Tools;

use App\Models\User;
use Features\Mcp\Connections\Application\AuthorizeConnection;
use Features\Mcp\Operations\RecordToolCall;
use Features\Mcp\Tools\Application\CallTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

abstract class KuleReadTool extends Tool
{
    public const string ACTOR_ATTRIBUTE = 'kule_mcp_actor';

    public const string CONNECTION_ATTRIBUTE = 'kule_mcp_connection_id';

    protected string $permission;

    public function shouldRegister(HttpRequest $request, AuthorizeConnection $authorize): bool
    {
        $context = $this->context($request);

        if ($context === null) {
            return false;
        }

        try {
            $authorize($context['actor'], $context['connection_id'], $this->permission);

            return true;
        } catch (HttpExceptionInterface $error) {
            if (in_array($error->getStatusCode(), [402, 403], true)) {
                return false;
            }

            throw $error;
        }
    }

    public function handle(Request $request, HttpRequest $httpRequest, CallTool $call, RecordToolCall $record): ResponseFactory
    {
        $context = $this->context($httpRequest);

        if ($context === null) {
            return $this->error(['error' => [
                'code' => 'authentication_required',
                'message' => 'A verified Kule connection is required.',
            ]]);
        }

        try {
            $result = $record($context['actor'], $context['connection_id'], $this->name(),
                fn () => $call($context['actor'], $context['connection_id'], $this->name(), $request->all()),
            );
        } catch (Throwable $error) {
            report($error);

            return $this->error(['error' => [
                'code' => 'internal_error',
                'message' => 'An internal server error occurred.',
            ]]);
        }

        return isset($result['error']) ? $this->error($result) : Response::structured($result);
    }

    /**
     * @return array<string, mixed>
     */
    protected function pagination(JsonSchema $schema): array
    {
        return [
            'page' => $schema->integer()->min(1)->max(2147483647)->default(1)->description('Page number.'),
            'per_page' => $schema->integer()->min(1)->max(100)->default(25)->description('Rows per page.'),
        ];
    }

    /**
     * @return array{actor: User, connection_id: string}|null
     */
    private function context(HttpRequest $request): ?array
    {
        $actor = $request->attributes->get(self::ACTOR_ATTRIBUTE);
        $connection = $request->attributes->get(self::CONNECTION_ATTRIBUTE);

        if (! $actor instanceof User || ! is_string($connection) || ! Str::isUuid($connection)) {
            return null;
        }

        return ['actor' => $actor, 'connection_id' => $connection];
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function error(array $result): ResponseFactory
    {
        return Response::make(Response::error(json_encode($result, JSON_THROW_ON_ERROR)))
            ->withStructuredContent($result);
    }
}
