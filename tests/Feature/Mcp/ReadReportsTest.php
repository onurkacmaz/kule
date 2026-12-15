<?php

use App\Models\Organization;
use Features\Mcp\Infrastructure\Eloquent\McpConnection;
use Features\Mcp\Reports\Application\ReadReports;
use Features\Mcp\Tools\Application\CallTool;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Subscription\Infrastructure\Eloquent\Models\Plan;
use Features\Subscription\Shared\Support\SubscriptionPaymentEvidence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Infrastructure\Tenant\TenantContext;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['billing.provider' => 'stripe']);
    [$this->actor, $this->organization] = userInOrganization();
    $plan = Plan::factory()->create(['price' => 2900, 'features' => ['mcp-access']]);
    $this->subscription = $this->organization->subscriptions()->create([
        'name' => 'default',
        'plan_id' => $plan->id,
        'stripe_id' => 'sub_reports_test',
        'stripe_status' => 'active',
    ]);
    app(SubscriptionPaymentEvidence::class)->record($this->organization, 'stripe', 'sub_reports_test', 'inv_reports_test', 2900);
    $this->connection = McpConnection::query()->create([
        'organization_id' => $this->organization->id,
        'user_id' => $this->actor->id,
        'oauth_client_id' => 'test-remote-client',
        'client_name' => 'Test MCP client',
        'permissions' => ['reports.read'],
    ]);
    $this->reports = app(ReadReports::class);
});

it('reads reports only for the organization attached to the verified connection', function () {
    $this->travelTo('2026-12-15 12:00:00');
    $monitor = Monitor::factory()->forOrganization($this->organization)->create([
        'name' => 'Production API',
        'created_at' => '2026-12-01',
        'url' => 'https://example.com/private?token=secret',
    ]);
    $anotherOrganization = Organization::factory()->create();
    $foreignMonitor = Monitor::factory()->forOrganization($anotherOrganization)->create([
        'created_at' => '2026-12-01',
    ]);

    TenantContext::runAs($anotherOrganization, function () use ($anotherOrganization, $monitor) {
        $arguments = ['organization_id' => $anotherOrganization->id, 'from' => '2026-12-01', 'to' => '2026-12-14'];
        $overview = $this->reports->overview($this->actor, $this->connection->id, $arguments);
        $sla = $this->reports->sla($this->actor, $this->connection->id, ['month' => '2026-12']);

        foreach ([$overview, $sla] as $report) {
            expect($report['monitors'])->toHaveCount(1)
                ->and($report['monitors'][0]['monitor_id'])->toBe($monitor->id)
                ->and($report['monitors'][0])->not->toHaveKey('target');
        }

        expect(TenantContext::getOrganizationId())->toBe($anotherOrganization->id);
    });

    expect($this->connection->refresh()->last_used_at?->toISOString())->toBe(now()->toISOString());

    expect(fn () => $this->reports->overview($this->actor, $this->connection->id, ['monitor' => $foreignMonitor->id]))
        ->toThrow(fn (HttpException $error) => expect($error->getStatusCode())->toBe(404));
});

it('rejects invalid arguments', function () {
    expect(fn () => $this->reports->overview($this->actor, $this->connection->id, ['per_page' => 101]))
        ->toThrow(ValidationException::class);
});

it('rejects a different user even when they own the organization', function () {
    expect(fn () => $this->reports->overview($this->organization->owner, $this->connection->id))
        ->toThrow(fn (HttpException $error) => expect($error->getStatusCode())->toBe(403));
});

it('rejects revoked connections, narrowed permissions, and former memberships', function (string $change) {
    match ($change) {
        'revoked' => $this->connection->forceFill(['revoked_at' => now()])->save(),
        'narrowed' => $this->connection->update(['permissions' => ['monitors.read']]),
        'removed' => $this->organization->users()->detach($this->actor->id),
    };

    expect(fn () => $this->reports->sla($this->actor, $this->connection->id))
        ->toThrow(fn (HttpException $error) => expect($error->getStatusCode())->toBe(403));
})->with(['revoked', 'narrowed', 'removed']);

it('rejects a connection when its paid period ends', function () {
    $this->subscription->update(['ends_at' => now()->subDay()]);

    expect(fn () => $this->reports->overview($this->actor, $this->connection->id))
        ->toThrow(fn (HttpException $error) => expect($error->getStatusCode())->toBe(402));
});

it('counts each tool call toward the shared organization and user limit', function () {
    $this->subscription->plan()->update(['limits' => ['requests_per_minute' => 1]]);
    $secondConnection = $this->connection->replicate();
    $secondConnection->oauth_client_id = 'second-client';
    $secondConnection->save();

    $this->reports->overview($this->actor, $this->connection->id);

    expect(fn () => $this->reports->sla($this->actor, $secondConnection->id))
        ->toThrow(fn (HttpException $error) => expect($error->getStatusCode())->toBe(429));
});

it('returns stable tool errors without exposing input values or exception messages', function () {
    $call = app(CallTool::class);

    $invalid = $call($this->actor, $this->connection->id, 'get_sla_report', ['month' => 'secret-input']);

    expect($invalid)->toBe(['error' => [
        'code' => 'validation_failed',
        'message' => 'One or more tool arguments are invalid.',
        'fields' => ['month'],
    ]])->and($call($this->actor, $this->connection->id, 'get_sla_report')['data'])->toHaveKey('totals');

    $this->connection->forceFill(['revoked_at' => now()])->save();

    expect($call($this->actor, $this->connection->id, 'get_sla_report')['error']['code'])
        ->toBe('permission_denied')
        ->and($call($this->actor, $this->connection->id, 'unknown_tool')['error']['code'])->toBe('unknown_tool');
});
