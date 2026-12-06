<?php

namespace Features\Auth\Shared\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the account owner that a new way to sign in was added, so an
 * unexpected one can be noticed and removed.
 */
class SignInMethodAddedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  string  $method  What was added, e.g. "GitHub" or "a passkey (MacBook)".
     */
    public function __construct(
        public readonly string $method,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('A new way to sign in was added to your account'))
            ->greeting(__('Hello :name!', ['name' => $notifiable->name]))
            ->line(__('You can now sign in with :method.', ['method' => $this->method]))
            ->action(__('Manage Security Settings'), config('app.frontend_url').'/settings/security')
            ->line(__('If this was not you, remove it from your security settings and change your password.'))
            ->salutation(__('Best regards, :app', ['app' => config('app.name')]));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return ['method' => $this->method];
    }
}
