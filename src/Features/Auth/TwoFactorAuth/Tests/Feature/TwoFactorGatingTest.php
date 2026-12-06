<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('does not let an unverified account turn on 2FA', function (): void {
    [, $token] = userWithToken(['email_verified_at' => null, 'email_first_verified_at' => null]);

    $this->withToken($token)->postJson('/api/v1/2fa/enable')->assertForbidden();
});

it('lets a verified account turn on 2FA as before', function (): void {
    [, $token] = userWithToken();

    $this->withToken($token)->postJson('/api/v1/2fa/enable')->assertAccepted();
});

it('disables 2FA with the password as before', function (): void {
    [$user, $token] = userWithToken();
    enableTotp($user);

    $this->withToken($token)->postJson('/api/v1/2fa/disable', ['password' => 'Password123!'])->assertOk();

    expect($user->fresh()->hasTwoFactorEnabled())->toBeFalse();
});

it('disables 2FA without the password after a confirmation', function (): void {
    [$user, $token] = userWithToken(['password' => null]);
    enableTotp($user);

    $this->withToken($token)->postJson('/api/v1/auth/confirm', ['code' => currentTotp()])->assertOk();
    $this->withToken($token)->postJson('/api/v1/2fa/disable')->assertOk();

    expect($user->fresh()->hasTwoFactorEnabled())->toBeFalse();
});

it('needs the password to disable 2FA without a confirmation', function (): void {
    [$user, $token] = userWithToken();
    enableTotp($user);

    $this->withToken($token)->postJson('/api/v1/2fa/disable')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('password');

    expect(User::query()->find($user->id)->hasTwoFactorEnabled())->toBeTrue();
});
