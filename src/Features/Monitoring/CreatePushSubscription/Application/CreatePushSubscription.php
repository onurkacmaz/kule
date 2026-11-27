<?php

namespace Features\Monitoring\CreatePushSubscription\Application;

use App\Models\Organization;
use App\Models\User;

class CreatePushSubscription
{
    public function __construct(
        public Organization $organization,
        public User $user,
        public string $endpoint,
        public string $p256dh,
        public string $auth,
    ) {}
}
