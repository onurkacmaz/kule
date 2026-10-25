<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Support\CheckResult;
use Features\Monitoring\Shared\Support\MonitorProbe;
use Features\Monitoring\Shared\Support\NetworkProbe;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    [$this->owner, $this->organization] = MonitoringFixtures::organization();
    $this->api = fn () => $this->actingAs($this->owner, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id);
});

it('creates tcp monitors on public hosts only', function (): void {
    ($this->api)()->postJson('/api/v1/monitors', ['name' => 'Postgres', 'type' => 'tcp', 'host' => '203.0.113.10', 'port' => 5432, 'url' => 'https://ignored.example.com'])
        ->assertCreated()
        ->assertJsonPath('data.type', 'tcp')
        ->assertJsonPath('data.url', null)
        ->assertJsonPath('data.tcp', ['host' => '203.0.113.10', 'port' => 5432])
        ->assertJsonMissingPath('data.request_headers');

    ($this->api)()->postJson('/api/v1/monitors', ['name' => 'Internal', 'type' => 'tcp', 'host' => '10.0.0.5', 'port' => 70000])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['host', 'port']);
});

it('creates dns monitors', function (): void {
    ($this->api)()->postJson('/api/v1/monitors', ['name' => 'MX', 'type' => 'dns', 'host' => 'example.com', 'dns_record_type' => 'MX', 'dns_expected_value' => 'mail.example.com'])
        ->assertCreated()
        ->assertJsonPath('data.dns', ['host' => 'example.com', 'record_type' => 'MX', 'expected_value' => 'mail.example.com']);

    ($this->api)()->postJson('/api/v1/monitors', ['name' => 'Bad', 'type' => 'dns', 'host' => 'not a host', 'dns_record_type' => 'SRV'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['host', 'dns_record_type']);
});

it('probes tcp and dns monitors through the network probe', function (): void {
    $this->app->instance(NetworkProbe::class, new class extends NetworkProbe
    {
        public function tcp(string $host, int $port, int $timeout): CheckResult
        {
            return $port === 5432 ? CheckResult::up(null, 12) : CheckResult::down("Connection to port {$port} failed: refused");
        }

        public function records(string $host, string $type): array
        {
            return $type === 'MX' ? ['mail.example.com'] : [];
        }
    });
    $probe = app(MonitorProbe::class);

    expect($probe->probe(Monitor::factory()->make(['type' => 'tcp', 'host' => 'db.example.com', 'port' => 5432]))->responseTimeMs)->toBe(12)
        ->and($probe->probe(Monitor::factory()->make(['type' => 'tcp', 'host' => 'db.example.com', 'port' => 5433]))->error)->toBe('Connection to port 5433 failed: refused')
        ->and($probe->probe(Monitor::factory()->make(['type' => 'dns', 'host' => 'example.com', 'dns_record_type' => 'MX', 'dns_expected_value' => 'MAIL.example.com.']))->isUp())->toBeTrue()
        ->and($probe->probe(Monitor::factory()->make(['type' => 'dns', 'host' => 'example.com', 'dns_record_type' => 'MX', 'dns_expected_value' => 'other.example.com']))->error)
        ->toBe('The MX records of example.com do not contain "other.example.com" (found mail.example.com).')
        ->and($probe->probe(Monitor::factory()->make(['type' => 'dns', 'host' => 'example.com', 'dns_record_type' => 'A']))->error)->toBe('No A record found for example.com.');
});

it('refuses tcp checks of hosts that resolve to private networks', function (): void {
    expect((new NetworkProbe)->tcp('127.0.0.1', 22, 1)->error)->toBe('The host is not a public address or does not resolve.');
});
