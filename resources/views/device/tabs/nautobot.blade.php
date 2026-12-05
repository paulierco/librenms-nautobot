@extends('layouts.librenmsv1')

@section('content')
<x-device.page :device="$device">
@php
    $configured = !empty($data['configured']);
    $found = !empty($data['found']);
    $error = $data['error'] ?? null;
    $nb = $data['device'] ?? [];
    $consolePorts = $data['consolePorts'] ?? [];
    $circuits = $data['circuits'] ?? ['enabled' => false, 'items' => [], 'maintenances' => []];
    $cables = $data['cables'] ?? ['enabled' => false, 'items' => []];
    $gc = $data['goldenConfig'] ?? ['enabled' => false, 'installed' => false, 'items' => [], 'summary' => ['total' => 0, 'compliant' => 0, 'non_compliant' => 0]];
    $dlm = $data['lifecycle'] ?? ['enabled' => false, 'installed' => false, 'hardware' => [], 'contracts' => [], 'cves' => []];
    $drift = $data['drift'] ?? [];
@endphp
<div class="row" data-nautobot-root>
    <div class="col-md-12">
        <style>
            .nb-wrap { --nb-border:#e5eaf2; --nb-card:#fff; --nb-muted:#68758a; --nb-ink:#1f2d42; --nb-stripe:#f6f8fb; --nb-hover:#edf4fd; margin-top:12px; }
            .dark .nb-wrap { --nb-border:#3e444c; --nb-card:#2e3338; --nb-muted:#8a939e; --nb-ink:#d4d8dd; --nb-stripe:#353a41; --nb-hover:#3b4450; }
            .nb-head { display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; }
            .nb-grid { display:grid; grid-template-columns:repeat(auto-fit, minmax(220px, 1fr)); gap:10px; margin-bottom:14px; }
            .nb-kv { border:1px solid var(--nb-border); border-radius:7px; padding:10px 12px; background:var(--nb-card); }
            .nb-kv-label { font-size:11px; color:var(--nb-muted); text-transform:uppercase; letter-spacing:.03em; margin-bottom:3px; }
            .nb-kv-val { font-size:13px; font-weight:600; color:var(--nb-ink); word-break:break-word; }
            .nb-card { border:1px solid var(--nb-border); border-radius:8px; padding:14px 16px; margin-bottom:14px; background:var(--nb-card); }
            .nb-card h4 { margin:0 0 10px; font-size:14px; font-weight:650; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; }
            .nb-table { width:100%; font-size:12px; border-collapse:separate; border-spacing:0; }
            .nb-table th { padding:7px 10px; border-bottom:1px solid var(--nb-border); color:var(--nb-muted); font-size:11px; text-align:left; }
            .nb-table th.text-right { text-align:right; }
            .nb-table td { padding:7px 10px; border:0; vertical-align:top; }
            .nb-table tbody tr:nth-child(even) td { background:var(--nb-stripe); }
            .nb-table tbody tr:hover td { background:var(--nb-hover); }
            .nb-pill { display:inline-block; padding:2px 8px; border-radius:999px; font-size:11px; font-weight:600; }
            .nb-diff { margin:6px 0 0; padding:8px 10px; border-radius:5px; background:#15191f; color:#dcdcdc; font-size:11px; max-height:240px; overflow:auto; white-space:pre-wrap; }
            .nb-trace-box { margin-top:8px; padding:10px 12px; border:1px solid var(--nb-border); border-radius:6px; background:var(--nb-stripe); font-size:12px; }
            .nb-hop { display:inline-flex; align-items:center; gap:6px; padding:3px 8px; border-radius:4px; background:var(--nb-card); border:1px solid var(--nb-border); margin:3px 2px; }
            .nb-cable-dot { display:inline-block; width:9px; height:9px; border-radius:50%; margin-right:4px; vertical-align:middle; border:1px solid rgba(0,0,0,.2); }
        </style>

        <div class="panel panel-default nb-wrap">
            <div class="panel-heading nb-head">
                <div>
                    <strong><i class="fa fa-sitemap"></i> Nautobot Source of Truth</strong>
                    @if($found && !empty($data['matchedBy']))
                        <small class="text-muted" style="margin-left:6px">Matched by {{ $data['matchedBy'] }} · {{ $data['fetchedAt'] ?? '' }}</small>
                    @endif
                </div>
                <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap">
                    @if($found && !empty($nb['ui_url']))
                        <a href="{{ $nb['ui_url'] }}" target="_blank" rel="noopener" class="btn btn-primary btn-xs"><i class="fa fa-external-link"></i> Open in Nautobot</a>
                    @endif
                    <a href="{{ route('device.nautobot', ['device' => $device->device_id, 'refresh' => 1]) }}" class="btn btn-default btn-xs"><i class="fa fa-refresh"></i> Refresh</a>
                    <a href="{{ route('nautobot.overview') }}" class="btn btn-default btn-xs"><i class="fa fa-dashboard"></i> Fleet Overview</a>
                </div>
            </div>

            <div class="panel-body">
                @if(!$configured)
                    <div class="alert alert-info" style="margin:0">
                        <strong>Nautobot is not configured yet.</strong> Add <code>NAUTOBOT_URL</code> and <code>NAUTOBOT_TOKEN</code> to <code>/opt/librenms/.env</code> and run <code>php artisan config:clear</code>.
                    </div>
                @elseif($error)
                    <div class="alert alert-danger" style="margin:0">
                        <strong>Nautobot API error:</strong> {{ $error }}
                    </div>
                @elseif(!$found)
                    <div class="alert alert-warning" style="margin:0">
                        No matching device found in Nautobot for <code>{{ $device->hostname }}</code>.
                        You can map a custom name or UUID via <code>NAUTOBOT_DEVICE_MAP='{"{{ $device->device_id }}":"nautobot-device-name"}'</code> in <code>/opt/librenms/.env</code>.
                    </div>
                @else
                    {{-- Non-Active Status Warning Banner --}}
                    @if(strcasecmp((string) ($nb['status'] ?? ''), 'Active') !== 0)
                        <div class="alert alert-warning" style="padding:8px 12px;margin-bottom:12px">
                            <i class="fa fa-exclamation-triangle"></i>
                            <strong>Nautobot Status: {{ $nb['status'] }}</strong> — This device is not marked <code>Active</code> in Nautobot.
                        </div>
                    @endif

                    {{-- Intent vs Live Drift Banner --}}
                    @if(count($drift) > 0)
                        <div class="alert alert-warning" style="padding:8px 12px;margin-bottom:12px">
                            <strong><i class="fa fa-exchange"></i> Source-of-Truth Drift Detected ({{ count($drift) }}):</strong>
                            <ul style="margin:4px 0 0 18px;padding:0;font-size:12px">
                                @foreach($drift as $d)
                                    <li><strong>{{ $d['field'] }}:</strong> Nautobot has <code>{{ $d['nautobot'] }}</code> vs LibreNMS <code>{{ $d['librenms'] }}</code></li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    {{-- 1. Physical & Operational Summary --}}
                    <div class="nb-grid">
                        <div class="nb-kv">
                            <div class="nb-kv-label">Status &amp; Role</div>
                            <div class="nb-kv-val">
                                <span class="nb-pill" style="background:#{{ ltrim($nb['status_color'] ?: '6c757d', '#') }};color:#fff">{{ $nb['status'] }}</span>
                                @if($nb['role'] !== '')
                                    <span style="margin-left:6px">{{ $nb['role'] }}</span>
                                @endif
                            </div>
                        </div>
                        <div class="nb-kv">
                            <div class="nb-kv-label">Location &amp; Rack</div>
                            <div class="nb-kv-val">
                                @if($nb['location_url'] !== '')
                                    <a href="{{ $nb['location_url'] }}" target="_blank" rel="noopener">{{ $nb['location'] }}</a>
                                @else
                                    {{ $nb['location'] ?: '—' }}
                                @endif
                                @if($nb['rack'] !== '')
                                    <br><small class="text-muted">
                                        Rack:
                                        @if($nb['rack_url'] !== '')
                                            <a href="{{ $nb['rack_url'] }}" target="_blank" rel="noopener">{{ $nb['rack'] }}</a>
                                        @else
                                            {{ $nb['rack'] }}
                                        @endif
                                        @if($nb['position'] !== '') · {{ $nb['position'] }}@endif
                                        @if($nb['face'] !== '') ({{ $nb['face'] }})@endif
                                    </small>
                                @endif
                            </div>
                        </div>
                        <div class="nb-kv">
                            <div class="nb-kv-label">Hardware &amp; Asset</div>
                            <div class="nb-kv-val">
                                {{ trim($nb['manufacturer'].' '.$nb['model']) ?: '—' }}
                                @if($nb['serial'] !== '' || $nb['asset_tag'] !== '')
                                    <br><small class="text-muted">
                                        @if($nb['serial'] !== '')S/N: <code>{{ $nb['serial'] }}</code>@endif
                                        @if($nb['asset_tag'] !== '') · Asset: <code>{{ $nb['asset_tag'] }}</code>@endif
                                    </small>
                                @endif
                            </div>
                        </div>
                        <div class="nb-kv">
                            <div class="nb-kv-label">Platform &amp; Tenant</div>
                            <div class="nb-kv-val">
                                {{ $nb['platform'] ?: '—' }}
                                @if($nb['software_version'] !== '') <small class="text-muted">({{ $nb['software_version'] }})</small>@endif
                                @if($nb['tenant'] !== '')
                                    <br><small class="text-muted">Tenant: {{ $nb['tenant'] }}</small>
                                @endif
                            </div>
                        </div>
                    </div>

                    @if(count($nb['tags']) > 0 || count($nb['custom_fields']) > 0 || count($consolePorts) > 0 || $nb['comments'] !== '')
                        <div class="nb-card">
                            <h4>Metadata, OOB Console &amp; Custom Fields</h4>
                            @if(count($nb['tags']) > 0)
                                <div style="margin-bottom:8px">
                                    <strong style="font-size:11px;color:var(--nb-muted);margin-right:6px">TAGS:</strong>
                                    @foreach($nb['tags'] as $t)
                                        <span class="nb-pill" style="background:#{{ ltrim($t['color'], '#') }};color:#fff;margin-right:4px">{{ $t['name'] }}</span>
                                    @endforeach
                                </div>
                            @endif
                            @if(count($consolePorts) > 0)
                                <div style="margin-bottom:8px;font-size:12px">
                                    <strong style="font-size:11px;color:var(--nb-muted);margin-right:6px">OOB CONSOLE:</strong>
                                    @foreach($consolePorts as $cp)
                                        <span class="nb-hop"><code>{{ $cp['name'] }}</code> → <strong>{{ $cp['peer'] ?: 'Unconnected' }}</strong>@if($cp['cable'] !== '') <small class="text-muted">({{ $cp['cable'] }})</small>@endif</span>
                                    @endforeach
                                </div>
                            @endif
                            @if(count($nb['custom_fields']) > 0)
                                <div class="table-responsive" style="margin-bottom:6px">
                                    <table class="nb-table">
                                        <thead><tr><th>Custom Field</th><th>Value</th></tr></thead>
                                        <tbody>
                                            @foreach($nb['custom_fields'] as $cfKey => $cfVal)
                                                <tr><td><code>{{ $cfKey }}</code></td><td>{{ $cfVal }}</td></tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            @endif
                            @if($nb['comments'] !== '')
                                <p class="text-muted" style="font-size:12px;margin:6px 0 0;white-space:pre-wrap">{{ $nb['comments'] }}</p>
                            @endif
                        </div>
                    @endif

                    {{-- 2. Golden Config Compliance --}}
                    @if(!empty($gc['enabled']))
                        <div class="nb-card">
                            <h4>
                                <span>
                                    <i class="fa fa-check-square-o"></i> Golden Config Compliance
                                    @if(!$gc['installed'])
                                        <span class="label label-default" style="margin-left:6px">App not installed</span>
                                    @elseif($gc['compliant'] === true)
                                        <span class="label label-success" style="margin-left:6px">Compliant ({{ $gc['summary']['compliant'] }}/{{ $gc['summary']['total'] }})</span>
                                    @elseif($gc['compliant'] === false)
                                        <span class="label label-danger" style="margin-left:6px">Non-Compliant ({{ $gc['summary']['non_compliant'] }} failed / {{ $gc['summary']['total'] }})</span>
                                    @else
                                        <span class="label label-default" style="margin-left:6px">No checks recorded</span>
                                    @endif
                                </span>
                                @if(!empty($gc['ui_url']))
                                    <a href="{{ $gc['ui_url'] }}" target="_blank" rel="noopener" class="btn btn-default btn-xs">View in Nautobot ↗</a>
                                @endif
                            </h4>
                            @if(!$gc['installed'])
                                <p class="text-muted" style="font-size:12px;margin:0">Install <code>nautobot-golden-config</code> in Nautobot to display per-feature configuration compliance and intended-vs-actual diffs here.</p>
                            @elseif(count($gc['items']) === 0)
                                <p class="text-muted" style="font-size:12px;margin:0">No Golden Config compliance checks have been run for this device yet.</p>
                            @else
                                <div class="table-responsive">
                                    <table class="nb-table">
                                        <thead>
                                            <tr><th>Feature / Rule</th><th>Status</th><th>Last Checked</th><th>Diff Details</th></tr>
                                        </thead>
                                        <tbody>
                                            @foreach($gc['items'] as $row)
                                                <tr>
                                                    <td><strong>{{ $row['feature'] }}</strong>@if($row['rule'] !== '' && $row['rule'] !== $row['feature'])<br><small class="text-muted">{{ $row['rule'] }}</small>@endif</td>
                                                    <td>
                                                        @if($row['compliant'])
                                                            <span class="label label-success">Compliant</span>
                                                        @else
                                                            <span class="label label-danger">Non-Compliant</span>
                                                        @endif
                                                    </td>
                                                    <td class="text-nowrap">{{ $row['updated'] ? substr($row['updated'], 0, 19) : '—' }}</td>
                                                    <td>
                                                        @if(!$row['compliant'] && ($row['missing'] !== '' || $row['extra'] !== ''))
                                                            <details>
                                                                <summary style="cursor:pointer;font-size:11px">Show Missing / Extra lines</summary>
                                                                @if($row['missing'] !== '')
                                                                    <div style="font-size:11px;margin-top:4px;color:#c9302c"><strong>Missing (expected by Golden Config):</strong></div>
                                                                    <pre class="nb-diff">{{ $row['missing'] }}</pre>
                                                                @endif
                                                                @if($row['extra'] !== '')
                                                                    <div style="font-size:11px;margin-top:4px;color:#d9822b"><strong>Extra (present on device, not in intended):</strong></div>
                                                                    <pre class="nb-diff">{{ $row['extra'] }}</pre>
                                                                @endif
                                                            </details>
                                                        @elseif($row['compliant'])
                                                            <span class="text-muted">Matches intended config</span>
                                                        @else
                                                            <span class="text-muted">No diff details</span>
                                                        @endif
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            @endif
                        </div>
                    @endif

                    {{-- 3. Device Lifecycle Management (EoS / EoL / Contracts / CVEs) --}}
                    @if(!empty($dlm['enabled']))
                        <div class="nb-card">
                            <h4>
                                <span>
                                    <i class="fa fa-calendar-check-o"></i> Device Lifecycle (EoS / EoL, Contracts &amp; CVEs)
                                    @if(!$dlm['installed'])
                                        <span class="label label-default" style="margin-left:6px">App not installed</span>
                                    @endif
                                </span>
                            </h4>
                            @if(!$dlm['installed'])
                                <p class="text-muted" style="font-size:12px;margin:0">Install <code>nautobot-device-lifecycle-mgmt</code> in Nautobot to display Hardware End-of-Sale/End-of-Support notices, Support Contracts, and Software CVEs here.</p>
                            @else
                                @if(count($dlm['hardware']) > 0)
                                    <h5 style="font-size:12px;font-weight:600;margin:4px 0 6px">Hardware Notices</h5>
                                    <div class="table-responsive" style="margin-bottom:10px">
                                        <table class="nb-table">
                                            <thead><tr><th>End of Sale</th><th>End of SW Releases</th><th>End of Security Patches</th><th>End of Support (EoL)</th><th>Status</th></tr></thead>
                                            <tbody>
                                                @foreach($dlm['hardware'] as $hw)
                                                    <tr>
                                                        <td>{{ $hw['end_of_sale'] ?: '—' }}</td>
                                                        <td>{{ $hw['end_of_sw_releases'] ?: '—' }}</td>
                                                        <td>{{ $hw['end_of_security_patches'] ?: '—' }}</td>
                                                        <td><strong>{{ $hw['end_of_support'] ?: '—' }}</strong></td>
                                                        <td>
                                                            @if($hw['expired'])
                                                                <span class="label label-danger">End of Support</span>
                                                            @else
                                                                <span class="label label-success">Supported</span>
                                                            @endif
                                                        </td>
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                @endif

                                @if(count($dlm['contracts']) > 0)
                                    <h5 style="font-size:12px;font-weight:600;margin:4px 0 6px">Support Contracts</h5>
                                    <div class="table-responsive" style="margin-bottom:10px">
                                        <table class="nb-table">
                                            <thead><tr><th>Contract</th><th>Provider</th><th>Number</th><th>Valid Period</th><th>Status</th></tr></thead>
                                            <tbody>
                                                @foreach($dlm['contracts'] as $c)
                                                    <tr>
                                                        <td>@if($c['url'] !== '')<a href="{{ $c['url'] }}" target="_blank" rel="noopener"><strong>{{ $c['name'] }}</strong></a>@else<strong>{{ $c['name'] }}</strong>@endif</td>
                                                        <td>{{ $c['provider'] ?: '—' }}</td>
                                                        <td><code>{{ $c['number'] ?: '—' }}</code></td>
                                                        <td>{{ ($c['start'] ?: '?').' → '.($c['end'] ?: '?') }}</td>
                                                        <td><span class="label {{ $c['expired'] ? 'label-danger' : 'label-success' }}">{{ $c['expired'] ? 'Expired' : 'Active' }}</span></td>
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                @endif

                                @if(count($dlm['cves']) > 0)
                                    <h5 style="font-size:12px;font-weight:600;margin:4px 0 6px">Software CVE Advisories ({{ count($dlm['cves']) }})</h5>
                                    <div class="table-responsive">
                                        <table class="nb-table">
                                            <thead><tr><th>CVE</th><th>Severity</th><th>CVSS</th><th>Published</th></tr></thead>
                                            <tbody>
                                                @foreach($dlm['cves'] as $cve)
                                                    @php
                                                        $sev = strtolower($cve['severity']);
                                                        $sevClass = str_contains($sev, 'crit') || str_contains($sev, 'high') ? 'label-danger' : (str_contains($sev, 'med') ? 'label-warning' : 'label-default');
                                                    @endphp
                                                    <tr>
                                                        <td>@if($cve['link'] !== '')<a href="{{ $cve['link'] }}" target="_blank" rel="noopener"><strong>{{ $cve['name'] }}</strong></a>@else<strong>{{ $cve['name'] }}</strong>@endif</td>
                                                        <td><span class="label {{ $sevClass }}">{{ $cve['severity'] }}</span></td>
                                                        <td>{{ $cve['cvss'] ?: '—' }}</td>
                                                        <td>{{ $cve['published_date'] ?: '—' }}</td>
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                @endif

                                @if(count($dlm['hardware']) === 0 && count($dlm['contracts']) === 0 && count($dlm['cves']) === 0)
                                    <p class="text-muted" style="font-size:12px;margin:0">No Hardware EoS/EoL notices, Contracts, or CVEs are linked to this device or its device type/software version.</p>
                                @endif
                            @endif
                        </div>
                    @endif

                    {{-- 4. WAN / ISP Circuits & Maintenances --}}
                    @if(!empty($circuits['enabled']))
                        <div class="nb-card">
                            <h4><span><i class="fa fa-globe"></i> WAN / ISP Circuits ({{ count($circuits['items']) }})</span></h4>
                            @if(count($circuits['maintenances']) > 0)
                                <div class="alert alert-warning" style="padding:8px 12px;margin-bottom:10px;font-size:12px">
                                    <strong><i class="fa fa-wrench"></i> Circuit Maintenance Notices:</strong>
                                    @foreach($circuits['maintenances'] as $m)
                                        <div style="margin-top:4px"><strong>{{ $m['name'] }}</strong> ({{ $m['status'] }}) · {{ $m['start_time'] }} → {{ $m['end_time'] }}@if($m['description'] !== '') — {{ $m['description'] }}@endif</div>
                                    @endforeach
                                </div>
                            @endif
                            @if(count($circuits['items']) === 0)
                                <p class="text-muted" style="font-size:12px;margin:0">No WAN / ISP circuits are terminated on this device in Nautobot.</p>
                            @else
                                <div class="table-responsive">
                                    <table class="nb-table">
                                        <thead><tr><th>Circuit ID</th><th>Provider (ISP)</th><th>Local Interface</th><th>Type</th><th>CIR / Speed</th><th>NOC / Account</th></tr></thead>
                                        <tbody>
                                            @foreach($circuits['items'] as $c)
                                                <tr>
                                                    <td>
                                                        @if($c['url'] !== '')
                                                            <a href="{{ $c['url'] }}" target="_blank" rel="noopener"><strong>{{ $c['cid'] }}</strong></a>
                                                        @else
                                                            <strong>{{ $c['cid'] }}</strong>
                                                        @endif
                                                        @if($c['status'] !== '')<br><small class="text-muted">{{ $c['status'] }}</small>@endif
                                                    </td>
                                                    <td>
                                                        <strong>{{ $c['provider'] }}</strong>
                                                        @if($c['provider_portal'] !== '')<br><a href="{{ $c['provider_portal'] }}" target="_blank" rel="noopener" style="font-size:11px">ISP Portal ↗</a>@endif
                                                    </td>
                                                    <td><code>{{ $c['interface'] }}</code>@if($c['term_side'] !== '') <small class="text-muted">(Side {{ $c['term_side'] }})</small>@endif</td>
                                                    <td>{{ $c['type'] ?: '—' }}</td>
                                                    <td>{{ $c['commit_rate'] ?: ($c['port_speed'] ?: '—') }}</td>
                                                    <td>
                                                        @if($c['provider_account'] !== '')<div>Acct: <code>{{ $c['provider_account'] }}</code></div>@endif
                                                        @if($c['provider_noc'] !== '')<small class="text-muted">{{ $c['provider_noc'] }}</small>@endif
                                                        @if($c['provider_account'] === '' && $c['provider_noc'] === '')—@endif
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            @endif
                        </div>
                    @endif

                    {{-- 5. Cable & Patch Panel Traces --}}
                    @if(!empty($cables['enabled']))
                        <div class="nb-card">
                            <h4><span><i class="fa fa-plug"></i> Cables &amp; Patch Panel Traces ({{ count($cables['items']) }})</span></h4>
                            @if(count($cables['items']) === 0)
                                <p class="text-muted" style="font-size:12px;margin:0">No cabled interfaces recorded for this device in Nautobot.</p>
                            @else
                                <div class="table-responsive">
                                    <table class="nb-table">
                                        <thead><tr><th>Interface</th><th>Cable</th><th>Type / Length</th><th>Connected Endpoint</th><th class="text-right">Path Trace</th></tr></thead>
                                        <tbody>
                                            @foreach($cables['items'] as $cb)
                                                <tr>
                                                    <td><code>{{ $cb['name'] }}</code>@if($cb['description'] !== '')<br><small class="text-muted">{{ $cb['description'] }}</small>@endif</td>
                                                    <td>
                                                        @if($cb['cable_color'] !== '')<span class="nb-cable-dot" style="background:#{{ ltrim($cb['cable_color'], '#') }}"></span>@endif
                                                        @if($cb['cable_url'] !== '')
                                                            <a href="{{ $cb['cable_url'] }}" target="_blank" rel="noopener">{{ $cb['cable_label'] ?: 'Cable' }}</a>
                                                        @else
                                                            {{ $cb['cable_label'] ?: '—' }}
                                                        @endif
                                                    </td>
                                                    <td>{{ trim($cb['cable_type'].($cb['cable_length'] !== '' ? ' · '.$cb['cable_length'] : '')) ?: '—' }}</td>
                                                    <td><strong>{{ $cb['remote'] ?: '—' }}</strong></td>
                                                    <td class="text-right text-nowrap">
                                                        @if($cb['id'] !== '')
                                                            <button type="button" class="btn btn-default btn-xs" data-nb-trace="{{ $cb['id'] }}" data-nb-ifname="{{ $cb['name'] }}"><i class="fa fa-random"></i> Trace</button>
                                                        @endif
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                                <div id="nb-trace-result" class="nb-trace-box" hidden></div>
                            @endif
                        </div>
                    @endif
                @endif
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    'use strict';
    const root = document.querySelector('[data-nautobot-root]');
    if (!root) return;
    const traceBase = @json(url('/device/'.$device->device_id.'/nautobot/trace'));
    const traceBox = document.getElementById('nb-trace-result');

    function esc(v) {
        return String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    }

    root.addEventListener('click', async (e) => {
        const btn = e.target.closest ? e.target.closest('[data-nb-trace]') : null;
        if (!btn || !traceBox) return;
        const ifId = btn.dataset.nbTrace;
        const ifName = btn.dataset.nbIfname || ifId;
        traceBox.hidden = false;
        traceBox.innerHTML = '<strong>Tracing ' + esc(ifName) + '…</strong>';
        try {
            const resp = await fetch(traceBase + '/' + encodeURIComponent(ifId), { headers: { 'Accept': 'application/json' } });
            const data = await resp.json();
            if (!resp.ok || !data.ok) throw new Error(data.error || 'Trace failed');
            const hops = Array.isArray(data.hops) ? data.hops : [];
            if (!hops.length) {
                traceBox.innerHTML = '<strong>Trace (' + esc(ifName) + '):</strong> No cable path segments returned.';
                return;
            }
            const html = hops.map((h) =>
                `<span class="nb-hop"><strong>${esc(h.near)}</strong> <span class="text-muted">── ${esc(h.cable)} ──▶</span> <strong>${esc(h.far)}</strong></span>`
            ).join(' ');
            traceBox.innerHTML = '<div style="margin-bottom:4px"><strong>Cable / Patch Panel Trace for <code>' + esc(ifName) + '</code>:</strong></div>' + html;
        } catch (err) {
            traceBox.innerHTML = '<span class="text-danger">Trace error: ' + esc(err.message || 'unable to trace') + '</span>';
        }
    });
})();
</script>
</x-device.page>
@endsection
