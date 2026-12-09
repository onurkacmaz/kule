<?php

namespace Features\Monitoring\Infrastructure\Eloquent\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Infrastructure\Tenant\Traits\BelongsToOrganizationTrait;

/**
 * One monitor's checks of one day and region, summed by DailyRollup.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $monitor_id
 * @property string $date
 * @property string $region
 * @property int $checks
 * @property int $up_checks
 * @property int $down_checks
 * @property int $failed_4xx
 * @property int $failed_5xx
 * @property int $failed_no_response
 * @property int $failed_other
 * @property int $response_time_sum_ms
 * @property int $response_time_count
 * @property list<int> $histogram
 */
class MonitorDailyStat extends Model
{
    use BelongsToOrganizationTrait, HasUuids;

    public $timestamps = false;

    protected $fillable = [
        'organization_id',
        'monitor_id',
        'date',
        'region',
        'checks',
        'up_checks',
        'down_checks',
        'failed_4xx',
        'failed_5xx',
        'failed_no_response',
        'failed_other',
        'response_time_sum_ms',
        'response_time_count',
        'histogram',
    ];

    protected function casts(): array
    {
        return [
            'checks' => 'integer',
            'up_checks' => 'integer',
            'down_checks' => 'integer',
            'failed_4xx' => 'integer',
            'failed_5xx' => 'integer',
            'failed_no_response' => 'integer',
            'failed_other' => 'integer',
            'response_time_sum_ms' => 'integer',
            'response_time_count' => 'integer',
            'histogram' => 'array',
        ];
    }
}
