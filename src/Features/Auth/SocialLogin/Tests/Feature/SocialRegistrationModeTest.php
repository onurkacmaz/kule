<?php

use App\Models\Invitation;
use App\Models\User;
use Features\Auth\Shared\Infrastructure\Eloquent\Models\SocialIdentity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->providers = fakeSocialProviders();
    config(['auth.registration' => 'invite-only']);
});

it('refuses a social sign-up by a stranger on an invite-only instance', function (): void {
    User::factory()->create();
    $this->providers->willReturn('google', 'g-1', 'stranger@example.com');

    oauthCallback()->assertUnprocessable()->assertJsonValidationErrors('email');

    expect(User::query()->where('email', 'stranger@example.com')->exists())->toBeFalse();
});

it('lets an invited person sign up with a provider on an invite-only instance', function (): void {
    User::factory()->create();
    Invitation::factory()->pending()->create(['email' => 'invited@example.com']);
    $this->providers->willReturn('google', 'g-1', 'invited@example.com');

    oauthCallback()->assertOk()->assertJsonPath('data.new_user', true);
});

it('still signs in a linked user on an invite-only instance', function (): void {
    $user = User::factory()->create(['email' => 'ayse@example.com']);
    SocialIdentity::factory()->for($user)->create(['provider' => 'google', 'provider_user_id' => 'g-1']);
    $this->providers->willReturn('google', 'g-1', 'ayse@example.com');

    oauthCallback()->assertOk()->assertJsonPath('data.result', 'authenticated');
});
