<?php

namespace Features\StatusPage\Shared\Jobs;

use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Features\StatusPage\Shared\Support\CustomDomains\CustomDomainManager;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class CheckCustomDomainJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /**
     * Not retried: the scheduler checks pending domains again shortly.
     */
    public int $tries = 1;

    public function __construct(public string $statusPageId)
    {
        //
    }

    public function handle(CustomDomainManager $manager): void
    {
        /** @var StatusPage|null $page */
        $page = StatusPage::query()->withoutOrganization()->find($this->statusPageId);

        if ($page?->custom_domain_status?->isInProgress()) {
            $manager->check($page);
        }
    }
}
