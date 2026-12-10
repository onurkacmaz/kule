<?php

use App\Models\OrganizationSetting;
use Carbon\Carbon;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\MonitorCheck;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

it('lists the monitors whose certificate or domain expires within the given days, the expired included', function (): void {
    $this->travelTo('2026-12-10 12:00:00');
    $create = fn (string $name, array $attributes) => Monitor::factory()->forOrganization($this->organization)->create(['name' => $name, ...$attributes]);
    $create('Certificate soon', ['certificate_expires_at' => now()->addDays(10)]);
    $create('Domain soon', ['domain_expires_at' => now()->addDays(40)]);
    $create('Expired', ['certificate_expires_at' => now()->subDays(2)]);
    $create('Far off', ['certificate_expires_at' => now()->addDays(200), 'domain_expires_at' => now()->addDays(300)]);
    $create('Never checked', []);
    Monitor::factory()->create(['name' => 'Someone else', 'certificate_expires_at' => now()->addDay()]);

    expect(($this->api)()->getJson('/api/v1/monitors?expiring_within=30')->json('data.*.name'))->toBe(['Certificate soon', 'Expired'])
        ->and(($this->api)()->getJson('/api/v1/monitors?expiring_within=120')->json('data.*.name'))->toBe(['Certificate soon', 'Domain soon', 'Expired']);

    ($this->api)()->getJson('/api/v1/monitors?expiring_within=0')->assertUnprocessable()->assertJsonValidationErrors('expiring_within');
    ($this->api)()->getJson('/api/v1/monitors?expiring_within=121')->assertUnprocessable()->assertJsonValidationErrors('expiring_within');
});

it('paginates', function (): void {
    Monitor::factory()->count(3)->forOrganization($this->organization)->create();

    ($this->api)()->getJson('/api/v1/monitors?per_page=2&page=2')
        ->assertOk()
        ->assertJsonPath('meta.per_page', 2)
        ->assertJsonPath('meta.current_page', 2)
        ->assertJsonCount(1, 'data');
});

it('leaves uptime out unless it is asked for', function (): void {
    Monitor::factory()->forOrganization($this->organization)->create();

    expect(($this->api)()->getJson('/api/v1/monitors')->json('data.0'))->not->toHaveKey('uptime');

    ($this->api)()->getJson('/api/v1/monitors?include=everything')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('include');
});

it('includes 30 days of uptime per monitor in the organization timezone', function (): void {
    // 2026-10-20 00:10 in Kolkata (UTC+5:30) is 2026-10-19 18:40 UTC.
    $this->travelTo(Carbon::parse('2026-10-20 12:00:00', 'UTC'));
    OrganizationSetting::factory()->create(['organization_id' => $this->organization->id, 'timezone' => 'Asia/Kolkata', 'feature_flags' => null]);

    $website = Monitor::factory()->forOrganization($this->organization)->create(['name' => 'A Website']);
    $api = Monitor::factory()->forOrganization($this->organization)->create(['name' => 'B API']);

    MonitorCheck::factory()->forMonitor($website)->create(['checked_at' => Carbon::parse('2026-10-19 18:40:00', 'UTC')]);
    MonitorCheck::factory()->forMonitor($website)->failed()->create(['checked_at' => Carbon::parse('2026-10-20 09:00:00', 'UTC')]);
    MonitorCheck::factory()->forMonitor($website)->create(['checked_at' => Carbon::parse('2026-10-19 18:20:00', 'UTC')]);
    MonitorCheck::factory()->forMonitor($website)->create(['checked_at' => Carbon::parse('2026-08-01 12:00:00', 'UTC')]);

    $response = ($this->api)()->getJson('/api/v1/monitors?include=uptime')->assertOk();

    expect($response->json('data.0.uptime.timezone'))->toBe('Asia/Kolkata')
        ->and($response->json('data.0.uptime.days'))->toHaveCount(30)
        ->and($response->json('data.0.uptime.uptime_percentage'))->toEqual(66.667)
        ->and($response->json('data.0.uptime.days.28'))->toBe(['date' => '2026-10-19', 'checks' => 1, 'failed' => 0, 'uptime_percentage' => 100])
        ->and($response->json('data.0.uptime.days.29'))->toBe(['date' => '2026-10-20', 'checks' => 2, 'failed' => 1, 'uptime_percentage' => 50])
        ->and($response->json('data.1.uptime.uptime_percentage'))->toBeNull()
        ->and(collect($response->json('data.1.uptime.days'))->sum('checks'))->toBe(0);
});

it('computes the uptime of a whole page with one query', function (): void {
    $monitors = Monitor::factory()->count(5)->forOrganization($this->organization)->create();
    $monitors->each(fn (Monitor $monitor) => MonitorCheck::factory()->forMonitor($monitor)->create(['checked_at' => now()->subDay()]));

    DB::enableQueryLog();
    ($this->api)()->getJson('/api/v1/monitors?include=uptime')->assertOk()->assertJsonCount(5, 'data');
    $checkQueries = collect(DB::getQueryLog())->filter(fn (array $query) => str_contains($query['query'], 'monitor_checks'));

    expect($checkQueries)->toHaveCount(1);
});
