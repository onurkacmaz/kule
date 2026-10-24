<?php

namespace Features\Monitoring\Shared\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class WeeklyReportNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  list<array{name: string, uptime_percentage: float|null, incidents: int}>  $monitors
     */
    public function __construct(
        public string $organization,
        public string $from,
        public string $to,
        public array $monitors,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $incidents = array_sum(array_column($this->monitors, 'incidents'));

        $mail = (new MailMessage)
            ->subject(__('Weekly uptime report: :organization', ['organization' => $this->organization]))
            ->greeting(__('Hello :name,', ['name' => $notifiable->name]))
            ->line(__('Your monitors from :from to :to:', ['from' => $this->from, 'to' => $this->to]))
            ->line(trans_choice('{0} No incidents.|{1} 1 incident.|[2,*] :count incidents.', $incidents, ['count' => $incidents]));

        foreach ($this->monitors as $monitor) {
            $mail->line(sprintf(
                '%s: %s · %s',
                $monitor['name'],
                $monitor['uptime_percentage'] === null ? __('no data') : rtrim(rtrim(number_format($monitor['uptime_percentage'], 3, '.', ''), '0'), '.').'%',
                trans_choice('{0} no incidents|{1} 1 incident|[2,*] :count incidents', $monitor['incidents'], ['count' => $monitor['incidents']]),
            ));
        }

        return $mail->action(__('View reports'), rtrim((string) (config('app.frontend_url') ?: config('app.url')), '/').'/reports');
    }
}
