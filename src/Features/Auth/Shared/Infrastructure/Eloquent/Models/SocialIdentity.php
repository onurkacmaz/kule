<?php

namespace Features\Auth\Shared\Infrastructure\Eloquent\Models;

use App\Models\User;
use Carbon\Carbon;
use Database\Factories\SocialIdentityFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A Google or GitHub account linked to a user.
 *
 * @property string $id
 * @property string $user_id
 * @property string $provider
 * @property string $provider_user_id
 * @property string $email The provider's address when the identity was linked.
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class SocialIdentity extends Model
{
    /** @use HasFactory<SocialIdentityFactory> */
    use HasFactory, HasUuids;

    protected $fillable = [
        'provider',
        'provider_user_id',
        'email',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected static function newFactory(): SocialIdentityFactory
    {
        return SocialIdentityFactory::new();
    }
}
