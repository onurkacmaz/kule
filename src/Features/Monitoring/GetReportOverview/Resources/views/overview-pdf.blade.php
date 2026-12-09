@php
    use Features\Monitoring\Shared\Support\Reports\ReportCharts as C;

    $totals = $report['totals'];
    $previous = $report['previous_totals'];
    // One monitor's report: no ranking of monitors and no one-row monitor table.
    $single = ($report['filters']['monitor'] ?? null) !== null;
    $targets = collect($report['monitors'])->pluck('slo_target')->filter()->unique()->values();
    $causeLabels = [
        'timeout' => 'Timeout', 'dns' => 'DNS', 'tls' => 'TLS / certificate', 'connection' => 'Connection',
        'http_5xx' => 'HTTP 5xx', 'http_4xx' => 'HTTP 4xx', 'assertion' => 'Assertion / content',
        'heartbeat' => 'Missed heartbeat', 'browser' => 'Browser step', 'other' => 'Other',
    ];
    $maxCause = max([1, ...array_column($report['causes'], 'incidents')]);
    $delta = function (?float $now, ?float $before, string $kind) {
        if ($now === null || $before === null) {
            return '';
        }
        $diff = $now - $before;
        if (abs($diff) < 0.0005) {
            return 'no change';
        }
        $text = $kind === 'percent'
            ? sprintf('%+.3f pts', $diff)
            : ($kind === 'duration' ? ($diff > 0 ? '+' : '').C::duration((int) $diff) : sprintf('%+d', $diff));

        return $text.' vs previous';
    };
@endphp
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Availability report {{ $report['range']['from'] }} – {{ $report['range']['to'] }}</title>
<style>
    @page { size: A4; }
    * { box-sizing: border-box; }
    body { margin: 0; color: {{ C::INK }}; font: 10.5px/1.45 -apple-system, "Segoe UI", "Helvetica Neue", Arial, sans-serif; }
    header { display: flex; justify-content: space-between; align-items: baseline; padding-bottom: 14px; }
    h1 { margin: 0; font-size: 20px; font-weight: 600; letter-spacing: -0.01em; }
    h2 { margin: 26px 0 10px; font-size: 13px; font-weight: 600; }
    .muted { color: {{ C::MUTED }}; }
    .kpis { display: grid; grid-template-columns: repeat(3, 1fr); gap: 1px; background: {{ C::GRID }}; border: 1px solid {{ C::GRID }}; border-radius: 8px; overflow: hidden; }
    .kpi { background: #fff; padding: 10px 14px 12px; }
    .kpi .label { color: {{ C::MUTED }}; }
    .kpi .value { font-size: 20px; font-weight: 600; letter-spacing: -0.02em; margin-top: 2px; }
    .kpi .delta { color: {{ C::MUTED }}; font-size: 9.5px; }
    table { width: 100%; border-collapse: collapse; }
    th { text-align: left; font-weight: 500; color: {{ C::MUTED }}; padding: 6px 8px; border-bottom: 1px solid {{ C::GRID }}; }
    td { padding: 6px 8px; border-bottom: 1px solid {{ C::GRID }}; vertical-align: middle; }
    td.num, th.num { text-align: right; font-variant-numeric: tabular-nums; }
    tr { page-break-inside: avoid; }
    .bar { display: flex; align-items: center; gap: 8px; }
    .bar span.track { flex: 1; height: 8px; }
    .bar span.fill { display: block; height: 8px; border-radius: 0 4px 4px 0; background: {{ C::SERIES }}; }
    .down { color: {{ C::DOWN }}; font-weight: 600; }
    .up { color: {{ C::UP }}; }
    .note { margin-top: 8px; font-size: 9.5px; color: {{ C::MUTED }}; }
    .two { display: grid; grid-template-columns: 1fr 1fr; gap: 24px; }
</style>
</head>
<body>
<header>
    <div>
        <h1>Availability report</h1>
        <div class="muted">{{ $organization }}@if ($report['filters']['monitor'] ?? null) · {{ $report['filters']['monitor']['name'] }}@elseif ($report['filters']['tag']) · tag “{{ $report['filters']['tag'] }}”@endif</div>
    </div>
    <div class="muted">{{ $report['range']['from'] }} to {{ $report['range']['to'] }} · {{ $report['range']['timezone'] }}</div>
</header>

<section class="kpis">
    <div class="kpi"><div class="label">Uptime</div><div class="value">{{ C::percent($totals['uptime_percentage']) }}</div><div class="delta">{{ $delta($totals['uptime_percentage'], $previous['uptime_percentage'] ?? null, 'percent') }}</div></div>
    <div class="kpi"><div class="label">Incidents</div><div class="value">{{ $totals['incidents'] }}</div><div class="delta">{{ $previous ? $delta($totals['incidents'], $previous['incidents'], 'count') : '' }}</div></div>
    <div class="kpi"><div class="label">Downtime</div><div class="value">{{ C::duration($totals['downtime_seconds']) }}</div><div class="delta">{{ $previous ? $delta($totals['downtime_seconds'], $previous['downtime_seconds'], 'duration') : '' }}</div></div>
    <div class="kpi"><div class="label">Mean time to acknowledge</div><div class="value">{{ C::duration($totals['mtta_seconds']) }}</div><div class="delta">{{ $delta($totals['mtta_seconds'], $previous['mtta_seconds'] ?? null, 'duration') }}</div></div>
    <div class="kpi"><div class="label">Mean time to recovery</div><div class="value">{{ C::duration($totals['mttr_seconds']) }}</div><div class="delta">{{ $delta($totals['mttr_seconds'], $previous['mttr_seconds'] ?? null, 'duration') }}</div></div>
    <div class="kpi"><div class="label">p95 response time</div><div class="value">{{ C::ms($totals['p95_ms']) }}</div><div class="delta">@unless ($single){{ $totals['monitors'] }} monitors · @endunless{{ number_format($totals['checks']) }} checks</div></div>
</section>

@php($chart = $charts->uptime($report['daily'], $targets->count() === 1 ? (float) $targets->first() : null))
@if ($chart !== '')
    <h2>Daily uptime</h2>
    {!! $chart !!}
    @if ($targets->count() === 1)<div class="note">Dashed line: the {{ C::percent((float) $targets->first()) }} SLO target.</div>@endif
@endif

@if ($report['error_budgets'] !== [])
    <h2>Error budgets</h2>
    <table>
        <thead><tr><th>Monitor</th><th class="num">Target</th><th class="num">Budget</th><th class="num">Downtime</th><th class="num">Remaining</th><th class="num">Used</th></tr></thead>
        <tbody>
        @foreach ($report['error_budgets'] as $budget)
            <tr>
                <td>{{ $budget['name'] }}</td>
                <td class="num">{{ C::percent($budget['target']) }}</td>
                <td class="num">{{ C::duration($budget['allowed_seconds']) }}</td>
                <td class="num">{{ C::duration($budget['downtime_seconds']) }}</td>
                <td class="num {{ $budget['remaining_seconds'] < 0 ? 'down' : '' }}">{{ C::duration($budget['remaining_seconds']) }}</td>
                <td class="num {{ $budget['used_percentage'] > 100 ? 'down' : '' }}">{{ C::percent($budget['used_percentage'], 1) }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
@endif

@if ($single)
    @if ($report['causes'] !== [])
        <h2>Incidents by cause</h2>
        <table>
            @foreach ($report['causes'] as $cause)
                <tr>
                    <td style="width: 30%">{{ $causeLabels[$cause['category']] ?? $cause['category'] }}</td>
                    <td><div class="bar"><span class="track"><span class="fill" style="width: {{ round($cause['incidents'] / $maxCause * 100, 1) }}%"></span></span><span>{{ $cause['incidents'] }}</span></div></td>
                </tr>
            @endforeach
        </table>
    @endif
@elseif ($report['causes'] !== [] || $report['noisiest'] !== [])
    <div class="two">
        <section>
            <h2>Incidents by cause</h2>
            <table>
                @foreach ($report['causes'] as $cause)
                    <tr>
                        <td style="width: 40%">{{ $causeLabels[$cause['category']] ?? $cause['category'] }}</td>
                        <td><div class="bar"><span class="track"><span class="fill" style="width: {{ round($cause['incidents'] / $maxCause * 100, 1) }}%"></span></span><span>{{ $cause['incidents'] }}</span></div></td>
                    </tr>
                @endforeach
            </table>
        </section>
        <section>
            <h2>Most incidents</h2>
            <table>
                @foreach ($report['noisiest'] as $row)
                    <tr><td>{{ $row['name'] }}</td><td class="num">{{ $row['incidents'] }}</td><td class="num muted">{{ C::duration($row['downtime_seconds']) }}</td></tr>
                @endforeach
            </table>
        </section>
    </div>
@endif

@if ($single)
<div class="note">Response times are read from per-day histograms and are accurate to their bucket.</div>
@else
<h2>Monitors</h2>
<table>
    <thead><tr><th>Monitor</th><th>Daily</th><th class="num">Uptime</th><th class="num">Incidents</th><th class="num">Downtime</th><th class="num">MTTR</th><th class="num">p95</th><th class="num">SLO</th></tr></thead>
    <tbody>
    @forelse ($report['monitors'] as $row)
        <tr>
            <td>{{ $row['name'] }}@if ($row['target'])<div class="muted">{{ \Illuminate\Support\Str::limit($row['target'], 48) }}</div>@endif</td>
            <td>{!! $charts->strip($row['daily']) !!}</td>
            <td class="num">{{ C::percent($row['uptime_percentage']) }}</td>
            <td class="num">{{ $row['incidents'] }}</td>
            <td class="num">{{ C::duration($row['downtime_seconds']) }}</td>
            <td class="num">{{ C::duration($row['mttr_seconds']) }}</td>
            <td class="num">{{ C::ms($row['p95_ms']) }}</td>
            <td class="num">
                @if ($row['slo_target'] === null)<span class="muted">–</span>
                @elseif ($row['slo_met'])<span class="up">Met</span>
                @else<span class="down">Missed</span>@endif
            </td>
        </tr>
    @empty
        <tr><td colspan="8" class="muted">No monitors in this range.</td></tr>
    @endforelse
    </tbody>
</table>
<div class="note">Daily cells: green is 99.9% or more, light green 98% or more, amber 95% or more, red below 95%, grey had no checks. Response times are read from per-day histograms and are accurate to their bucket.</div>
@endif
</body>
</html>
