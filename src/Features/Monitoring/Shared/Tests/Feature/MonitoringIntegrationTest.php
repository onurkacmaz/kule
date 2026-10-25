<?php

use App\Models\Organization;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Features\Acl\Shared\Support\SystemRoles;
use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\IncidentUpdate;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Seeders\MonitoringSeeder;
use Features\Monitoring\Shared\Support\MonitoringPermissions;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Features\Subscription\Infrastructure\Eloquent\Models\Plan;
use Features\Subscription\Infrastructure\Eloquent\Models\Subscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Infrastructure\Tenant\TenantContext;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

afterEach(fn () => TenantContext::clear());

it('merges the monitoring catalogue into the plans', function (): void {
    MonitoringFixtures::seedCatalogue();
    (new MonitoringSeeder)->run();

    $free = Plan::query()->where('slug', 'free')->sole();
    $pro = Plan::query()->where('slug', 'pro-monthly')->sole();

    expect($free->limits)->toMatchArray(['users' => 3, 'monitors' => 3, 'status_pages' => 1])
        ->and($free->features)->toBe(['basic-support'])
        ->and($pro->features)->toContain('webhooks', 'heartbeat-monitors', 'status-page-branding')
        ->and(count($pro->features))->toBe(count(array_unique($pro->features)))
        ->and(Permission::query()->withoutOrganization()->whereNull('organization_id')->whereIn('slug', array_keys(MonitoringPermissions::definitions()))->count())->toBe(count(MonitoringPermissions::definitions()));
});

it('creates the system permissions outside of the current tenant', function (): void {
    $organization = Organization::factory()->create();
    TenantContext::setOrganization($organization);

    MonitoringPermissions::ensureAll();

    expect(Permission::query()->withoutOrganization()->where('slug', MonitoringPermissions::MANAGE_MONITORS)->sole()->organization_id)->toBeNull()
        ->and(TenantContext::getOrganization()->is($organization))->toBeTrue();
});

it('grants the product permissions through membership and assigned roles of the organization only', function (): void {
    [, $organization] = MonitoringFixtures::organization();
    [, $other] = MonitoringFixtures::organization();
    $permission = Permission::query()->withoutOrganization()->where('slug', MonitoringPermissions::MANAGE_MONITORS)->sole();

    $member = MonitoringFixtures::member($organization);
    expect($organization->userHasPermission($member, MonitoringPermissions::MANAGE_MONITORS))->toBeFalse();

    // A role of another organization grants nothing here.
    $foreignRole = Role::factory()->create(['organization_id' => $other->id]);
    $foreignRole->permissions()->attach($permission->id);
    $member->roles()->attach($foreignRole->id);
    expect($organization->userHasPermission($member, MonitoringPermissions::MANAGE_MONITORS))->toBeFalse();

    // A role of this organization assigned through the ACL API does.
    $role = Role::factory()->create(['organization_id' => $organization->id]);
    $role->permissions()->attach($permission->id);
    $member->roles()->attach($role->id);
    expect($organization->userHasPermission($member, MonitoringPermissions::MANAGE_MONITORS))->toBeTrue();

    // Deleted roles grant nothing.
    $role->delete();
    expect($organization->userHasPermission($member, MonitoringPermissions::MANAGE_MONITORS))->toBeFalse();

    // Users outside the organization hold nothing.
    expect($organization->userHasPermission(User::factory()->create(), MonitoringPermissions::MANAGE_MONITORS))->toBeFalse();
});

it('grants permissions through the boilerplate ACL API', function (): void {
    [$owner, $organization] = MonitoringFixtures::organization();
    $member = MonitoringFixtures::member($organization);
    $api = fn ($user) => $this->actingAs($user, 'sanctum')->withHeader('X-Organization-Id', $organization->id);

    $role = $api($owner)->postJson('/api/v1/roles', ['name' => 'Operator', 'slug' => 'operator'])->assertCreated()->json('data');
    $permission = collect($api($owner)->getJson('/api/v1/permissions?per_page=100')->assertOk()->json('data'))
        ->firstWhere('slug', MonitoringPermissions::MANAGE_MONITORS);

    $api($owner)->postJson("/api/v1/roles/{$role['id']}/permissions", ['permission_id' => $permission['id']])->assertSuccessful();
    $api($owner)->putJson("/api/v1/organizations/{$organization->id}/users/{$member->id}/role", ['role_id' => $role['id']])->assertOk();

    $api($member)->postJson('/api/v1/monitors', ['name' => 'Website', 'url' => 'https://example.com'])->assertCreated();
});

it('falls back to the module limits for plans that do not define them', function (): void {
    [$owner, $organization] = MonitoringFixtures::organization();
    $plan = Plan::factory()->create(['limits' => ['users' => 10], 'features' => []]);
    Subscription::query()->where('organization_id', $organization->id)->update(['plan_id' => $plan->id]);
    Monitor::factory()->count(3)->forOrganization($organization)->create();

    $this->actingAs($owner, 'sanctum')->withHeader('X-Organization-Id', $organization->id)
        ->postJson('/api/v1/monitors', ['name' => 'Fourth', 'url' => 'https://example.com'])
        ->assertStatus(429)
        ->assertJsonPath('resource', 'monitors')
        ->assertJsonPath('limit', 3);
});

it('seeds the module through the boilerplate seeder', function (): void {
    $this->seed(DatabaseSeeder::class);

    expect(Plan::query()->where('slug', 'pro-monthly')->sole()->limits['monitors'])->toBe(50)
        ->and(Permission::query()->withoutOrganization()->whereNull('organization_id')->whereIn('slug', array_keys(MonitoringPermissions::definitions()))->count())->toBe(count(MonitoringPermissions::definitions()));
});

it('counts monitors and status pages in the boilerplate usage summary', function (): void {
    [$owner, $organization] = MonitoringFixtures::organization();
    Monitor::factory()->forOrganization($organization)->count(2)->create();
    StatusPage::factory()->forOrganization($organization)->create();
    Monitor::factory()->create();

    $this->actingAs($owner, 'sanctum')->withHeader('X-Organization-Id', $organization->id)
        ->getJson('/api/v1/usage')
        ->assertOk()
        ->assertJsonPath('data.monitors.current', 2)
        ->assertJsonPath('data.monitors.remaining', 1)
        ->assertJsonPath('data.status_pages.current', 1)
        ->assertJsonPath('data.status_pages.can_add', false);
});

it('retires the monitors of deleted organizations', function (): void {
    [$owner, $organization] = MonitoringFixtures::organization();
    $monitor = Monitor::factory()->forOrganization($organization)->create();
    $survivor = Monitor::factory()->create();

    $this->actingAs($owner, 'sanctum')->withHeader('X-Organization-Id', $organization->id)
        ->deleteJson("/api/v1/organizations/{$organization->id}")
        ->assertSuccessful();

    expect($monitor->fresh()->trashed())->toBeTrue()
        ->and($survivor->fresh()->trashed())->toBeFalse();
});

it('adds monitoring data to the GDPR export and download', function (): void {
    [$owner, $organization] = MonitoringFixtures::organization();
    $monitor = Monitor::factory()->forOrganization($organization)->create(['created_by' => $owner->id, 'name' => 'Website']);
    $incident = Incident::factory()->forMonitor($monitor)->create(['acknowledged_by' => $owner->id, 'acknowledged_at' => now(), 'acknowledgement_note' => 'On it']);
    IncidentUpdate::factory()->forIncident($incident)->create(['created_by' => $owner->id, 'message' => 'Rolling back']);
    IncidentUpdate::factory()->forIncident($incident)->create();
    Monitor::factory()->create(['created_by' => User::factory()->create()->id]);

    $this->actingAs($owner, 'sanctum')->getJson('/api/v1/gdpr/export')
        ->assertOk()
        ->assertJsonPath('data.personal_information.id', $owner->id)
        ->assertJsonCount(1, 'data.monitoring.monitors_created')
        ->assertJsonPath('data.monitoring.monitors_created.0.name', 'Website')
        ->assertJsonPath('data.monitoring.incidents_acknowledged.0.note', 'On it')
        ->assertJsonCount(1, 'data.monitoring.incident_updates_posted')
        ->assertJsonPath('data.monitoring.incident_updates_posted.0.message', 'Rolling back');

    $this->actingAs($owner, 'sanctum')->get('/api/v1/gdpr/download')
        ->assertOk()
        ->assertJsonPath('monitoring.monitors_created.0.id', $monitor->id);
});

it('retires the monitors of organizations erased with their owner', function (): void {
    [$owner, $organization] = MonitoringFixtures::organization();
    $monitor = Monitor::factory()->forOrganization($organization)->create(['created_by' => $owner->id]);

    $this->actingAs($owner, 'sanctum')->deleteJson('/api/v1/gdpr/delete', ['password' => 'password', 'confirmation' => 'DELETE'])
        ->assertNoContent();

    $monitor = Monitor::query()->withoutOrganization()->withTrashed()->find($monitor->id);

    expect($monitor->trashed())->toBeTrue()
        ->and($monitor->creator()->withTrashed()->first()->name)->toBe('Deleted User');
});

it('keeps monitors when ownership is handed over', function (): void {
    [$owner, $organization] = MonitoringFixtures::organization();
    MonitoringFixtures::member($organization, SystemRoles::ADMIN);
    $monitor = Monitor::factory()->forOrganization($organization)->create();

    $this->actingAs($owner, 'sanctum')->deleteJson('/api/v1/gdpr/delete', ['password' => 'password', 'confirmation' => 'DELETE'])
        ->assertNoContent();

    expect($monitor->fresh()->trashed())->toBeFalse();
});
