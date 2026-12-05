@extends('layouts.librenmsv1')

@section('content')
@php
    $configured = !empty($fleet['configured']);
    $connected = !empty($fleet['connected']);
    $counts = $fleet['counts'] ?? [];
@endphp
<div class="container-fluid" style="max-width:1350px;margin:22px auto">
    <style>
        .nb-ov { --nb-border:#e5eaf2; --nb-card:#fff; --nb-muted:#68758a; --nb-ink:#1f2d42; }
        .dark .nb-ov { --nb-border:#3e444c; --nb-card:#2e3338; --nb-muted:#8a939e; --nb-ink:#d4d8dd; }
        .nb-kpi-grid { display:grid; grid-template-columns:repeat(auto-fit, minmax(170px, 1fr)); gap:10px; margin-bottom:16px; }
        .nb-kpi { border:1px solid var(--nb-border); border-radius:8px; padding:12px 14px; background:var(--nb-card); }
        .nb-kpi-num { font-size:22px; font-weight:700; color:var(--nb-ink); }
        .nb-kpi-lbl { font-size:11px; color:var(--nb-muted); text-transform:uppercase; }
    </style>

    <div class="panel panel-default nb-ov">
        <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
            <strong><i class="fa fa-sitemap"></i> Nautobot — Source of Truth Overview</strong>
            <div style="display:flex;gap:8px;align-items:center">
                @if($connected)
                    <span class="label label-success">Connected · Nautobot {{ $fleet['version'] ?? '2.x' }}</span>
                    @if(!empty($fleet['baseUrl']))
                        <a href="{{ $fleet['baseUrl'] }}" target="_blank" rel="noopener" class="btn btn-primary btn-xs"><i class="fa fa-external-link"></i> Open Nautobot</a>
                    @endif
                @endif
                <a href="{{ route('nautobot.overview', ['refresh' => 1]) }}" class="btn btn-default btn-xs"><i class="fa fa-refresh"></i> Refresh</a>
            </div>
        </div>
        <div class="panel-body">
            @if(!$configured)
                <div class="alert alert-info" style="margin:0">
                    <strong>Nautobot is not configured yet.</strong> Add <code>NAUTOBOT_URL</code> and <code>NAUTOBOT_TOKEN</code> to <code>/opt/librenms/.env</code> and run <code>php artisan config:clear</code>.
                </div>
            @elseif(!$connected)
                <div class="alert alert-danger" style="margin:0">
                    <strong>Cannot connect to Nautobot ({{ $fleet['baseUrl'] ?? '' }}):</strong> {{ $fleet['error'] ?? 'Unknown error' }}
                </div>
            @else
                <div class="nb-kpi-grid">
                    <div class="nb-kpi"><div class="nb-kpi-num">{{ $counts['devices'] ?? 0 }}</div><div class="nb-kpi-lbl">Nautobot Devices</div></div>
                    <div class="nb-kpi"><div class="nb-kpi-num">{{ $counts['circuits'] ?? 0 }}</div><div class="nb-kpi-lbl">WAN / ISP Circuits</div></div>
                    <div class="nb-kpi"><div class="nb-kpi-num">{{ $counts['non_active'] ?? 0 }}</div><div class="nb-kpi-lbl">Non-Active Devices</div></div>
                    <div class="nb-kpi"><div class="nb-kpi-num">{{ $counts['gc_non_compliant'] !== null ? $counts['gc_non_compliant'] : '—' }}</div><div class="nb-kpi-lbl">Golden Config Non-Compliant</div></div>
                    <div class="nb-kpi"><div class="nb-kpi-num">{{ $counts['hw_notices'] !== null ? $counts['hw_notices'] : '—' }}</div><div class="nb-kpi-lbl">Hardware Lifecycle Notices</div></div>
                    <div class="nb-kpi"><div class="nb-kpi-num">{{ $counts['maintenances'] !== null ? $counts['maintenances'] : '—' }}</div><div class="nb-kpi-lbl">Circuit Maintenances</div></div>
                </div>

                @if(count($fleet['nonActiveDevices'] ?? []) > 0)
                    <h4 style="font-size:14px;font-weight:650">Devices Not Active in Nautobot (Maintenance / Staged / Decommissioning)</h4>
                    <div class="table-responsive" style="margin-bottom:16px">
                        <table class="table table-striped table-condensed" style="font-size:12px">
                            <thead><tr><th>Device</th><th>Status</th><th>Role</th><th>Location</th><th>Rack</th></tr></thead>
                            <tbody>
                                @foreach($fleet['nonActiveDevices'] as $d)
                                    <tr>
                                        <td>@if($d['ui_url'] !== '')<a href="{{ $d['ui_url'] }}" target="_blank" rel="noopener"><strong>{{ $d['name'] }}</strong></a>@else<strong>{{ $d['name'] }}</strong>@endif</td>
                                        <td><span class="label label-warning">{{ $d['status'] }}</span></td>
                                        <td>{{ $d['role'] ?: '—' }}</td>
                                        <td>{{ $d['location'] ?: '—' }}</td>
                                        <td>{{ $d['rack'] ?: '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif

                @if(count($fleet['gcNonCompliant'] ?? []) > 0)
                    <h4 style="font-size:14px;font-weight:650">Golden Config — Non-Compliant Rules</h4>
                    <div class="table-responsive" style="margin-bottom:16px">
                        <table class="table table-striped table-condensed" style="font-size:12px">
                            <thead><tr><th>Device</th><th>Feature / Rule</th><th>Last Updated</th></tr></thead>
                            <tbody>
                                @foreach($fleet['gcNonCompliant'] as $row)
                                    <tr>
                                        <td><strong>{{ $row['device']['name'] ?? $row['device']['display'] ?? '—' }}</strong></td>
                                        <td>{{ $row['rule']['feature']['name'] ?? $row['rule']['display'] ?? '—' }}</td>
                                        <td>{{ !empty($row['last_updated']) ? substr((string) $row['last_updated'], 0, 19) : '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif

                @if(count($fleet['circuits'] ?? []) > 0)
                    <h4 style="font-size:14px;font-weight:650">WAN / ISP Circuits</h4>
                    <div class="table-responsive">
                        <table class="table table-striped table-condensed" style="font-size:12px">
                            <thead><tr><th>Circuit ID</th><th>Provider</th><th>Type</th><th>Status</th><th>CIR</th></tr></thead>
                            <tbody>
                                @foreach($fleet['circuits'] as $c)
                                    <tr>
                                        <td><strong>{{ $c['cid'] ?? '—' }}</strong></td>
                                        <td>{{ $c['provider']['name'] ?? '—' }}</td>
                                        <td>{{ $c['circuit_type']['name'] ?? '—' }}</td>
                                        <td>{{ $c['status']['name'] ?? $c['status']['label'] ?? '—' }}</td>
                                        <td>{{ \LibreNMS\Plugins\Nautobot\Services\NautobotDataService::formatKbps((int) ($c['commit_rate'] ?? 0)) ?: '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            @endif
        </div>
    </div>
</div>
@endsection
