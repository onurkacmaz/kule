<?php

use App\Models\User;
use Features\Audit\Infrastructure\Eloquent\Models\AuditLog;
use Features\Auth\Register\Events\UserRegisterSucceeded;
use Features\Auth\Shared\Infrastructure\Eloquent\Models\SocialIdentity;
use Features\Auth\Shared\Notifications\SignInMethodAddedNotification;
use Features\Auth\SocialLogin\Infrastructure\SocialProviders;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->providers = fakeSocialProviders();
});

it('lists the enabled providers', function (): void {
    $this->app->instance(SocialProviders::class, new SocialProviders);
    config([
        'social.providers.google' => ['client_id' => 'id', 'client_secret' => 'secret'],
        'social.providers.github' => ['client_id' => null, 'client_secret' => null],
    ]);

    $this->getJson('/api/v1/auth/providers')->assertOk()->assertJsonPath('data.providers', ['google']);
});

it('answers 404 for an unknown or disabled provider', function (): void {
    $this->postJson('/api/v1/auth/oauth/gitlab/redirect', ['redirect_uri' => oauthTestCallback()])->assertNotFound();

    $this->app->instance(SocialProviders::class, new SocialProviders);
    config(['social.providers.github' => ['client_id' => null, 'client_secret' => null]]);
    $this->postJson('/api/v1/auth/oauth/github/redirect', ['redirect_uri' => oauthTestCallback()])->assertNotFound();
});

it('refuses a redirect uri that is not allowed', function (): void {
    $this->postJson('/api/v1/auth/oauth/google/redirect', ['redirect_uri' => 'https://evil.test/cb'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('redirect_uri');
});

it('returns the authorize url and state', function (): void {
    $this->postJson('/api/v1/auth/oauth/google/redirect', ['redirect_uri' => oauthTestCallback()])
        ->assertOk()
        ->assertJsonStructure(['data' => ['url', 'state']]);
});

it('refuses an unknown or used state without calling the provider', function (): void {
    $this->providers->willReturn('google', '1', 'ayse@example.com');

    $this->postJson('/api/v1/auth/oauth/google/callback', ['code' => 'c', 'state' => 'nope', 'redirect_uri' => oauthTestCallback()])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('state');

    $state = $this->postJson('/api/v1/auth/oauth/google/redirect', ['redirect_uri' => oauthTestCallback()])->json('data.state');
    $this->postJson('/api/v1/auth/oauth/google/callback', ['code' => 'c', 'state' => $state, 'redirect_uri' => oauthTestCallback()])->assertOk();
    $this->postJson('/api/v1/auth/oauth/google/callback', ['code' => 'c', 'state' => $state, 'redirect_uri' => oauthTestCallback()])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('state');

    expect($this->providers->exchanges)->toHaveCount(1);
});

it('refuses a state issued for another provider or redirect uri', function (): void {
    $this->providers->willReturn('github', '1', 'ayse@example.com');
    $github = 'https://app.test/api/auth/oauth/github/callback';

    $state = $this->postJson('/api/v1/auth/oauth/google/redirect', ['redirect_uri' => oauthTestCallback()])->json('data.state');
    $this->postJson('/api/v1/auth/oauth/github/callback', ['code' => 'c', 'state' => $state, 'redirect_uri' => $github])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('state');

    $state = $this->postJson('/api/v1/auth/oauth/github/redirect', ['redirect_uri' => $github])->json('data.state');
    $this->postJson('/api/v1/auth/oauth/github/callback', ['code' => 'c', 'state' => $state, 'redirect_uri' => oauthTestCallback()])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('state');

    expect($this->providers->exchanges)->toBe([]);
});

it('passes the PKCE verifier of the state to the provider', function (): void {
    $this->providers->willReturn('google', '1', 'ayse@example.com');

    oauthCallback()->assertOk();

    expect($this->providers->exchanges[0]['verifier'])->toBeString()->not->toBeEmpty()
        ->and($this->providers->exchanges[0]['redirect_uri'])->toBe(oauthTestCallback());
});

it('reports a code the provider refused', function (): void {
    oauthCallback()->assertUnprocessable()->assertJsonValidationErrors('code');
});

it('refuses an e-mail address the provider did not verify', function (): void {
    $this->providers->willReturn('google', '1', 'ayse@example.com', verified: false);

    oauthCallback()->assertUnprocessable()->assertJsonValidationErrors('email');

    expect(User::query()->count())->toBe(0);
});

it('signs up a new person without a password', function (): void {
    Event::fake([UserRegisterSucceeded::class]);
    $this->providers->willReturn('google', 'g-1', 'Ayse@Example.com', name: 'Ayşe Demir');

    oauthCallback()
        ->assertOk()
        ->assertJsonPath('data.result', 'authenticated')
        ->assertJsonPath('data.new_user', true)
        ->assertJsonPath('data.email', 'ayse@example.com')
        ->assertJsonStructure(['data' => ['token']]);

    $user = User::query()->sole();
    expect($user->hasPassword())->toBeFalse()
        ->and($user->name)->toBe('Ayşe Demir')
        ->and($user->email_verified_at)->not->toBeNull()
        ->and($user->email_first_verified_at)->not->toBeNull()
        ->and($user->socialIdentities()->sole()->only(['provider', 'provider_user_id']))->toBe(['provider' => 'google', 'provider_user_id' => 'g-1']);

    Event::assertDispatched(UserRegisterSucceeded::class);
});

it('gives a new person a personal organization like a normal sign-up', function (): void {
    $this->providers->willReturn('google', 'g-1', 'ayse@example.com');

    oauthCallback()->assertOk();

    expect(User::query()->sole()->organizations()->count())->toBe(1);
});

it('signs in the linked user even after their provider e-mail changed', function (): void {
    $user = User::factory()->create(['email' => 'ayse@example.com']);
    SocialIdentity::factory()->for($user)->create(['provider' => 'github', 'provider_user_id' => '42']);
    $this->providers->willReturn('github', '42', 'new-address@example.com');

    oauthCallback('github')
        ->assertOk()
        ->assertJsonPath('data.result', 'authenticated')
        ->assertJsonPath('data.new_user', false)
        ->assertJsonPath('data.id', $user->id);
});

it('asks a linked user with 2FA for a code', function (): void {
    $user = User::factory()->create();
    enableTotp($user);
    SocialIdentity::factory()->for($user)->create(['provider' => 'google', 'provider_user_id' => 'g-1']);
    $this->providers->willReturn('google', 'g-1', $user->email);

    $jwt = oauthCallback()
        ->assertStatus(202)
        ->assertJsonPath('data.result', 'two_factor_required')
        ->json('data.token');

    $this->postJson('/api/v1/2fa/challenge', ['jwt' => $jwt, 'code' => currentTotp()])->assertOk();
});

it('needs a confirmation to connect a provider from the settings', function (): void {
    [, $token] = userWithToken();

    $this->withToken($token)
        ->postJson('/api/v1/auth/oauth/google/redirect', ['redirect_uri' => oauthTestCallback(), 'intent' => 'connect'])
        ->assertStatus(423);
});

it('needs a signed-in, verified user to connect a provider', function (): void {
    $this->postJson('/api/v1/auth/oauth/google/redirect', ['redirect_uri' => oauthTestCallback(), 'intent' => 'connect'])
        ->assertUnauthorized();

    [, $token] = userWithToken(['email_verified_at' => null, 'email_first_verified_at' => null]);
    $this->withToken($token)
        ->postJson('/api/v1/auth/oauth/google/redirect', ['redirect_uri' => oauthTestCallback(), 'intent' => 'connect'])
        ->assertForbidden();
});

it('connects a provider to the signed-in user', function (): void {
    Notification::fake();
    [$user, $token] = userWithToken();
    confirmIdentity($token);
    $this->providers->willReturn('github', '42', 'somewhere-else@example.com');

    oauthCallback('github', 'connect', $token)
        ->assertOk()
        ->assertJsonPath('data.result', 'connected');

    expect($user->socialIdentities()->sole()->provider_user_id)->toBe('42');
    Notification::assertSentTo($user, SignInMethodAddedNotification::class);
    expect(AuditLog::query()->where('event', 'auth.social.linked')->exists())->toBeTrue();
});

it('finishes a connect only for the user who started it', function (): void {
    [$owner, $ownerToken] = userWithToken();
    [, $otherToken] = userWithToken();
    confirmIdentity($ownerToken);
    $this->providers->willReturn('github', '42', 'someone@example.com');

    foreach ([null, $otherToken] as $callbackToken) {
        app('auth')->forgetGuards();
        $state = $this->withToken($ownerToken)
            ->postJson('/api/v1/auth/oauth/github/redirect', ['redirect_uri' => oauthTestCallback('github'), 'intent' => 'connect'])
            ->assertOk()
            ->json('data.state');

        app('auth')->forgetGuards();
        $this->withHeaders(['Authorization' => $callbackToken ? "Bearer {$callbackToken}" : ''])
            ->postJson('/api/v1/auth/oauth/github/callback', ['code' => 'c', 'state' => $state, 'redirect_uri' => oauthTestCallback('github')])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('state');
    }

    expect($owner->socialIdentities()->count())->toBe(0);
});

it('refuses to connect an account another user already linked', function (): void {
    SocialIdentity::factory()->create(['provider' => 'github', 'provider_user_id' => '42']);
    [$user, $token] = userWithToken();
    confirmIdentity($token);
    $this->providers->willReturn('github', '42', 'someone@example.com');

    oauthCallback('github', 'connect', $token)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('provider');

    expect($user->socialIdentities()->count())->toBe(0);
});

it('throttles the flow', function (): void {
    Cache::flush();

    foreach (range(1, 20) as $ignored) {
        $this->postJson('/api/v1/auth/oauth/google/redirect', ['redirect_uri' => oauthTestCallback()])->assertOk();
    }

    $this->postJson('/api/v1/auth/oauth/google/redirect', ['redirect_uri' => oauthTestCallback()])->assertTooManyRequests();
});
