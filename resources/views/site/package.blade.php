<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Site Documentation Package — {{ $siteName }}</title>
    <style>
        body { font-family: system-ui, -apple-system, Segoe UI, Roboto, sans-serif; color: #111827; margin: 24px auto; max-width: 1120px; padding: 0 18px; line-height: 1.45; }
        h1 { font-size: 22px; margin: 0 0 4px; }
        h2 { font-size: 15px; margin: 22px 0 8px; border-bottom: 1px solid #d1d5db; padding-bottom: 4px; }
        .meta { font-size: 12px; color: #4b5563; margin-bottom: 16px; }
        .toolbar { display: flex; gap: 8px; margin-bottom: 16px; }
        .btn { padding: 6px 12px; border: 1px solid #d1d5db; border-radius: 6px; background: #f9fafb; cursor: pointer; font-size: 12px; text-decoration: none; color: #111; }
        .btn-primary { background: #2563eb; color: #fff; border-color: #2563eb; }
        .grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 10px; margin-bottom: 16px; }
        .kpi { border: 1px solid #e5e7eb; border-radius: 8px; padding: 10px 12px; background: #f9fafb; }
        .kpi-lbl { font-size: 11px; color: #6b7280; text-transform: uppercase; }
        .kpi-val { font-size: 18px; font-weight: 700; margin-top: 2px; }
        table { width: 100%; border-collapse: collapse; font-size: 12px; margin-bottom: 12px; }
        th, td { border: 1px solid #e5e7eb; padding: 6px 8px; text-align: left; vertical-align: top; }
        th { background: #f3f4f6; font-weight: 600; }
        code { background: #f3f4f6; padding: 1px 4px; border-radius: 3px; font-size: 11px; }
        .pill { display: inline-block; padding: 2px 7px; border-radius: 999px; font-size: 11px; font-weight: 600; }
        .ok { background: #dcfce7; color: #166534; }
        .warn { background: #fef3c7; color: #92400e; }
        .bad { background: #fee2e2; color: #991b1b; }
        @media print { .toolbar { display: none; } body { margin: 0; max-width: none; } }
    </style>
</head>
<body>
    <div class="toolbar">
        <button class="btn btn-primary" onclick="window.print()">Print / Save as Offline PDF</button>
        <a class="btn" href="{{ route('nautobot.overview') }}">← Back to Fleet Overview</a>
    </div>

    <h1>Site Documentation Package — {{ $siteName }}</h1>
    <div class="meta">
        Generated: {{ $generatedAt }}
        @if(is_array($siteScore))
            · Region / Country: {{ trim(($siteScore['region'] ?? '').' / '.($siteScore['country'] ?? ''), ' /') ?: '—' }}
            · Site Responsible: {{ $siteScore['responsible'] ?: 'Unassigned' }}
        @endif
    </div>

    <div class="grid">
        <div class="kpi"><div class="kpi-lbl">Devices</div><div class="kpi-val">{{ count($devices) }}</div></div>
        <div class="kpi"><div class="kpi-lbl">Racks</div><div class="kpi-val">{{ count($racks) }}</div></div>
        <div class="kpi"><div class="kpi-lbl">WAN Circuits</div><div class="kpi-val">{{ count($circuits) }}</div></div>
        <div class="kpi"><div class="kpi-lbl">Documentation Score</div><div class="kpi-val">{{ (is_array($siteScore) && isset($siteScore['score']) && $siteScore['score'] !== null) ? ((int) $siteScore['score']).'%' : '—' }}</div></div>
        <div class="kpi"><div class="kpi-lbl">Site Readiness</div><div class="kpi-val">{{ is_array($siteReadiness) ? ($siteReadiness['status'] ?? '—').' ('.$siteReadiness['passed'].'/'.$siteReadiness['total'].')' : '—' }}</div></div>
    </div>

    @if(is_array($siteReadiness) && !empty($siteReadiness['checks']))
        <h2>1. Site Readiness Assessment</h2>
        <p style="font-size:12px;color:#4b5563;margin:0 0 8px">{{ (int) ($siteReadiness['passed'] ?? 0) }} of {{ (int) ($siteReadiness['measured'] ?? $siteReadiness['total'] ?? 0) }} checks passed, {{ (int) ($siteReadiness['not_measured'] ?? 0) }} not measured — <strong>{{ $siteReadiness['status'] ?? 'Not enough data' }}</strong></p>
        <table>
            <thead><tr><th>Criterion</th><th>Status</th><th>Details</th></tr></thead>
            <tbody>
                @foreach($siteReadiness['checks'] as $chk)
                    @php
                        $cState = (string) ($chk['state'] ?? (!empty($chk['ok']) ? 'passed' : 'failed'));
                        $cCls = $cState === 'passed' ? 'ok' : ($cState === 'not_measured' ? 'warn' : 'bad');
                        $cLbl = $cState === 'passed' ? 'Passed' : ($cState === 'not_measured' ? 'Not measured' : 'Failed');
                    @endphp
                    <tr>
                        <td>{{ $chk['label'] }}</td>
                        <td><span class="pill {{ $cCls }}">{{ $cLbl }}</span></td>
                        <td>{{ $chk['reason'] ?? '—' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <h2>2. Device Inventory ({{ count($devices) }})</h2>
    <table>
        <thead><tr><th>Hostname</th><th>Role</th><th>Model</th><th>Serial</th><th>Management IP</th><th>Rack / U</th><th>Status</th></tr></thead>
        <tbody>
            @forelse($devices as $d)
                <tr>
                    <td><strong>{{ $d['name'] ?? '—' }}</strong></td>
                    <td>{{ $d['role'] ?? '—' }}</td>
                    <td>{{ $d['model'] ?? '—' }}</td>
                    <td><code>{{ ($d['serial'] ?? '') ?: 'Missing' }}</code></td>
                    <td><code>{{ ($d['primary_ip'] ?? '') ?: 'Missing' }}</code></td>
                    <td>{{ trim(($d['rack'] ?? '').(!empty($d['position']) ? ' / U'.$d['position'] : '')) ?: 'Unracked' }}</td>
                    <td>{{ $d['status'] ?? '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="7">No Nautobot devices found for this site.</td></tr>
            @endforelse
        </tbody>
    </table>

    <h2>3. Rack Elevations &amp; Placement Summary</h2>
    @foreach($racks as $rkName => $rkDevs)
        <div style="margin-bottom:10px">
            <strong>{{ $rkName }}</strong> ({{ count($rkDevs) }} device(s)):
            @foreach($rkDevs as $rd)
                <code>{{ $rd['name'] ?? '?' }}@if(!empty($rd['position'])) (U{{ $rd['position'] }})@endif</code>
            @endforeach
        </div>
    @endforeach

    <h2>4. WAN Circuits &amp; Uplink Relationships ({{ count($circuits) }})</h2>
    <table>
        <thead><tr><th>Circuit ID</th><th>Provider</th><th>Device / Port</th><th>CIR</th><th>Utilization</th><th>Health</th></tr></thead>
        <tbody>
            @forelse($circuits as $c)
                <tr>
                    <td><strong>{{ $c['cid'] ?? '—' }}</strong></td>
                    <td>{{ $c['provider'] ?? '—' }}</td>
                    <td>{{ $c['device'] ?? '—' }} {{ !empty($c['interface']) ? ': '.$c['interface'] : '' }}</td>
                    <td>{{ $c['cir_label'] ?? '—' }}</td>
                    <td>{{ isset($c['utilization_pct']) ? $c['utilization_pct'].'%' : '—' }}</td>
                    <td>{{ $c['health'] ?? '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="6">No WAN circuits documented for this site.</td></tr>
            @endforelse
        </tbody>
    </table>

    <h2>5. Known Documentation Discrepancies &amp; Monitoring Gaps</h2>
    @if(count($drift) === 0 && count($gaps) === 0)
        <p style="font-size:12px;color:#166534">No active drift or monitoring gaps detected for this site.</p>
    @else
        <table>
            <thead><tr><th>Device</th><th>Type</th><th>Details</th></tr></thead>
            <tbody>
                @foreach($gaps as $g)
                    <tr><td><strong>{{ $g['name'] ?? '—' }}</strong></td><td><span class="pill warn">Monitoring Gap</span></td><td>Active in Nautobot, not monitored in LibreNMS ({{ $g['ip'] ?? 'no IP' }})</td></tr>
                @endforeach
                @foreach($drift as $dr)
                    <tr>
                        <td><strong>{{ $dr['name'] ?? '—' }}</strong></td>
                        <td><span class="pill bad">Drift</span></td>
                        <td>{{ is_array($dr['fields'] ?? null) ? implode(', ', $dr['fields']) : ($dr['fields'] ?? '') }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if(count($maintenances) > 0 || (isset($circuitImpactsAvailable) && !$circuitImpactsAvailable))
        <h2>6. Upcoming / Active Maintenance Windows @if(!empty($maintenancesAllSites))(All sites)@endif</h2>
        @if(isset($circuitImpactsAvailable) && !$circuitImpactsAvailable)
            <p style="font-size:12px;color:#92400e">Could not load which circuits are affected.</p>
        @endif
        @if(count($maintenances) > 25)
            <p style="font-size:12px;color:#4b5563">Showing 25 of {{ count($maintenances) }}</p>
        @endif
        @if(count($maintenances) > 0)
            <ul>
                @foreach(array_slice($maintenances, 0, 25) as $m)
                    <li style="font-size:12px"><strong>{{ $m['name'] ?? 'Maintenance' }}</strong> ({{ $m['status'] ?? '' }}) — {{ $m['start_time'] ?? $m['start'] ?? '' }} to {{ $m['end_time'] ?? $m['end'] ?? '' }}</li>
                @endforeach
            </ul>
        @endif
    @endif
</body>
</html>
