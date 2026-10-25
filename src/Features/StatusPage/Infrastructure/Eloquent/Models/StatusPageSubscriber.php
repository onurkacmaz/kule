<?php

namespace Features\StatusPage\Infrastructure\Eloquent\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A visitor who asked to be e-mailed about the incidents and maintenance of a
 * status page. Nothing is sent before the address is confirmed.
 *
 * @property string $id
 * @property string $status_page_id
 * @property string $email
 * @property string $token
 * @property Carbon|null $confirmed_at
 * @property Carbon $created_at
 */
class StatusPageSubscriber extends Model
{
    use HasUuids;

    protected $fillable = ['status_page_id', 'email', 'token', 'confirmed_at'];

    protected $hidden = ['token'];

    protected function casts(): array
    {
        return ['confirmed_at' => 'datetime'];
    }

    public function statusPage(): BelongsTo
    {
        return $this->belongsTo(StatusPage::class)->withoutGlobalScopes();
    }
}
