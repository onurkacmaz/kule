<?php

namespace Features\StatusPage\Shared\Notifications;

use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class StatusPageSubscriptionConfirmation extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public StatusPage $page,
        public string $token,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('Confirm your subscription to :page', ['page' => $this->page->title]))
            ->line(__('You asked to be e-mailed when :page posts an incident or a maintenance.', ['page' => $this->page->title]))
            ->action(__('Confirm subscription'), StatusPageLinks::confirm($this->page, $this->token))
            ->line(__('If you did not ask for it, ignore this e-mail.'));
    }
}
