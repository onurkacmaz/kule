<?php

use App\Models\Organization;
use Features\Audit\Infrastructure\Eloquent\Models\AuditLog;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Jobs\CheckMonitorJob;
use Features\Monitoring\Shared\Support\BrowserRunnerClient;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Features\Subscription\Infrastructure\Eloquent\Models\Plan;
use Features\Subscription\Infrastructure\Eloquent\Models\Subscription;
use Features\Subscription\Shared\Events\SubscriptionUpdated;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * A browser monitor's steps, as the API accepts them.
 *
 * @param  array<string, mixed>  $overrides
 * @return list<array<string, mixed>>
 */
function browserSteps(array $overrides = []): array
{
    return [
        ['type' => 'goto', 'name' => 'Open', 'url' => 'https://shop.example.com'],
        ['type' => 'fill', 'name' => 'E-mail', 'selector' => '#email', 'value' => 'alice@example.com'],
        ['type' => 'click', 'name' => 'Click Pay', 'selector' => '#pay'],
        ['type' => 'expect_text', 'text' => 'Order confirmed'],
        ...array_values($overrides),
    ];
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function browserPayload(array $overrides = []): array
{
    return [
        'name' => 'Checkout flow',
        'type' => 'browser',
        'browser_steps' => browserSteps(),
        'interval_seconds' => 300,
        ...$overrides,
    ];
}

beforeEach(function (): void {
    config(['monitoring.browser.url' => 'http://runner.test', 'monitoring.browser.token' => 'shared-secret']);

    [$this->owner, $this->organization] = MonitoringFixtures::organization('pro-monthly');
    $this->api = fn () => $this->actingAs($this->owner, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id);
});

it('creates browser monitors on plans that include them', function (): void {
    $response = ($this->api)()->postJson('/api/v1/monitors', browserPayload());

    $response->assertCreated()
        ->assertJsonPath('data.type', 'browser')
        ->assertJsonPath('data.url', null);

    $monitor = Monitor::query()->withoutOrganization()->findOrFail($response->json('data.id'));

    // Steps are kept encrypted, secret fill values included, and the secret
    // values are never given back.
    expect($monitor->browser_steps)->toBe(browserSteps())
        ->and($response->json('data.browser_steps'))->toBe([
            ['type' => 'goto', 'name' => 'Open', 'url' => 'https://shop.example.com'],
            ['type' => 'fill', 'name' => 'E-mail', 'selector' => '#email', 'value' => 'alice@example.com'],
            ['type' => 'click', 'name' => 'Click Pay', 'selector' => '#pay'],
            ['type' => 'expect_text', 'text' => 'Order confirmed'],
        ]);
});

it('never shows the value of a secret fill step back', function (): void {
    $response = ($this->api)()->postJson('/api/v1/monitors', browserPayload([
        'browser_steps' => [
            ['type' => 'goto', 'url' => 'https://shop.example.com/login'],
            ['type' => 'fill', 'name' => 'Password', 'selector' => '#password', 'value' => 'hunter2', 'secret' => true],
        ],
    ]));

    $response->assertCreated();

    expect($response->json('data.browser_steps.1'))->toBe([
        'type' => 'fill',
        'name' => 'Password',
        'selector' => '#password',
        'secret' => true,
    ]);
});

it('updates the steps of a browser monitor', function (): void {
    $monitor = Monitor::factory()->forOrganization($this->organization)->create(['type' => 'browser', 'browser_steps' => browserSteps()]);

    ($this->api)()->putJson("/api/v1/monitors/{$monitor->id}", [
        'browser_steps' => [['type' => 'goto', 'url' => 'https://shop.example.com/pricing']],
    ])->assertOk();

    expect($monitor->fresh()->browser_steps)->toBe([['type' => 'goto', 'url' => 'https://shop.example.com/pricing']]);
});

it('requires the pro plan', function (): void {
    [$owner, $organization] = MonitoringFixtures::organization('free');

    $this->actingAs($owner, 'sanctum')
        ->withHeader('X-Organization-Id', $organization->id)
        ->postJson('/api/v1/monitors', browserPayload())
        ->assertStatus(402)
        ->assertJsonPath('upgrade_required', true);

    expect(Monitor::query()->withoutOrganization()->where('type', 'browser')->count())->toBe(0);
});

it('stops at the browser monitor limit of the plan', function (): void {
    Monitor::factory()->count(3)->forOrganization($this->organization)->create(['type' => 'browser', 'browser_steps' => browserSteps()]);

    ($this->api)()->postJson('/api/v1/monitors', browserPayload(['name' => 'Fourth']))
        ->assertStatus(429)
        ->assertJsonPath('resource', 'browser_monitors')
        ->assertJsonPath('current', 3)
        ->assertJsonPath('limit', 3)
        ->assertJsonPath('upgrade_required', true);
});

it('never accepts intervals under five minutes', function (): void {
    ($this->api)()->postJson('/api/v1/monitors', browserPayload(['interval_seconds' => 60]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['interval_seconds' => 'Your plan allows checks every 300 seconds at most.']);
});

it('rejects step types that are not part of the vocabulary', function (): void {
    ($this->api)()->postJson('/api/v1/monitors', browserPayload([
        'browser_steps' => [
            ['type' => 'goto', 'url' => 'https://shop.example.com'],
            ['type' => 'eval', 'code' => 'require("child_process").exec("rm -rf /")'],
        ],
    ]))->assertUnprocessable()->assertJsonValidationErrors(['browser_steps.1.type']);
});

it('validates the fields each step type needs', function (): void {
    ($this->api)()->postJson('/api/v1/monitors', browserPayload([
        'browser_steps' => [
            ['type' => 'goto'],
            ['type' => 'click'],
            ['type' => 'fill', 'selector' => '#email'],
            ['type' => 'press'],
            ['type' => 'wait_for_text'],
            ['type' => 'expect_text'],
            ['type' => 'expect_url'],
        ],
    ]))->assertUnprocessable()->assertJsonValidationErrors([
        'browser_steps.0.url',
        'browser_steps.1.selector',
        'browser_steps.2.value',
        'browser_steps.3.key',
        'browser_steps.4.text',
        'browser_steps.5.text',
        'browser_steps.6.url',
    ]);
});

it('caps the step list at fifteen steps', function (): void {
    ($this->api)()->postJson('/api/v1/monitors', browserPayload([
        'browser_steps' => array_fill(0, 16, ['type' => 'goto', 'url' => 'https://shop.example.com']),
    ]))->assertUnprocessable()->assertJsonValidationErrors(['browser_steps']);
});

it('refuses step urls that point to private networks', function (): void {
    ($this->api)()->postJson('/api/v1/monitors', browserPayload([
        'browser_steps' => [['type' => 'goto', 'url' => 'http://169.254.169.254/latest/meta-data']],
    ]))->assertUnprocessable()->assertJsonValidationErrors(['browser_steps.0.url']);
});

it('hides the type when the runner is not configured', function (): void {
    config(['monitoring.browser.url' => '']);

    expect(BrowserRunnerClient::available())->toBeFalse();

    ($this->api)()->postJson('/api/v1/monitors', browserPayload())
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['type']);

    $usage = ($this->api)()->getJson('/api/v1/monitoring/usage')->assertOk();

    $usage->assertJsonPath('data.browser_available', false);
    expect(collect($usage->json('data.available_types')))->not->toContain('browser');
});

it('reports the browser availability and quota in the usage', function (): void {
    $usage = ($this->api)()->getJson('/api/v1/monitoring/usage')->assertOk();

    $usage->assertJsonPath('data.browser_available', true)
        ->assertJsonPath('data.browser_monitors', ['current' => 0, 'limit' => 3, 'remaining' => 3]);

    expect(collect($usage->json('data.available_types')))->toContain('browser');
});

it('queues browser checks on their own queue', function (): void {
    Queue::fake();

    $organization = Organization::factory()->create();
    $browser = Monitor::factory()->forOrganization($organization)->due()->create(['type' => 'browser', 'browser_steps' => browserSteps()]);
    $http = Monitor::factory()->forOrganization($organization)->due()->create();

    $this->artisan('monitors:dispatch')->assertSuccessful();

    Queue::assertPushed(CheckMonitorJob::class, fn (CheckMonitorJob $job) => $job->monitorId === $browser->id
        && $job->queue === 'checks-browser'
        && $job->region === null);
    Queue::assertPushed(CheckMonitorJob::class, fn (CheckMonitorJob $job) => $job->monitorId === $http->id
        && $job->queue === null);
});

it('pauses browser monitors when a downgrade drops the feature', function (): void {
    $browser = Monitor::factory()->forOrganization($this->organization)->create(['type' => 'browser', 'browser_steps' => browserSteps()]);
    $http = Monitor::factory()->forOrganization($this->organization)->create();

    $subscription = Subscription::query()->where('organization_id', $this->organization->id)->sole();
    $subscription->forceFill(['plan_id' => Plan::query()->where('slug', 'free')->value('id')])->save();
    event(new SubscriptionUpdated($subscription->fresh('plan')));

    expect($browser->fresh()->is_paused)->toBeTrue()
        ->and($http->fresh()->is_paused)->toBeFalse()
        ->and(AuditLog::query()->where('event', 'monitor.paused_by_plan')->where('auditable_id', $browser->id)->exists())->toBeTrue();

    // And resuming it asks for the plan back.
    ($this->api)()->postJson("/api/v1/monitors/{$browser->id}/resume")
        ->assertStatus(402)
        ->assertJsonPath('message', 'Browser monitors are not included in your plan.');
});

it('raises browser intervals below five minutes on a downgrade', function (): void {
    // Pro plans allow 30 s, but browser checks never run faster than 300 s.
    $browser = Monitor::factory()->forOrganization($this->organization)->create(['type' => 'browser', 'browser_steps' => browserSteps(), 'interval_seconds' => 30]);

    $subscription = Subscription::query()->where('organization_id', $this->organization->id)->sole();
    $subscription->forceFill(['plan_id' => Plan::query()->where('slug', 'free')->value('id')])->save();
    event(new SubscriptionUpdated($subscription->fresh('plan')));

    expect($browser->fresh()->interval_seconds)->toBe(300);
});
