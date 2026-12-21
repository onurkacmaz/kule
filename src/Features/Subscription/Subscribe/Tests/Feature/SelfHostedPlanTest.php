<?php

use App\Models\Organization;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Features\Monitoring\Shared\Support\MonitoringLimits;
use Features\Subscription\Infrastructure\Eloquent\Models\Plan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function registerSelfHostedFounder(): Organization
{
    test()->postJson('/api/v1/auth/register', [
        'name' => 'Founder',
        'email' => 'founder@example.com',
        'password' => 'Password123!',
        'password_confirmation' => 'Password123!',
    ])->assertCreated();

    return User::query()->where('email', 'founder@example.com')->sole()->organizations()->sole();
}

it('puts a new organization on the self-hosted plan when self-hosted', function (): void {
    config(['billing.self_hosted' => true]);
    $this->seed(DatabaseSeeder::class);

    $organization = registerSelfHostedFounder();

    expect($organization->activeSubscription()?->plan?->slug)->toBe('self-hosted');
});

it('keeps the free plan for new organizations when not self-hosted, even if a self-hosted plan exists', function (): void {
    config(['billing.self_hosted' => true]);
    $this->seed(DatabaseSeeder::class);
    config(['billing.self_hosted' => false]);

    $organization = registerSelfHostedFounder();

    expect($organization->activeSubscription()?->plan?->slug)->toBe('free');
});

it('does not seed the self-hosted plan by default', function (): void {
    $this->seed(DatabaseSeeder::class);

    expect(Plan::query()->where('slug', 'self-hosted')->exists())->toBeFalse();
});

it('creates no duplicate plans or roles when seeded twice', function (): void {
    config(['billing.self_hosted' => true]);
    $this->seed(DatabaseSeeder::class);
    $counts = [Plan::query()->count(), DB::table('roles')->count()];

    $this->seed(DatabaseSeeder::class);

    expect([Plan::query()->count(), DB::table('roles')->count()])->toBe($counts);
});

it('gives a self-hosted organization unlimited resources and the paid features', function (): void {
    config(['billing.self_hosted' => true]);
    $this->seed(DatabaseSeeder::class);

    $limits = new MonitoringLimits(registerSelfHostedFounder());

    expect($limits->limit('monitors'))->toBe(-1)
        ->and($limits->limit('browser_monitors'))->toBe(-1)
        ->and($limits->limit('status_pages'))->toBe(-1)
        ->and($limits->limit('notification_channels'))->toBe(-1)
        ->and($limits->limit('users'))->toBe(-1)
        ->and($limits->minIntervalSeconds())->toBe(30)
        ->and($limits->checkRetentionDays())->toBe(365)
        ->and($limits->hasFeature('browser-checks'))->toBeTrue()
        ->and($limits->hasFeature('webhooks'))->toBeTrue()
        ->and($limits->hasFeature('audit-logs'))->toBeTrue();
});

it('leaves out what a self-hosted stack does not serve: MCP and custom status page domains', function (): void {
    config(['billing.self_hosted' => true]);
    $this->seed(DatabaseSeeder::class);

    $limits = new MonitoringLimits(registerSelfHostedFounder());

    expect($limits->hasFeature('mcp-access'))->toBeFalse()
        ->and($limits->hasFeature('status-page-custom-domain'))->toBeFalse();
});
