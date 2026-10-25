<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Support\CheckResult;
use Features\Monitoring\Shared\Support\MonitorStatusRecorder;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPageSubscriber;
use Features\StatusPage\Shared\Notifications\StatusPageUpdateMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Http;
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

it('pages through the incident history', function (): void {
    foreach (range(1, 25) as $day) {
        Incident::factory()->forMonitor($this->monitor)->create([
            'started_at' => now()->subDays($day), 'resolved_at' => now()->subDays($day)->addMinutes(10), 'status' => 'resolved', 'title' => "Outage {$day}",
        ]);
    }
    Incident::factory()->create(['title' => 'Someone else']);

    $this->getJson('/api/v1/public/status-pages/acme/history')
        ->assertOk()
        ->assertJsonCount(20, 'data.incidents')
        ->assertJsonPath('data.incidents.0.title', 'Outage 1')
        ->assertJsonPath('data.incidents.0.monitor', 'API')
        ->assertJsonPath('data.language', 'en')
        ->assertJsonPath('meta.total', 25)
        ->assertJsonPath('meta.last_page', 2);

    $this->getJson('/api/v1/public/status-pages/acme/history?page=2')->assertJsonCount(5, 'data.incidents');

    $this->page->forceFill(['password' => 'secret-pass'])->save();
    $this->getJson('/api/v1/public/status-pages/acme/history')->assertUnauthorized();
});

it('writes the page in its own language', function (): void {
    $this->getJson('/api/v1/public/status-pages/acme')->assertJsonPath('data.language', 'en');

    ($this->api)()->putJson("/api/v1/status-pages/{$this->page->id}", ['language' => 'tr'])->assertOk()->assertJsonPath('data.language', 'tr');
    ($this->api)()->putJson("/api/v1/status-pages/{$this->page->id}", ['language' => 'xx'])->assertUnprocessable();
    $this->getJson('/api/v1/public/status-pages/acme')->assertJsonPath('data.language', 'tr');

    Notification::fake();
    StatusPageSubscriber::query()->create(['status_page_id' => $this->page->id, 'email' => 'v@example.com', 'token' => str_repeat('a', 40), 'confirmed_at' => now()]);
    app(MonitorStatusRecorder::class)->record($this->monitor, CheckResult::down('Timeout'));

    Notification::assertSentTo(new AnonymousNotifiable, StatusPageUpdateMail::class, fn ($notification) => $notification->locale === 'tr');
});

it('posts updates to slack and webhook subscribers', function (): void {
    Http::fake(['*' => Http::response('ok')]);

    $this->postJson('/api/v1/public/status-pages/acme/subscribers', ['channel' => 'slack', 'webhook_url' => 'https://hooks.slack.com/services/T/B/x'])
        ->assertCreated();
    $this->postJson('/api/v1/public/status-pages/acme/subscribers', ['channel' => 'webhook', 'webhook_url' => 'https://ops.example.com/status'])
        ->assertCreated();
    // The same URL again is the same subscription.
    $this->postJson('/api/v1/public/status-pages/acme/subscribers', ['channel' => 'webhook', 'webhook_url' => 'https://ops.example.com/status'])
        ->assertCreated();

    expect(StatusPageSubscriber::query()->count())->toBe(2)
        ->and(StatusPageSubscriber::query()->whereNull('confirmed_at')->count())->toBe(0);

    app(MonitorStatusRecorder::class)->record($this->monitor, CheckResult::down('Timeout'));

    Http::assertSent(fn (Request $request) => $request->url() === 'https://hooks.slack.com/services/T/B/x'
        && str_contains($request['text'], '*[Acme] API is having issues*'));
    Http::assertSent(fn (Request $request) => $request->url() === 'https://ops.example.com/status'
        && $request['event'] === 'status_page.update'
        && $request['subject'] === 'API is having issues'
        && str_contains($request['unsubscribe_url'], '/status/acme/subscriptions/'));

    ($this->api)()->getJson("/api/v1/status-pages/{$this->page->id}/subscribers")
        ->assertJsonPath('data.0.webhook_url', fn (string $url) => in_array($url, ['https://hooks.slack.com/…', 'https://ops.example.com/…'], true));
});

it('validates webhook subscriptions', function (): void {
    $this->postJson('/api/v1/public/status-pages/acme/subscribers', ['channel' => 'slack', 'webhook_url' => 'https://example.com/hook'])
        ->assertUnprocessable()->assertJsonValidationErrors('webhook_url');
    $this->postJson('/api/v1/public/status-pages/acme/subscribers', ['channel' => 'webhook', 'webhook_url' => 'http://ops.example.com/status'])
        ->assertUnprocessable()->assertJsonValidationErrors('webhook_url');
    $this->postJson('/api/v1/public/status-pages/acme/subscribers', ['channel' => 'webhook', 'webhook_url' => 'https://127.0.0.1/status'])
        ->assertUnprocessable()->assertJsonValidationErrors('webhook_url');
    $this->postJson('/api/v1/public/status-pages/acme/subscribers', ['channel' => 'sms'])
        ->assertUnprocessable()->assertJsonValidationErrors('channel');
});
