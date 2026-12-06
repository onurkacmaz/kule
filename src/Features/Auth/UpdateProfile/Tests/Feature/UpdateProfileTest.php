<?php

use App\Models\User;
use Features\Auth\UpdateProfile\Notifications\EmailChangedNotification;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    $this->user = User::factory()->create([
        'name' => 'Ayşe Demir',
        'email' => 'ayse@example.com',
        'password' => 'secret-password',
    ]);
});

it('changes the name', function () {
    $this->actingAs($this->user, 'sanctum')
        ->putJson(route('api.v1.auth.profile.update'), ['name' => '  Ayşe Yılmaz  '])
        ->assertOk()
        ->assertJsonPath('data.name', 'Ayşe Yılmaz')
        ->assertJsonPath('message', 'Profile updated.');

    expect($this->user->fresh())
        ->name->toBe('Ayşe Yılmaz')
        ->email_verified_at->not->toBeNull();
    Notification::assertNothingSent();
});

it('changes the e-mail address with the current password and asks to verify it', function () {
    $this->actingAs($this->user, 'sanctum')
        ->putJson(route('api.v1.auth.profile.update'), [
            'email' => 'Ayse.Demir@Example.com',
            'current_password' => 'secret-password',
        ])
        ->assertOk()
        ->assertJsonPath('data.email', 'ayse.demir@example.com')
        ->assertJsonPath('data.email_verified_at', null);

    $user = $this->user->fresh();
    expect($user->email)->toBe('ayse.demir@example.com')
        ->and($user->hasVerifiedEmail())->toBeFalse();

    Notification::assertSentTo($user, VerifyEmail::class);
    Notification::assertSentOnDemand(
        EmailChangedNotification::class,
        fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === 'ayse@example.com'
            && $notification->newEmail === 'ayse.demir@example.com',
    );
});

it('needs the current password to change the e-mail address', function () {
    $this->actingAs($this->user, 'sanctum')
        ->putJson(route('api.v1.auth.profile.update'), ['email' => 'new@example.com'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('current_password');

    $this->actingAs($this->user, 'sanctum')
        ->putJson(route('api.v1.auth.profile.update'), ['email' => 'new@example.com', 'current_password' => 'wrong'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('current_password');

    expect($this->user->fresh()->email)->toBe('ayse@example.com');
    Notification::assertNothingSent();
});

it('does not need the password when the e-mail address stays the same', function () {
    $this->actingAs($this->user, 'sanctum')
        ->putJson(route('api.v1.auth.profile.update'), ['name' => 'Ayşe', 'email' => 'AYSE@example.com'])
        ->assertOk();

    expect($this->user->fresh()->hasVerifiedEmail())->toBeTrue();
    Notification::assertNothingSent();
});

it('rejects an e-mail address another account uses', function () {
    User::factory()->create(['email' => 'taken@example.com']);

    $this->actingAs($this->user, 'sanctum')
        ->putJson(route('api.v1.auth.profile.update'), [
            'email' => 'Taken@example.com',
            'current_password' => 'secret-password',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('email');
});

it('rejects an empty name', function () {
    $this->actingAs($this->user, 'sanctum')
        ->putJson(route('api.v1.auth.profile.update'), ['name' => '   '])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('name');
});

it('requires authentication', function () {
    $this->putJson(route('api.v1.auth.profile.update'), ['name' => 'Someone'])->assertUnauthorized();
});

it('describes the e-mail change to the previous address', function () {
    $mail = (new EmailChangedNotification('Ayşe Demir', 'new@example.com'))->toMail(new stdClass);

    expect($mail->subject)->toBe('Your e-mail address was changed')
        ->and(implode(' ', $mail->introLines))->toContain('new@example.com');
});

it('changes the e-mail address without the password after a confirmation', function () {
    [$user, $token] = userWithToken(['password' => null]);
    Notification::fake();
    $this->withToken($token)->postJson('/api/v1/auth/confirm/email-code')->assertAccepted();
    $this->withToken($token)->postJson('/api/v1/auth/confirm', ['email_code' => sentEmailCode($user)])->assertOk();

    $this->withToken($token)
        ->putJson(route('api.v1.auth.profile.update'), ['email' => 'confirmed@example.com'])
        ->assertOk()
        ->assertJsonPath('data.email', 'confirmed@example.com');
});

it('keeps the first verification when the e-mail address changes', function () {
    [$user, $token] = userWithToken();
    $first = $user->email_first_verified_at;

    $this->withToken($token)
        ->putJson(route('api.v1.auth.profile.update'), ['email' => 'moved@example.com', 'current_password' => 'Password123!'])
        ->assertOk();

    $user->refresh();
    expect($user->email_verified_at)->toBeNull()
        ->and($user->email_first_verified_at?->equalTo($first))->toBeTrue();
});
