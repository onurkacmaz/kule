<?php

use App\Models\User;
use Features\Audit\Infrastructure\Eloquent\Models\AuditLog;
use Features\Auth\Shared\Infrastructure\Eloquent\Models\Passkey;
use Features\Auth\Shared\Infrastructure\Eloquent\Models\SocialIdentity;
use Features\Compliance\GdprDelete\Application\GdprDelete;
use Features\Compliance\GdprDelete\Application\GdprDeleteHandler;
use Features\Compliance\Shared\Support\UserDataExporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    fakeSocialProviders();
});

it('shows every way the user can sign in', function (): void {
    [$user, $token] = userWithToken();
    enableTotp($user);
    $passkey = Passkey::factory()->for($user)->create(['name' => 'MacBook']);
    SocialIdentity::factory()->for($user)->create(['provider' => 'github', 'email' => 'ayse@github.test']);

    $this->withToken($token)->getJson('/api/v1/auth/sign-in-methods')
        ->assertOk()
        ->assertJsonPath('data.has_password', true)
        ->assertJsonPath('data.email_verified', true)
        ->assertJsonPath('data.two_factor_enabled', true)
        ->assertJsonPath('data.passkeys.0.id', $passkey->id)
        ->assertJsonPath('data.passkeys.0.name', 'MacBook')
        ->assertJsonMissingPath('data.passkeys.0.public_key')
        ->assertJsonPath('data.providers.0.provider', 'github')
        ->assertJsonPath('data.providers.0.email', 'ayse@github.test')
        ->assertJsonStructure(['data' => ['providers' => [['provider', 'email', 'connected_at']]]])
        ->assertJsonPath('data.available_providers', ['google', 'github']);
});

it('needs to be signed in to see sign-in methods', function (): void {
    $this->getJson('/api/v1/auth/sign-in-methods')->assertUnauthorized();
});

it('does not disconnect the last way to sign in', function (): void {
    [$user, $token] = userWithToken();
    SocialIdentity::factory()->for($user)->create(['provider' => 'github']);
    confirmIdentity($token);
    $user->forceFill(['password' => null])->save();

    $this->withToken($token)->deleteJson('/api/v1/auth/oauth/github')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('provider');

    expect($user->socialIdentities()->count())->toBe(1);
});

it('disconnects a provider when another way to sign in is left', function (): void {
    [$user, $token] = userWithToken();
    SocialIdentity::factory()->for($user)->create(['provider' => 'github']);
    confirmIdentity($token);

    $this->withToken($token)->deleteJson('/api/v1/auth/oauth/github')->assertNoContent();

    expect($user->socialIdentities()->count())->toBe(0)
        ->and(AuditLog::query()->where('event', 'auth.social.unlinked')->exists())->toBeTrue();
});

it('needs a recent identity confirmation to disconnect a provider', function (): void {
    [$user, $token] = userWithToken();
    SocialIdentity::factory()->for($user)->create(['provider' => 'github']);

    $this->withToken($token)->deleteJson('/api/v1/auth/oauth/github')->assertStatus(423);
});

it('answers 404 for a provider that is not connected', function (): void {
    [, $token] = userWithToken();
    confirmIdentity($token);
    SocialIdentity::factory()->create(['provider' => 'google']);

    $this->withToken($token)->deleteJson('/api/v1/auth/oauth/google')->assertNotFound();
});

it('exports the sign-in methods without key material', function (): void {
    $user = User::factory()->create();
    Passkey::factory()->for($user)->create(['name' => 'YubiKey']);
    SocialIdentity::factory()->for($user)->create(['provider' => 'google', 'email' => 'ayse@gmail.test']);

    $section = app(UserDataExporter::class)->export($user)['sign_in_methods'];

    expect($section['passkeys'][0]['name'])->toBe('YubiKey')
        ->and($section['passkeys'][0])->not->toHaveKey('public_key')
        ->and($section['providers'][0])->toMatchArray(['provider' => 'google', 'email' => 'ayse@gmail.test'])
        ->and(json_encode($section))->not->toContain(Passkey::query()->sole()->public_key);
});

it('erases passkeys and linked accounts with the user', function (): void {
    $user = User::factory()->create();
    Passkey::factory()->for($user)->create();
    SocialIdentity::factory()->for($user)->create();

    app(GdprDeleteHandler::class)(new GdprDelete($user));

    expect(Passkey::query()->count())->toBe(0)
        ->and(SocialIdentity::query()->count())->toBe(0);
});
