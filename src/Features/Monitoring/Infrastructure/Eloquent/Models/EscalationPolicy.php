<?php

namespace Features\Monitoring\Infrastructure\Eloquent\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Infrastructure\Tenant\Traits\BelongsToOrganizationTrait;

/**
 * Who to notify while an incident stays unacknowledged: each step, after its
 * delay from the start of the incident, alerts channels, team members and
 * whoever is on call.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $name
 * @property list<array{delay_minutes: int, channel_ids?: list<string>, user_ids?: list<string>, schedule_ids?: list<string>}> $steps
 * @property string|null $created_by
 */
class EscalationPolicy extends Model
{
    use BelongsToOrganizationTrait, HasUuids;

    protected $fillable = ['organization_id', 'name', 'steps', 'created_by'];

    protected function casts(): array
    {
        return ['steps' => 'array'];
    }

    public function monitors(): HasMany
    {
        return $this->hasMany(Monitor::class);
    }
}
