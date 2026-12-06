<?php

namespace Features\Auth\Shared\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent right away (not queued): the person is waiting for it on screen.
 */
class EmailCodeNotification extends Notification
{
    use Queueable;

    public function __construct(
        public readonly string $code,
        public readonly int $minutes,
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
            ->subject(__('Your confirmation code'))
            ->greeting(__('Hello :name!', ['name' => $notifiable->name]))
            ->line(__('Use this code to confirm it is you:'))
            ->line('**'.$this->code.'**')
            ->line(__('The code is valid for :minutes minutes and can be used once.', ['minutes' => $this->minutes]))
            ->line(__('If you did not ask for this code, someone may be using your account: change your password and sign out of your other devices.'))
            ->salutation(__('Best regards, :app', ['app' => config('app.name')]));
    }

    /**
     * The code itself is never stored with the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [];
    }
}
