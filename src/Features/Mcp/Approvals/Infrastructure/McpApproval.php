<?php

namespace Features\Mcp\Approvals\Infrastructure;

use Carbon\CarbonImmutable;
use Features\Mcp\Infrastructure\Eloquent\McpConnection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $connection_id
 * @property string $action
 * @property string $binding
 * @property array<string, mixed> $payload
 * @property string $state
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $decided_at
 * @property McpConnection|null $connection
 */
class McpApproval extends Model
{
    use HasUuids;

    protected $fillable = ['connection_id', 'action', 'binding', 'payload', 'state', 'expires_at', 'decided_at'];

    protected $hidden = ['binding', 'payload'];

    protected function casts(): array
    {
        return [
            'payload' => 'encrypted:array',
            'expires_at' => 'immutable_datetime',
            'decided_at' => 'immutable_datetime',
        ];
    }

    public function status(): string
    {
        return $this->state === 'pending_approval' && $this->expires_at->lte(now()) ? 'expired' : $this->state;
    }

    /** @return BelongsTo<McpConnection, $this> */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(McpConnection::class);
    }
}
