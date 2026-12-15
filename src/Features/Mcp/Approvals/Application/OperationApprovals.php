<?php

namespace Features\Mcp\Approvals\Application;

use App\Models\Organization;
use App\Models\User;
use Features\Mcp\Approvals\Infrastructure\McpApproval;
use Features\Mcp\Infrastructure\Eloquent\McpConnection;
use Features\Mcp\Operations\ExecuteOperation;
use Features\Mcp\Operations\OperationCatalog;
use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Infrastructure\Tenant\Scopes\BelongsToOrganization;

final readonly class OperationApprovals
{
    private const int TTL_MINUTES = 15;

    public function __construct(private OperationCatalog $catalog, private ExecuteOperation $execute) {}

    public function request(User $actor, string $connectionId, string $name, array $parameters): array
    {
        return DB::transaction(function () use ($actor, $connectionId, $name, $parameters) {
            $connection = McpConnection::query()->where('user_id', $actor->id)->lockForUpdate()->findOrFail($connectionId);
            $operation = $this->operation($name);
            abort_if($connection->revoked_at !== null || ! in_array($operation['scope'], $connection->permissions, true), 403);
            $organization = $this->execute->authorize($actor, $connectionId, $operation);

            $payload = [
                'parameters' => $parameters,
                'signature' => $this->signature($operation),
                'targets' => $this->targets($operation, $organization, $parameters),
            ];
            $destination = $this->notificationDestination($name, $parameters, $organization->id);
            if ($destination !== []) {
                $payload['notification_destination'] = $destination;
            }
            $binding = $this->binding($connection->id, $name, $payload);
            $approval = McpApproval::query()->where([
                'connection_id' => $connection->id,
                'action' => $name,
                'binding' => $binding,
                'state' => 'pending_approval',
            ])->where('expires_at', '>', now())->first()
                ?? McpApproval::query()->create([
                    'connection_id' => $connection->id,
                    'action' => $name,
                    'binding' => $binding,
                    'payload' => $payload,
                    'state' => 'pending_approval',
                    'expires_at' => now()->addMinutes(self::TTL_MINUTES),
                ]);

            return $this->statusResult($approval);
        });
    }

    public function perform(User $actor, McpConnection $connection, McpApproval $approval): array
    {
        $operation = $this->operation($approval->action);
        abort_if($connection->revoked_at !== null || ! in_array($operation['scope'], $connection->permissions, true), 403);
        $organization = $this->execute->authorize($actor, $connection->id, $operation);
        $payload = $approval->payload;

        abort_unless(isset($payload['signature'], $payload['parameters'], $payload['targets'])
            && $payload['signature'] === $this->signature($operation)
            && hash_equals($approval->binding, $this->binding($connection->id, $approval->action, $payload)), 409);
        $current = $this->targets($operation, $organization, $payload['parameters']);
        abort_unless($current === $payload['targets'] && $approval->status() === 'pending_approval', 409);

        return $this->execute->perform($operation, $organization, $actor, $payload['parameters']);
    }

    public function operation(string $name, bool $required = true): ?array
    {
        $operation = $this->catalog->find($name);
        if ($required) {
            abort_unless($operation !== null && ($operation['approval'] ?? false), 409);
        }

        return $operation;
    }

    public function statusResult(McpApproval $approval): array
    {
        $result = [
            'operation_id' => $approval->id,
            'status' => $approval->status(),
            'action' => $approval->action,
            'expires_at' => $approval->expires_at->toISOString(),
        ];

        if ($approval->status() === 'pending_approval' && config('app.frontend_url')) {
            $organizationId = $approval->connection?->organization_id;
            if ($organizationId !== null) {
                $query = http_build_query(['organization' => $organizationId]);
                $result['approval_url'] = rtrim(config('app.frontend_url'), '/').'/settings/mcp/approvals/'.$approval->id.'?'.$query;
            }
        }

        if ($approval->status() === 'completed' && isset($approval->payload['result'])) {
            $result['result'] = $approval->payload['result'];
        }

        return $result;
    }

    public function preview(McpApproval $approval): array
    {
        $result = [];
        $parameters = $approval->payload['parameters'] ?? [];
        foreach ($parameters as $key => $value) {
            if ($key === 'config' && str_ends_with($approval->action, '_notification_channel')) {
                continue;
            }

            if (preg_match('/(secret|token|password|credential|header|auth|cookie|body|content|csv|logo)/i', $key)) {
                $result[$key] = '[redacted]';
            } elseif (is_string($value) && Str::isUrl($value, ['http', 'https'])) {
                $result[$key] = (string) parse_url($value, PHP_URL_HOST);
            } elseif (is_scalar($value) || $value === null) {
                $result[$key] = is_string($value) ? Str::limit($value, 250) : $value;
            } elseif (is_array($value)) {
                $result[$key] = count($value);
            }
        }

        $destination = $approval->payload['notification_destination']
            ?? $this->notificationDestination($approval->action, $parameters, $approval->connection?->organization_id);

        return [...$result, ...$destination];
    }

    private function notificationDestination(string $action, array $parameters, ?string $organizationId): array
    {
        if (! in_array($action, ['create_notification_channel', 'update_notification_channel', 'test_notification_channel'], true)) {
            return [];
        }

        $channelId = $parameters['notification_channel_id'] ?? null;
        $channel = is_string($channelId) && $organizationId !== null
            ? NotificationChannel::query()->forOrganization($organizationId)->find($channelId)
            : null;
        $pendingConfig = $parameters['config'] ?? [];
        $config = array_replace($channel?->config ?? [], is_array($pendingConfig) ? $pendingConfig : []);
        $result = [];
        if ($channel !== null) {
            $result['channel_name'] = $channel->name;
            $result['type'] = $channel->type->value;
        }

        $recipientFields = [
            'addresses' => ['email_recipients', fn (string $value) => filter_var($value, FILTER_VALIDATE_EMAIL) !== false],
            'to' => ['phone_recipients', fn (string $value) => preg_match('/\A\+[1-9][0-9]{6,14}\z/', $value) === 1],
            'user_ids' => ['push_recipients', Str::isUuid(...)],
        ];
        foreach ($recipientFields as $field => [$label, $valid]) {
            if (is_array($config[$field] ?? null)) {
                $values = array_filter($config[$field], static fn ($value) => is_string($value) && $valid($value));
                if ($values !== []) {
                    $result[$label] = implode(', ', array_slice($values, 0, 20));
                }
            }
        }

        if (is_string($config['webhook_url'] ?? null) && Str::isUrl($config['webhook_url'], ['https'])) {
            $result += $this->webhookDestination($config['webhook_url']);
        }
        if (is_string($config['chat_id'] ?? null) && preg_match('/\A(?:-?[0-9]+|@[A-Za-z0-9_]+)\z/', $config['chat_id'])) {
            $result['chat_id'] = $config['chat_id'];
        }

        return $result;
    }

    private function webhookDestination(string $url): array
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $path = (string) parse_url($url, PHP_URL_PATH);
        $destination = ['webhook_host' => $host];

        if ($host === 'hooks.slack.com' && preg_match('~\A/services/(T[A-Z0-9]+)/(B[A-Z0-9]+)/[^/]+\z~', $path, $parts)) {
            $destination['webhook_destination_id'] = $parts[1].' / '.$parts[2];
        } elseif (in_array($host, ['discord.com', 'discordapp.com', 'ptb.discord.com', 'canary.discord.com'], true)
            && preg_match('~\A/api/(?:v[0-9]+/)?webhooks/([0-9]+)/[^/]+\z~', $path, $parts)) {
            $destination['webhook_destination_id'] = $parts[1];
        } elseif ($host === 'chat.googleapis.com' && preg_match('~\A/v1/spaces/([A-Za-z0-9_-]+)/messages\z~', $path, $parts)) {
            $destination['webhook_destination_id'] = $parts[1];
        }

        return $destination;
    }

    private function targets(array $operation, Organization $organization, array $parameters): array
    {
        $result = [];

        foreach ($operation['targets'] ?? [] as $argument => $model) {
            $values = $parameters[$argument] ?? null;
            if ($values === null || $values === []) {
                continue;
            }

            $ids = array_values(array_unique(is_array($values) ? $values : [$values], SORT_REGULAR));
            abort_unless(count($ids) > 0 && count($ids) <= 1000, 422);
            foreach ($ids as $id) {
                abort_unless(is_string($id) && Str::isUuid($id), 422);
            }

            $records = $model::query()->withoutGlobalScope(BelongsToOrganization::class)->where('organization_id', $organization->id)->whereKey($ids)
                ->orderBy('id')->lockForUpdate()->get();
            abort_unless($records->count() === count($ids), 404);

            foreach ($records as $record) {
                $fields = array_diff($record->getFillable(), [
                    'status', 'consecutive_failures', 'last_checked_at', 'next_check_at',
                    'last_status_change_at', 'last_heartbeat_at', 'last_run_started_at',
                    'last_run_duration_ms', 'last_run_exit_code', 'flapping_since',
                ]);
                $configuration = array_intersect_key($record->getAttributes(), array_flip($fields));
                ksort($configuration);
                $result[$argument][$record->getKey()] = $this->signature($configuration);
            }
        }

        return $result;
    }

    private function binding(string $connection, string $action, array $payload): string
    {
        return $this->signature([$connection, $action, $payload]);
    }

    private function signature(array $value): string
    {
        return hash_hmac('sha256', json_encode($value, JSON_THROW_ON_ERROR), config('app.key'));
    }
}
