<?php

namespace Features\StatusPage\Shared\Support;

use App\Models\Organization;
use Features\Monitoring\Shared\Support\MonitoringLimits;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Finds the public status page a visitor asks for, and keeps password
 * protected pages closed to visitors without their access token.
 */
final class PublicStatusPageAccess
{
    /**
     * Header carrying the token returned by the unlock endpoint.
     */
    public const string TOKEN_HEADER = 'X-Status-Page-Token';

    public static function bySlug(string $slug): StatusPage
    {
        /** @var StatusPage */
        return StatusPage::query()
            ->withoutOrganization()
            ->where('slug', $slug)
            ->where('is_public', true)
            ->whereHas('organization', fn ($query) => $query->where('is_active', true))
            ->firstOrFail();
    }

    public static function organizationHas(StatusPage $page, string $feature): bool
    {
        $organization = Organization::query()->find($page->organization_id);

        return $organization !== null && (new MonitoringLimits($organization))->hasFeature($feature);
    }

    /**
     * @throws HttpResponseException 401 when the page needs a password
     */
    public static function ensureAllowed(StatusPage $page, ?string $token): void
    {
        if ($page->allowsAccess($token)) {
            return;
        }

        throw new HttpResponseException(response()->json([
            'status' => 'error',
            'message' => __('This status page is protected by a password.'),
            'password_required' => true,
            'slug' => $page->slug,
            'title' => $page->title,
        ], 401));
    }

    /**
     * @throws ModelNotFoundException
     */
    public static function notFound(): never
    {
        throw (new ModelNotFoundException)->setModel(StatusPage::class);
    }
}
