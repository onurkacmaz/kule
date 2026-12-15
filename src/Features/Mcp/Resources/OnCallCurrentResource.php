<?php

namespace Features\Mcp\Resources;

use App\Models\Organization;
use App\Models\User;
use Laravel\Mcp\Request;

final class OnCallCurrentResource extends KuleResource
{
    protected string $name = 'current-on-call';

    protected string $title = 'Current on-call';

    protected string $description = 'Each on-call schedule with its current shift or first upcoming shift, taking overrides into account.';

    protected string $uri = 'kule://on-call/current';

    protected ?string $permission = 'on_call.read';

    protected function data(Organization $organization, User $actor, string $connectionId, Request $request): array
    {
        $result = $this->operation('list_on_call_schedules', $organization, $actor);
        $schedules = array_map(fn (array $schedule): array => [
            'id' => $schedule['id'],
            'name' => $schedule['name'],
            'timezone' => $schedule['timezone'],
            'current_shift' => $schedule['shifts'][0] ?? null,
        ], $result['data'] ?? []);

        return ['schedules' => $schedules];
    }
}
