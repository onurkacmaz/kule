<?php

namespace Features\Mcp\Approvals\Application;

use App\Models\Organization;
use App\Models\User;
use Features\Audit\Infrastructure\Support\AuditLogger;
use Features\Mcp\Approvals\Infrastructure\McpApproval;
use Features\Mcp\Connections\Application\AuthorizeConnection;
use Features\Mcp\Infrastructure\Eloquent\McpConnection;
use Features\Monitoring\DeleteMonitor\Application\DeleteMonitor;
use Features\Monitoring\DeleteMonitor\Application\DeleteMonitorHandler;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final readonly class ManageApprovals
{
    private const string DELETE_MONITOR = 'delete_monitor';

    private const string MONITORS_WRITE = 'monitors.write';

    // Check workers update runtime fields independently of monitor configuration.
    private const array RUNTIME_FIELDS = [
        'status', 'consecutive_failures', 'last_checked_at', 'next_check_at',
        'last_status_change_at', 'last_heartbeat_at', 'flapping_since',
        'last_run_started_at', 'last_run_duration_ms', 'last_run_exit_code',
    ];

    public function __construct(
        private AuthorizeConnection $authorize,
        private DeleteMonitorHandler $deleteMonitor,
        private AuditLogger $auditLogger,
        private OperationApprovals $operations,
    ) {}

    public function requestMonitorDeletion(User $actor, string $connectionId, string $monitorId): McpApproval
    {
        if (! Str::isUuid($monitorId)) {
            throw ValidationException::withMessages(['monitor_id' => __('A valid monitor is required.')]);
        }

        return DB::transaction(function () use ($actor, $connectionId, $monitorId): McpApproval {
            $connection = McpConnection::query()->where('user_id', $actor->id)->lockForUpdate()->find($connectionId);
            abort_if($connection === null, 403);
            $this->requireCurrentConnectionPermission($connection);
            $organization = $this->authorizeMonitorDeletion($actor, $connectionId);
            $monitor = Monitor::query()->forOrganization($organization->id)->lockForUpdate()->findOrFail($monitorId);

            $snapshot = $this->snapshot($monitor);
            $binding = $this->binding($connection, $monitor, $snapshot);
            $pending = McpApproval::query()
                ->where('connection_id', $connection->id)
                ->where('binding', $binding)
                ->where('action', self::DELETE_MONITOR)
                ->where('state', 'pending_approval')
                ->where('expires_at', '>', now())
                ->first();

            return $pending ?? McpApproval::query()->create([
                'connection_id' => $connection->id,
                'action' => self::DELETE_MONITOR,
                'binding' => $binding,
                'payload' => [
                    'monitor_id' => $monitor->id,
                    'monitor_name' => $monitor->name,
                    'snapshot' => $snapshot,
                ],
                'state' => 'pending_approval',
                'expires_at' => now()->addMinutes(15),
            ]);
        });
    }

    public function status(User $actor, string $connectionId, string $operationId): McpApproval
    {
        abort_unless(Str::isUuid($operationId), 404);
        $this->authorizeMonitorDeletion($actor, $connectionId);

        return McpApproval::query()->where('connection_id', $connectionId)->findOrFail($operationId);
    }

    /** @return Builder<McpApproval> */
    public function forOwner(User $user, Organization $organization): Builder
    {
        return McpApproval::query()->whereIn(
            'connection_id',
            McpConnection::query()->select('id')
                ->where('user_id', $user->id)
                ->where('organization_id', $organization->id)
        );
    }

    public function decide(User $user, Organization $organization, string $operationId, bool $approve): McpApproval
    {
        $connectionId = $this->forOwner($user, $organization)->findOrFail($operationId)->connection_id;

        return DB::transaction(function () use ($user, $organization, $operationId, $approve, $connectionId): McpApproval {
            $connection = McpConnection::query()
                ->where('user_id', $user->id)
                ->where('organization_id', $organization->id)
                ->lockForUpdate()->findOrFail($connectionId);
            $approval = McpApproval::query()->where('connection_id', $connectionId)->lockForUpdate()->findOrFail($operationId);

            abort_unless($approval->status() === 'pending_approval', 409);
            if ($approval->action !== self::DELETE_MONITOR) {
                if ($approve) {
                    $approval->payload = [...$approval->payload, 'result' => $this->operations->perform($user, $connection, $approval)];
                    $this->auditLogger->action('mcp.operation.completed', metadata: [
                        'source' => 'mcp',
                        'action' => $approval->action,
                        'connection_id' => $connectionId,
                        'approval_id' => $approval->id,
                    ], organizationId: $organization->id);
                }
            } elseif ($approve) {
                $this->requireCurrentConnectionPermission($connection);
                $this->authorizeMonitorDeletion($user, $connection->id);
                $monitor = Monitor::query()->forOrganization($organization->id)
                    ->lockForUpdate()->find($approval->payload['monitor_id']);
                abort_if($monitor === null || $approval->status() !== 'pending_approval', 409);

                $snapshot = $this->snapshot($monitor);
                abort_unless($snapshot === $approval->payload['snapshot']
                    && hash_equals($approval->binding, $this->binding($connection, $monitor, $snapshot)), 409);

                ($this->deleteMonitor)(new DeleteMonitor($organization, $monitor->id));
                $this->auditLogger->action('mcp.monitor.deleted', $monitor, [
                    'source' => 'mcp',
                    'connection_id' => $connection->id,
                    'approval_id' => $approval->id,
                ], $organization->id);
            }

            $approval->update([
                'state' => $approve ? 'completed' : 'rejected',
                'decided_at' => now(),
            ]);

            return $approval;
        });
    }

    private function authorizeMonitorDeletion(User $actor, string $connectionId): Organization
    {
        $organization = ($this->authorize)($actor, $connectionId, self::MONITORS_WRITE);
        abort_unless($organization->userHasPermission($actor, 'monitors.manage'), 403);

        return $organization;
    }

    private function requireCurrentConnectionPermission(McpConnection $connection): void
    {
        abort_if($connection->revoked_at !== null || ! in_array(self::MONITORS_WRITE, $connection->permissions, true), 403);
    }

    private function binding(McpConnection $connection, Monitor $monitor, string $snapshot): string
    {
        return hash_hmac(
            'sha256',
            implode(':', [self::DELETE_MONITOR, $connection->id, $monitor->id, $snapshot]),
            config('app.key')
        );
    }

    private function snapshot(Monitor $monitor): string
    {
        $configuration = array_intersect_key(
            $monitor->getAttributes(),
            array_flip(array_diff($monitor->getFillable(), self::RUNTIME_FIELDS))
        );
        ksort($configuration);

        return hash('sha256', json_encode($configuration, JSON_THROW_ON_ERROR));
    }
}
