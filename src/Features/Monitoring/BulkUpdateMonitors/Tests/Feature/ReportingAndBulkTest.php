<?php

use App\Models\OrganizationSetting;
use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\MonitorCheck;
use Features\Monitoring\Shared\Enums\CheckStatus;
use Features\Monitoring\Shared\Notifications\WeeklyReportNotification;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    [$this->owner, $this->organization] = MonitoringFixtures::organization('pro-monthly');
    $this->api = fn ($user = null) => $this->actingAs($user ?? $this->owner, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id);
});

it('tags monitors and filters by tag', function (): void {
    $api = ($this->api)();
    $id = $api->postJson('/api/v1/monitors', ['name' => 'API', 'url' => 'https://api.example.com', 'tags' => ['Production', 'api', 'production']])
        ->assertCreated()->assertJsonPath('data.tags', ['production', 'api'])->json('data.id');
    Monitor::factory()->forOrganization($this->organization)->create(['tags' => ['staging']]);

    $api->getJson('/api/v1/monitors?tag=PRODUCTION')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
    $api->postJson('/api/v1/monitors', ['name' => 'Bad', 'url' => 'https://x.example.com', 'tags' => ['<script>']])->assertUnprocessable();
});

it('computes the error budget of an slo', function (): void {
    $this->freezeTime();
    $monitor = Monitor::factory()->forOrganization($this->organization)->create(['slo_target' => 99.9]);
    Incident::factory()->forMonitor($monitor)->create(['started_at' => now()->subDays(2), 'resolved_at' => now()->subDays(2)->addMinutes(30)]);
    Incident::factory()->forMonitor($monitor)->create(['started_at' => now()->subDays(40), 'resolved_at' => now()->subDays(40)->addHour()]);

    ($this->api)()->getJson("/api/v1/monitors/{$monitor->id}")
        ->assertJsonPath('data.slo_target', 99.9)
        ->assertJsonPath('data.stats.slo.allowed_downtime_seconds', 2592)
        ->assertJsonPath('data.stats.slo.downtime_seconds', 1800)
        ->assertJsonPath('data.stats.slo.remaining_seconds', 792)
        ->assertJsonPath('data.stats.slo.met', true);
});

it('runs bulk actions', function (): void {
    $monitors = Monitor::factory()->count(2)->forOrganization($this->organization)->create(['tags' => ['web']]);
    $foreign = Monitor::factory()->create();
    $ids = [...$monitors->pluck('id')->all(), $foreign->id];

    ($this->api)()->postJson('/api/v1/monitors/bulk', ['action' => 'pause', 'monitor_ids' => $ids])->assertOk()->assertJsonCount(2, 'data.updated');
    expect($monitors->each->refresh()->every->is_paused)->toBeTrue()->and($foreign->fresh()->is_paused)->toBeFalse();

    ($this->api)()->postJson('/api/v1/monitors/bulk', ['action' => 'resume', 'monitor_ids' => $ids])->assertOk();
    ($this->api)()->postJson('/api/v1/monitors/bulk', ['action' => 'add_tags', 'monitor_ids' => $ids, 'tags' => ['EU']])->assertOk();
    expect($monitors[0]->fresh()->tags)->toBe(['web', 'eu']);
    ($this->api)()->postJson('/api/v1/monitors/bulk', ['action' => 'remove_tags', 'monitor_ids' => $ids, 'tags' => ['web']])->assertOk();
    expect($monitors[0]->fresh()->tags)->toBe(['eu']);

    ($this->api)()->postJson('/api/v1/monitors/bulk', ['action' => 'delete', 'monitor_ids' => $ids])->assertOk();
    expect(Monitor::query()->withoutOrganization()->count())->toBe(1);

    ($this->api)(MonitoringFixtures::member($this->organization))->postJson('/api/v1/monitors/bulk', ['action' => 'pause', 'monitor_ids' => $ids])->assertForbidden();
});

it('keeps paused the monitors the plan does not allow when resuming in bulk', function (): void {
    $this->organization->subscriptions()->delete();
    MonitoringFixtures::subscribe($this->organization, 'free');
    Monitor::factory()->count(3)->forOrganization($this->organization)->create();
    $paused = Monitor::factory()->forOrganization($this->organization)->paused()->create();

    ($this->api)()->postJson('/api/v1/monitors/bulk', ['action' => 'resume', 'monitor_ids' => [$paused->id]])
        ->assertOk()
        ->assertJsonPath('data.skipped.0.id', $paused->id);
});

it('imports monitors from csv', function (): void {
    $csv = "name,url,interval_seconds,keyword,tags\nShop,https://shop.example.com,10,Welcome,prod|web\nBroken,not-a-url,300,,\n";

    ($this->api)()->postJson('/api/v1/monitors/import', ['source' => 'csv', 'content' => $csv])
        ->assertOk()
        ->assertJsonCount(1, 'data.created')
        ->assertJsonPath('data.skipped.0.row', 2)
        ->assertJsonPath('data.message', null)
        ->assertJsonPath('message', '1 monitor imported.');

    $shop = Monitor::query()->withoutOrganization()->where('name', 'Shop')->sole();
    expect($shop->interval_seconds)->toBe(30)->and($shop->keyword)->toBe('Welcome')->and($shop->tags)->toBe(['prod', 'web']);
});

it('imports monitors from uptimerobot', function (): void {
    // Ping monitors are imported where the server can ping.
    config(['monitoring.ping_binary' => '/bin/sh']);
    Http::fake(['api.uptimerobot.com/*' => Http::sequence()->push(['stat' => 'ok', 'monitors' => [
        ['friendly_name' => 'Site', 'url' => 'https://site.example.com', 'type' => 1, 'interval' => 300],
        ['friendly_name' => 'Keyword', 'url' => 'https://kw.example.com', 'type' => 2, 'interval' => 60, 'keyword_type' => 2, 'keyword_value' => 'OK'],
        ['friendly_name' => 'Postgres', 'url' => '203.0.113.5', 'type' => 4, 'port' => 5432, 'interval' => 120],
        ['friendly_name' => 'Ping', 'url' => '203.0.113.6', 'type' => 3, 'interval' => 60],
        ['friendly_name' => 'Heartbeat', 'type' => 5, 'interval' => 300],
    ]])->push(['stat' => 'fail'])]);

    ($this->api)()->postJson('/api/v1/monitors/import', ['source' => 'uptimerobot', 'api_key' => 'ur-key'])
        ->assertOk()
        ->assertJsonCount(4, 'data.created')
        ->assertJsonPath('data.skipped.0.name', 'Heartbeat');

    Http::assertSent(fn (Request $request) => $request['api_key'] === 'ur-key');
    expect(Monitor::query()->withoutOrganization()->where('name', 'Postgres')->sole())->type->value->toBe('tcp')->port->toBe(5432)
        ->and(Monitor::query()->withoutOrganization()->where('name', 'Ping')->sole())->type->value->toBe('ping')->host->toBe('203.0.113.6');

    ($this->api)()->postJson('/api/v1/monitors/import', ['source' => 'uptimerobot', 'api_key' => 'bad'])->assertUnprocessable();
});

it('reports monthly availability as json and csv', function (): void {
    $this->travelTo('2026-10-15 12:00:00');
    $monitor = Monitor::factory()->forOrganization($this->organization)->create(['name' => 'API', 'slo_target' => 99, 'created_at' => '2026-09-01']);
    MonitorCheck::factory()->count(3)->create(['monitor_id' => $monitor->id, 'organization_id' => $this->organization->id, 'status' => CheckStatus::UP, 'checked_at' => '2026-09-10 10:00:00']);
    MonitorCheck::factory()->create(['monitor_id' => $monitor->id, 'organization_id' => $this->organization->id, 'status' => CheckStatus::DOWN, 'checked_at' => '2026-09-10 10:05:00']);
    Incident::factory()->forMonitor($monitor)->create(['started_at' => '2026-09-10 10:05:00', 'resolved_at' => '2026-09-10 10:15:00']);

    ($this->api)()->getJson('/api/v1/reports/sla?month=2026-09')
        ->assertOk()
        ->assertJsonPath('data.monitors.0.uptime_percentage', 75)
        ->assertJsonPath('data.monitors.0.incidents', 1)
        ->assertJsonPath('data.monitors.0.downtime_seconds', 600)
        ->assertJsonPath('data.monitors.0.mttr_seconds', 600)
        ->assertJsonPath('data.monitors.0.slo_met', true);

    $csv = ($this->api)()->get('/api/v1/reports/sla?month=2026-09&format=csv')->assertOk()->streamedContent();
    expect($csv)->toContain('monitor,target,uptime_percentage')->toContain('API,');
});

it('e-mails the weekly report on monday mornings to organizations that asked for it', function (): void {
    Notification::fake();
    OrganizationSetting::factory()->create(['organization_id' => $this->organization->id, 'timezone' => 'UTC']);
    ($this->api)()->getJson('/api/v1/monitoring/settings')->assertJsonPath('data.weekly_report', false);
    ($this->api)(MonitoringFixtures::member($this->organization))->putJson('/api/v1/monitoring/settings', ['weekly_report' => true])->assertForbidden();
    ($this->api)()->putJson('/api/v1/monitoring/settings', ['weekly_report' => true])->assertOk()->assertJsonPath('data.weekly_report', true);
    Monitor::factory()->forOrganization($this->organization)->create(['name' => 'API']);

    $this->travelTo('2026-10-26 08:10:00'); // a Monday
    $this->artisan('monitors:weekly-reports')->expectsOutput('Sent 1 weekly report(s).');
    $this->artisan('monitors:weekly-reports')->expectsOutput('Sent 0 weekly report(s).');

    Notification::assertSentTo($this->owner, WeeklyReportNotification::class, fn ($notification, $channels, $notifiable) => $notification->toMail($notifiable)->subject === 'Weekly uptime report: '.$this->organization->name);

    $this->travelTo('2026-10-27 08:10:00');
    $this->artisan('monitors:weekly-reports')->expectsOutput('Sent 0 weekly report(s).');
});
