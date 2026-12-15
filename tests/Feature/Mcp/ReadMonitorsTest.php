<?php

use App\Models\Organization;
use Features\Mcp\Infrastructure\Eloquent\McpConnection;
use Features\Mcp\Monitors\Application\ReadMonitors;
use Features\Mcp\Reports\Application\ReadReports;
use Features\Mcp\Tools\Application\CallTool;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Subscription\Infrastructure\Eloquent\Models\Plan;
use Features\Subscription\Shared\Support\SubscriptionPaymentEvidence;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Infrastructure\Tenant\TenantContext;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['billing.provider' => 'stripe']);
    [$this->actor, $this->organization] = userInOrganization();

    $this->plan = Plan::factory()->create(['price' => 2900, 'features' => ['mcp-access']]);
    $this->organization->subscriptions()->create([
        'name' => 'default',
        'plan_id' => $this->plan->id,
        'stripe_id' => 'sub_monitors_test',
        'stripe_status' => 'active',
    ]);
    app(SubscriptionPaymentEvidence::class)->record(
        $this->organization, 'stripe', 'sub_monitors_test', 'inv_monitors_test', 2900,
    );

    $this->connection = McpConnection::query()->create([
        'organization_id' => $this->organization->id,
        'user_id' => $this->actor->id,
        'oauth_client_id' => 'test-remote-client',
        'client_name' => 'Test MCP client',
        'permissions' => ['monitors.read', 'reports.read'],
    ]);
    $this->monitors = app(ReadMonitors::class);
});

it('lists the verified organization only and pages through filtered monitors', function () {
    $alpha = Monitor::factory()->forOrganization($this->organization)->down()->create(['name' => 'Alpha']);
    $beta = Monitor::factory()->forOrganization($this->organization)->down()->create(['name' => 'Beta']);
    Monitor::factory()->forOrganization($this->organization)->up()->create();
    $anotherOrganization = Organization::factory()->create();
    Monitor::factory()->forOrganization($anotherOrganization)->down()->create(['name' => 'Foreign']);

    TenantContext::runAs($anotherOrganization, function () use ($alpha, $beta, $anotherOrganization) {
        $arguments = ['organization_id' => $anotherOrganization->id, 'status' => 'down', 'per_page' => 1];
        $first = $this->monitors->list($this->actor, $this->connection->id, $arguments);
        $second = $this->monitors->list($this->actor, $this->connection->id, [...$arguments, 'page' => 2]);

        expect(array_column($first['monitors'], 'id'))->toBe([$alpha->id])
            ->and($first['pagination'])->toBe(['page' => 1, 'per_page' => 1, 'total' => 2, 'next_page' => 2])
            ->and(array_column($second['monitors'], 'id'))->toBe([$beta->id])
            ->and($second['pagination']['next_page'])->toBeNull()
            ->and(TenantContext::getOrganizationId())->toBe($anotherOrganization->id);
    });
});

it('does not expose monitor credentials or let search match a hidden target', function () {
    $secret = 'private-monitor-credential';
    $monitor = Monitor::factory()->forOrganization($this->organization)->create([
        'name' => 'Production API',
        'url' => "https://example.com/health?token={$secret}",
        'request_headers' => ['Authorization' => "Bearer {$secret}"],
        'request_body' => $secret,
        'request_auth' => ['type' => 'bearer', 'token' => $secret],
    ]);
    $heartbeat = Monitor::factory()->forOrganization($this->organization)->heartbeat()->create([
        'heartbeat_token' => $secret,
    ]);
    $browser = Monitor::factory()->forOrganization($this->organization)->browser()->create([
        'browser_steps' => [
            ['type' => 'fill', 'selector' => '#token', 'secret' => true, 'value' => $secret],
        ],
    ]);

    $list = $this->monitors->list($this->actor, $this->connection->id);
    $httpDetail = $this->monitors->get($this->actor, $this->connection->id, ['monitor_id' => $monitor->id]);
    $heartbeatDetail = $this->monitors->get($this->actor, $this->connection->id, ['monitor_id' => $heartbeat->id]);
    $browserDetail = $this->monitors->get($this->actor, $this->connection->id, ['monitor_id' => $browser->id]);

    expect(json_encode([$list, $httpDetail, $heartbeatDetail, $browserDetail]))->not->toContain($secret)
        ->and($httpDetail['stats']['last_24h']['uptime_percentage'])->toBeNull()
        ->and($heartbeatDetail['type'])->toBe('heartbeat')
        ->and($browserDetail['type'])->toBe('browser')
        ->and($this->connection->refresh()->last_used_at)->not->toBeNull();

    $hidden = $this->monitors->list($this->actor, $this->connection->id, ['search' => $secret]);
    $visible = $this->monitors->list($this->actor, $this->connection->id, ['search' => 'Production']);

    expect($hidden['monitors'])->toBe([])
        ->and(array_column($visible['monitors'], 'id'))->toBe([$monitor->id]);

    $this->actingAs($this->actor, 'sanctum')
        ->withHeader('X-Organization-Id', $this->organization->id)
        ->getJson('/api/v1/monitors?search='.$secret)
        ->assertOk()
        ->assertJsonPath('data.0.id', $monitor->id);
});

it('treats an out-of-organization monitor as missing even for a member of both organizations', function () {
    $anotherOrganization = Organization::factory()->create();
    $anotherOrganization->users()->attach($this->actor->id, [
        'role_id' => $this->organization->users()->firstOrFail()->pivot->role_id,
    ]);
    $foreignMonitor = Monitor::factory()->forOrganization($anotherOrganization)->create();

    expect(fn () => $this->monitors->get($this->actor, $this->connection->id, ['monitor_id' => $foreignMonitor->id]))
        ->toThrow(ModelNotFoundException::class);
});

it('validates pagination and monitor ID', function () {
    expect(fn () => $this->monitors->list($this->actor, $this->connection->id, ['per_page' => 101]))
        ->toThrow(ValidationException::class)
        ->and(fn () => $this->monitors->get($this->actor, $this->connection->id, ['monitor_id' => 'invalid']))
        ->toThrow(ValidationException::class);
});

it('requires monitors.read independently of report access', function () {
    $this->connection->update(['permissions' => ['reports.read']]);

    expect(fn () => $this->monitors->list($this->actor, $this->connection->id))
        ->toThrow(fn (HttpException $error) => expect($error->getStatusCode())->toBe(403));
});

it('shares the plan rate limit with report tools', function () {
    $this->plan->update(['limits' => ['requests_per_minute' => 1]]);
    $this->monitors->list($this->actor, $this->connection->id);

    expect(fn () => app(ReadReports::class)->sla($this->actor, $this->connection->id))
        ->toThrow(fn (HttpException $error) => expect($error->getStatusCode())->toBe(429));
});

it('dispatches monitor tools and maps unknown IDs to a stable result', function () {
    $call = app(CallTool::class);
    $monitor = Monitor::factory()->forOrganization($this->organization)->create();
    $other = Monitor::factory()->create();

    expect($call($this->actor, $this->connection->id, 'list_monitors')['data']['monitors'][0]['id'])->toBe($monitor->id)
        ->and($call($this->actor, $this->connection->id, 'get_monitor', ['monitor_id' => $monitor->id])['data']['id'])->toBe($monitor->id)
        ->and($call($this->actor, $this->connection->id, 'get_monitor', ['monitor_id' => $other->id])['error']['code'])
        ->toBe('resource_not_found');
});
