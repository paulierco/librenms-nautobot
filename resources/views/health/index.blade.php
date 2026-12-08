@extends('layouts.librenmsv1')

@section('content')
<div class="container-fluid" style="max-width:1100px;margin:22px auto" data-nautobot-health>
    <div class="panel panel-default">
        <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
            <strong><i class="fa fa-heartbeat"></i> Nautobot Integration — API Health &amp; Scalability</strong>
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
            @endphp

            {{-- Primary Health KPIs --}}
            <div class="row" style="margin-bottom:14px">
                <div class="col-sm-3 col-xs-6" style="margin-bottom:10px">
                    <div class="well well-sm" style="margin:0;text-align:center">
                        <div class="text-muted" style="font-size:11px;text-transform:uppercase">Authentication &amp; API</div>
                        <div style="font-size:18px;font-weight:700;margin-top:4px">
                            @if(!empty($health['auth_ok']))
                                <span class="text-success"><i class="fa fa-check-circle"></i> Healthy</span>
                            @else
                                <span class="text-danger"><i class="fa fa-times-circle"></i> Unreachable</span>
                            @endif
                        </div>
                        <div class="text-muted" style="font-size:11px">{{ $health['nautobot_version'] ?: ($health['error'] ?? 'Not connected') }}</div>
                    </div>
                </div>
                <div class="col-sm-3 col-xs-6" style="margin-bottom:10px">
                    <div class="well well-sm" style="margin:0;text-align:center">
                        <div class="text-muted" style="font-size:11px;text-transform:uppercase">API Latency (Avg / P95)</div>
                        <div style="font-size:18px;font-weight:700;margin-top:4px">{{ (int) ($m['avg_latency_ms'] ?? 0) }} ms <small class="text-muted">/ {{ (int) ($m['p95_latency_ms'] ?? 0) }} ms</small></div>
                        <div class="text-muted" style="font-size:11px">Live probe: {{ (int) ($health['probe_latency_ms'] ?? 0) }} ms · {{ (int) ($m['rpm'] ?? 0) }} req/min</div>
                    </div>
                </div>
                <div class="col-sm-3 col-xs-6" style="margin-bottom:10px">
                    <div class="well well-sm" style="margin:0;text-align:center">
                        <div class="text-muted" style="font-size:11px;text-transform:uppercase">Cache Hit Rate</div>
                        <div style="font-size:18px;font-weight:700;margin-top:4px">{{ number_format((float) ($m['cache_hit_rate_pct'] ?? 0), 1) }}%</div>
                        <div class="text-muted" style="font-size:11px">{{ (int) ($m['cache_hits'] ?? 0) }} hits / {{ (int) ($m['cache_misses'] ?? 0) }} misses ({{ $health['cache_driver'] ?? 'file' }})</div>
                    </div>
                </div>
                <div class="col-sm-3 col-xs-6" style="margin-bottom:10px">
                    <div class="well well-sm" style="margin:0;text-align:center">
                        <div class="text-muted" style="font-size:11px;text-transform:uppercase">API Errors / Unresolved</div>
                        <div style="font-size:18px;font-weight:700;margin-top:4px">
                            <span class="{{ ((int) ($m['error_count'] ?? 0)) > 0 ? 'text-warning' : 'text-success' }}">{{ (int) ($m['error_count'] ?? 0) }}</span>
                            <small class="text-muted">({{ number_format((float) ($m['error_rate_pct'] ?? 0), 1) }}%)</small>
                        </div>
                        <div class="text-muted" style="font-size:11px">Unresolved devices: {{ (int) ($health['unresolved_devices'] ?? 0) }}</div>
                    </div>
                </div>
            </div>

            <div class="row">
                <div class="col-md-6">
                    <div class="panel panel-default">
                        <div class="panel-heading"><strong>Capabilities &amp; Runtime Status</strong></div>
                        <table class="table table-condensed table-striped" style="margin:0;font-size:12px">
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
                        <table class="table table-condensed table-striped" style="margin:0;font-size:12px">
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
        </div>
    </div>
</div>
@endsection
