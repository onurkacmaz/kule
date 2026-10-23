<?php

namespace Features\StatusPage\Shared\Support\CustomDomains;

/**
 * Normalizes and checks the domains customers claim.
 *
 * Only subdomains are accepted (status.example.com): an apex domain cannot
 * be a CNAME. The product's own domains cannot be claimed, nor can names
 * that never resolve publicly.
 */
final class CustomDomainName
{
    private const string HOSTNAME = '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+(?:[a-z]{2,63}|xn--[a-z0-9-]{1,59})$/';

    private const array PRIVATE_SUFFIXES = ['localhost', 'local', 'internal', 'test', 'example', 'invalid', 'home.arpa', 'arpa'];

    /**
     * Lower case and in ASCII (punycode), without a trailing dot; the input
     * unchanged (trimmed) when it cannot be converted.
     */
    public static function normalize(string $domain): string
    {
        $domain = rtrim(strtolower(trim($domain)), '.');

        if (preg_match('/[^\x20-\x7e]/', $domain) && function_exists('idn_to_ascii')) {
            $ascii = idn_to_ascii($domain, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);

            if (is_string($ascii) && $ascii !== '') {
                return strtolower($ascii);
            }
        }

        return $domain;
    }

    /**
     * Why the (normalized) domain cannot be used, or null when it can.
     */
    public static function problem(string $domain): ?string
    {
        if (! preg_match(self::HOSTNAME, $domain) || filter_var($domain, FILTER_VALIDATE_IP)) {
            return 'The domain must be a valid hostname, such as status.example.com.';
        }

        if (substr_count($domain, '.') < 2) {
            return 'Use a subdomain, such as status.example.com.';
        }

        foreach ([...self::PRIVATE_SUFFIXES, ...self::reserved()] as $reserved) {
            if ($domain === $reserved || str_ends_with($domain, '.'.$reserved)) {
                return 'This domain cannot be used.';
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function reserved(): array
    {
        $hosts = array_map(
            fn (mixed $url) => is_string($url) ? strtolower((string) parse_url($url, PHP_URL_HOST)) : '',
            [config('app.url'), config('app.frontend_url')],
        );

        return array_values(array_filter([
            ...array_map(fn (string $domain) => self::normalize($domain), (array) config('status_pages.custom_domains.reserved', [])),
            ...$hosts,
        ]));
    }
}
