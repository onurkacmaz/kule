<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\MonitorCheck;
use Features\Monitoring\Shared\Support\CheckResult;
use Features\Monitoring\Shared\Support\MonitorStatusRecorder;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    [$this->owner, $this->organization] = MonitoringFixtures::organization();
    $this->api = fn () => $this->actingAs($this->owner, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id);
});

it('saves request options and never shows credentials back', function (): void {
    $id = ($this->api)()->postJson('/api/v1/monitors', [
        'name' => 'API',
        'url' => 'https://api.example.com',
        'method' => 'PATCH',
        'request_headers' => ['Accept' => 'application/json'],
        'request_body' => '{}',
        'request_auth' => ['type' => 'basic', 'username' => 'ops', 'password' => 's3cret'],
        'follow_redirects' => true,
        'assertions' => [['source' => 'json', 'property' => '$.status', 'comparison' => 'equals', 'target' => 'ok']],
    ])->assertCreated()
        ->assertJsonPath('data.method', 'PATCH')
        ->assertJsonPath('data.request_headers', ['Accept' => 'application/json'])
        ->assertJsonPath('data.request_auth', ['type' => 'basic', 'username' => 'ops'])
        ->assertJsonPath('data.follow_redirects', true)
        ->assertJsonPath('data.assertions.0.target', 'ok')
        ->json('data.id');

    expect(DB::table('monitors')->where('id', $id)->value('request_auth'))->not->toContain('s3cret');

    // Keeping the kind of authentication keeps its password.
    ($this->api)()->putJson("/api/v1/monitors/{$id}", ['request_auth' => ['type' => 'basic', 'username' => 'admin']])->assertOk();
    expect(Monitor::query()->withoutOrganization()->find($id)->request_auth)->toBe(['type' => 'basic', 'username' => 'admin', 'password' => 's3cret']);

    ($this->api)()->putJson("/api/v1/monitors/{$id}", ['request_auth' => null])->assertOk()->assertJsonPath('data.request_auth', null);
});

it('validates request options', function (): void {
    ($this->api)()->postJson('/api/v1/monitors', [
        'name' => 'API',
        'url' => 'https://api.example.com',
        'method' => 'DELETE',
        'request_headers' => ['Host' => 'evil.example.com'],
        'request_auth' => ['type' => 'digest'],
        'assertions' => [
            ['source' => 'json', 'comparison' => 'equals', 'target' => 'ok'],
            ['source' => 'body', 'comparison' => 'matches', 'target' => '(unclosed'],
        ],
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['method', 'request_headers', 'request_auth.type', 'assertions.0.property', 'assertions.1.target']);
});

it('keeps the response of failed checks', function (): void {
    $monitor = Monitor::factory()->forOrganization($this->organization)->create();

    app(MonitorStatusRecorder::class)->record($monitor, CheckResult::down('Unexpected HTTP status 500.', 500, 20)->withResponse(['Server' => 'nginx'], 'Internal error'));

    expect(MonitorCheck::query()->withoutOrganization()->sole()->response_body)->toBe('Internal error');

    ($this->api)()->getJson("/api/v1/monitors/{$monitor->id}/checks")
        ->assertJsonPath('data.0.response', ['headers' => ['Server' => 'nginx'], 'body' => 'Internal error']);
});
