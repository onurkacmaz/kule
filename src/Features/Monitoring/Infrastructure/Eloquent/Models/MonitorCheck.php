<?php

namespace Features\Monitoring\Infrastructure\Eloquent\Models;

use Carbon\Carbon;
use Features\Monitoring\Infrastructure\Eloquent\Factories\MonitorCheckFactory;
use Features\Monitoring\Shared\Enums\CheckStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Infrastructure\Tenant\Traits\BelongsToOrganizationTrait;

/**
 * @property string $id
 * @property string $organization_id
 * @property string $monitor_id
 * @property CheckStatus $status
 * @property int|null $status_code
 * @property int|null $response_time_ms
 * @property list<array{name: string, status_code: int|null, response_time_ms: int, ok: bool}>|null $steps
 * @property string|null $error
 * @property string|null $screenshot_path
 * @property Carbon $checked_at
 */
class MonitorCheck extends Model
{
    use BelongsToOrganizationTrait, HasFactory, HasUuids;

    public $timestamps = false;

    protected static function newFactory(): MonitorCheckFactory
    {
        return MonitorCheckFactory::new();
    }

    protected $fillable = [
        'organization_id',
        'monitor_id',
        'status',
        'status_code',
        'response_time_ms',
        'error',
        'response_headers',
        'response_body',
        'steps',
        'screenshot_path',
        'region',
        'checked_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => CheckStatus::class,
            'status_code' => 'integer',
            'response_time_ms' => 'integer',
            'response_headers' => 'array',
            'steps' => 'array',
            'checked_at' => 'datetime',
        ];
    }

    public function monitor(): BelongsTo
    {
        return $this->belongsTo(Monitor::class)->withTrashed();
    }
}
