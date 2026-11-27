<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    [$this->owner, $this->organization] = MonitoringFixtures::organization();
    $this->api = fn () => $this->actingAs($this->owner, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id);
});

it('creates smtp monitor', function (): void {
    $response = ($this->api)()->postJson('/api/v1/monitors', [
        'name' => 'Mail server',
        'type' => 'smtp',
        'host' => '203.0.113.25',
    ])->assertCreated()
        ->assertJsonPath('data.type', 'smtp');

    $monitor = Monitor::query()->withoutOrganization()->findOrFail($response->json('data.id'));

    expect($monitor->host)->toBe('203.0.113.25')
        ->and($monitor->port)->toBe(25)
        ->and($monitor->smtp_security)->toBe('starttls')
        ->and($monitor->url)->toBeNull();
});

it('udp payload must be hex', function (string $payload): void {
    ($this->api)()->postJson('/api/v1/monitors', [
        'name' => 'UDP service',
        'type' => 'udp',
        'host' => '203.0.113.53',
        'port' => 5353,
        'udp_payload' => $payload,
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['udp_payload']);
})->with(['not-hex', 'abc']);

it('private host is rejected for each type', function (string $type): void {
    ($this->api)()->postJson('/api/v1/monitors', [
        'name' => 'Internal service',
        'type' => $type,
        'host' => '127.0.0.1',
        'port' => 50051,
        'smtp_security' => 'starttls',
        'grpc_tls' => true,
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['host']);
})->with(['smtp', 'udp', 'grpc']);

it('grpc service is optional', function (): void {
    $response = ($this->api)()->postJson('/api/v1/monitors', [
        'name' => 'gRPC service',
        'type' => 'grpc',
        'host' => '203.0.113.51',
        'port' => 50051,
    ])->assertCreated()
        ->assertJsonPath('data.type', 'grpc');

    $monitor = Monitor::query()->withoutOrganization()->findOrFail($response->json('data.id'));

    expect($monitor->grpc_service)->toBeNull()
        ->and($monitor->grpc_tls)->toBeTrue();
});
