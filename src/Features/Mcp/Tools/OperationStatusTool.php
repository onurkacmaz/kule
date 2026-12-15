<?php

namespace Features\Mcp\Tools;

use App\Models\User;
use Features\Mcp\Approvals\Application\OperationApprovals;
use Features\Mcp\Approvals\Infrastructure\McpApproval;
use Features\Mcp\Connections\Application\AuthorizeToolCall;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class OperationStatusTool extends Tool
{
    protected string $name = 'get_operation_status';

    protected string $description = 'Read the result of an approval requested by this Kule connection.';

    public function shouldRegister(HttpRequest $http): bool
    {
        return $http->attributes->get(KuleReadTool::ACTOR_ATTRIBUTE) instanceof User
            && is_string($http->attributes->get(KuleReadTool::CONNECTION_ATTRIBUTE));
    }

    public function schema(JsonSchema $schema): array
    {
        return ['operation_id' => $schema->string()->format('uuid')->required()];
    }

    public function handle(
        Request $request,
        HttpRequest $http,
        OperationApprovals $approvals,
        AuthorizeToolCall $authorize,
    ): ResponseFactory {
        $actor = $http->attributes->get(KuleReadTool::ACTOR_ATTRIBUTE);
        $id = $http->attributes->get(KuleReadTool::CONNECTION_ATTRIBUTE);
        if (! $actor instanceof User || ! is_string($id)) {
            return $this->error('authentication_required');
        }

        $operationId = $request->get('operation_id');
        if (! is_string($operationId) || ! Str::isUuid($operationId)) {
            return $this->error('validation_failed');
        }

        $approval = McpApproval::query()->where('connection_id', $id)->find($operationId);
        $scope = $approval ? ($approvals->operation($approval->action, required: false)['scope'] ?? null) : null;
        if ($approval?->action === 'delete_monitor') {
            $scope ??= 'monitors.write';
        }
        if ($approval === null || $scope === null) {
            return $this->error('resource_not_found');
        }

        try {
            $authorize($actor, $id, $scope);
        } catch (HttpExceptionInterface $error) {
            return $this->error($error->getStatusCode() === 429 ? 'rate_limit_exceeded' : 'permission_denied');
        }

        return Response::structured(['data' => $approvals->statusResult($approval)]);
    }

    private function error(string $code): ResponseFactory
    {
        $result = ['error' => ['code' => $code]];

        return Response::make(Response::error(json_encode($result, JSON_THROW_ON_ERROR)))->withStructuredContent($result);
    }
}
