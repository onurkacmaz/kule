<?php

namespace Features\StatusPage\Shared\Commands;

use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Features\StatusPage\Shared\Enums\CustomDomainStatus;
use Features\StatusPage\Shared\Jobs\CheckCustomDomainJob;
use Illuminate\Console\Command;

class CheckCustomDomains extends Command
{
    protected $signature = 'status-pages:check-domains';

    protected $description = 'Check the DNS records of the custom domains waiting for them';

    public function handle(): int
    {
        $count = 0;

        StatusPage::query()
            ->withoutOrganization()
            ->whereIn('custom_domain_status', [CustomDomainStatus::PENDING->value, CustomDomainStatus::PROVISIONING->value])
            ->select('id')
            ->each(function (StatusPage $page) use (&$count): void {
                CheckCustomDomainJob::dispatch($page->id);
                $count++;
            });

        $this->info("Queued {$count} custom domain check(s).");

        return self::SUCCESS;
    }
}
