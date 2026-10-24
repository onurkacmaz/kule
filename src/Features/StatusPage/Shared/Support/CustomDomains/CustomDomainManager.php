<?php

namespace Features\StatusPage\Shared\Support\CustomDomains;

use App\Models\Organization;
use Features\Monitoring\Shared\Support\MonitoringLimits;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Features\StatusPage\Shared\Enums\CustomDomainStatus;
use Features\StatusPage\Shared\Jobs\CheckCustomDomainJob;
use Features\StatusPage\Shared\Jobs\ReleaseCustomDomainJob;
use Features\StatusPage\Shared\Support\StatusPageCache;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Lifecycle of a status page's custom domain:
 *
 * pending → (ownership TXT record found, domain added at the provider)
 * provisioning → (provider routes it and issued its certificate) active.
 *
 * A domain that does not get there in time is failed; one whose plan lost
 * the feature is suspended, and removed from the provider, until an upgrade.
 */
class CustomDomainManager
{
    public function __construct(
        private readonly CustomDomainProvisioner $provisioner,
        private readonly DnsResolver $dns,
    ) {}

    /**
     * @throws InvalidArgumentException
     */
    public function assign(Organization $organization, StatusPage $page, string $domain): StatusPage
    {
        if (! (new MonitoringLimits($organization))->hasFeature(MonitoringLimits::FEATURE_STATUS_PAGE_CUSTOM_DOMAIN)) {
            throw new InvalidArgumentException('Custom domains are not included in your plan.', 402);
        }

        if ($page->custom_domain === $domain) {
            // Setting the same domain again retries a failed one; the TXT record stays valid.
            return $page->custom_domain_status === CustomDomainStatus::FAILED ? $this->restart($page) : $page;
        }

        $this->release($page->custom_domain_provider_id);

        $page->forceFill([
            'custom_domain' => $domain,
            'custom_domain_token' => Str::lower(Str::random(32)),
            'custom_domain_provider_id' => null,
        ]);

        return $this->restart($page);
    }

    public function remove(StatusPage $page): StatusPage
    {
        if ($page->custom_domain === null) {
            return $page;
        }

        $this->release($page->custom_domain_provider_id);

        $page->forceFill([
            'custom_domain' => null,
            'custom_domain_status' => null,
            'custom_domain_token' => null,
            'custom_domain_provider_id' => null,
            'custom_domain_records' => null,
            'custom_domain_error' => null,
            'custom_domain_requested_at' => null,
            'custom_domain_checked_at' => null,
            'custom_domain_verified_at' => null,
        ])->save();

        StatusPageCache::forget($page->id);

        return $page;
    }

    /**
     * Move the domain forward when its DNS records are in place. A failed
     * domain is tried again.
     */
    public function check(StatusPage $page): StatusPage
    {
        if ($page->custom_domain === null) {
            return $page;
        }

        if ($page->custom_domain_status === CustomDomainStatus::FAILED) {
            $this->restart($page);
        }

        if (! $page->custom_domain_status?->isInProgress()) {
            return $page;
        }

        $page->custom_domain_checked_at = now();

        try {
            if ($page->custom_domain_status === CustomDomainStatus::PENDING) {
                if (! $this->ownershipProven($page)) {
                    if ($this->timedOut($page)) {
                        $this->fail($page, 'The ownership TXT record was not found in time.');
                    } else {
                        $page->custom_domain_error = 'The ownership TXT record was not found yet.';
                    }

                    return $this->save($page);
                }

                $page->forceFill([
                    'custom_domain_status' => CustomDomainStatus::PROVISIONING,
                    'custom_domain_requested_at' => now(),
                    'custom_domain_error' => null,
                ]);
            }

            $provisioned = ($page->custom_domain_provider_id ? $this->provisioner->find($page->custom_domain_provider_id) : null)
                ?? $this->provisioner->create($page->custom_domain);

            $page->custom_domain_provider_id = $provisioned->id;
            $page->custom_domain_records = $provisioned->records ?: null;

            if ($provisioned->ready) {
                $page->forceFill([
                    'custom_domain_status' => CustomDomainStatus::ACTIVE,
                    'custom_domain_verified_at' => now(),
                    'custom_domain_error' => null,
                ]);
            } elseif ($provisioned->failed || $this->timedOut($page)) {
                $this->release($page->custom_domain_provider_id);
                $page->custom_domain_provider_id = null;
                $this->fail($page, 'The domain does not point to the status page. Check its DNS records and try again.');
            } else {
                $page->custom_domain_error = null;
            }
        } catch (ProvisioningException $e) {
            report($e);

            if ($this->timedOut($page)) {
                $this->fail($page, 'The domain could not be set up.');
            } else {
                $page->custom_domain_error = 'The domain could not be set up yet. It is tried again automatically.';
            }
        }

        return $this->save($page);
    }

    /**
     * Suspend the custom domains of an organization whose plan lost the
     * feature, and bring them back after an upgrade.
     *
     * @return list<string> the pages whose domain was suspended
     */
    public function reconcile(Organization $organization): array
    {
        $allowed = (new MonitoringLimits($organization))->hasFeature(MonitoringLimits::FEATURE_STATUS_PAGE_CUSTOM_DOMAIN);

        $pages = StatusPage::query()
            ->forOrganization($organization->id)
            ->whereNotNull('custom_domain')
            ->when(
                $allowed,
                fn ($query) => $query->where('custom_domain_status', CustomDomainStatus::SUSPENDED->value),
                fn ($query) => $query->where('custom_domain_status', '!=', CustomDomainStatus::SUSPENDED->value),
            )
            ->get();

        foreach ($pages as $page) {
            if ($allowed) {
                $this->restart($page);
                CheckCustomDomainJob::dispatch($page->id)->afterCommit();

                continue;
            }

            $this->release($page->custom_domain_provider_id);

            $page->forceFill([
                'custom_domain_status' => CustomDomainStatus::SUSPENDED,
                'custom_domain_provider_id' => null,
                'custom_domain_records' => null,
                'custom_domain_error' => null,
                'custom_domain_verified_at' => null,
            ])->save();

            StatusPageCache::forget($page->id);
        }

        return $allowed ? [] : $pages->pluck('id')->values()->all();
    }

    /**
     * The DNS records the customer has to create.
     *
     * @return list<array{type: string, name: string, value: string, purpose: string}>
     */
    public function dnsRecords(StatusPage $page): array
    {
        if ($page->custom_domain === null) {
            return [];
        }

        $provider = array_map(
            fn (array $record) => [...$record, 'purpose' => 'provider'],
            $page->custom_domain_records ?? [],
        );

        // The provider may name its own target for the domain itself.
        $routedByProvider = collect($provider)->contains(
            fn (array $record) => $record['name'] === $page->custom_domain && in_array($record['type'], ['CNAME', 'A', 'AAAA'], true)
        );

        return [
            [
                'type' => 'TXT',
                'name' => $this->challengeHost($page->custom_domain),
                'value' => (string) $page->custom_domain_token,
                'purpose' => 'ownership',
            ],
            ...($routedByProvider ? [] : [[
                'type' => 'CNAME',
                'name' => $page->custom_domain,
                'value' => self::cnameTarget(),
                'purpose' => 'routing',
            ]]),
            ...$provider,
        ];
    }

    public static function cnameTarget(): string
    {
        $target = config('status_pages.custom_domains.cname_target')
            ?: parse_url((string) (config('app.frontend_url') ?: config('app.url')), PHP_URL_HOST);

        return strtolower(rtrim((string) $target, '.'));
    }

    private function challengeHost(string $domain): string
    {
        return config('status_pages.custom_domains.challenge_prefix', '_kule-challenge').'.'.$domain;
    }

    private function ownershipProven(StatusPage $page): bool
    {
        return in_array($page->custom_domain_token, $this->dns->txt($this->challengeHost($page->custom_domain)), true);
    }

    private function timedOut(StatusPage $page): bool
    {
        $hours = (int) config('status_pages.custom_domains.verification_hours', 72);

        return $page->custom_domain_requested_at === null
            || $page->custom_domain_requested_at->lt(now()->subHours($hours));
    }

    private function restart(StatusPage $page): StatusPage
    {
        $page->forceFill([
            'custom_domain_status' => CustomDomainStatus::PENDING,
            'custom_domain_error' => null,
            'custom_domain_records' => null,
            'custom_domain_requested_at' => now(),
            'custom_domain_checked_at' => null,
            'custom_domain_verified_at' => null,
        ]);

        return $this->save($page);
    }

    private function fail(StatusPage $page, string $error): void
    {
        $page->forceFill([
            'custom_domain_status' => CustomDomainStatus::FAILED,
            'custom_domain_error' => $error,
        ]);
    }

    private function save(StatusPage $page): StatusPage
    {
        $wasActive = $page->getOriginal('custom_domain_status') === CustomDomainStatus::ACTIVE;

        $page->save();

        // The public page names its custom domain once it is active.
        if ($wasActive !== $page->hasActiveCustomDomain() || $page->wasChanged('custom_domain')) {
            StatusPageCache::forget($page->id);
        }

        return $page;
    }

    private function release(?string $providerId): void
    {
        if ($providerId !== null) {
            ReleaseCustomDomainJob::dispatch($providerId)->afterCommit();
        }
    }
}
