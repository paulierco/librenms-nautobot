@extends('layouts.librenmsv1')

@section('content')
<div class="container-fluid" style="max-width:1100px;margin:22px auto" data-nautobot-health>
    @include('nautobot::partials._styles')
    <div class="panel panel-default nb-ui">
        <div class="panel-heading nb-head">
            <h3 class="nb-title"><i class="fa fa-heartbeat"></i>Nautobot API health</h3>
            <div style="display:flex;gap:8px">
                <a href="{{ route('nautobot.overview') }}" class="btn btn-default btn-xs"><i class="fa fa-th-list"></i> Fleet Overview</a>
                <a href="{{ route('nautobot.settings') }}" class="btn btn-default btn-xs"><i class="fa fa-cog"></i> Settings</a>
                <a href="{{ route('nautobot.api.health') }}" target="_blank" class="btn btn-default btn-xs"><i class="fa fa-code"></i> JSON API</a>
            </div>
        </div>
        <div class="panel-body">
            @php
                $m = is_array($health['metrics'] ?? null) ? $health['metrics'] : [];
                $circ = is_array($health['circuit'] ?? null) ? $health['circuit'] : [];
                $missingTables = is_array($health['missing_tables'] ?? null) ? $health['missing_tables'] : [];
                $damagedLegacy = is_array($health['damaged_legacy_files'] ?? null) ? $health['damaged_legacy_files'] : [];
            @endphp

            @if($missingTables !== [])
                <div class="alert alert-warning" style="padding:8px 12px;margin-bottom:12px;font-size:12px">
                    <i class="fa fa-exclamation-triangle"></i>
                    <strong>Run the plugin migrations:</strong> <code>./lnms migrate</code> (missing: {{ implode(', ', $missingTables) }}).
                </div>
            @endif
            @if($damagedLegacy !== [])
                <div class="alert alert-danger" style="padding:8px 12px;margin-bottom:12px;font-size:12px">
                    <i class="fa fa-exclamation-circle"></i>
                    <strong>Old data was not imported (legacy JSON file still present):</strong> {{ implode(', ', $damagedLegacy) }}. Repair if damaged or retry with <code>php artisan nautobot:import-legacy-state</code>.
                </div>
            @endif

            {{-- Primary Health KPIs --}}
            @php
                $errCount = (int) ($m['error_count'] ?? 0);
            @endphp
            <div class="nb-kpi-grid">
                <div class="nb-kpi {{ !empty($health['auth_ok']) ? 'is-ok' : 'is-err' }}">
                    <div class="nb-kpi-lbl">Authentication &amp; API</div>
                    <div class="nb-kpi-num">{{ !empty($health['auth_ok']) ? 'Healthy' : 'Unreachable' }}</div>
                    <div class="nb-kpi-sub">{{ $health['nautobot_version'] ?: ($health['error'] ?? 'Not connected') }}</div>
                </div>
                <div class="nb-kpi">
                    <div class="nb-kpi-lbl">API Latency (Avg / P95)</div>
                    <div class="nb-kpi-num">{{ (int) ($m['avg_latency_ms'] ?? 0) }} ms <span class="nb-kpi-unit">/ {{ (int) ($m['p95_latency_ms'] ?? 0) }} ms</span></div>
                    <div class="nb-kpi-sub">Live probe: {{ (int) ($health['probe_latency_ms'] ?? 0) }} ms · {{ (int) ($m['rpm'] ?? 0) }} req/min</div>
                </div>
                <div class="nb-kpi">
                    <div class="nb-kpi-lbl">Cache Hit Rate</div>
                    <div class="nb-kpi-num">{{ number_format((float) ($m['cache_hit_rate_pct'] ?? 0), 1) }}%</div>
                    <div class="nb-kpi-sub">{{ (int) ($m['cache_hits'] ?? 0) }} hits / {{ (int) ($m['cache_misses'] ?? 0) }} misses ({{ $health['cache_driver'] ?? 'file' }})</div>
                </div>
                <div class="nb-kpi {{ $errCount > 0 ? 'is-warn' : '' }}">
                    <div class="nb-kpi-lbl">API Errors / Unresolved</div>
                    <div class="nb-kpi-num">{{ $errCount }} <span class="nb-kpi-unit">({{ number_format((float) ($m['error_rate_pct'] ?? 0), 1) }}%)</span></div>
                    <div class="nb-kpi-sub">Unresolved devices: {{ (int) ($health['unresolved_devices'] ?? 0) }}</div>
                </div>
            </div>

            <div class="row">
                <div class="col-md-6">
                    <div class="panel panel-default">
                        <div class="panel-heading"><strong>Capabilities &amp; Runtime Status</strong></div>
                        <table class="table table-condensed" style="margin:0;font-size:12px">
                            <tbody>
                                <tr><th>Nautobot URL</th><td><code>{{ $health['base_url'] ?: '—' }}</code></td></tr>
                                <tr><th>Circuit Breaker</th><td>
                                    @if(!empty($circ['open']))
                                        <span class="label label-danger">OPEN ({{ (int) ($circ['failures'] ?? 0) }} failures)</span>
                                    @else
                                        <span class="label label-success">Closed</span>
                                    @endif
                                </td></tr>
                                <tr><th>GraphQL API</th><td><span class="label {{ !empty($health['graphql_ok']) ? 'label-success' : 'label-default' }}">{{ !empty($health['graphql_ok']) ? 'Supported' : 'Unavailable' }}</span></td></tr>
                                <tr><th>Dedicated Write Token</th><td><span class="label {{ !empty($health['dedicated_write_token']) ? 'label-success' : 'label-default' }}">{{ !empty($health['dedicated_write_token']) ? 'Separated' : 'Shared Read Token' }}</span></td></tr>
                                <tr><th>Webhook Receiver</th><td><span class="label {{ !empty($health['webhook_enabled']) ? 'label-success' : 'label-default' }}">{{ !empty($health['webhook_enabled']) ? 'Active (/plugin/nautobot/webhook)' : 'Disabled' }}</span></td></tr>
                                <tr><th>Last Background Sync</th><td>
                                    @if(!empty($m['last_sync_at']))
                                        {{ $m['last_sync_at'] }} ({{ $m['last_sync_type'] ?? 'sync' }}, {{ (int) ($m['last_sync_processed'] ?? 0) }} items)
                                    @else
                                        <span class="text-muted">Run <code>php artisan nautobot:sync-cache</code> via cron</span>
                                    @endif
                                </td></tr>
                                <tr><th>Installed Nautobot Apps</th><td>
                                    @if(!empty($health['installed_apps']))
                                        @foreach($health['installed_apps'] as $app)
                                            <span class="label label-info" style="display:inline-block;margin:1px 2px">{{ $app }}</span>
                                        @endforeach
                                    @else
                                        <span class="text-muted">—</span>
                                    @endif
                                </td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="panel panel-default">
                        <div class="panel-heading"><strong>Recommended Per-Module Refresh &amp; Background Sync</strong></div>
                        <table class="table table-condensed" style="margin:0;font-size:12px">
                            <thead><tr><th>Information</th><th>Suggested Refresh</th></tr></thead>
                            <tbody>
                                @foreach(($health['freshness_policy'] ?? []) as $fp)
                                    <tr><td>{{ $fp['module'] }}</td><td>{{ $fp['recommended'] }}</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                        <div class="panel-footer" style="font-size:11px">
                            <strong>Background pre-warmer:</strong> <code>php artisan nautobot:sync-cache --limit=250</code><br>
                            <strong>Real-time invalidation:</strong> Point a Nautobot Webhook to <code>{{ url('/plugin/nautobot/webhook') }}</code> with <code>NAUTOBOT_WEBHOOK_SECRET</code>.
                        </div>
                    </div>
                </div>
            </div>

            @php
                $taskRows = is_array($health['tasks'] ?? null) ? $health['tasks'] : [];
            @endphp
            @if($taskRows !== [])
                <div class="panel panel-default" style="margin-top:12px">
                    <div class="panel-heading"><strong>Scheduled Tasks</strong></div>
                    <table class="table table-condensed table-striped" style="margin:0;font-size:12px">
                        <thead>
                            <tr>
                                <th>Task</th>
                                <th>State</th>
                                <th>Last run</th>
                                <th>Last success</th>
                                <th>Counts</th>
                                <th>Error</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($taskRows as $tr)
                                @php
                                    $tState = (string) ($tr['state'] ?? 'never_run');
                                    $tClass = $tState === 'ok' ? 'label-success' : ($tState === 'stopped' ? 'label-danger' : ($tState === 'failed' ? 'label-warning' : 'label-default'));
                                    $tCounts = is_array($tr['counts'] ?? null) ? $tr['counts'] : [];
                                    $tParts = [];
                                    foreach ($tCounts as $ck => $cv) {
                                        $tParts[] = $ck.'='.$cv;
                                    }
                                @endphp
                                <tr>
                                    <td><strong>{{ $tr['label'] ?? $tr['task'] }}</strong><br><small class="text-muted"><code>{{ $tr['task'] ?? '' }}</code></small></td>
                                    <td><span class="label {{ $tClass }}">{{ $tr['state_label'] ?? 'Never run' }}</span></td>
                                    <td>{{ !empty($tr['finished_at']) ? $tr['finished_at'] : '—' }}</td>
                                    <td>{{ !empty($tr['last_success_at']) ? $tr['last_success_at'] : '—' }}</td>
                                    <td>{{ $tParts !== [] ? implode(', ', $tParts) : '—' }}</td>
                                    <td style="max-width:260px;overflow-wrap:anywhere">{{ !empty($tr['error']) ? $tr['error'] : '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>
</div>
@endsection
