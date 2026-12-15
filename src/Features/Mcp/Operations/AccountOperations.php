<?php

namespace Features\Mcp\Operations;

use App\Models\Invitation;
use Features\Audit\Infrastructure\Eloquent\Models\AuditLog;
use Features\Webhooks\Infrastructure\Eloquent\Models\Webhook;

final class AccountOperations
{
    private const array ORGANIZATION = ['id', 'name', 'slug', 'description', 'owner_id', 'is_active', 'users_count'];

    private const array ORGANIZATION_SETTINGS = [
        'timezone', 'locale', 'date_format', 'time_format', 'currency',
        'notification_preferences.email', 'notification_preferences.push', 'notification_preferences.sms',
        'feature_flags.advanced_analytics', 'feature_flags.api_access', 'feature_flags.custom_branding',
    ];

    private const array PERMISSION = ['id', 'name', 'slug', 'description', 'organization_id'];

    private const array MEMBER = ['id', 'name', 'email', 'role_id', 'joined_at'];

    private const array INVITATION = [
        'id', 'email', 'invited_by', 'role_id', 'status', 'expires_at', 'accepted_at', 'is_pending', 'is_expired',
    ];

    private const array PROFILE = ['id', 'name', 'email', 'email_verified_at', 'locale', 'created_at', 'updated_at'];

    private const array WEBHOOK = [
        'id', 'name', 'is_active', 'events.*', 'timeout', 'retry_limit', 'last_triggered_at', 'created_at', 'updated_at',
    ];

    private const array AUDIT = [
        'id', 'event', 'user.id', 'user.name', 'auditable.type', 'auditable.id', 'created_at',
    ];

    private const array LIMITS = [
        'users', 'storage', 'api_calls', 'projects', 'requests_per_minute', 'monitors', 'browser_monitors',
        'status_pages', 'min_interval_seconds', 'check_retention_days', 'notification_channels',
    ];

    private const array PAGE = ['page' => 'integer', 'per_page' => 'integer'];

    private const array PAGE_OUTPUT = ['meta.current_page', 'meta.last_page', 'meta.per_page', 'meta.total'];

    public static function all(): array
    {
        return [
            ...self::organization(),
            ...self::members(),
            ...self::roles(),
            ...self::billing(),
            ...self::webhooks(),
            ...self::audit(),
            ...self::account(),
        ];
    }

    private static function organization(): array
    {
        $bound = ['organization' => '@organization'];

        return [
            'get_current_organization' => self::route(
                'Read the organization attached to this connection.',
                'organization.read', 'organizations.show', [], self::paths('data', self::ORGANIZATION), $bound,
            ),
            'get_organization_settings' => self::route(
                'Read the connected organization’s locale, time zone and preferences.',
                'organization.read', 'organizations.settings.show', [], self::paths('data', self::ORGANIZATION_SETTINGS), $bound,
            ),
            'update_organization' => self::route(
                'Update the connected organization’s name or description.',
                'organization.write', 'organizations.update',
                ['name' => 'string', 'description' => 'string'], self::paths('data', self::ORGANIZATION), $bound, role: 'admin',
            ),
            'update_organization_settings' => self::route(
                'Update organization preferences, including locale, time zone, formats and notification preferences.',
                'organization.write', 'organizations.settings.update',
                [
                    'timezone' => 'string', 'locale' => 'string', 'date_format' => 'string', 'time_format' => 'string',
                    'currency' => 'string', 'notification_preferences' => 'object', 'feature_flags' => 'object',
                ],
                self::paths('data', self::ORGANIZATION_SETTINGS), $bound, role: 'admin',
            ),
            'create_organization' => self::handoff(
                'Open Kule to create an organization. Connecting it to the assistant requires a separate authorization.',
                'organization.write', '/organizations/new',
            ),
            'delete_organization' => self::route(
                'Request approval in Kule to delete the organization attached to this connection.',
                'organization.write', 'organizations.destroy', [], [], $bound, role: 'owner', approval: true,
            ),
        ];
    }

    private static function members(): array
    {
        $bound = ['organization' => '@organization'];
        $member = [...$bound, 'user' => 'user_id'];
        $memberOutput = self::paths('data', ['id', 'name', 'email']);

        return [
            'list_members' => self::route(
                'List members, contact addresses and assigned role IDs for the connected organization.',
                'members.read', 'organizations.show', [], self::paths('data.users.*', self::MEMBER), $bound,
            ),
            'list_invitations' => self::route(
                'List organization invitations and their statuses.',
                'members.read', 'invitations.index', [...self::PAGE, 'status' => 'string'],
                [...self::paths('data.*', self::INVITATION), ...self::PAGE_OUTPUT], role: 'admin',
            ),
            'add_member' => self::route(
                'Request approval to add an existing Kule user to the organization with the specified role.',
                'members.write', 'organizations.users.store', ['user_id' => 'uuid!', 'role_id' => 'uuid!'],
                $memberOutput, $bound, role: 'admin', approval: true,
            ),
            'update_member_role' => self::route(
                'Request approval to replace an organization member’s role.',
                'members.write', 'organizations.users.role.update', ['user_id' => 'uuid!', 'role_id' => 'uuid!'],
                $memberOutput, $member, role: 'admin', approval: true,
            ),
            'remove_member' => self::route(
                'Request approval to remove an organization member.',
                'members.write', 'organizations.users.destroy', ['user_id' => 'uuid!'], [], $member,
                role: 'admin', approval: true,
            ),
            'invite_member' => self::route(
                'Request approval to send an email invitation with the specified organization role.',
                'members.write', 'invitations.store', ['email' => 'string!', 'role_id' => 'uuid!'],
                self::paths('data', self::INVITATION), role: 'admin', approval: true,
            ),
            'cancel_invitation' => self::route(
                'Request approval to cancel a pending invitation in the organization.',
                'members.write', 'invitations.cancel', ['invitation_id' => 'uuid!'], [], ['invitation' => 'invitation_id'],
                role: 'admin', approval: true, targets: ['invitation_id' => Invitation::class],
            ),
        ];
    }

    private static function roles(): array
    {
        $role = ['role' => 'role_id'];
        $permission = ['permission' => 'permission_id'];
        $roleFields = [
            ...self::PERMISSION, 'is_default',
            ...self::paths('permissions.*', self::PERMISSION),
        ];
        $roleOutput = self::paths('data', $roleFields);
        $roleInput = ['name' => 'string', 'slug' => 'string', 'description' => 'string', 'is_default' => 'boolean'];

        return [
            'list_roles' => self::route(
                'List roles and role permissions available to this organization.',
                'roles.read', 'roles.index', [], self::paths('data.*', $roleFields),
            ),
            'get_role' => self::route(
                'Get a role and its permissions by role ID.',
                'roles.read', 'roles.show', ['role_id' => 'uuid!'], $roleOutput, $role,
            ),
            'list_permissions' => self::route(
                'List the permission catalog available to this organization.',
                'roles.read', 'permissions.index', [], self::paths('data.*', self::PERMISSION),
            ),
            'get_permission' => self::route(
                'Read one permission from the available permission catalog.',
                'roles.read', 'permissions.show', ['permission_id' => 'uuid!'], self::paths('data', self::PERMISSION), $permission,
            ),
            'create_role' => self::route(
                'Request approval to create a custom organization role.',
                'roles.write', 'roles.store', [...$roleInput, 'name' => 'string!'], $roleOutput,
                role: 'admin', approval: true,
            ),
            'update_role' => self::route(
                'Request approval to update a custom organization role.',
                'roles.write', 'roles.update', ['role_id' => 'uuid!', ...$roleInput], $roleOutput, $role,
                role: 'admin', approval: true,
            ),
            'delete_role' => self::route(
                'Request approval to delete a custom organization role.',
                'roles.write', 'roles.destroy', ['role_id' => 'uuid!'], [], $role, role: 'admin', approval: true,
            ),
            'attach_role_permission' => self::route(
                'Request approval to grant a permission to a custom role.',
                'roles.write', 'roles.permissions.attach', ['role_id' => 'uuid!', 'permission_id' => 'uuid!'],
                $roleOutput, $role, role: 'admin', approval: true,
            ),
            'detach_role_permission' => self::route(
                'Request approval to revoke a permission from a custom role.',
                'roles.write', 'roles.permissions.detach', ['role_id' => 'uuid!', 'permission_id' => 'uuid!'],
                [], [...$role, ...$permission], role: 'admin', approval: true,
            ),
        ];
    }

    private static function billing(): array
    {
        $plan = [
            'id', 'name', 'slug', 'description', 'price', 'formatted_price', 'currency', 'interval', 'trial_days',
            'is_active', 'coming_soon', 'features.*', ...self::paths('limits', self::LIMITS),
        ];
        $subscription = [
            'id', 'provider', 'status', 'quantity', 'cancel_at_period_end', 'cancel_at', 'resume_at', 'trial_ends_at',
            'starts_at', 'ends_at', 'canceled_at', 'is_active', 'is_trialing', 'is_canceled', 'is_expired',
            'on_grace_period', 'past_due_at', 'on_payment_grace_period', 'payment_grace_ends_at',
            ...self::paths('plan', $plan),
        ];
        $usage = [];
        foreach (self::LIMITS as $limit) {
            $usage = [...$usage, ...self::paths("data.{$limit}", ['current', 'limit', 'remaining', 'percentage', 'can_add'])];
        }

        return [
            'get_subscription' => self::route(
                'Read the connected organization’s subscription and billing status.',
                'billing.read', 'subscriptions.show', [], self::paths('data', $subscription),
            ),
            'get_available_plans' => self::route(
                'List Kule plans with public prices, quotas and features.',
                'billing.read', 'plans.index', [], self::paths('data.*', $plan),
            ),
            'get_plan' => self::route(
                'Read a plan by ID, including its public price and features.',
                'billing.read', 'plans.show', ['plan_id' => 'uuid!'], self::paths('data', $plan), ['plan' => 'plan_id'],
            ),
            'get_subscription_limits' => self::route(
                'Read the organization’s current subscription quotas.',
                'billing.read', 'usage.limits', [], self::paths('data', self::LIMITS),
            ),
            'get_usage' => self::route(
                'Read organization usage, limits and remaining quota.',
                'billing.read', 'usage.index', [], $usage,
            ),
            'preview_plan_change' => self::route(
                'Get a billing estimate for switching to the given plan without making a change.',
                'billing.read', 'subscriptions.preview', ['plan_id' => 'uuid!'],
                self::paths('data', ['charged_now', 'amount_due', 'currency']), role: 'admin',
            ),
            'request_plan_change' => self::handoff(
                'Request approval for changing to a plan. The user completes the change and any payment in Kule.',
                'billing.write', '/plans', ['plan_id' => 'uuid!'], role: 'admin', approval: true,
            ),
            'request_subscription_cancellation' => self::handoff(
                'Request approval for subscription cancellation. The user completes cancellation in Kule.',
                'billing.write', '/settings/billing', role: 'admin', approval: true,
            ),
            'open_billing_portal' => self::handoff(
                'Open the Kule billing settings so the user can access the payment provider portal from there.',
                'billing.read', '/settings/billing', role: 'admin',
            ),
        ];
    }

    private static function webhooks(): array
    {
        $webhook = ['webhook' => 'webhook_id'];
        $targets = ['webhook_id' => Webhook::class];
        $id = ['webhook_id' => 'uuid!'];
        $config = ['name' => 'string', 'timeout' => 'integer', 'retry_limit' => 'integer'];
        $delivery = ['events' => 'array', 'is_active' => 'boolean'];
        $output = self::paths('data', self::WEBHOOK);

        return [
            'list_webhooks' => self::route(
                'List webhook names, configured events and delivery settings. View endpoints and credentials in Kule.',
                'webhooks.read', 'webhooks.index', self::PAGE,
                [...self::paths('data.*', self::WEBHOOK), ...self::PAGE_OUTPUT], role: 'admin',
            ),
            'get_webhook' => self::route(
                'Read webhook delivery settings without exposing its URL, signing secret or headers.',
                'webhooks.read', 'webhooks.show', $id, $output, $webhook, role: 'admin', targets: $targets,
            ),
            'list_webhook_events' => self::route(
                'List all events that Kule webhooks can subscribe to.',
                'webhooks.read', 'webhooks.events', [], ['data.*'], role: 'admin',
            ),
            'list_webhook_deliveries' => self::route(
                'List webhook delivery statuses, timestamps and attempt counts.',
                'webhooks.read', 'webhooks.deliveries', [...$id, ...self::PAGE, 'status' => 'string'],
                [
                    ...self::paths('data.*', ['id', 'webhook_id', 'event_name', 'status', 'status_code', 'attempt', 'delivered_at', 'created_at']),
                    ...self::PAGE_OUTPUT,
                ], $webhook, role: 'admin', targets: $targets,
            ),
            'create_webhook' => self::route(
                'Request approval to create a webhook for the specified URL and events.',
                'webhooks.write', 'webhooks.store',
                [...$config, 'name' => 'string!', 'url' => 'string!', 'events' => 'array!', 'is_active' => 'boolean'],
                $output, role: 'admin', approval: true,
            ),
            'update_webhook' => self::route(
                'Update a webhook’s name, timeout or retry limit.',
                'webhooks.write', 'webhooks.update', [...$id, ...$config], $output, $webhook, role: 'admin', targets: $targets,
            ),
            'update_webhook_target' => self::route(
                'Request approval to change the URL Kule sends webhook events to.',
                'webhooks.write', 'webhooks.update', [...$id, 'url' => 'string!'], $output, $webhook,
                role: 'admin', approval: true, targets: $targets,
            ),
            'update_webhook_delivery' => self::route(
                'Request approval to change a webhook’s event subscriptions or active status.',
                'webhooks.write', 'webhooks.update', [...$id, ...$delivery], $output, $webhook,
                role: 'admin', approval: true, targets: $targets,
            ),
            'delete_webhook' => self::route(
                'Request approval to delete a webhook.',
                'webhooks.write', 'webhooks.destroy', $id, [], $webhook, role: 'admin', targets: $targets, approval: true,
            ),
            'manage_webhook_credentials' => self::handoff(
                'Open Kule webhook settings to view endpoints and manage signing secrets or authentication headers.',
                'webhooks.write', '/settings/webhooks', role: 'admin',
            ),
        ];
    }

    private static function audit(): array
    {
        return [
            'list_audit_logs' => self::route(
                'List organization audit records. Filter by event, user or date range.',
                'audit.read', 'audit-logs.index',
                [...self::PAGE, 'event' => 'string', 'user_id' => 'uuid', 'from' => 'string', 'to' => 'string'],
                [...self::paths('data.*', self::AUDIT), ...self::PAGE_OUTPUT], role: 'admin',
            ),
            'list_audit_events' => self::route(
                'List audit event types recorded for the current organization.',
                'audit.read', 'audit-logs.events.index', ['search' => 'string'], ['data.*'], role: 'admin',
            ),
            'get_audit_log' => self::route(
                'Read a single organization audit record by ID.',
                'audit.read', 'audit-logs.show', ['audit_log_id' => 'uuid!'],
                self::paths('data', self::AUDIT), ['auditLog' => 'audit_log_id'], role: 'admin',
                targets: ['audit_log_id' => AuditLog::class],
            ),
        ];
    }

    private static function account(): array
    {
        return [
            'get_current_user' => self::route(
                'Read the Kule profile that authorized this connection.',
                'account.read', 'user', [], self::paths('data', self::PROFILE),
            ),
            'update_profile' => self::route(
                'Update the authorizing user’s name or email language.',
                'account.write', 'auth.profile.update', ['name' => 'string', 'locale' => 'string'],
                self::paths('data', self::PROFILE),
            ),
            'manage_account_security' => self::handoff(
                'Open the Kule security settings to manage email, password, passkeys, verification and two-factor authentication.',
                'account.write', '/settings/security',
            ),
            'manage_account_privacy' => self::handoff(
                'Open the Kule privacy settings to manage personal data export or account deletion.',
                'account.write', '/settings/privacy',
            ),
        ];
    }

    private static function route(
        string $description,
        string $scope,
        string $route,
        array $input,
        array $output,
        array $params = [],
        ?string $role = null,
        bool $approval = false,
        array $targets = [],
    ): array {
        return [
            'description' => $description,
            'scope' => $scope,
            'route' => "api.v1.{$route}",
            'input' => $input,
            'output' => $output,
            ...($params === [] ? [] : ['params' => $params]),
            ...($targets === [] ? [] : ['targets' => $targets]),
            ...($role === null ? [] : ['role' => $role]),
            ...($approval ? ['approval' => true] : []),
        ];
    }

    private static function handoff(
        string $description,
        string $scope,
        string $path,
        array $input = [],
        ?string $role = null,
        bool $approval = false,
    ): array {
        return [
            'description' => $description,
            'scope' => $scope,
            'handoff' => $path,
            'input' => $input,
            'output' => [],
            ...($role === null ? [] : ['role' => $role]),
            ...($approval ? ['approval' => true] : []),
        ];
    }

    private static function paths(string $prefix, array $fields): array
    {
        return array_map(fn (string $field): string => "{$prefix}.{$field}", $fields);
    }
}
