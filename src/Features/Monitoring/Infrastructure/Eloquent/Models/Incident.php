<?php

namespace Features\Monitoring\Infrastructure\Eloquent\Models;

use App\Models\User;
use Carbon\Carbon;
use Features\Monitoring\Infrastructure\Eloquent\Factories\IncidentFactory;
use Features\Monitoring\Shared\Enums\IncidentStatus;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Infrastructure\Tenant\Traits\BelongsToOrganizationTrait;

/**
 * @property string $id
 * @property string $organization_id
 * @property string $monitor_id
 * @property string|null $title
 * @property IncidentStatus $status
 * @property string|null $cause
 * @property Carbon $started_at
 * @property Carbon|null $resolved_at
 * @property string|null $acknowledged_by
 * @property Carbon|null $acknowledged_at
 * @property string|null $acknowledgement_note
 * @property Monitor $monitor
 * @property Collection<int, IncidentUpdate> $updates
 */
class Incident extends Model
{
    use BelongsToOrganizationTrait, HasFactory, HasUuids;

    protected static function newFactory(): IncidentFactory
    {
        return IncidentFactory::new();
    }

    protected $fillable = [
        'organization_id',
        'monitor_id',
        'title',
        'status',
        'cause',
        'started_at',
        'resolved_at',
        'acknowledged_by',
        'acknowledged_at',
        'acknowledgement_note',
        'postmortem',
        'suppressed_reason',
        'suppressed_by_monitor_id',
    ];

    protected function casts(): array
    {
        return [
            'status' => IncidentStatus::class,
            'started_at' => 'datetime',
            'resolved_at' => 'datetime',
            'acknowledged_at' => 'datetime',
            'escalation_step' => 'integer',
            'last_escalated_at' => 'datetime',
            'postmortem_published_at' => 'datetime',
        ];
    }

    public function monitor(): BelongsTo
    {
        return $this->belongsTo(Monitor::class)->withTrashed();
    }

    public function acknowledger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }

    /**
     * The updates posted on the incident, newest first.
     */
    public function updates(): HasMany
    {
        return $this->hasMany(IncidentUpdate::class)->latest()->latest('id');
    }

    public function isOpen(): bool
    {
        return $this->status === IncidentStatus::OPEN;
    }

    /**
     * Whether nobody was alerted about the incident: its monitor depends on
     * one that was down already, or it kept going down and up (flapping).
     */
    public function isSuppressed(): bool
    {
        return $this->suppressed_reason !== null;
    }

    /**
     * Length of the incident in seconds (up to now while it is still open).
     */
    public function durationInSeconds(): int
    {
        return (int) $this->started_at->diffInSeconds($this->resolved_at ?? now(), true);
    }
}
