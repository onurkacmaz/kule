<?php

namespace Features\Monitoring\Infrastructure\Eloquent\Models;

use App\Models\User;
use Features\Monitoring\Infrastructure\Eloquent\Factories\PushSubscriptionFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Infrastructure\Tenant\Traits\BelongsToOrganizationTrait;

/**
 * A browser that installed the Kule PWA and granted push permission: the Web
 * Push credentials of that device, for one user and organization.
 *
 * @property string $id
 * @property string $user_id
 * @property string $organization_id
 * @property string $endpoint
 * @property string $endpoint_hash
 * @property string $p256dh
 * @property string $auth
 * @property string|null $user_agent
 * @property Carbon|null $last_used_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class PushSubscription extends Model
{
    use BelongsToOrganizationTrait, HasFactory, HasUuids;

    protected static function newFactory(): PushSubscriptionFactory
    {
        return PushSubscriptionFactory::new();
    }

    /**
     * The stable identity of an endpoint: the endpoint itself is stored
     * encrypted (so it cannot be compared), while this plain hash can be
     * found and kept unique per organization.
     */
    public static function hashEndpoint(string $endpoint): string
    {
        return hash('sha256', $endpoint);
    }

    protected $fillable = [
        'user_id',
        'organization_id',
        'endpoint',
        'endpoint_hash',
        'p256dh',
        'auth',
        'user_agent',
        'last_used_at',
    ];

    // Credentials: never shown back in full.
    protected $hidden = [
        'endpoint',
        'endpoint_hash',
        'p256dh',
        'auth',
    ];

    protected function casts(): array
    {
        return [
            'endpoint' => 'encrypted',
            'p256dh' => 'encrypted',
            'auth' => 'encrypted',
            'last_used_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
