<?php

use App\Models\User;
use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\IncidentUpdate;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\MonitorCheck;
use Features\Monitoring\Shared\Support\Ai\IncidentContext;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->freezeTime();
    [$this->owner, $this->organization] = MonitoringFixtures::organization('pro-monthly');
    $this->monitor = Monitor::factory()->forOrganization($this->organization)->create([
        'name' => 'API',
        'url' => 'https://api.example.com/private/path?token=secret-token',
    ]);
    $this->incident = Incident::factory()->forMonitor($this->monitor)->create([
        'started_at' => now()->subHours(2),
        'resolved_at' => null,
    ]);
});

function contextKeys(array $data): array
{
    $keys = [];
    array_walk_recursive($data, function ($value, $key) use (&$keys): void {
        $keys[] = (string) $key;
    });

    return $keys;
}

it('never carries bodies, headers, auth or emails', function (): void {
    MonitorCheck::factory()->forMonitor($this->monitor)->failed()->create(['checked_at' => now()->subHour()]);
    IncidentUpdate::factory()->forIncident($this->incident)->create();

    $context = IncidentContext::for($this->incident);
    $json = json_encode($context);

    expect(contextKeys($context))
        ->not->toContain('response_body')
        ->not->toContain('request_headers')
        ->not->toContain('request_auth')
        ->not->toContain('email')
        ->and($json)->not->toContain($this->owner->email);
});

it('reduces the monitor address to its host', function (): void {
    $context = IncidentContext::for($this->incident);

    expect($context['monitor']['host'])->toBe('api.example.com')
        ->and(json_encode($context))->not->toContain('secret-token')
        ->not->toContain('/private/path');
});

it('samples a long incident to at most 40 checks and keeps the first and last failure', function (): void {
    foreach (range(1, 120) as $minute) {
        MonitorCheck::factory()->forMonitor($this->monitor)->failed("failure {$minute}")->create([
            'checked_at' => now()->subHours(2)->addMinutes($minute),
        ]);
    }

    $context = IncidentContext::for($this->incident);
    $errors = array_column($context['checks'], 'error');

    expect(count($context['checks']))->toBeLessThanOrEqual(IncidentContext::MAX_CHECKS)
        ->and($errors)->toContain('failure 1')
        ->and($errors)->toContain('failure 120');
});

it('truncates error text to 200 characters', function (): void {
    MonitorCheck::factory()->forMonitor($this->monitor)->failed(str_repeat('x', 500))->create(['checked_at' => now()->subHour()]);

    $context = IncidentContext::for($this->incident);

    expect(mb_strlen($context['checks'][0]['error']))->toBe(200);
});

it('strips credentials and query strings out of addresses echoed by errors', function (): void {
    MonitorCheck::factory()->forMonitor($this->monitor)
        ->failed('cURL error 7: Failed to connect to https://user:hunter2@db.example.com/admin?api_key=abc123 port 443')
        ->create(['checked_at' => now()->subHour()]);

    $error = IncidentContext::for($this->incident)['checks'][0]['error'];

    expect($error)->toContain('https://db.example.com')
        ->not->toContain('hunter2')
        ->not->toContain('api_key')
        ->not->toContain('/admin');
});

it('reduces update authors to their first name', function (): void {
    $author = User::factory()->create(['name' => 'Ada Lovelace', 'email' => 'ada@secret.test']);
    IncidentUpdate::factory()->forIncident($this->incident)->create(['created_by' => $author->id, 'message' => 'Rolled back.']);

    $context = IncidentContext::for($this->incident->fresh());

    expect($context['updates'][0]['author'])->toBe('Ada')
        ->and(json_encode($context))->not->toContain('Lovelace')->not->toContain('ada@secret.test');
});
