<?php

namespace Features\Monitoring\ImportMonitors\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Shared\Support\MonitorImporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Infrastructure\Http\ApiError;
use Infrastructure\Tenant\TenantContext;
use RuntimeException;

#[Group('Monitors')]
class ImportMonitorsController
{
    /**
     * Import monitors from a CSV file or an UptimeRobot account.
     *
     * `source=csv` takes `content`: a header row with `name` and `url`, and
     * optionally `type`, `interval_seconds`, `keyword`, `method`,
     * `expected_status`, `host`, `port` and `tags` (separated by `|`), up to
     * 500 rows. `source=uptimerobot` takes a read-only `api_key` and imports
     * the HTTP, keyword and port monitors. Rows that are invalid or above the
     * plan's limit are skipped and reported; intervals are raised to the
     * plan's minimum.
     */
    public function __invoke(Request $request, MonitorImporter $importer): JsonResponse
    {
        $data = $request->validate([
            'source' => ['required', Rule::in(['csv', 'uptimerobot'])],
            'content' => ['required_if:source,csv', 'string', 'max:1000000'],
            'api_key' => ['required_if:source,uptimerobot', 'string', 'max:100'],
        ]);

        try {
            $rows = $data['source'] === 'csv'
                ? $importer->rowsFromCsv($data['content'])
                : $importer->rowsFromUptimeRobot($data['api_key']);
        } catch (RuntimeException $exception) {
            return ApiError::make($exception->getMessage(), 422);
        }

        $result = $importer->import(TenantContext::getOrganization(), $request->user(), $rows);

        return response()->json([
            'status' => 'success',
            'message' => trans_choice('{0} No monitor was imported.|{1} 1 monitor imported.|[2,*] :count monitors imported.', count($result['created']), ['count' => count($result['created'])]),
            'data' => $result,
        ]);
    }
}
