<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('changes the password with the current password', function (): void {
    [$user, $token] = userWithToken();

    $this->withToken($token)->putJson('/api/v1/auth/password', [
        'current_password' => 'Password123!',
        'password' => 'NewPassword456!',
        'password_confirmation' => 'NewPassword456!',
    ])->assertOk();

    expect(Hash::check('NewPassword456!', $user->fresh()->password))->toBeTrue();
});

it('changes the password without the current one after a confirmation', function (): void {
    [$user, $token] = userWithToken();
    confirmIdentity($token);

    $this->withToken($token)->putJson('/api/v1/auth/password', [
        'password' => 'NewPassword456!',
        'password_confirmation' => 'NewPassword456!',
    ])->assertOk();

    expect(Hash::check('NewPassword456!', $user->fresh()->password))->toBeTrue();
});

it('needs the current password without a confirmation', function (): void {
    [, $token] = userWithToken();

    $this->withToken($token)->putJson('/api/v1/auth/password', [
        'password' => 'NewPassword456!',
        'password_confirmation' => 'NewPassword456!',
    ])->assertUnprocessable()->assertJsonValidationErrors('current_password');
});

it('lets a user without a password set one after a confirmation, then sign in with it', function (): void {
    Notification::fake();
    [$user, $token] = userWithToken(['password' => null]);

    $this->withToken($token)->postJson('/api/v1/auth/confirm/email-code')->assertAccepted();
    $this->withToken($token)->postJson('/api/v1/auth/confirm', ['email_code' => sentEmailCode($user)])->assertOk();

    $this->withToken($token)->putJson('/api/v1/auth/password', [
        'password' => 'FirstPassword789!',
        'password_confirmation' => 'FirstPassword789!',
    ])->assertOk();

    $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'FirstPassword789!'])->assertOk();
});

it('does not let a user without a password sign in with any password', function (): void {
    $user = User::factory()->create(['password' => null]);

    $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => ''])->assertUnprocessable();
    $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'anything'])
        ->assertUnauthorized()
        ->assertJsonPath('message', 'Invalid email or password.');
});
