<?php

namespace Features\Monitoring\CreateOnCallOverride\Application;

use Carbon\CarbonImmutable;
use Features\Monitoring\Infrastructure\Eloquent\Models\OnCallSchedule;
use Features\Monitoring\Shared\Support\TeamMembers;
use Illuminate\Validation\ValidationException;

class CreateOnCallOverrideHandler
{
    public const int MAX_DAYS = 90;

    public const int MAX_UPCOMING = 100;

    /**
     * @throws ValidationException
     */
    public function __invoke(CreateOnCallOverride $command): OnCallSchedule
    {
        /** @var OnCallSchedule $schedule */
        $schedule = OnCallSchedule::query()->forOrganization($command->organization->id)->findOrFail($command->scheduleId);
        $startsAt = CarbonImmutable::parse($command->data['starts_at']);
        $endsAt = CarbonImmutable::parse($command->data['ends_at']);

        TeamMembers::ensureMembers($command->organization, [$command->data['user_id']], 'user_id');

        if ($startsAt->diffInDays($endsAt) > self::MAX_DAYS) {
            throw ValidationException::withMessages(['ends_at' => __('An override can last :days days at most.', ['days' => self::MAX_DAYS])]);
        }

        // One person covers a schedule at a time.
        if ($schedule->overrides()->where('starts_at', '<', $endsAt)->where('ends_at', '>', $startsAt)->exists()) {
            throw ValidationException::withMessages(['starts_at' => __('Another override of this schedule covers part of this time.')]);
        }

        if ($schedule->overrides()->where('ends_at', '>', now())->count() >= self::MAX_UPCOMING) {
            throw ValidationException::withMessages(['starts_at' => __('A schedule can have :count upcoming overrides at most.', ['count' => self::MAX_UPCOMING])]);
        }

        $schedule->overrides()->create([
            'organization_id' => $command->organization->id,
            'user_id' => $command->data['user_id'],
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'note' => $command->data['note'] ?? null,
            'created_by' => $command->creator->id,
        ]);

        return $schedule->fresh();
    }
}
