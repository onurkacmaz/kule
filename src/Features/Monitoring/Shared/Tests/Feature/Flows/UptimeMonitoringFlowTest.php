<?php

use App\Models\User;
use Database\Seeders\RoleSeeder;
use Features\Monitoring\Shared\Notifications\MonitorDownNotification;
use Features\Monitoring\Shared\Notifications\MonitorRecoveredNotification;
use Features\Monitoring\Shared\Support\MonitoringPermissions;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Features\Tenant\SendInvitation\Notifications\OrganizationInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * Sign-up → monitor → outage → on-call colleague → recovery → public status
 * page → GDPR export, through the public API only. Every step leans on a
 * boilerplate feature: registration and the free plan, settings, webhooks,
 * invitations, custom roles and permissions, plan limits, audit and GDPR.
 */
it('takes a team from sign-up to a resolved outage', function (): void {
    // Midday in the organization's timezone (Europe/Istanbul), so the outage
    // and the uptime query below fall on the same day.
    $this->travelTo(Carbon::parse('2026-10-20 12:00:00', 'Europe/Istanbul'));
    Notification::fake();
    config(['monitoring.status_page_cache_seconds' => 0]);
    $this->seed(RoleSeeder::class);
    MonitoringFixtures::seedCatalogue();

    $shopStatus = 200;
    Http::fake([
        'https://shop.example.com/*' => function () use (&$shopStatus) {
            return Http::response($shopStatus === 200 ? 'All systems go' : 'Service Unavailable', $shopStatus);
        },
        'https://hooks.example.com/*' => Http::response(['ok' => true]),
    ]);

    // 1. The founder signs up; the personal organization starts on the free plan.
    $this->postJson('/api/v1/auth/register', [
        'name' => 'Founder',
        'email' => 'founder@example.com',
        'password' => 'Password123!',
        'password_confirmation' => 'Password123!',
    ])->assertCreated();

    $token = $this->postJson('/api/v1/auth/login', ['email' => 'founder@example.com', 'password' => 'Password123!'])->json('data.token');
    $organizationId = actingWithToken($token)->getJson('/api/v1/organizations')->json('data.0.id');
    $founder = fn () => actingWithToken($token)->withHeader('X-Organization-Id', $organizationId);

    $founder()->getJson('/api/v1/monitoring/usage')
        ->assertOk()
        ->assertJsonPath('data.monitors', ['current' => 0, 'limit' => 3, 'remaining' => 3]);

    // 2. Settings and an endpoint for the team's chat integration.
    $founder()->putJson("/api/v1/organizations/{$organizationId}/settings", [
        'timezone' => 'Europe/Istanbul',
        'notification_preferences' => ['email' => true],
    ])->assertOk();

    $founder()->postJson('/api/v1/webhooks', ['name' => 'Chat', 'url' => 'https://hooks.example.com/chat', 'events' => ['monitor.*', 'incident.*']])
        ->assertCreated();

    // 3. The founder monitors the shop.
    $monitorId = $founder()->postJson('/api/v1/monitors', [
        'name' => 'Shop',
        'url' => 'https://shop.example.com/health',
        'keyword' => 'All systems go',
        'failure_threshold' => 1,
    ])->assertCreated()->json('data.id');

    $this->artisan('monitors:dispatch')->assertSuccessful();
    $founder()->getJson("/api/v1/monitors/{$monitorId}")->assertJsonPath('data.status', 'up');

    // 4. An on-call colleague joins with a custom role that may manage incidents.
    $roleId = $founder()->postJson('/api/v1/roles', ['name' => 'On-call', 'slug' => 'on-call'])->assertCreated()->json('data.id');
    $permissionId = collect($founder()->getJson('/api/v1/permissions?per_page=100')->json('data'))
        ->firstWhere('slug', MonitoringPermissions::MANAGE_INCIDENTS)['id'];
    $founder()->postJson("/api/v1/roles/{$roleId}/permissions", ['permission_id' => $permissionId])->assertSuccessful();
    $founder()->postJson('/api/v1/invitations', ['email' => 'oncall@example.com', 'role_id' => $roleId])->assertCreated();

    $invitationToken = null;
    Notification::assertSentOnDemand(OrganizationInvitation::class, function (OrganizationInvitation $notification) use (&$invitationToken) {
        $invitationToken = $notification->invitation->token;

        return true;
    });

    actingWithToken(null)->postJson('/api/v1/auth/register', [
        'name' => 'On Call',
        'email' => 'oncall@example.com',
        'password' => 'Password123!',
        'password_confirmation' => 'Password123!',
    ])->assertCreated();
    $onCallToken = actingWithToken(null)->postJson('/api/v1/auth/login', ['email' => 'oncall@example.com', 'password' => 'Password123!'])->json('data.token');
    actingWithToken($onCallToken)->postJson("/api/v1/invitations/token/{$invitationToken}/accept")->assertOk();
    $onCall = fn () => actingWithToken($onCallToken)->withHeader('X-Organization-Id', $organizationId);
    $onCallUser = User::query()->where('email', 'oncall@example.com')->sole();

    // The colleague can read monitors but not change them.
    $onCall()->getJson('/api/v1/monitors')->assertOk()->assertJsonPath('meta.total', 1);
    $onCall()->postJson('/api/v1/monitors', ['name' => 'Blog', 'url' => 'https://blog.example.com'])->assertForbidden();

    // 5. The shop goes down: an incident opens, people and systems are told.
    $shopStatus = 503;
    $this->travel(5)->minutes();
    $this->artisan('monitors:dispatch')->assertSuccessful();

    $incident = $founder()->getJson('/api/v1/incidents?status=open')->assertJsonPath('meta.total', 1)->json('data.0');
    expect($incident['cause'])->toBe('Unexpected HTTP status 503.');

    Notification::assertSentTo($onCallUser, MonitorDownNotification::class);
    Http::assertSent(fn (Request $request) => $request->url() === 'https://hooks.example.com/chat' && $request['event'] === 'monitor.down');

    // 6. The colleague acknowledges it.
    $onCall()->postJson("/api/v1/incidents/{$incident['id']}/acknowledge", ['note' => 'Restarting the pods'])
        ->assertOk()
        ->assertJsonPath('data.acknowledged_by', $onCallUser->id);

    // 7. The shop recovers on the next check.
    $shopStatus = 200;
    $this->travel(5)->minutes();
    $this->artisan('monitors:dispatch')->assertSuccessful();

    $founder()->getJson("/api/v1/incidents/{$incident['id']}")
        ->assertJsonPath('data.status', 'resolved')
        ->assertJsonPath('data.duration_seconds', 300);
    Notification::assertSentTo($onCallUser, MonitorRecoveredNotification::class);

    $founder()->getJson("/api/v1/monitors/{$monitorId}/checks")->assertJsonPath('meta.total', 3);
    $founder()->getJson("/api/v1/monitors/{$monitorId}/uptime?days=1")
        ->assertJsonPath('data.timezone', 'Europe/Istanbul')
        ->assertJsonPath('data.failed', 1);

    // 8. Customers follow along on the public status page.
    $founder()->postJson('/api/v1/status-pages', ['title' => 'Acme Status', 'slug' => 'acme', 'monitor_ids' => [$monitorId]])
        ->assertCreated();

    actingWithToken(null)->getJson('/api/v1/public/status-pages/acme')
        ->assertOk()
        ->assertJsonPath('data.status', 'operational')
        ->assertJsonPath('data.incidents.0.status', 'resolved');

    // 9. Paid features ask for an upgrade.
    $founder()->postJson('/api/v1/monitors', ['name' => 'Backups', 'type' => 'heartbeat'])->assertStatus(402);

    // 10. Everything is in the audit trail and in the founder's data export.
    $events = collect($founder()->getJson('/api/v1/audit-logs?per_page=100')->assertOk()->json('data'))->pluck('event');
    expect($events)->toContain('monitor.down', 'monitor.up');

    actingWithToken($token)->getJson('/api/v1/gdpr/export')
        ->assertOk()
        ->assertJsonPath('data.monitoring.monitors_created.0.name', 'Shop');
    actingWithToken($onCallToken)->getJson('/api/v1/gdpr/export')
        ->assertJsonPath('data.monitoring.incidents_acknowledged.0.note', 'Restarting the pods');
});
