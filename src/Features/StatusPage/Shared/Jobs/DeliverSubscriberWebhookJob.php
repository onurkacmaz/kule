<?php

namespace Features\StatusPage\Shared\Jobs;

use Features\Monitoring\Shared\Alerting\ChannelDeliveryFailed;
use Features\Monitoring\Shared\Alerting\Drivers\SendsHttpRequests;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPageSubscriber;
use Features\StatusPage\Shared\Notifications\StatusPageLinks;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Posts a status page update to a Slack or generic webhook subscriber.
 */
class DeliverSubscriberWebhookJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SendsHttpRequests;

    public int $tries = 3;

    /**
     * @param  list<string>  $lines
     */
    public function __construct(
        public string $subscriberId,
        public string $subject,
        public array $lines,
    ) {}

    public function backoff(): array
    {
        return [30, 120];
    }

    /**
     * @throws ChannelDeliveryFailed
     */
    public function handle(): void
    {
        $subscriber = StatusPageSubscriber::query()->find($this->subscriberId);
        /** @var StatusPage|null $page */
        $page = $subscriber ? StatusPage::query()->withoutOrganization()->find($subscriber->status_page_id) : null;

        if (! $subscriber || ! $page || ! $subscriber->webhook_url) {
            return;
        }

        $unsubscribe = StatusPageLinks::unsubscribe($page, $subscriber->token);
        $url = $subscriber->webhook_url;

        $payload = $subscriber->channel === 'slack'
            ? ['text' => implode("\n", [
                "*[{$page->title}] {$this->subject}*",
                ...$this->lines,
                '<'.$page->publicUrl().'|'.__('View status page').'> · <'.$unsubscribe.'|'.__('Unsubscribe').'>',
            ])]
            : [
                'event' => 'status_page.update',
                'status_page' => ['title' => $page->title, 'slug' => $page->slug, 'url' => $page->publicUrl()],
                'subject' => $this->subject,
                'lines' => $this->lines,
                'unsubscribe_url' => $unsubscribe,
                'sent_at' => now()->toIso8601String(),
            ];

        $this->request($url, fn ($http) => $http->post($url, $payload));
    }
}
