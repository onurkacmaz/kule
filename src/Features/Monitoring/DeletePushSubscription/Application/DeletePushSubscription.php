<?php

namespace Features\Monitoring\DeletePushSubscription\Application;

use App\Models\Organization;
use App\Models\User;

class DeletePushSubscription
{
    public function __construct(
        public Organization $organization,
        public User $user,
        public string $subscriptionId,
    ) {}
}
