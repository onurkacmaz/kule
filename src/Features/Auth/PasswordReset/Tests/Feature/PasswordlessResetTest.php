<?php

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('sends a reset link to an account without a password', function (): void {
    Notification::fake();
    $user = User::factory()->create(['password' => null]);

    $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])->assertOk();

    Notification::assertSentTo($user, ResetPassword::class);
});

it('lets an account without a password set its first one through a reset', function (): void {
    $user = User::factory()->create(['password' => null]);
    $token = Password::broker()->createToken($user);

    $this->postJson('/api/v1/auth/reset-password', [
        'email' => $user->email,
        'token' => $token,
        'password' => 'FirstPassword789!',
        'password_confirmation' => 'FirstPassword789!',
    ])->assertOk();

    expect(Hash::check('FirstPassword789!', $user->fresh()->password))->toBeTrue();
});
