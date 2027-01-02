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
    $wLldpUpdate = $wCables && ! empty($data['supportsCableReconcile']);
    $wDevice = $writeSafe && \LibreNMS\Plugins\Nautobot\Services\SettingsStore::canWrite($u, 'device_rack');
    $wContacts = $writeSafe && \LibreNMS\Plugins\Nautobot\Services\SettingsStore::canWrite($u, 'contacts');
    $wCircuits = $writeSafe && \LibreNMS\Plugins\Nautobot\Services\SettingsStore::canWrite($u, 'circuits');
    $wNotes = $writeSafe && \LibreNMS\Plugins\Nautobot\Services\SettingsStore::canWrite($u, 'notes_fields');
    $wContractsVpn = $writeSafe && \LibreNMS\Plugins\Nautobot\Services\SettingsStore::canWrite($u, 'contracts_vpn');
    $wJobs = $writeSafe && (bool) \LibreNMS\Plugins\Nautobot\Services\SettingsStore::get('enable_write_actions', false) && \LibreNMS\Plugins\Nautobot\Services\SettingsStore::canRunJobs($u);
@endphp
<div class="row" data-nautobot-root>
    <div class="col-md-12">
        @include('nautobot::partials._styles')

        <div class="panel panel-default nb-ui nb-wrap">
            <div class="panel-heading nb-head">
                <div>
                    <h3 class="nb-title"><i class="fa fa-sitemap"></i>Nautobot</h3>
                    @if($found && !empty($data['matchedBy']))
                        @php
                            $confCls = in_array($confidence, ['exact', 'high'], true) ? '' : ($confidence === 'medium' ? 'is-warn' : 'is-err');
                        @endphp
                        <div class="nb-meta">
                            <span class="nb-status {{ $confCls }}" title="{{ $confidenceReason }}"><span class="nb-dot"></span>{{ ucfirst($confidence) }} match</span>
                            <span>by {{ $data['matchedBy'] }}</span>
                            @if($pinned && $isAdmin)
                                <button type="button" class="btn btn-link btn-xs" id="nb-unbind-device" style="padding:0" title="Remove pinned Nautobot UUID binding">Unbind</button>
                            @endif
                            <span>· {{ $data['cached_at'] ?? $data['fetchedAt'] ?? '' }}</span>
                        </div>
                    @endif
                </div>
                <div class="nb-head-actions">
                    @if($found && !empty($nb['ui_url']))
                        <a href="{{ $nb['ui_url'] }}" target="_blank" rel="noopener" class="btn btn-primary btn-xs"><i class="fa fa-external-link"></i> Open in Nautobot</a>
                        <button type="button" class="btn btn-default btn-xs" id="nb-qr-btn" data-nb-qr-url="{{ $nb['ui_url'] }}" data-nb-qr-title="{{ $nb['name'] ?? $device->hostname }}" data-nb-qr-sub="{{ trim(($nb['location'] ?? '').(!empty($nb['rack']) ? ' · '.$nb['rack'].(!empty($nb['position']) ? ' U'.$nb['position'] : '') : '')) }}" title="Printable Device / Rack QR Label"><i class="fa fa-qrcode"></i> QR</button>
                    @endif
                    @if($found && $wDevice)
                        <button type="button" class="btn btn-default btn-xs" id="nb-open-dev-edit"><i class="fa fa-pencil"></i> Edit Device / Rack</button>
                    @endif
                    <a href="{{ route('device.nautobot', ['device' => $device->device_id, 'refresh' => 1]) }}" class="btn btn-default btn-xs"><i class="fa fa-refresh"></i> Refresh</a>
                    <a href="{{ route('nautobot.overview') }}" class="btn btn-default btn-xs"><i class="fa fa-dashboard"></i> Fleet Overview</a>
                    @if(\LibreNMS\Plugins\Nautobot\Services\SettingsStore::isAdmin(auth()->user()))
                        <a href="{{ route('nautobot.settings') }}" class="btn btn-default btn-xs"><i class="fa fa-cog"></i> Settings</a>
                    @endif
                </div>
            </div>

            <div class="panel-body">
                <div class="nb-subtabs" role="tablist" aria-label="Nautobot device views">
                    <button type="button" class="nb-subtab is-active" role="tab" aria-selected="true" aria-controls="nb-overview-panel" id="nb-tab-btn-overview" data-nb-subtab="overview">Overview</button>
                    <button type="button" class="nb-subtab" role="tab" aria-selected="false" aria-controls="nb-ports" id="nb-tab-btn-ports" data-nb-subtab="ports">Port check</button>
                </div>
                <div id="nb-overview-panel" role="tabpanel" aria-labelledby="nb-tab-btn-overview">
                @if(!$configured)
                    @include('nautobot::partials._empty', ['icon' => 'fa-plug', 'title' => 'Nautobot is not configured yet', 'body' => 'Set the Nautobot URL and API token in the plugin settings, or as NAUTOBOT_URL and NAUTOBOT_TOKEN in /opt/librenms/.env.', 'settings' => true])
                @elseif($error)
                    @include('nautobot::partials._empty', ['icon' => 'fa-exclamation-circle', 'title' => $data['error_label'] ?? 'Nautobot API error', 'body' => $error, 'tone' => 'is-err', 'settings' => true])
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
                    @if(count($candidates) > 0)
                        <div class="nb-card">
                            <h4><span><i class="fa fa-link"></i> Possible existing matches in Nautobot</span></h4>
                            <div id="nb-bind-msg" style="font-size:12px;margin-bottom:8px" hidden></div>
                            <div class="table-responsive">
                                <table class="nb-table">
                                    <thead>
                                        <tr>
                                            <th>Nautobot Device</th>
                                            <th>Match</th>
                                            <th>Location</th>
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
                                                    @if(!empty($cand['url']) && \LibreNMS\Plugins\Nautobot\Services\NautobotDataService::isSafeHttpUrl($cand['url']))
                                                        <a href="{{ $cand['url'] }}" target="_blank" rel="noopener noreferrer"><strong>{{ $cand['name'] }}</strong> ↗</a>
                                                    @else
                                                        <strong>{{ $cand['name'] }}</strong>
                                                    @endif
                                                </td>
                                                <td><span class="label label-default">{{ $cand['match_reason'] ?? 'candidate' }}</span></td>
                                                <td>{{ $cand['location'] ?: '—' }}</td>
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
                    @endif
                    @if($isAdmin && \LibreNMS\Plugins\Nautobot\Services\SettingsStore::canWrite($u, 'device_rack'))
                        <div class="nb-card" id="nb-propose-panel" hidden>
                            <h4>
                                <span><i class="fa fa-magic"></i> Nautobot Device Creation Proposal</span>
                                <button type="button" class="btn btn-default btn-xs" id="nb-propose-close">Close</button>
                            </h4>
                            <div id="nb-propose-prereqs" style="margin-bottom:10px;font-size:12px">Loading proposal from LibreNMS &amp; Nautobot…</div>
                            <div id="nb-pr-stack-warn" class="alert alert-warning" style="padding:8px 10px;font-size:12px;margin-bottom:8px" hidden></div>
                            <div id="nb-pr-ip-warn" class="alert alert-warning" style="padding:8px 10px;font-size:12px;margin-bottom:8px" hidden>
                                <strong><i class="fa fa-exclamation-triangle"></i> IP Address Name:</strong>
                                The device name looks like an IP address. Prefer a real hostname/sysName, or confirm below to create it with an IP name.
                                <div style="margin-top:4px">
                                    <label style="font-weight:normal;margin:0">
                                        <input type="checkbox" id="nb-pr-confirm-ip">
                                        I confirm creating this device with an IP address as its name
                                    </label>
                                </div>
                            </div>
                            <div class="alert alert-info" style="padding:7px 10px;font-size:12px;margin-bottom:8px">
                                <i class="fa fa-info-circle"></i>
                                Note: Management IP is not automatically created or assigned as primary in Nautobot. Pinning the UUID is enough for LLDP cabling.
                            </div>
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
                            $rmaPosStr = trim((string) ($nb['position'] ?? ''));
                            if ($rmaPosStr !== '' && ! str_starts_with(strtoupper($rmaPosStr), 'U')) {
                                $rmaPosStr = 'U'.$rmaPosStr;
                            }
                            $rmaRackPos = ($nb['rack'] ?? '') !== '' ? trim($nb['rack'].($rmaPosStr !== '' ? ' / '.$rmaPosStr : '').($nb['face'] !== '' ? ' ('.$nb['face'].')' : '')) : 'Unracked';
                            $rmaCableCount = count($cables['items'] ?? []);
                            $rmaLldpDiff = count($lldpAudit['mismatches'] ?? []) + count($lldpAudit['undocumented'] ?? []);
                            $rmaCanApprove = ! empty($hwReplacement['can_approve']);
                            $rmaPosUncertain = ! empty($hwReplacement['position_uncertain']);
                            $rmaApprovableTargets = array_values(array_filter(
                                is_array($hwReplacement['targets'] ?? null) ? $hwReplacement['targets'] : [],
                                static fn (array $t): bool => ! empty($t['can_approve'])
                            ));
                            $rmaFirstTarget = $rmaApprovableTargets[0] ?? null;
                        @endphp
                        <div class="alert alert-danger" style="padding:12px 14px;margin-bottom:12px">
                            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:8px">
                                <strong><i class="fa fa-exclamation-triangle"></i> Hardware Replacement Detected — Guided Workflow</strong>
                                @if($wDevice)
                                    <div style="display:flex;gap:6px;flex-wrap:wrap">
                                        @if($rmaCanApprove)
                                            <span style="font-size:11px;align-self:center">Expected replacement?</span>
                                            <button type="button" class="btn btn-success btn-xs" id="nb-rma-yes-btn"><i class="fa fa-check"></i> Yes — Start Workflow</button>
                                        @endif
                                        <button type="button" class="btn btn-default btn-xs" id="nb-rma-no-btn"><i class="fa fa-search"></i> No — Open Investigation</button>
                                    </div>
                                @endif
                            </div>
                            <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(220px, 1fr));gap:10px;font-size:12px;margin-bottom:6px">
                                <div style="padding:8px 10px;border-radius:6px;background:rgba(0,0,0,.06)">
                                    <div style="font-size:11px;text-transform:uppercase;opacity:.75">Documented Hardware (Nautobot)</div>
                                    <div><strong>{{ $hwReplacement['documented_model'] }}</strong></div>
                                    <div>Old Serial: <code>{{ $hwReplacement['documented_serial'] }}</code></div>
                                </div>
                                <div style="padding:8px 10px;border-radius:6px;background:rgba(0,0,0,.06)">
                                    <div style="font-size:11px;text-transform:uppercase;opacity:.75">Detected Hardware (LibreNMS)</div>
                                    <div><strong>{{ $hwReplacement['detected_model'] }}</strong></div>
                                    <div>New Serial: <code>{{ $hwReplacement['detected_serial'] }}</code></div>
                                </div>
                            </div>
                            <div style="font-size:11px;margin-bottom:6px">{{ implode(' · ', $hwReplacement['reasons'] ?? []) }}</div>
                            @if($rmaPosUncertain)
                                <div style="font-size:12px;margin-bottom:6px">
                                    <i class="fa fa-info-circle"></i>
                                    Stack member position numbering is uncertain (fallback numbering was used). Automatic serial approval is disabled; use <strong>Open Investigation</strong> instead.
                                </div>
                            @elseif(!$rmaCanApprove && !empty($hwReplacement['no_entphysical_serials']))
                                <div style="font-size:12px;margin-bottom:6px">
                                    <i class="fa fa-info-circle"></i>
                                    Per-member <code>entPhysical</code> serials are unavailable for this virtual chassis. Automatic serial approval is disabled; use <strong>Open Investigation</strong> instead.
                                </div>
                            @endif
                            @if($wDevice && $rmaCanApprove)
                                <div id="nb-rma-workflow" hidden style="margin-top:8px;padding:10px 12px;border-radius:6px;background:rgba(255,255,255,.85);color:#111;font-size:12px">
                                    <div style="margin-bottom:8px;font-size:11px">
                                        <strong>1. Preserved Infrastructure:</strong>
                                        Rack: <code>{{ $rmaRackPos }}</code> ·
                                        Existing Cables: <strong>{{ $rmaCableCount }}</strong> (preserved) ·
                                        LLDP/Interface Audit Diffs: <strong>{{ $rmaLldpDiff }}</strong>
                                    </div>
                                    @if(count($rmaApprovableTargets) > 0 && ($rmaFirstTarget['scope'] ?? '') === 'member')
                                        <div style="margin-bottom:8px">
                                            <label style="font-size:11px;margin:0" for="nb-rma-member">Target Stack Member</label>
                                            <select class="form-control input-sm" id="nb-rma-member">
                                                @foreach($rmaApprovableTargets as $rt)
                                                    @if(($rt['scope'] ?? '') === 'member')
                                                        <option value="{{ $rt['member'] }}"
                                                                data-old-serial="{{ $rt['documented_serial'] }}"
                                                                data-new-serial="{{ $rt['detected_serial'] }}">
                                                            Member #{{ $rt['member'] }} — {{ $rt['device_name'] }} ({{ $rt['documented_serial'] }} → {{ $rt['detected_serial'] }})
                                                        </option>
                                                    @endif
                                                @endforeach
                                            </select>
                                        </div>
                                    @endif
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
                                    <input type="hidden" id="nb-rma-old-serial" value="{{ $rmaFirstTarget['documented_serial'] ?? $hwReplacement['documented_serial'] }}">
                                    <input type="hidden" id="nb-rma-new-serial" value="{{ $rmaFirstTarget['detected_serial'] ?? $hwReplacement['detected_serial'] }}">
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
                                    <span class="label label-warning" style="font-size:11px">{{ $ap['state'] }}</span>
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
                                    <span class="label label-success" style="font-size:11px;margin-left:4px">Validated OS</span>
                                @elseif(!empty($software['enabled']) && $software['status'] === 'upgrade_available')
                                    <span class="label label-warning" style="font-size:11px;margin-left:4px">Upgrade → {{ $software['preferred_version'] }}</span>
                                @elseif(!empty($software['enabled']) && $software['status'] === 'unvalidated')
                                    <span class="label label-default" style="font-size:11px;margin-left:4px">Unvalidated OS</span>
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
                        <div class="nb-links">
                            <span class="nb-kv-label" style="margin:0 4px 0 0">Device 360°</span>
                            @foreach($device360Links as $dl)
                                <a href="{{ $dl['external'] ? $dl['url'] : url($dl['url']) }}"
                                   @if($dl['external']) target="_blank" rel="noopener" @endif
                                   title="{{ $dl['context'] }}"
                                   class="btn btn-default btn-xs">
                                    <i class="fa {{ $dl['icon'] }}"></i>
                                    <span>{{ $dl['label'] }}</span>
                                    @if($dl['external'])<span style="opacity:.6;font-size:11px">↗</span>@endif
                                </a>
                            @endforeach
                        </div>
                    @endif

                    <div class="nb-subtabs" role="tablist" aria-label="Nautobot sections">
                        <button type="button" role="tab" aria-selected="true" class="nb-subtab is-active" data-nb-tab="overview">
                            <i class="fa fa-server"></i> Overview &amp; Rack
                        </button>
                        <button type="button" role="tab" aria-selected="false" class="nb-subtab" data-nb-tab="connectivity">
                            <i class="fa fa-plug"></i> Cables &amp; Circuits
                            @if($connCount > 0)<span class="nb-cnt">{{ $connCount }}</span>@endif
                        </button>
                        <button type="button" role="tab" aria-selected="false" class="nb-subtab" data-nb-tab="compliance">
                            <i class="fa fa-check-square-o"></i> Compliance &amp; Lifecycle
                            @if($gcFailed)<span class="nb-cnt is-err">{{ $gc['summary']['non_compliant'] ?? '!' }}</span>@endif
                        </button>
                        <button type="button" role="tab" aria-selected="false" class="nb-subtab" data-nb-tab="automation">
                            <i class="fa fa-cogs"></i> Automation &amp; Activity
                            @if($autoCount > 0)<span class="nb-cnt">{{ $autoCount }}</span>@endif
                        </button>
                        <button type="button" role="tab" aria-selected="false" class="nb-subtab" data-nb-tab="all" style="margin-left:auto">
                            <i class="fa fa-th-list"></i> Show All
                        </button>
                    </div>

                    <div class="nb-pane" data-nb-pane="overview">
                    @php
                        $impCircuits = is_array($circuits['items'] ?? null) ? $circuits['items'] : [];
                        $impCircuitsComplete = !array_key_exists('complete', $circuits) || !empty($circuits['complete']);
                        $impCables = is_array($cables['items'] ?? null) ? $cables['items'] : [];
                        $impCablesComplete = !array_key_exists('complete', $cables) || !empty($cables['complete']);
                        $impConn = is_array($data['connectedDevices'] ?? null) ? $data['connectedDevices'] : ['ok' => true, 'items' => []];
                        $impConnOk = !array_key_exists('ok', $impConn) || !empty($impConn['ok']);
                        $impConnItems = is_array($impConn['items'] ?? null) ? $impConn['items'] : [];
                    @endphp
                    <div class="nb-card" id="nb-impact-box">
                        <h4><span><i class="fa fa-sitemap"></i> Impact if this device goes offline</span></h4>
                        <div class="nb-grid" style="margin-bottom:0">
                            @if(!empty($circuits['enabled']))
                                <div class="nb-kpi" data-nb-impact-group="circuits">
                                    <div class="nb-kpi-lbl">Circuits</div>
                                    @if(!$impCircuitsComplete && count($impCircuits) === 0)
                                        <div class="nb-kpi-num">—</div>
                                        <div class="nb-kpi-sub" style="margin-top:4px">Could not load from Nautobot</div>
                                    @else
                                        <div class="nb-kpi-num">{{ count($impCircuits) }}</div>
                                        @if(count($impCircuits) === 0)
                                            <div class="nb-kpi-sub" style="margin-top:4px">None documented in Nautobot</div>
                                        @else
                                            <ul style="margin:6px 0 0;padding-left:0;list-style:none;font-size:12px">
                                                @foreach(array_slice($impCircuits, 0, 10) as $ic)
                                                    <li>
                                                        <strong>{{ $ic['cid'] ?? '—' }}</strong>
                                                        @if(!empty($ic['provider']))
                                                            <span class="text-muted">· {{ $ic['provider'] }}</span>
                                                        @endif
                                                    </li>
                                                @endforeach
                                            </ul>
                                            @if(count($impCircuits) > 10)
                                                <div class="nb-kpi-sub" style="margin-top:4px">and {{ count($impCircuits) - 10 }} more</div>
                                            @endif
                                        @endif
                                        @if(!$impCircuitsComplete)
                                            <div class="nb-kpi-sub" style="margin-top:4px">List may be incomplete</div>
                                        @endif
                                    @endif
                                </div>
                            @endif

                            @if(!empty($cables['enabled']))
                                <div class="nb-kpi" data-nb-impact-group="cables">
                                    <div class="nb-kpi-lbl">Documented cables</div>
                                    @if(!$impCablesComplete && count($impCables) === 0)
                                        <div class="nb-kpi-num">—</div>
                                        <div class="nb-kpi-sub" style="margin-top:4px">Could not load from Nautobot</div>
                                    @else
                                        <div class="nb-kpi-num">{{ count($impCables) }}</div>
                                        @if(count($impCables) === 0)
                                            <div class="nb-kpi-sub" style="margin-top:4px">None documented in Nautobot</div>
                                        @else
                                            <ul style="margin:6px 0 0;padding-left:0;list-style:none;font-size:12px">
                                                @foreach(array_slice($impCables, 0, 10) as $cb)
                                                    <li>
                                                        <code>{{ $cb['name'] ?? '—' }}</code>
                                                        <span class="text-muted">→ {{ ($cb['remote'] ?? '') !== '' ? $cb['remote'] : '—' }}</span>
                                                    </li>
                                                @endforeach
                                            </ul>
                                            @if(count($impCables) > 10)
                                                <div class="nb-kpi-sub" style="margin-top:4px">and {{ count($impCables) - 10 }} more</div>
                                            @endif
                                        @endif
                                        @if(!$impCablesComplete)
                                            <div class="nb-kpi-sub" style="margin-top:4px">List may be incomplete</div>
                                        @endif
                                    @endif
                                </div>
                            @endif

                            <div class="nb-kpi" data-nb-impact-group="neighbours">
                                <div class="nb-kpi-lbl">Directly connected devices</div>
                                @if(!$impConnOk)
                                    <div class="nb-kpi-num">—</div>
                                    <div class="nb-kpi-sub" style="margin-top:4px">Could not load connected devices</div>
                                @else
                                    <div class="nb-kpi-num">{{ count($impConnItems) }}</div>
                                    @if(count($impConnItems) === 0)
                                        <div class="nb-kpi-sub" style="margin-top:4px">No monitored neighbours to show</div>
                                    @else
                                        <ul style="margin:6px 0 0;padding-left:0;list-style:none;font-size:12px">
                                            @foreach(array_slice($impConnItems, 0, 10) as $peer)
                                                <li><a href="{{ url('/device/device='.$peer['device_id'].'/') }}">{{ $peer['hostname'] }}</a></li>
                                            @endforeach
                                        </ul>
                                        @if(count($impConnItems) > 10)
                                            <div class="nb-kpi-sub" style="margin-top:4px">and {{ count($impConnItems) - 10 }} more</div>
                                        @endif
                                    @endif
                                @endif
                                <div class="nb-kpi-sub" style="margin-top:6px;font-size:11px">Only devices you can access are listed.</div>
                            </div>
                        </div>
                    </div>

                    @php
                        $cpState = (string) ($data['consolePorts_state'] ?? 'ok');
                        $ppState = (string) ($data['powerPorts_state'] ?? 'ok');
                        $vcState = (string) ($data['vcPeers_state'] ?? 'ok');
                        $metaHasStateWarn = in_array($cpState, ['no_permission', 'failed', 'not_installed'], true)
                            || in_array($ppState, ['no_permission', 'failed', 'not_installed'], true)
                            || in_array($vcState, ['no_permission', 'failed', 'not_installed'], true);
                    @endphp
                    @if(count($nb['tags']) > 0 || count($nb['custom_fields']) > 0 || count($consolePorts) > 0 || count($powerPorts) > 0 || count($vcPeers) > 0 || $nb['comments'] !== '' || $metaHasStateWarn)
                        <div class="nb-card">
                            <h4>Metadata, OOB Console &amp; Custom Fields</h4>
                            @if($cpState === 'no_permission')<p class="text-warning" style="font-size:11px;margin:0 0 6px">No permission to read OOB console ports (HTTP 401/403).</p>@elseif($cpState === 'failed')<p class="text-danger" style="font-size:11px;margin:0 0 6px">Could not load OOB console ports.</p>@elseif($cpState === 'not_installed')<p class="text-muted" style="font-size:11px;margin:0 0 6px">OOB console ports endpoint not installed.</p>@endif
                            @if($ppState === 'no_permission')<p class="text-warning" style="font-size:11px;margin:0 0 6px">No permission to read power ports (HTTP 401/403).</p>@elseif($ppState === 'failed')<p class="text-danger" style="font-size:11px;margin:0 0 6px">Could not load power ports.</p>@elseif($ppState === 'not_installed')<p class="text-muted" style="font-size:11px;margin:0 0 6px">Power ports endpoint not installed.</p>@endif
                            @if($vcState === 'no_permission')<p class="text-warning" style="font-size:11px;margin:0 0 6px">No permission to read virtual chassis peers (HTTP 401/403).</p>@elseif($vcState === 'failed')<p class="text-danger" style="font-size:11px;margin:0 0 6px">Could not load virtual chassis peers.</p>@elseif($vcState === 'not_installed')<p class="text-muted" style="font-size:11px;margin:0 0 6px">Virtual chassis endpoint not installed.</p>@endif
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
                                        <span class="nb-hop"><i class="fa fa-bolt" style="color:var(--nb-warn)"></i> <code>{{ $pp['name'] }}</code> → <strong>{{ $pp['peer'] ?: 'Unconnected' }}</strong>@if($pp['draw'] !== '') <small class="text-muted">({{ $pp['draw'] }})</small>@endif</span>
                                    @endforeach
                                </div>
                            @endif
                            @if(count($vcPeers) > 0)
                                <div style="margin-bottom:8px;font-size:12px">
                                    <strong style="font-size:11px;color:var(--nb-muted);margin-right:6px">VIRTUAL CHASSIS ({{ $nb['virtual_chassis_name'] ?: 'Stack' }}):</strong>
                                    @foreach($vcPeers as $peer)
                                        <span class="nb-hop">
                                            @if($peer['is_current'])
                                                <strong>{{ $peer['name'] }} {{ $peer['position'] }}</strong> <span class="label label-info" style="font-size:11px">This device</span>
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
                                                        <td><span class="label {{ $vmCls }}" style="font-size:11px">{{ $vm['status_label'] }}</span></td>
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
                    @php
                        $contactsIncomplete = !empty($data['contactsIncomplete']);
                        $imagesIncomplete = !empty($data['imagesIncomplete']);
                        $contactsState = (string) ($data['contacts_state'] ?? 'ok');
                        $imagesState = (string) ($data['images_state'] ?? 'ok');
                    @endphp
                    @if($rackElevation !== null || count($images) > 0 || count($contacts) > 0 || $contactsIncomplete || $imagesIncomplete || $contactsState !== 'ok' || $imagesState !== 'ok' || $wContacts || $wDevice)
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
                                @if($contactsState === 'no_permission')
                                    <div class="alert alert-warning" style="padding:6px 10px;margin-bottom:8px;font-size:12px">
                                        <i class="fa fa-exclamation-triangle"></i> No permission to read contacts (HTTP 401/403).
                                    </div>
                                @elseif($contactsState === 'failed')
                                    <div class="alert alert-danger" style="padding:6px 10px;margin-bottom:8px;font-size:12px">
                                        <i class="fa fa-exclamation-triangle"></i> Could not load contacts.
                                    </div>
                                @elseif($contactsState === 'not_installed')
                                    <p class="text-muted" style="font-size:12px;margin:0 0 8px">Contacts endpoint is not installed on this Nautobot server.</p>
                                @elseif($contactsIncomplete)
                                    <div class="alert alert-warning" style="padding:6px 10px;margin-bottom:8px;font-size:12px">
                                        <i class="fa fa-exclamation-triangle"></i> Some contacts could not be loaded.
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
                                                            <span class="label label-default" style="font-size:11px;margin-left:4px">{{ $ct['scope'] }}</span>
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
                            @if($rackElevation !== null || count($images) > 0 || $imagesIncomplete || $imagesState !== 'ok' || $wDevice)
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

                                    @if($imagesState === 'no_permission')
                                        <div class="alert alert-warning" style="padding:6px 10px;margin-bottom:8px;font-size:12px">
                                            <i class="fa fa-exclamation-triangle"></i> No permission to read photos (HTTP 401/403).
                                        </div>
                                    @elseif($imagesState === 'failed')
                                        <div class="alert alert-danger" style="padding:6px 10px;margin-bottom:8px;font-size:12px">
                                            <i class="fa fa-exclamation-triangle"></i> Could not load photos.
                                        </div>
                                    @elseif($imagesState === 'not_installed')
                                        <p class="text-muted" style="font-size:12px;margin:0 0 8px">Image attachments endpoint is not installed on this Nautobot server.</p>
                                    @elseif($imagesIncomplete)
                                        <div class="alert alert-warning" style="padding:6px 10px;margin-bottom:8px;font-size:12px">
                                            <i class="fa fa-exclamation-triangle"></i> Some photos could not be loaded.
                                        </div>
                                    @endif
                                    @if(count($images) > 0)
                                        <div style="font-size:11px;font-weight:600;color:var(--nb-muted);margin-bottom:6px;text-transform:uppercase">Attached Photos (Device / Rack / Location)</div>
                                        <div style="display:flex;flex-wrap:wrap;gap:8px">
                                            @foreach($images as $img)
                                                @php
                                                    $imgProxyPath = $img['proxy_url'] . (str_contains($img['proxy_url'], '?') ? '&' : '?') . 'device=' . (int) $device->device_id;
                                                    $directImgUrl = $img['nautobot_url'] !== '' ? $img['nautobot_url'] : url($imgProxyPath);
                                                @endphp
                                                <div style="position:relative;display:inline-block">
                                                    <a href="{{ $directImgUrl }}" target="_blank" rel="noopener" style="display:block;border:1px solid var(--nb-border);border-radius:6px;overflow:hidden;width:128px;text-decoration:none;color:inherit">
                                                        <img src="{{ url($imgProxyPath) }}" data-nb-fallback="{{ $img['nautobot_url'] }}" alt="{{ $img['name'] }}" loading="lazy" style="width:128px;height:82px;object-fit:cover;display:block;background:var(--nb-stripe)" onerror="if(!this.dataset.nbTried && this.dataset.nbFallback){this.dataset.nbTried='1';this.src=this.dataset.nbFallback;}else{this.style.display='none';this.nextElementSibling.style.display='flex';}">
                                                        <div style="display:none;width:128px;height:82px;align-items:center;justify-content:center;flex-direction:column;gap:4px;background:var(--nb-stripe);color:var(--nb-muted);font-size:11px">
                                                            <i class="fa fa-picture-o fa-lg"></i>
                                                            <span>Open in Nautobot ↗</span>
                                                        </div>
                                                        <div style="padding:4px 6px;font-size:11px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis" title="{{ $img['name'] }}">
                                                            <span class="label label-default" style="font-size:11px">{{ $img['scope'] }}</span> {{ $img['name'] }}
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
                                    @if(($gc['state'] ?? '') === 'no_permission')
                                        <span class="label label-warning" style="margin-left:6px">No permission</span>
                                    @elseif(($gc['state'] ?? '') === 'failed')
                                        <span class="label label-danger" style="margin-left:6px">Could not load</span>
                                    @elseif(!$gc['installed'])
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
                                            $gcRemediationJob = \LibreNMS\Plugins\Nautobot\Services\NautobotDataService::resolveGoldenConfigRemediationJob(
                                                (string) \LibreNMS\Plugins\Nautobot\Services\SettingsStore::get('golden_config_remediation_job', ''),
                                                $allowedJobs
                                            );
                                        }
                                    @endphp
                                    @if($gcRemediationJob !== null)
                                        <button type="button" class="btn btn-warning btn-xs" data-nb-run-job="{{ $gcRemediationJob }}" data-nb-confirm-job="1" data-nb-device-name="{{ $nb['name'] ?? $device->hostname }}"><i class="fa fa-play"></i> Run {{ $gcRemediationJob }}</button>
                                    @endif
                                    @if(!empty($gc['ui_url']))
                                        <a href="{{ $gc['ui_url'] }}" target="_blank" rel="noopener" class="btn btn-default btn-xs">View in Nautobot ↗</a>
                                    @endif
                                </div>
                            </h4>
                            @if(($gc['state'] ?? '') === 'no_permission')
                                <p class="text-warning" style="font-size:12px;margin:0">No permission to read Golden Config compliance (HTTP 401/403).</p>
                            @elseif(($gc['state'] ?? '') === 'failed')
                                <p class="text-danger" style="font-size:12px;margin:0">Could not load Golden Config compliance{{ !empty($gc['truncated']) ? ' (incomplete results)' : '' }}.</p>
                            @elseif(!$gc['installed'])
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
                                                        @if(!empty($row['redacted']))
                                                            <div class="text-muted" style="font-size:11px">
                                                                <i class="fa fa-lock"></i> Configuration text is visible to administrators only
                                                                ({{ (int) ($row['missing_lines'] ?? 0) }} missing lines, {{ (int) ($row['extra_lines'] ?? 0) }} extra lines).
                                                            </div>
                                                        @elseif(!$row['compliant'] && ($row['missing'] !== '' || $row['extra'] !== ''))
                                                            <details>
                                                                <summary style="cursor:pointer;font-size:11px">Show Missing / Extra lines</summary>
                                                                @if($row['missing'] !== '')
                                                                    <div style="font-size:11px;margin-top:4px;color:var(--nb-err)"><strong>Missing (expected by Golden Config):</strong></div>
                                                                    <pre class="nb-diff">{{ $row['missing'] }}</pre>
                                                                @endif
                                                                @if($row['extra'] !== '')
                                                                    <div style="font-size:11px;margin-top:4px;color:var(--nb-warn)"><strong>Extra (present on device, not in intended):</strong></div>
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
                            @if(($dlm['state'] ?? '') === 'no_permission')
                                <p class="text-warning" style="font-size:12px;margin:0">No permission to read Device Lifecycle data (HTTP 401/403).</p>
                            @elseif(($dlm['state'] ?? '') === 'failed')
                                <p class="text-danger" style="font-size:12px;margin:0">Could not load Device Lifecycle data.</p>
                            @elseif(!$dlm['installed'])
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
                                                        @if($vs['preferred']) <span class="label label-primary" style="font-size:11px;margin-left:4px">Preferred</span> @endif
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
                                                        @if($imgf['default_image']) <span class="label label-info" style="font-size:11px;margin-left:4px">Default</span> @endif
                                                    </td>
                                                    <td><code>{{ $imgf['version'] ?: '—' }}</code></td>
                                                    <td>{{ $imgf['size'] ?: '—' }}</td>
                                                    <td><code style="font-size:11px;word-break:break-all">{{ $imgf['checksum'] ?: '—' }}</code></td>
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
                            @if(array_key_exists('maintenances_complete', $circuits) && empty($circuits['maintenances_complete']))
                                <div class="alert alert-warning" style="padding:8px 12px;margin-bottom:10px;font-size:12px">
                                    <i class="fa fa-exclamation-triangle"></i> Could not load all circuit maintenance notices.
                                </div>
                            @endif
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
                                    @if(($vpn['state'] ?? '') === 'no_permission')
                                        <span class="label label-warning" style="margin-left:6px">No permission</span>
                                    @elseif(($vpn['state'] ?? '') === 'failed')
                                        <span class="label label-danger" style="margin-left:6px">Could not load</span>
                                    @elseif(empty($vpn['available']))
                                        <span class="label label-default" style="margin-left:6px">Not installed</span>
                                    @endif
                                </span>
                            </h4>
                            @if(($vpn['state'] ?? '') === 'no_permission')
                                <p class="text-warning" style="font-size:12px;margin:0">No permission to read VPN tunnels (HTTP 401/403).</p>
                            @elseif(($vpn['state'] ?? '') === 'failed')
                                <p class="text-danger" style="font-size:12px;margin:0">Could not load VPN tunnels from Nautobot.</p>
                            @elseif(empty($vpn['available']))
                                <p class="text-muted" style="font-size:12px;margin:0">VPN tunnels endpoint is not installed on this Nautobot server.</p>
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
                                                            <br><span class="label {{ $optCls }}" style="font-size:11px;margin-top:2px;display:inline-block" title="Live LibreNMS SFP/DOM Optical Power"><i class="fa fa-bolt"></i> {{ $cb['optical']['label'] }}</span>
                                                        @endif
                                                    </td>
                                                    <td>
                                                        @if($cb['cable_color'] !== '')<span class="nb-cable-dot" style="background:#{{ ltrim($cb['cable_color'], '#') }}"></span>@endif
                                                        @if(!empty($cb['cable_has_distinct_labels']))
                                                            @if($cb['cable_url'] !== '')
                                                                <a href="{{ $cb['cable_url'] }}" target="_blank" rel="noopener"><span class="label label-default" style="font-size:11px">A</span> {{ $cb['cable_label_a'] }} <span class="text-muted">·</span> <span class="label label-default" style="font-size:11px">B</span> {{ $cb['cable_label_b'] }}</a>
                                                            @else
                                                                <span class="label label-default" style="font-size:11px">A</span> {{ $cb['cable_label_a'] }} <span class="text-muted">·</span> <span class="label label-default" style="font-size:11px">B</span> {{ $cb['cable_label_b'] }}
                                                            @endif
                                                        @elseif($cb['cable_url'] !== '')
                                                            <a href="{{ $cb['cable_url'] }}" target="_blank" rel="noopener">{{ ($cb['cable_label_a'] ?? '') ?: ($cb['cable_label'] ?: 'Cable') }}</a>
                                                        @else
                                                            {{ ($cb['cable_label_a'] ?? '') ?: ($cb['cable_label'] ?: '—') }}
                                                        @endif
                                                        @if(!empty($cb['confidence']) && is_array($cb['confidence']))
                                                            <br><span class="label {{ $cb['confidence']['badge'] ?? 'label-default' }}" style="font-size:11px;margin-top:2px;display:inline-block" title="{{ $cb['confidence']['tooltip'] ?? '' }}">{{ $cb['confidence']['label'] ?? '' }}</span>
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
                        $lldpNotSeen = $lldpAudit['not_seen'] ?? [];
                        $lldpMatched = (int) ($lldpAudit['matched'] ?? 0);
                        $lldpIssues = count($lldpUndoc) + count($lldpMis);
                        $lldpExpandCount = $lldpIssues + count($lldpNotSeen);
                        $lldpTotal = $lldpMatched + $lldpExpandCount;
                    @endphp
                    @if(!empty($lldpAudit['enabled']) && $lldpTotal > 0)
                        <div class="nb-card" id="nb-lldp-audit-card">
                            <h4 style="margin-bottom:0">
                                <span><i class="fa fa-code-fork"></i> LLDP / CDP vs. Nautobot Cable Audit</span>
                                <span style="display:flex;gap:6px;align-items:center;flex-wrap:wrap">
                                    @php $lldpAliasMatched = (int) ($lldpAudit['matched_via_alias'] ?? 0); @endphp
                                    <span class="label label-success" @if($lldpAliasMatched > 0) title="{{ $lldpAliasMatched }} resolved via device binding / IP alias" @endif>{{ $lldpMatched }} matched</span>
                                    @if(count($lldpUndoc) > 0)<span class="label label-warning">{{ count($lldpUndoc) }} undocumented</span>@endif
                                    @if(count($lldpMis) > 0)<span class="label label-danger">{{ count($lldpMis) }} mismatched</span>@endif
                                    @if(count($lldpNotSeen) > 0)<span class="label label-default" title="Port is up with a documented cable, but no LLDP/CDP neighbor was seen — many devices do not send LLDP.">{{ count($lldpNotSeen) }} not seen</span>@endif
                                    @if($lldpExpandCount > 0)
                                        <button type="button" class="btn btn-default btn-xs" id="nb-lldp-toggle" data-nb-lldp-count="{{ $lldpExpandCount }}">
                                            <i class="fa fa-chevron-down"></i> Show Ports ({{ $lldpExpandCount }})
                                        </button>
                                    @endif
                                </span>
                            </h4>
                            <div id="nb-lldp-msg" role="status" aria-live="polite" style="font-size:12px;margin-top:8px" hidden></div>
                            @if($lldpExpandCount === 0)
                                <p class="text-muted" style="font-size:12px;margin:8px 0 0">All {{ $lldpMatched }} active LLDP/CDP neighbor(s) match documented Nautobot cables.</p>
                            @else
                                <div id="nb-lldp-body" hidden style="margin-top:10px">
                                    @if($lldpExpandCount > 5)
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
                                        @if($wCables)
                                            <div id="nb-lldp-bulk-msg" class="nb-lldp-inline-msg" role="status" aria-live="polite" hidden></div>
                                        @endif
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
                                        <div style="font-size:11px;font-weight:700;color:var(--nb-err);text-transform:uppercase;margin-bottom:4px">Mismatched Links (Nautobot cable differs from live LLDP/CDP)</div>
                                        <div class="table-responsive">
                                            <table class="nb-table">
                                                <thead><tr><th>Local Interface</th><th>Nautobot Documented</th><th>Live LLDP/CDP Sees</th>@if($wLldpUpdate)<th class="text-right">Action</th>@endif</tr></thead>
                                                <tbody>
                                                    @foreach($lldpMis as $ml)
                                                        <tr data-nb-lldp-row>
                                                            <td><code>{{ $ml['local_port'] }}</code></td>
                                                            <td>{{ $ml['nautobot_remote'] ?? '—' }}</td>
                                                            <td><strong>{{ $ml['remote_device'] }}</strong> : <code>{{ $ml['remote_port'] }}</code> <span class="label label-default" style="font-size:11px">{{ $ml['protocol'] }}</span></td>
                                                            @if($wLldpUpdate)
                                                                <td class="text-right text-nowrap">
                                                                    <button type="button" class="btn btn-warning btn-xs"
                                                                        data-nb-lldp-update
                                                                        data-nb-local-if="{{ $ml['local_port'] }}"
                                                                        data-nb-nb-remote="{{ $ml['nautobot_remote'] ?? '—' }}"
                                                                        data-nb-cable-id="{{ $ml['cable_id'] ?? '' }}"
                                                                        data-nb-remote-dev="{{ $ml['remote_device'] }}"
                                                                        data-nb-remote-port="{{ $ml['remote_port'] }}"
                                                                        data-nb-proto="{{ $ml['protocol'] }}">
                                                                        <i class="fa fa-refresh"></i> Update in Nautobot
                                                                    </button>
                                                                </td>
                                                            @endif
                                                        </tr>
                                                    @endforeach
                                                </tbody>
                                            </table>
                                        </div>
                                    @endif
                                    @if(count($lldpNotSeen) > 0)
                                        <div style="font-size:11px;font-weight:700;color:var(--nb-muted);text-transform:uppercase;margin:{{ $lldpIssues > 0 ? '12px' : '0' }} 0 4px">Not seen (documented cable, port is up, no LLDP/CDP neighbor — many devices do not send LLDP)</div>
                                        <div class="table-responsive">
                                            <table class="nb-table">
                                                <thead><tr><th>Local Interface</th><th>Nautobot Documented</th><th>Status</th></tr></thead>
                                                <tbody>
                                                    @foreach($lldpNotSeen as $nsl)
                                                        <tr data-nb-lldp-row>
                                                            <td>
                                                                @if(!empty($nsl['local_port_url']))
                                                                    <a href="{{ url($nsl['local_port_url']) }}"><code>{{ $nsl['local_port'] }}</code></a>
                                                                @else
                                                                    <code>{{ $nsl['local_port'] }}</code>
                                                                @endif
                                                            </td>
                                                            <td>{{ $nsl['nautobot_remote'] ?? '—' }}</td>
                                                            <td><span class="label label-default">Not seen</span></td>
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
                    @php
                        $jrState = (string) ($jobHistory['state'] ?? 'ok');
                        $jrNote = trim((string) ($jobHistory['note'] ?? ''));
                        $jrScanned = (int) ($jobHistory['scanned_count'] ?? 0);
                    @endphp
                    @if(!empty($jobHistory['enabled']) && (count($jobHistory['items']) > 0 || $jrNote !== '' || $jrState !== 'ok'))
                        <div class="nb-card">
                            <h4><span><i class="fa fa-cogs"></i> Nautobot Jobs &amp; Automation History ({{ count($jobHistory['items']) }})</span></h4>
                            @if($jrState === 'no_permission')
                                <p class="text-warning" style="font-size:12px;margin:0">No permission to read Nautobot job results (HTTP 401/403).</p>
                            @elseif($jrState === 'failed')
                                <p class="text-danger" style="font-size:12px;margin:0">Could not load Nautobot job results.</p>
                            @elseif($jrState === 'not_installed')
                                <p class="text-muted" style="font-size:12px;margin:0">Nautobot job results endpoint is not installed.</p>
                            @elseif(count($jobHistory['items']) === 0)
                                <p class="text-muted" style="font-size:12px;margin:0">No jobs for this device in the latest {{ $jrScanned }} jobs.</p>
                            @else
                                @if($jrNote !== '')
                                    <p class="text-muted" style="font-size:11px;margin:0 0 6px">{{ $jrNote }}</p>
                                @endif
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
                            @endif
                        </div>
                    @endif

                    {{-- 6b. Dynamic Groups & Config Context (JSON) --}}
                    @if(!empty($contextInfo['enabled']) && (count($contextInfo['dynamic_groups']) > 0 || !empty($contextInfo['config_context']) || !empty($contextInfo['dynamic_groups_note']) || $wNotes))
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
                            @if(!empty($contextInfo['dynamic_groups_note']))
                                <p class="text-muted" style="font-size:12px;margin:0 0 8px"><i class="fa fa-info-circle"></i> {{ $contextInfo['dynamic_groups_note'] }}</p>
                            @endif
                            @if(!empty($contextInfo['config_context_redacted']))
                                <div class="text-muted" style="font-size:12px;margin-top:8px">
                                    <i class="fa fa-lock"></i> Configuration text is visible to administrators only.
                                </div>
                            @elseif(!empty($contextInfo['config_context']))
                                <details>
                                    <summary style="cursor:pointer;font-size:12px;font-weight:600">Show Rendered Config Context (JSON)</summary>
                                    <pre class="nb-diff" style="max-height:320px;margin-top:8px">{{ $contextInfo['config_context'] }}</pre>
                                </details>
                            @endif
                        </div>
                    @endif

                    @php
                        $ntState = (string) ($data['notes_state'] ?? 'ok');
                        $chState = (string) ($data['changes_state'] ?? 'ok');
                        $ntHasStateWarn = in_array($ntState, ['no_permission', 'failed', 'not_installed'], true)
                            || in_array($chState, ['no_permission', 'failed', 'not_installed'], true);
                    @endphp
                    @if(count($notes) > 0 || count($changes) > 0 || count($allowedJobs) > 0 || $wNotes || $ntHasStateWarn)
                        <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(320px, 1fr));gap:14px;margin-bottom:14px">
                            @if(count($notes) > 0 || count($changes) > 0 || $wNotes || $ntHasStateWarn)
                                <div class="nb-card" style="margin-bottom:0">
                                    <h4><span><i class="fa fa-history"></i> Recent Nautobot Notes &amp; Changes</span></h4>
                                    @if($ntState === 'no_permission')<p class="text-warning" style="font-size:11px;margin:0 0 6px">No permission to read notes (HTTP 401/403).</p>@elseif($ntState === 'failed')<p class="text-danger" style="font-size:11px;margin:0 0 6px">Could not load notes.</p>@elseif($ntState === 'not_installed')<p class="text-muted" style="font-size:11px;margin:0 0 6px">Notes endpoint not installed.</p>@endif
                                    @if($chState === 'no_permission')<p class="text-warning" style="font-size:11px;margin:0 0 6px">No permission to read change log (HTTP 401/403).</p>@elseif($chState === 'failed')<p class="text-danger" style="font-size:11px;margin:0 0 6px">Could not load change log.</p>@elseif($chState === 'not_installed')<p class="text-muted" style="font-size:11px;margin:0 0 6px">Change log endpoint not installed.</p>@endif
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
                                                <div style="border-left:3px solid var(--nb-info);padding:4px 8px;margin-bottom:6px;font-size:12px">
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
                <div id="nb-ports" role="tabpanel" aria-labelledby="nb-tab-btn-ports" data-nb-port-check-url="{{ route('device.nautobot.port_check', ['device' => $device->device_id]) }}" hidden>
                    <p class="text-muted" style="font-size:13px;margin:0">Open this tab to run a read-only port check against Nautobot.</p>
                </div>
            </div>
        </div>
    </div>
</div>

@include('nautobot::device.tabs.partials._scripts')
</x-device.page>
@endsection
