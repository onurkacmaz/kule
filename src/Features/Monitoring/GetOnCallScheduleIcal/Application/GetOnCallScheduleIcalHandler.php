<?php

namespace Features\Monitoring\GetOnCallScheduleIcal\Application;

use App\Models\User;
use Carbon\CarbonImmutable;
use Features\Monitoring\Infrastructure\Eloquent\Models\OnCallSchedule;
use Features\Monitoring\Shared\Support\IcalendarWriter;

class GetOnCallScheduleIcalHandler
{
    public function __construct(
        private readonly IcalendarWriter $writer,
    ) {}

    public function __invoke(GetOnCallScheduleIcal $command): string
    {
        /** @var OnCallSchedule $schedule */
        $schedule = OnCallSchedule::query()
            ->withoutOrganization()
            ->where('ical_token', $command->token)
            ->whereHas('organization', fn ($query) => $query->where('is_active', true))
            ->firstOrFail();

        abort_unless(hash_equals((string) $schedule->ical_token, $command->token), 404);

        $now = CarbonImmutable::now();
        $from = $now->subDays(14);
        $until = $now->addDays(90);
        $period = OnCallSchedule::ROTATIONS[$schedule->rotation] ?? OnCallSchedule::ROTATIONS['weekly'];
        $count = (int) ceil(($until->getTimestamp() - $from->getTimestamp()) / $period) + 1;
        $shifts = array_filter(
            $schedule->timeline($count, $from),
            fn (array $shift) => $shift['starts_at']->lt($until)
                && $shift['ends_at']->gt($from)
                && ($command->userId === null || $shift['user_id'] === $command->userId),
        );
        $names = User::query()->whereIn('id', array_unique(array_column($shifts, 'user_id')))->pluck('name', 'id');
        $events = array_map(fn (array $shift) => [
            'uid' => $schedule->id.'-'.$shift['starts_at']->getTimestamp().'@'.config('site.host'),
            'start' => $shift['starts_at'],
            'end' => $shift['ends_at'],
            // A removed member shows as unknown: their id must not leak into a link anyone can open.
            'summary' => 'On call: '.($names->get($shift['user_id']) ?? 'Unknown member'),
            'description' => null,
        ], $shifts);

        return $this->writer->render($schedule->name, $events);
    }
}
