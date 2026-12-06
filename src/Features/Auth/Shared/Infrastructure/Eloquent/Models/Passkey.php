<?php

namespace Features\Auth\Shared\Infrastructure\Eloquent\Models;

use App\Models\User;
use Carbon\Carbon;
use Database\Factories\PasskeyFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A WebAuthn credential (passkey) registered by a user.
 *
 * @property string $id
 * @property string $user_id
 * @property string $credential_id base64url
 * @property string $public_key base64url COSE key
 * @property int $sign_count
 * @property list<string>|null $transports
 * @property string|null $aaguid
 * @property string $name
 * @property Carbon|null $last_used_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class Passkey extends Model
{
    /** @use HasFactory<PasskeyFactory> */
    use HasFactory, HasUuids;

    protected $fillable = [
        'name',
    ];

    protected $hidden = [
        'public_key',
    ];

    protected function casts(): array
    {
        return [
            'sign_count' => 'integer',
            'transports' => 'array',
            'last_used_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected static function newFactory(): PasskeyFactory
    {
        return PasskeyFactory::new();
    }
}
