<?php

namespace Features\StatusPage\Infrastructure\Eloquent\Models;

use Carbon\Carbon;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\StatusPage\Infrastructure\Eloquent\Factories\StatusPageFactory;
use Features\StatusPage\Shared\Enums\CustomDomainStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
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
 * @property string|null $password hashed
 * @property string|null $custom_domain
 * @property CustomDomainStatus|null $custom_domain_status
 * @property string|null $custom_domain_token
 * @property string|null $custom_domain_provider_id
 * @property list<array{type: string, name: string, value: string}>|null $custom_domain_records
 * @property string|null $custom_domain_error
 * @property Carbon|null $custom_domain_requested_at
 * @property Carbon|null $custom_domain_checked_at
 * @property Carbon|null $custom_domain_verified_at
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
        'language',
    ];

    protected $hidden = [
        'password',
    ];

    protected $attributes = [
        'is_public' => true,
    ];

    protected function casts(): array
    {
        return [
            'is_public' => 'boolean',
            'custom_domain_status' => CustomDomainStatus::class,
            'custom_domain_records' => 'array',
            'custom_domain_requested_at' => 'datetime',
            'custom_domain_checked_at' => 'datetime',
            'custom_domain_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    public function monitors(): BelongsToMany
    {
        return $this->belongsToMany(Monitor::class, 'status_page_monitor')
            ->withPivot('sort_order', 'group_name')
            ->orderByPivot('sort_order');
    }

    public function subscribers(): HasMany
    {
        return $this->hasMany(StatusPageSubscriber::class);
    }

    public function isPrivate(): bool
    {
        return $this->password !== null;
    }

    /**
     * What visitors who entered the password present to see the page. It
     * changes, and earlier ones stop working, when the password changes.
     */
    public function accessToken(): ?string
    {
        return $this->password === null ? null : hash_hmac('sha256', $this->id.'|'.$this->password, (string) config('app.key'));
    }

    public function allowsAccess(?string $token): bool
    {
        return ! $this->isPrivate() || ($token !== null && hash_equals((string) $this->accessToken(), $token));
    }

    public function hasActiveCustomDomain(): bool
    {
        return $this->custom_domain !== null && $this->custom_domain_status === CustomDomainStatus::ACTIVE;
    }

    /**
     * The custom domain once it serves the page, the page's address on the
     * frontend otherwise.
     */
    public function publicUrl(): string
    {
        if ($this->hasActiveCustomDomain()) {
            return 'https://'.$this->custom_domain;
        }

        return rtrim((string) (config('app.frontend_url') ?: config('app.url')), '/').'/status/'.$this->slug;
    }
}
