<?php

namespace Features\Mcp\Operations;

final class OperationCatalog
{
    /** @return array<string, array<string, mixed>> */
    public function all(): array
    {
        return [
            ...(class_exists(MonitorOperations::class) ? MonitorOperations::all() : []),
            ...(class_exists(IncidentStatusOperations::class) ? IncidentStatusOperations::all() : []),
            ...(class_exists(AlertingOperations::class) ? AlertingOperations::all() : []),
            ...(class_exists(AccountOperations::class) ? AccountOperations::all() : []),
        ];
    }

    public function find(string $name): ?array
    {
        return $this->all()[$name] ?? null;
    }
}
