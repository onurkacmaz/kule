<?php

use Features\Auth\Shared\Infrastructure\Eloquent\Models\Passkey;
use Features\Auth\Shared\Support\IdentityConfirmation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('lists only the e-mail code for a user without a password, passkey or 2FA', function (): void {
    [, $token] = userWithToken(['password' => null]);

    $this->withToken($token)->getJson('/api/v1/auth/confirm/methods')
        ->assertOk()
        ->assertJsonPath('data.methods', ['email_code']);
});

it('lists every method the user has', function (): void {
    [$user, $token] = userWithToken();
    enableTotp($user);
    Passkey::factory()->for($user)->create();

    $this->withToken($token)->getJson('/api/v1/auth/confirm/methods')
        ->assertOk()
        ->assertJsonPath('data.methods', ['password', 'passkey', 'totp', 'email_code']);
});

it('rejects a wrong password', function (): void {
    [, $token, $accessToken] = userWithToken();

    $this->withToken($token)->postJson('/api/v1/auth/confirm', ['password' => 'wrong'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('proof');

    expect(IdentityConfirmation::isConfirmed($accessToken))->toBeFalse();
});

it('confirms with the password', function (): void {
    [, $token, $accessToken] = userWithToken();

    $this->withToken($token)->postJson('/api/v1/auth/confirm', ['password' => 'Password123!'])
        ->assertOk()
        ->assertJsonStructure(['data' => ['confirmed_until']]);

    expect(IdentityConfirmation::isConfirmed($accessToken))->toBeTrue();
});

it('confirms with a code sent by e-mail, once', function (): void {
    Notification::fake();
    [$user, $token] = userWithToken(['password' => null]);

    $this->withToken($token)->postJson('/api/v1/auth/confirm/email-code')->assertAccepted();
    $code = sentEmailCode($user);

    $this->withToken($token)->postJson('/api/v1/auth/confirm', ['email_code' => $code])->assertOk();
    $this->withToken($token)->postJson('/api/v1/auth/confirm', ['email_code' => $code])->assertUnprocessable();
});

it('burns the e-mail code after five wrong attempts', function (): void {
    Notification::fake();
    [$user, $token] = userWithToken();

    $this->withToken($token)->postJson('/api/v1/auth/confirm/email-code')->assertAccepted();
    $code = sentEmailCode($user);
    $wrong = $code === '000000' ? '111111' : '000000';

    foreach (range(1, 5) as $ignored) {
        $this->withToken($token)->postJson('/api/v1/auth/confirm', ['email_code' => $wrong])->assertUnprocessable();
    }

    $this->withToken($token)->postJson('/api/v1/auth/confirm', ['email_code' => $code])->assertUnprocessable();
});

it('confirms with a TOTP code and refuses to replay it', function (): void {
    [$user, $token] = userWithToken();
    enableTotp($user);
    $code = currentTotp();

    $this->withToken($token)->postJson('/api/v1/auth/confirm', ['code' => $code])->assertOk();

    $otherToken = $user->createToken('other')->plainTextToken;
    $this->withToken($otherToken)->postJson('/api/v1/auth/confirm', ['code' => $code])->assertUnprocessable();
});

it('does not accept a TOTP code from a user without 2FA', function (): void {
    [, $token] = userWithToken();

    $this->withToken($token)
        ->postJson('/api/v1/auth/confirm', ['code' => currentTotp()])
        ->assertUnprocessable();
});

it('expires the confirmation after ten minutes', function (): void {
    [, $token, $accessToken] = userWithToken();

    $this->withToken($token)->postJson('/api/v1/auth/confirm', ['password' => 'Password123!'])->assertOk();
    $this->travel(11)->minutes();

    expect(IdentityConfirmation::isConfirmed($accessToken))->toBeFalse();
});

it('confirms only the token that was used', function (): void {
    [$user, $token] = userWithToken();
    $other = $user->createToken('other')->accessToken;

    $this->withToken($token)->postJson('/api/v1/auth/confirm', ['password' => 'Password123!'])->assertOk();

    expect(IdentityConfirmation::isConfirmed($other))->toBeFalse();
});

it('guards routes until the identity is confirmed', function (): void {
    Route::middleware(['api', 'auth:sanctum', 'identity.confirmed'])
        ->get('/api/v1/testing/confirmed', fn () => response()->json(['ok' => true]));
    [, $token] = userWithToken();

    $this->withToken($token)->getJson('/api/v1/testing/confirmed')
        ->assertStatus(423)
        ->assertJsonPath('data.confirmation_required', true);

    $this->withToken($token)->postJson('/api/v1/auth/confirm', ['password' => 'Password123!'])->assertOk();

    $this->withToken($token)->getJson('/api/v1/testing/confirmed')->assertOk();
});

it('requires authentication', function (): void {
    $this->postJson('/api/v1/auth/confirm', ['password' => 'x'])->assertUnauthorized();
});

it('stops accepting TOTP codes after five wrong ones', function (): void {
    [$user, $token] = userWithToken();
    enableTotp($user);

    foreach (['000000', '111111', '222222', '333333', '444444'] as $wrong) {
        $this->withToken($token)->postJson('/api/v1/auth/confirm', ['code' => $wrong])->assertUnprocessable();
    }

    $this->withToken($token)->postJson('/api/v1/auth/confirm', ['code' => currentTotp()])->assertUnprocessable();
});
