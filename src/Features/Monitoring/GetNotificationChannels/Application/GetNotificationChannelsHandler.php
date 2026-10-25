<?php

namespace Features\Monitoring\GetNotificationChannels\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Illuminate\Database\Eloquent\Collection;

class GetNotificationChannelsHandler
{
    /**
     * @return Collection<int, NotificationChannel>
     */
    public function __invoke(GetNotificationChannels $command): Collection
    {
        return NotificationChannel::query()
            ->forOrganization($command->organization->id)
            ->withCount('monitors')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
    }
}
