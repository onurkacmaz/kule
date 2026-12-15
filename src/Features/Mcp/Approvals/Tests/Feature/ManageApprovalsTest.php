<?php

use Features\Acl\Shared\Support\SystemRoles;
use Features\Mcp\Approvals\Application\ManageApprovals;
use Features\Mcp\Approvals\Infrastructure\McpApproval;
use Features\Mcp\Infrastructure\Eloquent\McpConnection;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Features\Subscription\Infrastructure\Eloquent\Models\Plan;
use Features\Subscription\Infrastructure\Eloquent\Models\Subscription;
use Features\Subscription\Shared\Support\SubscriptionPaymentEvidence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    config(['billing.provider' => 'stripe']);
    [$this->owner, $this->organization] = userInOrganization('owner');

    $plan = Plan::factory()->create(['features' => ['mcp-access']]);
    $this->subscription = Subscription::factory()->active()->create([
        'organization_id' => $this->organization->id,
        'plan_id' => $plan->id,
    ]);
    app(SubscriptionPaymentEvidence::class)->record(
        $this->organization, 'stripe', $this->subscription->stripe_id, 'invoice-1', 1000
    );

    $this->connection = McpConnection::query()->create([
        'organization_id' => $this->organization->id,
        'user_id' => $this->owner->id,
        'oauth_client_id' => 'client',
        'client_name' => 'Test assistant',
        'permissions' => ['monitors.write'],
    ]);

    $this->monitor = Monitor::factory()->forOrganization($this->organization)->create(['name' => 'Monitor to delete']);
    $this->approvals = app(ManageApprovals::class);
    $this->requestDeletion = fn (): McpApproval => $this->approvals
        ->requestMonitorDeletion($this->owner, $this->connection->id, $this->monitor->id);
    $this->api = fn ($user = null) => $this->actingAs($user ?? $this->owner, 'sanctum')
        ->withHeader('X-Organization-Id', $this->organization->id);
});

it('stores an encrypted pending operation, reuses duplicate requests, and executes the approved target once', function (): void {
    $approval = ($this->requestDeletion)();
    $otherMonitor = Monitor::factory()->forOrganization($this->organization)->create();
    $path = "/api/v1/mcp/approvals/{$approval->id}";

    expect(($this->requestDeletion)()->id)->toBe($approval->id)
        ->and($this->monitor->fresh()->trashed())->toBeFalse()
        ->and(DB::table('mcp_approvals')->where('id', $approval->id)->value('payload'))
        ->not->toContain($this->monitor->id, 'Monitor to delete');

    ($this->api)()->getJson('/api/v1/mcp/approvals')->assertOk()->assertJsonCount(1, 'data');
    ($this->api)()->getJson($path)->assertOk()
        ->assertJsonPath('data.client_name', 'Test assistant')
        ->assertJsonPath('data.target.id', $this->monitor->id)
        ->assertJsonPath('data.status', 'pending_approval')
        ->assertJsonMissingPath('data.payload')
        ->assertJsonMissingPath('data.binding');

    // Health checks during the review do not change what the user approved.
    $this->monitor->update(['last_checked_at' => now()]);

    ($this->api)()->postJson("{$path}/approve", ['monitor_id' => $otherMonitor->id])
        ->assertOk()->assertJsonPath('data.status', 'completed');
    ($this->api)()->postJson("{$path}/approve")->assertConflict();

    expect(Monitor::query()->forOrganization($this->organization->id)->withTrashed()->find($this->monitor->id)->trashed())->toBeTrue()
        ->and($otherMonitor->fresh()->trashed())->toBeFalse()
        ->and($this->approvals->status($this->owner, $this->connection->id, $approval->id)->status())->toBe('completed')
        ->and(DB::table('audit_logs')->where('event', 'mcp.monitor.deleted')->count())->toBe(1);
});

it('keeps operation details and decisions scoped to the connection owner and organization', function (): void {
    $approval = ($this->requestDeletion)();
    $path = "/api/v1/mcp/approvals/{$approval->id}";
    $member = MonitoringFixtures::member($this->organization, 'admin');

    ($this->api)($member)->getJson($path)->assertNotFound();
    ($this->api)($member)->postJson("{$path}/approve")->assertNotFound();

    [$otherOwner, $otherOrganization] = MonitoringFixtures::organization();
    $this->actingAs($otherOwner, 'sanctum')->withHeader('X-Organization-Id', $otherOrganization->id)
        ->getJson($path)->assertNotFound();

    expect($this->monitor->fresh()->trashed())->toBeFalse();
});

it('expires approval after fifteen minutes and refuses a changed monitor', function (): void {
    $this->freezeTime();
    $approval = ($this->requestDeletion)();
    $path = "/api/v1/mcp/approvals/{$approval->id}";

    $this->monitor->update(['name' => 'Changed']);
    ($this->api)()->postJson("{$path}/approve")->assertConflict();

    $replacement = ($this->requestDeletion)();
    expect($replacement->id)->not->toBe($approval->id);

    $this->travel(15)->minutes();
    ($this->api)()->getJson("/api/v1/mcp/approvals/{$replacement->id}")
        ->assertOk()->assertJsonPath('data.status', 'expired');
    ($this->api)()->postJson("/api/v1/mcp/approvals/{$replacement->id}/approve")->assertConflict();

    expect($this->monitor->fresh()->trashed())->toBeFalse();
});

it('requires current write permission and payment to execute but allows rejection after access loss', function (): void {
    $approval = ($this->requestDeletion)();
    $path = "/api/v1/mcp/approvals/{$approval->id}";

    $this->connection->update(['permissions' => []]);
    ($this->api)()->postJson("{$path}/approve")->assertForbidden();

    $this->connection->update(['permissions' => ['monitors.write']]);
    DB::table('subscription_payment_evidence')->where('organization_id', $this->organization->id)->delete();
    ($this->api)()->postJson("{$path}/approve")->assertStatus(402);
    ($this->api)()->postJson("{$path}/reject")->assertOk()->assertJsonPath('data.status', 'rejected');
    ($this->api)()->postJson("{$path}/approve")->assertConflict();

    expect($this->monitor->fresh()->trashed())->toBeFalse();
});

it('cannot create an approval through a connection owned by a different user', function (): void {
    $member = MonitoringFixtures::member($this->organization, 'admin');

    expect(fn () => $this->approvals->requestMonitorDeletion($member, $this->connection->id, $this->monitor->id))
        ->toThrow(HttpException::class);
    expect(McpApproval::query()->count())->toBe(0);
});

it('rechecks the current organization role and connection state at approval time', function (): void {
    $admin = MonitoringFixtures::member($this->organization, 'admin');
    $this->connection->update(['user_id' => $admin->id]);
    $approval = $this->approvals->requestMonitorDeletion($admin, $this->connection->id, $this->monitor->id);
    $path = "/api/v1/mcp/approvals/{$approval->id}";

    $this->organization->users()->updateExistingPivot($admin->id, ['role_id' => SystemRoles::ensure('member')->id]);
    ($this->api)($admin)->postJson("{$path}/approve")->assertForbidden();

    $this->organization->users()->updateExistingPivot($admin->id, ['role_id' => SystemRoles::ensure('admin')->id]);
    $this->connection->forceFill(['revoked_at' => now()])->save();
    ($this->api)($admin)->postJson("{$path}/approve")->assertForbidden();
    ($this->api)($admin)->postJson("{$path}/reject")->assertOk();

    expect($this->monitor->fresh()->trashed())->toBeFalse();
});
