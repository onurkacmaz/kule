<?php

namespace Features\Monitoring\GetReportOverview\Application;

use App\Models\Organization;
use Carbon\CarbonImmutable;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Support\OrganizationPreferences;
use Features\Monitoring\Shared\Support\Reports\ReportBuilder;
use Illuminate\Validation\ValidationException;

final readonly class GetReportOverviewHandler
{
    public function __construct(private ReportBuilder $builder) {}

    /**
     * @return array<string, mixed>
     */
    public function __invoke(
        Organization $organization,
        ?string $from = null,
        ?string $to = null,
        ?string $tag = null,
        ?string $monitorId = null,
        bool $compare = true,
    ): array {
        $timezone = (new OrganizationPreferences($organization))->timezone();
        $today = CarbonImmutable::now($timezone)->startOfDay();
        $to = $to === null ? $today : CarbonImmutable::parse($to, $timezone)->min($today);
        $from = $from === null ? $to->subDays(29) : CarbonImmutable::parse($from, $timezone);

        if ($from->greaterThan($to)) {
            throw ValidationException::withMessages(['from' => __('The start of the range must be on or before its end.')]);
        }

        if ((int) round($from->diffInDays($to)) + 1 > ReportBuilder::MAX_DAYS) {
            throw ValidationException::withMessages(['from' => __('A report covers at most :days days.', ['days' => ReportBuilder::MAX_DAYS])]);
        }

        // Another organization's monitor reads as missing.
        abort_if($monitorId !== null && ! Monitor::query()->forOrganization($organization->id)->withTrashed()->whereKey($monitorId)->exists(), 404);

        $tag = $monitorId === null && $tag !== null && $tag !== '' ? mb_strtolower($tag) : null;

        return $this->builder->build($organization, $from, $to, $tag, $compare, $monitorId);
    }
}
