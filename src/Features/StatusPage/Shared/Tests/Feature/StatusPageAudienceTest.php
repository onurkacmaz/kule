<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Support\CheckResult;
use Features\Monitoring\Shared\Support\MonitorStatusRecorder;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPageSubscriber;
use Features\StatusPage\Shared\Notifications\StatusPageSubscriptionConfirmation;
use Features\StatusPage\Shared\Notifications\StatusPageUpdateMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    [$this->owner, $this->organization] = MonitoringFixtures::organization('pro-monthly');
    $this->monitor = Monitor::factory()->forOrganization($this->organization)->up()->create(['name' => 'API', 'failure_threshold' => 1]);
    $this->page = StatusPage::factory()->forOrganization($this->organization)->create(['slug' => 'acme', 'title' => 'Acme']);
    $this->page->monitors()->attach($this->monitor, ['sort_order' => 0]);
    $this->api = fn () => $this->actingAs($this->owner, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id);
});

it('groups monitors on status pages', function (): void {
    $db = Monitor::factory()->forOrganization($this->organization)->up()->create(['name' => 'Database']);

    ($this->api)()->putJson("/api/v1/status-pages/{$this->page->id}", [
        'groups' => [['name' => 'Backend', 'monitor_ids' => [$db->id, $this->monitor->id]], ['name' => null, 'monitor_ids' => []]],
    ])->assertOk()
        ->assertJsonPath('data.monitors.0.name', 'Database')
        ->assertJsonPath('data.monitors.0.group', 'Backend');

    $this->getJson('/api/v1/public/status-pages/acme')
        ->assertJsonPath('data.monitors.0.group', 'Backend')
        ->assertJsonPath('data.monitors.1.name', 'API');

    ($this->api)()->putJson("/api/v1/status-pages/{$this->page->id}", ['groups' => [['name' => 'A', 'monitor_ids' => [$db->id]]], 'monitor_ids' => [$db->id]])->assertUnprocessable();
});

it('protects status pages with a password', function (): void {
    ($this->api)()->putJson("/api/v1/status-pages/{$this->page->id}", ['password' => 'open-sesame'])->assertOk()->assertJsonPath('data.is_private', true);

    $this->getJson('/api/v1/public/status-pages/acme')
        ->assertUnauthorized()
        ->assertJsonPath('password_required', true)
        ->assertJsonPath('title', 'Acme');

    $this->postJson('/api/v1/public/status-pages/acme/unlock', ['password' => 'wrong'])->assertUnprocessable();
    $token = $this->postJson('/api/v1/public/status-pages/acme/unlock', ['password' => 'open-sesame'])->assertOk()->json('data.token');

    $this->withHeader('X-Status-Page-Token', $token)->getJson('/api/v1/public/status-pages/acme')->assertOk()->assertJsonPath('data.title', 'Acme');
    $this->get('/api/v1/public/status-pages/acme/badge.svg')->assertNotFound();

    // A new password locks out the earlier token.
    ($this->api)()->putJson("/api/v1/status-pages/{$this->page->id}", ['password' => 'another-one'])->assertOk();
    $this->withHeader('X-Status-Page-Token', $token)->getJson('/api/v1/public/status-pages/acme')->assertUnauthorized();

    ($this->api)()->putJson("/api/v1/status-pages/{$this->page->id}", ['password' => null])->assertOk()->assertJsonPath('data.is_private', false);
    $this->getJson('/api/v1/public/status-pages/acme')->assertOk();
});

it('keeps password protection for paid plans', function (): void {
    $this->organization->subscriptions()->delete();
    MonitoringFixtures::subscribe($this->organization, 'free');

    ($this->api)()->putJson("/api/v1/status-pages/{$this->page->id}", ['password' => 'open-sesame'])->assertStatus(402);
});

it('subscribes visitors with a confirmation and e-mails them', function (): void {
    Notification::fake();

    $this->postJson('/api/v1/public/status-pages/acme/subscribers', ['email' => 'Visitor@Example.com'])->assertAccepted();

    $subscriber = StatusPageSubscriber::query()->sole();
    expect($subscriber->email)->toBe('visitor@example.com')->and($subscriber->confirmed_at)->toBeNull();
    Notification::assertSentTo(new AnonymousNotifiable, StatusPageSubscriptionConfirmation::class, fn ($notification, $channels, $notifiable) => str_contains($notification->toMail($notifiable)->actionUrl, "/status/acme/subscriptions/{$subscriber->token}/confirm"));

    // Unconfirmed subscribers get nothing.
    app(MonitorStatusRecorder::class)->record($this->monitor, CheckResult::down('Timeout'));
    Notification::assertNotSentTo(new AnonymousNotifiable, StatusPageUpdateMail::class);

    $this->postJson("/api/v1/public/status-page-subscriptions/{$subscriber->token}/confirm")->assertOk()->assertJsonPath('data.status_page', 'Acme');

    app(MonitorStatusRecorder::class)->record($this->monitor, CheckResult::up());
    $incident = Incident::query()->withoutOrganization()->sole();
    ($this->api)()->postJson("/api/v1/incidents/{$incident->id}/updates", ['status' => 'resolved', 'message' => 'Fixed the load balancer.'])->assertCreated();

    $subjects = collect(Notification::sent(new AnonymousNotifiable, StatusPageUpdateMail::class))->map(fn ($notification) => $notification->subject)->all();
    expect($subjects)->toBe(['Resolved: API', 'API: Resolved']);

    $this->deleteJson("/api/v1/public/status-page-subscriptions/{$subscriber->token}")->assertNoContent();
    expect(StatusPageSubscriber::query()->count())->toBe(0);
});

it('announces maintenance to subscribers', function (): void {
    Notification::fake();
    StatusPageSubscriber::query()->create(['status_page_id' => $this->page->id, 'email' => 'v@example.com', 'token' => str_repeat('a', 40), 'confirmed_at' => now()]);

    ($this->api)()->postJson('/api/v1/maintenance-windows', [
        'title' => 'Database upgrade', 'starts_at' => now()->addDay()->toIso8601String(), 'ends_at' => now()->addDay()->addHour()->toIso8601String(),
        'monitor_ids' => [$this->monitor->id],
    ])->assertCreated();

    Notification::assertSentTo(new AnonymousNotifiable, StatusPageUpdateMail::class, fn ($notification) => $notification->subject === 'Scheduled maintenance: Database upgrade');
});

it('lists and removes subscribers', function (): void {
    $subscriber = StatusPageSubscriber::query()->create(['status_page_id' => $this->page->id, 'email' => 'v@example.com', 'token' => str_repeat('b', 40)]);

    ($this->api)()->getJson("/api/v1/status-pages/{$this->page->id}/subscribers")->assertOk()->assertJsonPath('data.0.email', 'v@example.com')->assertJsonMissingPath('data.0.token');
    ($this->api)()->getJson("/api/v1/status-pages/{$this->page->id}")->assertJsonPath('data.subscribers_count', 1);
    ($this->api)()->deleteJson("/api/v1/status-pages/{$this->page->id}/subscribers/{$subscriber->id}")->assertNoContent();
});

it('refuses subscriptions on plans without them', function (): void {
    $this->organization->subscriptions()->delete();
    MonitoringFixtures::subscribe($this->organization, 'free');

    $this->postJson('/api/v1/public/status-pages/acme/subscribers', ['email' => 'v@example.com'])->assertNotFound();
    $this->getJson('/api/v1/public/status-pages/acme')->assertJsonPath('data.subscriptions_enabled', false);
});

it('renders badges', function (): void {
    $this->get('/api/v1/public/status-pages/acme/badge.svg')
        ->assertOk()
        ->assertHeader('Content-Type', 'image/svg+xml; charset=utf-8')
        ->assertSee('Acme: operational', false);

    $this->get("/api/v1/public/status-pages/acme/badge.svg?monitor={$this->monitor->id}&metric=uptime&label=uptime")
        ->assertOk()->assertSee('uptime: no data', false);

    $this->get('/api/v1/public/status-pages/acme/badge.svg?monitor='.Monitor::factory()->create()->id)->assertNotFound();
});
