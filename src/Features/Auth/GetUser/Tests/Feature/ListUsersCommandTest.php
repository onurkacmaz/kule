<?php

use App\Models\Organization;
use App\Models\User;
use Features\Acl\Shared\Support\SystemRoles;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Features\Subscription\Infrastructure\Eloquent\Models\Plan;
use Features\Subscription\Infrastructure\Paddle\PaddleBillable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('lists users newest first with their organizations and plans', function (): void {
    [$owner, $organization] = MonitoringFixtures::organization('pro-monthly');
    $owner->forceFill(['name' => 'Ada', 'email' => 'ada@example.com', 'created_at' => now()->subDay()])->save();
    $newer = User::factory()->unverified()->create(['name' => 'Grace', 'email' => 'grace@example.com']);

    $this->artisan('users:list')
        ->expectsTable(
            ['Registered', 'Name', 'E-mail', 'Verified', 'Organization', 'Plan', 'Organization ID'],
            [
                [$newer->created_at->format('Y-m-d H:i'), 'Grace', 'grace@example.com', 'no', '–', '–', '–'],
                [$owner->created_at->format('Y-m-d H:i'), 'Ada', 'ada@example.com', 'yes', $organization->name, 'pro-monthly', $organization->id],
            ],
        )
        ->expectsOutput('Showing 2 of 2 user(s).')
        ->assertSuccessful();
});

it('shows the plan of an organization billed through Paddle', function (): void {
    config(['billing.provider' => 'paddle']);
    [$owner, $organization] = MonitoringFixtures::organization();
    PaddleBillable::of($organization)->subscriptions()->create([
        'type' => 'default',
        'paddle_id' => 'sub_1',
        'status' => 'active',
        'plan_id' => Plan::query()->where('slug', 'pro-monthly')->value('id'),
    ]);

    $this->artisan('users:list')
        ->expectsTable(
            ['Registered', 'Name', 'E-mail', 'Verified', 'Organization', 'Plan', 'Organization ID'],
            [[$owner->created_at->format('Y-m-d H:i'), $owner->name, $owner->email, 'yes', $organization->name, 'pro-monthly', $organization->id]],
        )
        ->assertSuccessful();
});

it('puts each organization of a user on its own line', function (): void {
    [$owner, $first] = MonitoringFixtures::organization();
    $first->update(['name' => 'Alpha']);
    $second = Organization::factory()->create(['name' => 'Beta', 'owner_id' => $owner->id]);
    $second->addUser($owner, SystemRoles::ensure(SystemRoles::MEMBER)->id);

    $this->artisan('users:list')
        ->expectsTable(
            ['Registered', 'Name', 'E-mail', 'Verified', 'Organization', 'Plan', 'Organization ID'],
            [[$owner->created_at->format('Y-m-d H:i'), $owner->name, $owner->email, 'yes', "Alpha\nBeta", "free\nnone", "{$first->id}\n{$second->id}"]],
        )
        ->assertSuccessful();
});

it('filters by name or e-mail, registration date and verification', function (): void {
    User::factory()->create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com', 'created_at' => now()->subDays(10)]);
    User::factory()->create(['name' => 'Grace Hopper', 'email' => 'grace@navy.example', 'created_at' => now()->subDays(2)]);
    User::factory()->unverified()->create(['name' => 'Linus', 'email' => 'linus@example.com']);

    $this->artisan('users:list', ['--search' => 'LOVELACE'])->expectsOutput('Showing 1 of 1 user(s).')->assertSuccessful();
    $this->artisan('users:list', ['--search' => 'navy'])->expectsOutput('Showing 1 of 1 user(s).')->assertSuccessful();
    $this->artisan('users:list', ['--since' => '5 days ago'])->expectsOutput('Showing 2 of 2 user(s).')->assertSuccessful();
    $this->artisan('users:list', ['--unverified' => true])->expectsOutput('Showing 1 of 1 user(s).')->assertSuccessful();
    $this->artisan('users:list', ['--search' => 'nobody'])->expectsOutput('No users found.')->assertSuccessful();
});

it('shows the newest users up to the limit, and all of them with 0', function (): void {
    User::factory()->count(3)->create();

    $this->artisan('users:list', ['--limit' => 2])->expectsOutput('Showing 2 of 3 user(s).')->assertSuccessful();
    $this->artisan('users:list', ['--limit' => 0])->expectsOutput('Showing 3 of 3 user(s).')->assertSuccessful();
});

it('rejects a bad limit or date', function (): void {
    $this->artisan('users:list', ['--limit' => 'many'])->expectsOutput('The limit must be a whole number, 0 or more.')->assertFailed();
    $this->artisan('users:list', ['--since' => 'not a date'])->expectsOutput('The date not a date could not be read.')->assertFailed();
});
