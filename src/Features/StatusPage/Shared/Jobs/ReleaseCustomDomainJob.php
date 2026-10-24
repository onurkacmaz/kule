<?php

namespace Features\StatusPage\Shared\Jobs;

use Features\StatusPage\Shared\Support\CustomDomains\CustomDomainProvisioner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Removes a domain from the hosting provider once no page uses it.
 */
class ReleaseCustomDomainJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    /**
     * @var list<int>
     */
    public array $backoff = [60, 300, 900, 3600];

    public function __construct(public string $providerId)
    {
        //
    }

    public function handle(CustomDomainProvisioner $provisioner): void
    {
        $provisioner->delete($this->providerId);
    }
}
