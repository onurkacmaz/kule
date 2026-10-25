<?php

namespace Features\StatusPage\CancelStatusPageSubscription\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPageSubscriber;
use Illuminate\Http\Response;

#[Group('Status Pages')]
class CancelStatusPageSubscriptionController
{
    /**
     * Unsubscribe with the token of a subscriber e-mail.
     *
     * @unauthenticated
     */
    public function __invoke(string $token): Response
    {
        StatusPageSubscriber::query()->where('token', $token)->firstOrFail()->delete();

        return response()->noContent();
    }
}
