<?php

namespace Features\Mcp\Operations;

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\IncidentUpdate;
use Features\Monitoring\Infrastructure\Eloquent\Models\MaintenanceWindow;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;

final class IncidentStatusOperations
{
    // Probe errors and monitor URLs can contain credentials or query parameters.
    private const array INCIDENT_FIELDS = [
        'id', 'monitor_id', 'monitor.id', 'monitor.name', 'title', 'status',
        'started_at', 'resolved_at', 'duration_seconds', 'acknowledged_at',
        'acknowledgement_note', 'escalation_step', 'suppressed_reason',
        'suppressed_by_monitor_id', 'last_escalated_at', 'postmortem',
        'postmortem_published_at', 'updates.*.id', 'updates.*.status',
        'updates.*.message', 'updates.*.created_at', 'updates.*.updated_at',
        'created_at', 'updated_at',
    ];

    private const array INCIDENT_UPDATE_FIELDS = [
        'id', 'incident_id', 'status', 'message', 'created_at', 'updated_at',
    ];

    private const array MAINTENANCE_FIELDS = [
        'id', 'title', 'description', 'starts_at', 'ends_at', 'status',
        'monitors.*.id', 'monitors.*.name', 'created_at', 'updated_at',
    ];

    private const array STATUS_PAGE_FIELDS = [
        'id', 'title', 'slug', 'description', 'is_public', 'is_private', 'language',
        'subscribers_count', 'public_url', 'branding.accent_color',
        'custom_domain.domain', 'custom_domain.status', 'custom_domain.checked_at',
        'custom_domain.verified_at', 'monitors.*.id', 'monitors.*.name',
        'monitors.*.sort_order', 'monitors.*.group', 'created_at', 'updated_at',
    ];

    private const array PAGINATION = [
        'meta.current_page', 'meta.last_page', 'meta.per_page', 'meta.total',
    ];

    private const array STATUS_PAGE_CHANGES = [
        'description' => 'string',
        'is_public' => 'boolean',
        'language' => 'string',
        'monitor_ids' => 'array',
        'groups' => 'array',
        'branding' => 'object',
    ];

    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        return [
            'list_incidents' => [
                'description' => 'List incidents for the connected organization. Filter by open or resolved status or by monitor, and optionally include deleted monitors.',
                'scope' => 'incidents.read',
                'route' => 'api.v1.incidents.index',
                'input' => [
                    'status' => 'string',
                    'monitor_id' => 'uuid',
                    'include_deleted' => 'boolean',
                    'page' => 'integer',
                    'per_page' => 'integer',
                ],
                'output' => [...self::paths('data.*', self::INCIDENT_FIELDS), ...self::PAGINATION],
            ],
            'get_incident' => [
                'description' => 'Get one incident and its timeline updates.',
                'scope' => 'incidents.read',
                'route' => 'api.v1.incidents.show',
                'input' => ['incident_id' => 'uuid!'],
                'params' => ['incident' => 'incident_id'],
                'output' => self::paths('data', self::INCIDENT_FIELDS),
            ],
            'acknowledge_incident' => [
                'description' => 'Acknowledge an incident for this organization and optionally record an internal note.',
                'scope' => 'incidents.write',
                'route' => 'api.v1.incidents.acknowledge',
                'input' => ['incident_id' => 'uuid!', 'note' => 'string'],
                'params' => ['incident' => 'incident_id'],
                'output' => self::paths('data', self::INCIDENT_FIELDS),
                'permission' => 'incidents.manage',
            ],
            'rename_incident' => [
                'description' => 'Request a new incident title. The title can appear on the public status page.',
                'scope' => 'incidents.write',
                'route' => 'api.v1.incidents.update',
                'input' => ['incident_id' => 'uuid!', 'title' => 'string!'],
                'params' => ['incident' => 'incident_id'],
                'output' => self::paths('data', self::INCIDENT_FIELDS),
                'permission' => 'incidents.manage',
                'targets' => ['incident_id' => Incident::class],
                'approval' => true,
            ],
            'reset_incident_title' => [
                'description' => 'Restore the monitor name as the incident title. The title can appear on the public status page.',
                'scope' => 'incidents.write',
                'route' => 'api.v1.incidents.update',
                'input' => ['incident_id' => 'uuid!'],
                'params' => ['incident' => 'incident_id'],
                'defaults' => ['title' => null],
                'output' => self::paths('data', self::INCIDENT_FIELDS),
                'permission' => 'incidents.manage',
                'targets' => ['incident_id' => Incident::class],
                'approval' => true,
            ],
            'post_incident_update' => [
                'description' => 'Request a timeline update with a message and one of investigating, identified, monitoring, or resolved. Status pages can display it.',
                'scope' => 'incidents.write',
                'route' => 'api.v1.incidents.updates.store',
                'input' => ['incident_id' => 'uuid!', 'status' => 'string!', 'message' => 'string!'],
                'params' => ['incident' => 'incident_id'],
                'output' => self::paths('data', self::INCIDENT_UPDATE_FIELDS),
                'permission' => 'incidents.manage',
                'targets' => ['incident_id' => Incident::class],
                'approval' => true,
            ],
            'edit_incident_update' => [
                'description' => 'Request a change to a timeline update. Status pages can display the edited content.',
                'scope' => 'incidents.write',
                'route' => 'api.v1.incidents.updates.update',
                'input' => [
                    'incident_id' => 'uuid!', 'incident_update_id' => 'uuid!', 'status' => 'string', 'message' => 'string',
                ],
                'params' => ['incident' => 'incident_id', 'incidentUpdate' => 'incident_update_id'],
                'output' => self::paths('data', self::INCIDENT_UPDATE_FIELDS),
                'permission' => 'incidents.manage',
                'targets' => ['incident_id' => Incident::class, 'incident_update_id' => IncidentUpdate::class],
                'approval' => true,
            ],
            'delete_incident_update' => [
                'description' => 'Request deletion of an update from the incident timeline.',
                'scope' => 'incidents.write',
                'route' => 'api.v1.incidents.updates.destroy',
                'input' => ['incident_id' => 'uuid!', 'incident_update_id' => 'uuid!'],
                'params' => ['incident' => 'incident_id', 'incidentUpdate' => 'incident_update_id'],
                'output' => [],
                'permission' => 'incidents.manage',
                'targets' => ['incident_id' => Incident::class, 'incident_update_id' => IncidentUpdate::class],
                'approval' => true,
            ],
            'draft_postmortem' => [
                'description' => 'Generate an unsaved Kule postmortem draft and summary when enabled for the organization.',
                'scope' => 'incidents.write',
                'route' => 'api.v1.incidents.postmortem.draft',
                'input' => ['incident_id' => 'uuid!'],
                'params' => ['incident' => 'incident_id'],
                'output' => ['data.summary', 'data.postmortem'],
                'permission' => 'incidents.manage',
            ],
            'publish_postmortem' => [
                'description' => 'Request publication of a postmortem on the public status pages associated with a resolved incident.',
                'scope' => 'incidents.write',
                'route' => 'api.v1.incidents.postmortem',
                'input' => ['incident_id' => 'uuid!', 'postmortem' => 'string!'],
                'params' => ['incident' => 'incident_id'],
                'defaults' => ['published' => true],
                'output' => self::paths('data', self::INCIDENT_FIELDS),
                'permission' => 'incidents.manage',
                'targets' => ['incident_id' => Incident::class],
                'approval' => true,
            ],
            'save_unpublished_postmortem' => [
                'description' => 'Request a saved private postmortem. If it was published, saving it as private removes it from the public page.',
                'scope' => 'incidents.write',
                'route' => 'api.v1.incidents.postmortem',
                'input' => ['incident_id' => 'uuid!', 'postmortem' => 'string!'],
                'params' => ['incident' => 'incident_id'],
                'defaults' => ['published' => false],
                'output' => self::paths('data', self::INCIDENT_FIELDS),
                'permission' => 'incidents.manage',
                'targets' => ['incident_id' => Incident::class],
                'approval' => true,
            ],
            'delete_postmortem' => [
                'description' => 'Request removal of an incident postmortem, including a public copy if one was published.',
                'scope' => 'incidents.write',
                'route' => 'api.v1.incidents.postmortem',
                'input' => ['incident_id' => 'uuid!'],
                'params' => ['incident' => 'incident_id'],
                'defaults' => ['postmortem' => null, 'published' => false],
                'output' => self::paths('data', self::INCIDENT_FIELDS),
                'permission' => 'incidents.manage',
                'targets' => ['incident_id' => Incident::class],
                'approval' => true,
            ],
            'list_maintenance_windows' => [
                'description' => 'List scheduled, in-progress, or completed maintenance windows for this organization.',
                'scope' => 'maintenance.read',
                'route' => 'api.v1.maintenance-windows.index',
                'input' => ['status' => 'string'],
                'output' => self::paths('data.*', self::MAINTENANCE_FIELDS),
            ],
            'get_maintenance_window' => [
                'description' => 'Get a maintenance window and its associated monitors.',
                'scope' => 'maintenance.read',
                'route' => 'api.v1.maintenance-windows.show',
                'input' => ['maintenance_window_id' => 'uuid!'],
                'params' => ['maintenanceWindow' => 'maintenance_window_id'],
                'output' => self::paths('data', self::MAINTENANCE_FIELDS),
            ],
            'create_maintenance_window' => [
                'description' => 'Request a maintenance window with ISO 8601 start and end timestamps and monitor IDs. Status pages can display it.',
                'scope' => 'maintenance.write',
                'route' => 'api.v1.maintenance-windows.store',
                'input' => [
                    'title' => 'string!', 'description' => 'string', 'starts_at' => 'string!',
                    'ends_at' => 'string!', 'monitor_ids' => 'array!',
                ],
                'output' => self::paths('data', self::MAINTENANCE_FIELDS),
                'permission' => 'monitors.manage',
                'approval' => true,
            ],
            'update_maintenance_window' => [
                'description' => 'Request a change to a maintenance window. To end it early, set ends_at to the desired end timestamp.',
                'scope' => 'maintenance.write',
                'route' => 'api.v1.maintenance-windows.update',
                'input' => [
                    'maintenance_window_id' => 'uuid!', 'title' => 'string', 'description' => 'string',
                    'starts_at' => 'string', 'ends_at' => 'string', 'monitor_ids' => 'array',
                ],
                'params' => ['maintenanceWindow' => 'maintenance_window_id'],
                'output' => self::paths('data', self::MAINTENANCE_FIELDS),
                'permission' => 'monitors.manage',
                'targets' => ['maintenance_window_id' => MaintenanceWindow::class],
                'approval' => true,
            ],
            'delete_maintenance_window' => [
                'description' => 'Request deletion of a maintenance window.',
                'scope' => 'maintenance.write',
                'route' => 'api.v1.maintenance-windows.destroy',
                'input' => ['maintenance_window_id' => 'uuid!'],
                'params' => ['maintenanceWindow' => 'maintenance_window_id'],
                'output' => [],
                'permission' => 'monitors.manage',
                'targets' => ['maintenance_window_id' => MaintenanceWindow::class],
                'approval' => true,
            ],
            'list_status_pages' => [
                'description' => 'List the connected organization’s status pages, including their visibility and published links.',
                'scope' => 'status_pages.read',
                'route' => 'api.v1.status-pages.index',
                'input' => ['page' => 'integer', 'per_page' => 'integer'],
                'output' => [...self::paths('data.*', self::STATUS_PAGE_FIELDS), ...self::PAGINATION],
            ],
            'get_status_page' => [
                'description' => 'Get this organization’s status page, components, visibility, and domain status.',
                'scope' => 'status_pages.read',
                'route' => 'api.v1.status-pages.show',
                'input' => ['status_page_id' => 'uuid!'],
                'params' => ['statusPage' => 'status_page_id'],
                'output' => self::paths('data', self::STATUS_PAGE_FIELDS),
            ],
            'create_status_page' => [
                'description' => 'Request a status page with a title and slug. Use monitor_ids or groups of objects with name and monitor_ids. Branding accepts logo_url and accent_color.',
                'scope' => 'status_pages.write',
                'route' => 'api.v1.status-pages.store',
                'input' => ['title' => 'string!', 'slug' => 'string!', ...self::STATUS_PAGE_CHANGES],
                'output' => self::paths('data', self::STATUS_PAGE_FIELDS),
                'permission' => 'status-pages.manage',
                'approval' => true,
            ],
            'update_status_page' => [
                'description' => 'Request changes to a status page, including is_public. Use monitor_ids or groups of objects with name and monitor_ids. Branding accepts logo_url and accent_color.',
                'scope' => 'status_pages.write',
                'route' => 'api.v1.status-pages.update',
                'input' => ['status_page_id' => 'uuid!', 'title' => 'string', 'slug' => 'string', ...self::STATUS_PAGE_CHANGES],
                'params' => ['statusPage' => 'status_page_id'],
                'output' => self::paths('data', self::STATUS_PAGE_FIELDS),
                'permission' => 'status-pages.manage',
                'targets' => ['status_page_id' => StatusPage::class],
                'approval' => true,
            ],
            'delete_status_page' => [
                'description' => 'Request deletion of an organization status page.',
                'scope' => 'status_pages.write',
                'route' => 'api.v1.status-pages.destroy',
                'input' => ['status_page_id' => 'uuid!'],
                'params' => ['statusPage' => 'status_page_id'],
                'output' => [],
                'permission' => 'status-pages.manage',
                'targets' => ['status_page_id' => StatusPage::class],
                'approval' => true,
            ],
            'set_status_page_domain' => [
                'description' => 'Request adding or changing a status page custom domain. Set the necessary DNS records through Kule and your DNS provider.',
                'scope' => 'status_pages.write',
                'route' => 'api.v1.status-pages.domain.update',
                'input' => ['status_page_id' => 'uuid!', 'domain' => 'string!'],
                'params' => ['statusPage' => 'status_page_id'],
                'output' => self::paths('data', self::STATUS_PAGE_FIELDS),
                'permission' => 'status-pages.manage',
                'targets' => ['status_page_id' => StatusPage::class],
                'approval' => true,
            ],
            'verify_status_page_domain' => [
                'description' => 'Request verification of the DNS records for an existing status page custom domain.',
                'scope' => 'status_pages.write',
                'route' => 'api.v1.status-pages.domain.verify',
                'input' => ['status_page_id' => 'uuid!'],
                'params' => ['statusPage' => 'status_page_id'],
                'output' => self::paths('data', self::STATUS_PAGE_FIELDS),
                'permission' => 'status-pages.manage',
                'targets' => ['status_page_id' => StatusPage::class],
                'approval' => true,
            ],
            'remove_status_page_domain' => [
                'description' => 'Request removal of a status page custom domain.',
                'scope' => 'status_pages.write',
                'route' => 'api.v1.status-pages.domain.destroy',
                'input' => ['status_page_id' => 'uuid!'],
                'params' => ['statusPage' => 'status_page_id'],
                'output' => self::paths('data', self::STATUS_PAGE_FIELDS),
                'permission' => 'status-pages.manage',
                'targets' => ['status_page_id' => StatusPage::class],
                'approval' => true,
            ],
            'list_status_page_subscribers' => [
                'description' => 'List subscription IDs, delivery channels, and confirmation dates for a status page. Recipient contact details stay in Kule.',
                'scope' => 'status_pages.read',
                'route' => 'api.v1.status-pages.subscribers.index',
                'input' => ['status_page_id' => 'uuid!', 'page' => 'integer', 'per_page' => 'integer'],
                'params' => ['statusPage' => 'status_page_id'],
                'output' => [
                    ...self::paths('data.*', ['id', 'channel', 'confirmed_at', 'created_at']),
                    ...self::PAGINATION,
                ],
            ],
            'delete_status_page_subscriber' => [
                'description' => 'Request removal of an email or webhook subscriber from a status page by its subscription ID.',
                'scope' => 'status_pages.write',
                'route' => 'api.v1.status-pages.subscribers.destroy',
                'input' => ['status_page_id' => 'uuid!', 'subscriber_id' => 'uuid!'],
                'params' => ['statusPage' => 'status_page_id', 'subscriber' => 'subscriber_id'],
                'output' => [],
                'permission' => 'status-pages.manage',
                'targets' => ['status_page_id' => StatusPage::class],
                'approval' => true,
            ],
            // Public routes accept a slug without tenant context. Keep these
            // browser operations behind the tenant-aware dashboard link.
            'open_status_page_preview' => [
                'description' => 'Open Kule to preview a status page, check public incident history, or copy badge, feed, and widget links.',
                'scope' => 'status_pages.read',
                'handoff' => '/status-pages',
                'input' => [],
                'output' => [],
            ],
            'manage_status_page_access' => [
                'description' => 'Open Kule to set or remove a status page password without sharing it with the assistant.',
                'scope' => 'status_pages.write',
                'handoff' => '/status-pages',
                'input' => [],
                'output' => [],
                'permission' => 'status-pages.manage',
            ],
        ];
    }

    /**
     * @param  list<string>  $fields
     * @return list<string>
     */
    private static function paths(string $prefix, array $fields): array
    {
        return array_map(static fn (string $field): string => $prefix.'.'.$field, $fields);
    }
}
