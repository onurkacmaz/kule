<?php

namespace Features\Monitoring\Shared\Notifications;

use Features\Monitoring\Shared\Alerting\AlertMessage;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * An alert e-mailed to the addresses of an e-mail notification channel. It is
 * already written in the organization's language.
 */
class ChannelAlertMail extends Notification
{
    public function __construct(
        public AlertMessage $message,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->subject($this->message->title)->line($this->message->summary);

        match ($this->message->severity()) {
            'critical' => $mail->error(),
            'success' => $mail->success(),
            default => null,
        };

        foreach ($this->message->facts as $label => $value) {
            $mail->line("{$label}: {$value}");
        }

        if ($this->message->link) {
            $mail->action($this->message->linkLabel, $this->message->link);
        }

        return $mail;
    }
}
