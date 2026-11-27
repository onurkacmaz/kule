<?php

namespace Features\Monitoring\Shared\Support;

/**
 * The address a calendar app is given to follow an on-call schedule.
 */
final class IcalendarFeedUrl
{
    /**
     * Calendar apps can only reach the public frontend: the API itself is
     * usually reached on an internal host behind the frontend's /api/backend
     * proxy, so route() would hand out an address nobody outside can open.
     * Without a frontend (API only), the route is the public address.
     */
    public static function for(string $token): string
    {
        $frontend = rtrim((string) config('app.frontend_url'), '/');

        if ($frontend === '') {
            return route('api.v1.public.on-call-schedules.ical', $token);
        }

        return $frontend.'/api/backend/public/on-call-schedules/'.$token.'/calendar.ics';
    }
}
