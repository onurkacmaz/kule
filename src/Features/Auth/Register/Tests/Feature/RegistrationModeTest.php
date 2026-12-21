<?php

use App\Models\Invitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function registerAs(string $email): TestResponse
{
    return test()->postJson('/api/v1/auth/register', [
        'name' => 'Someone',
        'email' => $email,
        'password' => 'Password123!',
        'password_confirmation' => 'Password123!',
    ]);
}

it('lets anyone register by default', function (): void {
    User::factory()->create();

    registerAs('stranger@example.com')->assertCreated();
});

it('lets the first person register on an invite-only instance', function (): void {
    config(['auth.registration' => 'invite-only']);

    registerAs('founder@example.com')->assertCreated();
});

it('refuses a stranger once an invite-only instance has a user', function (): void {
    config(['auth.registration' => 'invite-only']);
    User::factory()->create();

    registerAs('stranger@example.com')->assertForbidden();
    expect(User::query()->where('email', 'stranger@example.com')->exists())->toBeFalse();
});

it('lets an invited person register on an invite-only instance', function (): void {
    config(['auth.registration' => 'invite-only']);
    User::factory()->create();
    Invitation::factory()->pending()->create(['email' => 'invited@example.com']);

    registerAs('Invited@Example.com')->assertCreated();
});

it('refuses an expired invitation on an invite-only instance', function (): void {
    config(['auth.registration' => 'invite-only']);
    User::factory()->create();
    Invitation::factory()->pending()->create(['email' => 'late@example.com', 'expires_at' => now()->subDay()]);

    registerAs('late@example.com')->assertForbidden();
});
