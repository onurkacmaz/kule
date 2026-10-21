<?php

namespace Features\Monitoring\Shared\Notifications;

use Carbon\CarbonInterface;
use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class MonitorRecoveredNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Monitor $monitor,
        public ?Incident $incident,
        public string $recoveredAt,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)
            ->subject(__('[Up] :monitor', ['monitor' => $this->monitor->name]))
            ->success()
            ->greeting(__('Hello :name,', ['name' => $notifiable->name]))
            ->line(__('Your monitor **:monitor** is back up.', ['monitor' => $this->monitor->name]))
            ->line(__('Recovered at: :time', ['time' => $this->recoveredAt]));

        if ($this->incident) {
            $message->line(__('Downtime: :duration', ['duration' => $this->formatDuration($this->incident->durationInSeconds())]));
        }

        return $message;
    }

    public function toArray(object $notifiable): array
    {
        return [
            'organization_id' => $this->monitor->organization_id,
            'monitor_id' => $this->monitor->id,
            'monitor_name' => $this->monitor->name,
            'incident_id' => $this->incident?->id,
            'downtime_seconds' => $this->incident?->durationInSeconds(),
        ];
    }

    private function formatDuration(int $seconds): string
    {
        return now()->subSeconds($seconds)->diffForHumans(syntax: CarbonInterface::DIFF_ABSOLUTE, parts: 2);
    }
}
