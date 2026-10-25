<?php

namespace Features\Monitoring\Shared\Commands;

use App\Models\Organization;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\MonitorCheck;
use Features\Monitoring\Shared\Alerting\Alert;
use Features\Monitoring\Shared\Alerting\AlertDispatcher;
use Features\Monitoring\Shared\Enums\AlertKind;
use Features\Monitoring\Shared\Enums\CheckStatus;
use Features\Monitoring\Shared\Enums\MonitorType;
use Features\Monitoring\Shared\Support\OrganizationPreferences;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Alerts monitors with `slowdown_alerts` whose last hour was much slower
 * than the 7 days before: at least FACTOR times the average, and MIN_GAP_MS
 * slower. Each monitor alerts at most once every QUIET_HOURS hours.
 */
class DetectSlowdowns extends Command
{
    public const float FACTOR = 2.0;

    public const int MIN_GAP_MS = 200;

    public const int MIN_RECENT_CHECKS = 10;

    public const int MIN_BASELINE_CHECKS = 100;

    public const int QUIET_HOURS = 6;

    protected $signature = 'monitors:detect-slowdowns';

    protected $description = 'Alert monitors that respond much slower than usual';

    public function handle(AlertDispatcher $dispatcher): int
    {
        $alerted = 0;

        Monitor::query()->withoutOrganization()
            ->where('slowdown_alerts', true)
            ->where('is_paused', false)
            ->where('type', '!=', MonitorType::HEARTBEAT->value)
            ->each(function (Monitor $monitor) use ($dispatcher, &$alerted): void {
                $hourAgo = now()->subHour();
                [$recentChecks, $recent] = $this->average($monitor, $hourAgo, now());
                [$baselineChecks, $baseline] = $this->average($monitor, now()->subDays(7)->subHour(), $hourAgo);

                $slow = $recentChecks >= self::MIN_RECENT_CHECKS && $baselineChecks >= self::MIN_BASELINE_CHECKS
                    && $recent >= $baseline * self::FACTOR && $recent - $baseline >= self::MIN_GAP_MS;

                if (! $slow || ! Cache::add("monitoring:slowdown:{$monitor->id}", true, now()->addHours(self::QUIET_HOURS))) {
                    return;
                }

                $organization = Organization::query()->find($monitor->organization_id);

                if (! $organization) {
                    return;
                }

                $dispatcher->dispatchToTeamAndChannels(Alert::forMonitor(
                    AlertKind::MONITOR_SLOWDOWN,
                    $monitor,
                    null,
                    (new OrganizationPreferences($organization))->formatDateTime(now()),
                    ['recent_ms' => (int) round($recent), 'baseline_ms' => (int) round($baseline)],
                    "slowdown:{$monitor->id}",
                ));
                $alerted++;
            });

        $this->info("Alerted {$alerted} slow monitor(s).");

        return self::SUCCESS;
    }

    /**
     * @return array{0: int, 1: float} checks, average response time
     */
    private function average(Monitor $monitor, $from, $to): array
    {
        $row = MonitorCheck::query()->withoutOrganization()
            ->where('monitor_id', $monitor->id)
            ->where('status', CheckStatus::UP->value)
            ->whereNotNull('response_time_ms')
            ->where('checked_at', '>=', $from)
            ->where('checked_at', '<', $to)
            ->selectRaw('count(*) as checks, avg(response_time_ms) as average')
            ->toBase()
            ->first();

        return [(int) ($row->checks ?? 0), (float) ($row->average ?? 0)];
    }
}
