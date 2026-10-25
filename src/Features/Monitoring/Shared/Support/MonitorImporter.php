<?php

namespace Features\Monitoring\Shared\Support;

use App\Models\Organization;
use App\Models\User;
use Features\Monitoring\CreateMonitor\Application\CreateMonitor;
use Features\Monitoring\CreateMonitor\Application\CreateMonitorHandler;
use Features\Monitoring\Shared\Enums\MonitorType;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Creates monitors from a CSV file or an UptimeRobot account, row by row:
 * rows that are invalid, or above the plan's limit, are reported and skipped.
 */
class MonitorImporter
{
    public const string UPTIMEROBOT_URL = 'https://api.uptimerobot.com/v2/getMonitors';

    public const int MAX_ROWS = 500;

    public function __construct(
        private readonly CreateMonitorHandler $create
    ) {}

    /**
     * CSV with a header row: name, url, and optionally type, interval_seconds,
     * keyword, method, expected_status, host, port, tags (separated by "|").
     *
     * @return list<array<string, mixed>>
     */
    public function rowsFromCsv(string $content): array
    {
        $lines = array_values(array_filter(preg_split('/\r\n|\n|\r/', trim($content)) ?: [], fn ($line) => trim($line) !== ''));

        if ($lines === []) {
            return [];
        }

        $header = array_map(fn ($cell) => strtolower(trim((string) $cell)), str_getcsv(array_shift($lines)));
        $rows = [];

        foreach (array_slice($lines, 0, self::MAX_ROWS) as $line) {
            $cells = str_getcsv($line);
            $row = [];

            foreach ($header as $index => $column) {
                $value = trim((string) ($cells[$index] ?? ''));

                if ($value !== '') {
                    $row[$column] = $value;
                }
            }

            if (isset($row['tags'])) {
                $row['tags'] = array_values(array_filter(array_map('trim', explode('|', $row['tags']))));
            }

            foreach (['interval_seconds', 'expected_status', 'port', 'timeout_seconds'] as $integer) {
                if (isset($row[$integer]) && is_numeric($row[$integer])) {
                    $row[$integer] = (int) $row[$integer];
                }
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * The HTTP, keyword and port monitors of an UptimeRobot account.
     *
     * @return list<array<string, mixed>>
     *
     * @throws RuntimeException
     */
    public function rowsFromUptimeRobot(string $apiKey): array
    {
        try {
            $response = Http::asForm()->timeout(20)->post(self::UPTIMEROBOT_URL, ['api_key' => $apiKey, 'format' => 'json', 'limit' => 50]);
        } catch (ConnectionException) {
            throw new RuntimeException('UptimeRobot could not be reached.');
        }

        if ($response->failed() || $response->json('stat') !== 'ok') {
            throw new RuntimeException('UptimeRobot refused the API key.');
        }

        $rows = [];

        foreach ((array) $response->json('monitors', []) as $monitor) {
            $interval = max(30, (int) ($monitor['interval'] ?? 300));
            $type = (int) ($monitor['type'] ?? 0);

            $rows[] = match ($type) {
                // HTTP(s), and keyword monitors ("exists" only).
                1, 2 => array_filter([
                    'name' => $monitor['friendly_name'] ?? null,
                    'type' => 'http',
                    'url' => $monitor['url'] ?? null,
                    'interval_seconds' => $interval,
                    'keyword' => $type === 2 && (int) ($monitor['keyword_type'] ?? 2) === 2 ? ($monitor['keyword_value'] ?? null) : null,
                ], fn ($value) => $value !== null),
                3 => [
                    'name' => $monitor['friendly_name'] ?? null,
                    'type' => 'ping',
                    'host' => $monitor['url'] ?? null,
                    'interval_seconds' => $interval,
                ],
                4 => [
                    'name' => $monitor['friendly_name'] ?? null,
                    'type' => 'tcp',
                    'host' => $monitor['url'] ?? null,
                    'port' => (int) ($monitor['port'] ?? 0),
                    'interval_seconds' => $interval,
                ],
                default => ['name' => $monitor['friendly_name'] ?? '?', 'unsupported' => true],
            };
        }

        return $rows;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{created: list<string>, skipped: list<array{row: int, name: string|null, errors: list<string>}>}
     */
    public function import(Organization $organization, User $user, array $rows): array
    {
        $limits = new MonitoringLimits($organization);
        $minInterval = $limits->minIntervalSeconds();
        $created = [];
        $skipped = [];

        foreach ($rows as $index => $row) {
            $name = isset($row['name']) ? (string) $row['name'] : null;

            if (! empty($row['unsupported'])) {
                $skipped[] = ['row' => $index + 1, 'name' => $name, 'errors' => [__('This kind of monitor cannot be imported.')]];

                continue;
            }

            if ($limits->hasReached('monitors')) {
                $skipped[] = ['row' => $index + 1, 'name' => $name, 'errors' => [__('You have reached the limit for :resource.', ['resource' => __('monitors')])]];

                continue;
            }

            $type = MonitorType::tryFrom((string) ($row['type'] ?? 'http')) ?? MonitorType::HTTP;

            // Intervals below the plan's minimum are raised to it rather than refused.
            if (isset($row['interval_seconds']) && is_int($row['interval_seconds'])) {
                $row['interval_seconds'] = max($row['interval_seconds'], $minInterval);
            }

            $validator = Validator::make($row, MonitorRules::rules(true, $type, $minInterval), MonitorRules::messages($minInterval));

            if ($validator->fails()) {
                $skipped[] = ['row' => $index + 1, 'name' => $name, 'errors' => $validator->errors()->all()];

                continue;
            }

            $attributes = $validator->validated();
            unset($attributes['type']);

            try {
                $monitor = ($this->create)(new CreateMonitor($organization, $user, $type, $attributes));
                $created[] = $monitor->id;
            } catch (InvalidArgumentException $exception) {
                $skipped[] = ['row' => $index + 1, 'name' => $name, 'errors' => [__($exception->getMessage())]];
            } catch (Throwable $exception) {
                report($exception);
                $skipped[] = ['row' => $index + 1, 'name' => $name, 'errors' => [__('The monitor could not be created.')]];
            }
        }

        return ['created' => $created, 'skipped' => $skipped];
    }
}
