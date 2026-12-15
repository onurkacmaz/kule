<?php

namespace Features\Mcp\Auth\Infrastructure;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $client_name
 * @property string $browser_hash
 * @property array<string, string> $request_parameters
 * @property array{decision: string, organization_id?: string, permissions?: list<string>}|null $decision
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $completed_at
 */
final class OAuthTransaction extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $table = 'mcp_oauth_transactions';

    protected $fillable = ['client_name', 'browser_hash', 'request_parameters', 'expires_at'];

    protected $hidden = ['browser_hash', 'request_parameters', 'decision'];

    protected function casts(): array
    {
        return [
            'request_parameters' => 'encrypted:array',
            'decision' => 'encrypted:array',
            'expires_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
        ];
    }
}
