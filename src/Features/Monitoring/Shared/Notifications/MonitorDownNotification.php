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
            ->subject("[Down] {$this->monitor->name}")
            ->error()
            ->greeting('Hello '.$notifiable->name.',')
            ->line("Your monitor **{$this->monitor->name}** is down.")
            ->line('Target: '.($this->monitor->url ?? 'heartbeat'))
            ->line('Cause: '.($this->incident->cause ?? 'Unknown'))
            ->line("Started at: {$this->startedAt}")
            ->action('View incident', rtrim((string) (config('app.frontend_url') ?: config('app.url')), '/').'/incidents/'.$this->incident->id);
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
