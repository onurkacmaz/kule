<?php

namespace Features\Monitoring\Shared\Commands;

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Jobs\CheckExpirationsJob;
use Illuminate\Console\Command;

class CheckExpirations extends Command
{
    protected $signature = 'monitors:check-expirations';

    protected $description = 'Check when the TLS certificates and domains of HTTPS monitors expire';

    public function handle(): int
    {
        $count = 0;

        Monitor::query()
            ->withoutOrganization()
            ->where('type', 'http')
            ->where('is_paused', false)
            ->where('url', 'like', 'https://%')
            ->where(fn ($query) => $query->whereNotNull('certificate_alert_days')->orWhereNotNull('domain_alert_days'))
            ->whereHas('organization', fn ($query) => $query->where('is_active', true))
            ->select('id')
            ->each(function (Monitor $monitor) use (&$count): void {
                CheckExpirationsJob::dispatch($monitor->id);
                $count++;
            });

        $this->info("Dispatched {$count} expiration check(s).");

        return self::SUCCESS;
    }
}
