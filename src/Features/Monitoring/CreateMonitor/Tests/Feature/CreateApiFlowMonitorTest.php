<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function apiFlowPayload(array $overrides = []): array
{
    return [
        'name' => 'Login and profile',
        'type' => 'api_flow',
        'timeout_seconds' => 30,
        'steps' => [
            [
                'name' => 'Login',
                'method' => 'POST',
                'url' => 'https://api.example.com/login',
                'headers' => ['Content-Type' => 'application/json', 'X-Api-Key' => 'secret-token'],
                'body' => '{"password":"body-secret"}',
                'extract' => [
                    ['name' => 'token', 'from' => 'json', 'path' => '$.token'],
                ],
                'assertions' => [],
                'expected_status' => 200,
            ],
            [
                'name' => 'Get profile',
                'method' => 'GET',
                'url' => 'https://api.example.com/profile',
                'headers' => ['Authorization' => 'Bearer {{token}}'],
                'body' => null,
                'extract' => null,
                'assertions' => [],
                'expected_status' => 200,
            ],
        ],
        ...$overrides,
    ];
}

beforeEach(function (): void {
    [$this->owner, $this->organization] = MonitoringFixtures::organization('pro-monthly');
    $this->api = fn () => $this->actingAs($this->owner, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id);
});

it('creates an encrypted api flow monitor on a Pro plan', function (): void {
    $response = ($this->api)()->postJson('/api/v1/monitors', apiFlowPayload(['degraded_threshold_ms' => 1500]))
        ->assertCreated()
        ->assertJsonPath('data.type', 'api_flow')
        ->assertJsonPath('data.degraded_threshold_ms', 1500)
        ->assertJsonPath('data.steps.0.name', 'Login')
        ->assertJsonPath('data.steps.0.extract.0', ['name' => 'token', 'from' => 'json', 'path' => '$.token']);

    $monitor = Monitor::query()->withoutOrganization()->findOrFail($response->json('data.id'));
    $stored = DB::table('monitors')->where('id', $monitor->id)->value('steps');

    expect($monitor->steps)->toHaveCount(2)
        ->and($monitor->steps[0]['headers']['X-Api-Key'])->toBe('secret-token')
        ->and($stored)->not->toContain('secret-token')
        ->and($stored)->not->toContain('body-secret');
});

it('requires a Pro plan to create an api flow monitor', function (): void {
    $this->organization->subscriptions()->delete();
    MonitoringFixtures::subscribe($this->organization, 'free');

    ($this->api)()->postJson('/api/v1/monitors', apiFlowPayload())
        ->assertStatus(403)
        ->assertJsonPath('upgrade_required', true)
        ->assertJsonPath('message', 'Multi-step API checks are not included in your plan.');

    expect(Monitor::query()->withoutOrganization()->count())->toBe(0);
});

it('rejects more than ten steps', function (): void {
    $steps = collect(range(1, 11))->map(fn (int $number) => [
        'name' => "Step {$number}",
        'method' => 'GET',
        'url' => "https://api.example.com/step-{$number}",
    ])->all();

    ($this->api)()->postJson('/api/v1/monitors', apiFlowPayload(['steps' => $steps]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('steps');
});

it('rejects variables in the URL scheme or host', function (string $url): void {
    ($this->api)()->postJson('/api/v1/monitors', apiFlowPayload([
        'steps' => [
            ['name' => 'Dynamic host', 'method' => 'GET', 'url' => $url],
        ],
    ]))->assertUnprocessable()->assertJsonValidationErrors('steps.0.url');
})->with([
    'https://{{host}}/profile',
]);

it('requires a property for json and header assertions', function (): void {
    ($this->api)()->postJson('/api/v1/monitors', apiFlowPayload([
        'steps' => [
            [
                'name' => 'Check response',
                'method' => 'GET',
                'url' => 'https://api.example.com/health',
                'assertions' => [
                    ['source' => 'json', 'comparison' => 'equals', 'target' => 'ok'],
                ],
            ],
        ],
    ]))->assertUnprocessable()->assertJsonValidationErrors('steps.0.assertions.0.property');
});

it('allows variables in the URL path and query', function (): void {
    ($this->api)()->postJson('/api/v1/monitors', apiFlowPayload([
        'steps' => [
            [
                'name' => 'Login',
                'method' => 'POST',
                'url' => 'https://api.example.com/login',
                'extract' => [['name' => 'id', 'from' => 'json', 'path' => '$.id']],
            ],
            [
                'name' => 'Get profile',
                'method' => 'GET',
                'url' => 'https://api.example.com/users/{{id}}?active=true',
            ],
        ],
    ]))->assertCreated();
});
