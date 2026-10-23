<?php

namespace Features\StatusPage\Shared\Support\CustomDomains;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Adds custom domains to the frontend's Laravel Cloud environment through
 * the Laravel Cloud API, which verifies them, routes them and issues their
 * certificates.
 */
final class LaravelCloudProvisioner implements CustomDomainProvisioner
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $token,
        private readonly string $environmentId,
    ) {}

    public function create(string $domain): ProvisionedDomain
    {
        $response = $this->send(fn (PendingRequest $http) => $http->post("environments/{$this->environmentId}/domains", [
            'name' => $domain,
            'wildcard_enabled' => false,
            // The customer points the domain first, then Cloud verifies it.
            'verification_method' => 'real_time',
            'allow_downtime' => true,
        ]));

        // A previous attempt may have created it before failing on our side.
        if (in_array($response->status(), [409, 422], true) && ($existing = $this->findByName($domain))) {
            return $existing;
        }

        $this->ensureSuccessful($response, 'create');

        return $this->toDomain((array) $response->json('data'));
    }

    public function find(string $id): ?ProvisionedDomain
    {
        $response = $this->send(fn (PendingRequest $http) => $http->get('domains/'.rawurlencode($id)));

        if ($response->notFound()) {
            return null;
        }

        $this->ensureSuccessful($response, 'read');

        $domain = $this->toDomain((array) $response->json('data'));

        if ($domain->ready || $domain->failed) {
            return $domain;
        }

        // Cloud stops checking a domain after about 12 hours; ask it to look again.
        $verified = $this->send(fn (PendingRequest $http) => $http->post('domains/'.rawurlencode($id).'/verify'));

        return $verified->successful() ? $this->toDomain((array) $verified->json('data')) : $domain;
    }

    public function delete(string $id): void
    {
        $response = $this->send(fn (PendingRequest $http) => $http->delete('domains/'.rawurlencode($id)));

        if (! $response->notFound()) {
            $this->ensureSuccessful($response, 'delete');
        }
    }

    private function findByName(string $domain): ?ProvisionedDomain
    {
        $response = $this->send(fn (PendingRequest $http) => $http->get("environments/{$this->environmentId}/domains", ['filter[name]' => $domain]));

        $this->ensureSuccessful($response, 'list');

        foreach ((array) $response->json('data') as $data) {
            if (strtolower((string) ($data['attributes']['name'] ?? '')) === $domain) {
                return $this->toDomain((array) $data);
            }
        }

        return null;
    }

    /**
     * @param  callable(PendingRequest): Response  $request
     */
    private function send(callable $request): Response
    {
        if ($this->token === '' || $this->environmentId === '') {
            throw new ProvisioningException('LARAVEL_CLOUD_API_TOKEN and LARAVEL_CLOUD_ENVIRONMENT_ID must be set to provision custom domains.');
        }

        $http = Http::baseUrl(rtrim($this->baseUrl, '/'))
            ->withToken($this->token)
            ->withHeaders(['Accept' => 'application/vnd.api+json', 'Content-Type' => 'application/vnd.api+json'])
            ->withoutRedirecting()
            ->connectTimeout(5)
            ->timeout(15);

        try {
            return $request($http);
        } catch (ConnectionException $e) {
            throw new ProvisioningException('The hosting provider could not be reached.', 0, $e);
        }
    }

    private function ensureSuccessful(Response $response, string $action): void
    {
        if ($response->successful()) {
            return;
        }

        $detail = $response->json('message') ?? $response->json('errors.0.detail');

        throw new ProvisioningException(trim("The hosting provider could not {$action} the domain ({$response->status()}). ".(is_string($detail) ? $detail : '')));
    }

    private function toDomain(array $data): ProvisionedDomain
    {
        $attributes = (array) ($data['attributes'] ?? []);
        $statuses = [
            $attributes['hostname_status'] ?? 'pending',
            $attributes['ssl_status'] ?? 'pending',
            $attributes['origin_status'] ?? 'pending',
        ];

        return new ProvisionedDomain(
            id: (string) ($data['id'] ?? ''),
            ready: $statuses === ['verified', 'verified', 'verified'],
            failed: in_array('failed', $statuses, true),
            records: self::records($attributes['dns_records'] ?? []),
        );
    }

    /**
     * The DNS records in a flat list, whether the API sends a list or groups
     * them by purpose.
     *
     * @return list<array{type: string, name: string, value: string}>
     */
    public static function records(mixed $records): array
    {
        if (! is_array($records)) {
            return [];
        }

        $isRecord = fn (mixed $record) => is_array($record) && isset($record['type']) && (isset($record['name']) || isset($record['host']));

        if ($isRecord($records)) {
            $records = [$records];
        }

        $flat = [];

        foreach ($records as $record) {
            if (! $isRecord($record)) {
                array_push($flat, ...self::records($record));

                continue;
            }

            $value = $record['value'] ?? $record['content'] ?? $record['target'] ?? null;

            if (! is_scalar($value)) {
                continue;
            }

            $flat[] = [
                'type' => strtoupper((string) $record['type']),
                'name' => strtolower(rtrim((string) ($record['name'] ?? $record['host']), '.')),
                'value' => (string) $value,
            ];
        }

        return array_values(array_unique($flat, SORT_REGULAR));
    }
}
