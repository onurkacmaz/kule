<?php

namespace Features\StatusPage\Shared\Notifications;

use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;

/**
 * Links of the subscriber e-mails, on the frontend.
 */
final class StatusPageLinks
{
    public static function confirm(StatusPage $page, string $token): string
    {
        return self::base($page).'/subscriptions/'.$token.'/confirm';
    }

    public static function unsubscribe(StatusPage $page, string $token): string
    {
        return self::base($page).'/subscriptions/'.$token.'/unsubscribe';
    }

    private static function base(StatusPage $page): string
    {
        return rtrim((string) (config('app.frontend_url') ?: config('app.url')), '/').'/status/'.$page->slug;
    }
}
