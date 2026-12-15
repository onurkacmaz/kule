<?php

namespace Features\Mcp\Reports\Application;

use App\Models\User;
use Features\Mcp\Connections\Application\AuthorizeToolCall;
use Features\Monitoring\GetReportOverview\Application\GetReportOverviewHandler;
use Features\Monitoring\GetSlaReport\Application\GetSlaReportHandler;
use Features\Monitoring\Shared\Support\Reports\ReportToolOutput;
use Illuminate\Support\Facades\Validator;

final readonly class ReadReports
{
    private const string PERMISSION = 'reports.read';

    private const array PAGINATION_RULES = [
        'page' => ['sometimes', 'integer', 'min:1', 'max:2147483647'],
        'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
    ];

    public function __construct(
        private AuthorizeToolCall $authorize,
        private GetReportOverviewHandler $overviewHandler,
        private GetSlaReportHandler $slaHandler,
    ) {}

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function overview(User $actor, string $connectionId, array $arguments = []): array
    {
        $organization = ($this->authorize)($actor, $connectionId, self::PERMISSION);
        $data = Validator::make($arguments, [
            ...self::PAGINATION_RULES,
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'],
            'tag' => ['sometimes', 'nullable', 'string', 'max:50'],
            'monitor' => ['sometimes', 'nullable', 'uuid'],
            'compare' => ['sometimes', 'boolean'],
        ])->validate();

        $result = ($this->overviewHandler)(
            organization: $organization,
            from: $data['from'] ?? null,
            to: $data['to'] ?? null,
            tag: $data['tag'] ?? null,
            monitorId: $data['monitor'] ?? null,
            compare: (bool) ($data['compare'] ?? true),
        );

        $this->authorize->recordUse($actor, $connectionId);

        return ReportToolOutput::overview($result, (int) ($data['page'] ?? 1), (int) ($data['per_page'] ?? 25));
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function sla(User $actor, string $connectionId, array $arguments = []): array
    {
        $organization = ($this->authorize)($actor, $connectionId, self::PERMISSION);
        $data = Validator::make($arguments, [
            ...self::PAGINATION_RULES,
            'month' => ['sometimes', 'date_format:Y-m'],
        ])->validate();

        $result = ($this->slaHandler)($organization, $data['month'] ?? null);

        $this->authorize->recordUse($actor, $connectionId);

        return ReportToolOutput::sla($result, (int) ($data['page'] ?? 1), (int) ($data['per_page'] ?? 25));
    }
}
