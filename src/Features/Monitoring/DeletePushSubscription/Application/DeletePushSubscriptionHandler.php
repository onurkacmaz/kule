<?php

namespace Features\Monitoring\DeletePushSubscription\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\PushSubscription;

class DeletePushSubscriptionHandler
{
    public function __invoke(DeletePushSubscription $command): void
    {
        // A subscription belongs to the user it was stored for, so a member
        // cannot delete another user's device.
        PushSubscription::query()
            ->forOrganization($command->organization->id)
            ->where('user_id', $command->user->id)
            ->findOrFail($command->subscriptionId)->delete();
    }
}
