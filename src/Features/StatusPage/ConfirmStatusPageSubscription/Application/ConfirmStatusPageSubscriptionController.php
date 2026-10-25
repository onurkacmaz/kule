<?php

namespace Features\StatusPage\ConfirmStatusPageSubscription\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPageSubscriber;
use Illuminate\Http\JsonResponse;

#[Group('Status Pages')]
class ConfirmStatusPageSubscriptionController
{
    /**
     * Confirm a status page subscription with the token of its e-mail.
     *
     * @unauthenticated
     */
    public function __invoke(string $token): JsonResponse
    {
        /** @var StatusPageSubscriber $subscriber */
        $subscriber = StatusPageSubscriber::query()->where('token', $token)->with('statusPage')->firstOrFail();
        $subscriber->confirmed_at ??= now();
        $subscriber->save();

        return response()->json([
            'status' => 'success',
            'message' => __('Subscription confirmed'),
            'data' => ['email' => $subscriber->email, 'status_page' => $subscriber->statusPage?->title],
        ]);
    }
}
