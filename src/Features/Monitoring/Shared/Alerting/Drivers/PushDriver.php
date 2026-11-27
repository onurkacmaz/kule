<?php

namespace Features\Monitoring\Shared\Alerting\Drivers;

use App\Models\Organization;
use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Features\Monitoring\Infrastructure\Eloquent\Models\PushSubscription;
use Features\Monitoring\Shared\Alerting\AlertMessage;
use Features\Monitoring\Shared\Alerting\ChannelDeliveryFailed;
use Features\Monitoring\Shared\Support\TeamRecipients;
use Features\Monitoring\Shared\Support\WebPushClient;
use Illuminate\Support\Collection;
use Minishlink\WebPush\MessageSentReport;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

/**
 * Native notifications on the phones and browsers that installed the Kule
 * PWA: one message per stored subscription of the channel's target users.
 */
class PushDriver implements ChannelDriver
{
    /**
     * Web Push rejects payloads over 4 KB; the body is trimmed to stay well
     * under this.
     */
    private const int PAYLOAD_LIMIT = 3072;

    public function __construct(
        private readonly WebPush $webPush,
    ) {}

    public function send(NotificationChannel $channel, AlertMessage $message): void
    {
        if (! WebPushClient::enabled()) {
            throw new ChannelDeliveryFailed('Web push is not configured on this server.');
        }

        $subscriptions = $this->subscriptions($channel);

        if ($subscriptions->isEmpty()) {
            return;
        }

        $payload = $this->payload($message);

        foreach ($subscriptions as $subscription) {
            $this->webPush->queueNotification(
                new Subscription($subscription->endpoint, $subscription->p256dh, $subscription->auth, 'aes128gcm'),
                $payload,
            );
        }

        $failures = [];
        $delivered = [];

        foreach ($this->webPush->flush() as $report) {
            /** @var MessageSentReport $report */
            $hash = PushSubscription::hashEndpoint($report->getEndpoint());

            // A gone subscription (404 or 410): the browser revoked the
            // permission, so the device is dropped, not counted as a failure.
            if ($report->isSubscriptionExpired()) {
                PushSubscription::query()->withoutOrganization()->where('endpoint_hash', $hash)->delete();

                continue;
            }

            if ($report->isSuccess()) {
                $delivered[] = $hash;

                continue;
            }

            // Endpoints are credentials: the error only keeps their host.
            $host = (string) (parse_url($report->getEndpoint(), PHP_URL_HOST) ?: 'unknown host');
            $failures[] = "{$host}: {$report->getReason()}";
        }

        if ($delivered !== []) {
            PushSubscription::query()->withoutOrganization()
                ->whereIn('endpoint_hash', $delivered)
                ->update(['last_used_at' => now()]);
        }

        // One working device is enough: the team saw the alert.
        if ($failures !== [] && count($failures) === $subscriptions->count()) {
            throw new ChannelDeliveryFailed('The push notifications could not be sent: '.implode('; ', $failures));
        }
    }

    /**
     * The subscriptions of the users the channel follows, in this
     * organization: people no longer on the team are left out, even when
     * their id was chosen while they were members.
     *
     * @return Collection<int, PushSubscription>
     */
    private function subscriptions(NotificationChannel $channel): Collection
    {
        /** @var Organization|null $organization */
        $organization = Organization::query()->find($channel->organization_id);

        if ($organization === null) {
            return collect();
        }

        $userIds = array_values(array_unique(array_map('strval', (array) ($channel->config['user_ids'] ?? []))));

        if ($userIds === []) {
            // Nobody chosen: everyone who manages incidents, like the team e-mail.
            $userIds = TeamRecipients::for($organization)->pluck('id')->all();
        } else {
            // Former members stop being targets even when their id is still
            // in the channel's configuration.
            $members = $organization->users()->pluck('users.id')->push($organization->owner_id)->filter()->all();
            $userIds = array_values(array_intersect($userIds, $members));
        }

        return PushSubscription::query()
            ->forOrganization($channel->organization_id)
            ->whereIn('user_id', $userIds)
            ->get();
    }

    /**
     * What the service worker turns into a notification: short, in the
     * language of the organization, with a link that acknowledges the
     * incident straight from the notification.
     */
    private function payload(AlertMessage $message): string
    {
        $cause = $message->facts[__('Cause', [], $message->locale)] ?? null;

        $payload = [
            'title' => $message->summary,
            'body' => $cause === null ? null : (string) $cause,
            'url' => $message->link,
            'acknowledge_url' => $message->acknowledgeLink,
            'acknowledge_label' => $message->acknowledgeLabel,
            // Replaces the notification of the same incident, so a recovery
            // covers the outage it closes.
            'tag' => $message->dedupKey,
        ];

        return $this->encode($payload);
    }

    /**
     * The payload as JSON, with the body trimmed when the alert outgrew
     * what Web Push accepts.
     *
     * @param  array<string, string|null>  $payload
     */
    private function encode(array $payload): string
    {
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($json === false || strlen($json) <= self::PAYLOAD_LIMIT) {
            return $json === false ? '{}' : $json;
        }

        $body = (string) ($payload['body'] ?? '');
        $payload['body'] = '';

        // The quotes around the body cost two bytes of the budget.
        $budget = self::PAYLOAD_LIMIT - strlen((string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) - 2;
        $payload['body'] = mb_strcut($body, 0, max(0, $budget));

        return (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
