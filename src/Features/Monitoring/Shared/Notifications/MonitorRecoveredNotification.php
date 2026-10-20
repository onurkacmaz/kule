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
            ->subject("[Up] {$this->monitor->name}")
            ->success()
            ->greeting('Hello '.$notifiable->name.',')
            ->line("Your monitor **{$this->monitor->name}** is back up.")
            ->line("Recovered at: {$this->recoveredAt}");

        if ($this->incident) {
            $message->line('Downtime: '.$this->formatDuration($this->incident->durationInSeconds()));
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
