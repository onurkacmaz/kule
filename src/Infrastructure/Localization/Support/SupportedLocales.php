<?php

namespace Infrastructure\Localization\Support;

/**
 * The languages the app is offered in, config('app.supported_locales').
 *
 * Saved languages (a user's, an organization's, a status page's) may name one
 * that is no longer offered: they are kept as they are, and read through here
 * so nothing is sent in a language the app has turned off.
 */
final class SupportedLocales
{
    /**
     * @return list<string>
     */
    public static function all(): array
    {
        $supported = config('app.supported_locales', []);

        return $supported === [] ? [self::default()] : array_values($supported);
    }

    public static function default(): string
    {
        return (string) config('app.locale', 'en');
    }

    public static function isSupported(?string $locale): bool
    {
        return $locale !== null && in_array($locale, self::all(), true);
    }

    /**
     * The locale when it is offered, otherwise the app's default.
     */
    public static function orDefault(?string $locale): string
    {
        return self::isSupported($locale) ? (string) $locale : self::default();
    }
}
