<?php

namespace Features\Monitoring\GetMaintenanceWindows\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\MaintenanceWindow;
use Illuminate\Database\Eloquent\Collection;

class GetMaintenanceWindowsHandler
{
    /**
     * @return Collection<int, MaintenanceWindow>
     */
    public function __invoke(GetMaintenanceWindows $command): Collection
    {
        $query = MaintenanceWindow::query()->forOrganization($command->organization->id)->with('monitors:id,name');

        return match ($command->status) {
            'scheduled' => $query->where('starts_at', '>', now())->orderBy('starts_at')->get(),
            'in_progress' => $query->active()->orderBy('starts_at')->get(),
            'completed' => $query->where('ends_at', '<=', now())->latest('ends_at')->limit(100)->get(),
            // Current and upcoming first, then the last month.
            default => $query->where('ends_at', '>', now()->subDays(30))->orderByDesc('ends_at')->get(),
        };
    }
}
