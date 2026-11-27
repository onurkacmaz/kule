<?php

namespace Features\Monitoring\GetOnCallScheduleIcal\Application;

use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

#[Group('On-call schedules')]
class GetOnCallScheduleIcalController
{
    /**
     * Download an on-call schedule as an iCalendar feed.
     */
    public function __invoke(Request $request, string $token, GetOnCallScheduleIcalHandler $handler): Response
    {
        $user = $request->query('user');
        $calendar = $handler(new GetOnCallScheduleIcal($token, is_string($user) ? $user : null));

        return response($calendar, 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'inline; filename="on-call.ics"',
            'Cache-Control' => 'private, max-age=300',
        ]);
    }
}
