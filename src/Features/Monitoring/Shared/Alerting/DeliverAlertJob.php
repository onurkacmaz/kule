<?php

namespace Features\Monitoring\Shared\Alerting;

use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Delivers an alert through one channel, retried a few times: a chat service
 * that is briefly unavailable should not lose an outage alert.
 */
class DeliverAlertJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public function __construct(
        public string $channelId,
        public Alert $alert,
    ) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(AlertDelivery $delivery): void
    {
        /** @var NotificationChannel|null $channel */
        $channel = NotificationChannel::query()->withoutOrganization()->find($this->channelId);

        if (! $channel || ! $channel->is_enabled) {
            return;
        }

        $delivery->deliver($channel, $this->alert);
    }
}
