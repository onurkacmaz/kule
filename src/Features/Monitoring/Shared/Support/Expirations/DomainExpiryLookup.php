<?php

namespace Features\Monitoring\Shared\Support\Expirations;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Finds when a domain's registration expires, through RDAP (the successor of
 * WHOIS). rdap.org redirects to the registry of the domain's TLD.
 */
class DomainExpiryLookup
{
    public const string RDAP_URL = 'https://rdap.org/domain/';

    /**
     * @return array{domain: string, expires_at: CarbonImmutable, registrar: string|null}
     *
     * @throws RuntimeException
     */
    public function lookup(string $host): array
    {
        // Try the host, then its parents, until a registry knows it
        // (status.shop.example.co.uk → shop.example.co.uk → example.co.uk).
        $labels = explode('.', strtolower(trim($host, '.')));

        while (count($labels) >= 2) {
            $domain = implode('.', $labels);
            $data = $this->fetch($domain);

            if ($data !== null) {
                return $this->parse($domain, $data);
            }

            array_shift($labels);
        }

        throw new RuntimeException('No registry knows this domain.');
    }

    private function fetch(string $domain): ?array
    {
        try {
            $response = Http::withUserAgent((string) config('monitoring.user_agent'))
                ->accept('application/rdap+json')
                ->timeout(15)
                ->get(self::RDAP_URL.rawurlencode($domain));
        } catch (ConnectionException $exception) {
            throw new RuntimeException('The registry could not be reached.', previous: $exception);
        }

        if ($response->status() === 404) {
            return null;
        }

        if ($response->failed() || ! is_array($response->json())) {
            throw new RuntimeException("The registry answered HTTP {$response->status()}.");
        }

        return $response->json();
    }

    /**
     * @return array{domain: string, expires_at: CarbonImmutable, registrar: string|null}
     */
    private function parse(string $domain, array $data): array
    {
        $expiration = collect($data['events'] ?? [])->firstWhere('eventAction', 'expiration')['eventDate'] ?? null;

        if (! is_string($expiration)) {
            throw new RuntimeException('The registry does not publish the expiration date.');
        }

        $registrar = null;
        foreach ($data['entities'] ?? [] as $entity) {
            if (in_array('registrar', (array) ($entity['roles'] ?? []), true)) {
                foreach ($entity['vcardArray'][1] ?? [] as $property) {
                    if (($property[0] ?? null) === 'fn' && is_string($property[3] ?? null)) {
                        $registrar = $property[3];
                    }
                }
            }
        }

        return ['domain' => $domain, 'expires_at' => CarbonImmutable::parse($expiration)->utc(), 'registrar' => $registrar];
    }
}
