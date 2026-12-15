<?php

namespace Features\Mcp\Infrastructure\Eloquent;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $organization_id
 * @property string $user_id
 * @property string|null $authorization_transaction_id
 * @property string $oauth_client_id
 * @property string $client_name
 * @property list<string> $permissions
 * @property Carbon|null $last_used_at
 * @property Carbon|null $revoked_at
 */
class McpConnection extends Model
{
    use HasUuids;

    protected $fillable = [
        'organization_id',
        'user_id',
        'oauth_client_id',
        'client_name',
        'permissions',
    ];

    protected $hidden = ['authorization_transaction_id'];

    protected function casts(): array
    {
        return [
            'permissions' => 'array',
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }
}
