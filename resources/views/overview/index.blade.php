@extends('layouts.librenmsv1')

@section('content')
@php
    $configured = !empty($fleet['configured']);
    $connected = !empty($fleet['connected']);
    $counts = $fleet['counts'] ?? [];
    $audit = $fleet['audit'] ?? ['shadowDevices' => [], 'monitoringGaps' => [], 'driftDevices' => [], 'ambiguousDevices' => [], 'quality' => [], 'siteScores' => [], 'facets' => []];
    $quality = $audit['quality'] ?? [];
    $siteScores = $audit['siteScores'] ?? [];
    $facets = $audit['facets'] ?? [];
    $ambiguousDevices = $audit['ambiguousDevices'] ?? [];
    $circuitHealth = $fleet['circuitHealth'] ?? [];
    $resilienceAudit = $fleet['resilienceAudit'] ?? ['findings' => []];
    $gcCategories = $fleet['gcCategories'] ?? [];
    $gcTrend = $fleet['gcTrend'] ?? [];
    $firmwareCampaign = $fleet['firmwareCampaign'] ?? [];
    $cveExposure = $fleet['cveExposure'] ?? [];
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
        .nb-rec-grid { display:grid; grid-template-columns:repeat(auto-fit, minmax(210px, 1fr)); gap:10px; margin-bottom:14px; }
        .nb-rec-card { border:1px solid var(--nb-border); border-radius:8px; padding:12px 14px; background:var(--nb-card); }
        .nb-rec-num { font-size:26px; font-weight:800; line-height:1.15; }
        .nb-q-bar-wrap { height:8px; border-radius:999px; background:rgba(148,163,184,.22); overflow:hidden; margin-top:4px; }
        .nb-q-bar { height:100%; border-radius:999px; transition:width .25s ease; }
        .nb-filter-grid { display:grid; grid-template-columns:repeat(auto-fill, minmax(165px, 1fr)); gap:8px; margin-bottom:14px; padding:10px 12px; border:1px solid var(--nb-border); border-radius:8px; background:var(--nb-card); }
        .nb-filter-grid label { font-size:11.5px; font-weight:700; color:var(--nb-muted); text-transform:uppercase; margin-bottom:2px; display:block; }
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
                    <a href="{{ route('nautobot.health') }}" class="btn btn-default btn-xs"><i class="fa fa-heartbeat"></i> API Health</a>
                    <a href="{{ route('nautobot.settings') }}" class="btn btn-default btn-xs"><i class="fa fa-cog"></i> Settings</a>
                @endif
            </div>
        </div>
        <div class="panel-body">
            @include('nautobot::overview._subnav', ['active' => 'overview'])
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
                {{-- Needs Action executive summary --}}
                @php
                    $naShadow = (int) ($counts['shadow_devices'] ?? count($audit['shadowDevices'] ?? []));
                    $naGaps = (int) ($counts['monitoring_gaps'] ?? count($audit['monitoringGaps'] ?? []));
                    $naDrift = (int) ($counts['drift_devices'] ?? count($audit['driftDevices'] ?? []));
                    $naFw = count(array_filter($firmwareCampaign, static fn (array $r): bool => empty($r['approved'])));
                    $naP0Cve = count(array_filter($cveExposure, static fn (array $r): bool => str_starts_with((string) ($r['priority'] ?? ''), 'P0')));
                @endphp
                <div class="nb-action-strip" id="nb-needs-action">
                    <a href="#nb-rec-queue" class="nb-action-card {{ ($naShadow + $naGaps + $naDrift) > 0 ? 'is-warn' : 'is-ok' }}">
                        <span class="nb-action-title">Reconciliation Queue</span>
                        <span class="nb-action-val">{{ $naShadow + $naGaps + $naDrift }}</span>
                        <span class="nb-action-sub">{{ $naShadow }} undocumented · {{ $naGaps }} gaps · {{ $naDrift }} drift</span>
                    </a>
                    <a href="{{ route('nautobot.firmware') }}" class="nb-action-card {{ $naFw > 0 ? 'is-warn' : 'is-ok' }}">
                        <span class="nb-action-title">Firmware Campaigns</span>
                        <span class="nb-action-val">{{ $naFw }}</span>
                        <span class="nb-action-sub">Devices on unapproved firmware →</span>
                    </a>
                    <a href="{{ route('nautobot.security') }}" class="nb-action-card {{ $naP0Cve > 0 ? 'is-danger' : 'is-ok' }}">
                        <span class="nb-action-title">P0 CVE Exposure</span>
                        <span class="nb-action-val">{{ $naP0Cve }}</span>
                        <span class="nb-action-sub">{{ count($cveExposure) }} total risk-ranked findings →</span>
                    </a>
                    <a href="{{ route('nautobot.spares') }}" class="nb-action-card">
                        <span class="nb-action-title">Spare Planning</span>
                        <span class="nb-action-val">{{ \LibreNMS\Plugins\Nautobot\Services\NautobotDataService::countSpareModels($fleet['audit']['sparePlan'] ?? []) }}</span>
                        <span class="nb-action-sub">Hardware models &amp; EoL exposure →</span>
                    </a>
                </div>
                {{-- Infrastructure Reconciliation & Documentation Quality Dashboard --}}
                <div style="border:1px solid var(--nb-border);border-radius:10px;padding:14px 16px;margin-bottom:16px;background:var(--nb-card)">
                    <h4 style="font-size:14px;font-weight:700;margin:0 0 10px"><i class="fa fa-check-circle"></i> Infrastructure Reconciliation &amp; Documentation Quality</h4>
                    <div class="nb-rec-grid">
                        <div class="nb-rec-card">
                            <div class="nb-kpi-lbl">Correctly Matched</div>
                            <div class="nb-rec-num" style="color:#16a34a">{{ $counts['matched_devices'] ?? ($audit['matchedCount'] ?? 0) }}</div>
                        </div>
                        <div class="nb-rec-card">
                            <div class="nb-kpi-lbl">Missing in Nautobot</div>
                            <div class="nb-rec-num" style="color:#ea580c">{{ $counts['shadow_devices'] ?? 0 }}</div>
                        </div>
                        <div class="nb-rec-card">
                            <div class="nb-kpi-lbl">Monitoring Gaps</div>
                            <div class="nb-rec-num" style="color:#dc2626">{{ $counts['monitoring_gaps'] ?? 0 }}</div>
                        </div>
                        <div class="nb-rec-card">
                            <div class="nb-kpi-lbl">Ambiguous Matches</div>
                            <div class="nb-rec-num" style="color:#d97706">{{ $counts['ambiguous_devices'] ?? count($ambiguousDevices) }}</div>
                        </div>
                    </div>
                    @php
                        $qBars = [
                            ['label' => 'Device inventory', 'pct' => (int) ($quality['device_inventory'] ?? 0)],
                            ['label' => 'Serial numbers', 'pct' => (int) ($quality['serial_numbers'] ?? 0)],
                            ['label' => 'Management IPs', 'pct' => (int) ($quality['management_ips'] ?? 0)],
                            ['label' => 'Rack placement', 'pct' => (int) ($quality['rack_placement'] ?? 0)],
                            ['label' => 'Platform & software', 'pct' => (int) ($quality['platform_software'] ?? 0)],
                            ['label' => 'Lifecycle information', 'pct' => (int) ($quality['lifecycle_info'] ?? 0)],
                        ];
                    @endphp
                    <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(260px, 1fr));gap:10px 18px">
                        @foreach($qBars as $qb)
                            @php
                                $qCol = $qb['pct'] >= 85 ? '#22c55e' : ($qb['pct'] >= 60 ? '#f59e0b' : '#ef4444');
                            @endphp
                            <div>
                                <div style="display:flex;justify-content:space-between;font-size:12px;font-weight:600">
                                    <span>{{ $qb['label'] }}</span>
                                    <span style="color:{{ $qCol }}">{{ $qb['pct'] }}%</span>
                                </div>
                                <div class="nb-q-bar-wrap"><div class="nb-q-bar" style="width:{{ $qb['pct'] }}%;background:{{ $qCol }}"></div></div>
                            </div>
                        @endforeach
                    </div>
                </div>

                <div class="nb-kpi-grid">
                    <div class="nb-kpi"><div class="nb-kpi-num">{{ $counts['devices'] ?? 0 }}</div><div class="nb-kpi-lbl">Nautobot Devices</div></div>
                    <div class="nb-kpi"><div class="nb-kpi-num">{{ $counts['circuits'] ?? 0 }}</div><div class="nb-kpi-lbl">WAN / ISP Circuits</div></div>
                    <div class="nb-kpi"><div class="nb-kpi-num">{{ isset($counts['gc_compliance_pct']) && $counts['gc_compliance_pct'] !== null ? $counts['gc_compliance_pct'].'%' : '—' }}</div><div class="nb-kpi-lbl">Config Compliance</div></div>
                    <div class="nb-kpi"><div class="nb-kpi-num">{{ $counts['drift_devices'] ?? 0 }}</div><div class="nb-kpi-lbl">Devices With Drift</div></div>
                    <div class="nb-kpi"><div class="nb-kpi-num">{{ $counts['hw_notices'] !== null ? $counts['hw_notices'] : '—' }}</div><div class="nb-kpi-lbl">EoL Notices</div></div>
                    <div class="nb-kpi"><div class="nb-kpi-num">{{ $counts['maintenances'] !== null ? $counts['maintenances'] : '—' }}</div><div class="nb-kpi-lbl">Circuit Maintenances</div></div>
                </div>

                {{-- 10-Dimension Live Audit Filter Bar --}}
                <div class="nb-filter-grid" id="nb-fleet-filters">
                    <div>
                        <label>Region</label>
                        <select class="form-control input-sm" data-nb-flt="region">
                            <option value="">All Regions</option>
                            @foreach($facets['regions'] ?? [] as $v)<option value="{{ $v }}">{{ $v }}</option>@endforeach
                        </select>
                    </div>
                    <div>
                        <label>Country</label>
                        <select class="form-control input-sm" data-nb-flt="country">
                            <option value="">All Countries</option>
                            @foreach($facets['countries'] ?? [] as $v)<option value="{{ $v }}">{{ $v }}</option>@endforeach
                        </select>
                    </div>
                    <div>
                        <label>Location / Site</label>
                        <select class="form-control input-sm" data-nb-flt="location">
                            <option value="">All Locations</option>
                            @foreach($facets['locations'] ?? $filterOpts['locations'] as $v)<option value="{{ $v }}" {{ $selLoc === $v ? 'selected' : '' }}>{{ $v }}</option>@endforeach
                        </select>
                    </div>
                    <div>
                        <label>Device Role</label>
                        <select class="form-control input-sm" data-nb-flt="role">
                            <option value="">All Roles</option>
                            @foreach($facets['roles'] ?? $filterOpts['roles'] as $v)<option value="{{ $v }}" {{ $selRole === $v ? 'selected' : '' }}>{{ $v }}</option>@endforeach
                        </select>
                    </div>
                    <div>
                        <label>Vendor</label>
                        <select class="form-control input-sm" data-nb-flt="vendor">
                            <option value="">All Vendors</option>
                            @foreach($facets['vendors'] ?? [] as $v)<option value="{{ $v }}">{{ $v }}</option>@endforeach
                        </select>
                    </div>
                    <div>
                        <label>Device Model</label>
                        <select class="form-control input-sm" data-nb-flt="model">
                            <option value="">All Models</option>
                            @foreach($facets['models'] ?? [] as $v)<option value="{{ $v }}">{{ $v }}</option>@endforeach
                        </select>
                    </div>
                    <div>
                        <label>Site Responsible</label>
                        <select class="form-control input-sm" data-nb-flt="responsible">
                            <option value="">All Engineers</option>
                            @foreach($facets['responsibles'] ?? [] as $v)<option value="{{ $v }}">{{ $v }}</option>@endforeach
                        </select>
                    </div>
                    <div>
                        <label>IT vs. OT</label>
                        <select class="form-control input-sm" data-nb-flt="domain">
                            <option value="">All (IT &amp; OT)</option>
                            <option value="IT">IT</option>
                            <option value="OT">OT</option>
                        </select>
                    </div>
                    <div>
                        <label>Prod vs. Lab</label>
                        <select class="form-control input-sm" data-nb-flt="environment">
                            <option value="">All Environments</option>
                            <option value="Production">Production</option>
                            <option value="Laboratory">Laboratory</option>
                            <option value="Staging">Staging</option>
                        </select>
                    </div>
                    <div>
                        <label>Last Successful Poll</label>
                        <select class="form-control input-sm" data-nb-flt="poll">
                            <option value="">Any Poll Time</option>
                            <option value="1h">Last 1 hour</option>
                            <option value="24h">Last 24 hours</option>
                            <option value="stale">Stale (&gt; 24h)</option>
                            <option value="never">Never polled</option>
                        </select>
                    </div>
                    <div>
                        <label>Documentation Issue</label>
                        <select class="form-control input-sm" data-nb-flt="issue">
                            <option value="">All Issue Types</option>
                            <option value="monitoring_gap">Monitoring Gap</option>
                            <option value="missing_in_nautobot">Missing in Nautobot</option>
                            <option value="ambiguous_match">Ambiguous Match</option>
                            <option value="serial_missing_in_nautobot">Serial Missing in Nautobot</option>
                            <option value="hardware_replacement_suspected">Serial Mismatch / RMA</option>
                            <option value="serial_unavailable_snmp">Serial Unavailable via SNMP</option>
                            <option value="duplicate_serial">Duplicate Serial</option>
                            <option value="ip_missing">Missing Management IP</option>
                            <option value="rack_missing">Missing Rack Placement</option>
                            <option value="software_version_mismatch">Software Version Drift</option>
                            <option value="status_reconciliation">Lifecycle Status Drift</option>
                        </select>
                    </div>
                    <div style="display:flex;align-items:flex-end;gap:4px">
                        <button type="button" class="btn btn-default btn-sm" id="nb-fleet-reset" style="flex:1"><i class="fa fa-times"></i> Reset</button>
                        <button type="button" class="btn btn-primary btn-sm" id="nb-fleet-save-preset" title="Save current filter preset"><i class="fa fa-bookmark"></i></button>
                    </div>
                    <div>
                        <label>Saved Presets</label>
                        <div style="display:flex;gap:4px">
                            <select class="form-control input-sm" id="nb-fleet-presets" style="flex:1">
                                <option value="">— Saved Filters —</option>
                            </select>
                            <button type="button" class="btn btn-default btn-sm" id="nb-fleet-del-preset" title="Delete selected preset"><i class="fa fa-trash"></i></button>
                        </div>
                    </div>
                </div>

                {{-- Per-Site Documentation Quality Scorecards --}}
                @if(count($siteScores) > 0)
                    <h4 style="font-size:14px;font-weight:650;margin-top:4px"><i class="fa fa-trophy"></i> Site Documentation Quality Scores ({{ count($siteScores) }} sites)</h4>
                    <div class="table-responsive" style="margin-bottom:16px">
                        <table class="table table-striped table-condensed" style="font-size:12px">
                            <thead>
                                <tr>
                                    <th>Site / Location</th>
                                    <th>Region / Country</th>
                                    <th>Responsible</th>
                                    <th>Devices</th>
                                    <th>Monitored</th>
                                    <th>Serials</th>
                                    <th>Mgmt IPs</th>
                                    <th>Rack</th>
                                    <th>Lifecycle</th>
                                    <th style="min-width:140px">Quality Score</th>
                                    <th>Readiness</th>
                                    <th class="text-right">Offline Doc</th>
                                </tr>
                            </thead>
                            <tbody>
                                @php
                                    $readinessBySite = [];
                                    foreach (($audit['siteReadiness'] ?? []) as $srRow) {
                                        $readinessBySite[(string) ($srRow['site'] ?? '')] = $srRow;
                                    }
                                @endphp
                                @foreach($siteScores as $ss)
                                    @php
                                        $sCol = $ss['grade'] === 'good' ? '#22c55e' : ($ss['grade'] === 'warn' ? '#f59e0b' : '#ef4444');
                                        $srItem = $readinessBySite[(string) $ss['site']] ?? null;
                                        $srSt = (string) ($srItem['status'] ?? '');
                                        $srCls = $srSt === 'Ready' ? 'label-success' : ($srSt === 'Needs Attention' ? 'label-warning' : 'label-danger');
                                    @endphp
                                    <tr data-nb-fleet-row
                                        data-region="{{ $ss['region'] }}"
                                        data-country="{{ $ss['country'] }}"
                                        data-location="{{ $ss['site'] }}"
                                        data-responsible="{{ $ss['responsible'] }}"
                                        data-domain="{{ $ss['domains'] }}"
                                        data-environment="{{ $ss['environments'] }}">
                                        <td><strong>{{ $ss['site'] }}</strong></td>
                                        <td>{{ trim(($ss['region'] ?: '').' / '.($ss['country'] ?: ''), ' /') ?: '—' }}</td>
                                        <td>{{ $ss['responsible'] ?: '—' }}</td>
                                        <td>{{ $ss['device_count'] }}</td>
                                        <td>{{ $ss['monitoring_pct'] }}%</td>
                                        <td>{{ $ss['serial_pct'] }}%</td>
                                        <td>{{ $ss['ip_pct'] }}%</td>
                                        <td>{{ $ss['rack_pct'] }}%</td>
                                        <td>{{ $ss['lifecycle_pct'] }}%</td>
                                        <td>
                                            <div style="display:flex;align-items:center;gap:8px">
                                                <strong style="color:{{ $sCol }};min-width:34px">{{ $ss['score'] }}%</strong>
                                                <div class="nb-q-bar-wrap" style="flex:1;margin:0"><div class="nb-q-bar" style="width:{{ $ss['score'] }}%;background:{{ $sCol }}"></div></div>
                                            </div>
                                        </td>
                                        <td class="text-nowrap">
                                            @if($srItem !== null)
                                                <span class="label {{ $srCls }}" style="font-size:11px">{{ $srSt }} ({{ $srItem['passed'] }}/{{ $srItem['total'] }})</span>
                                            @else
                                                —
                                            @endif
                                        </td>
                                        <td class="text-right text-nowrap">
                                            <a href="{{ route('nautobot.site.package', ['site' => $ss['site']]) }}" target="_blank" class="btn btn-default btn-xs" title="Generate offline printable Site Documentation Package"><i class="fa fa-file-text-o"></i> Package</a>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif

                {{-- Weighted Documentation Completeness Assessment, Regional Rankings, Exceptions & Ownership Matrix --}}
                @php
                    $docAssess = is_array($audit['docAssessment'] ?? null) ? $audit['docAssessment'] : null;
                    $docCats = is_array($docAssess['categories'] ?? null) ? $docAssess['categories'] : [];
                    $regRanks = is_array($docAssess['regional_rankings'] ?? null) ? $docAssess['regional_rankings'] : [];
                    $docMonthly = is_array($docAssess['monthly_progress'] ?? null) ? $docAssess['monthly_progress'] : [];
                    $docExc = is_array($docAssess['exceptions'] ?? null) ? $docAssess['exceptions'] : ['all' => [], 'active_count' => 0, 'expiring_count' => 0, 'expired_count' => 0];
                    $ownMatrix = is_array($docAssess['ownership_matrix'] ?? null) ? $docAssess['ownership_matrix'] : [];
                @endphp
                @if($docAssess !== null)
                    <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(340px, 1fr));gap:14px;margin:14px 0 18px">
                        <div style="border:1px solid var(--nb-border);border-radius:8px;padding:12px">
                            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px">
                                <strong style="font-size:13px"><i class="fa fa-check-square-o"></i> Documentation Completeness Score</strong>
                                <span class="label {{ ($docAssess['overall'] ?? 0) >= 85 ? 'label-success' : (($docAssess['overall'] ?? 0) >= 60 ? 'label-warning' : 'label-danger') }}" style="font-size:12px">{{ (int) ($docAssess['overall'] ?? 0) }}%</span>
                            </div>
                            <table class="table table-condensed table-striped" style="font-size:12px;margin:0">
                                <thead><tr><th>Category</th><th class="text-right">Weight</th><th class="text-right">Completion</th></tr></thead>
                                <tbody>
                                    @foreach($docCats as $dc)
                                        <tr>
                                            <td>{{ $dc['label'] }}</td>
                                            <td class="text-right text-muted">{{ $dc['weight'] }}%</td>
                                            <td class="text-right"><strong>{{ $dc['completion'] }}%</strong></td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                            @if(count($docMonthly) > 0)
                                <div style="margin-top:8px;font-size:11px;color:var(--nb-muted)">
                                    <strong>Monthly Progress:</strong>
                                    @foreach($docMonthly as $mp)
                                        <span class="label label-default" style="margin-right:4px">{{ $mp['month'] }}: {{ $mp['score'] }}%</span>
                                    @endforeach
                                </div>
                            @endif
                        </div>

                        <div style="border:1px solid var(--nb-border);border-radius:8px;padding:12px">
                            <strong style="font-size:13px;display:block;margin-bottom:8px"><i class="fa fa-globe"></i> Regional Rankings &amp; Accepted Exceptions</strong>
                            @if(count($regRanks) > 0)
                                <table class="table table-condensed table-striped" style="font-size:12px;margin-bottom:10px">
                                    <thead><tr><th>#</th><th>Region</th><th class="text-right">Sites</th><th class="text-right">Devices</th><th class="text-right">Avg Score</th></tr></thead>
                                    <tbody>
                                        @foreach($regRanks as $idx => $rr)
                                            <tr>
                                                <td>{{ $idx + 1 }}</td>
                                                <td><strong>{{ $rr['region'] }}</strong></td>
                                                <td class="text-right">{{ $rr['sites'] }}</td>
                                                <td class="text-right">{{ $rr['devices'] }}</td>
                                                <td class="text-right"><strong>{{ $rr['score'] }}%</strong></td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            @endif
                            <div style="font-size:11px;margin-bottom:6px;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:6px">
                                <span>
                                    <strong>Exceptions:</strong>
                                    <span class="label label-info">{{ (int) ($docExc['active_count'] ?? 0) }} active</span>
                                    <span class="label label-warning">{{ (int) ($docExc['expiring_count'] ?? 0) }} expiring ≤30d</span>
                                    @if((int) ($docExc['expired_count'] ?? 0) > 0)
                                        <span class="label label-danger">{{ (int) $docExc['expired_count'] }} expired</span>
                                    @endif
                                </span>
                                @if(!empty($isAdmin))
                                    <button type="button" class="btn btn-default btn-xs" id="nb-open-exc-form"><i class="fa fa-plus"></i> Add Exception</button>
                                @endif
                            </div>
                            @if(!empty($isAdmin))
                                <div id="nb-exc-form" hidden style="padding:8px;border:1px solid var(--nb-border);border-radius:6px;margin-bottom:8px;font-size:11px">
                                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:6px;margin-bottom:6px">
                                        <input type="text" class="form-control input-sm" id="nb-exc-target" placeholder="Site or Device (e.g. Lab-Switch-01)">
                                        <input type="text" class="form-control input-sm" id="nb-exc-cat" placeholder="Category (e.g. Rack placement)">
                                        <input type="text" class="form-control input-sm" id="nb-exc-reason" placeholder="Reason (e.g. Temporary lab bench)">
                                        <input type="date" class="form-control input-sm" id="nb-exc-exp" title="Expiration date">
                                    </div>
                                    <button type="button" class="btn btn-primary btn-xs" id="nb-exc-save">Save Exception</button>
                                </div>
                            @endif
                            @if(!empty($docExc['all']))
                                <div style="max-height:140px;overflow:auto">
                                    <table class="table table-condensed" style="font-size:11px;margin:0">
                                        <thead><tr><th>Target</th><th>Category / Reason</th><th>Expires</th>@if(!empty($isAdmin))<th></th>@endif</tr></thead>
                                        <tbody>
                                            @foreach($docExc['all'] as $ex)
                                                <tr>
                                                    <td><strong>{{ $ex['target'] }}</strong><br><small class="text-muted">{{ $ex['owner'] }}</small></td>
                                                    <td>{{ $ex['category'] }}: {{ $ex['reason'] }}</td>
                                                    <td class="text-nowrap">
                                                        <span class="label {{ ($ex['status'] ?? '') === 'expired' ? 'label-danger' : (($ex['status'] ?? '') === 'expiring' ? 'label-warning' : 'label-default') }}">{{ $ex['expires_at'] ?: 'No expiry' }}</span>
                                                    </td>
                                                    @if(!empty($isAdmin))
                                                        <td class="text-right"><button type="button" class="btn btn-link btn-xs text-danger" data-nb-del-exc="{{ $ex['id'] }}"><i class="fa fa-times"></i></button></td>
                                                    @endif
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            @endif
                        </div>

                        <div style="border:1px solid var(--nb-border);border-radius:8px;padding:12px">
                            <strong style="font-size:13px;display:block;margin-bottom:8px"><i class="fa fa-sitemap"></i> Configuration Ownership Matrix</strong>
                            <table class="table table-condensed table-striped" style="font-size:12px;margin:0">
                                <thead><tr><th>Attribute</th><th class="text-right">Authoritative Source</th></tr></thead>
                                <tbody>
                                    @foreach($ownMatrix as $om)
                                        <tr>
                                            <td>{{ $om['label'] }}</td>
                                            <td class="text-right"><span class="label label-default">{{ $om['owner'] }}</span></td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                @endif

                {{-- Centralized Bulk Reconciliation Work Queue (10,000-device scale) --}}
                @php
                    $recQueue = is_array($audit['reconciliationQueue'] ?? null) ? $audit['reconciliationQueue'] : ['batches' => [], 'total_items' => 0, 'regions' => [], 'approval_history' => []];
                @endphp
                @if(!empty($recQueue['batches']))
                    <div style="border:1px solid var(--nb-border);border-radius:8px;padding:12px;margin-bottom:18px" id="nb-rec-queue">
                        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:10px">
                            <div>
                                <strong style="font-size:14px"><i class="fa fa-tasks"></i> Bulk Reconciliation Work Queue ({{ (int) ($recQueue['total_items'] ?? 0) }} items across {{ count($recQueue['batches']) }} batches)</strong>
                            </div>
                            <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
                                <select class="form-control input-sm" id="nb-queue-region" style="width:auto">
                                    <option value="">All Regions (Ownership)</option>
                                    @foreach(($recQueue['regions'] ?? []) as $qReg)
                                        <option value="{{ $qReg }}">{{ $qReg }}</option>
                                    @endforeach
                                </select>
                                <button type="button" class="btn btn-default btn-xs" id="nb-queue-export-all"><i class="fa fa-download"></i> Export Full Queue CSV</button>
                            </div>
                        </div>
                        <div class="table-responsive">
                            <table class="table table-striped table-condensed" style="font-size:12px;margin:0">
                                <thead>
                                    <tr>
                                        <th>Issue</th>
                                        <th class="text-right">Devices</th>
                                        <th>Confidence</th>
                                        <th>Regional Ownership</th>
                                        <th class="text-right">Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($recQueue['batches'] as $qb)
                                        @php
                                            $qConf = (string) ($qb['confidence'] ?? 'Unknown');
                                            $qCls = $qConf === 'High' ? 'label-success' : ($qConf === 'Medium' ? 'label-warning' : ($qConf === 'Low' ? 'label-danger' : 'label-default'));
                                            $regParts = [];
                                            foreach (($qb['regions'] ?? []) as $rName => $rCnt) {
                                                $regParts[] = $rName.': '.$rCnt;
                                            }
                                        @endphp
                                        <tr data-nb-q-batch="{{ $qb['key'] }}" data-nb-q-regions="{{ json_encode($qb['regions'] ?? []) }}">
                                            <td><strong>{{ $qb['issue'] }}</strong></td>
                                            <td class="text-right"><strong data-nb-q-count>{{ (int) $qb['count'] }}</strong></td>
                                            <td><span class="label {{ $qCls }}" style="font-size:11px">{{ $qConf }}</span></td>
                                            <td style="font-size:11px;color:var(--nb-muted)">{{ implode(' · ', array_slice($regParts, 0, 4)) ?: '—' }}</td>
                                            <td class="text-right text-nowrap">
                                                <button type="button" class="btn btn-primary btn-xs" data-nb-q-preview="{{ $qb['key'] }}">{{ $qb['action_label'] }}</button>
                                                <button type="button" class="btn btn-default btn-xs" data-nb-q-csv="{{ $qb['key'] }}" title="Export batch CSV"><i class="fa fa-download"></i></button>
                                                @if(!empty($isAdmin))
                                                    <button type="button" class="btn btn-success btn-xs" data-nb-q-approve="{{ $qb['key'] }}" data-nb-q-issue="{{ $qb['issue'] }}" title="Mark batch reviewed and record in audit history (no Nautobot writes performed)"><i class="fa fa-check"></i> Mark Reviewed</button>
                                                @endif
                                            </td>
                                        </tr>
                                        <tr data-nb-q-drawer="{{ $qb['key'] }}" hidden>
                                            <td colspan="5" style="background:rgba(128,128,128,.05);padding:10px">
                                                <div style="font-size:11px;margin-bottom:6px"><strong>Preview Changes — {{ $qb['issue'] }}</strong> (showing up to {{ count($qb['items']) }} items)</div>
                                                <div style="max-height:220px;overflow:auto">
                                                    <table class="table table-condensed" style="font-size:11px;margin:0">
                                                        <thead><tr><th>Device / Target</th><th>Site</th><th>Region</th><th>Owner</th><th>Current State</th><th>Proposed Change</th></tr></thead>
                                                        <tbody>
                                                            @foreach($qb['items'] as $qi)
                                                                <tr data-nb-q-item data-region="{{ $qi['region'] }}">
                                                                    <td>
                                                                        @if(!empty($qi['url']))
                                                                            <a href="{{ str_starts_with($qi['url'], 'http') ? $qi['url'] : url($qi['url']) }}" target="_blank" rel="noopener"><strong>{{ $qi['device'] }}</strong> ↗</a>
                                                                        @else
                                                                            <strong>{{ $qi['device'] }}</strong>
                                                                        @endif
                                                                    </td>
                                                                    <td>{{ $qi['site'] ?: '—' }}</td>
                                                                    <td>{{ $qi['region'] }}</td>
                                                                    <td>{{ $qi['owner'] ?: '—' }}</td>
                                                                    <td><code>{{ $qi['current'] }}</code></td>
                                                                    <td>{{ $qi['proposed'] }}</td>
                                                                </tr>
                                                            @endforeach
                                                        </tbody>
                                                    </table>
                                                </div>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        @if(!empty($recQueue['approval_history']))
                            <div style="margin-top:10px;border-top:1px solid var(--nb-border);padding-top:8px">
                                <strong style="font-size:11px;color:var(--nb-muted);display:block;margin-bottom:4px">Recent Batch Review History</strong>
                                <div style="max-height:110px;overflow:auto">
                                    <table class="table table-condensed" style="font-size:11px;margin:0">
                                        <thead><tr><th>Time (UTC)</th><th>Reviewer</th><th>Batch</th><th>Details</th></tr></thead>
                                        <tbody>
                                            @foreach($recQueue['approval_history'] as $ah)
                                                <tr>
                                                    <td class="text-nowrap">{{ $ah['timestamp'] ?? '—' }}</td>
                                                    <td><strong>{{ $ah['username'] ?? 'admin' }}</strong></td>
                                                    <td><code>{{ $ah['object_uuid'] ?? '' }}</code></td>
                                                    <td>{{ $ah['message'] ?? '' }}</td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        @endif
                    </div>
                @endif

                {{-- 10. Spare Equipment Planning (Deployed vs Available Spares & EoL per Region) --}}
                @php
                    $sparePlan = is_array($audit['sparePlan'] ?? null) ? $audit['sparePlan'] : [];
                @endphp
                @if(count($sparePlan) > 0)
                    <div style="border:1px solid var(--nb-border);border-radius:8px;padding:12px;margin-bottom:18px">
                        <strong style="font-size:14px;display:block;margin-bottom:8px"><i class="fa fa-cubes"></i> Spare Equipment Planning ({{ count($sparePlan) }} hardware models across regions)</strong>
                        <div class="table-responsive" style="max-height:240px;overflow:auto">
                            <table class="table table-striped table-condensed" style="font-size:12px;margin:0">
                                <thead>
                                    <tr>
                                        <th>Region</th>
                                        <th>Vendor</th>
                                        <th>Hardware Model</th>
                                        <th class="text-right">Deployed</th>
                                        <th class="text-right">Available Spares</th>
                                        <th class="text-right">Recommended (5%)</th>
                                        <th>Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach(array_slice($sparePlan, 0, 40) as $sp)
                                        @php
                                            $spCls = $sp['status'] === 'Approaching EoL' ? 'label-danger' : ($sp['status'] === 'Spare Shortage' ? 'label-warning' : 'label-success');
                                        @endphp
                                        <tr>
                                            <td>{{ $sp['region'] }}</td>
                                            <td>{{ $sp['vendor'] }}</td>
                                            <td><strong>{{ $sp['model'] }}</strong></td>
                                            <td class="text-right">{{ (int) $sp['deployed'] }}</td>
                                            <td class="text-right">{{ (int) $sp['spares'] }}</td>
                                            <td class="text-right">{{ (int) $sp['recommended_spares'] }}@if($sp['deficit'] > 0) <span class="text-danger">(-{{ (int) $sp['deficit'] }})</span>@endif</td>
                                            <td><span class="label {{ $spCls }}" style="font-size:11px">{{ $sp['status'] }}</span></td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                @endif

                {{-- Sync & Drift Audit Report --}}
                @if(count($gapsFiltered) > 0 || count($audit['shadowDevices']) > 0 || count($audit['driftDevices']) > 0 || count($ambiguousDevices) > 0)
                    <h4 style="font-size:14px;font-weight:650;margin-top:6px"><i class="fa fa-balance-scale"></i> Sync &amp; Drift Audit (Nautobot vs. LibreNMS)</h4>
                    <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(340px, 1fr));gap:14px;margin-bottom:18px">
                        @if(count($ambiguousDevices) > 0)
                            <div style="border:1px solid var(--nb-border);border-radius:8px;padding:12px">
                                <div style="font-weight:650;font-size:12px;margin-bottom:6px;color:#d97706">Ambiguous Matches — Manual Binding Needed ({{ count($ambiguousDevices) }})</div>
                                <div class="table-responsive">
                                    <table class="table table-striped table-condensed" style="font-size:12px;margin:0">
                                        <thead><tr><th>LibreNMS Host</th><th>Candidates</th><th>Locations</th><th class="text-right">Resolve</th></tr></thead>
                                        <tbody>
                                            @foreach(array_slice($ambiguousDevices, 0, 20) as $am)
                                                <tr data-nb-fleet-row data-poll="{{ $am['last_polled_bucket'] ?? '' }}" data-issue="ambiguous_match">
                                                    <td><strong>{{ $am['hostname'] }}</strong></td>
                                                    <td><span class="label label-warning">{{ $am['candidate_count'] }}</span></td>
                                                    <td>{{ $am['locations'] ?: '—' }}</td>
                                                    <td class="text-right"><a href="{{ url('/device/device='.$am['device_id'].'/tab=nautobot/') }}" class="btn btn-warning btn-xs">Bind ↗</a></td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        @endif
                        @if(count($gapsFiltered) > 0)
                            <div style="border:1px solid var(--nb-border);border-radius:8px;padding:12px">
                                <div style="font-weight:650;font-size:12px;margin-bottom:6px;color:#d97706">Monitoring Gaps — Active in Nautobot, Not in LibreNMS ({{ count($gapsFiltered) }})</div>
                                <div class="table-responsive">
                                    <table class="table table-striped table-condensed" style="font-size:12px;margin:0">
                                        <thead><tr><th>Device</th><th>Role</th><th>Location</th><th>IP</th><th class="text-right">Action</th></tr></thead>
                                        <tbody>
                                            @foreach(array_slice($gapsFiltered, 0, 50) as $mg)
                                                <tr data-nb-fleet-row
                                                    data-region="{{ $mg['region'] ?? '' }}"
                                                    data-country="{{ $mg['country'] ?? '' }}"
                                                    data-location="{{ $mg['location'] ?? '' }}"
                                                    data-role="{{ $mg['role'] ?? '' }}"
                                                    data-vendor="{{ $mg['vendor'] ?? '' }}"
                                                    data-model="{{ $mg['model'] ?? '' }}"
                                                    data-responsible="{{ $mg['responsible'] ?? '' }}"
                                                    data-domain="{{ $mg['domain'] ?? '' }}"
                                                    data-environment="{{ $mg['environment'] ?? '' }}"
                                                    data-issue="{{ implode(',', $mg['issue_types'] ?? ['monitoring_gap']) }}">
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
                                            @foreach(array_slice($audit['shadowDevices'], 0, 50) as $sd)
                                                <tr data-nb-fleet-row
                                                    data-location="{{ $sd['location'] ?? '' }}"
                                                    data-poll="{{ $sd['last_polled_bucket'] ?? '' }}"
                                                    data-issue="missing_in_nautobot">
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
                                            @foreach(array_slice($audit['driftDevices'], 0, 50) as $dd)
                                                <tr data-nb-fleet-row
                                                    data-region="{{ $dd['region'] ?? '' }}"
                                                    data-country="{{ $dd['country'] ?? '' }}"
                                                    data-location="{{ $dd['location'] ?? '' }}"
                                                    data-role="{{ $dd['role'] ?? '' }}"
                                                    data-vendor="{{ $dd['vendor'] ?? '' }}"
                                                    data-model="{{ $dd['model'] ?? '' }}"
                                                    data-responsible="{{ $dd['responsible'] ?? '' }}"
                                                    data-domain="{{ $dd['domain'] ?? '' }}"
                                                    data-environment="{{ $dd['environment'] ?? '' }}"
                                                    data-poll="{{ $dd['last_polled_bucket'] ?? '' }}"
                                                    data-issue="{{ implode(',', $dd['issue_types'] ?? []) }}">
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

                {{-- 3.7 WAN Circuit Health Dashboard --}}
                @if(count($circuitHealth) > 0)
                    <div style="border:1px solid var(--nb-border);border-radius:10px;padding:14px 16px;margin-bottom:16px;background:var(--nb-card)">
                        <h4 style="font-size:14px;font-weight:700;margin:0 0 10px"><i class="fa fa-globe"></i> WAN Circuit Health Dashboard ({{ count($circuitHealth) }})</h4>
                        <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(320px, 1fr));gap:12px">
                            @foreach($circuitHealth as $ch)
                                @php
                                    $cPct = (int) ($ch['utilization_pct'] ?? 0);
                                    $cBarCol = $ch['health'] === 'Down' || $ch['health'] === 'Congested' ? '#ef4444' : ($ch['health'] === 'High' ? '#f59e0b' : '#22c55e');
                                    $cBadge = $ch['health'] === 'Down' || $ch['health'] === 'Congested' ? 'label-danger' : ($ch['health'] === 'High' ? 'label-warning' : ($ch['health'] === 'Up' ? 'label-success' : 'label-default'));
                                @endphp
                                <div style="border:1px solid var(--nb-border);border-radius:8px;padding:10px 12px">
                                    <div style="display:flex;justify-content:space-between;align-items:center;gap:6px;margin-bottom:3px">
                                        <div>
                                            @if(!empty($ch['url']))
                                                <a href="{{ $ch['url'] }}" target="_blank" rel="noopener"><strong>{{ $ch['location'] ? $ch['location'].' — ' : '' }}{{ $ch['cid'] }}</strong></a>
                                            @else
                                                <strong>{{ $ch['location'] ? $ch['location'].' — ' : '' }}{{ $ch['cid'] }}</strong>
                                            @endif
                                        </div>
                                        <span class="label {{ $cBadge }}">{{ $ch['health'] }}</span>
                                    </div>
                                    <div style="font-size:11px;color:var(--nb-muted);margin-bottom:6px">
                                        {{ $ch['provider'] }} · {{ $ch['type'] }} · CIR: <strong>{{ $ch['cir_label'] }}</strong>
                                        @if(!empty($ch['port_url']))
                                            · <a href="{{ url($ch['port_url']) }}">{{ $ch['device_name'] }}:{{ $ch['port_name'] }}</a>
                                        @endif
                                    </div>
                                    <div class="nb-q-bar-wrap"><div class="nb-q-bar" style="width:{{ $cPct }}%;background:{{ $cBarCol }}"></div></div>
                                    <div style="display:flex;justify-content:space-between;align-items:center;font-size:11px;margin-top:5px;flex-wrap:wrap;gap:6px">
                                        <span><strong>{{ $cPct }}%</strong> utilization ({{ $ch['live_label'] }})</span>
                                        <span style="display:flex;gap:4px;flex-wrap:wrap">
                                            <span class="label {{ $ch['redundant'] ? 'label-success' : 'label-warning' }}" style="font-size:11px">{{ $ch['redundant'] ? 'Redundant ('.$ch['site_circuit_count'].')' : 'Single WAN' }}</span>
                                            @if($ch['sizing'] !== '—' && $ch['sizing'] !== 'Right-sized')
                                                <span class="label label-default" style="font-size:11px">{{ $ch['sizing'] }}</span>
                                            @endif
                                            @if(!empty($ch['maintenance']))
                                                <span class="label label-warning" style="font-size:11px" title="{{ $ch['maintenance'] }}"><i class="fa fa-wrench"></i> Maint</span>
                                            @endif
                                        </span>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif

                {{-- 3.8 Network Resilience & Single-Point-of-Failure (SPOF) Audit --}}
                @if(count($resilienceAudit['findings'] ?? []) > 0)
                    <div style="border:1px solid var(--nb-border);border-radius:10px;padding:14px 16px;margin-bottom:16px;background:var(--nb-card)">
                        <h4 style="font-size:14px;font-weight:700;margin:0 0 8px"><i class="fa fa-shield"></i> Network Resilience &amp; SPOF Audit ({{ count($resilienceAudit['findings']) }} findings)</h4>
                        <div class="table-responsive">
                            <table class="table table-striped table-condensed" style="font-size:12px;margin:0">
                                <thead><tr><th>SPOF Category</th><th>Target</th><th>Detail</th><th class="text-right">Severity</th></tr></thead>
                                <tbody>
                                    @foreach($resilienceAudit['findings'] as $rf)
                                        <tr>
                                            <td><strong>{{ $rf['type'] }}</strong></td>
                                            <td>
                                                @if(!empty($rf['url']))
                                                    <a href="{{ str_starts_with($rf['url'], 'http') ? $rf['url'] : url($rf['url']) }}" @if(str_starts_with($rf['url'], 'http')) target="_blank" rel="noopener" @endif><strong>{{ $rf['target'] }}</strong></a>
                                                @else
                                                    <strong>{{ $rf['target'] }}</strong>
                                                @endif
                                            </td>
                                            <td>{{ $rf['detail'] }}</td>
                                            <td class="text-right"><span class="label {{ $rf['severity'] === 'danger' ? 'label-danger' : 'label-warning' }}">{{ ucfirst($rf['severity']) }}</span></td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                @endif

                {{-- 4.1 Golden Config Compliance Trends & Category Breakdown --}}
                @if(count($gcCategories) > 0 || count($gcTrend) > 0)
                    <div style="border:1px solid var(--nb-border);border-radius:10px;padding:14px 16px;margin-bottom:16px;background:var(--nb-card)">
                        <h4 style="font-size:14px;font-weight:700;margin:0 0 10px"><i class="fa fa-line-chart"></i> Golden Config Compliance Trends &amp; Categories</h4>
                        <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(320px, 1fr));gap:16px;align-items:start">
                            @if(count($gcTrend) > 0)
                                @php
                                    $svgW = 460; $svgH = 160; $padL = 36; $padR = 14; $padT = 14; $padB = 26;
                                    $plotW = $svgW - $padL - $padR; $plotH = $svgH - $padT - $padB;
                                    $ptCount = count($gcTrend);
                                    $polyPts = [];
                                    $circles = [];
                                    foreach ($gcTrend as $idx => $tp) {
                                        $x = $ptCount > 1 ? $padL + ($idx * ($plotW / ($ptCount - 1))) : ($padL + ($plotW / 2));
                                        $y = $padT + $plotH - (($tp['pct'] / 100) * $plotH);
                                        $polyPts[] = round($x, 1).','.round($y, 1);
                                        $circles[] = ['x' => round($x, 1), 'y' => round($y, 1), 'date' => $tp['date'], 'pct' => $tp['pct']];
                                    }
                                @endphp
                                <div>
                                    <div style="font-size:11px;font-weight:700;color:var(--nb-muted);text-transform:uppercase;margin-bottom:6px">Historical Compliance Trend ({{ $ptCount }} snapshot{{ $ptCount === 1 ? '' : 's' }})</div>
                                    <svg viewBox="0 0 {{ $svgW }} {{ $svgH }}" width="100%" height="160" style="display:block;overflow:visible">
                                        @foreach([0, 25, 50, 75, 100] as $gv)
                                            @php $gy = round($padT + $plotH - (($gv / 100) * $plotH), 1); @endphp
                                            <line x1="{{ $padL }}" y1="{{ $gy }}" x2="{{ $svgW - $padR }}" y2="{{ $gy }}" stroke="currentColor" stroke-opacity="0.14" stroke-dasharray="3 3" />
                                            <text x="{{ $padL - 6 }}" y="{{ $gy + 3 }}" text-anchor="end" font-size="9" fill="currentColor" fill-opacity="0.6">{{ $gv }}%</text>
                                        @endforeach
                                        @if(count($polyPts) > 1)
                                            <polyline fill="none" stroke="#2563eb" stroke-width="2.5" stroke-linejoin="round" points="{{ implode(' ', $polyPts) }}" />
                                        @endif
                                        @foreach($circles as $ci => $cp)
                                            <circle cx="{{ $cp['x'] }}" cy="{{ $cp['y'] }}" r="4" fill="#2563eb" stroke="#fff" stroke-width="1.5"><title>{{ $cp['date'] }}: {{ $cp['pct'] }}%</title></circle>
                                            @if($ci === 0 || $ci === count($circles) - 1 || ($ptCount <= 7))
                                                <text x="{{ $cp['x'] }}" y="{{ $svgH - 6 }}" text-anchor="middle" font-size="9" fill="currentColor" fill-opacity="0.6">{{ substr($cp['date'], 5) }}</text>
                                            @endif
                                        @endforeach
                                    </svg>
                                </div>
                            @endif
                            @if(count($gcCategories) > 0)
                                <div>
                                    <div style="font-size:11px;font-weight:700;color:var(--nb-muted);text-transform:uppercase;margin-bottom:6px">Compliance by Category</div>
                                    @foreach($gcCategories as $gcCat)
                                        @php $ccCol = $gcCat['pct'] >= 85 ? '#22c55e' : ($gcCat['pct'] >= 60 ? '#f59e0b' : '#ef4444'); @endphp
                                        <div style="margin-bottom:8px">
                                            <div style="display:flex;justify-content:space-between;font-size:12px">
                                                <strong>{{ $gcCat['category'] }}</strong>
                                                <span><strong style="color:{{ $ccCol }}">{{ $gcCat['pct'] }}%</strong> <small class="text-muted">({{ $gcCat['compliant'] }}/{{ $gcCat['total'] }})</small></span>
                                            </div>
                                            <div class="nb-q-bar-wrap"><div class="nb-q-bar" style="width:{{ $gcCat['pct'] }}%;background:{{ $ccCol }}"></div></div>
                                        </div>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    </div>
                @endif

                {{-- 4.2 Firmware Upgrade Campaign Planner --}}
                @if(count($firmwareCampaign) > 0)
                    <div style="border:1px solid var(--nb-border);border-radius:10px;padding:14px 16px;margin-bottom:16px;background:var(--nb-card)" id="nb-fw-campaign">
                        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:10px">
                            <h4 style="font-size:14px;font-weight:700;margin:0"><i class="fa fa-rocket"></i> Firmware Upgrade Campaign Planner (<span id="nb-fw-count">{{ count(array_filter($firmwareCampaign, static fn (array $r): bool => empty($r['approved']))) }}</span> upgrades)</h4>
                            <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;font-size:12px">
                                <input type="search" id="nb-fw-search" class="form-control input-sm" placeholder="Filter model, country, site…" style="width:200px">
                                <label style="margin:0;font-weight:normal"><input type="checkbox" id="nb-fw-unapproved" checked> Unapproved only</label>
                                <label style="margin:0;font-weight:normal"><input type="checkbox" id="nb-fw-no-maint" checked> Exclude maintenance sites</label>
                                <button type="button" class="btn btn-success btn-xs" id="nb-fw-export-csv"><i class="fa fa-download"></i> Export CSV</button>
                            </div>
                        </div>
                        <div class="table-responsive">
                            <table class="table table-striped table-condensed" style="font-size:12px;margin:0">
                                <thead><tr><th>Device</th><th>Site / Country</th><th>Model</th><th>Current FW</th><th>Target Preferred FW</th><th>CVEs</th><th>Status</th></tr></thead>
                                <tbody>
                                    @foreach($firmwareCampaign as $fw)
                                        <tr data-nb-fw-row
                                            data-fw-approved="{{ !empty($fw['approved']) ? '1' : '0' }}"
                                            data-fw-maint="{{ !empty($fw['in_maintenance']) ? '1' : '0' }}"
                                            data-fw-device="{{ $fw['name'] }}"
                                            data-fw-site="{{ $fw['location'] }}"
                                            data-fw-model="{{ $fw['model'] }}"
                                            data-fw-cur="{{ $fw['current_fw'] }}"
                                            data-fw-tgt="{{ $fw['target_fw'] }}">
                                            <td>@if(!empty($fw['url']))<a href="{{ $fw['url'] }}" target="_blank" rel="noopener"><strong>{{ $fw['name'] }}</strong> ↗</a>@else<strong>{{ $fw['name'] }}</strong>@endif</td>
                                            <td>{{ trim(($fw['location'] ?: '').($fw['country'] ? ' ('.$fw['country'].')' : '')) ?: '—' }}</td>
                                            <td>{{ trim(($fw['vendor'] ?: '').' '.($fw['model'] ?: '')) ?: '—' }}</td>
                                            <td><code>{{ $fw['current_fw'] }}</code></td>
                                            <td><code>{{ $fw['target_fw'] }}</code></td>
                                            <td>@if($fw['cve_count'] > 0)<span class="label label-danger">{{ $fw['cve_count'] }}</span>@else<span class="text-muted">0</span>@endif</td>
                                            <td>
                                                @if(!empty($fw['in_maintenance']))<span class="label label-default">Maintenance</span>@endif
                                                <span class="label {{ !empty($fw['approved']) ? 'label-success' : 'label-warning' }}">{{ !empty($fw['approved']) ? 'Approved' : 'Upgrade Needed' }}</span>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                @endif

                {{-- 4.3 Prioritized CVE Exposure --}}
                @if(count($cveExposure) > 0)
                    <div style="border:1px solid var(--nb-border);border-radius:10px;padding:14px 16px;margin-bottom:16px;background:var(--nb-card)">
                        <h4 style="font-size:14px;font-weight:700;margin:0 0 8px"><i class="fa fa-bug"></i> Prioritized CVE Exposure ({{ count($cveExposure) }})</h4>
                        <div class="table-responsive">
                            <table class="table table-striped table-condensed" style="font-size:12px;margin:0">
                                <thead><tr><th>Priority</th><th>Score</th><th>CVE</th><th>CVSS</th><th>Affected Device</th><th>Role / Env</th><th>Risk Factors</th><th>Fix</th></tr></thead>
                                <tbody>
                                    @foreach($cveExposure as $ce)
                                        @php
                                            $pCls = str_starts_with($ce['priority'], 'P0') ? 'label-danger' : (str_starts_with($ce['priority'], 'P1') ? 'label-warning' : (str_starts_with($ce['priority'], 'P2') ? 'label-info' : 'label-default'));
                                        @endphp
                                        <tr>
                                            <td><span class="label {{ $pCls }}">{{ $ce['priority'] }}</span></td>
                                            <td><strong>{{ $ce['score'] }}</strong>/100</td>
                                            <td><code>{{ $ce['cve'] }}</code></td>
                                            <td>{{ number_format((float) $ce['cvss'], 1) }}</td>
                                            <td>@if(!empty($ce['device_url']))<a href="{{ $ce['device_url'] }}" target="_blank" rel="noopener"><strong>{{ $ce['device'] }}</strong></a>@else<strong>{{ $ce['device'] }}</strong>@endif</td>
                                            <td>{{ $ce['role'] }} · {{ $ce['environment'] }}</td>
                                            <td><small class="text-muted">{{ implode(' · ', $ce['factors'] ?? []) }}</small></td>
                                            <td><span class="label {{ !empty($ce['fix_available']) ? 'label-success' : 'label-default' }}">{{ !empty($ce['fix_available']) ? 'Available' : 'None' }}</span></td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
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

    // 10-Dimension Live Fleet Filter
    const fltBar = document.getElementById('nb-fleet-filters');
    function applyFleetFilters() {
        if (!fltBar) return;
        const active = {};
        fltBar.querySelectorAll('[data-nb-flt]').forEach((sel) => {
            const val = (sel.value || '').trim().toLowerCase();
            if (val !== '') active[sel.dataset.nbFlt] = val;
        });
        const keys = Object.keys(active);
        document.querySelectorAll('[data-nb-fleet-row]').forEach((row) => {
            let show = true;
            for (const k of keys) {
                const rv = (row.getAttribute('data-' + k) || '').trim().toLowerCase();
                if (k === 'issue' || k === 'domain' || k === 'environment') {
                    const tokens = rv.split(',').map((s) => s.trim()).filter(Boolean);
                    if (!tokens.includes(active[k])) { show = false; break; }
                } else if (rv !== active[k]) {
                    show = false;
                    break;
                }
            }
            row.style.display = show ? '' : 'none';
        });
    }
    fltBar?.addEventListener('change', applyFleetFilters);
    document.getElementById('nb-fleet-reset')?.addEventListener('click', () => {
        fltBar?.querySelectorAll('[data-nb-flt]').forEach((sel) => { sel.value = ''; });
        const ps = document.getElementById('nb-fleet-presets');
        if (ps) ps.value = '';
        applyFleetFilters();
    });

    // Saved Fleet Filter Presets (localStorage)
    const PRESET_KEY = 'librenms_nautobot_fleet_presets_v1';
    const presetSel = document.getElementById('nb-fleet-presets');
    function loadPresets() {
        try { return JSON.parse(localStorage.getItem(PRESET_KEY) || '{}') || {}; } catch (e) { return {}; }
    }
    function renderPresets(selected) {
        if (!presetSel) return;
        const map = loadPresets();
        presetSel.innerHTML = '<option value="">— Saved Filters —</option>';
        Object.keys(map).sort().forEach((name) => {
            const opt = document.createElement('option');
            opt.value = name;
            opt.textContent = name;
            if (name === selected) opt.selected = true;
            presetSel.appendChild(opt);
        });
    }
    document.getElementById('nb-fleet-save-preset')?.addEventListener('click', () => {
        const name = (window.prompt('Name this fleet filter preset (e.g. "OT Switches Romania"):') || '').trim();
        if (!name || !fltBar) return;
        const vals = {};
        fltBar.querySelectorAll('[data-nb-flt]').forEach((sel) => { if (sel.value) vals[sel.dataset.nbFlt] = sel.value; });
        const map = loadPresets();
        map[name] = vals;
        try { localStorage.setItem(PRESET_KEY, JSON.stringify(map)); } catch (e) {}
        renderPresets(name);
    });
    presetSel?.addEventListener('change', () => {
        const name = presetSel.value;
        const map = loadPresets();
        if (!name || !map[name] || !fltBar) return;
        fltBar.querySelectorAll('[data-nb-flt]').forEach((sel) => { sel.value = map[name][sel.dataset.nbFlt] || ''; });
        applyFleetFilters();
    });
    document.getElementById('nb-fleet-del-preset')?.addEventListener('click', () => {
        const name = presetSel?.value || '';
        if (!name) return;
        const map = loadPresets();
        delete map[name];
        try { localStorage.setItem(PRESET_KEY, JSON.stringify(map)); } catch (e) {}
        renderPresets('');
    });
    renderPresets('');
    applyFleetFilters();

    // Accepted Documentation Exceptions (Add / Delete)
    document.getElementById('nb-open-exc-form')?.addEventListener('click', () => {
        const f = document.getElementById('nb-exc-form');
        if (f) f.hidden = !f.hidden;
    });
    document.getElementById('nb-exc-save')?.addEventListener('click', async () => {
        const target = (document.getElementById('nb-exc-target')?.value || '').trim();
        const reason = (document.getElementById('nb-exc-reason')?.value || '').trim();
        if (!target || !reason) { alert('Target and reason are required.'); return; }
        const resp = await fetch(@json(route('nautobot.exception.add')), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
            body: JSON.stringify({
                target,
                category: (document.getElementById('nb-exc-cat')?.value || 'General').trim(),
                reason,
                expires_at: (document.getElementById('nb-exc-exp')?.value || '').trim(),
            }),
        });
        if (resp.ok) window.location.reload();
    });
    document.addEventListener('click', async (e) => {
        const btn = e.target.closest ? e.target.closest('[data-nb-del-exc]') : null;
        if (!btn) return;
        const id = btn.dataset.nbDelExc;
        if (!id || !confirm('Remove this documentation exception?')) return;
        const resp = await fetch(@json(url('/plugin/nautobot/exception')) + '/' + encodeURIComponent(id), {
            method: 'DELETE',
            headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
        });
        if (resp.ok) window.location.reload();
    });

    // Bulk Reconciliation Work Queue: Regional filter, Preview drawer, CSV export & Batch approval
    const qRoot = document.getElementById('nb-rec-queue');
    const qRegSel = document.getElementById('nb-queue-region');
    function filterQueueByRegion() {
        if (!qRoot || !qRegSel) return;
        const reg = (qRegSel.value || '').trim();
        qRoot.querySelectorAll('[data-nb-q-batch]').forEach((row) => {
            let map = {};
            try { map = JSON.parse(row.dataset.nbQRegions || '{}') || {}; } catch (e) {}
            const cnt = reg === '' ? Object.values(map).reduce((a, b) => a + Number(b || 0), 0) : Number(map[reg] || 0);
            const cntEl = row.querySelector('[data-nb-q-count]');
            if (cntEl) cntEl.textContent = String(cnt);
            row.style.display = cnt > 0 ? '' : 'none';
            const drawer = qRoot.querySelector('[data-nb-q-drawer="' + row.dataset.nbQBatch + '"]');
            if (drawer) {
                if (cnt === 0) drawer.hidden = true;
                drawer.querySelectorAll('[data-nb-q-item]').forEach((ir) => {
                    ir.style.display = (reg === '' || ir.dataset.region === reg) ? '' : 'none';
                });
            }
        });
    }
    qRegSel?.addEventListener('change', filterQueueByRegion);

    function csvCell(v) {
        let s = String(v ?? '');
        if (/^[=+\-@\t\r]/.test(s)) s = "'" + s;
        return '"' + s.replace(/"/g, '""') + '"';
    }

    function exportQueueCsv(batchKey) {
        if (!qRoot) return;
        const lines = ['Batch,Device,Site,Region,Owner,Current_State,Proposed_Change'];
        const drawers = batchKey
            ? qRoot.querySelectorAll('[data-nb-q-drawer="' + batchKey + '"]')
            : qRoot.querySelectorAll('[data-nb-q-drawer]');
        drawers.forEach((d) => {
            const bk = d.dataset.nbQDrawer || '';
            d.querySelectorAll('[data-nb-q-item]').forEach((tr) => {
                if (tr.style.display === 'none') return;
                const tds = Array.from(tr.querySelectorAll('td')).map((td) => td.textContent.trim());
                lines.push([bk, ...tds].map(csvCell).join(','));
            });
        });
        const blob = new Blob([lines.join('\n')], { type: 'text/csv;charset=utf-8' });
        const a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = batchKey ? ('nautobot-queue-' + batchKey + '.csv') : 'nautobot-reconciliation-queue.csv';
        a.click();
    }
    document.getElementById('nb-queue-export-all')?.addEventListener('click', () => exportQueueCsv(''));

    qRoot?.addEventListener('click', async (e) => {
        const prevBtn = e.target.closest ? e.target.closest('[data-nb-q-preview]') : null;
        if (prevBtn) {
            const drawer = qRoot.querySelector('[data-nb-q-drawer="' + prevBtn.dataset.nbQPreview + '"]');
            if (drawer) drawer.hidden = !drawer.hidden;
            return;
        }
        const csvBtn = e.target.closest ? e.target.closest('[data-nb-q-csv]') : null;
        if (csvBtn) {
            exportQueueCsv(csvBtn.dataset.nbQCsv);
            return;
        }
        const appBtn = e.target.closest ? e.target.closest('[data-nb-q-approve]') : null;
        if (appBtn) {
            const key = appBtn.dataset.nbQApprove;
            const issue = appBtn.dataset.nbQIssue || key;
            const row = qRoot.querySelector('[data-nb-q-batch="' + key + '"]');
            const cnt = Number(row?.querySelector('[data-nb-q-count]')?.textContent || '0');
            const reg = (qRegSel?.value || '').trim() || 'All Regions';
            const notes = window.prompt('Optional review / ticket note for "' + issue + '" (' + cnt + ' items, ' + reg + '):', '');
            if (notes === null) return;
            appBtn.disabled = true;
            const resp = await fetch(@json(route('nautobot.queue.approve')), {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
                body: JSON.stringify({ batch_key: key, issue, region: reg, count: cnt, notes }),
            });
            if (resp.ok) window.location.reload();
            else appBtn.disabled = false;
        }
    });

    // 4.2 Firmware Upgrade Campaign live filter + CSV export
    function applyFwCampaign() {
        const q = (document.getElementById('nb-fw-search')?.value || '').trim().toLowerCase();
        const unapp = !!document.getElementById('nb-fw-unapproved')?.checked;
        const noMaint = !!document.getElementById('nb-fw-no-maint')?.checked;
        let visible = 0;
        document.querySelectorAll('[data-nb-fw-row]').forEach((row) => {
            let show = true;
            if (unapp && row.dataset.fwApproved === '1') show = false;
            if (noMaint && row.dataset.fwMaint === '1') show = false;
            if (show && q !== '' && !row.textContent.toLowerCase().includes(q)) show = false;
            row.style.display = show ? '' : 'none';
            if (show) visible++;
        });
        const cntEl = document.getElementById('nb-fw-count');
        if (cntEl) cntEl.textContent = String(visible);
    }
    document.getElementById('nb-fw-search')?.addEventListener('input', applyFwCampaign);
    document.getElementById('nb-fw-unapproved')?.addEventListener('change', applyFwCampaign);
    document.getElementById('nb-fw-no-maint')?.addEventListener('change', applyFwCampaign);
    document.getElementById('nb-fw-export-csv')?.addEventListener('click', () => {
        const lines = ['Device,Site,Model,Current_FW,Target_FW'];
        document.querySelectorAll('[data-nb-fw-row]').forEach((r) => {
            if (r.style.display === 'none') return;
            const cells = [r.dataset.fwDevice, r.dataset.fwSite, r.dataset.fwModel, r.dataset.fwCur, r.dataset.fwTgt]
                .map(csvCell);
            lines.push(cells.join(','));
        });
        const blob = new Blob([lines.join('\n')], { type: 'text/csv;charset=utf-8' });
        const a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = 'nautobot-firmware-campaign.csv';
        a.click();
    });
    applyFwCampaign();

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
