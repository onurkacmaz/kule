<?php

namespace Features\Monitoring\Shared\Notifications;

use Features\Monitoring\Shared\Alerting\Alert;
use Features\Monitoring\Shared\Alerting\AlertPresenter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * An alert e-mailed to a team member, in their language: certificate and
 * domain expirations, slow monitors, escalations.
 */
class MonitorAlertNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Alert $alert,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = app(AlertPresenter::class)->present($this->alert, app()->getLocale());

        $mail = (new MailMessage)
            ->subject($message->title)
            ->greeting(__('Hello :name,', ['name' => $notifiable->name]))
            ->line($message->summary);

        if ($message->severity() === 'critical') {
            $mail->error();
        }

        foreach ($message->facts as $label => $value) {
            $mail->line("{$label}: {$value}");
        }

        if ($message->link) {
            $mail->action($message->linkLabel, $message->link);
        }

        return $mail;
    }

    public function toArray(object $notifiable): array
    {
        return [
            'organization_id' => $this->alert->organizationId,
            'kind' => $this->alert->kind->value,
            'monitor_id' => $this->alert->monitorId,
            'monitor_name' => $this->alert->monitorName,
            'incident_id' => $this->alert->incidentId,
            'details' => $this->alert->details,
        ];
    }
}
