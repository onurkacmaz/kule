<?php

namespace Features\Monitoring\Infrastructure\Eloquent\Models;

use App\Models\User;
use Carbon\Carbon;
use Features\Monitoring\Infrastructure\Eloquent\Factories\IncidentUpdateFactory;
use Features\Monitoring\Shared\Enums\IncidentUpdateStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Infrastructure\Tenant\Traits\BelongsToOrganizationTrait;

/**
 * A message posted on an incident, shown on the status pages of its monitor.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $incident_id
 * @property IncidentUpdateStatus $status
 * @property string $message
 * @property string|null $created_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property Incident $incident
 */
class IncidentUpdate extends Model
{
    use BelongsToOrganizationTrait, HasFactory, HasUuids;

    protected static function newFactory(): IncidentUpdateFactory
    {
        return IncidentUpdateFactory::new();
    }

    protected $fillable = [
        'organization_id',
        'incident_id',
        'status',
        'message',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'status' => IncidentUpdateStatus::class,
        ];
    }

    public function incident(): BelongsTo
    {
        return $this->belongsTo(Incident::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
