<?php

namespace Features\Monitoring\Infrastructure\Eloquent\Models;

use Carbon\Carbon;
use Features\Monitoring\Infrastructure\Eloquent\Factories\MaintenanceWindowFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Infrastructure\Tenant\Traits\BelongsToOrganizationTrait;

/**
 * Planned work on some monitors: they are not checked and do not alert
 * between starts_at and ends_at, and status pages announce it.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $title
 * @property string|null $description
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 * @property string|null $created_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class MaintenanceWindow extends Model
{
    use BelongsToOrganizationTrait, HasFactory, HasUuids;

    protected static function newFactory(): MaintenanceWindowFactory
    {
        return MaintenanceWindowFactory::new();
    }

    protected $fillable = [
        'organization_id',
        'title',
        'description',
        'starts_at',
        'ends_at',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
        ];
    }

    public function monitors(): BelongsToMany
    {
        return $this->belongsToMany(Monitor::class, 'maintenance_window_monitor');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('starts_at', '<=', now())->where('ends_at', '>', now());
    }

    /**
     * `scheduled`, `in_progress` or `completed`.
     */
    public function status(): string
    {
        return match (true) {
            $this->ends_at->lte(now()) => 'completed',
            $this->starts_at->lte(now()) => 'in_progress',
            default => 'scheduled',
        };
    }
}
