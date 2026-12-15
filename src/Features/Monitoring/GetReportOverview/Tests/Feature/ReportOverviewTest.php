<?php

use App\Models\OrganizationSetting;
use Features\Monitoring\GetReportOverview\Application\GetReportOverviewHandler;
use Features\Monitoring\GetSlaReport\Application\GetSlaReportHandler;
use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\MaintenanceWindow;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\MonitorCheck;
use Features\Monitoring\Infrastructure\Eloquent\Models\MonitorDailyStat;
use Features\Monitoring\Shared\Commands\RollupMonitorChecks;
use Features\Monitoring\Shared\Enums\CheckStatus;
use Features\Monitoring\Shared\Enums\IncidentStatus;
use Features\Monitoring\Shared\Notifications\MonthlyReportNotification;
use Features\Monitoring\Shared\Support\Reports\FailureClassifier;
use Features\Monitoring\Shared\Support\Reports\ReportToolOutput;
use Features\Monitoring\Shared\Support\Reports\ResponseHistogram;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    [$this->owner, $this->organization] = MonitoringFixtures::organization('pro-monthly');
    OrganizationSetting::factory()->create(['organization_id' => $this->organization->id, 'timezone' => 'UTC']);
    $this->api = fn ($user = null) => $this->actingAs($user ?? $this->owner, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id);

    $this->check = fn (Monitor $monitor, string $at, array $attributes = []) => MonitorCheck::factory()->forMonitor($monitor)->create([
        'checked_at' => $at,
        ...$attributes,
    ]);
});

it('classifies incident causes', function (string $cause, string $category): void {
    expect(FailureClassifier::classify($cause))->toBe($category);
})->with([
    ['Request failed: cURL error 28: Operation timed out after 10001 milliseconds', 'timeout'],
    ['Flow timed out at step 3 "Checkout".', 'timeout'],
    ['Request failed: cURL error 6: Could not resolve host: api.example.com', 'dns'],
    ['No A record found for example.com.', 'dns'],
    ['The A records of example.com do not contain "1.2.3.4" (found 5.6.7.8).', 'dns'],
    ['Request failed: cURL error 60: SSL certificate problem: certificate has expired', 'tls'],
    ['The SMTP TLS handshake failed.', 'tls'],
    ['Unexpected HTTP status 503.', 'http_5xx'],
    ['HTTP 502', 'http_5xx'],
    ['Unexpected HTTP status 404.', 'http_4xx'],
    ['Connection to port 5432 failed: refused', 'connection'],
    ['No reply to ping from 203.0.113.6.', 'connection'],
    ['Keyword "Welcome" was not found in the response.', 'assertion'],
    ['Unexpected HTTP status 301.', 'assertion'],
    ['No heartbeat received since 2026-10-01 10:00 (expected every 300 seconds).', 'heartbeat'],
    ['Step 2 "Click Pay": Could not click "#pay".', 'browser'],
    ['Something odd', 'other'],
    ['', 'other'],
]);

it('reads percentiles off a histogram', function (): void {
    $counts = ResponseHistogram::empty();
    $counts[2] = 90; // 100–150 ms
    $counts[8] = 10; // 750–1000 ms

    expect(ResponseHistogram::percentile($counts, 50))->toBeGreaterThanOrEqual(100)->toBeLessThan(150)
        ->and(ResponseHistogram::percentile($counts, 95))->toBeGreaterThanOrEqual(750)->toBeLessThan(1000)
        ->and(ResponseHistogram::percentile(ResponseHistogram::empty(), 95))->toBeNull()
        ->and(ResponseHistogram::merge([1, 2], [3, 4]))->toBe([4, 6]);
});

it('rolls checks up per day and region, backfilling on the first run', function (): void {
    $this->travelTo('2026-09-30 12:00:00');
    $monitor = Monitor::factory()->forOrganization($this->organization)->create();
    ($this->check)($monitor, '2026-09-29 10:00:00', ['response_time_ms' => 120, 'region' => 'eu']);
    ($this->check)($monitor, '2026-09-29 11:00:00', ['response_time_ms' => 180, 'region' => 'us']);
    ($this->check)($monitor, '2026-09-29 12:00:00', ['status' => CheckStatus::DOWN, 'status_code' => 503, 'response_time_ms' => 90, 'region' => 'eu']);
    ($this->check)($monitor, '2026-09-29 13:00:00', ['status' => CheckStatus::DOWN, 'status_code' => null, 'response_time_ms' => null, 'region' => 'eu']);
    ($this->check)($monitor, '2026-09-20 10:00:00', ['region' => 'eu']);
    ($this->check)($monitor, '2026-09-30 09:00:00', ['region' => null]);

    $this->artisan('monitors:rollup-checks')->assertSuccessful();

    $eu = MonitorDailyStat::query()->withoutOrganization()->where('date', '2026-09-29')->where('region', 'eu')->sole();
    expect($eu)->checks->toBe(3)->up_checks->toBe(1)->down_checks->toBe(2)
        ->failed_5xx->toBe(1)->failed_no_response->toBe(1)
        ->response_time_sum_ms->toBe(120)->response_time_count->toBe(1)
        ->and(array_sum($eu->histogram))->toBe(1)
        // the first run went back over the whole retention (90 days on this plan)
        ->and(MonitorDailyStat::query()->withoutOrganization()->where('date', '2026-09-20')->exists())->toBeTrue()
        ->and(MonitorDailyStat::query()->withoutOrganization()->where('date', '2026-09-30')->sole()->region)->toBe('');

    // Later runs recompute today and yesterday only, and the same result twice.
    MonitorCheck::query()->withoutOrganization()->whereDate('checked_at', '2026-09-20')->delete();
    $this->artisan('monitors:rollup-checks')->assertSuccessful();
    $this->artisan('monitors:rollup-checks')->assertSuccessful();

    expect(MonitorDailyStat::query()->withoutOrganization()->where('date', '2026-09-20')->exists())->toBeTrue()
        ->and(MonitorDailyStat::query()->withoutOrganization()->where('date', '2026-09-29')->count())->toBe(2);
});

it('catches up on the days a stopped scheduler missed', function (): void {
    $this->travelTo('2026-09-30 12:00:00');
    $monitor = Monitor::factory()->forOrganization($this->organization)->create();
    ($this->check)($monitor, '2026-09-30 09:00:00');
    $this->artisan('monitors:rollup-checks')->assertSuccessful();

    // Five days without a run, while checks kept coming in.
    $this->travelTo('2026-10-05 12:00:00');
    foreach (['2026-10-01', '2026-10-02', '2026-10-03', '2026-10-04', '2026-10-05'] as $day) {
        ($this->check)($monitor, "{$day} 09:00:00");
    }
    $this->artisan('monitors:rollup-checks')->assertSuccessful();

    expect(MonitorDailyStat::query()->withoutOrganization()->whereBetween('date', ['2026-10-01', '2026-10-05'])->count())->toBe(5);

    // Without the record of the last run, it goes back to the latest day rolled up.
    Cache::forget(RollupMonitorChecks::LAST_RUN_KEY);
    $this->travelTo('2026-10-08 12:00:00');
    foreach (['2026-10-06', '2026-10-07'] as $day) {
        ($this->check)($monitor, "{$day} 09:00:00");
    }
    $this->artisan('monitors:rollup-checks')->assertSuccessful();

    expect(MonitorDailyStat::query()->withoutOrganization()->whereIn('date', ['2026-10-06', '2026-10-07'])->count())->toBe(2);
});

it('never recomputes days older than the retention', function (): void {
    $this->travelTo('2026-09-30 12:00:00');
    $monitor = Monitor::factory()->forOrganization($this->organization)->create();
    MonitorDailyStat::query()->insert([
        'id' => (string) str()->uuid(), 'organization_id' => $this->organization->id, 'monitor_id' => $monitor->id,
        'date' => '2026-05-01', 'region' => '', 'checks' => 10, 'up_checks' => 10, 'down_checks' => 0,
        'histogram' => json_encode(ResponseHistogram::empty()),
    ]);

    $this->artisan('monitors:rollup-checks --days=400')->assertSuccessful();

    expect(MonitorDailyStat::query()->withoutOrganization()->where('date', '2026-05-01')->value('checks'))->toBe(10);

    $this->artisan('monitors:prune-checks')->assertSuccessful();

    expect(MonitorDailyStat::query()->withoutOrganization()->where('date', '2026-05-01')->exists())->toBeFalse();
});

it('reports availability, incidents, error budgets and responders over a range', function (): void {
    $this->travelTo('2026-09-30 12:00:00');
    $monitor = Monitor::factory()->forOrganization($this->organization)->create([
        'name' => 'API', 'slo_target' => 99.9, 'tags' => ['production'], 'created_at' => '2026-09-01',
    ]);
    $other = Monitor::factory()->forOrganization($this->organization)->create(['name' => 'Docs', 'tags' => ['staging'], 'created_at' => '2026-09-01']);

    foreach ([100, 200, 300] as $index => $ms) {
        ($this->check)($monitor, "2026-09-29 0{$index}:00:00", ['response_time_ms' => $ms]);
    }
    ($this->check)($monitor, '2026-09-29 10:00:00', ['status' => CheckStatus::DOWN, 'status_code' => 503]);
    ($this->check)($other, '2026-09-29 10:00:00');

    Incident::factory()->forMonitor($monitor)->create([
        'status' => IncidentStatus::RESOLVED,
        'cause' => 'Unexpected HTTP status 503.',
        'started_at' => '2026-09-29 10:00:00',
        'acknowledged_at' => '2026-09-29 10:02:00',
        'acknowledged_by' => $this->owner->id,
        'resolved_at' => '2026-09-29 10:10:00',
    ]);
    // Before the range: counted in the previous period only.
    Incident::factory()->forMonitor($monitor)->create(['started_at' => '2026-09-26 22:00:00', 'resolved_at' => '2026-09-26 22:30:00']);
    MaintenanceWindow::factory()->create([
        'organization_id' => $this->organization->id, 'title' => 'Database upgrade',
        'starts_at' => '2026-09-28 02:00:00', 'ends_at' => '2026-09-28 03:00:00',
    ]);

    $this->artisan('monitors:rollup-checks')->assertSuccessful();

    $report = ($this->api)()->getJson('/api/v1/reports/overview?from=2026-09-28&to=2026-09-30&tag=production')
        ->assertOk()
        ->assertJsonPath('data.range.days', 3)
        ->assertJsonPath('data.previous.from', '2026-09-25')
        ->assertJsonPath('data.filters.tags', ['production', 'staging'])
        ->assertJsonPath('data.totals.monitors', 1)
        ->assertJsonPath('data.totals.uptime_percentage', 75)
        ->assertJsonPath('data.totals.incidents', 1)
        ->assertJsonPath('data.totals.downtime_seconds', 600)
        ->assertJsonPath('data.totals.mtta_seconds', 120)
        ->assertJsonPath('data.totals.mttr_seconds', 600)
        ->assertJsonPath('data.totals.acknowledged_percentage', 100)
        ->assertJsonPath('data.previous_totals.incidents', 1)
        ->assertJsonPath('data.previous_totals.downtime_seconds', 1800)
        ->assertJsonPath('data.daily.1.date', '2026-09-29')
        ->assertJsonPath('data.daily.1.uptime_percentage', 75)
        ->assertJsonPath('data.daily.1.failures.http_5xx', 1)
        ->assertJsonPath('data.daily.0.uptime_percentage', null)
        ->assertJsonPath('data.maintenance.0.title', 'Database upgrade')
        ->assertJsonPath('data.causes.0', ['category' => 'http_5xx', 'incidents' => 1])
        ->assertJsonPath('data.noisiest.0.name', 'API')
        ->assertJsonPath('data.responders.0.name', $this->owner->name)
        ->assertJsonPath('data.responders.0.after_hours', 0)
        // 0.1% of the two and a half days elapsed by noon on the 30th, not of three full days.
        ->assertJsonPath('data.error_budgets.0.allowed_seconds', 216)
        ->assertJsonPath('data.error_budgets.0.remaining_seconds', -384)
        ->assertJsonPath('data.error_budgets.0.met', false)
        ->assertJsonPath('data.error_budgets.0.burn.0.remaining_seconds', 216)
        ->assertJsonPath('data.error_budgets.0.burn.1.remaining_seconds', -384)
        ->assertJsonPath('data.monitors.0.daily', [null, 75, null])
        ->assertJsonPath('data.monitors.0.slo_met', false)
        ->assertJsonCount(1, 'data.monitors')
        ->assertJsonPath('data.regions', [])
        ->json('data');

    // Tuesday 10:00.
    expect($report['heatmap'][1][10])->toBe(1)
        ->and(array_sum(array_map('array_sum', $report['heatmap'])))->toBe(1)
        ->and($report['totals']['p95_ms'])->toBeGreaterThanOrEqual(200)->toBeLessThan(400);
});

it('narrows the report to one monitor', function (): void {
    $this->travelTo('2026-09-30 12:00:00');
    $api = Monitor::factory()->forOrganization($this->organization)->create(['name' => 'API Gateway', 'slo_target' => 99.9, 'tags' => ['production'], 'created_at' => '2026-09-01']);
    $docs = Monitor::factory()->forOrganization($this->organization)->create(['name' => 'Docs', 'tags' => ['production'], 'created_at' => '2026-09-01']);
    ($this->check)($api, '2026-09-29 10:00:00', ['status' => CheckStatus::DOWN, 'status_code' => 503]);
    ($this->check)($docs, '2026-09-29 10:00:00');
    Incident::factory()->forMonitor($docs)->create(['started_at' => '2026-09-29 09:00:00', 'resolved_at' => '2026-09-29 09:30:00']);

    $mine = MaintenanceWindow::factory()->create(['organization_id' => $this->organization->id, 'title' => 'Gateway upgrade', 'starts_at' => '2026-09-28 02:00:00', 'ends_at' => '2026-09-28 03:00:00']);
    $mine->monitors()->attach($api->id);
    $theirs = MaintenanceWindow::factory()->create(['organization_id' => $this->organization->id, 'title' => 'Docs move', 'starts_at' => '2026-09-28 04:00:00', 'ends_at' => '2026-09-28 05:00:00']);
    $theirs->monitors()->attach($docs->id);

    $this->artisan('monitors:rollup-checks')->assertSuccessful();
    $query = "/api/v1/reports/overview?from=2026-09-28&to=2026-09-30&monitor={$api->id}";

    // The tag would keep both monitors: the monitor wins.
    ($this->api)()->getJson("{$query}&tag=production")
        ->assertOk()
        ->assertJsonPath('data.filters.monitor', ['id' => $api->id, 'name' => 'API Gateway'])
        ->assertJsonPath('data.filters.tag', null)
        ->assertJsonPath('data.totals.monitors', 1)
        ->assertJsonPath('data.totals.uptime_percentage', 0)
        ->assertJsonPath('data.totals.incidents', 0)
        ->assertJsonPath('data.maintenance.0.title', 'Gateway upgrade')
        ->assertJsonCount(1, 'data.maintenance')
        ->assertJsonCount(1, 'data.error_budgets')
        ->assertJsonCount(1, 'data.monitors');

    ($this->api)()->get("{$query}&format=csv")
        ->assertOk()
        ->assertHeader('Content-Disposition', 'attachment; filename="report-api-gateway-2026-09-28-2026-09-30.csv"');

    // A deleted monitor's link still resolves its name, but its report is empty.
    $api->delete();
    ($this->api)()->getJson($query)
        ->assertOk()
        ->assertJsonPath('data.filters.monitor.name', 'API Gateway')
        ->assertJsonPath('data.totals.monitors', 0)
        ->assertJsonCount(0, 'data.monitors');

    // Another organization's monitor reads as missing.
    [, $elsewhere] = MonitoringFixtures::organization('pro-monthly');
    $foreign = Monitor::factory()->forOrganization($elsewhere)->create();
    ($this->api)()->getJson("/api/v1/reports/overview?monitor={$foreign->id}")->assertNotFound();
    ($this->api)()->getJson('/api/v1/reports/overview?monitor=not-a-uuid')->assertUnprocessable();
});

it('leaves a deleted monitor out of the whole report', function (): void {
    $this->travelTo('2026-09-30 12:00:00');
    $kept = Monitor::factory()->forOrganization($this->organization)->create(['name' => 'Kept', 'slo_target' => 99.9, 'created_at' => '2026-09-01']);
    $gone = Monitor::factory()->forOrganization($this->organization)->create(['name' => 'Gone', 'slo_target' => 99.9, 'created_at' => '2026-09-01']);

    foreach ([$kept, $gone] as $monitor) {
        Incident::factory()->forMonitor($monitor)->create([
            'status' => IncidentStatus::RESOLVED, 'started_at' => '2026-09-29 10:00:00', 'resolved_at' => '2026-09-29 10:10:00',
        ]);
    }
    $gone->delete();

    ($this->api)()->getJson('/api/v1/reports/overview?from=2026-09-28&to=2026-09-30')
        ->assertOk()
        ->assertJsonPath('data.totals.monitors', 1)
        ->assertJsonPath('data.totals.incidents', 1)
        ->assertJsonPath('data.previous_totals.monitors', 1)
        ->assertJsonPath('data.monitors.*.name', ['Kept'])
        ->assertJsonPath('data.noisiest.*.name', ['Kept'])
        ->assertJsonPath('data.error_budgets.*.name', ['Kept']);
});

it('defaults to the last 30 days and validates the range', function (): void {
    $this->travelTo('2026-09-30 12:00:00');

    ($this->api)()->getJson('/api/v1/reports/overview')
        ->assertOk()
        ->assertJsonPath('data.range.from', '2026-09-01')
        ->assertJsonPath('data.range.to', '2026-09-30');

    // A range reaching into the future stops today.
    ($this->api)()->getJson('/api/v1/reports/overview?from=2026-09-29&to=2026-12-31&compare=0')
        ->assertOk()
        ->assertJsonPath('data.range.to', '2026-09-30')
        ->assertJsonPath('data.previous_totals', null);

    ($this->api)()->getJson('/api/v1/reports/overview?from=2026-09-10&to=2026-09-01')->assertUnprocessable()->assertJsonValidationErrors('from');
    ($this->api)()->getJson('/api/v1/reports/overview?from=2025-01-01&to=2026-09-30')->assertUnprocessable()->assertJsonValidationErrors('from');
    ($this->api)()->getJson('/api/v1/reports/overview?from=yesterday')->assertUnprocessable();
});

it('exports the monitor table as csv, quoting formulas', function (): void {
    $this->travelTo('2026-09-30 12:00:00');
    Monitor::factory()->forOrganization($this->organization)->create(['name' => '=HYPERLINK("x")', 'created_at' => '2026-09-01']);

    $response = ($this->api)()->get('/api/v1/reports/overview?from=2026-09-01&to=2026-09-30&format=csv')->assertOk();

    expect($response->headers->get('Content-Disposition'))->toContain('report-2026-09-01-2026-09-30.csv')
        ->and($response->getContent())->toContain('monitor,target,uptime_percentage')->toContain("'=HYPERLINK");
});

it('prints the report to pdf through the browser runner', function (): void {
    $this->travelTo('2026-09-30 12:00:00');
    Monitor::factory()->forOrganization($this->organization)->create(['name' => 'API', 'created_at' => '2026-09-01']);

    config(['monitoring.browser.url' => '']);
    ($this->api)()->get('/api/v1/reports/overview?format=pdf')->assertStatus(503);

    config(['monitoring.browser.url' => 'http://runner.test', 'monitoring.browser.token' => 'secret']);
    Http::fake(['runner.test/pdf' => Http::response('%PDF-1.7 fake', 200, ['Content-Type' => 'application/pdf'])]);

    $response = ($this->api)()->get('/api/v1/reports/overview?format=pdf')->assertOk();

    expect($response->headers->get('Content-Type'))->toBe('application/pdf')
        ->and($response->getContent())->toStartWith('%PDF-');
    Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer secret')
        && str_contains($request['html'], 'Availability report')
        && str_contains($request['html'], 'API')
        && ! str_contains($request['html'], '<script'));
});

it('prints one monitor\'s pdf without ranking monitors', function (): void {
    $this->travelTo('2026-09-30 12:00:00');
    $api = Monitor::factory()->forOrganization($this->organization)->create(['name' => 'API', 'created_at' => '2026-09-01']);
    $web = Monitor::factory()->forOrganization($this->organization)->create(['name' => 'Web app', 'created_at' => '2026-09-01']);
    Incident::factory()->forMonitor($api)->create(['status' => IncidentStatus::RESOLVED, 'cause' => 'Unexpected HTTP status 503.', 'started_at' => '2026-09-29 10:00:00', 'resolved_at' => '2026-09-29 10:05:00']);
    Incident::factory()->forMonitor($web)->create(['status' => IncidentStatus::RESOLVED, 'cause' => 'Unexpected HTTP status 500.', 'started_at' => '2026-09-29 11:00:00', 'resolved_at' => '2026-09-29 11:05:00']);

    config(['monitoring.browser.url' => 'http://runner.test', 'monitoring.browser.token' => 'secret']);
    Http::fake(['runner.test/pdf' => Http::response('%PDF-1.7 fake', 200, ['Content-Type' => 'application/pdf'])]);

    ($this->api)()->get("/api/v1/reports/overview?format=pdf&monitor={$api->id}")->assertOk();

    Http::assertSent(fn (Request $request) => str_contains($request['html'], '· API')
        && str_contains($request['html'], 'Incidents by cause')
        && ! str_contains($request['html'], 'Most incidents')
        && ! str_contains($request['html'], '<h2>Monitors</h2>')
        && ! str_contains($request['html'], 'Web app')
        && ! str_contains($request['html'], ' monitors · '));
});

it('e-mails last month\'s report with its pdf on the first of the month', function (): void {
    Notification::fake();
    config(['monitoring.browser.url' => 'http://runner.test', 'monitoring.browser.token' => 'secret']);
    Http::fake(['runner.test/pdf' => Http::response('%PDF-1.7 fake', 200)]);

    ($this->api)(MonitoringFixtures::member($this->organization))->putJson('/api/v1/monitoring/settings', ['monthly_report' => true])->assertForbidden();
    ($this->api)()->putJson('/api/v1/monitoring/settings', ['monthly_report' => true])
        ->assertOk()->assertJsonPath('data.monthly_report', true)->assertJsonPath('data.weekly_report', false);
    Monitor::factory()->forOrganization($this->organization)->create(['name' => 'API', 'created_at' => '2026-09-01']);

    $this->travelTo('2026-10-02 08:10:00');
    $this->artisan('monitors:monthly-reports')->expectsOutput('Sent 0 monthly report(s).');

    $this->travelTo('2026-10-01 08:10:00');
    $this->artisan('monitors:monthly-reports')->expectsOutput('Sent 1 monthly report(s).');
    $this->artisan('monitors:monthly-reports')->expectsOutput('Sent 0 monthly report(s).');

    Notification::assertSentTo($this->owner, MonthlyReportNotification::class, function (MonthlyReportNotification $notification, $channels, $notifiable) {
        $mail = $notification->toMail($notifiable);

        return $notification->from === '2026-09-01'
            && $notification->to === '2026-09-30'
            && $mail->subject === 'Monthly uptime report for September 2026: '.$this->organization->name
            && count($mail->rawAttachments) === 2;
    });
});

it('shares report metrics with tools without exposing monitor targets', function (): void {
    $this->travelTo('2026-09-30 12:00:00');
    $secretUrl = 'https://example.com/private?token=secret';
    $monitor = Monitor::factory()->forOrganization($this->organization)
        ->create(['name' => 'Alpha', 'url' => $secretUrl, 'created_at' => '2026-09-07']);
    Monitor::factory()->forOrganization($this->organization)->create(['name' => 'Beta', 'created_at' => '2026-09-07']);
    Monitor::factory()->create(['name' => 'Foreign monitor', 'created_at' => '2026-09-07']);

    $overview = app(GetReportOverviewHandler::class)($this->organization, from: '2026-09-01', to: '2026-09-29');
    $sla = app(GetSlaReportHandler::class)($this->organization, '2026-09');

    foreach ([
        [$overview, ReportToolOutput::overview($overview, perPage: 1)],
        [$sla, ReportToolOutput::sla($sla, perPage: 1)],
    ] as [$report, $output]) {
        expect($report['monitors'])->toHaveCount(2);
        expect($report['monitors'][0]['target'])->toBe($secretUrl)
            ->and($output['totals'])->toBe($report['totals'])
            ->and($output['monitors'])->toHaveCount(1)
            ->and($output['monitors'][0]['monitor_id'])->toBe($monitor->id)
            ->and($output['monitors'][0]['uptime_percentage'])->toBeNull()
            ->and($output['monitors'][0])->not->toHaveKey('target')
            ->and($output['monitors'][0])->not->toHaveKey('daily')
            ->and($output['pagination'])->toBe(['page' => 1, 'per_page' => 1, 'total' => 2, 'next_page' => 2]);
    }

    $secondPage = ReportToolOutput::overview($overview, page: 2, perPage: 1);

    expect($secondPage['monitors'][0]['name'])->toBe('Beta')
        ->and($secondPage['pagination']['next_page'])->toBeNull();
});
