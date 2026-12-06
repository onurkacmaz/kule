<?php

use Features\Audit\Infrastructure\Eloquent\Models\AuditLog;
use Features\Auth\Shared\Infrastructure\Eloquent\Models\Passkey;
use Features\Auth\Shared\Infrastructure\Eloquent\Models\SocialIdentity;
use Features\Auth\Shared\Notifications\SignInMethodAddedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\Support\VirtualAuthenticator;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * @return array{challenge_id: string, options: array<string, mixed>}
 */
function registrationOptions(string $token): array
{
    // Requests in one test share the resolved guard; each call speaks for its own token.
    app('auth')->forgetGuards();

    return test()->withToken($token)->postJson('/api/v1/auth/passkeys/registration-options')->assertOk()->json('data');
}

function storePasskey(string $token, array $options, VirtualAuthenticator $authenticator, string $name = 'MacBook'): TestResponse
{
    app('auth')->forgetGuards();

    return test()->withToken($token)->postJson('/api/v1/auth/passkeys', [
        'challenge_id' => $options['challenge_id'],
        'credential' => $authenticator->register($options['options']),
        'name' => $name,
    ]);
}

it('needs a verified e-mail address to add a passkey', function (): void {
    [, $token] = userWithToken(['email_verified_at' => null, 'email_first_verified_at' => null]);
    confirmIdentity($token);

    $this->withToken($token)->postJson('/api/v1/auth/passkeys/registration-options')->assertForbidden();
});

it('needs a recent identity confirmation to add a passkey', function (): void {
    [, $token] = userWithToken();

    $this->withToken($token)->postJson('/api/v1/auth/passkeys/registration-options')->assertStatus(423);
});

it('adds a passkey that can then sign in', function (): void {
    Notification::fake();
    [$user, $token] = userWithToken();
    confirmIdentity($token);
    $authenticator = new VirtualAuthenticator;
    $options = registrationOptions($token);

    expect($options['options']['rp']['id'])->toBe('app.test')
        ->and($options['options']['authenticatorSelection']['userVerification'])->toBe('required')
        ->and($options['options']['authenticatorSelection']['residentKey'])->toBe('required');

    storePasskey($token, $options, $authenticator)
        ->assertCreated()
        ->assertJsonPath('data.name', 'MacBook')
        ->assertJsonStructure(['data' => ['id', 'name', 'created_at', 'last_used_at']])
        ->assertJsonMissingPath('data.public_key');

    expect($user->passkeys()->sole()->credential_id)->toBe($authenticator->id());
    Notification::assertSentTo($user, SignInMethodAddedNotification::class);
    expect(AuditLog::query()->where('event', 'auth.passkey.added')->exists())->toBeTrue();

    $this->withHeaders(['Authorization' => ''])
        ->postJson('/api/v1/auth/passkeys/login', passkeyAssertion($authenticator))
        ->assertOk()
        ->assertJsonPath('data.id', $user->id);
});

it('excludes the passkeys the user already has', function (): void {
    [$user, $token] = userWithToken();
    [$passkey] = registerPasskey($user);
    confirmIdentity($token);

    $options = registrationOptions($token);

    expect(array_column($options['options']['excludeCredentials'], 'id'))->toBe([$passkey->credential_id]);
});

it('refuses a registration challenge issued to another user', function (): void {
    [, $tokenA] = userWithToken();
    [$userB, $tokenB] = userWithToken();
    confirmIdentity($tokenA);
    confirmIdentity($tokenB);

    storePasskey($tokenB, registrationOptions($tokenA), new VirtualAuthenticator)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('credential');

    expect($userB->passkeys()->count())->toBe(0);
});

it('refuses a registration challenge used twice', function (): void {
    [, $token] = userWithToken();
    confirmIdentity($token);
    $options = registrationOptions($token);

    storePasskey($token, $options, new VirtualAuthenticator)->assertCreated();
    storePasskey($token, $options, new VirtualAuthenticator)->assertUnprocessable()->assertJsonValidationErrors('credential');
});

it('refuses to register the same credential twice', function (): void {
    [$user, $token] = userWithToken();
    confirmIdentity($token);
    $authenticator = new VirtualAuthenticator;

    storePasskey($token, registrationOptions($token), $authenticator)->assertCreated();
    storePasskey($token, registrationOptions($token), $authenticator)->assertUnprocessable()->assertJsonValidationErrors('credential');

    expect($user->passkeys()->count())->toBe(1);
});

it('needs a name for a passkey', function (): void {
    [, $token] = userWithToken();
    confirmIdentity($token);

    storePasskey($token, registrationOptions($token), new VirtualAuthenticator, name: '')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('name');
});

it('renames a passkey without a confirmation', function (): void {
    [$user, $token] = userWithToken();
    [$passkey] = registerPasskey($user);

    $this->withToken($token)->patchJson("/api/v1/auth/passkeys/{$passkey->id}", ['name' => 'Work laptop'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Work laptop');

    expect($passkey->fresh()->name)->toBe('Work laptop');
});

it('does not show another user’s passkey', function (): void {
    [, $token] = userWithToken();
    confirmIdentity($token);
    $passkey = Passkey::factory()->create();

    $this->withToken($token)->patchJson("/api/v1/auth/passkeys/{$passkey->id}", ['name' => 'Mine now'])->assertNotFound();
    $this->withToken($token)->deleteJson("/api/v1/auth/passkeys/{$passkey->id}")->assertNotFound();

    expect($passkey->fresh())->not->toBeNull();
});

it('needs a recent identity confirmation to remove a passkey', function (): void {
    [$user, $token] = userWithToken();
    [$passkey] = registerPasskey($user);

    $this->withToken($token)->deleteJson("/api/v1/auth/passkeys/{$passkey->id}")->assertStatus(423);
});

it('removes a passkey when another sign-in method is left', function (): void {
    [$user, $token] = userWithToken();
    [$passkey] = registerPasskey($user);
    confirmIdentity($token);

    $this->withToken($token)->deleteJson("/api/v1/auth/passkeys/{$passkey->id}")->assertNoContent();

    expect($passkey->fresh())->toBeNull()
        ->and(AuditLog::query()->where('event', 'auth.passkey.removed')->exists())->toBeTrue();
});

it('does not remove the last way to sign in', function (): void {
    [$user, $token] = userWithToken();
    [$passkey] = registerPasskey($user);
    confirmIdentity($token);
    $user->forceFill(['password' => null])->save();

    $this->withToken($token)->deleteJson("/api/v1/auth/passkeys/{$passkey->id}")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('passkey');

    expect($passkey->fresh())->not->toBeNull();
});

it('removes a passkey when a social account is left', function (): void {
    [$user, $token] = userWithToken();
    [$passkey] = registerPasskey($user);
    SocialIdentity::factory()->for($user)->create();
    confirmIdentity($token);
    $user->forceFill(['password' => null])->save();

    $this->withToken($token)->deleteJson("/api/v1/auth/passkeys/{$passkey->id}")->assertNoContent();
});

it('refuses a credential id longer than the column holds, without a server error', function (): void {
    [$user, $token] = userWithToken();
    confirmIdentity($token);

    // WebAuthn allows ids up to 1023 bytes; base64url of 600 bytes is 800 characters.
    storePasskey($token, registrationOptions($token), new VirtualAuthenticator(credentialIdLength: 600))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('credential');

    expect($user->passkeys()->count())->toBe(0);
});
