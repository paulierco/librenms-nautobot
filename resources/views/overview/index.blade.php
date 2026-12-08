@extends('layouts.librenmsv1')

@section('content')
@php
    $configured = !empty($fleet['configured']);
    $connected = !empty($fleet['connected']);
    $counts = $fleet['counts'] ?? [];
    $audit = $fleet['audit'] ?? ['shadowDevices' => [], 'monitoringGaps' => [], 'driftDevices' => []];
    $filterOpts = $fleet['filterOptions'] ?? ['locations' => [], 'roles' => [], 'tags' => []];
    $selLoc = (string) ($filterLocation ?? '');
    $selRole = (string) ($filterRole ?? '');
    $selTag = (string) ($filterTag ?? '');
    $eolDays = (int) ($eolWindow ?? 0);
    $gapsFiltered = array_values(array_filter($audit['monitoringGaps'] ?? [], static function (array $mg) use ($selLoc, $selRole): bool {
        if ($selLoc !== '' && strcasecmp((string) ($mg['location'] ?? ''), $selLoc) !== 0) {
            return false;
        }
        if ($selRole !== '' && strcasecmp((string) ($mg['role'] ?? ''), $selRole) !== 0) {
            return false;
        }

        return true;
    }));
    $nonActiveFiltered = array_values(array_filter($fleet['nonActiveDevices'] ?? [], static function (array $d) use ($selLoc, $selRole, $selTag): bool {
        if ($selLoc !== '' && strcasecmp((string) ($d['location'] ?? ''), $selLoc) !== 0) {
            return false;
        }
        if ($selRole !== '' && strcasecmp((string) ($d['role'] ?? ''), $selRole) !== 0) {
            return false;
        }
        if ($selTag !== '') {
            $hasTag = false;
            foreach ($d['tags'] ?? [] as $tg) {
                if (strcasecmp((string) ($tg['name'] ?? ''), $selTag) === 0) {
                    $hasTag = true;
                    break;
                }
            }
            if (! $hasTag) {
                return false;
            }
        }

        return true;
    }));
    $hwFiltered = array_values(array_filter($fleet['hwNotices'] ?? [], static function (array $hw) use ($eolDays): bool {
        if ($eolDays <= 0) {
            return true;
        }
        $d = $hw['days_until_eol'] ?? null;

        return $d !== null && $d <= $eolDays;
    }));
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
                @if(!empty($isAdmin))
                    <a href="{{ route('nautobot.settings') }}" class="btn btn-default btn-xs"><i class="fa fa-cog"></i> Settings</a>
                @endif
            </div>
        </div>
        <div class="panel-body">
            @if(!$configured)
                <div class="alert alert-info" style="margin:0">
                    <strong>Nautobot is not configured yet.</strong> Add <code>NAUTOBOT_URL</code> and <code>NAUTOBOT_TOKEN</code> to <code>/opt/librenms/.env</code> and run <code>php artisan config:clear</code>.
                </div>
            @elseif(!$connected)
                <div class="alert alert-danger" style="margin:0">
                    <strong><i class="fa fa-exclamation-circle"></i> {{ $fleet['error_label'] ?? 'Connection failed' }} ({{ $fleet['baseUrl'] ?? '' }}):</strong> {{ $fleet['error'] ?? 'Unknown error' }}
                </div>
            @else
                @if(!empty($fleet['stale']))
                    <div class="alert alert-warning" style="padding:8px 12px;margin-bottom:12px;font-size:12px">
                        <i class="fa fa-history"></i>
                        <strong>Showing cached Fleet Overview ({{ $fleet['fetchedAt'] ?? 'previous snapshot' }}) — live API unavailable:</strong>
                        {{ $fleet['stale_reason'] ?? '' }}
                    </div>
                @endif
                @if(!empty($fleet['truncatedDatasets']))
                    <div class="alert alert-warning" style="padding:8px 12px;margin-bottom:12px;font-size:12px">
                        <i class="fa fa-exclamation-triangle"></i>
                        <strong>Incomplete dataset (pagination cap reached):</strong>
                        {{ implode(', ', $fleet['truncatedDatasets']) }}. Fleet audit counts may be partial.
                    </div>
                @endif
                <div class="nb-kpi-grid">
                    <div class="nb-kpi"><div class="nb-kpi-num">{{ $counts['devices'] ?? 0 }}</div><div class="nb-kpi-lbl">Nautobot Devices</div></div>
                    <div class="nb-kpi"><div class="nb-kpi-num">{{ $counts['circuits'] ?? 0 }}</div><div class="nb-kpi-lbl">WAN / ISP Circuits</div></div>
                    <div class="nb-kpi"><div class="nb-kpi-num">{{ isset($counts['gc_compliance_pct']) && $counts['gc_compliance_pct'] !== null ? $counts['gc_compliance_pct'].'%' : '—' }}</div><div class="nb-kpi-lbl">Config Compliance</div></div>
                    <div class="nb-kpi"><div class="nb-kpi-num">{{ $counts['monitoring_gaps'] ?? 0 }}</div><div class="nb-kpi-lbl">Monitoring Gaps</div></div>
                    <div class="nb-kpi"><div class="nb-kpi-num">{{ $counts['shadow_devices'] ?? 0 }}</div><div class="nb-kpi-lbl">Missing in Nautobot</div></div>
                    <div class="nb-kpi"><div class="nb-kpi-num">{{ $counts['drift_devices'] ?? 0 }}</div><div class="nb-kpi-lbl">Devices With Drift</div></div>
                    <div class="nb-kpi"><div class="nb-kpi-num">{{ $counts['hw_notices'] !== null ? $counts['hw_notices'] : '—' }}</div><div class="nb-kpi-lbl">EoL Notices</div></div>
                    <div class="nb-kpi"><div class="nb-kpi-num">{{ $counts['maintenances'] !== null ? $counts['maintenances'] : '—' }}</div><div class="nb-kpi-lbl">Circuit Maintenances</div></div>
                </div>

                @if(count($filterOpts['locations']) > 0 || count($filterOpts['roles']) > 0 || count($filterOpts['tags']) > 0)
                    <form method="GET" action="{{ route('nautobot.overview') }}" class="form-inline" style="margin-bottom:14px;display:flex;flex-wrap:wrap;gap:8px;align-items:center">
                        @if($eolDays > 0)<input type="hidden" name="eol_days" value="{{ $eolDays }}">@endif
                        <strong style="font-size:12px"><i class="fa fa-filter"></i> Filter:</strong>
                        @if(count($filterOpts['locations']) > 0)
                            <select name="location" class="form-control input-sm" onchange="this.form.submit()">
                                <option value="">All Locations</option>
                                @foreach($filterOpts['locations'] as $loc)
                                    <option value="{{ $loc }}" {{ $selLoc === $loc ? 'selected' : '' }}>{{ $loc }}</option>
                                @endforeach
                            </select>
                        @endif
                        @if(count($filterOpts['roles']) > 0)
                            <select name="role" class="form-control input-sm" onchange="this.form.submit()">
                                <option value="">All Roles</option>
                                @foreach($filterOpts['roles'] as $rl)
                                    <option value="{{ $rl }}" {{ $selRole === $rl ? 'selected' : '' }}>{{ $rl }}</option>
                                @endforeach
                            </select>
                        @endif
                        @if(count($filterOpts['tags']) > 0)
                            <select name="tag" class="form-control input-sm" onchange="this.form.submit()">
                                <option value="">All Tags</option>
                                @foreach($filterOpts['tags'] as $tg)
                                    <option value="{{ $tg }}" {{ $selTag === $tg ? 'selected' : '' }}>{{ $tg }}</option>
                                @endforeach
                            </select>
                        @endif
                        @if($selLoc !== '' || $selRole !== '' || $selTag !== '')
                            <a href="{{ route('nautobot.overview') }}" class="btn btn-default btn-xs">Clear Filters</a>
                        @endif
                    </form>
                @endif

                {{-- Sync & Drift Audit Report --}}
                @if(count($gapsFiltered) > 0 || count($audit['shadowDevices']) > 0 || count($audit['driftDevices']) > 0)
                    <h4 style="font-size:14px;font-weight:650;margin-top:6px"><i class="fa fa-balance-scale"></i> Sync &amp; Drift Audit (Nautobot vs. LibreNMS)</h4>
                    <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(340px, 1fr));gap:14px;margin-bottom:18px">
                        @if(count($gapsFiltered) > 0)
                            <div style="border:1px solid var(--nb-border);border-radius:8px;padding:12px">
                                <div style="font-weight:650;font-size:12px;margin-bottom:6px;color:#d97706">Monitoring Gaps — Active in Nautobot, Not in LibreNMS ({{ count($gapsFiltered) }})</div>
                                <div class="table-responsive">
                                    <table class="table table-striped table-condensed" style="font-size:12px;margin:0">
                                        <thead><tr><th>Device</th><th>Role</th><th>Location</th><th>IP</th><th class="text-right">Action</th></tr></thead>
                                        <tbody>
                                            @foreach(array_slice($gapsFiltered, 0, 20) as $mg)
                                                <tr>
                                                    <td>@if($mg['ui_url'] !== '')<a href="{{ $mg['ui_url'] }}" target="_blank" rel="noopener"><strong>{{ $mg['name'] }}</strong></a>@else<strong>{{ $mg['name'] }}</strong>@endif</td>
                                                    <td>{{ $mg['role'] ?: '—' }}</td>
                                                    <td>{{ $mg['location'] ?: '—' }}</td>
                                                    <td><code>{{ $mg['primary_ip'] ?: '—' }}</code></td>
                                                    <td class="text-right text-nowrap">
                                                        @if(!empty($isAdmin))
                                                            <button type="button" class="btn btn-success btn-xs" data-nb-add-device="{{ $mg['name'] }}" data-nb-add-ip="{{ $mg['primary_ip'] }}"><i class="fa fa-plus"></i> Add</button>
                                                        @else
                                                            <span class="text-muted">—</span>
                                                        @endif
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                    <div id="nb-add-device-msg" style="margin-top:8px;font-size:12px" hidden></div>
                                </div>
                            </div>
                        @endif

                        @if(count($audit['shadowDevices']) > 0)
                            <div style="border:1px solid var(--nb-border);border-radius:8px;padding:12px">
                                <div style="font-weight:650;font-size:12px;margin-bottom:6px;color:#2563eb">Shadow Devices — In LibreNMS, Missing in Nautobot ({{ count($audit['shadowDevices']) }})</div>
                                <div class="table-responsive">
                                    <table class="table table-striped table-condensed" style="font-size:12px;margin:0">
                                        <thead><tr><th>LibreNMS Host</th><th>OS</th><th>Serial</th></tr></thead>
                                        <tbody>
                                            @foreach(array_slice($audit['shadowDevices'], 0, 20) as $sd)
                                                <tr>
                                                    <td><a href="{{ url('/device/device='.$sd['device_id'].'/') }}"><strong>{{ $sd['hostname'] }}</strong></a></td>
                                                    <td><code>{{ $sd['os'] ?: '—' }}</code></td>
                                                    <td><code>{{ $sd['serial'] ?: '—' }}</code></td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        @endif

                        @if(count($audit['driftDevices']) > 0)
                            <div style="border:1px solid var(--nb-border);border-radius:8px;padding:12px">
                                <div style="font-weight:650;font-size:12px;margin-bottom:6px;color:#dc2626">Intent vs. Live Drift ({{ count($audit['driftDevices']) }})</div>
                                <div class="table-responsive">
                                    <table class="table table-striped table-condensed" style="font-size:12px;margin:0">
                                        <thead><tr><th>Device</th><th>Mismatches</th></tr></thead>
                                        <tbody>
                                            @foreach(array_slice($audit['driftDevices'], 0, 20) as $dd)
                                                <tr>
                                                    <td><a href="{{ url('/device/device='.$dd['device_id'].'/tab=nautobot/') }}"><strong>{{ $dd['hostname'] }}</strong></a></td>
                                                    <td>
                                                        @foreach($dd['drifts'] as $dr)
                                                            <span class="label {{ $dr['severity'] === 'danger' ? 'label-danger' : 'label-warning' }}" style="margin-right:3px">{{ $dr['field'] }}</span>
                                                        @endforeach
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        @endif
                    </div>
                @endif

                {{-- Lifecycle & EoL Countdown Dashboard + CSV Export --}}
                @if(count($fleet['hwNotices'] ?? []) > 0)
                    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:6px">
                        <h4 style="font-size:14px;font-weight:650;margin:0"><i class="fa fa-calendar-times-o"></i> Hardware Lifecycle &amp; EoL Countdown ({{ count($hwFiltered) }})</h4>
                        <div style="display:flex;gap:5px;flex-wrap:wrap">
                            <a href="{{ route('nautobot.overview') }}" class="btn btn-xs {{ $eolDays === 0 ? 'btn-primary' : 'btn-default' }}">All</a>
                            <a href="{{ route('nautobot.overview', ['eol_days' => 90]) }}" class="btn btn-xs {{ $eolDays === 90 ? 'btn-primary' : 'btn-default' }}">≤ 90d</a>
                            <a href="{{ route('nautobot.overview', ['eol_days' => 180]) }}" class="btn btn-xs {{ $eolDays === 180 ? 'btn-primary' : 'btn-default' }}">≤ 180d</a>
                            <a href="{{ route('nautobot.overview', ['eol_days' => 365]) }}" class="btn btn-xs {{ $eolDays === 365 ? 'btn-primary' : 'btn-default' }}">≤ 365d</a>
                            <a href="{{ route('nautobot.export.eol') }}" class="btn btn-success btn-xs"><i class="fa fa-download"></i> Export CSV</a>
                        </div>
                    </div>
                    <div class="table-responsive" style="margin-bottom:16px">
                        <table class="table table-striped table-condensed" style="font-size:12px">
                            <thead><tr><th>Hardware Model</th><th>End of Sale</th><th>End of Support (EoL)</th><th>Countdown</th></tr></thead>
                            <tbody>
                                @foreach(array_slice($hwFiltered, 0, 30) as $hw)
                                    @php
                                        $dLeft = $hw['days_until_eol'] ?? null;
                                        $badgeCls = $dLeft === null ? 'label-default' : ($dLeft <= 0 ? 'label-danger' : ($dLeft <= 180 ? 'label-warning' : 'label-success'));
                                        $badgeTxt = $dLeft === null ? '—' : ($dLeft <= 0 ? 'Expired ('.abs($dLeft).'d ago)' : $dLeft.' days left');
                                    @endphp
                                    <tr>
                                        <td><strong>{{ $hw['device_type']['model'] ?? $hw['device_type']['display'] ?? '—' }}</strong></td>
                                        <td>{{ $hw['end_of_sale'] ?? '—' }}</td>
                                        <td><strong>{{ $hw['end_of_support'] ?? '—' }}</strong></td>
                                        <td><span class="label {{ $badgeCls }}">{{ $badgeTxt }}</span></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif

                {{-- Upcoming Circuit Maintenance Calendar --}}
                @if(count($fleet['maintenances'] ?? []) > 0)
                    <h4 style="font-size:14px;font-weight:650"><i class="fa fa-wrench"></i> Upcoming Circuit Maintenance Calendar ({{ count($fleet['maintenances']) }})</h4>
                    <div class="table-responsive" style="margin-bottom:16px">
                        <table class="table table-striped table-condensed" style="font-size:12px">
                            <thead><tr><th>Maintenance</th><th>Status</th><th>Start</th><th>End</th><th>Description</th></tr></thead>
                            <tbody>
                                @foreach(array_slice($fleet['maintenances'], 0, 25) as $m)
                                    <tr>
                                        <td><strong>{{ $m['name'] ?? '—' }}</strong></td>
                                        <td><span class="label label-warning">{{ $m['status'] ?? 'Scheduled' }}</span></td>
                                        <td class="text-nowrap">{{ $m['start_time'] ?? '—' }}</td>
                                        <td class="text-nowrap">{{ $m['end_time'] ?? '—' }}</td>
                                        <td>{{ $m['description'] ?? '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif

                @if(count($nonActiveFiltered) > 0)
                    <h4 style="font-size:14px;font-weight:650">Devices Not Active in Nautobot (Maintenance / Staged / Decommissioning)</h4>
                    <div class="table-responsive" style="margin-bottom:16px">
                        <table class="table table-striped table-condensed" style="font-size:12px">
                            <thead><tr><th>Device</th><th>Status</th><th>Role</th><th>Location</th><th>Rack</th></tr></thead>
                            <tbody>
                                @foreach($nonActiveFiltered as $d)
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
<script>
(function () {
    'use strict';
    const addUrl = @json(route('nautobot.add.device'));
    const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    const msgBox = document.getElementById('nb-add-device-msg');

    function esc(v) {
        return String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    }

    document.addEventListener('click', async (e) => {
        const btn = e.target.closest ? e.target.closest('[data-nb-add-device]') : null;
        if (!btn) return;
        const name = btn.dataset.nbAddDevice || '';
        const ip = btn.dataset.nbAddIp || '';
        btn.disabled = true;
        btn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Adding…';
        try {
            const resp = await fetch(addUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
                body: JSON.stringify({ name, ip }),
            });
            const data = await resp.json();
            if (!resp.ok || !data.ok) throw new Error(data.message || 'Add failed');
            btn.className = 'btn btn-default btn-xs';
            btn.innerHTML = '<i class="fa fa-check"></i> Added';
            if (msgBox) {
                msgBox.hidden = false;
                msgBox.innerHTML = '<div class="alert alert-success" style="margin:0;padding:6px 10px">' + esc(data.message) + '</div>';
            }
        } catch (err) {
            btn.disabled = false;
            btn.innerHTML = '<i class="fa fa-plus"></i> Add';
            if (msgBox) {
                msgBox.hidden = false;
                msgBox.innerHTML = '<div class="alert alert-danger" style="margin:0;padding:6px 10px">Error adding ' + esc(name) + ': ' + esc(err.message || 'unknown') + '</div>';
            }
        }
    });
})();
</script>
@endsection
