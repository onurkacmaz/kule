<?php

namespace Features\StatusPage\Shared\Notifications;

use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * News of a status page for its subscribers: an incident, an update on it,
 * its resolution or a planned maintenance.
 */
class StatusPageUpdateMail extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  list<string>  $lines
     */
    public function __construct(
        public StatusPage $page,
        public string $subject,
        public array $lines,
        public string $token,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->subject("[{$this->page->title}] {$this->subject}");

        foreach ($this->lines as $line) {
            $mail->line($line);
        }

        return $mail
            ->action(__('View status page'), $this->page->publicUrl())
            ->line(__('Unsubscribe: :url', ['url' => StatusPageLinks::unsubscribe($this->page, $this->token)]));
    }
}
