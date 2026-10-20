<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    [$this->owner, $this->organization] = MonitoringFixtures::organization();
    $this->member = MonitoringFixtures::member($this->organization);
    $this->api = fn () => $this->actingAs($this->member, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id);
});

it('lists the organization monitors to every member', function (): void {
    Monitor::factory()->forOrganization($this->organization)->create(['name' => 'B API']);
    Monitor::factory()->forOrganization($this->organization)->create(['name' => 'A Website']);
    Monitor::factory()->create(['name' => 'Someone else']);

    ($this->api)()->getJson('/api/v1/monitors')
        ->assertOk()
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('data.0.name', 'A Website')
        ->assertJsonPath('data.1.name', 'B API');
});

it('filters monitors', function (): void {
    Monitor::factory()->forOrganization($this->organization)->up()->create(['name' => 'Website', 'url' => 'https://shop.example.com']);
    Monitor::factory()->forOrganization($this->organization)->down()->create(['name' => 'API']);
    Monitor::factory()->forOrganization($this->organization)->heartbeat()->paused()->create(['name' => 'Backups']);

    expect(($this->api)()->getJson('/api/v1/monitors?status=down')->json('data.*.name'))->toBe(['API'])
        ->and(($this->api)()->getJson('/api/v1/monitors?type=heartbeat')->json('data.*.name'))->toBe(['Backups'])
        ->and(($this->api)()->getJson('/api/v1/monitors?paused=1')->json('data.*.name'))->toBe(['Backups'])
        ->and(($this->api)()->getJson('/api/v1/monitors?paused=0')->json('data.*.name'))->toBe(['API', 'Website'])
        ->and(($this->api)()->getJson('/api/v1/monitors?search=shop')->json('data.*.name'))->toBe(['Website'])
        ->and(($this->api)()->getJson('/api/v1/monitors?search=100%25')->json('data'))->toBe([]);

    ($this->api)()->getJson('/api/v1/monitors?status=broken')->assertUnprocessable()->assertJsonValidationErrors('status');
});

it('paginates', function (): void {
    Monitor::factory()->count(3)->forOrganization($this->organization)->create();

    ($this->api)()->getJson('/api/v1/monitors?per_page=2&page=2')
        ->assertOk()
        ->assertJsonPath('meta.per_page', 2)
        ->assertJsonPath('meta.current_page', 2)
        ->assertJsonCount(1, 'data');
});
