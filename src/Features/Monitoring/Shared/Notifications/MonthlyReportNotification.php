<?php

namespace Features\Monitoring\Shared\Notifications;

use Features\Monitoring\Shared\Support\Reports\ReportCharts;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Last month's report: the headline figures in the mail, the monitor table as
 * CSV and the printed report as PDF (when the server could print it).
 */
class MonthlyReportNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  array{uptime_percentage: float|null, incidents: int, downtime_seconds: int, mttr_seconds: int|null, monitors: int}  $totals
     * @param  string|null  $pdf  base64: queued notifications are serialized, raw PDF bytes are not safe there
     */
    public function __construct(
        public string $organization,
        public string $month,
        public string $from,
        public string $to,
        public array $totals,
        public string $csv,
        public ?string $pdf,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject(__('Monthly uptime report for :month: :organization', ['month' => $this->month, 'organization' => $this->organization]))
            ->greeting(__('Hello :name,', ['name' => $notifiable->name]))
            ->line(__('Your monitors from :from to :to:', ['from' => $this->from, 'to' => $this->to]))
            ->line(__('Uptime: :uptime', ['uptime' => ReportCharts::percent($this->totals['uptime_percentage'])]))
            ->line(trans_choice('{0} No incidents.|{1} 1 incident.|[2,*] :count incidents.', $this->totals['incidents'], ['count' => $this->totals['incidents']]))
            ->line(__('Downtime: :downtime · mean time to recovery: :mttr', [
                'downtime' => ReportCharts::duration($this->totals['downtime_seconds']),
                'mttr' => ReportCharts::duration($this->totals['mttr_seconds']),
            ]))
            ->line($this->pdf === null
                ? __('The monitor table is attached as CSV.')
                : __('The full report is attached as PDF, the monitor table as CSV.'))
            ->attachData($this->csv, "report-{$this->from}-{$this->to}.csv", ['mime' => 'text/csv']);

        if ($this->pdf !== null) {
            $mail->attachData((string) base64_decode($this->pdf, true), "report-{$this->from}-{$this->to}.pdf", ['mime' => 'application/pdf']);
        }

        return $mail->action(__('View reports'), rtrim((string) (config('app.frontend_url') ?: config('app.url')), '/').'/reports');
    }
}
