<?php

use App\Models\User;
use Features\Audit\Infrastructure\Eloquent\Models\AuditLog;
use Features\Auth\Login\Events\LoginSucceeded;
use Features\Auth\Shared\Support\IdentityProof;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Tests\Support\VirtualAuthenticator;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function passkeyLogin(array $assertion): TestResponse
{
    return test()->postJson('/api/v1/auth/passkeys/login', $assertion);
}

it('signs in with a passkey', function (): void {
    Event::fake([LoginSucceeded::class]);
    $user = User::factory()->create();
    [$passkey, $authenticator] = registerPasskey($user);

    passkeyLogin(passkeyAssertion($authenticator))
        ->assertOk()
        ->assertJsonPath('data.id', $user->id)
        ->assertJsonPath('data.two_factor_required', false)
        ->assertJsonStructure(['data' => ['token']]);

    $passkey->refresh();
    expect($passkey->sign_count)->toBe(1)
        ->and($passkey->last_used_at)->not->toBeNull();
    Event::assertDispatched(LoginSucceeded::class, fn (LoginSucceeded $event) => $event->guard === 'passkey' && $event->user->is($user));
});

it('asks any passkey of the site when nobody is signed in', function (): void {
    $options = $this->postJson('/api/v1/auth/passkeys/assertion-options')->assertOk()->json('data.options');

    expect($options['rpId'])->toBe('app.test')
        ->and($options['userVerification'])->toBe('required')
        ->and($options['allowCredentials'] ?? [])->toBe([])
        ->and($options['challenge'])->toBeString()->not->toBeEmpty();
});

it('lists the signed-in user’s passkeys', function (): void {
    [$user, $token] = userWithToken();
    [$passkey] = registerPasskey($user);

    $options = $this->withToken($token)->postJson('/api/v1/auth/passkeys/assertion-options')->assertOk()->json('data.options');

    expect(array_column($options['allowCredentials'], 'id'))->toBe([$passkey->credential_id]);
});

it('accepts a challenge only once', function (): void {
    [, $authenticator] = registerPasskey(User::factory()->create());
    $assertion = passkeyAssertion($authenticator);

    passkeyLogin($assertion)->assertOk();
    passkeyLogin($assertion)->assertUnprocessable()->assertJsonValidationErrors('credential');
});

it('refuses an expired challenge', function (): void {
    [, $authenticator] = registerPasskey(User::factory()->create());
    $assertion = passkeyAssertion($authenticator);

    $this->travel(6)->minutes();

    passkeyLogin($assertion)->assertUnprocessable()->assertJsonValidationErrors('credential');
});

it('refuses an assertion without user verification', function (): void {
    [, $authenticator] = registerPasskey(User::factory()->create());

    passkeyLogin(passkeyAssertion($authenticator, userVerified: false))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('credential');
});

it('refuses an assertion made for another site', function (): void {
    [, $authenticator] = registerPasskey(User::factory()->create());

    passkeyLogin(passkeyAssertion($authenticator, origin: 'https://evil.test'))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('credential');
});

it('refuses an unknown passkey', function (): void {
    passkeyLogin(passkeyAssertion(new VirtualAuthenticator))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('credential');
});

it('refuses a sign counter going backwards, as from a cloned key', function (): void {
    [$passkey, $authenticator] = registerPasskey(User::factory()->create());
    passkeyLogin(passkeyAssertion($authenticator))->assertOk();

    $authenticator->signCount = 0;

    passkeyLogin(passkeyAssertion($authenticator))->assertUnprocessable()->assertJsonValidationErrors('credential');
    expect($passkey->fresh()->sign_count)->toBe(1)
        ->and(AuditLog::query()->where('event', 'auth.passkey.counter_mismatch')->exists())->toBeTrue();
});

it('accepts authenticators that never count', function (): void {
    [$passkey, $authenticator] = registerPasskey(User::factory()->create());

    foreach ([1, 2] as $ignored) {
        $authenticator->signCount = -1;
        passkeyLogin(passkeyAssertion($authenticator))->assertOk();
    }

    expect($passkey->fresh()->sign_count)->toBe(0);
});

it('signs in a user with 2FA without asking for a code', function (): void {
    $user = User::factory()->create();
    enableTotp($user);
    [, $authenticator] = registerPasskey($user);

    passkeyLogin(passkeyAssertion($authenticator))
        ->assertOk()
        ->assertJsonPath('data.two_factor_required', false)
        ->assertJsonStructure(['data' => ['token']]);
});

it('takes a passkey as proof only for the account it belongs to', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    [, $ownersKey] = registerPasskey($owner);
    [, $othersKey] = registerPasskey($other);
    $proofs = app(IdentityProof::class);

    expect($proofs->verify($owner, ['passkey' => passkeyAssertion($othersKey)], 'confirm'))->toBeFalse()
        ->and($proofs->verify($owner, ['passkey' => passkeyAssertion($ownersKey)], 'confirm'))->toBeTrue();
});

it('does not spend the sign-in limit on passkey options', function (): void {
    // The login page asks for options on every visit, to offer passkeys in the
    // e-mail field's autofill. Those visits must not lock out password sign-ins.
    $user = User::factory()->create(['password' => 'Secret-Pass-2026']);

    foreach (range(1, 12) as $visit) {
        $this->postJson('/api/v1/auth/passkeys/assertion-options')->assertOk();
    }

    $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'Secret-Pass-2026'])->assertOk();
});

it('limits passkey options on their own', function (): void {
    foreach (range(1, 30) as $visit) {
        $this->postJson('/api/v1/auth/passkeys/assertion-options')->assertOk();
    }

    $this->postJson('/api/v1/auth/passkeys/assertion-options')->assertTooManyRequests();
});
