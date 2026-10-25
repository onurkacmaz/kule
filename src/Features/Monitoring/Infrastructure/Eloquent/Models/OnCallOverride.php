<?php

namespace Features\Monitoring\Infrastructure\Eloquent\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Infrastructure\Tenant\Traits\BelongsToOrganizationTrait;

/**
 * A team member covering an on-call schedule from starts_at to ends_at, in
 * place of whoever the rotation puts on call.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $on_call_schedule_id
 * @property string $user_id
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 * @property string|null $note
 * @property string|null $created_by
 */
class OnCallOverride extends Model
{
    use BelongsToOrganizationTrait, HasUuids;

    protected $fillable = ['organization_id', 'on_call_schedule_id', 'user_id', 'starts_at', 'ends_at', 'note', 'created_by'];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
        ];
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(OnCallSchedule::class, 'on_call_schedule_id');
    }
}
