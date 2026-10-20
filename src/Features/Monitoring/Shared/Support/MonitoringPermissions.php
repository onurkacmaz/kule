<?php

namespace Features\Monitoring\Shared\Support;

use App\Models\Organization;
use App\Models\Permission;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Infrastructure\Tenant\TenantContext;

/**
 * Permissions of the monitoring product.
 *
 * They are stored as system-wide permissions (NULL organization) so every
 * organization can attach them to its own custom roles through the
 * boilerplate's ACL API. Owners and admins implicitly hold all of them.
 */
final class MonitoringPermissions
{
    public const string MANAGE_MONITORS = 'monitors.manage';

    public const string MANAGE_INCIDENTS = 'incidents.manage';

    public const string MANAGE_STATUS_PAGES = 'status-pages.manage';

    /**
     * @return array<string, array{name: string, description: string}>
     */
    public static function definitions(): array
    {
        return [
            self::MANAGE_MONITORS => [
                'name' => 'Manage monitors',
                'description' => 'Create, update, pause and delete monitors.',
            ],
            self::MANAGE_INCIDENTS => [
                'name' => 'Manage incidents',
                'description' => 'Acknowledge incidents.',
            ],
            self::MANAGE_STATUS_PAGES => [
                'name' => 'Manage status pages',
                'description' => 'Create, update and delete public status pages.',
            ],
        ];
    }

    /**
     * Create the system permissions that are missing.
     */
    public static function ensureAll(): void
    {
        // System permissions have no organization; the tenant context would
        // otherwise stamp the current organization on the new records.
        $organization = TenantContext::getOrganization();
        TenantContext::setOrganization(null);

        try {
            foreach (self::definitions() as $slug => $definition) {
                Permission::query()
                    ->withoutOrganization()
                    ->firstOrCreate(
                        ['slug' => $slug, 'organization_id' => null],
                        $definition,
                    );
            }
        } finally {
            TenantContext::setOrganization($organization);
        }
    }

    /**
     * Whether the user holds the permission in the organization, either as an
     * owner/admin, through their membership role or through a role of this
     * organization assigned with the ACL API.
     */
    public static function allows(Organization $organization, User $user, string $permission): bool
    {
        if ($organization->isAdmin($user)) {
            return true;
        }

        $roleIds = DB::table('organization_user')
            ->where('organization_id', $organization->id)
            ->where('user_id', $user->id)
            ->whereNotNull('role_id')
            ->pluck('role_id');

        $assignedRoleIds = DB::table('user_roles')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('user_roles.user_id', $user->id)
            ->where('roles.organization_id', $organization->id)
            ->pluck('roles.id');

        $roleIds = $roleIds->merge($assignedRoleIds)->unique()->values();

        if ($roleIds->isEmpty()) {
            return false;
        }

        return DB::table('permission_roles')
            ->join('permissions', 'permissions.id', '=', 'permission_roles.permission_id')
            ->join('roles', 'roles.id', '=', 'permission_roles.role_id')
            ->whereIn('permission_roles.role_id', $roleIds)
            ->whereNull('roles.deleted_at')
            ->whereNull('permissions.deleted_at')
            ->where('permissions.slug', $permission)
            ->where(fn ($query) => $query->whereNull('permissions.organization_id')
                ->orWhere('permissions.organization_id', $organization->id))
            ->exists();
    }
}
