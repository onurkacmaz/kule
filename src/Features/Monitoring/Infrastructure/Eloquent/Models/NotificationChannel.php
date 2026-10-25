<?php

namespace Features\Monitoring\Infrastructure\Eloquent\Models;

use Carbon\Carbon;
use Features\Monitoring\Infrastructure\Eloquent\Factories\NotificationChannelFactory;
use Features\Monitoring\Shared\Enums\AlertKind;
use Features\Monitoring\Shared\Enums\NotificationChannelType;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Infrastructure\Tenant\Traits\BelongsToOrganizationTrait;

/**
 * Where an organization's alerts are delivered: an e-mail list, a chat
 * webhook, an incident management tool or SMS.
 *
 * Monitors that pick no channel use the organization's default channels.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $name
 * @property NotificationChannelType $type
 * @property array<string, mixed> $config
 * @property list<string>|null $events
 * @property bool $is_default
 * @property bool $is_enabled
 * @property string|null $disabled_reason
 * @property string|null $created_by
 * @property Carbon|null $last_delivery_at
 * @property string|null $last_delivery_status
 * @property string|null $last_delivery_error
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class NotificationChannel extends Model
{
    use BelongsToOrganizationTrait, HasFactory, HasUuids;

    /**
     * Set when the plan no longer includes the channel's type.
     */
    public const string DISABLED_BY_PLAN = 'plan';

    protected static function newFactory(): NotificationChannelFactory
    {
        return NotificationChannelFactory::new();
    }

    protected $fillable = [
        'organization_id',
        'name',
        'type',
        'config',
        'events',
        'is_default',
        'is_enabled',
        'created_by',
    ];

    protected $attributes = [
        'is_default' => true,
        'is_enabled' => true,
    ];

    protected $hidden = [
        'config',
    ];

    protected function casts(): array
    {
        return [
            'type' => NotificationChannelType::class,
            'config' => 'encrypted:array',
            'events' => 'array',
            'is_default' => 'boolean',
            'is_enabled' => 'boolean',
            'last_delivery_at' => 'datetime',
        ];
    }

    public function monitors(): BelongsToMany
    {
        return $this->belongsToMany(Monitor::class, 'monitor_notification_channel');
    }

    /**
     * Whether the channel wants alerts of this kind. Tests always go through.
     */
    public function accepts(AlertKind $kind): bool
    {
        return $kind === AlertKind::TEST || $this->events === null || in_array($kind->value, $this->events, true);
    }
}
