<?php

namespace Features\Mcp\Operations;

use App\Models\User;
use Features\Mcp\Approvals\Application\ManageApprovals;
use Features\Mcp\Approvals\Application\OperationApprovals;
use Features\Mcp\Connections\Application\AuthorizeToolCall;

final readonly class RunCatalogTool
{
    public function __construct(
        private ExecuteOperation $execute,
        private OperationApprovals $approvals,
        private ManageApprovals $monitorApprovals,
        private AuthorizeToolCall $meter,
        private RunOperationOnce $once,
        private RecordToolCall $record,
    ) {}

    public function __invoke(
        User $actor,
        string $connectionId,
        string $name,
        array $operation,
        array $arguments,
    ): array {
        return ($this->record)($actor, $connectionId, $name, function () use ($actor, $connectionId, $name, $operation, $arguments): array {
            $organization = $this->execute->authorize($actor, $connectionId, $operation, meter: true);
            $parameters = $this->execute->arguments($operation, $arguments);

            $result = match (true) {
                $name === 'delete_monitor' => $this->approvals->statusResult(
                    $this->monitorApprovals->requestMonitorDeletion($actor, $connectionId, $parameters['monitor_id'])
                ),
                $operation['approval'] ?? false => $this->approvals->request($actor, $connectionId, $name, $parameters),
                self::requiresIdempotency($operation) => ($this->once)(
                    $actor, $connectionId, $name, $operation, $parameters, $arguments['idempotency_key'] ?? null,
                    fn () => $this->execute->perform($operation, $organization, $actor, $parameters)
                ),
                default => $this->execute->perform($operation, $organization, $actor, $parameters),
            };

            $this->meter->recordUse($actor, $connectionId);

            return $result;
        });
    }

    public static function requiresIdempotency(array $operation): bool
    {
        return ! str_ends_with($operation['scope'], '.read')
            && ! ($operation['approval'] ?? false)
            && ! isset($operation['handoff']);
    }
}
