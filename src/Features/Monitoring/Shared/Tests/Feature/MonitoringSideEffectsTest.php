<?php

use App\Models\OrganizationSetting;
use Features\Audit\Infrastructure\Eloquent\Models\AuditLog;
use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Events\MonitorRecovered;
use Features\Monitoring\Shared\Events\MonitorWentDown;
use Features\Monitoring\Shared\Listeners\SendMonitorStatusNotifications;
use Features\Monitoring\Shared\Notifications\MonitorDownNotification;
use Features\Monitoring\Shared\Notifications\MonitorRecoveredNotification;
use Features\Monitoring\Shared\Support\CheckResult;
use Features\Monitoring\Shared\Support\MonitoringPermissions;
use Features\Monitoring\Shared\Support\MonitorStatusRecorder;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Features\Webhooks\Infrastructure\Eloquent\Models\Webhook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Infrastructure\Tenant\TenantContext;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    [$this->owner, $this->organization] = MonitoringFixtures::organization();
    $this->admin = MonitoringFixtures::member($this->organization, 'admin');
    $this->onCall = MonitoringFixtures::member($this->organization, 'on-call', [MonitoringPermissions::MANAGE_INCIDENTS]);
    $this->member = MonitoringFixtures::member($this->organization);
    $this->monitor = Monitor::factory()->forOrganization($this->organization)->up()->create(['name' => 'Checkout', 'failure_threshold' => 1]);
    $this->recorder = app(MonitorStatusRecorder::class);
});

it('e-mails the people on call when a monitor goes down and recovers', function (): void {
    Notification::fake();
    OrganizationSetting::factory()->create([
        'organization_id' => $this->organization->id,
        'timezone' => 'Europe/Istanbul',
        'date_format' => 'd.m.Y',
        'time_format' => 'H:i',
        'notification_preferences' => ['email' => true],
    ]);
    $this->travelTo(now()->setTimezone('UTC')->setTime(9, 0));

    $this->recorder->record($this->monitor, CheckResult::down('Unexpected HTTP status 503.'));

    Notification::assertSentTo([$this->owner, $this->admin, $this->onCall], MonitorDownNotification::class, function ($notification, $channels, $notifiable) {
        $mail = $notification->toMail($notifiable);

        return $notification->startedAt === now()->format('d.m.Y').' 12:00 +03'
            && $mail->subject === '[Down] Checkout'
            && in_array('Cause: Unexpected HTTP status 503.', $mail->introLines, true)
            && $notification->toArray($notifiable)['monitor_id'] === $this->monitor->id;
    });
    Notification::assertNotSentTo($this->member, MonitorDownNotification::class);

    $this->travel(90)->seconds();
    $this->recorder->record($this->monitor, CheckResult::up(200));

    Notification::assertSentTo($this->owner, MonitorRecoveredNotification::class, function ($notification, $channels, $notifiable) {
        $mail = $notification->toMail($notifiable);

        return $mail->subject === '[Up] Checkout'
            && in_array('Downtime: 1 minute 30 seconds', $mail->introLines, true)
            && $notification->toArray($notifiable)['downtime_seconds'] === 90;
    });
});

it('describes recoveries without an incident', function (): void {
    $notification = new MonitorRecoveredNotification($this->monitor, null, 'now');

    expect($notification->toMail($this->owner)->introLines)->toHaveCount(2)
        ->and($notification->toArray($this->owner)['incident_id'])->toBeNull()
        ->and($notification->via($this->owner))->toBe(['mail', 'database']);
});

it('respects the organization e-mail preference', function (): void {
    Notification::fake();
    OrganizationSetting::factory()->create([
        'organization_id' => $this->organization->id,
        'notification_preferences' => ['email' => false],
    ]);

    $this->recorder->record($this->monitor, CheckResult::down('Timeout'));
    $this->recorder->record($this->monitor, CheckResult::up());

    Notification::assertNothingSent();
});

it('skips notifications for monitors of deleted organizations', function (): void {
    Notification::fake();
    $listener = app(SendMonitorStatusNotifications::class);
    $incident = Incident::factory()->forMonitor($this->monitor)->create();
    $this->organization->delete();

    $listener->handleDown(new MonitorWentDown($this->monitor, $incident));
    $listener->handleRecovered(new MonitorRecovered($this->monitor, $incident));

    Notification::assertNothingSent();
});

it('sends signed monitor webhooks', function (): void {
    Http::fake(['https://hooks.example.com/*' => Http::response(['ok' => true])]);
    Webhook::factory()->forOrganization($this->organization)->withEvents(['monitor.*', 'incident.*'])->create(['url' => 'https://hooks.example.com/uptime']);
    Webhook::factory()->forOrganization($this->organization)->withEvents(['member.*'])->create(['url' => 'https://hooks.example.com/members']);

    $this->recorder->record($this->monitor, CheckResult::down('Timeout'));

    $incident = Incident::query()->withoutOrganization()->sole();

    $this->actingAs($this->owner, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id)
        ->postJson("/api/v1/incidents/{$incident->id}/acknowledge")
        ->assertOk();

    $this->recorder->record($this->monitor, CheckResult::up());

    $events = collect(Http::recorded())->map(fn ($pair) => [$pair[0]->url(), $pair[0]['event']])->all();

    expect($events)->toBe([
        ['https://hooks.example.com/uptime', 'monitor.down'],
        ['https://hooks.example.com/uptime', 'incident.acknowledged'],
        ['https://hooks.example.com/uptime', 'monitor.up'],
    ]);

    Http::assertSent(fn (Request $request) => $request['event'] === 'monitor.down'
        && $request['data']['monitor']['name'] === 'Checkout'
        && $request['data']['monitor']['status'] === 'down'
        && $request['data']['incident']['cause'] === 'Timeout'
        && $request->hasHeader('X-Webhook-Signature'));

    Http::assertSent(fn (Request $request) => $request['event'] === 'incident.acknowledged'
        && $request['data']['acknowledged_by'] === $this->owner->id);
});

it('lists the monitoring events with the boilerplate events', function (): void {
    $this->actingAs($this->owner, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id)
        ->getJson('/api/v1/webhooks/events')
        ->assertOk()
        ->assertJsonFragment(['data' => collect([...config('webhooks.events')])->unique()->sort()->values()->all()]);

    expect(config('webhooks.events'))->toContain('member.added', 'monitor.down', 'monitor.up', 'incident.acknowledged');
});

it('records state changes in the audit trail', function (): void {
    TenantContext::setOrganization(null);

    $this->recorder->record($this->monitor, CheckResult::down('Timeout'));
    $this->recorder->record($this->monitor, CheckResult::up());

    $logs = AuditLog::query()->where('auditable_id', $this->monitor->id)->orderBy('event')->get();

    expect($logs->pluck('event')->all())->toBe(['monitor.down', 'monitor.up'])
        ->and($logs->pluck('organization_id')->unique()->all())->toBe([$this->organization->id])
        ->and($logs->first()->user_id)->toBeNull()
        ->and($logs->first()->metadata['cause'])->toBe('Timeout')
        ->and(TenantContext::getOrganization())->toBeNull();
});
