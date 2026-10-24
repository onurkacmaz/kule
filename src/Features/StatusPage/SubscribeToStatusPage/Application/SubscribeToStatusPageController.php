<?php

namespace Features\StatusPage\SubscribeToStatusPage\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Shared\Support\MonitoringLimits;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPageSubscriber;
use Features\StatusPage\Shared\Notifications\StatusPageSubscriptionConfirmation;
use Features\StatusPage\Shared\Support\PublicStatusPageAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

#[Group('Status Pages')]
class SubscribeToStatusPageController
{
    /**
     * Subscribe to a status page by e-mail.
     *
     * A confirmation e-mail is sent first; nothing else is sent until it is
     * confirmed. The answer is the same whether the address was subscribed
     * before or not. Needs the page's plan to include subscriptions.
     *
     * @unauthenticated
     */
    public function __invoke(Request $request, string $slug): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'email:rfc', 'max:255']]);
        $page = PublicStatusPageAccess::bySlug($slug);
        PublicStatusPageAccess::ensureAllowed($page, $request->header(PublicStatusPageAccess::TOKEN_HEADER));

        if (! PublicStatusPageAccess::organizationHas($page, MonitoringLimits::FEATURE_STATUS_PAGE_SUBSCRIBERS)) {
            PublicStatusPageAccess::notFound();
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
}
