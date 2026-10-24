<?php

namespace Features\Monitoring\Shared\Support;

use App\Models\Permission;
use Infrastructure\Tenant\TenantContext;

/**
 * Permissions of the monitoring product.
 *
 * They are stored as system-wide permissions (NULL organization) so every
 * organization can attach them to its own custom roles through the
 * boilerplate's ACL API. Routes require them with the boilerplate's
 * `tenant.permission:<slug>` middleware; owners and admins hold all of them.
 */
final class MonitoringPermissions
{
    public const string MANAGE_MONITORS = 'monitors.manage';

    public const string MANAGE_INCIDENTS = 'incidents.manage';

    public const string MANAGE_STATUS_PAGES = 'status-pages.manage';

    public const string MANAGE_ALERTING = 'alerting.manage';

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
                'description' => 'Acknowledge, rename and post updates on incidents.',
            ],
            self::MANAGE_STATUS_PAGES => [
                'name' => 'Manage status pages',
                'description' => 'Create, update and delete public status pages.',
            ],
            self::MANAGE_ALERTING => [
                'name' => 'Manage alerting',
                'description' => 'Create, update and delete notification channels.',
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
        TenantContext::runWithoutTenant(function (): void {
            foreach (self::definitions() as $slug => $definition) {
                Permission::query()
                    ->withoutOrganization()
                    ->firstOrCreate(
                        ['slug' => $slug, 'organization_id' => null],
                        $definition,
                    );
            }
        });
    }
}
