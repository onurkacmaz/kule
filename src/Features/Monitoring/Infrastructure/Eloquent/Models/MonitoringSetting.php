<?php

namespace Features\Monitoring\Infrastructure\Eloquent\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string $organization_id
 * @property bool $weekly_report
 */
class MonitoringSetting extends Model
{
    protected $primaryKey = 'organization_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['organization_id', 'weekly_report'];

    protected $attributes = ['weekly_report' => false];

    protected function casts(): array
    {
        return ['weekly_report' => 'boolean'];
    }

    public static function for(string $organizationId): self
    {
        return self::query()->firstOrNew(['organization_id' => $organizationId]);
    }
}
