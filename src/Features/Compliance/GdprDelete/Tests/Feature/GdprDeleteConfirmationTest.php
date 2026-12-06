<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('deletes the account with the password as before', function (): void {
    [$user, $token] = userWithToken();

    $this->withToken($token)->deleteJson('/api/v1/gdpr/delete', ['password' => 'Password123!'])->assertSuccessful();

    expect(User::query()->find($user->id))->toBeNull();
});

it('deletes a password-less account after a confirmation', function (): void {
    Notification::fake();
    [$user, $token] = userWithToken(['password' => null]);

    $this->withToken($token)->postJson('/api/v1/auth/confirm/email-code')->assertAccepted();
    $this->withToken($token)->postJson('/api/v1/auth/confirm', ['email_code' => sentEmailCode($user)])->assertOk();
    $this->withToken($token)->deleteJson('/api/v1/gdpr/delete')->assertSuccessful();

    expect(User::query()->find($user->id))->toBeNull();
});

it('needs the password to delete the account without a confirmation', function (): void {
    [$user, $token] = userWithToken();

    $this->withToken($token)->deleteJson('/api/v1/gdpr/delete')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('password');

    expect(User::query()->find($user->id))->not->toBeNull();
});
