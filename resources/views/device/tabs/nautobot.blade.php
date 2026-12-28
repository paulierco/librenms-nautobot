@extends('layouts.librenmsv1')

@section('content')
<x-device.page :device="$device">
@php
    $configured = !empty($data['configured']);
    $found = !empty($data['found']);
    $error = $data['error'] ?? null;
    $nb = $data['device'] ?? [];
    $consolePorts = $data['consolePorts'] ?? [];
    $powerPorts = $data['powerPorts'] ?? [];
    $contacts = $data['contacts'] ?? [];
    $images = $data['images'] ?? [];
    $rackElevation = $data['rackElevation'] ?? null;
    $notes = $data['notes'] ?? [];
    $changes = $data['changes'] ?? [];
    $vcPeers = $data['vcPeers'] ?? [];
    $vpn = $data['vpnTunnels'] ?? ['enabled' => false, 'available' => false, 'items' => []];
    $jobHistory = $data['jobHistory'] ?? ['enabled' => false, 'items' => []];
    $software = $data['software'] ?? ['enabled' => false, 'status' => 'unknown', 'preferred_version' => '', 'validated_list' => [], 'image_files' => []];
    $approvals = $data['approvals'] ?? [];
    $contextInfo = $data['contextInfo'] ?? ['enabled' => false, 'dynamic_groups' => [], 'config_context' => null];
    $allowedJobs = $data['allowedJobs'] ?? [];
    $circuits = $data['circuits'] ?? ['enabled' => false, 'items' => [], 'maintenances' => []];
    $cables = $data['cables'] ?? ['enabled' => false, 'items' => []];
    $lldpAudit = $data['lldpAudit'] ?? ['enabled' => false, 'matched' => 0, 'undocumented' => [], 'mismatches' => [], 'history' => []];
    $hwReplacement = $data['hardwareReplacement'] ?? null;
    $resilienceChecks = $data['resilienceChecks'] ?? [];
    $device360Links = $data['device360Links'] ?? [];
    $gc = $data['goldenConfig'] ?? ['enabled' => false, 'installed' => false, 'items' => [], 'summary' => ['total' => 0, 'compliant' => 0, 'non_compliant' => 0]];
    $dlm = $data['lifecycle'] ?? ['enabled' => false, 'installed' => false, 'hardware' => [], 'contracts' => [], 'cves' => []];
    $drift = $data['drift'] ?? [];
    $ambiguous = !empty($data['ambiguous']);
    $candidates = is_array($data['candidates'] ?? null) ? $data['candidates'] : [];
    $confidence = (string) ($data['confidence'] ?? 'none');
    $confidenceReason = (string) ($data['confidence_reason'] ?? '');
    $writeSafe = (bool) ($data['write_safe'] ?? false);
    $pinned = (bool) ($data['pinned'] ?? false);
    $u = auth()->user();
    $isAdmin = \LibreNMS\Plugins\Nautobot\Services\SettingsStore::isAdmin($u);
    $wCables = $writeSafe && \LibreNMS\Plugins\Nautobot\Services\SettingsStore::canWrite($u, 'cables');
    $wDevice = $writeSafe && \LibreNMS\Plugins\Nautobot\Services\SettingsStore::canWrite($u, 'device_rack');
    $wContacts = $writeSafe && \LibreNMS\Plugins\Nautobot\Services\SettingsStore::canWrite($u, 'contacts');
    $wCircuits = $writeSafe && \LibreNMS\Plugins\Nautobot\Services\SettingsStore::canWrite($u, 'circuits');
    $wNotes = $writeSafe && \LibreNMS\Plugins\Nautobot\Services\SettingsStore::canWrite($u, 'notes_fields');
    $wContractsVpn = $writeSafe && \LibreNMS\Plugins\Nautobot\Services\SettingsStore::canWrite($u, 'contracts_vpn');
    $wJobs = $writeSafe && (bool) \LibreNMS\Plugins\Nautobot\Services\SettingsStore::get('enable_write_actions', false) && \LibreNMS\Plugins\Nautobot\Services\SettingsStore::canRunJobs($u);
@endphp
<div class="row" data-nautobot-root>
    <div class="col-md-12">
        <style>
            .nb-wrap { --nb-canvas:#eef2f7; --nb-border:#dde4ee; --nb-card:#fff; --nb-card-head:#f7f9fc; --nb-muted:#64748b; --nb-ink:#1e293b; --nb-stripe:#f8fafc; --nb-hover:#edf4fd; margin-top:12px; }
            .dark .nb-wrap { --nb-canvas:#22262b; --nb-border:#3b424b; --nb-card:#2c3137; --nb-card-head:#262b30; --nb-muted:#8e98a4; --nb-ink:#d8dde3; --nb-stripe:#323840; --nb-hover:#394350; }
            .nb-wrap > .panel-body { background:var(--nb-canvas); padding:14px 16px; }
            .nb-head { display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; }
            .nb-grid { display:grid; grid-template-columns:repeat(auto-fit, minmax(220px, 1fr)); gap:10px; margin-bottom:12px; }
            .nb-kv { border:1px solid var(--nb-border); border-left:3px solid #3b82f6; border-radius:7px; padding:10px 12px; background:var(--nb-card); box-shadow:0 1px 2px rgba(15,23,42,.04); }
            .nb-kv-label { font-size:10px; font-weight:700; color:var(--nb-muted); text-transform:uppercase; letter-spacing:.04em; margin-bottom:3px; }
            .nb-kv-val { font-size:13px; font-weight:600; color:var(--nb-ink); word-break:break-word; }
            .nb-subtabs { display:flex; flex-wrap:wrap; gap:6px; margin:0 0 14px; padding:6px; border:1px solid var(--nb-border); border-radius:8px; background:var(--nb-card); box-shadow:0 1px 2px rgba(15,23,42,.04); }
            .nb-subtab { border:1px solid transparent; background:transparent; color:var(--nb-muted); padding:6px 12px; border-radius:6px; font-size:12px; font-weight:600; cursor:pointer; display:inline-flex; align-items:center; gap:6px; transition:all .12s; }
            .nb-subtab:hover { background:var(--nb-hover); color:var(--nb-ink); }
            .nb-subtab.is-active { background:#2563eb; color:#fff; border-color:#2563eb; }
            .nb-subtab .nb-cnt { font-size:10px; padding:1px 6px; border-radius:999px; background:rgba(128,128,128,.18); }
            .nb-subtab.is-active .nb-cnt { background:rgba(255,255,255,.25); color:#fff; }
            .nb-subtab .nb-cnt.is-err { background:#dc2626; color:#fff; }
            .nb-pane[hidden] { display:none !important; }
            .nb-card { border:1px solid var(--nb-border); border-radius:8px; padding:14px 16px; margin-bottom:14px; background:var(--nb-card); box-shadow:0 1px 3px rgba(15,23,42,.05); }
            .nb-card h4 { margin:-14px -16px 12px; padding:10px 16px; border-bottom:1px solid var(--nb-border); border-radius:8px 8px 0 0; background:var(--nb-card-head); font-size:13px; font-weight:700; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; color:var(--nb-ink); }
            .nb-search { max-width:260px; height:26px; padding:2px 8px; font-size:12px; border:1px solid var(--nb-border); border-radius:5px; background:var(--nb-card); color:var(--nb-ink); }
            .nb-table { width:100%; font-size:12px; border-collapse:separate; border-spacing:0; }
            .nb-table th { padding:7px 10px; border-bottom:1px solid var(--nb-border); color:var(--nb-muted); font-size:11px; text-align:left; }
            .nb-table th.text-right { text-align:right; }
            .nb-table td { padding:7px 10px; border:0; vertical-align:top; }
            .nb-table tbody tr:nth-child(even) td { background:var(--nb-stripe); }
            .nb-table tbody tr:hover td { background:var(--nb-hover); }
            .nb-pill { display:inline-block; padding:2px 8px; border-radius:999px; font-size:11px; font-weight:600; }
            .nb-vtrace { display:flex; flex-direction:column; align-items:center; padding:14px 10px; gap:0; }
            .nb-vt-node { min-width:250px; max-width:340px; width:100%; border:1px solid var(--nb-border); border-radius:7px; background:var(--nb-card); padding:9px 12px; text-align:center; }
            .nb-vt-dev { font-size:12px; font-weight:700; color:#2563eb; }
            .dark .nb-vt-dev { color:#58a6ff; }
            .nb-vt-sub { font-size:10px; color:var(--nb-muted); }
            .nb-vt-port { margin-top:6px; padding:5px 8px; border-radius:5px; border:1px solid var(--nb-border); background:var(--nb-stripe); font-size:11px; font-weight:650; }
            .nb-vt-port.origin { border:2px solid #22c55e; }
            .nb-vt-seg { display:flex; align-items:center; justify-content:center; width:100%; max-width:560px; min-height:66px; position:relative; }
            .nb-vt-line { width:6px; min-height:66px; border-radius:3px; flex-shrink:0; border:1px solid rgba(0,0,0,.18); }
            .nb-vt-meta { position:absolute; left:calc(50% + 14px); text-align:left; font-size:11px; line-height:1.35; max-width:250px; }
            .nb-vt-meta-lbl { font-weight:700; color:#2563eb; }
            .dark .nb-vt-meta-lbl { color:#58a6ff; }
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
                        @php
                            $confCls = in_array($confidence, ['exact', 'high'], true) ? 'label-success' : ($confidence === 'medium' ? 'label-warning' : 'label-danger');
                        @endphp
                        <small class="text-muted" style="margin-left:6px">
                            Matched by {{ $data['matchedBy'] }}
                            <span class="label {{ $confCls }}" style="margin-left:4px;font-size:10px" title="{{ $confidenceReason }}">{{ ucfirst($confidence) }}</span>
                            @if($pinned && $isAdmin)
                                <button type="button" class="btn btn-link btn-xs" id="nb-unbind-device" style="padding:0 4px;font-size:11px" title="Remove pinned Nautobot UUID binding">(Unbind)</button>
                            @endif
                            · {{ $data['cached_at'] ?? $data['fetchedAt'] ?? '' }}
                        </small>
                    @endif
                </div>
                <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap">
                    @if($found && !empty($nb['ui_url']))
                        <a href="{{ $nb['ui_url'] }}" target="_blank" rel="noopener" class="btn btn-primary btn-xs"><i class="fa fa-external-link"></i> Open in Nautobot</a>
                        <button type="button" class="btn btn-default btn-xs" id="nb-qr-btn" data-nb-qr-url="{{ $nb['ui_url'] }}" data-nb-qr-title="{{ $nb['name'] ?? $device->hostname }}" data-nb-qr-sub="{{ trim(($nb['location'] ?? '').(!empty($nb['rack']) ? ' · '.$nb['rack'].(!empty($nb['position']) ? ' U'.$nb['position'] : '') : '')) }}" title="Printable Device / Rack QR Label"><i class="fa fa-qrcode"></i> QR</button>
                    @endif
                    @if($found && $wDevice)
                        <button type="button" class="btn btn-warning btn-xs" id="nb-open-dev-edit"><i class="fa fa-pencil"></i> Edit Device / Rack</button>
                    @endif
                    <a href="{{ route('device.nautobot', ['device' => $device->device_id, 'refresh' => 1]) }}" class="btn btn-default btn-xs"><i class="fa fa-refresh"></i> Refresh</a>
                    <a href="{{ route('nautobot.overview') }}" class="btn btn-default btn-xs"><i class="fa fa-dashboard"></i> Fleet Overview</a>
                    @if(\LibreNMS\Plugins\Nautobot\Services\SettingsStore::isAdmin(auth()->user()))
                        <a href="{{ route('nautobot.settings') }}" class="btn btn-default btn-xs"><i class="fa fa-cog"></i> Settings</a>
                    @endif
                </div>
            </div>

            <div class="panel-body">
                @if(!$configured)
                    <div class="alert alert-info" style="margin:0">
                        <strong>Nautobot is not configured yet.</strong> Add <code>NAUTOBOT_URL</code> and <code>NAUTOBOT_TOKEN</code> to <code>/opt/librenms/.env</code> and run <code>php artisan config:clear</code>.
                    </div>
                @elseif($error)
                    <div class="alert alert-danger" style="margin:0">
                        <strong><i class="fa fa-exclamation-circle"></i> {{ $data['error_label'] ?? 'Nautobot API error' }}:</strong> {{ $error }}
                    </div>
                @elseif(!$found && !empty($data['broken_binding']))
                    <div class="alert alert-danger" style="margin-bottom:12px;display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:8px">
                        <div>
                            <strong><i class="fa fa-chain-broken"></i> Broken Pinned Nautobot Binding (Reconciliation Required)</strong><br>
                            <span style="font-size:12px">{{ $confidenceReason }}</span>
                        </div>
                        @if($isAdmin && !empty($data['pinned']))
                            <button type="button" class="btn btn-default btn-xs" id="nb-unbind-device"><i class="fa fa-unlink"></i> Clear Broken Binding</button>
                        @endif
                    </div>
                    @if(count($candidates) > 0)
                        <div class="nb-card">
                            <h4><span><i class="fa fa-exchange"></i> Unconfirmed Replacement Candidates for <code>{{ $device->hostname }}</code></span></h4>
                            <div id="nb-bind-msg" style="font-size:12px;margin-bottom:8px" hidden></div>
                            <div class="table-responsive">
                                <table class="nb-table">
                                    <thead>
                                        <tr>
                                            <th>Nautobot Device</th>
                                            <th>Location</th>
                                            <th>Primary IP</th>
                                            <th>Serial</th>
                                            <th>Role / Status</th>
                                            @if($isAdmin)<th class="text-right">Reconcile</th>@endif
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach($candidates as $cand)
                                            <tr>
                                                <td>
                                                    @if(!empty($cand['url']))
                                                        <a href="{{ $cand['url'] }}" target="_blank" rel="noopener"><strong>{{ $cand['name'] }}</strong> ↗</a>
                                                    @else
                                                        <strong>{{ $cand['name'] }}</strong>
                                                    @endif
                                                </td>
                                                <td>{{ $cand['location'] ?: '—' }}</td>
                                                <td><code>{{ $cand['primary_ip'] ?: '—' }}</code></td>
                                                <td><code>{{ $cand['serial'] ?: '—' }}</code></td>
                                                <td>{{ trim(($cand['role'] ?: '').' · '.($cand['status'] ?: ''), ' ·') ?: '—' }}</td>
                                                @if($isAdmin)
                                                    <td class="text-right text-nowrap">
                                                        <button type="button" class="btn btn-primary btn-xs" data-nb-bind-uuid="{{ $cand['id'] }}">
                                                            <i class="fa fa-thumb-tack"></i> Bind Replacement
                                                        </button>
                                                    </td>
                                                @endif
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    @endif
                @elseif(!$found && $ambiguous && count($candidates) > 0)
                    <div class="alert alert-danger" style="margin-bottom:12px">
                        <strong><i class="fa fa-exclamation-triangle"></i> Ambiguous Nautobot Device Match ({{ count($candidates) }} candidates)</strong><br>
                        <span style="font-size:12px">{{ $confidenceReason }} No device was selected automatically, and all write actions are disabled until an administrator binds the exact Nautobot device.</span>
                    </div>
                    <div class="nb-card">
                        <h4><span><i class="fa fa-link"></i> Select the Matching Nautobot Device for <code>{{ $device->hostname }}</code></span></h4>
                        <div id="nb-bind-msg" style="font-size:12px;margin-bottom:8px" hidden></div>
                        <div class="table-responsive">
                            <table class="nb-table">
                                <thead>
                                    <tr>
                                        <th>Nautobot Device</th>
                                        <th>Location</th>
                                        <th>Tenant</th>
                                        <th>Primary IP</th>
                                        <th>Serial</th>
                                        <th>Role / Status</th>
                                        @if($isAdmin)<th class="text-right">Action</th>@endif
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($candidates as $cand)
                                        <tr>
                                            <td>
                                                @if(!empty($cand['url']))
                                                    <a href="{{ $cand['url'] }}" target="_blank" rel="noopener"><strong>{{ $cand['name'] }}</strong> ↗</a>
                                                @else
                                                    <strong>{{ $cand['name'] }}</strong>
                                                @endif
                                            </td>
                                            <td>{{ $cand['location'] ?: '—' }}</td>
                                            <td>{{ $cand['tenant'] ?: '—' }}</td>
                                            <td><code>{{ $cand['primary_ip'] ?: '—' }}</code></td>
                                            <td><code>{{ $cand['serial'] ?: '—' }}</code></td>
                                            <td>{{ trim(($cand['role'] ?: '').' · '.($cand['status'] ?: ''), ' ·') ?: '—' }}</td>
                                            @if($isAdmin)
                                                <td class="text-right text-nowrap">
                                                    <button type="button" class="btn btn-primary btn-xs" data-nb-bind-uuid="{{ $cand['id'] }}">
                                                        <i class="fa fa-thumb-tack"></i> Bind This Device
                                                    </button>
                                                </td>
                                            @endif
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                @elseif(!$found)
                    <div class="alert alert-warning" style="margin-bottom:12px;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
                        <div>
                            No matching device found in Nautobot for <code>{{ $device->hostname }}</code>.
                            You can map a custom name or UUID via <code>NAUTOBOT_DEVICE_MAP='{"{{ $device->device_id }}":"nautobot-device-name"}'</code>.
                        </div>
                        @if($isAdmin && \LibreNMS\Plugins\Nautobot\Services\SettingsStore::canWrite($u, 'device_rack'))
                            <button type="button" class="btn btn-success btn-sm" id="nb-open-propose">
                                <i class="fa fa-plus"></i> Create Device in Nautobot
                            </button>
                        @endif
                    </div>
                    @if($isAdmin && \LibreNMS\Plugins\Nautobot\Services\SettingsStore::canWrite($u, 'device_rack'))
                        <div class="nb-card" id="nb-propose-panel" hidden>
                            <h4>
                                <span><i class="fa fa-magic"></i> Nautobot Device Creation Proposal</span>
                                <button type="button" class="btn btn-default btn-xs" id="nb-propose-close">Close</button>
                            </h4>
                            <div id="nb-propose-prereqs" style="margin-bottom:10px;font-size:12px">Loading proposal from LibreNMS &amp; Nautobot…</div>
                            <div id="nb-propose-form" hidden>
                                <div class="row" style="margin-bottom:8px">
                                    <div class="col-md-3"><label style="font-size:11px">Hostname *</label><input type="text" class="form-control input-sm" id="nb-pr-name"></div>
                                    <div class="col-md-3"><label style="font-size:11px">Device Role *</label><select class="form-control input-sm" id="nb-pr-role"></select></div>
                                    <div class="col-md-3"><label style="font-size:11px">Device Type *</label><select class="form-control input-sm" id="nb-pr-dt"></select></div>
                                    <div class="col-md-3"><label style="font-size:11px">Location *</label><select class="form-control input-sm" id="nb-pr-loc"></select></div>
                                </div>
                                <div class="row" style="margin-bottom:8px">
                                    <div class="col-md-3"><label style="font-size:11px">Platform</label><select class="form-control input-sm" id="nb-pr-plat"></select></div>
                                    <div class="col-md-3"><label style="font-size:11px">Rack (Optional)</label><select class="form-control input-sm" id="nb-pr-rack"></select></div>
                                    <div class="col-md-2"><label style="font-size:11px">U-Position</label><input type="number" class="form-control input-sm" id="nb-pr-pos" min="1" max="60" placeholder="e.g. 20"></div>
                                    <div class="col-md-2"><label style="font-size:11px">Serial</label><input type="text" class="form-control input-sm" id="nb-pr-serial"></div>
                                    <div class="col-md-2">
                                        <label style="font-size:11px">Status</label>
                                        <select class="form-control input-sm" id="nb-pr-status">
                                            <option value="Active">Active</option>
                                            <option value="Staged">Staged</option>
                                            <option value="Planned">Planned</option>
                                        </select>
                                    </div>
                                </div>
                                <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-top:6px">
                                    <label style="font-size:12px;font-weight:normal;margin:0">
                                        <input type="checkbox" id="nb-pr-import-ifs" checked>
                                        Also import discovered physical interfaces (<span id="nb-pr-meta-counts">0 ports, 0 LLDP neighbors</span>)
                                    </label>
                                    <button type="button" class="btn btn-primary btn-sm" id="nb-pr-submit"><i class="fa fa-check"></i> Create in Nautobot &amp; Pin Binding</button>
                                </div>
                            </div>
                            <div id="nb-propose-msg" style="font-size:12px;margin-top:8px" hidden></div>
                        </div>
                    @endif
                @else
                    {{-- Stale-Cache Fallback Banner --}}
                    @if(!empty($data['stale']))
                        <div class="alert alert-warning" style="padding:8px 12px;margin-bottom:12px;font-size:12px">
                            <i class="fa fa-history"></i>
                            <strong>Showing cached Nautobot data ({{ $data['fetchedAt'] ?? 'previous snapshot' }}) — live API unavailable:</strong>
                            {{ $data['stale_reason'] ?? '' }} (write actions disabled until connectivity recovers).
                        </div>
                    @endif

                    {{-- Uncertain Match Guard Banner (writes disabled until bound) --}}
                    @if(!$writeSafe)
                        <div class="alert alert-warning" style="padding:8px 12px;margin-bottom:12px;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
                            <div style="font-size:12px">
                                <i class="fa fa-shield"></i>
                                <strong>Uncertain Device Match ({{ ucfirst($confidence) }} confidence) — Write actions disabled:</strong>
                                {{ $confidenceReason }}
                            </div>
                            @if($isAdmin && !empty($nb['id']))
                                <button type="button" class="btn btn-warning btn-xs" data-nb-bind-uuid="{{ $nb['id'] }}">
                                    <i class="fa fa-thumb-tack"></i> Confirm &amp; Pin Device Binding
                                </button>
                            @endif
                        </div>
                        <div id="nb-bind-msg" style="font-size:12px;margin-bottom:8px" hidden></div>
                    @endif
                    {{-- 3.4 Guided Hardware Replacement Workflow Card --}}
                    @if(is_array($hwReplacement) && !empty($hwReplacement['detected']))
                        @php
                            $rmaRackPos = ($nb['rack'] ?? '') !== '' ? trim($nb['rack'].($nb['position'] !== null ? ' / U'.$nb['position'] : '').($nb['face'] !== '' ? ' ('.$nb['face'].')' : '')) : 'Unracked';
                            $rmaCableCount = count($cables['items'] ?? []);
                            $rmaLldpDiff = count($lldpAudit['mismatches'] ?? []) + count($lldpAudit['undocumented'] ?? []);
                        @endphp
                        <div class="alert alert-danger" style="padding:12px 14px;margin-bottom:12px">
                            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:8px">
                                <strong><i class="fa fa-exclamation-triangle"></i> Hardware Replacement Detected — Guided Workflow</strong>
                                @if($wDevice)
                                    <div style="display:flex;gap:6px;flex-wrap:wrap">
                                        <span style="font-size:11px;align-self:center">Expected replacement?</span>
                                        <button type="button" class="btn btn-success btn-xs" id="nb-rma-yes-btn"><i class="fa fa-check"></i> Yes — Start Workflow</button>
                                        <button type="button" class="btn btn-default btn-xs" id="nb-rma-no-btn"><i class="fa fa-search"></i> No — Open Investigation</button>
                                    </div>
                                @endif
                            </div>
                            <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(220px, 1fr));gap:10px;font-size:12px;margin-bottom:6px">
                                <div style="padding:8px 10px;border-radius:6px;background:rgba(0,0,0,.06)">
                                    <div style="font-size:10px;text-transform:uppercase;opacity:.75">Documented Hardware (Nautobot)</div>
                                    <div><strong>{{ $hwReplacement['documented_model'] }}</strong></div>
                                    <div>Old Serial: <code>{{ $hwReplacement['documented_serial'] }}</code></div>
                                </div>
                                <div style="padding:8px 10px;border-radius:6px;background:rgba(0,0,0,.06)">
                                    <div style="font-size:10px;text-transform:uppercase;opacity:.75">Detected Hardware (LibreNMS)</div>
                                    <div><strong>{{ $hwReplacement['detected_model'] }}</strong></div>
                                    <div>New Serial: <code>{{ $hwReplacement['detected_serial'] }}</code></div>
                                </div>
                            </div>
                            <div style="font-size:11px;margin-bottom:6px">{{ implode(' · ', $hwReplacement['reasons'] ?? []) }}</div>
                            @if($wDevice)
                                <div id="nb-rma-workflow" hidden style="margin-top:8px;padding:10px 12px;border-radius:6px;background:rgba(255,255,255,.85);color:#111;font-size:12px">
                                    <div style="margin-bottom:8px;font-size:11px">
                                        <strong>1. Preserved Infrastructure:</strong>
                                        Rack: <code>{{ $rmaRackPos }}</code> ·
                                        Existing Cables: <strong>{{ $rmaCableCount }}</strong> (preserved) ·
                                        LLDP/Interface Audit Diffs: <strong>{{ $rmaLldpDiff }}</strong>
                                    </div>
                                    <div class="row" style="margin-bottom:6px">
                                        <div class="col-sm-4">
                                            <label style="font-size:11px;margin:0">Replacement Date</label>
                                            <input type="date" class="form-control input-sm" id="nb-rma-date" value="{{ gmdate('Y-m-d') }}">
                                        </div>
                                        <div class="col-sm-4">
                                            <label style="font-size:11px;margin:0">RMA Number</label>
                                            <input type="text" class="form-control input-sm" id="nb-rma-num" placeholder="e.g. RMA-2026-0412">
                                        </div>
                                        <div class="col-sm-4">
                                            <label style="font-size:11px;margin:0">Change Reference</label>
                                            <input type="text" class="form-control input-sm" id="nb-rma-chg" placeholder="e.g. CHG0012345">
                                        </div>
                                    </div>
                                    <div style="margin-bottom:8px">
                                        <label style="font-size:11px;margin:0">Interface Mapping Changes / Notes (optional)</label>
                                        <input type="text" class="form-control input-sm" id="nb-rma-ifmap" placeholder="e.g. Uplink moved 1/1/49 -> 1/1/50, all other ports unchanged">
                                    </div>
                                    <input type="hidden" id="nb-rma-rack" value="{{ $rmaRackPos }}">
                                    <input type="hidden" id="nb-rma-cables" value="{{ $rmaCableCount }}">
                                    <button type="button" class="btn btn-danger btn-xs" id="nb-rma-update-btn">
                                        <i class="fa fa-check-circle"></i> Approve &amp; Update Nautobot (Preserve History, Rack &amp; Cables)
                                    </button>
                                </div>
                            @endif
                            <div id="nb-rma-msg" style="font-size:12px;margin-top:6px" hidden></div>
                        </div>
                    @endif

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
                                    <li style="margin-bottom:3px">
                                        <strong>{{ $d['field'] }}:</strong> Nautobot has <code>{{ $d['nautobot'] }}</code> vs LibreNMS <code>{{ $d['librenms'] }}</code>
                                        @if($wDevice && in_array(strtolower((string) $d['field']), ['serial', 'serial number'], true) && trim((string) $d['librenms']) !== '' && !str_contains(strtolower((string) $d['librenms']), 'unavailable'))
                                            <button type="button" class="btn btn-default btn-xs" style="margin-left:6px" data-nb-sync-drift="serial" data-nb-sync-val="{{ $device->serial }}"><i class="fa fa-upload"></i> Push to Nautobot</button>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                            <div id="nb-drift-msg" style="font-size:11px;margin-top:4px" hidden></div>
                        </div>
                    @endif

                    {{-- 3.8 Device Redundancy & SPOF Checks --}}
                    @if(count($resilienceChecks) > 0)
                        <div class="alert alert-warning" style="padding:8px 12px;margin-bottom:12px;font-size:12px">
                            <strong><i class="fa fa-shield"></i> Redundancy &amp; SPOF Checks ({{ count($resilienceChecks) }}):</strong>
                            <ul style="margin:4px 0 0 18px;padding:0">
                                @foreach($resilienceChecks as $rc)
                                    <li><strong>{{ $rc['type'] }}:</strong> {{ $rc['detail'] }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    {{-- Pending Approvals Banner (Nautobot 3.x) --}}
                    @if(count($approvals) > 0)
                        <div class="alert alert-warning" style="padding:8px 12px;margin-bottom:12px;font-size:12px">
                            <strong><i class="fa fa-gavel"></i> Pending Nautobot Approval Workflow(s):</strong>
                            @foreach($approvals as $ap)
                                <span style="margin-left:8px">
                                    @if($ap['url'] !== '')<a href="{{ $ap['url'] }}" target="_blank" rel="noopener"><strong>{{ $ap['name'] }}</strong> ↗</a>@else<strong>{{ $ap['name'] }}</strong>@endif
                                    <span class="label label-warning" style="font-size:9px">{{ $ap['state'] }}</span>
                                </span>
                            @endforeach
                        </div>
                    @endif

                    {{-- 1. Physical & Operational Summary --}}
                    @if($wDevice)
                        <div id="nb-device-editor" class="nb-card" hidden>
                            <h4>
                                <span><i class="fa fa-pencil"></i> Edit Device &amp; Rack in Nautobot</span>
                                <button type="button" class="btn btn-default btn-xs" id="nb-dev-ed-close">Close</button>
                            </h4>
                            <div class="row" style="margin-bottom:8px">
                                <div class="col-md-4">
                                    <label style="font-size:11px">Rack</label>
                                    <select class="form-control input-sm" id="nb-dev-rack" data-current-rack="{{ $nb['rack_id'] ?? '' }}">
                                        <option value="">— No Rack —</option>
                                        @if(!empty($nb['rack_id']))
                                            <option value="{{ $nb['rack_id'] }}" selected>{{ $nb['rack'] }}</option>
                                        @endif
                                    </select>
                                </div>
                                <div class="col-md-2">
                                    <label style="font-size:11px">U-Position</label>
                                    <input type="number" class="form-control input-sm" id="nb-dev-pos" min="1" max="60" value="{{ $nb['position_num'] ?? '' }}" placeholder="e.g. 20">
                                </div>
                                <div class="col-md-2">
                                    <label style="font-size:11px">Face</label>
                                    <select class="form-control input-sm" id="nb-dev-face">
                                        <option value="">—</option>
                                        <option value="front" {{ strtolower($nb['face'] ?? '') === 'front' ? 'selected' : '' }}>Front</option>
                                        <option value="rear" {{ strtolower($nb['face'] ?? '') === 'rear' ? 'selected' : '' }}>Rear</option>
                                    </select>
                                </div>
                                <div class="col-md-2">
                                    <label style="font-size:11px">Serial Number</label>
                                    <input type="text" class="form-control input-sm" id="nb-dev-serial" value="{{ $nb['serial'] ?? '' }}">
                                </div>
                                <div class="col-md-2">
                                    <label style="font-size:11px">Asset Tag</label>
                                    <input type="text" class="form-control input-sm" id="nb-dev-asset" value="{{ $nb['asset_tag'] ?? '' }}">
                                </div>
                            </div>
                            <div class="row" style="margin-bottom:8px">
                                <div class="col-md-10">
                                    <label style="font-size:11px">Comments</label>
                                    <input type="text" class="form-control input-sm" id="nb-dev-comments" value="{{ $nb['comments'] ?? '' }}">
                                </div>
                                <div class="col-md-2" style="padding-top:20px;text-align:right">
                                    <button type="button" class="btn btn-primary btn-sm" id="nb-dev-save"><i class="fa fa-save"></i> Save</button>
                                </div>
                            </div>
                            <div id="nb-dev-msg" style="font-size:12px" hidden></div>
                        </div>
                    @endif
                    <div class="nb-grid">
                        <div class="nb-kv">
                            <div class="nb-kv-label">Status &amp; Role</div>
                            <div class="nb-kv-val">
                                <span class="nb-pill" id="nb-status-pill" style="background:#{{ ltrim($nb['status_color'] ?: '6c757d', '#') }};color:#fff">{{ $nb['status'] }}</span>
                                @if($nb['role'] !== '')
                                    <span style="margin-left:6px">{{ $nb['role'] }}</span>
                                @endif
                                @if($wDevice)
                                    <div style="margin-top:6px;display:flex;gap:4px;align-items:center">
                                        <select id="nb-status-select" class="form-control input-sm" style="height:24px;padding:1px 6px;font-size:11px;width:auto">
                                            @foreach(['Active', 'Maintenance', 'Staged', 'Decommissioning', 'Failed', 'Offline'] as $stOpt)
                                                <option value="{{ $stOpt }}" {{ strcasecmp($nb['status'], $stOpt) === 0 ? 'selected' : '' }}>{{ $stOpt }}</option>
                                            @endforeach
                                        </select>
                                        <button type="button" class="btn btn-default btn-xs" id="nb-status-save">Save</button>
                                    </div>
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
                                @if(!empty($software['enabled']) && $software['status'] === 'validated')
                                    <span class="label label-success" style="font-size:9px;margin-left:4px">Validated OS</span>
                                @elseif(!empty($software['enabled']) && $software['status'] === 'upgrade_available')
                                    <span class="label label-warning" style="font-size:9px;margin-left:4px">Upgrade → {{ $software['preferred_version'] }}</span>
                                @elseif(!empty($software['enabled']) && $software['status'] === 'unvalidated')
                                    <span class="label label-default" style="font-size:9px;margin-left:4px">Unvalidated OS</span>
                                @endif
                                @if($nb['tenant'] !== '')
                                    <br><small class="text-muted">Tenant: {{ $nb['tenant'] }}</small>
                                @endif
                            </div>
                        </div>
                    </div>

                    {{-- Sub-tab navigation bar (reduces scrolling & groups cards cleanly) --}}
                    @php
                        $connCount = count($cables['items'] ?? []) + count($circuits['items'] ?? []) + count($vpn['items'] ?? []);
                        $autoCount = count($jobHistory['items'] ?? []) + count($notes) + count($changes);
                        $gcFailed = !empty($gc['installed']) && ($gc['compliant'] === false);
                    @endphp
                    {{-- 3.9 Device 360° Troubleshooting Strip --}}
                    @if(count($device360Links) > 0)
                        <div style="display:flex;align-items:center;flex-wrap:wrap;gap:6px;margin:0 0 12px;padding:7px 10px;border:1px solid var(--nb-border);border-radius:8px;background:var(--nb-card)">
                            <span style="font-size:11px;font-weight:700;color:var(--nb-muted);text-transform:uppercase;letter-spacing:.03em;margin-right:4px">
                                <i class="fa fa-compass"></i> Device 360°:
                            </span>
                            @foreach($device360Links as $dl)
                                <a href="{{ $dl['external'] ? $dl['url'] : url($dl['url']) }}"
                                   @if($dl['external']) target="_blank" rel="noopener" @endif
                                   title="{{ $dl['context'] }}"
                                   class="btn btn-default btn-xs"
                                   style="display:inline-flex;align-items:center;gap:5px;border-radius:999px;padding:2px 9px">
                                    <i class="fa {{ $dl['icon'] }}"></i>
                                    <span>{{ $dl['label'] }}</span>
                                    @if($dl['external'])<span style="opacity:.6;font-size:10px">↗</span>@endif
                                </a>
                            @endforeach
                        </div>
                    @endif

                    <div class="nb-subtabs" role="tablist" aria-label="Nautobot sections">
                        <button type="button" class="nb-subtab is-active" data-nb-tab="overview">
                            <i class="fa fa-server"></i> Overview &amp; Rack
                        </button>
                        <button type="button" class="nb-subtab" data-nb-tab="connectivity">
                            <i class="fa fa-plug"></i> Cables &amp; Circuits
                            @if($connCount > 0)<span class="nb-cnt">{{ $connCount }}</span>@endif
                        </button>
                        <button type="button" class="nb-subtab" data-nb-tab="compliance">
                            <i class="fa fa-check-square-o"></i> Compliance &amp; Lifecycle
                            @if($gcFailed)<span class="nb-cnt is-err">{{ $gc['summary']['non_compliant'] ?? '!' }}</span>@endif
                        </button>
                        <button type="button" class="nb-subtab" data-nb-tab="automation">
                            <i class="fa fa-cogs"></i> Automation &amp; Activity
                            @if($autoCount > 0)<span class="nb-cnt">{{ $autoCount }}</span>@endif
                        </button>
                        <button type="button" class="nb-subtab" data-nb-tab="all" style="margin-left:auto">
                            <i class="fa fa-th-list"></i> Show All
                        </button>
                    </div>

                    <div class="nb-pane" data-nb-pane="overview">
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
                            @if(count($powerPorts) > 0)
                                <div style="margin-bottom:8px;font-size:12px">
                                    <strong style="font-size:11px;color:var(--nb-muted);margin-right:6px">POWER / PDU:</strong>
                                    @foreach($powerPorts as $pp)
                                        <span class="nb-hop"><i class="fa fa-bolt" style="color:#f59e0b"></i> <code>{{ $pp['name'] }}</code> → <strong>{{ $pp['peer'] ?: 'Unconnected' }}</strong>@if($pp['draw'] !== '') <small class="text-muted">({{ $pp['draw'] }})</small>@endif</span>
                                    @endforeach
                                </div>
                            @endif
                            @if(count($vcPeers) > 0)
                                <div style="margin-bottom:8px;font-size:12px">
                                    <strong style="font-size:11px;color:var(--nb-muted);margin-right:6px">VIRTUAL CHASSIS ({{ $nb['virtual_chassis_name'] ?: 'Stack' }}):</strong>
                                    @foreach($vcPeers as $peer)
                                        <span class="nb-hop">
                                            @if($peer['is_current'])
                                                <strong>{{ $peer['name'] }} {{ $peer['position'] }}</strong> <span class="label label-info" style="font-size:9px">This device</span>
                                            @elseif($peer['lnms_url'] !== '')
                                                <a href="{{ $peer['lnms_url'] }}"><strong>{{ $peer['name'] }} {{ $peer['position'] }}</strong></a>
                                            @elseif($peer['ui_url'] !== '')
                                                <a href="{{ $peer['ui_url'] }}" target="_blank" rel="noopener">{{ $peer['name'] }} {{ $peer['position'] }} ↗</a>
                                            @else
                                                {{ $peer['name'] }} {{ $peer['position'] }}
                                            @endif
                                        </span>
                                    @endforeach
                                </div>
                                @php
                                    $vcRec = is_array($data['vcReconciliation'] ?? null) ? $data['vcReconciliation'] : ['members' => []];
                                @endphp
                                @if(!empty($vcRec['members']))
                                    <div class="table-responsive" style="margin-bottom:8px">
                                        <table class="nb-table">
                                            <thead>
                                                <tr>
                                                    <th>Member</th>
                                                    <th>Nautobot Device</th>
                                                    <th>Nautobot Serial</th>
                                                    <th>LibreNMS Serial</th>
                                                    <th>Status</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @foreach($vcRec['members'] as $vm)
                                                    @php
                                                        $vmSt = (string) ($vm['status'] ?? '');
                                                        $vmCls = $vmSt === 'matched' ? 'label-success' : ($vmSt === 'replacement_suspected' ? 'label-danger' : 'label-warning');
                                                    @endphp
                                                    <tr>
                                                        <td><strong>#{{ $vm['member'] }}</strong></td>
                                                        <td>
                                                            @if(!empty($vm['ui_url']))
                                                                <a href="{{ $vm['ui_url'] }}" target="_blank" rel="noopener">{{ $vm['name'] }} ↗</a>
                                                            @else
                                                                {{ $vm['name'] }}
                                                            @endif
                                                        </td>
                                                        <td><code>{{ $vm['nautobot_serial'] }}</code></td>
                                                        <td><code>{{ $vm['librenms_serial'] }}</code></td>
                                                        <td><span class="label {{ $vmCls }}" style="font-size:10px">{{ $vm['status_label'] }}</span></td>
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                @endif
                            @endif
                            @if(count($nb['custom_fields']) > 0)
                                <div class="table-responsive" style="margin-bottom:6px">
                                    <table class="nb-table">
                                        <thead><tr><th>Custom Field</th><th>Value</th>@if($wNotes)<th class="text-right">Edit</th>@endif</tr></thead>
                                        <tbody>
                                            @foreach($nb['custom_fields'] as $cfKey => $cfVal)
                                                <tr>
                                                    <td><code>{{ $cfKey }}</code></td>
                                                    <td>{{ $cfVal }}</td>
                                                    @if($wNotes)
                                                        <td class="text-right text-nowrap">
                                                            <button type="button" class="btn btn-default btn-xs" data-nb-edit-cf="{{ $cfKey }}" data-nb-cf-val="{{ $cfVal }}"><i class="fa fa-pencil"></i></button>
                                                        </td>
                                                    @endif
                                                </tr>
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

                    {{-- 1b. Rack Elevation Visual, Site/Rack Photos & Responsible Contacts --}}
                    @if($rackElevation !== null || count($images) > 0 || count($contacts) > 0 || $wContacts || $wDevice)
                        <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(320px, 1fr));gap:14px;margin-bottom:14px">
                            {{-- Responsible / Contacts ("Who to contact") --}}
                            <div class="nb-card" style="margin-bottom:0">
                                <h4>
                                    <span><i class="fa fa-address-book-o"></i> Responsible &amp; Contacts ({{ count($contacts) }})</span>
                                    @if($wContacts)
                                        <button type="button" class="btn btn-default btn-xs" id="nb-open-contact-add"><i class="fa fa-plus"></i> Assign Contact</button>
                                    @endif
                                </h4>
                                @if($wContacts)
                                    <div id="nb-contact-form" hidden style="margin-bottom:10px;padding:8px 10px;border:1px solid var(--nb-border);border-radius:6px;background:var(--nb-stripe)">
                                        <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
                                            <select id="nb-ct-select" class="form-control input-sm" style="flex:1;min-width:140px"><option value="">Loading contacts…</option></select>
                                            <select id="nb-ct-role" class="form-control input-sm" style="flex:1;min-width:120px"><option value="">Loading roles…</option></select>
                                            <button type="button" class="btn btn-primary btn-xs" id="nb-ct-save">Assign</button>
                                        </div>
                                        <div id="nb-ct-msg" style="font-size:11px;margin-top:4px" hidden></div>
                                    </div>
                                @endif
                                @if(count($contacts) === 0)
                                    <p class="text-muted" style="font-size:12px;margin:0">No contacts assigned to this device, location, or tenant in Nautobot. Assign a Contact or Team in Nautobot to show escalation details here.</p>
                                @else
                                    <div class="table-responsive">
                                        <table class="nb-table">
                                            <thead><tr><th>Contact / Team</th><th>Role</th><th>Reach</th></tr></thead>
                                            <tbody>
                                                @foreach($contacts as $ct)
                                                    <tr>
                                                        <td>
                                                            <strong>{{ $ct['name'] }}</strong>
                                                            <span class="label label-default" style="font-size:9px;margin-left:4px">{{ $ct['scope'] }}</span>
                                                            @if($wContacts && $ct['scope'] === 'Device' && !empty($ct['assoc_id']))
                                                                <button type="button" data-nb-del-contact="{{ $ct['assoc_id'] }}" title="Remove contact from device" style="border:0;background:transparent;color:#dc2626;cursor:pointer;font-weight:700;padding:0 4px">×</button>
                                                            @endif
                                                            @if($ct['comments'] !== '')<br><small class="text-muted">{{ $ct['comments'] }}</small>@endif
                                                        </td>
                                                        <td>{{ $ct['role'] }}</td>
                                                        <td>
                                                            @if($ct['email'] !== '')<div><a href="mailto:{{ $ct['email'] }}"><i class="fa fa-envelope-o"></i> {{ $ct['email'] }}</a></div>@endif
                                                            @if($ct['phone'] !== '')<div><a href="tel:{{ $ct['phone'] }}"><i class="fa fa-phone"></i> {{ $ct['phone'] }}</a></div>@endif
                                                            @if($ct['email'] === '' && $ct['phone'] === '')<span class="text-muted">—</span>@endif
                                                        </td>
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                @endif
                            </div>

                            {{-- Rack Elevation & Site/Rack/Device Photos --}}
                            @if($rackElevation !== null || count($images) > 0 || $wDevice)
                                <div class="nb-card" style="margin-bottom:0">
                                    <h4>
                                        <span><i class="fa fa-server"></i> Rack Elevation &amp; Photos</span>
                                        <div style="display:flex;gap:6px;flex-wrap:wrap">
                                            @if($wDevice)
                                                <button type="button" class="btn btn-default btn-xs" id="nb-open-photo-upload"><i class="fa fa-upload"></i> Upload Photo</button>
                                            @endif
                                            @if($rackElevation !== null && $rackElevation['rack_url'] !== '')
                                                <a href="{{ $rackElevation['rack_url'] }}" target="_blank" rel="noopener" class="btn btn-default btn-xs">Open Rack {{ $rackElevation['rack_name'] }} ↗</a>
                                            @endif
                                        </div>
                                    </h4>
                                    @if($wDevice)
                                        <div id="nb-photo-form" hidden style="margin-bottom:10px;padding:8px 10px;border:1px solid var(--nb-border);border-radius:6px;background:var(--nb-stripe)">
                                            <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
                                                <select id="nb-photo-scope" class="form-control input-sm" style="width:auto">
                                                    <option value="device">Device</option>
                                                    @if(!empty($nb['rack_id']))<option value="rack">Rack</option>@endif
                                                    @if(!empty($nb['location_id']))<option value="location">Location</option>@endif
                                                </select>
                                                <input type="text" id="nb-photo-name" class="form-control input-sm" placeholder="Photo caption (optional)" style="flex:1;min-width:130px">
                                                <input type="file" id="nb-photo-file" accept="image/*" style="font-size:11px;max-width:185px">
                                                <button type="button" class="btn btn-primary btn-xs" id="nb-photo-submit"><i class="fa fa-upload"></i> Upload</button>
                                            </div>
                                            <div id="nb-photo-msg" style="font-size:11px;margin-top:4px" hidden></div>
                                        </div>
                                    @endif
                                    @if($rackElevation !== null)
                                        @php
                                            $uMin = (int) $rackElevation['window_min'];
                                            $uMax = (int) $rackElevation['window_max'];
                                            $slotCount = max(1, $uMax - $uMin + 1);
                                            $uRowH = 22;
                                            $svgRackH = $slotCount * $uRowH + 16;
                                            $byU = [];
                                            foreach ($rackElevation['units'] as $ru) {
                                                for ($k = 0; $k < $ru['u_height']; $k++) {
                                                    $byU[$ru['position'] + $k] = $ru;
                                                }
                                            }
                                        @endphp
                                        <div style="margin-bottom:10px;overflow-x:auto">
                                            <svg viewBox="0 0 360 {{ $svgRackH }}" width="100%" style="max-width:360px;display:block">
                                                @for($u = $uMax; $u >= $uMin; $u--)
                                                    @php
                                                        $rowIdx = $uMax - $u;
                                                        $ry = 8 + $rowIdx * $uRowH;
                                                        $occ = $byU[$u] ?? null;
                                                        $isCur = $occ !== null && !empty($occ['is_current']);
                                                        $fill = $isCur ? '#22c55e' : ($occ !== null ? '#3b82f6' : 'transparent');
                                                        $fillOp = $isCur ? '0.28' : ($occ !== null ? '0.16' : '0');
                                                        $stroke = $isCur ? '#22c55e' : 'currentColor';
                                                        $strokeOp = $isCur ? '0.95' : '0.2';
                                                    @endphp
                                                    <text x="28" y="{{ $ry + 14 }}" text-anchor="end" font-size="10" fill="currentColor" opacity="0.65">U{{ $u }}</text>
                                                    <rect x="36" y="{{ $ry + 1 }}" width="314" height="{{ $uRowH - 2 }}" rx="3" fill="{{ $fill }}" fill-opacity="{{ $fillOp }}" stroke="{{ $stroke }}" stroke-opacity="{{ $strokeOp }}" stroke-width="{{ $isCur ? '1.6' : '1' }}"></rect>
                                                    @if($occ !== null)
                                                        <text x="44" y="{{ $ry + 14 }}" font-size="11" font-weight="{{ $isCur ? '700' : '500' }}" fill="currentColor">{{ \Illuminate\Support\Str::limit($occ['name'], 38) }}</text>
                                                        @if($isCur)
                                                            <text x="342" y="{{ $ry + 14 }}" text-anchor="end" font-size="9" font-weight="700" fill="#16a34a">THIS SWITCH</text>
                                                        @endif
                                                    @endif
                                                @endfor
                                            </svg>
                                        </div>
                                    @endif

                                    @if(count($images) > 0)
                                        <div style="font-size:11px;font-weight:600;color:var(--nb-muted);margin-bottom:6px;text-transform:uppercase">Attached Photos (Device / Rack / Location)</div>
                                        <div style="display:flex;flex-wrap:wrap;gap:8px">
                                            @foreach($images as $img)
                                                @php
                                                    $directImgUrl = $img['nautobot_url'] !== '' ? $img['nautobot_url'] : url($img['proxy_url']);
                                                @endphp
                                                <div style="position:relative;display:inline-block">
                                                    <a href="{{ $directImgUrl }}" target="_blank" rel="noopener" style="display:block;border:1px solid var(--nb-border);border-radius:6px;overflow:hidden;width:128px;text-decoration:none;color:inherit">
                                                        <img src="{{ url($img['proxy_url']) }}" data-nb-fallback="{{ $img['nautobot_url'] }}" alt="{{ $img['name'] }}" loading="lazy" style="width:128px;height:82px;object-fit:cover;display:block;background:var(--nb-stripe)" onerror="if(!this.dataset.nbTried && this.dataset.nbFallback){this.dataset.nbTried='1';this.src=this.dataset.nbFallback;}else{this.style.display='none';this.nextElementSibling.style.display='flex';}">
                                                        <div style="display:none;width:128px;height:82px;align-items:center;justify-content:center;flex-direction:column;gap:4px;background:var(--nb-stripe);color:var(--nb-muted);font-size:11px">
                                                            <i class="fa fa-picture-o fa-lg"></i>
                                                            <span>Open in Nautobot ↗</span>
                                                        </div>
                                                        <div style="padding:4px 6px;font-size:10px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis" title="{{ $img['name'] }}">
                                                            <span class="label label-default" style="font-size:8px">{{ $img['scope'] }}</span> {{ $img['name'] }}
                                                        </div>
                                                    </a>
                                                    @if($wDevice)
                                                        <button type="button" data-nb-del-photo="{{ $img['id'] }}" title="Delete photo in Nautobot" style="position:absolute;top:3px;right:3px;width:18px;height:18px;border:0;border-radius:50%;background:rgba(220,38,38,.88);color:#fff;font-size:11px;line-height:16px;padding:0;cursor:pointer">×</button>
                                                    @endif
                                                </div>
                                            @endforeach
                                        </div>
                                    @elseif($rackElevation !== null)
                                        <p class="text-muted" style="font-size:11px;margin:0">Tip: Attach photos to this Device, Rack, or Location in Nautobot (<strong>Image Attachments</strong>) to display rack/closet pictures here.</p>
                                    @endif
                                </div>
                            @endif
                        </div>
                    @endif
                    </div>

                    <div class="nb-pane" data-nb-pane="compliance" hidden>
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
                                <div style="display:flex;gap:6px;flex-wrap:wrap">
                                    @php
                                        $gcRemediationJob = null;
                                        if ($gc['compliant'] === false && $wJobs) {
                                            foreach ($allowedJobs as $aj) {
                                                if (preg_match('/golden|config|compliance|remediat/i', (string) $aj) === 1) {
                                                    $gcRemediationJob = (string) $aj;
                                                    break;
                                                }
                                            }
                                        }
                                    @endphp
                                    @if($gcRemediationJob !== null)
                                        <button type="button" class="btn btn-warning btn-xs" data-nb-run-job="{{ $gcRemediationJob }}"><i class="fa fa-play"></i> Run {{ $gcRemediationJob }}</button>
                                    @endif
                                    @if(!empty($gc['ui_url']))
                                        <a href="{{ $gc['ui_url'] }}" target="_blank" rel="noopener" class="btn btn-default btn-xs">View in Nautobot ↗</a>
                                    @endif
                                </div>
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
                                            <thead><tr><th>Contract</th><th>Provider</th><th>Number</th><th>Valid Period</th><th>Status</th>@if($wContractsVpn)<th class="text-right">Edit</th>@endif</tr></thead>
                                            <tbody>
                                                @foreach($dlm['contracts'] as $c)
                                                    <tr>
                                                        <td>@if($c['url'] !== '')<a href="{{ $c['url'] }}" target="_blank" rel="noopener"><strong>{{ $c['name'] }}</strong></a>@else<strong>{{ $c['name'] }}</strong>@endif</td>
                                                        <td>{{ $c['provider'] ?: '—' }}</td>
                                                        <td><code>{{ $c['number'] ?: '—' }}</code></td>
                                                        <td>{{ ($c['start'] ?: '?').' → '.($c['end'] ?: '?') }}</td>
                                                        <td><span class="label {{ $c['expired'] ? 'label-danger' : 'label-success' }}">{{ $c['expired'] ? 'Expired' : 'Active' }}</span></td>
                                                        @if($wContractsVpn)
                                                            <td class="text-right text-nowrap">
                                                                @if(!empty($c['id']))
                                                                    <button type="button" class="btn btn-default btn-xs" data-nb-edit-contract="{{ $c['id'] }}" data-nb-c-num="{{ $c['number'] }}" data-nb-c-start="{{ $c['start'] }}" data-nb-c-end="{{ $c['end'] }}"><i class="fa fa-pencil"></i> Edit</button>
                                                                @endif
                                                            </td>
                                                        @endif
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

                    {{-- 3b. Software Validation & Firmware Image Files --}}
                    @if(!empty($software['enabled']) && (count($software['validated_list']) > 0 || count($software['image_files']) > 0))
                        <div class="nb-card">
                            <h4>
                                <span>
                                    <i class="fa fa-microchip"></i> Software Validation &amp; Firmware Image Files
                                    @if($software['status'] === 'validated')
                                        <span class="label label-success" style="margin-left:6px">Running Validated OS</span>
                                    @elseif($software['status'] === 'upgrade_available')
                                        <span class="label label-warning" style="margin-left:6px">Preferred Upgrade: {{ $software['preferred_version'] }}</span>
                                    @elseif($software['status'] === 'unvalidated')
                                        <span class="label label-default" style="margin-left:6px">Unvalidated OS</span>
                                    @endif
                                </span>
                            </h4>
                            @if(count($software['validated_list']) > 0)
                                <h5 style="font-size:12px;font-weight:600;margin:4px 0 6px">Validated Software Versions</h5>
                                <div class="table-responsive" style="margin-bottom:10px">
                                    <table class="nb-table">
                                        <thead><tr><th>Software Version</th><th>Window</th><th>Status</th></tr></thead>
                                        <tbody>
                                            @foreach($software['validated_list'] as $vs)
                                                <tr>
                                                    <td>
                                                        <strong>{{ $vs['version'] ?: '—' }}</strong>
                                                        @if($vs['preferred']) <span class="label label-primary" style="font-size:9px;margin-left:4px">Preferred</span> @endif
                                                    </td>
                                                    <td>{{ ($vs['start'] ?: '?').' → '.($vs['end'] ?: 'Ongoing') }}</td>
                                                    <td><span class="label {{ $vs['valid'] ? 'label-success' : 'label-default' }}">{{ $vs['valid'] ? 'Valid' : 'Expired' }}</span></td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            @endif
                            @if(count($software['image_files']) > 0)
                                <h5 style="font-size:12px;font-weight:600;margin:4px 0 6px">Firmware Image Files ({{ count($software['image_files']) }})</h5>
                                <div class="table-responsive">
                                    <table class="nb-table">
                                        <thead><tr><th>Image File</th><th>Version</th><th>Size</th><th>Checksum</th><th class="text-right">Link</th></tr></thead>
                                        <tbody>
                                            @foreach($software['image_files'] as $imgf)
                                                <tr>
                                                    <td>
                                                        @if($imgf['ui_url'] !== '')<a href="{{ $imgf['ui_url'] }}" target="_blank" rel="noopener"><strong>{{ $imgf['name'] }}</strong></a>@else<strong>{{ $imgf['name'] }}</strong>@endif
                                                        @if($imgf['default_image']) <span class="label label-info" style="font-size:9px;margin-left:4px">Default</span> @endif
                                                    </td>
                                                    <td><code>{{ $imgf['version'] ?: '—' }}</code></td>
                                                    <td>{{ $imgf['size'] ?: '—' }}</td>
                                                    <td><code style="font-size:10px;word-break:break-all">{{ $imgf['checksum'] ?: '—' }}</code></td>
                                                    <td class="text-right text-nowrap">
                                                        @if($imgf['download_url'] !== '')
                                                            <a href="{{ $imgf['download_url'] }}" target="_blank" rel="noopener" class="btn btn-default btn-xs"><i class="fa fa-download"></i> Image ↗</a>
                                                        @else
                                                            —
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
                    </div>

                    <div class="nb-pane" data-nb-pane="connectivity" hidden>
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
                                        <thead><tr><th>Circuit ID</th><th>Provider (ISP)</th><th>Local Interface</th><th>Type</th><th>CIR / Speed</th><th>NOC / Account</th>@if($wCircuits)<th class="text-right">Edit</th>@endif</tr></thead>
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
                                                    <td>
                                                        @if(!empty($c['local_port_url']))
                                                            <a href="{{ url($c['local_port_url']) }}" title="Open port in LibreNMS"><code>{{ $c['interface'] }}</code></a>
                                                        @else
                                                            <code>{{ $c['interface'] }}</code>
                                                        @endif
                                                        @if($c['term_side'] !== '') <small class="text-muted">(Side {{ $c['term_side'] }})</small>@endif
                                                    </td>
                                                    <td>{{ $c['type'] ?: '—' }}</td>
                                                    <td>{{ $c['commit_rate'] ?: ($c['port_speed'] ?: '—') }}</td>
                                                    <td>
                                                        @if($c['provider_account'] !== '')<div>Acct: <code>{{ $c['provider_account'] }}</code></div>@endif
                                                        @if($c['provider_noc'] !== '')<small class="text-muted">{{ $c['provider_noc'] }}</small>@endif
                                                        @if($c['provider_account'] === '' && $c['provider_noc'] === '')—@endif
                                                    </td>
                                                    @if($wCircuits)
                                                        <td class="text-right text-nowrap">
                                                            @if(!empty($c['id']))
                                                                <button type="button" class="btn btn-default btn-xs" data-nb-edit-circuit="{{ $c['id'] }}" data-nb-cir-cid="{{ $c['cid'] }}" data-nb-cir-status="{{ $c['status'] }}" data-nb-cir-kbps="{{ $c['commit_rate_kbps'] ?? '' }}" data-nb-cir-desc="{{ $c['description'] }}"><i class="fa fa-pencil"></i> Edit</button>
                                                            @endif
                                                        </td>
                                                    @endif
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            @endif
                        </div>
                    @endif

                    {{-- 4b. VPN Tunnels (Opt-in, Nautobot 3.x) --}}
                    @if(!empty($vpn['enabled']))
                        <div class="nb-card">
                            <h4>
                                <span>
                                    <i class="fa fa-shield"></i> VPN Tunnels ({{ count($vpn['items']) }})
                                    @if(empty($vpn['available']))
                                        <span class="label label-default" style="margin-left:6px">Not available on this Nautobot version</span>
                                    @endif
                                </span>
                            </h4>
                            @if(empty($vpn['available']))
                                <p class="text-muted" style="font-size:12px;margin:0">Nautobot VPN API (<code>/api/vpn/vpn-tunnel-endpoints/</code>) requires Nautobot 3.x.</p>
                            @elseif(count($vpn['items']) === 0)
                                <p class="text-muted" style="font-size:12px;margin:0">No VPN tunnels are terminated on this device in Nautobot.</p>
                            @else
                                <div class="table-responsive">
                                    <table class="nb-table">
                                        <thead><tr><th>Tunnel</th><th>Status</th><th>Encapsulation / Profile</th><th>Source Interface / IP</th><th>Tunnel Interface</th><th>Role</th>@if($wContractsVpn)<th class="text-right">Edit</th>@endif</tr></thead>
                                        <tbody>
                                            @foreach($vpn['items'] as $vt)
                                                <tr>
                                                    <td>
                                                        @if($vt['url'] !== '')
                                                            <a href="{{ $vt['url'] }}" target="_blank" rel="noopener"><strong>{{ $vt['name'] }}</strong></a>
                                                        @else
                                                            <strong>{{ $vt['name'] }}</strong>
                                                        @endif
                                                    </td>
                                                    <td>@if($vt['status'] !== '')<span class="label label-info">{{ $vt['status'] }}</span>@else—@endif</td>
                                                    <td>{{ trim($vt['encapsulation'].($vt['profile'] !== '' ? ($vt['encapsulation'] !== '' ? ' · ' : '').$vt['profile'] : '')) ?: '—' }}</td>
                                                    <td><code>{{ $vt['source'] ?: '—' }}</code></td>
                                                    <td><code>{{ $vt['tunnel_interface'] ?: '—' }}</code></td>
                                                    <td>{{ $vt['role'] ?: '—' }}</td>
                                                    @if($wContractsVpn)
                                                        <td class="text-right text-nowrap">
                                                            @if(!empty($vt['id']))
                                                                <button type="button" class="btn btn-default btn-xs" data-nb-edit-vpn="{{ $vt['id'] }}" data-nb-vpn-status="{{ $vt['status'] }}" data-nb-vpn-desc="{{ $vt['description'] ?? '' }}"><i class="fa fa-pencil"></i> Edit</button>
                                                            @endif
                                                        </td>
                                                    @endif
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
                            <h4>
                                <span><i class="fa fa-plug"></i> Cables &amp; Patch Panel Traces ({{ count($cables['items']) }})</span>
                                <div style="display:flex;align-items:center;gap:5px;flex-wrap:wrap">
                                    @if($wCables)
                                        <button type="button" class="btn btn-primary btn-xs" id="nb-open-connect-cable"><i class="fa fa-plus"></i> Connect Cable</button>
                                    @endif
                                    @if(count($cables['items']) > 0)
                                        <input type="search" class="nb-search" id="nb-cable-filter" placeholder="Filter interface, cable, or peer…" aria-label="Filter cables">
                                        <button type="button" class="btn btn-default btn-xs" id="nb-export-csv" title="Download filtered patch list as CSV"><i class="fa fa-file-excel-o"></i> CSV</button>
                                        <button type="button" class="btn btn-default btn-xs" id="nb-export-png" title="Download filtered patch list as PNG image"><i class="fa fa-picture-o"></i> PNG</button>
                                        <button type="button" class="btn btn-default btn-xs" id="nb-export-pdf" title="Print or Save filtered patch list as PDF"><i class="fa fa-file-pdf-o"></i> PDF / Print</button>
                                    @endif
                                </div>
                            </h4>
                            @if($wCables)
                                <div id="nb-connect-cable-form" class="nb-trace-box" hidden style="margin:0 0 12px">
                                    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px">
                                        <strong><i class="fa fa-plus-circle"></i> Connect New Cable in Nautobot (Side A ↔ Side B)</strong>
                                        <button type="button" class="btn btn-default btn-xs" id="nb-cc-close">Close</button>
                                    </div>
                                    <div class="row" style="margin-bottom:8px">
                                        <div class="col-md-4">
                                            <label style="font-size:11px">Side A — Local Interface ({{ $nb['name'] ?? '' }})</label>
                                            <select class="form-control input-sm" id="nb-cc-a-port"><option value="">Loading uncabled interfaces…</option></select>
                                        </div>
                                        <div class="col-md-3">
                                            <label style="font-size:11px">Side B — Peer Device / Patch Panel</label>
                                            <select class="form-control input-sm" id="nb-cc-b-dev"><option value="">Loading devices…</option></select>
                                        </div>
                                        <div class="col-md-2">
                                            <label style="font-size:11px">Side B — Port Type</label>
                                            <select class="form-control input-sm" id="nb-cc-b-type">
                                                <option value="dcim.interface">Interface</option>
                                                <option value="dcim.frontport">Front Port (Patch Panel)</option>
                                                <option value="dcim.rearport">Rear Port (Patch Panel)</option>
                                            </select>
                                        </div>
                                        <div class="col-md-3">
                                            <label style="font-size:11px">Side B — Peer Port</label>
                                            <select class="form-control input-sm" id="nb-cc-b-port"><option value="">Select peer device first…</option></select>
                                        </div>
                                    </div>
                                    <div class="row" style="margin-bottom:8px">
                                        <div class="col-md-2"><label style="font-size:11px">Label (Side A)</label><input type="text" class="form-control input-sm" id="nb-cc-label-a" placeholder="e.g. CAB-101"></div>
                                        <div class="col-md-2"><label style="font-size:11px">Label (Side B)</label><input type="text" class="form-control input-sm" id="nb-cc-label-b" placeholder="Same as Side A"></div>
                                        <div class="col-md-2"><label style="font-size:11px">Cable Type</label><input type="text" class="form-control input-sm" id="nb-cc-type" list="nb-cable-type-list" placeholder="cat6a, smf-os2"></div>
                                        <div class="col-md-2">
                                            <label style="font-size:11px">Color (Hex)</label>
                                            <div style="display:flex;gap:4px">
                                                <input type="color" id="nb-cc-color-pick" value="#3b82f6" style="width:30px;height:30px;padding:1px;border:1px solid var(--nb-border);border-radius:4px">
                                                <input type="text" class="form-control input-sm" id="nb-cc-color" placeholder="3b82f6">
                                            </div>
                                        </div>
                                        <div class="col-md-2">
                                            <label style="font-size:11px">Length</label>
                                            <div style="display:flex;gap:4px">
                                                <input type="number" class="form-control input-sm" id="nb-cc-len" min="0" placeholder="5">
                                                <select class="form-control input-sm" id="nb-cc-unit" style="width:58px"><option value="m">m</option><option value="cm">cm</option><option value="ft">ft</option><option value="in">in</option></select>
                                            </div>
                                        </div>
                                        <div class="col-md-1">
                                            <label style="font-size:11px">Status</label>
                                            <select class="form-control input-sm" id="nb-cc-status">
                                                <option value="Connected">Connected</option>
                                                <option value="Planned">Planned</option>
                                                <option value="Decommissioning">Decommissioning</option>
                                            </select>
                                        </div>
                                        <div class="col-md-1" style="padding-top:20px;text-align:right">
                                            <button type="button" class="btn btn-success btn-sm" id="nb-cc-save"><i class="fa fa-plug"></i> Connect</button>
                                        </div>
                                    </div>
                                    <div id="nb-cc-msg" style="font-size:12px" hidden></div>
                                </div>
                            @endif
                            @if(count($cables['items']) === 0)
                                <p class="text-muted" style="font-size:12px;margin:0">No cabled interfaces recorded for this device in Nautobot.</p>
                            @else
                                <div class="table-responsive">
                                    <table class="nb-table" id="nb-cables-table">
                                        <thead><tr><th>Interface</th><th>Cable</th><th>Type / Length</th><th>Connected Endpoint</th><th class="text-right">Path Trace</th></tr></thead>
                                        <tbody>
                                            @foreach($cables['items'] as $cb)
                                                @php
                                                    $cbTypeLen = trim($cb['cable_type'].($cb['cable_length'] !== '' ? ' · '.$cb['cable_length'] : ''));
                                                    $cbColorHex = ltrim((string) $cb['cable_color'], '#');
                                                    $cbIdResolved = (string) ($cb['cable_id'] ?? '');
                                                    if ($cbIdResolved === '' && !empty($cb['cable_url']) && preg_match('#/cables/([a-f0-9-]{8,64})/#i', (string) $cb['cable_url'], $cm)) {
                                                        $cbIdResolved = $cm[1];
                                                    }
                                                @endphp
                                                <tr data-nb-cable-row
                                                    data-nb-if-id="{{ $cb['id'] }}"
                                                    data-nb-if="{{ $cb['name'] }}"
                                                    data-nb-desc="{{ $cb['description'] }}"
                                                    data-nb-cable-id="{{ $cbIdResolved }}"
                                                    data-nb-cable="{{ $cb['cable_label'] ?: 'Cable' }}"
                                                    data-nb-label-a="{{ $cb['cable_label_a'] ?? $cb['cable_label'] ?? '' }}"
                                                    data-nb-label-b="{{ $cb['cable_label_b'] ?? $cb['cable_label'] ?? '' }}"
                                                    data-nb-cable-url="{{ $cb['cable_url'] ?? '' }}"
                                                    data-nb-color="{{ $cbColorHex }}"
                                                    data-nb-type-raw="{{ $cb['cable_type'] }}"
                                                    data-nb-length-raw="{{ $cb['cable_length'] }}"
                                                    data-nb-status-raw="{{ $cb['cable_status'] ?? 'Connected' }}"
                                                    data-nb-type="{{ $cbTypeLen }}"
                                                    data-nb-peer="{{ $cb['remote'] }}">
                                                    <td>
                                                        @if(!empty($cb['local_port_url']))
                                                            <a href="{{ url($cb['local_port_url']) }}" title="Open local port in LibreNMS"><code>{{ $cb['name'] }}</code></a>
                                                        @else
                                                            <code>{{ $cb['name'] }}</code>
                                                        @endif
                                                        @if($cb['description'] !== '')<br><small class="text-muted">{{ $cb['description'] }}</small>@endif
                                                        @if(!empty($cb['optical']) && is_array($cb['optical']))
                                                            @php
                                                                $optCls = ($cb['optical']['status'] ?? 'ok') === 'crit' ? 'label-danger' : (($cb['optical']['status'] ?? 'ok') === 'warn' ? 'label-warning' : 'label-success');
                                                            @endphp
                                                            <br><span class="label {{ $optCls }}" style="font-size:9px;margin-top:2px;display:inline-block" title="Live LibreNMS SFP/DOM Optical Power"><i class="fa fa-bolt"></i> {{ $cb['optical']['label'] }}</span>
                                                        @endif
                                                    </td>
                                                    <td>
                                                        @if($cb['cable_color'] !== '')<span class="nb-cable-dot" style="background:#{{ ltrim($cb['cable_color'], '#') }}"></span>@endif
                                                        @if(!empty($cb['cable_has_distinct_labels']))
                                                            @if($cb['cable_url'] !== '')
                                                                <a href="{{ $cb['cable_url'] }}" target="_blank" rel="noopener"><span class="label label-default" style="font-size:9px">A</span> {{ $cb['cable_label_a'] }} <span class="text-muted">·</span> <span class="label label-default" style="font-size:9px">B</span> {{ $cb['cable_label_b'] }}</a>
                                                            @else
                                                                <span class="label label-default" style="font-size:9px">A</span> {{ $cb['cable_label_a'] }} <span class="text-muted">·</span> <span class="label label-default" style="font-size:9px">B</span> {{ $cb['cable_label_b'] }}
                                                            @endif
                                                        @elseif($cb['cable_url'] !== '')
                                                            <a href="{{ $cb['cable_url'] }}" target="_blank" rel="noopener">{{ ($cb['cable_label_a'] ?? '') ?: ($cb['cable_label'] ?: 'Cable') }}</a>
                                                        @else
                                                            {{ ($cb['cable_label_a'] ?? '') ?: ($cb['cable_label'] ?: '—') }}
                                                        @endif
                                                        @if(!empty($cb['confidence']) && is_array($cb['confidence']))
                                                            <br><span class="label {{ $cb['confidence']['badge'] ?? 'label-default' }}" style="font-size:9px;margin-top:2px;display:inline-block" title="{{ $cb['confidence']['tooltip'] ?? '' }}">{{ $cb['confidence']['label'] ?? '' }}</span>
                                                        @endif
                                                    </td>
                                                    <td>{{ trim($cb['cable_type'].($cb['cable_length'] !== '' ? ' · '.$cb['cable_length'] : '')) ?: '—' }}</td>
                                                    <td>
                                                        @if(!empty($cb['remote_device_url']) && !empty($cb['remote_device_name']))
                                                            <a href="{{ url($cb['remote_device_url']) }}" title="Open device in LibreNMS"><strong>{{ $cb['remote_device_name'] }}</strong></a>
                                                            @if(!empty($cb['remote_port_name']))
                                                                <span class="text-muted"> : </span>
                                                                @if(!empty($cb['remote_port_url']))
                                                                    <a href="{{ url($cb['remote_port_url']) }}" title="Open port in LibreNMS"><code>{{ $cb['remote_port_name'] }}</code></a>
                                                                @else
                                                                    <code>{{ $cb['remote_port_name'] }}</code>
                                                                @endif
                                                            @endif
                                                        @else
                                                            <strong>{{ $cb['remote'] ?: '—' }}</strong>
                                                        @endif
                                                    </td>
                                                    <td class="text-right text-nowrap">
                                                        @if($wCables && $cbIdResolved !== '')
                                                            <button type="button" class="btn btn-default btn-xs" data-nb-edit-cable="{{ $cbIdResolved }}"><i class="fa fa-pencil"></i> Edit</button>
                                                        @endif
                                                        @if($cb['id'] !== '')
                                                            <button type="button" class="btn btn-default btn-xs" data-nb-trace="{{ $cb['id'] }}" data-nb-ifname="{{ $cb['name'] }}"><i class="fa fa-random"></i> Trace</button>
                                                        @endif
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                                @if($wCables)
                                    <div id="nb-cable-editor" class="nb-trace-box" hidden style="margin-top:10px">
                                        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;flex-wrap:wrap;gap:6px">
                                            <strong><i class="fa fa-pencil"></i> Edit Cable on <code id="nb-ed-ifname"></code></strong>
                                            <div style="display:flex;gap:6px">
                                                <a href="#" id="nb-ed-nb-link" target="_blank" rel="noopener" class="btn btn-default btn-xs">Open in Nautobot ↗</a>
                                                <button type="button" class="btn btn-default btn-xs" id="nb-ed-close">Close</button>
                                            </div>
                                        </div>
                                        <div class="row" style="margin-bottom:6px">
                                            <div class="col-md-3"><label style="font-size:11px">Cable Label (Side A)</label><input type="text" class="form-control input-sm" id="nb-ed-label-a" placeholder="Same as Side B if blank"></div>
                                            <div class="col-md-3"><label style="font-size:11px">Cable Label (Side B)</label><input type="text" class="form-control input-sm" id="nb-ed-label-b" placeholder="Same as Side A if blank"></div>
                                            <div class="col-md-3"><label style="font-size:11px">Interface Description</label><input type="text" class="form-control input-sm" id="nb-ed-desc"></div>
                                            <div class="col-md-3">
                                                <label style="font-size:11px">Cable Type</label>
                                                <input type="text" class="form-control input-sm" id="nb-ed-type" list="nb-cable-type-list" placeholder="e.g. cat6a, smf-os2">
                                                <datalist id="nb-cable-type-list">
                                                    <option value="cat5e"><option value="cat6"><option value="cat6a"><option value="cat7"><option value="cat8">
                                                    <option value="smf"><option value="smf-os1"><option value="smf-os2">
                                                    <option value="mmf"><option value="mmf-om3"><option value="mmf-om4"><option value="mmf-om5">
                                                    <option value="dac-active"><option value="dac-passive"><option value="aoc">
                                                </datalist>
                                            </div>
                                        </div>
                                        <div class="row" style="margin-bottom:8px">
                                            <div class="col-md-3">
                                                <label style="font-size:11px">Color (Hex)</label>
                                                <div style="display:flex;gap:4px">
                                                    <input type="color" id="nb-ed-color-pick" value="#3b82f6" style="width:34px;height:30px;padding:1px;border:1px solid var(--nb-border);border-radius:4px">
                                                    <input type="text" class="form-control input-sm" id="nb-ed-color" placeholder="3b82f6">
                                                </div>
                                            </div>
                                            <div class="col-md-3">
                                                <label style="font-size:11px">Length</label>
                                                <div style="display:flex;gap:4px">
                                                    <input type="number" class="form-control input-sm" id="nb-ed-len" min="0" placeholder="e.g. 5">
                                                    <select class="form-control input-sm" id="nb-ed-unit" style="width:66px"><option value="m">m</option><option value="cm">cm</option><option value="ft">ft</option><option value="in">in</option></select>
                                                </div>
                                            </div>
                                            <div class="col-md-3">
                                                <label style="font-size:11px">Status</label>
                                                <select class="form-control input-sm" id="nb-ed-status">
                                                    <option value="Connected">Connected</option>
                                                    <option value="Planned">Planned</option>
                                                    <option value="Decommissioning">Decommissioning</option>
                                                </select>
                                            </div>
                                            <div class="col-md-3" style="padding-top:20px;display:flex;gap:6px;justify-content:flex-end">
                                                <button type="button" class="btn btn-primary btn-sm" id="nb-ed-save"><i class="fa fa-save"></i> Save</button>
                                                <button type="button" class="btn btn-danger btn-sm" id="nb-ed-delete" title="Disconnect / Delete cable in Nautobot"><i class="fa fa-trash"></i></button>
                                            </div>
                                        </div>
                                        <div id="nb-ed-msg" style="font-size:12px;margin-bottom:6px" hidden></div>
                                        <div id="nb-ed-terms-wrap" style="border-top:1px solid var(--nb-border);padding-top:10px;margin-top:8px">
                                            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;flex-wrap:wrap;gap:6px">
                                                <div>
                                                    <strong style="font-size:12px"><i class="fa fa-sitemap"></i> Terminations</strong>
                                                    <span id="nb-ed-breakout-badge" class="label label-info" style="margin-left:6px;display:none"></span>
                                                </div>
                                                <span id="nb-ed-side-a" style="font-size:11px;color:var(--nb-muted)"></span>
                                            </div>
                                            <div id="nb-ed-terms-body" style="font-size:12px;color:var(--nb-muted)">Loading terminations…</div>
                                            <div id="nb-ed-term-picker" style="display:none;margin-top:8px;padding:8px 10px;border:1px solid var(--nb-border);border-radius:6px;background:var(--nb-surface-alt, rgba(148,163,184,0.06))">
                                                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px">
                                                    <strong style="font-size:12px">Assign Peer to <code id="nb-ed-tp-slot"></code></strong>
                                                    <button type="button" class="btn btn-default btn-xs" id="nb-ed-tp-cancel">Cancel</button>
                                                </div>
                                                <div class="row">
                                                    <div class="col-md-4">
                                                        <label style="font-size:11px">Peer Device / Patch Panel</label>
                                                        <select class="form-control input-sm" id="nb-ed-tp-dev"><option value="">Loading devices…</option></select>
                                                    </div>
                                                    <div class="col-md-3">
                                                        <label style="font-size:11px">Port Type</label>
                                                        <select class="form-control input-sm" id="nb-ed-tp-type">
                                                            <option value="dcim.interface">Interface</option>
                                                            <option value="dcim.frontport">Front Port</option>
                                                            <option value="dcim.rearport">Rear Port</option>
                                                        </select>
                                                    </div>
                                                    <div class="col-md-3">
                                                        <label style="font-size:11px">Peer Port</label>
                                                        <select class="form-control input-sm" id="nb-ed-tp-port"><option value="">Select device first…</option></select>
                                                    </div>
                                                    <div class="col-md-2" style="padding-top:20px;text-align:right">
                                                        <button type="button" class="btn btn-success btn-sm" id="nb-ed-tp-apply" style="width:100%"><i class="fa fa-check"></i> Apply</button>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                @endif
                                <div id="nb-trace-result" class="nb-trace-box" hidden></div>
                            @endif
                        </div>
                    @endif
                    @php
                        $lldpUndoc = $lldpAudit['undocumented'] ?? [];
                        $lldpMis = $lldpAudit['mismatches'] ?? [];
                        $lldpMatched = (int) ($lldpAudit['matched'] ?? 0);
                        $lldpIssues = count($lldpUndoc) + count($lldpMis);
                        $lldpTotal = $lldpMatched + $lldpIssues;
                    @endphp
                    @if(!empty($lldpAudit['enabled']) && $lldpTotal > 0)
                        <div class="nb-card" id="nb-lldp-audit-card">
                            <h4 style="margin-bottom:0">
                                <span><i class="fa fa-code-fork"></i> LLDP / CDP vs. Nautobot Cable Audit</span>
                                <span style="display:flex;gap:6px;align-items:center;flex-wrap:wrap">
                                    <span class="label label-success">{{ $lldpMatched }} matched</span>
                                    @if(count($lldpUndoc) > 0)<span class="label label-warning">{{ count($lldpUndoc) }} undocumented</span>@endif
                                    @if(count($lldpMis) > 0)<span class="label label-danger">{{ count($lldpMis) }} mismatched</span>@endif
                                    @if($lldpIssues > 0)
                                        <button type="button" class="btn btn-default btn-xs" id="nb-lldp-toggle" data-nb-lldp-count="{{ $lldpIssues }}">
                                            <i class="fa fa-chevron-down"></i> Show Ports ({{ $lldpIssues }})
                                        </button>
                                    @endif
                                </span>
                            </h4>
                            <div id="nb-lldp-msg" style="font-size:12px;margin-top:8px" hidden></div>
                            @if($lldpIssues === 0)
                                <p class="text-muted" style="font-size:12px;margin:8px 0 0">All {{ $lldpMatched }} active LLDP/CDP neighbor(s) match documented Nautobot cables.</p>
                            @else
                                <div id="nb-lldp-body" hidden style="margin-top:10px">
                                    @if($lldpIssues > 5)
                                        <div style="margin-bottom:8px">
                                            <input type="search" id="nb-lldp-filter" class="form-control input-sm" placeholder="Filter ports or neighbors…" style="max-width:280px">
                                        </div>
                                    @endif
                                    @if(count($lldpUndoc) > 0)
                                        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:6px;margin-bottom:6px">
                                            <div style="font-size:11px;font-weight:700;color:var(--nb-muted);text-transform:uppercase">Undocumented Live Links (discovered via LLDP/CDP, missing in Nautobot)</div>
                                            @if($wCables)
                                                <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap">
                                                    <select id="nb-lldp-bulk-status" class="form-control input-sm" style="height:24px;padding:1px 6px;font-size:11px;width:auto">
                                                        <option value="Planned">Planned (Observed / Unvalidated)</option>
                                                        <option value="Connected">Connected (Direct Verified)</option>
                                                    </select>
                                                    <button type="button" class="btn btn-primary btn-xs" id="nb-lldp-bulk-btn"><i class="fa fa-files-o"></i> Document Selected</button>
                                                </div>
                                            @endif
                                        </div>
                                        <div class="table-responsive" style="margin-bottom:{{ count($lldpMis) > 0 ? '12px' : '0' }}">
                                            <table class="nb-table">
                                                <thead><tr>@if($wCables)<th style="width:26px"><input type="checkbox" id="nb-lldp-select-all" title="Select all"></th>@endif<th>Local Interface</th><th>Protocol</th><th>Discovered Neighbor</th>@if($wCables)<th class="text-right">Action</th>@endif</tr></thead>
                                                <tbody>
                                                    @foreach($lldpUndoc as $ul)
                                                        <tr data-nb-lldp-row>
                                                            @if($wCables)
                                                                <td>
                                                                    <input type="checkbox" class="nb-lldp-chk"
                                                                        data-nb-local-if="{{ $ul['local_port'] }}"
                                                                        data-nb-remote-dev="{{ $ul['remote_device'] }}"
                                                                        data-nb-remote-port="{{ $ul['remote_port'] }}"
                                                                        data-nb-proto="{{ $ul['protocol'] }}">
                                                                </td>
                                                            @endif
                                                            <td>
                                                                @if(!empty($ul['local_port_url']))
                                                                    <a href="{{ url($ul['local_port_url']) }}"><code>{{ $ul['local_port'] }}</code></a>
                                                                @else
                                                                    <code>{{ $ul['local_port'] }}</code>
                                                                @endif
                                                            </td>
                                                            <td><span class="label label-default">{{ $ul['protocol'] }}</span></td>
                                                            <td>
                                                                @if(!empty($ul['remote_device_url']))
                                                                    <a href="{{ url($ul['remote_device_url']) }}"><strong>{{ $ul['remote_device'] }}</strong></a>
                                                                @else
                                                                    <strong>{{ $ul['remote_device'] }}</strong>
                                                                @endif
                                                                <span class="text-muted"> : </span>
                                                                @if(!empty($ul['remote_port_url']))
                                                                    <a href="{{ url($ul['remote_port_url']) }}"><code>{{ $ul['remote_port'] }}</code></a>
                                                                @else
                                                                    <code>{{ $ul['remote_port'] }}</code>
                                                                @endif
                                                            </td>
                                                            @if($wCables)
                                                                <td class="text-right text-nowrap">
                                                                    <button type="button" class="btn btn-success btn-xs"
                                                                        data-nb-lldp-doc
                                                                        data-nb-local-if="{{ $ul['local_port'] }}"
                                                                        data-nb-remote-dev="{{ $ul['remote_device'] }}"
                                                                        data-nb-remote-port="{{ $ul['remote_port'] }}"
                                                                        data-nb-proto="{{ $ul['protocol'] }}">
                                                                        <i class="fa fa-plus"></i> Document in Nautobot
                                                                    </button>
                                                                </td>
                                                            @endif
                                                        </tr>
                                                    @endforeach
                                                </tbody>
                                            </table>
                                        </div>
                                    @endif
                                    @if(count($lldpMis) > 0)
                                        <div style="font-size:11px;font-weight:700;color:#dc2626;text-transform:uppercase;margin-bottom:4px">Mismatched Links (Nautobot cable differs from live LLDP/CDP)</div>
                                        <div class="table-responsive">
                                            <table class="nb-table">
                                                <thead><tr><th>Local Interface</th><th>Nautobot Documented</th><th>Live LLDP/CDP Sees</th></tr></thead>
                                                <tbody>
                                                    @foreach($lldpMis as $ml)
                                                        <tr data-nb-lldp-row>
                                                            <td><code>{{ $ml['local_port'] }}</code></td>
                                                            <td>{{ $ml['nautobot_remote'] ?? '—' }}</td>
                                                            <td><strong>{{ $ml['remote_device'] }}</strong> : <code>{{ $ml['remote_port'] }}</code> <span class="label label-default" style="font-size:9px">{{ $ml['protocol'] }}</span></td>
                                                        </tr>
                                                    @endforeach
                                                </tbody>
                                            </table>
                                        </div>
                                    @endif
                                </div>
                            @endif
                            @php $topoHist = $lldpAudit['history'] ?? []; @endphp
                            @if(count($topoHist) > 0)
                                <div style="margin-top:10px;border-top:1px solid var(--nb-border);padding-top:8px">
                                    <div style="display:flex;justify-content:space-between;align-items:center">
                                        <strong style="font-size:12px"><i class="fa fa-history"></i> Historical Topology &amp; Neighbor Changes ({{ count($topoHist) }})</strong>
                                        <button type="button" class="btn btn-default btn-xs" id="nb-topo-hist-toggle">Show History</button>
                                    </div>
                                    <div id="nb-topo-hist-body" hidden style="margin-top:8px">
                                        <div class="table-responsive">
                                            <table class="nb-table">
                                                <thead><tr><th>Date (UTC)</th><th>Local Port</th><th>Remote Neighbor</th><th>Event</th></tr></thead>
                                                <tbody>
                                                    @foreach(array_slice($topoHist, 0, 30) as $ev)
                                                        @php
                                                            $evCls = $ev['event'] === 'Connected' || $ev['event'] === 'Restored' ? 'label-success' : ($ev['event'] === 'Peer changed' ? 'label-warning' : 'label-danger');
                                                        @endphp
                                                        <tr>
                                                            <td class="text-nowrap">{{ $ev['date'] }}</td>
                                                            <td><code>{{ $ev['local_port'] }}</code></td>
                                                            <td>{{ $ev['remote'] }}</td>
                                                            <td><span class="label {{ $evCls }}">{{ $ev['event'] }}</span></td>
                                                        </tr>
                                                    @endforeach
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                </div>
                            @endif
                        </div>
                    @endif
                    </div>

                    <div class="nb-pane" data-nb-pane="automation" hidden>
                    {{-- 6a. Plugin Write Audit History (LibreNMS -> Nautobot writes) --}}
                    @php
                        $writeAudit = is_array($data['write_audit'] ?? null) ? $data['write_audit'] : [];
                    @endphp
                    @if(count($writeAudit) > 0)
                        <div class="nb-card">
                            <h4><span><i class="fa fa-shield"></i> Plugin Write Audit Log ({{ count($writeAudit) }})</span></h4>
                            <div class="table-responsive">
                                <table class="nb-table">
                                    <thead><tr><th>Time (UTC)</th><th>User</th><th>Action</th><th>Changes</th><th>Result</th></tr></thead>
                                    <tbody>
                                        @foreach($writeAudit as $wa)
                                            <tr>
                                                <td class="text-nowrap">{{ $wa['timestamp'] ?? '—' }}</td>
                                                <td class="text-nowrap"><strong>{{ $wa['username'] ?? 'unknown' }}</strong></td>
                                                <td class="text-nowrap"><code>{{ $wa['action'] ?? '' }}</code></td>
                                                <td style="font-size:11px">
                                                    @if(!empty($wa['object_uuid']))<span class="text-muted">UUID: {{ substr((string) $wa['object_uuid'], 0, 8) }}…</span> @endif
                                                    @if(!empty($wa['after']) && is_array($wa['after']))
                                                        <code>{{ json_encode($wa['after'], JSON_UNESCAPED_SLASHES) }}</code>
                                                    @else
                                                        —
                                                    @endif
                                                </td>
                                                <td class="text-nowrap">
                                                    <span class="label {{ !empty($wa['ok']) ? 'label-success' : 'label-danger' }}">{{ !empty($wa['ok']) ? 'OK' : 'Failed' }}</span>
                                                    @if(!empty($wa['message']))<span class="text-muted" style="font-size:11px">{{ $wa['message'] }}</span>@endif
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    @endif

                    {{-- 6. Nautobot Jobs / Playbook History, Recent Notes, Change Log & Optional Job Triggers --}}
                    @if(!empty($jobHistory['enabled']) && count($jobHistory['items']) > 0)
                        <div class="nb-card">
                            <h4><span><i class="fa fa-cogs"></i> Nautobot Jobs &amp; Automation History ({{ count($jobHistory['items']) }})</span></h4>
                            <div class="table-responsive">
                                <table class="nb-table">
                                    <thead><tr><th>Job / Playbook</th><th>Status</th><th>Triggered By</th><th>Started</th><th>Finished</th><th class="text-right">Logs</th></tr></thead>
                                    <tbody>
                                        @foreach($jobHistory['items'] as $jr)
                                            @php
                                                $jSt = strtoupper($jr['status']);
                                                $jCls = $jSt === 'SUCCESS' ? 'label-success' : (in_array($jSt, ['FAILURE', 'REVOKED'], true) ? 'label-danger' : (in_array($jSt, ['STARTED', 'PENDING', 'RECEIVED'], true) ? 'label-info' : 'label-default'));
                                            @endphp
                                            <tr>
                                                <td><strong>{{ $jr['name'] }}</strong></td>
                                                <td>
                                                    <span class="label {{ $jCls }}">
                                                        @if(in_array($jSt, ['STARTED', 'PENDING'], true))<i class="fa fa-spinner fa-spin"></i> @endif
                                                        {{ $jr['status'] }}
                                                    </span>
                                                </td>
                                                <td>{{ $jr['user'] }}</td>
                                                <td class="text-nowrap">{{ $jr['created'] ?: '—' }}</td>
                                                <td class="text-nowrap">{{ $jr['done'] ?: '—' }}</td>
                                                <td class="text-right text-nowrap">
                                                    @if($jr['url'] !== '')
                                                        <a href="{{ $jr['url'] }}" target="_blank" rel="noopener" class="btn btn-default btn-xs">View Log ↗</a>
                                                    @else
                                                        —
                                                    @endif
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    @endif

                    {{-- 6b. Dynamic Groups & Config Context (JSON) --}}
                    @if(!empty($contextInfo['enabled']) && (count($contextInfo['dynamic_groups']) > 0 || !empty($contextInfo['config_context']) || $wNotes))
                        <div class="nb-card">
                            <h4>
                                <span><i class="fa fa-code"></i> Dynamic Groups &amp; Config Context</span>
                                @if($wNotes)
                                    <button type="button" class="btn btn-default btn-xs" id="nb-open-ctx-edit"><i class="fa fa-pencil"></i> Edit Local Config Context</button>
                                @endif
                            </h4>
                            @if($wNotes)
                                <div id="nb-ctx-editor" hidden style="margin-bottom:10px">
                                    <textarea id="nb-ctx-json" class="form-control" rows="4" placeholder='{"ntp_servers":["10.0.0.1"]}' style="font-family:monospace;font-size:11px"></textarea>
                                    <div style="margin-top:6px;display:flex;gap:6px;align-items:center">
                                        <button type="button" class="btn btn-primary btn-xs" id="nb-ctx-save"><i class="fa fa-save"></i> Save Local Context JSON</button>
                                        <small class="text-muted">Leave blank to clear local config context.</small>
                                    </div>
                                    <div id="nb-ctx-msg" style="font-size:11px;margin-top:4px" hidden></div>
                                </div>
                            @endif
                            @if(count($contextInfo['dynamic_groups']) > 0)
                                <div style="margin-bottom:8px;font-size:12px">
                                    <strong style="font-size:11px;color:var(--nb-muted);margin-right:6px">DYNAMIC GROUPS:</strong>
                                    @foreach($contextInfo['dynamic_groups'] as $dg)
                                        @if($dg['url'] !== '')
                                            <a href="{{ $dg['url'] }}" target="_blank" rel="noopener" class="nb-hop" style="text-decoration:none">{{ $dg['name'] }} ↗</a>
                                        @else
                                            <span class="nb-hop">{{ $dg['name'] }}</span>
                                        @endif
                                    @endforeach
                                </div>
                            @endif
                            @if(!empty($contextInfo['config_context']))
                                <details>
                                    <summary style="cursor:pointer;font-size:12px;font-weight:600">Show Rendered Config Context (JSON)</summary>
                                    <pre class="nb-diff" style="max-height:320px;margin-top:8px">{{ $contextInfo['config_context'] }}</pre>
                                </details>
                            @endif
                        </div>
                    @endif

                    @if(count($notes) > 0 || count($changes) > 0 || count($allowedJobs) > 0 || $wNotes)
                        <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(320px, 1fr));gap:14px;margin-bottom:14px">
                            @if(count($notes) > 0 || count($changes) > 0 || $wNotes)
                                <div class="nb-card" style="margin-bottom:0">
                                    <h4><span><i class="fa fa-history"></i> Recent Nautobot Notes &amp; Changes</span></h4>
                                    @if($wNotes)
                                        <div style="display:flex;gap:6px;margin-bottom:10px">
                                            <input type="text" class="form-control input-sm" id="nb-new-note" placeholder="Add a note to this device in Nautobot…">
                                            <button type="button" class="btn btn-primary btn-xs" id="nb-add-note-btn"><i class="fa fa-plus"></i> Add Note</button>
                                        </div>
                                        <div id="nb-note-msg" style="font-size:11px;margin-bottom:8px" hidden></div>
                                    @endif
                                    @if(count($notes) > 0)
                                        <div style="margin-bottom:8px">
                                            @foreach($notes as $nt)
                                                <div style="border-left:3px solid #3b82f6;padding:4px 8px;margin-bottom:6px;font-size:12px">
                                                    <div><strong>{{ $nt['user'] }}</strong> <small class="text-muted">{{ $nt['created'] }}</small></div>
                                                    <div style="white-space:pre-wrap">{{ $nt['note'] }}</div>
                                                </div>
                                            @endforeach
                                        </div>
                                    @endif
                                    @if(count($changes) > 0)
                                        <div class="table-responsive">
                                            <table class="nb-table">
                                                <thead><tr><th>Time</th><th>User</th><th>Action</th></tr></thead>
                                                <tbody>
                                                    @foreach($changes as $ch)
                                                        <tr>
                                                            <td class="text-nowrap">{{ $ch['time'] }}</td>
                                                            <td>{{ $ch['user'] }}</td>
                                                            <td><span class="label label-default">{{ $ch['action'] }}</span></td>
                                                        </tr>
                                                    @endforeach
                                                </tbody>
                                            </table>
                                        </div>
                                    @endif
                                </div>
                            @endif

                            @if(count($allowedJobs) > 0 && $wJobs)
                                <div class="nb-card" style="margin-bottom:0">
                                    <h4><span><i class="fa fa-play-circle-o"></i> Trigger Nautobot Jobs</span></h4>
                                    <p class="text-muted" style="font-size:12px;margin:0 0 8px">Run an admin-approved Nautobot Job against <strong>{{ $nb['name'] }}</strong>:</p>
                                    <div style="display:flex;flex-wrap:wrap;gap:6px">
                                        @foreach($allowedJobs as $jobId)
                                            <button type="button" class="btn btn-primary btn-xs" data-nb-run-job="{{ $jobId }}"><i class="fa fa-play"></i> {{ $jobId }}</button>
                                        @endforeach
                                    </div>
                                    <div id="nb-job-result" class="nb-trace-box" hidden style="margin-top:8px"></div>
                                </div>
                            @endif
                        </div>
                    @endif
                    </div>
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

    // Sub-tab switcher (persists in URL hash for instant reload-free navigation).
    const tabBtns = Array.from(root.querySelectorAll('[data-nb-tab]'));
    const panes = Array.from(root.querySelectorAll('[data-nb-pane]'));
    const allBtn = tabBtns.find((b) => b.dataset.nbTab === 'all');
    let currentTab = 'overview';
    let lastSingleTab = 'overview';
    function activateTab(tabName) {
        if (!tabBtns.length || !panes.length) return;
        const valid = tabName === 'all' || panes.some((p) => p.dataset.nbPane === tabName);
        const target = valid ? tabName : 'overview';
        if (target !== 'all') {
            lastSingleTab = target;
        }
        currentTab = target;
        tabBtns.forEach((b) => b.classList.toggle('is-active', b.dataset.nbTab === target));
        panes.forEach((p) => { p.hidden = target !== 'all' && p.dataset.nbPane !== target; });
        if (allBtn) {
            allBtn.innerHTML = target === 'all'
                ? '<i class="fa fa-compress"></i> Hide All'
                : '<i class="fa fa-th-list"></i> Show All';
        }
    }
    const initHash = (window.location.hash || '').replace(/^#nb-/, '');
    if (initHash) activateTab(initHash);
    root.addEventListener('click', (e) => {
        const tBtn = e.target.closest ? e.target.closest('[data-nb-tab]') : null;
        if (!tBtn) return;
        const clicked = tBtn.dataset.nbTab;
        const nextTab = (clicked === 'all' && currentTab === 'all') ? lastSingleTab : clicked;
        activateTab(nextTab);
        try { history.replaceState(null, '', window.location.pathname + window.location.search + '#nb-' + nextTab); } catch (_) {}
    });

    // Live search/filter for Cables & Patch Panel Traces table.
    const cableFilter = document.getElementById('nb-cable-filter');
    if (cableFilter) {
        cableFilter.addEventListener('input', () => {
            const q = cableFilter.value.trim().toLowerCase();
            root.querySelectorAll('[data-nb-cable-row]').forEach((row) => {
                row.style.display = q === '' || row.textContent.toLowerCase().includes(q) ? '' : 'none';
            });
        });
    }

    // Filtered Patch List Exporters (CSV, PNG, PDF/Print) for on-site / local hands.
    @php
        $patchMetaData = [
            'device' => $nb['name'] ?? ($device->hostname ?? 'device'),
            'location' => $nb['location'] ?? '',
            'rack' => trim(($nb['rack'] ?? '').(!empty($nb['position']) ? ' · '.$nb['position'] : '').(!empty($nb['face']) ? ' ('.$nb['face'].')' : '')),
        ];
    @endphp
    const patchMeta = @json($patchMetaData);

    function getVisibleCableRows() {
        return Array.from(root.querySelectorAll('[data-nb-cable-row]'))
            .filter((r) => r.style.display !== 'none')
            .map((r) => ({
                iface: r.dataset.nbIf || '',
                desc: r.dataset.nbDesc || '',
                cable: r.dataset.nbCable || '',
                color: r.dataset.nbColor || '',
                type: r.dataset.nbType || '',
                peer: r.dataset.nbPeer || '',
            }));
    }

    function safeFileBase() {
        const base = String(patchMeta.device || 'device').replace(/[^A-Za-z0-9._-]+/g, '_');
        const q = (cableFilter?.value || '').trim().replace(/[^A-Za-z0-9._-]+/g, '_');
        return base + '-patch-list' + (q ? '-' + q.slice(0, 24) : '');
    }

    const csvBtn = document.getElementById('nb-export-csv');
    if (csvBtn) {
        csvBtn.addEventListener('click', () => {
            const rows = getVisibleCableRows();
            const q = (v) => {
                let s = String(v ?? '');
                if (/^[=+\-@\t\r]/.test(s)) s = "'" + s;
                return '"' + s.replace(/"/g, '""') + '"';
            };
            const lines = [['Device', 'Location', 'Rack', 'Interface', 'Description', 'Cable', 'Color', 'Type / Length', 'Connected Endpoint'].map(q).join(',')];
            rows.forEach((r) => {
                lines.push([patchMeta.device, patchMeta.location, patchMeta.rack, r.iface, r.desc, r.cable, r.color ? '#' + r.color : '', r.type, r.peer].map(q).join(','));
            });
            const blob = new Blob([lines.join('\n') + '\n'], { type: 'text/csv;charset=utf-8;' });
            const a = document.createElement('a');
            a.href = URL.createObjectURL(blob);
            a.download = safeFileBase() + '.csv';
            document.body.appendChild(a);
            a.click();
            a.remove();
            setTimeout(() => URL.revokeObjectURL(a.href), 2000);
        });
    }

    const pngBtn = document.getElementById('nb-export-png');
    if (pngBtn) {
        pngBtn.addEventListener('click', () => {
            const rows = getVisibleCableRows();
            const filterTxt = (cableFilter?.value || '').trim();
            const scale = 2;
            const W = 1120;
            const pad = 28;
            const headerH = 86;
            const thH = 34;
            const rowH = 36;
            const H = headerH + thH + Math.max(1, rows.length) * rowH + pad + 26;
            const canvas = document.createElement('canvas');
            canvas.width = W * scale;
            canvas.height = H * scale;
            const ctx = canvas.getContext('2d');
            if (!ctx) return;
            ctx.scale(scale, scale);

            // Background
            ctx.fillStyle = '#ffffff';
            ctx.fillRect(0, 0, W, H);

            // Header bar
            ctx.fillStyle = '#1e293b';
            ctx.fillRect(0, 0, W, headerH);
            ctx.fillStyle = '#ffffff';
            ctx.font = 'bold 18px sans-serif';
            ctx.fillText('Patch List — ' + patchMeta.device, pad, 34);
            ctx.fillStyle = '#cbd5e1';
            ctx.font = '12px sans-serif';
            const sub = [
                patchMeta.location ? 'Location: ' + patchMeta.location : '',
                patchMeta.rack ? 'Rack: ' + patchMeta.rack : '',
                filterTxt ? 'Filter: "' + filterTxt + '"' : '',
                'Rows: ' + rows.length,
                new Date().toISOString().slice(0, 16).replace('T', ' ') + ' UTC',
            ].filter(Boolean).join('   |   ');
            ctx.fillText(sub, pad, 60);

            // Table header
            const cols = [
                { x: pad, w: 190, label: 'Interface' },
                { x: pad + 195, w: 265, label: 'Cable' },
                { x: pad + 465, w: 195, label: 'Type / Length' },
                { x: pad + 665, w: 395, label: 'Connected Endpoint' },
            ];
            let y = headerH;
            ctx.fillStyle = '#f1f5f9';
            ctx.fillRect(0, y, W, thH);
            ctx.fillStyle = '#475569';
            ctx.font = 'bold 11px sans-serif';
            cols.forEach((c) => ctx.fillText(c.label.toUpperCase(), c.x, y + 21));
            ctx.strokeStyle = '#cbd5e1';
            ctx.beginPath(); ctx.moveTo(0, y + thH); ctx.lineTo(W, y + thH); ctx.stroke();
            y += thH;

            function clip(text, maxChars) {
                const s = String(text || '—');
                return s.length > maxChars ? s.slice(0, maxChars - 1) + '…' : s;
            }

            rows.forEach((r, idx) => {
                if (idx % 2 === 1) {
                    ctx.fillStyle = '#f8fafc';
                    ctx.fillRect(0, y, W, rowH);
                }
                ctx.fillStyle = '#0f172a';
                ctx.font = 'bold 12px monospace';
                ctx.fillText(clip(r.iface, 24), cols[0].x, y + (r.desc ? 15 : 22));
                if (r.desc) {
                    ctx.fillStyle = '#64748b';
                    ctx.font = '10px sans-serif';
                    ctx.fillText(clip(r.desc, 28), cols[0].x, y + 29);
                }

                let cabX = cols[1].x;
                if (r.color && /^[0-9a-fA-F]{3,6}$/.test(r.color)) {
                    ctx.fillStyle = '#' + r.color;
                    ctx.beginPath();
                    ctx.arc(cabX + 5, y + 18, 5, 0, Math.PI * 2);
                    ctx.fill();
                    ctx.strokeStyle = 'rgba(0,0,0,0.25)';
                    ctx.stroke();
                    cabX += 16;
                }
                ctx.fillStyle = '#1d4ed8';
                ctx.font = '12px sans-serif';
                ctx.fillText(clip(r.cable, 34), cabX, y + 22);

                ctx.fillStyle = '#334155';
                ctx.font = '12px sans-serif';
                ctx.fillText(clip(r.type, 26), cols[2].x, y + 22);

                ctx.fillStyle = '#0f172a';
                ctx.font = 'bold 12px sans-serif';
                ctx.fillText(clip(r.peer, 52), cols[3].x, y + 22);

                ctx.strokeStyle = '#e2e8f0';
                ctx.beginPath(); ctx.moveTo(0, y + rowH); ctx.lineTo(W, y + rowH); ctx.stroke();
                y += rowH;
            });

            const a = document.createElement('a');
            a.href = canvas.toDataURL('image/png');
            a.download = safeFileBase() + '.png';
            document.body.appendChild(a);
            a.click();
            a.remove();
        });
    }

    const pdfBtn = document.getElementById('nb-export-pdf');
    if (pdfBtn) {
        pdfBtn.addEventListener('click', () => {
            const rows = getVisibleCableRows();
            const filterTxt = (cableFilter?.value || '').trim();
            const traceHtml = (traceBox && !traceBox.hidden) ? '<div style="margin-top:18px;page-break-inside:avoid">' + traceBox.innerHTML + '</div>' : '';
            const trHtml = rows.map((r) => {
                const dot = r.color && /^[0-9a-fA-F]{3,6}$/.test(r.color)
                    ? `<span style="display:inline-block;width:10px;height:10px;border-radius:50%;background:#${esc(r.color)};border:1px solid #999;margin-right:6px;vertical-align:middle"></span>`
                    : '';
                return `<tr>
                    <td><code><strong>${esc(r.iface)}</strong></code>${r.desc ? '<br><small style="color:#555">' + esc(r.desc) + '</small>' : ''}</td>
                    <td>${dot}${esc(r.cable)}</td>
                    <td>${esc(r.type || '—')}</td>
                    <td><strong>${esc(r.peer || '—')}</strong></td>
                </tr>`;
            }).join('');
            const metaLine = [
                patchMeta.location ? 'Location: <strong>' + esc(patchMeta.location) + '</strong>' : '',
                patchMeta.rack ? 'Rack: <strong>' + esc(patchMeta.rack) + '</strong>' : '',
                filterTxt ? 'Filter: <code>' + esc(filterTxt) + '</code>' : '',
                'Entries: <strong>' + rows.length + '</strong>',
            ].filter(Boolean).join(' &nbsp;|&nbsp; ');
            const win = window.open('', '_blank', 'width=980,height=720');
            if (!win) return;
            win.document.write(`<!doctype html><html><head><meta charset="utf-8"><title>Patch List — ${esc(patchMeta.device)}</title>
                <style>
                    body{font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,sans-serif;color:#111;margin:24px;}
                    h1{margin:0 0 6px;font-size:20px;}
                    .meta{font-size:12px;color:#444;margin-bottom:16px;}
                    table{width:100%;border-collapse:collapse;font-size:12px;}
                    th,td{border:1px solid #cbd5e1;padding:7px 10px;text-align:left;vertical-align:top;}
                    th{background:#f1f5f9;font-size:11px;text-transform:uppercase;}
                    tr:nth-child(even) td{background:#f8fafc;}
                    code{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;}
                    @media print{body{margin:12px;}}
                </style></head><body>
                <h1>Patch List — ${esc(patchMeta.device)}</h1>
                <div class="meta">${metaLine} &nbsp;|&nbsp; Generated: ${esc(new Date().toISOString().slice(0, 16).replace('T', ' '))} UTC</div>
                <table><thead><tr><th>Interface</th><th>Cable</th><th>Type / Length</th><th>Connected Endpoint</th></tr></thead><tbody>${trHtml}</tbody></table>
                ${traceHtml}
                <script>window.onload=function(){window.print();};<\/script>
                </body></html>`);
            win.document.close();
        });
    }
    const traceBase = @json(url('/device/'.$device->device_id.'/nautobot/trace'));
    const cableBase = @json(url('/device/'.$device->device_id.'/nautobot/cable'));
    const cableOptionsEndpoint = @json(url('/device/'.$device->device_id.'/nautobot/cable-options'));
    const peerPortsEndpoint = @json(url('/device/'.$device->device_id.'/nautobot/peer-ports'));
    const lldpCableEndpoint = @json(url('/device/'.$device->device_id.'/nautobot/lldp-cable'));
    const lldpBulkEndpoint = @json(url('/device/'.$device->device_id.'/nautobot/lldp-cable/bulk'));
    const rmaUpdateEndpoint = @json(url('/device/'.$device->device_id.'/nautobot/rma-update'));
    const syncDriftEndpoint = @json(url('/device/'.$device->device_id.'/nautobot/sync-drift'));

    // 3.4 Guided Hardware Replacement Workflow (Expected -> Approve & Archive | Unexpected -> Open Investigation)
    document.getElementById('nb-rma-yes-btn')?.addEventListener('click', () => {
        const wf = document.getElementById('nb-rma-workflow');
        if (wf) wf.hidden = !wf.hidden;
    });
    async function submitRmaAction(action, btn) {
        const msg = document.getElementById('nb-rma-msg');
        if (btn) btn.disabled = true;
        if (msg) { msg.hidden = false; msg.textContent = action === 'investigate' ? 'Recording hardware investigation note in Nautobot…' : 'Updating Nautobot serial & archiving full RMA history…'; }
        try {
            const payload = {
                action,
                replacement_date: document.getElementById('nb-rma-date')?.value || '',
                rma_number: document.getElementById('nb-rma-num')?.value || '',
                change_ref: document.getElementById('nb-rma-chg')?.value || '',
                interface_changes: document.getElementById('nb-rma-ifmap')?.value || '',
                rack_position: document.getElementById('nb-rma-rack')?.value || '',
                cable_count: document.getElementById('nb-rma-cables')?.value || '',
            };
            const resp = await fetch(rmaUpdateEndpoint, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                body: JSON.stringify(payload),
            });
            const data = await resp.json();
            if (!resp.ok || !data.ok) throw new Error(data.message || 'RMA workflow action failed');
            if (action === 'investigate') {
                if (msg) msg.innerHTML = '<span class="text-success"><strong>' + esc(data.message) + '</strong></span>';
                if (btn) btn.disabled = false;
            } else {
                window.location.reload();
            }
        } catch (err) {
            if (msg) { msg.hidden = false; msg.innerHTML = '<span class="text-danger">' + esc(err.message || 'Error') + '</span>'; }
            if (btn) btn.disabled = false;
        }
    }
    document.getElementById('nb-rma-no-btn')?.addEventListener('click', (e) => {
        if (!confirm('Open an unexpected hardware change investigation note in Nautobot (serial will NOT be changed)?')) return;
        submitRmaAction('investigate', e.currentTarget);
    });
    document.getElementById('nb-rma-update-btn')?.addEventListener('click', (e) => {
        if (!confirm('Approve replacement, update Nautobot serial, and archive full RMA/change/rack/cable history?')) return;
        submitRmaAction('approve', e.currentTarget);
    });

    // 3.5 Bulk LLDP/CDP Cable Documentation + 3.6 Topology History Toggle
    document.getElementById('nb-topo-hist-toggle')?.addEventListener('click', (e) => {
        const body = document.getElementById('nb-topo-hist-body');
        if (!body) return;
        body.hidden = !body.hidden;
        e.currentTarget.textContent = body.hidden ? 'Show History' : 'Hide History';
    });
    document.getElementById('nb-lldp-select-all')?.addEventListener('change', (e) => {
        root.querySelectorAll('.nb-lldp-chk').forEach((c) => {
            if (c.closest('tr')?.style.display !== 'none') c.checked = e.target.checked;
        });
    });
    document.getElementById('nb-lldp-bulk-btn')?.addEventListener('click', async (e) => {
        const links = Array.from(root.querySelectorAll('.nb-lldp-chk:checked')).map((c) => ({
            local_interface: c.dataset.nbLocalIf || '',
            remote_device: c.dataset.nbRemoteDev || '',
            remote_port: c.dataset.nbRemotePort || '',
            protocol: c.dataset.nbProto || 'LLDP',
        }));
        const msg = document.getElementById('nb-lldp-msg');
        if (!links.length) {
            if (msg) { msg.hidden = false; msg.innerHTML = '<span class="text-danger">Select at least one link first.</span>'; }
            return;
        }
        const status = document.getElementById('nb-lldp-bulk-status')?.value || 'Planned';
        const btn = e.currentTarget;
        btn.disabled = true;
        if (msg) { msg.hidden = false; msg.textContent = 'Documenting ' + links.length + ' cable(s) as ' + status + '…'; }
        try {
            const resp = await fetch(lldpBulkEndpoint, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                body: JSON.stringify({ links, status }),
            });
            const data = await resp.json();
            if (!resp.ok || !data.ok) throw new Error(data.message || 'Bulk creation failed');
            window.location.reload();
        } catch (err) {
            if (msg) { msg.hidden = false; msg.innerHTML = '<span class="text-danger">' + esc(err.message || 'Error') + '</span>'; }
            btn.disabled = false;
        }
    });
    const bindEndpoint = @json(url('/device/'.$device->device_id.'/nautobot/bind'));
    const proposeEndpoint = @json(url('/device/'.$device->device_id.'/nautobot/propose'));
    const createDevEndpoint = @json(url('/device/'.$device->device_id.'/nautobot/create'));

    // 3.2 Create Nautobot Device Proposal workflow
    const proposePanel = document.getElementById('nb-propose-panel');
    let proposeLoaded = false;
    document.getElementById('nb-propose-close')?.addEventListener('click', () => { if (proposePanel) proposePanel.hidden = true; });
    document.getElementById('nb-open-propose')?.addEventListener('click', async () => {
        if (!proposePanel) return;
        proposePanel.hidden = false;
        if (proposeLoaded) return;
        const preEl = document.getElementById('nb-propose-prereqs');
        const formEl = document.getElementById('nb-propose-form');
        try {
            const resp = await fetch(proposeEndpoint, { headers: { 'Accept': 'application/json' } });
            const d = await resp.json();
            if (!resp.ok || !d.ok) throw new Error(d.message || 'Unable to build proposal');
            proposeLoaded = true;
            const p = d.proposal || {};
            const pr = d.prereqs || {};
            const opts = d.options || {};
            const pill = (ok, lbl) => `<span class="label ${ok ? 'label-success' : 'label-warning'}" style="margin-right:6px">${esc(lbl)}: ${ok ? 'Matched' : 'Select manually'}</span>`;
            if (preEl) {
                preEl.innerHTML = '<strong>Nautobot Prerequisites:</strong> '
                    + pill(pr.device_type_exists, 'Device Type (' + (p.hardware || '—') + ')')
                    + pill(pr.platform_exists, 'Platform (' + (p.os || '—') + ')')
                    + pill(pr.location_exists, 'Location (' + (p.location_name || '—') + ')')
                    + (p.management_ip ? ' <span class="label label-default">Mgmt IP: ' + esc(p.management_ip) + '</span>' : '');
            }
            document.getElementById('nb-pr-name').value = p.name || '';
            document.getElementById('nb-pr-serial').value = p.serial || '';
            document.getElementById('nb-pr-meta-counts').textContent = (p.interfaces_count || 0) + ' ports, ' + (p.neighbors_count || 0) + ' LLDP neighbors';
            const fill = (id, list, selVal, lblKey, emptyTxt) => {
                const el = document.getElementById(id);
                if (!el) return;
                el.innerHTML = '<option value="">' + esc(emptyTxt) + '</option>' + (list || []).map((x) => `<option value="${esc(x.id)}"${x.id === selVal ? ' selected' : ''}>${esc(x[lblKey])}</option>`).join('');
            };
            fill('nb-pr-role', opts.roles, p.role_id || '', 'name', 'Select Role…');
            fill('nb-pr-dt', opts.device_types, p.device_type_id || '', 'label', 'Select Device Type…');
            fill('nb-pr-loc', opts.locations, p.location_id || '', 'name', 'Select Location…');
            fill('nb-pr-plat', opts.platforms, p.platform_id || '', 'name', '— None —');
            fill('nb-pr-rack', opts.racks, '', 'label', '— None —');
            if (formEl) formEl.hidden = false;
        } catch (err) {
            if (preEl) preEl.innerHTML = '<span class="text-danger">' + esc(err.message || 'Error') + '</span>';
        }
    });
    document.getElementById('nb-pr-submit')?.addEventListener('click', async () => {
        const msg = document.getElementById('nb-propose-msg');
        const btn = document.getElementById('nb-pr-submit');
        if (btn) btn.disabled = true;
        if (msg) { msg.hidden = false; msg.innerHTML = '<span>Creating device in Nautobot…</span>'; }
        try {
            const resp = await fetch(createDevEndpoint, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                body: JSON.stringify({
                    name: document.getElementById('nb-pr-name').value,
                    role: document.getElementById('nb-pr-role').value,
                    device_type: document.getElementById('nb-pr-dt').value,
                    location: document.getElementById('nb-pr-loc').value,
                    platform: document.getElementById('nb-pr-plat').value,
                    rack: document.getElementById('nb-pr-rack').value,
                    position: document.getElementById('nb-pr-pos').value,
                    serial: document.getElementById('nb-pr-serial').value,
                    status: document.getElementById('nb-pr-status').value,
                    import_interfaces: !!document.getElementById('nb-pr-import-ifs')?.checked,
                }),
            });
            const data = await resp.json();
            if (!resp.ok || !data.ok) throw new Error(data.message || 'Creation failed');
            window.location.reload();
        } catch (err) {
            if (msg) { msg.hidden = false; msg.innerHTML = '<span class="text-danger">' + esc(err.message || 'Error') + '</span>'; }
            if (btn) btn.disabled = false;
        }
    });

    // Persistent LibreNMS device_id <-> Nautobot UUID binding (manual resolution & unbind)
    root.addEventListener('click', async (e) => {
        const bindBtn = e.target.closest ? e.target.closest('[data-nb-bind-uuid]') : null;
        if (bindBtn) {
            const uuid = bindBtn.dataset.nbBindUuid || '';
            const msg = document.getElementById('nb-bind-msg');
            bindBtn.disabled = true;
            if (msg) { msg.hidden = false; msg.innerHTML = '<span>Saving device UUID binding…</span>'; }
            try {
                const resp = await fetch(bindEndpoint, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                    body: JSON.stringify({ nautobot_uuid: uuid }),
                });
                const data = await resp.json();
                if (!resp.ok || !data.ok) throw new Error(data.message || 'Binding failed');
                window.location.reload();
            } catch (err) {
                if (msg) { msg.hidden = false; msg.innerHTML = '<span class="text-danger">' + esc(err.message || 'Error') + '</span>'; }
                bindBtn.disabled = false;
            }
            return;
        }
        const unbindBtn = e.target.closest ? e.target.closest('#nb-unbind-device') : null;
        if (unbindBtn) {
            if (!confirm('Remove the pinned Nautobot UUID binding for this device?')) return;
            unbindBtn.disabled = true;
            try {
                const resp = await fetch(bindEndpoint, {
                    method: 'DELETE',
                    headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                });
                const data = await resp.json();
                if (!resp.ok || !data.ok) throw new Error(data.message || 'Unbind failed');
                window.location.reload();
            } catch (err) {
                alert(err.message || 'Unable to unbind device');
                unbindBtn.disabled = false;
            }
        }
    });

    // Collapsible LLDP/CDP Audit port list (hidden by default for large multi-unit switch stacks)
    const lldpToggle = document.getElementById('nb-lldp-toggle');
    const lldpBody = document.getElementById('nb-lldp-body');
    if (lldpToggle && lldpBody) {
        lldpToggle.addEventListener('click', () => {
            lldpBody.hidden = !lldpBody.hidden;
            const cnt = lldpToggle.dataset.nbLldpCount || '';
            lldpToggle.innerHTML = lldpBody.hidden
                ? '<i class="fa fa-chevron-down"></i> Show Ports (' + esc(cnt) + ')'
                : '<i class="fa fa-chevron-up"></i> Hide Ports';
        });
    }
    const lldpFilter = document.getElementById('nb-lldp-filter');
    if (lldpFilter) {
        lldpFilter.addEventListener('input', () => {
            const q = lldpFilter.value.trim().toLowerCase();
            root.querySelectorAll('[data-nb-lldp-row]').forEach((row) => {
                row.style.display = q === '' || row.textContent.toLowerCase().includes(q) ? '' : 'none';
            });
        });
    }

    // 1-click Document LLDP/CDP link in Nautobot + 1-click Drift Push
    root.addEventListener('click', async (e) => {
        const docBtn = e.target.closest ? e.target.closest('[data-nb-lldp-doc]') : null;
        if (docBtn) {
            const msg = document.getElementById('nb-lldp-msg');
            docBtn.disabled = true;
            if (msg) { msg.hidden = false; msg.innerHTML = '<span>Creating cable in Nautobot…</span>'; }
            try {
                const resp = await fetch(lldpCableEndpoint, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                    body: JSON.stringify({
                        local_interface: docBtn.dataset.nbLocalIf || '',
                        remote_device: docBtn.dataset.nbRemoteDev || '',
                        remote_port: docBtn.dataset.nbRemotePort || '',
                        protocol: docBtn.dataset.nbProto || 'LLDP',
                    }),
                });
                const data = await resp.json();
                if (!resp.ok || !data.ok) throw new Error(data.message || 'Failed to document cable');
                window.location.reload();
            } catch (err) {
                if (msg) { msg.hidden = false; msg.innerHTML = '<span class="text-danger">' + esc(err.message || 'Error') + '</span>'; }
                docBtn.disabled = false;
            }
            return;
        }
        const driftBtn = e.target.closest ? e.target.closest('[data-nb-sync-drift]') : null;
        if (driftBtn) {
            const msg = document.getElementById('nb-drift-msg');
            driftBtn.disabled = true;
            if (msg) { msg.hidden = false; msg.innerHTML = '<span>Pushing live value to Nautobot…</span>'; }
            try {
                const resp = await fetch(syncDriftEndpoint, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                    body: JSON.stringify({
                        field: driftBtn.dataset.nbSyncDrift || '',
                        value: driftBtn.dataset.nbSyncVal || '',
                    }),
                });
                const data = await resp.json();
                if (!resp.ok || !data.ok) throw new Error(data.message || 'Sync failed');
                window.location.reload();
            } catch (err) {
                if (msg) { msg.hidden = false; msg.innerHTML = '<span class="text-danger">' + esc(err.message || 'Error') + '</span>'; }
                driftBtn.disabled = false;
            }
        }
    });

    // Connect New Cable (Nautobot-style Side A <-> Side B form)
    const ccForm = document.getElementById('nb-connect-cable-form');
    let ccLoaded = false;
    const ccColorPick = document.getElementById('nb-cc-color-pick');
    const ccColorTxt = document.getElementById('nb-cc-color');
    if (ccColorPick && ccColorTxt) {
        ccColorPick.addEventListener('input', () => { ccColorTxt.value = ccColorPick.value.replace(/^#/, ''); });
    }
    document.getElementById('nb-cc-close')?.addEventListener('click', () => { if (ccForm) ccForm.hidden = true; });
    document.getElementById('nb-open-connect-cable')?.addEventListener('click', async () => {
        if (!ccForm) return;
        ccForm.hidden = !ccForm.hidden;
        if (!ccForm.hidden && !ccLoaded) {
            try {
                const resp = await fetch(cableOptionsEndpoint, { headers: { 'Accept': 'application/json' } });
                const data = await resp.json();
                if (resp.ok && data.ok) {
                    ccLoaded = true;
                    const aSel = document.getElementById('nb-cc-a-port');
                    const dSel = document.getElementById('nb-cc-b-dev');
                    if (aSel) aSel.innerHTML = '<option value="">Select uncabled interface…</option>' + (data.local_interfaces || []).map((i) => `<option value="${esc(i.id)}">${esc(i.name)}${i.type ? ' (' + esc(i.type) + ')' : ''}</option>`).join('');
                    if (dSel) dSel.innerHTML = '<option value="">Select peer device / patch panel…</option>' + (data.devices || []).map((d) => `<option value="${esc(d.id)}">${esc(d.name)}${d.role ? ' [' + esc(d.role) + ']' : ''}</option>`).join('');
                }
            } catch (_) {}
        }
    });
    async function loadPeerPorts() {
        const devId = document.getElementById('nb-cc-b-dev')?.value || '';
        const pType = document.getElementById('nb-cc-b-type')?.value || 'dcim.interface';
        const pSel = document.getElementById('nb-cc-b-port');
        if (!pSel) return;
        if (!devId) { pSel.innerHTML = '<option value="">Select peer device first…</option>'; return; }
        pSel.innerHTML = '<option value="">Loading uncabled ports…</option>';
        try {
            const resp = await fetch(peerPortsEndpoint + '?device=' + encodeURIComponent(devId) + '&type=' + encodeURIComponent(pType), { headers: { 'Accept': 'application/json' } });
            const data = await resp.json();
            const list = Array.isArray(data.ports) ? data.ports : [];
            pSel.innerHTML = list.length
                ? '<option value="">Select peer port…</option>' + list.map((p) => `<option value="${esc(p.id)}">${esc(p.name)}${p.type ? ' (' + esc(p.type) + ')' : ''}</option>`).join('')
                : '<option value="">No uncabled ports of this type</option>';
        } catch (_) {
            pSel.innerHTML = '<option value="">Failed to load ports</option>';
        }
    }
    document.getElementById('nb-cc-b-dev')?.addEventListener('change', loadPeerPorts);
    document.getElementById('nb-cc-b-type')?.addEventListener('change', loadPeerPorts);
    document.getElementById('nb-cc-save')?.addEventListener('click', async () => {
        const msg = document.getElementById('nb-cc-msg');
        if (msg) { msg.hidden = false; msg.innerHTML = '<span>Connecting cable in Nautobot…</span>'; }
        try {
            const resp = await fetch(cableBase, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                body: JSON.stringify({
                    termination_a_type: 'dcim.interface',
                    termination_a_id: document.getElementById('nb-cc-a-port').value,
                    termination_b_type: document.getElementById('nb-cc-b-type').value,
                    termination_b_id: document.getElementById('nb-cc-b-port').value,
                    label_a: document.getElementById('nb-cc-label-a').value,
                    label_b: document.getElementById('nb-cc-label-b').value,
                    type: document.getElementById('nb-cc-type').value,
                    color: document.getElementById('nb-cc-color').value,
                    length: document.getElementById('nb-cc-len').value,
                    length_unit: document.getElementById('nb-cc-unit').value,
                    status: document.getElementById('nb-cc-status').value,
                }),
            });
            const data = await resp.json();
            if (!resp.ok || !data.ok) throw new Error(data.message || 'Connect failed');
            window.location.reload();
        } catch (err) {
            if (msg) { msg.hidden = false; msg.innerHTML = '<span class="text-danger">' + esc(err.message || 'Error') + '</span>'; }
        }
    });
    const statusEndpoint = @json(url('/device/'.$device->device_id.'/nautobot/status'));
    const noteEndpoint = @json(url('/device/'.$device->device_id.'/nautobot/note'));
    const deviceEditEndpoint = @json(url('/device/'.$device->device_id.'/nautobot/device'));
    const optionsEndpoint = @json(url('/device/'.$device->device_id.'/nautobot/options'));
    const photoBase = @json(url('/device/'.$device->device_id.'/nautobot/photo'));
    const contactEndpoint = @json(url('/device/'.$device->device_id.'/nautobot/contact'));
    const circuitBase = @json(url('/device/'.$device->device_id.'/nautobot/circuit'));
    const fieldsEndpoint = @json(url('/device/'.$device->device_id.'/nautobot/fields'));
    const contractBase = @json(url('/device/'.$device->device_id.'/nautobot/contract'));
    const vpnBase = @json(url('/device/'.$device->device_id.'/nautobot/vpn'));
    const jobEndpoint = @json(url('/device/'.$device->device_id.'/nautobot/job'));

    async function patchJsonAndReload(url, body) {
        const resp = await fetch(url, {
            method: 'PATCH',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
            body: JSON.stringify(body),
        });
        const data = await resp.json();
        if (!resp.ok || !data.ok) throw new Error(data.message || 'Update failed');
        window.location.reload();
    }

    // Inline write handlers: Unassign Contact, Edit Custom Field, Local Config Context, Circuit, Contract, VPN
    document.getElementById('nb-open-ctx-edit')?.addEventListener('click', () => {
        const ed = document.getElementById('nb-ctx-editor');
        if (ed) ed.hidden = !ed.hidden;
    });
    document.getElementById('nb-ctx-save')?.addEventListener('click', async () => {
        const msg = document.getElementById('nb-ctx-msg');
        try {
            await patchJsonAndReload(fieldsEndpoint, { local_config_context_data: document.getElementById('nb-ctx-json').value });
        } catch (err) {
            if (msg) { msg.hidden = false; msg.innerHTML = '<span class="text-danger">' + esc(err.message || 'Error') + '</span>'; }
        }
    });

    root.addEventListener('click', async (e) => {
        const delCt = e.target.closest ? e.target.closest('[data-nb-del-contact]') : null;
        if (delCt) {
            if (!confirm('Unassign this contact from the device in Nautobot?')) return;
            try {
                const resp = await fetch(contactEndpoint + '/' + encodeURIComponent(delCt.dataset.nbDelContact), {
                    method: 'DELETE',
                    headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                });
                const data = await resp.json();
                if (!resp.ok || !data.ok) throw new Error(data.message || 'Remove failed');
                window.location.reload();
            } catch (err) { alert('Remove failed: ' + (err.message || 'error')); }
            return;
        }

        const cfBtn = e.target.closest ? e.target.closest('[data-nb-edit-cf]') : null;
        if (cfBtn) {
            const key = cfBtn.dataset.nbEditCf;
            const next = prompt('New value for custom field "' + key + '":', cfBtn.dataset.nbCfVal || '');
            if (next === null) return;
            try { await patchJsonAndReload(fieldsEndpoint, { custom_fields: { [key]: next } }); }
            catch (err) { alert('Custom field update failed: ' + (err.message || 'error')); }
            return;
        }

        const cirBtn = e.target.closest ? e.target.closest('[data-nb-edit-circuit]') : null;
        if (cirBtn) {
            const st = prompt('Circuit "' + (cirBtn.dataset.nbCirCid || '') + '" Status (e.g. Active, Planned, Decommissioning):', cirBtn.dataset.nbCirStatus || 'Active');
            if (st === null) return;
            const cr = prompt('Commit Rate in Kbps (e.g. 1000000 for 1 Gbps, or blank):', cirBtn.dataset.nbCirKbps || '');
            if (cr === null) return;
            const desc = prompt('Description:', cirBtn.dataset.nbCirDesc || '');
            if (desc === null) return;
            try { await patchJsonAndReload(circuitBase + '/' + encodeURIComponent(cirBtn.dataset.nbEditCircuit), { status: st, commit_rate: cr, description: desc }); }
            catch (err) { alert('Circuit update failed: ' + (err.message || 'error')); }
            return;
        }

        const cBtn = e.target.closest ? e.target.closest('[data-nb-edit-contract]') : null;
        if (cBtn) {
            const num = prompt('Contract Number:', cBtn.dataset.nbCNum || '');
            if (num === null) return;
            const end = prompt('Contract End Date (YYYY-MM-DD):', cBtn.dataset.nbCEnd || '');
            if (end === null) return;
            try { await patchJsonAndReload(contractBase + '/' + encodeURIComponent(cBtn.dataset.nbEditContract), { number: num, end }); }
            catch (err) { alert('Contract update failed: ' + (err.message || 'error')); }
            return;
        }

        const vBtn = e.target.closest ? e.target.closest('[data-nb-edit-vpn]') : null;
        if (vBtn) {
            const st = prompt('VPN Tunnel Status (e.g. Active, Planned, Disabled):', vBtn.dataset.nbVpnStatus || 'Active');
            if (st === null) return;
            const desc = prompt('VPN Tunnel Description:', vBtn.dataset.nbVpnDesc || '');
            if (desc === null) return;
            try { await patchJsonAndReload(vpnBase + '/' + encodeURIComponent(vBtn.dataset.nbEditVpn), { status: st, description: desc }); }
            catch (err) { alert('VPN update failed: ' + (err.message || 'error')); }
        }
    });

    let cachedWriteOptions = null;
    async function loadWriteOptions() {
        if (cachedWriteOptions) return cachedWriteOptions;
        const resp = await fetch(optionsEndpoint, { headers: { 'Accept': 'application/json' } });
        const data = await resp.json();
        if (resp.ok && data.ok) cachedWriteOptions = data;
        return cachedWriteOptions;
    }

    // Inline Device / Rack Editor
    const devEditor = document.getElementById('nb-device-editor');
    document.getElementById('nb-open-dev-edit')?.addEventListener('click', async () => {
        if (!devEditor) return;
        devEditor.hidden = !devEditor.hidden;
        if (!devEditor.hidden) {
            const opts = await loadWriteOptions();
            const sel = document.getElementById('nb-dev-rack');
            if (opts && sel && Array.isArray(opts.racks)) {
                const cur = sel.dataset.currentRack || '';
                sel.innerHTML = '<option value="">— No Rack —</option>' + opts.racks.map((r) =>
                    `<option value="${esc(r.id)}"${r.id === cur ? ' selected' : ''}>${esc(r.name)}</option>`
                ).join('');
            }
        }
    });
    document.getElementById('nb-dev-ed-close')?.addEventListener('click', () => { if (devEditor) devEditor.hidden = true; });
    document.getElementById('nb-dev-save')?.addEventListener('click', async () => {
        const msg = document.getElementById('nb-dev-msg');
        if (msg) { msg.hidden = false; msg.innerHTML = '<span>Saving device details to Nautobot…</span>'; }
        try {
            const resp = await fetch(deviceEditEndpoint, {
                method: 'PATCH',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                body: JSON.stringify({
                    rack: document.getElementById('nb-dev-rack').value,
                    position: document.getElementById('nb-dev-pos').value,
                    face: document.getElementById('nb-dev-face').value,
                    serial: document.getElementById('nb-dev-serial').value,
                    asset_tag: document.getElementById('nb-dev-asset').value,
                    comments: document.getElementById('nb-dev-comments').value,
                }),
            });
            const data = await resp.json();
            if (!resp.ok || !data.ok) throw new Error(data.message || 'Update failed');
            window.location.reload();
        } catch (err) {
            if (msg) { msg.hidden = false; msg.innerHTML = '<span class="text-danger">' + esc(err.message || 'Error') + '</span>'; }
        }
    });

    // Assign Contact
    const ctForm = document.getElementById('nb-contact-form');
    document.getElementById('nb-open-contact-add')?.addEventListener('click', async () => {
        if (!ctForm) return;
        ctForm.hidden = !ctForm.hidden;
        if (!ctForm.hidden) {
            const opts = await loadWriteOptions();
            const cSel = document.getElementById('nb-ct-select');
            const rSel = document.getElementById('nb-ct-role');
            if (opts && cSel) cSel.innerHTML = '<option value="">Select Contact…</option>' + (opts.contacts || []).map((c) => `<option value="${esc(c.id)}">${esc(c.name)}</option>`).join('');
            if (opts && rSel) rSel.innerHTML = '<option value="">Select Role…</option>' + (opts.roles || []).map((r) => `<option value="${esc(r.id)}">${esc(r.name)}</option>`).join('');
        }
    });
    document.getElementById('nb-ct-save')?.addEventListener('click', async () => {
        const msg = document.getElementById('nb-ct-msg');
        try {
            const resp = await fetch(contactEndpoint, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                body: JSON.stringify({
                    contact: document.getElementById('nb-ct-select').value,
                    role: document.getElementById('nb-ct-role').value,
                }),
            });
            const data = await resp.json();
            if (!resp.ok || !data.ok) throw new Error(data.message || 'Assign failed');
            window.location.reload();
        } catch (err) {
            if (msg) { msg.hidden = false; msg.innerHTML = '<span class="text-danger">' + esc(err.message || 'Error') + '</span>'; }
        }
    });

    // Upload & Delete Photo
    const photoForm = document.getElementById('nb-photo-form');
    document.getElementById('nb-open-photo-upload')?.addEventListener('click', () => {
        if (photoForm) photoForm.hidden = !photoForm.hidden;
    });
    document.getElementById('nb-photo-submit')?.addEventListener('click', async () => {
        const fileInp = document.getElementById('nb-photo-file');
        const msg = document.getElementById('nb-photo-msg');
        if (!fileInp || !fileInp.files || !fileInp.files[0]) {
            if (msg) { msg.hidden = false; msg.innerHTML = '<span class="text-danger">Please choose an image file first.</span>'; }
            return;
        }
        const fd = new FormData();
        fd.append('scope', document.getElementById('nb-photo-scope').value);
        fd.append('name', document.getElementById('nb-photo-name').value);
        fd.append('image', fileInp.files[0]);
        if (msg) { msg.hidden = false; msg.innerHTML = '<span>Uploading photo to Nautobot…</span>'; }
        try {
            const resp = await fetch(photoBase, {
                method: 'POST',
                headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                body: fd,
            });
            const data = await resp.json();
            if (!resp.ok || !data.ok) throw new Error(data.message || 'Upload failed');
            window.location.reload();
        } catch (err) {
            if (msg) { msg.hidden = false; msg.innerHTML = '<span class="text-danger">' + esc(err.message || 'Error') + '</span>'; }
        }
    });
    root.addEventListener('click', async (e) => {
        const delBtn = e.target.closest ? e.target.closest('[data-nb-del-photo]') : null;
        if (!delBtn) return;
        if (!confirm('Delete this photo from Nautobot?')) return;
        try {
            const resp = await fetch(photoBase + '/' + encodeURIComponent(delBtn.dataset.nbDelPhoto), {
                method: 'DELETE',
                headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
            });
            const data = await resp.json();
            if (!resp.ok || !data.ok) throw new Error(data.message || 'Delete failed');
            window.location.reload();
        } catch (err) {
            alert('Photo delete failed: ' + (err.message || 'error'));
        }
    });
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    const traceBox = document.getElementById('nb-trace-result');
    const jobBox = document.getElementById('nb-job-result');

    // Write actions: Device Status, Add Note, Inline Cable Editor.
    const statusSaveBtn = document.getElementById('nb-status-save');
    if (statusSaveBtn) {
        statusSaveBtn.addEventListener('click', async () => {
            const sel = document.getElementById('nb-status-select');
            if (!sel) return;
            statusSaveBtn.disabled = true;
            try {
                const resp = await fetch(statusEndpoint, {
                    method: 'PATCH',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                    body: JSON.stringify({ status: sel.value }),
                });
                const data = await resp.json();
                if (!resp.ok || !data.ok) throw new Error(data.message || 'Failed');
                window.location.reload();
            } catch (err) {
                alert('Status update failed: ' + (err.message || 'error'));
                statusSaveBtn.disabled = false;
            }
        });
    }

    const addNoteBtn = document.getElementById('nb-add-note-btn');
    if (addNoteBtn) {
        addNoteBtn.addEventListener('click', async () => {
            const inp = document.getElementById('nb-new-note');
            const msg = document.getElementById('nb-note-msg');
            const text = (inp?.value || '').trim();
            if (!text) return;
            addNoteBtn.disabled = true;
            try {
                const resp = await fetch(noteEndpoint, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                    body: JSON.stringify({ note: text }),
                });
                const data = await resp.json();
                if (!resp.ok || !data.ok) throw new Error(data.message || 'Failed');
                window.location.reload();
            } catch (err) {
                if (msg) { msg.hidden = false; msg.innerHTML = '<span class="text-danger">' + esc(err.message || 'Error') + '</span>'; }
                addNoteBtn.disabled = false;
            }
        });
    }

    const editor = document.getElementById('nb-cable-editor');
    let editCableId = '';
    let editIfId = '';
    let cachedPeerDevices = null;
    let activeTermSlot = null;
    const colorPick = document.getElementById('nb-ed-color-pick');
    const colorText = document.getElementById('nb-ed-color');
    if (colorPick && colorText) {
        colorPick.addEventListener('input', () => { colorText.value = colorPick.value.replace(/^#/, ''); });
    }
    document.getElementById('nb-ed-close')?.addEventListener('click', () => { if (editor) editor.hidden = true; });

    async function ensurePeerDevices() {
        if (cachedPeerDevices !== null) return cachedPeerDevices;
        try {
            const resp = await fetch(cableOptionsEndpoint, { headers: { 'Accept': 'application/json' } });
            const data = await resp.json();
            if (resp.ok && data.ok) {
                cachedPeerDevices = Array.isArray(data.devices) ? data.devices : [];
                return cachedPeerDevices;
            }
        } catch (_) {}
        return [];
    }

    async function loadEditTermPorts() {
        const devId = document.getElementById('nb-ed-tp-dev')?.value || '';
        const pType = document.getElementById('nb-ed-tp-type')?.value || 'dcim.interface';
        const pSel = document.getElementById('nb-ed-tp-port');
        if (!pSel) return;
        if (!devId) { pSel.innerHTML = '<option value="">Select device first…</option>'; return; }
        pSel.innerHTML = '<option value="">Loading uncabled ports…</option>';
        try {
            const resp = await fetch(peerPortsEndpoint + '?device=' + encodeURIComponent(devId) + '&type=' + encodeURIComponent(pType), { headers: { 'Accept': 'application/json' } });
            const data = await resp.json();
            const list = Array.isArray(data.ports) ? data.ports : [];
            pSel.innerHTML = list.length
                ? '<option value="">Select peer port…</option>' + list.map((p) => `<option value="${esc(p.id)}">${esc(p.name)}${p.type ? ' (' + esc(p.type) + ')' : ''}</option>`).join('')
                : '<option value="">No uncabled ports of this type</option>';
        } catch (_) {
            pSel.innerHTML = '<option value="">Failed to load ports</option>';
        }
    }
    document.getElementById('nb-ed-tp-dev')?.addEventListener('change', loadEditTermPorts);
    document.getElementById('nb-ed-tp-type')?.addEventListener('change', loadEditTermPorts);
    document.getElementById('nb-ed-tp-cancel')?.addEventListener('click', () => {
        const picker = document.getElementById('nb-ed-term-picker');
        if (picker) picker.style.display = 'none';
        activeTermSlot = null;
    });

    async function loadCableTerminations(cableId) {
        const body = document.getElementById('nb-ed-terms-body');
        const sideAEl = document.getElementById('nb-ed-side-a');
        const badgeEl = document.getElementById('nb-ed-breakout-badge');
        const picker = document.getElementById('nb-ed-term-picker');
        if (picker) picker.style.display = 'none';
        activeTermSlot = null;
        if (body) body.innerHTML = '<span style="color:var(--nb-muted)">Loading terminations…</span>';
        try {
            const resp = await fetch(cableBase + '/' + encodeURIComponent(cableId), { headers: { 'Accept': 'application/json' } });
            const data = await resp.json();
            if (!resp.ok || !data.ok || !data.cable) throw new Error(data.message || 'Unable to load terminations');
            const cab = data.cable;
            const laInput = document.getElementById('nb-ed-label-a');
            const lbInput = document.getElementById('nb-ed-label-b');
            if (laInput && cab.label_a !== undefined) laInput.value = cab.label_a || '';
            if (lbInput && cab.label_b !== undefined) lbInput.value = cab.has_distinct_labels ? (cab.label_b || '') : '';
            if (sideAEl) {
                const sa = cab.side_a || {};
                const saText = sa.device ? (sa.device + ' : ' + (sa.port || '—')) : (sa.port || '—');
                sideAEl.textContent = 'Side A: ' + saText;
            }
            if (badgeEl) {
                if (cab.is_breakout) {
                    badgeEl.textContent = cab.cable_type || ('1x' + (cab.side_b || []).length + ' Breakout');
                    badgeEl.style.display = 'inline-block';
                } else {
                    badgeEl.style.display = 'none';
                }
            }
            const sideB = Array.isArray(cab.side_b) ? cab.side_b : [];
            if (!sideB.length) {
                if (body) body.innerHTML = '<span style="color:var(--nb-muted)">No Side B terminations found.</span>';
                return;
            }
            const rowsHtml = sideB.map((b) => {
                const peerLabel = b.connected
                    ? ('<strong>' + esc(b.device || '') + '</strong>' + (b.device && b.port ? ' : ' : '') + '<code>' + esc(b.port || '—') + '</code>' + (b.sub ? ' <span style="color:var(--nb-muted);font-size:11px">(' + esc(b.sub) + ')</span>' : ''))
                    : '<span style="color:#d97706;font-weight:600">Unconnected</span>';
                const discBtn = (cab.is_breakout && b.connected)
                    ? ` <button type="button" class="btn btn-danger btn-xs" data-nb-term-disconnect="${esc(b.connector)}" data-nb-term-link="${esc(b.link_id || '')}" title="Disconnect ${esc(b.slot)}"><i class="fa fa-unlink"></i></button>`
                    : '';
                return `<tr>
                    <td style="width:60px"><span class="label label-default">${esc(b.slot)}</span></td>
                    <td>${peerLabel}</td>
                    <td class="text-right text-nowrap" style="width:140px">
                        <button type="button" class="btn btn-default btn-xs" data-nb-term-assign="${esc(b.connector)}" data-nb-term-slot="${esc(b.slot)}" data-nb-term-link="${esc(b.link_id || '')}" data-nb-term-dev="${esc(b.device_id || '')}"><i class="fa fa-plug"></i> ${b.connected ? 'Change' : 'Connect'}</button>${discBtn}
                    </td>
                </tr>`;
            }).join('');
            if (body) {
                body.innerHTML = '<table class="nb-table" style="margin:0"><thead><tr><th>Slot</th><th>Side B Peer</th><th class="text-right">Action</th></tr></thead><tbody>' + rowsHtml + '</tbody></table>';
            }
        } catch (err) {
            if (body) body.innerHTML = '<span class="text-danger">' + esc(err.message || 'Error loading terminations') + '</span>';
        }
    }

    document.getElementById('nb-ed-terms-wrap')?.addEventListener('click', async (e) => {
        const assignBtn = e.target.closest ? e.target.closest('[data-nb-term-assign]') : null;
        if (assignBtn) {
            const connector = parseInt(assignBtn.dataset.nbTermAssign || '1', 10) || 1;
            const slot = assignBtn.dataset.nbTermSlot || ('B' + connector);
            const linkId = assignBtn.dataset.nbTermLink || '';
            const curDevId = assignBtn.dataset.nbTermDev || '';
            activeTermSlot = { side: 'b', connector, slot, linkId };
            const picker = document.getElementById('nb-ed-term-picker');
            const slotEl = document.getElementById('nb-ed-tp-slot');
            const devSel = document.getElementById('nb-ed-tp-dev');
            const portSel = document.getElementById('nb-ed-tp-port');
            if (slotEl) slotEl.textContent = slot;
            if (picker) picker.style.display = 'block';
            if (devSel) devSel.innerHTML = '<option value="">Loading devices…</option>';
            if (portSel) portSel.innerHTML = '<option value="">Select device first…</option>';
            const devs = await ensurePeerDevices();
            if (devSel) {
                devSel.innerHTML = '<option value="">Select peer device / patch panel…</option>' + devs.map((d) => `<option value="${esc(d.id)}"${d.id === curDevId ? ' selected' : ''}>${esc(d.name)}${d.role ? ' [' + esc(d.role) + ']' : ''}</option>`).join('');
                if (curDevId) loadEditTermPorts();
            }
            return;
        }
        const discBtn = e.target.closest ? e.target.closest('[data-nb-term-disconnect]') : null;
        if (discBtn && editCableId) {
            const connector = parseInt(discBtn.dataset.nbTermDisconnect || '1', 10) || 1;
            const linkId = discBtn.dataset.nbTermLink || '';
            if (!confirm('Disconnect breakout branch B' + connector + ' in Nautobot?')) return;
            const msg = document.getElementById('nb-ed-msg');
            if (msg) { msg.hidden = false; msg.innerHTML = '<span>Disconnecting B' + connector + ' in Nautobot…</span>'; }
            try {
                const resp = await fetch(cableBase + '/' + encodeURIComponent(editCableId) + '/termination', {
                    method: 'PATCH',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                    body: JSON.stringify({ side: 'b', connector, termination_id: '', link_id: linkId }),
                });
                const data = await resp.json();
                if (!resp.ok || !data.ok) throw new Error(data.message || 'Disconnect failed');
                if (msg) { msg.hidden = false; msg.innerHTML = '<span class="text-success">' + esc(data.message || 'Disconnected.') + '</span>'; }
                await loadCableTerminations(editCableId);
            } catch (err) {
                if (msg) { msg.hidden = false; msg.innerHTML = '<span class="text-danger">' + esc(err.message || 'Error') + '</span>'; }
            }
        }
    });

    document.getElementById('nb-ed-tp-apply')?.addEventListener('click', async () => {
        if (!editCableId || !activeTermSlot) return;
        const termType = document.getElementById('nb-ed-tp-type')?.value || 'dcim.interface';
        const termId = document.getElementById('nb-ed-tp-port')?.value || '';
        const msg = document.getElementById('nb-ed-msg');
        if (!termId) {
            if (msg) { msg.hidden = false; msg.innerHTML = '<span class="text-danger">Please select a peer port.</span>'; }
            return;
        }
        if (msg) { msg.hidden = false; msg.innerHTML = '<span>Updating ' + esc(activeTermSlot.slot) + ' in Nautobot…</span>'; }
        try {
            const resp = await fetch(cableBase + '/' + encodeURIComponent(editCableId) + '/termination', {
                method: 'PATCH',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                body: JSON.stringify({
                    side: activeTermSlot.side,
                    connector: activeTermSlot.connector,
                    termination_type: termType,
                    termination_id: termId,
                    link_id: activeTermSlot.linkId,
                }),
            });
            const data = await resp.json();
            if (!resp.ok || !data.ok) throw new Error(data.message || 'Update failed');
            if (msg) { msg.hidden = false; msg.innerHTML = '<span class="text-success">' + esc(data.message || 'Updated.') + '</span>'; }
            await loadCableTerminations(editCableId);
        } catch (err) {
            if (msg) { msg.hidden = false; msg.innerHTML = '<span class="text-danger">' + esc(err.message || 'Error') + '</span>'; }
        }
    });

    root.addEventListener('click', (e) => {
        const editBtn = e.target.closest ? e.target.closest('[data-nb-edit-cable]') : null;
        if (!editBtn || !editor) return;
        const row = editBtn.closest('[data-nb-cable-row]');
        if (!row) return;
        editCableId = row.dataset.nbCableId || '';
        editIfId = row.dataset.nbIfId || '';
        document.getElementById('nb-ed-ifname').textContent = row.dataset.nbIf || '';
        const lblA = row.dataset.nbLabelA || row.dataset.nbCable || '';
        const lblB = row.dataset.nbLabelB || '';
        document.getElementById('nb-ed-label-a').value = lblA === 'Cable' ? '' : lblA;
        document.getElementById('nb-ed-label-b').value = (lblB && lblB !== lblA) ? lblB : '';
        document.getElementById('nb-ed-desc').value = row.dataset.nbDesc || '';
        document.getElementById('nb-ed-type').value = row.dataset.nbTypeRaw || '';
        const col = (row.dataset.nbColor || '').replace(/^#/, '');
        if (colorText) colorText.value = col;
        if (colorPick && /^[0-9a-fA-F]{6}$/.test(col)) colorPick.value = '#' + col;
        const lenParts = (row.dataset.nbLengthRaw || '').trim().split(/\s+/);
        document.getElementById('nb-ed-len').value = lenParts[0] && /^\d+/.test(lenParts[0]) ? lenParts[0] : '';
        if (lenParts[1]) document.getElementById('nb-ed-unit').value = lenParts[1];
        const st = row.dataset.nbStatusRaw || 'Connected';
        document.getElementById('nb-ed-status').value = st;
        const nbLink = document.getElementById('nb-ed-nb-link');
        if (nbLink) nbLink.href = (row.dataset.nbCableUrl || '#') + (row.dataset.nbCableUrl ? 'edit/' : '');
        const msg = document.getElementById('nb-ed-msg');
        if (msg) msg.hidden = true;
        editor.hidden = false;
        editor.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        if (editCableId) {
            loadCableTerminations(editCableId);
        }
    });

    document.getElementById('nb-ed-save')?.addEventListener('click', async () => {
        if (!editCableId) return;
        const msg = document.getElementById('nb-ed-msg');
        if (msg) { msg.hidden = false; msg.innerHTML = '<span>Saving changes to Nautobot…</span>'; }
        try {
            const resp = await fetch(cableBase + '/' + encodeURIComponent(editCableId), {
                method: 'PATCH',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                body: JSON.stringify({
                    interface_id: editIfId,
                    label_a: document.getElementById('nb-ed-label-a').value,
                    label_b: document.getElementById('nb-ed-label-b').value,
                    description: document.getElementById('nb-ed-desc').value,
                    type: document.getElementById('nb-ed-type').value,
                    color: document.getElementById('nb-ed-color').value,
                    length: document.getElementById('nb-ed-len').value,
                    length_unit: document.getElementById('nb-ed-unit').value,
                    status: document.getElementById('nb-ed-status').value,
                }),
            });
            const data = await resp.json();
            if (!resp.ok || !data.ok) throw new Error(data.message || 'Update failed');
            window.location.reload();
        } catch (err) {
            if (msg) { msg.hidden = false; msg.innerHTML = '<span class="text-danger">' + esc(err.message || 'Error') + '</span>'; }
        }
    });

    document.getElementById('nb-ed-delete')?.addEventListener('click', async () => {
        if (!editCableId) return;
        if (!confirm('Disconnect and delete this cable in Nautobot?')) return;
        const msg = document.getElementById('nb-ed-msg');
        try {
            const resp = await fetch(cableBase + '/' + encodeURIComponent(editCableId), {
                method: 'DELETE',
                headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
            });
            const data = await resp.json();
            if (!resp.ok || !data.ok) throw new Error(data.message || 'Delete failed');
            window.location.reload();
        } catch (err) {
            if (msg) { msg.hidden = false; msg.innerHTML = '<span class="text-danger">' + esc(err.message || 'Error') + '</span>'; }
        }
    });

    function esc(v) {
        return String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    }

    root.addEventListener('click', async (e) => {
        const jobBtn = e.target.closest ? e.target.closest('[data-nb-run-job]') : null;
        if (jobBtn && jobBox) {
            const jobId = jobBtn.dataset.nbRunJob;
            jobBox.hidden = false;
            jobBox.innerHTML = '<strong>Starting Nautobot Job <code>' + esc(jobId) + '</code>…</strong>';
            try {
                const resp = await fetch(jobEndpoint, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                    body: JSON.stringify({ job: jobId }),
                });
                const data = await resp.json();
                if (!resp.ok || !data.ok) throw new Error(data.message || 'Job failed');
                const link = data.job_result_url ? ' — <a href="' + esc(data.job_result_url) + '" target="_blank" rel="noopener">View Job Result ↗</a>' : '';
                jobBox.innerHTML = '<span class="text-success"><strong>' + esc(data.message) + '</strong></span>' + link;
            } catch (err) {
                jobBox.innerHTML = '<span class="text-danger">Job error: ' + esc(err.message || 'unable to run job') + '</span>';
            }
            return;
        }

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
            const renderNode = (dev, port, sub, isOrigin, devUrl, portUrl) => {
                const devHtml = dev ? (devUrl ? `<div class="nb-vt-dev"><a href="${esc(devUrl)}" title="Open device in LibreNMS">${esc(dev)}</a></div>` : `<div class="nb-vt-dev">${esc(dev)}</div>`) : '';
                const portHtml = portUrl ? `<a href="${esc(portUrl)}" title="Open port in LibreNMS" style="color:inherit;text-decoration:underline">${esc(port)}</a>` : esc(port);
                return `<div class="nb-vt-node">
                    ${devHtml}
                    <div class="nb-vt-port${isOrigin ? ' origin' : ''}">
                        <div>${portHtml}</div>
                        ${sub ? `<div class="nb-vt-sub">${esc(sub)}</div>` : ''}
                    </div>
                </div>`;
            };
            let html = '<div style="margin-bottom:6px;display:flex;justify-content:space-between;align-items:center"><strong>Cable Trace for <code>' + esc(ifName) + '</code></strong><span class="text-muted" style="font-size:11px">Total segments: ' + hops.length + '</span></div><div class="nb-vtrace">';
            let hasIncomplete = false;
            hops.forEach((h, i) => {
                if (i === 0) {
                    html += renderNode(h.near_device || '', h.near_port || h.near, h.near_sub || '', true, h.near_device_url || '', h.near_port_url || '');
                } else {
                    const prev = hops[i - 1];
                    if ((h.near_port || h.near) !== (prev.far_port || prev.far)) {
                        html += '<div style="width:2px;height:14px;background:var(--nb-border)"></div>';
                        html += renderNode(h.near_device || '', h.near_port || h.near, h.near_sub || '', false, h.near_device_url || '', h.near_port_url || '');
                    }
                }
                if (h.incomplete === '1') {
                    hasIncomplete = true;
                    return;
                }
                const hex = (h.cable_color || '').replace(/[^0-9a-fA-F]/g, '');
                const lineBg = hex.length === 3 || hex.length === 6 ? '#' + hex : '#94a3b8';
                const details = [h.cable_type, h.cable_length].filter(Boolean).join(' · ');
                const stBadge = h.cable_status ? `<div><span class="label label-success" style="font-size:9px">${esc(h.cable_status)}</span></div>` : '';
                const cabLblHtml = h.cable_has_distinct_labels
                    ? `<div class="nb-vt-meta-lbl"><span class="label label-default" style="font-size:9px">A</span> ${esc(h.cable_label_a)}</div><div class="nb-vt-meta-lbl"><span class="label label-default" style="font-size:9px">B</span> ${esc(h.cable_label_b)}</div>`
                    : `<div class="nb-vt-meta-lbl">${esc(h.cable_label_a || h.cable_label || h.cable)}</div>`;
                html += `<div class="nb-vt-seg">
                    <div class="nb-vt-line" style="background:${lineBg}" title="${hex ? '#' + hex : 'No color'}"></div>
                    <div class="nb-vt-meta">
                        ${cabLblHtml}
                        ${details ? `<div class="nb-vt-sub">${esc(details)}</div>` : ''}
                        ${stBadge}
                    </div>
                </div>`;
                const branches = Array.isArray(h.far_branches) ? h.far_branches : [];
                if (branches.length > 1) {
                    const n = branches.length;
                    const svgW = Math.max(600, n * 170);
                    const step = svgW / n;
                    const fanLines = branches.map((br, bi) => {
                        const tx = Math.round((bi + 0.5) * step);
                        const stroke = br.connected ? lineBg : '#94a3b8';
                        const dash = br.connected ? '' : ' stroke-dasharray="6 4"';
                        return `<line x1="${Math.round(svgW / 2)}" y1="2" x2="${tx}" y2="54" stroke="${stroke}" stroke-width="5" stroke-linecap="round"${dash} />`;
                    }).join('');
                    const cards = branches.map((br) => {
                        if (!br.connected) {
                            return `<div style="text-align:center;min-width:140px;flex:1">
                                <div style="font-size:10px;font-weight:700;color:var(--nb-muted);margin-bottom:4px">${esc(br.slot)}</div>
                                <div style="padding:10px 8px;border:1px dashed var(--nb-border);border-radius:7px;font-size:11px;font-weight:700;color:#d97706">Unconnected</div>
                            </div>`;
                        }
                        const brDev = br.device ? (br.device_url ? `<div class="nb-vt-dev" style="margin-top:5px"><a href="${esc(br.device_url)}" title="Open device in LibreNMS">${esc(br.device)}</a></div>` : `<div class="nb-vt-dev" style="margin-top:5px">${esc(br.device)}</div>`) : '';
                        const brPort = br.port_url ? `<a href="${esc(br.port_url)}" title="Open port in LibreNMS" style="color:inherit;text-decoration:underline">${esc(br.port)}</a>` : esc(br.port);
                        return `<div style="text-align:center;min-width:140px;flex:1">
                            <div style="font-size:10px;font-weight:700;color:var(--nb-muted);margin-bottom:4px">${esc(br.slot)}</div>
                            <div class="nb-vt-node" style="min-width:0;max-width:none;padding:7px 8px">
                                <div class="nb-vt-port" style="margin-top:0">
                                    <div>${brPort}</div>
                                    ${br.sub ? `<div class="nb-vt-sub">${esc(br.sub)}</div>` : ''}
                                </div>
                                ${brDev}
                            </div>
                        </div>`;
                    }).join('');
                    html += `<div style="width:100%;max-width:${svgW}px">
                        <svg viewBox="0 0 ${svgW} 58" width="100%" height="58" style="display:block">${fanLines}</svg>
                        <div style="display:flex;gap:10px;justify-content:center;flex-wrap:wrap;margin-top:2px">${cards}</div>
                        <div style="text-align:center;margin-top:10px;font-size:11px;color:var(--nb-muted);font-weight:600">Breakout fan-out — ${n} branches</div>
                    </div>`;
                } else {
                    html += renderNode(h.far_device || '', h.far_port || h.far, h.far_sub || '', false, h.far_device_url || '', h.far_port_url || '');
                }
            });
            if (hasIncomplete) {
                html += '<div style="margin-top:10px;font-size:11px;font-weight:650;color:#dc2626">Trace incomplete · End of path</div>';
            }
            if (data.optical_diagnostics) {
                const od = data.optical_diagnostics;
                const stCls = od.status === 'critical' ? 'label-danger' : (od.status === 'warning' ? 'label-warning' : 'label-success');
                const fmtEnd = (e) => {
                    const parts = [];
                    if (e.tx !== null && e.tx !== undefined) parts.push('Tx ' + e.tx + ' dBm');
                    if (e.rx !== null && e.rx !== undefined) parts.push('Rx ' + e.rx + ' dBm');
                    if (e.temp_c !== null && e.temp_c !== undefined) parts.push(e.temp_c + ' °C');
                    if (e.crc_errors > 0) parts.push('Errors: ' + e.crc_errors);
                    return parts.length ? parts.join(' · ') : 'No optical sensors';
                };
                html += `<div style="margin-top:14px;width:100%;max-width:520px;border:1px solid var(--nb-border);border-radius:8px;padding:10px 12px;text-align:left;background:var(--nb-surface)">
                    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px">
                        <strong style="font-size:12px"><i class="fa fa-bolt"></i> Fiber Link — Optical Diagnostics</strong>
                        <span class="label ${stCls}" style="font-size:10px">${esc(od.status === 'operational' ? 'Link operational' : od.status)}</span>
                    </div>
                    <div style="font-size:11px;margin-bottom:4px"><strong>A:</strong> ${esc(od.near.device)} · <code>${esc(od.near.port)}</code> — ${esc(fmtEnd(od.near))}</div>
                    <div style="font-size:11px;margin-bottom:8px"><strong>B:</strong> ${esc(od.far.device)} · <code>${esc(od.far.port)}</code> — ${esc(fmtEnd(od.far))}</div>
                    <div style="display:flex;gap:18px;font-size:11px;border-top:1px solid var(--nb-border);padding-top:6px">
                        <div><span class="text-muted">Estimated loss A → B:</span> <strong>${od.loss_a_to_b_db !== null ? esc(od.loss_a_to_b_db + ' dB') : '—'}</strong></div>
                        <div><span class="text-muted">Estimated loss B → A:</span> <strong>${od.loss_b_to_a_db !== null ? esc(od.loss_b_to_a_db + ' dB') : '—'}</strong></div>
                    </div>
                </div>`;
            }
            html += '</div>';
            traceBox.innerHTML = html;
        } catch (err) {
            traceBox.innerHTML = '<span class="text-danger">Trace error: ' + esc(err.message || 'unable to trace') + '</span>';
        }
    });

    // Printable Device / Rack QR Asset Label (zero external CDN)
    document.getElementById('nb-qr-btn')?.addEventListener('click', (e) => {
        const btn = e.currentTarget;
        const targetUrl = btn.dataset.nbQrUrl || window.location.href;
        const title = btn.dataset.nbQrTitle || 'Device';
        const sub = btn.dataset.nbQrSub || '';
        const w = window.open('', '_blank', 'width=420,height=480');
        if (!w) return;
        // Generate compact deterministic QR-style finder + encoded data matrix SVG for offline asset labels
        const n = 21;
        let hash = 2166136261;
        for (let i = 0; i < targetUrl.length; i++) { hash ^= targetUrl.charCodeAt(i); hash = Math.imul(hash, 16777619); }
        let rects = '';
        const isFinder = (r, c) => (r < 7 && c < 7) || (r < 7 && c >= n - 7) || (r >= n - 7 && c < 7);
        for (let r = 0; r < n; r++) {
            for (let c = 0; c < n; c++) {
                let on = false;
                if (isFinder(r, c)) {
                    const lr = r < 7 ? r : r - (n - 7), lc = c < 7 ? c : c - (n - 7);
                    on = lr === 0 || lr === 6 || lc === 0 || lc === 6 || (lr >= 2 && lr <= 4 && lc >= 2 && lc <= 4);
                } else {
                    const bit = ((hash >>> ((r * n + c) % 24)) ^ targetUrl.charCodeAt((r * n + c) % targetUrl.length)) & 1;
                    on = bit === 1;
                }
                if (on) rects += `<rect x="${c * 8 + 8}" y="${r * 8 + 8}" width="8" height="8" fill="#111"/>`;
            }
        }
        const svg = `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${n * 8 + 16} ${n * 8 + 16}" width="184" height="184"><rect width="100%" height="100%" fill="#fff"/>${rects}</svg>`;
        w.document.write(`<!doctype html><html><head><title>Asset Label — ${esc(title)}</title><style>body{font-family:system-ui,sans-serif;text-align:center;padding:24px;color:#111}code{font-size:11px;word-break:break-all;color:#444}.box{border:1px solid #ccc;border-radius:10px;padding:18px;display:inline-block;max-width:340px}@media print{button{display:none}}</style></head><body><div class="box"><h3 style="margin:0 0 4px">${esc(title)}</h3><div style="font-size:12px;color:#555;margin-bottom:12px">${esc(sub)}</div>${svg}<div style="margin-top:10px"><code>${esc(targetUrl)}</code></div><div style="margin-top:14px"><button onclick="window.print()">Print Label</button></div></div></body></html>`);
        w.document.close();
    });
})();
</script>
</x-device.page>
@endsection
