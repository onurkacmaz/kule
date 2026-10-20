<?php

namespace Features\StatusPage\Infrastructure\Eloquent\Models;

use Carbon\Carbon;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\StatusPage\Infrastructure\Eloquent\Factories\StatusPageFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Infrastructure\Tenant\Traits\BelongsToOrganizationTrait;

/**
 * @property string $id
 * @property string $organization_id
 * @property string $title
 * @property string $slug
 * @property string|null $description
 * @property bool $is_public
 * @property string|null $logo_url
 * @property string|null $accent_color
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property Carbon|null $deleted_at
 */
class StatusPage extends Model
{
    use BelongsToOrganizationTrait, HasFactory, HasUuids, SoftDeletes;

    protected static function newFactory(): StatusPageFactory
    {
        return StatusPageFactory::new();
    }

    protected $fillable = [
        'organization_id',
        'title',
        'slug',
        'description',
        'is_public',
        'logo_url',
        'accent_color',
    ];

    protected $attributes = [
        'is_public' => true,
    ];

    protected function casts(): array
    {
        return [
            'is_public' => 'boolean',
        ];
    }

    public function monitors(): BelongsToMany
    {
        return $this->belongsToMany(Monitor::class, 'status_page_monitor')
            ->withPivot('sort_order')
            ->orderByPivot('sort_order');
    }

    public function publicUrl(): string
    {
        return rtrim((string) (config('app.frontend_url') ?: config('app.url')), '/').'/status/'.$this->slug;
    }
}
