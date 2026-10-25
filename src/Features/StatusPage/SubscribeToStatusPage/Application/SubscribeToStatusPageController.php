<?php

namespace Features\StatusPage\SubscribeToStatusPage\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Shared\Support\MonitoringLimits;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPageSubscriber;
use Features\StatusPage\Shared\Jobs\DeliverSubscriberWebhookJob;
use Features\StatusPage\Shared\Notifications\StatusPageSubscriptionConfirmation;
use Features\StatusPage\Shared\Support\PublicStatusPageAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Infrastructure\Security\Rules\SafeUrl;

#[Group('Status Pages')]
class SubscribeToStatusPageController
{
    /**
     * Subscribe to a status page by e-mail, Slack or webhook.
     *
     * `channel` is `email` (the default), `slack` or `webhook`. An e-mail
     * gets a confirmation first; nothing else is sent until it is confirmed,
     * and the answer is the same whether the address was subscribed before or
     * not. Slack and webhooks take a `webhook_url` and are subscribed at once.
     * Needs the page's plan to include subscriptions.
     *
     * @unauthenticated
     */
    public function __invoke(Request $request, string $slug): JsonResponse
    {
        $request->merge(['channel' => $request->input('channel', 'email')]);
        $data = $request->validate([
            'channel' => ['sometimes', Rule::in(StatusPageSubscriber::CHANNELS)],
            'email' => ['exclude_unless:channel,email', 'required', 'string', 'email:rfc', 'max:255'],
            'webhook_url' => ['exclude_if:channel,email', 'required_unless:channel,email', 'string', 'url:https', 'max:2048', new SafeUrl,
                function (string $attribute, mixed $value, \Closure $fail) use ($request): void {
                    if ($request->input('channel') === 'slack' && strtolower((string) parse_url((string) $value, PHP_URL_HOST)) !== 'hooks.slack.com') {
                        $fail(__('The webhook URL must point to :hosts.', ['hosts' => 'hooks.slack.com']));
                    }
                }],
        ]);
        $page = PublicStatusPageAccess::bySlug($slug);
        PublicStatusPageAccess::ensureAllowed($page, $request->header(PublicStatusPageAccess::TOKEN_HEADER));

        if (! PublicStatusPageAccess::organizationHas($page, MonitoringLimits::FEATURE_STATUS_PAGE_SUBSCRIBERS)) {
            PublicStatusPageAccess::notFound();
        }

        if (($data['channel'] ?? 'email') !== 'email') {
            return $this->subscribeWebhook($page, $data['channel'], $data['webhook_url']);
        }

        $subscriber = StatusPageSubscriber::query()->firstOrNew([
            'status_page_id' => $page->id,
            'email' => Str::lower($data['email']),
        ]);

        if (! $subscriber->confirmed_at) {
            $subscriber->token = Str::random(40);
            $subscriber->save();

            Notification::route('mail', $subscriber->email)->notify(new StatusPageSubscriptionConfirmation($page, $subscriber->token));
        }

        return response()->json([
            'status' => 'success',
            'message' => __('Check your inbox to confirm the subscription.'),
        ], 202);
    }

    /**
     * Webhooks are subscribed at once: whoever has the URL owns the
     * destination. A first message confirms it works.
     */
    private function subscribeWebhook(StatusPage $page, string $channel, string $url): JsonResponse
    {
        $subscriber = StatusPageSubscriber::query()->firstOrNew([
            'status_page_id' => $page->id,
            'webhook_hash' => StatusPageSubscriber::hashUrl($url),
        ]);

        $subscriber->fill([
            'channel' => $channel,
            'webhook_url' => $url,
            'token' => $subscriber->token ?? Str::random(40),
            'confirmed_at' => $subscriber->confirmed_at ?? now(),
        ])->save();

        DeliverSubscriberWebhookJob::dispatch($subscriber->id, __('Subscribed to :title', ['title' => $page->title]), [
            __('This channel now receives the incidents and maintenance of :title.', ['title' => $page->title]),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => __('Subscribed. Updates are posted to the webhook.'),
        ], 201);
    }
}
