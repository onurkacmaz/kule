<?php

namespace Features\Monitoring\Shared\Notifications;

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class MonitorDownNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Monitor $monitor,
        public Incident $incident,
        public string $startedAt,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('[Down] :monitor', ['monitor' => $this->monitor->name]))
            ->error()
            ->greeting(__('Hello :name,', ['name' => $notifiable->name]))
            ->line(__('Your monitor **:monitor** is down.', ['monitor' => $this->monitor->name]))
            ->line(__('Target: :target', ['target' => $this->monitor->url ?? __('heartbeat')]))
            ->line(__('Cause: :cause', ['cause' => $this->incident->cause ?? __('Unknown')]))
            ->line(__('Started at: :time', ['time' => $this->startedAt]))
            ->action(__('View incident'), rtrim((string) (config('app.frontend_url') ?: config('app.url')), '/').'/incidents/'.$this->incident->id);
    }

    public function toArray(object $notifiable): array
    {
        return [
            'organization_id' => $this->monitor->organization_id,
            'monitor_id' => $this->monitor->id,
            'monitor_name' => $this->monitor->name,
            'incident_id' => $this->incident->id,
            'cause' => $this->incident->cause,
        ];
    }
}
