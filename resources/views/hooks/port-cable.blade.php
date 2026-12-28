@php
    $configured = !empty($info['configured']);
    $foundDevice = !empty($info['found_device']);
    $foundIface = !empty($info['found_interface']);
    $cable = $info['cable'] ?? null;
    $portDrift = $info['portDrift'] ?? [];
    $portReconciliation = $info['portReconciliation'] ?? [];
    $portCircuit = $info['circuit'] ?? null;
    $error = $info['error'] ?? null;
    $writeSafe = (bool) ($info['write_safe'] ?? true);
    $canWriteCable = $writeSafe && \LibreNMS\Plugins\Nautobot\Services\SettingsStore::canWrite(auth()->user(), 'cables');
@endphp
<div class="nb-port-wrap" data-nautobot-port-cable>
    <style>
        .nb-port-wrap { --nbp-border:#e2e8f0; --nbp-card:#ffffff; --nbp-sub:#f8fafc; --nbp-muted:#64748b; --nbp-ink:#1e293b; --nbp-accent:#2563eb; margin:12px 0; }
        .dark .nb-port-wrap { --nbp-border:#323944; --nbp-card:#1b2028; --nbp-sub:#14181f; --nbp-muted:#8b95a5; --nbp-ink:#e2e8f0; --nbp-accent:#58a6ff; }
        .nbp-grid { display:grid; grid-template-columns:1fr 1.15fr; gap:14px; }
        @media (max-width: 960px) { .nbp-grid { grid-template-columns:1fr; } }
        .nbp-card { border:1px solid var(--nbp-border); border-radius:8px; background:var(--nbp-card); overflow:hidden; margin-bottom:14px; }
        .nbp-card-head { display:flex; justify-content:space-between; align-items:center; padding:9px 14px; border-bottom:1px solid var(--nbp-border); font-size:11px; font-weight:700; letter-spacing:.04em; text-transform:uppercase; color:var(--nbp-muted); }
        .nbp-kv-table { width:100%; border-collapse:collapse; font-size:12px; }
        .nbp-kv-table td { padding:8px 14px; border-bottom:1px solid var(--nbp-border); color:var(--nbp-ink); }
        .nbp-kv-table tr:last-child td { border-bottom:0; }
        .nbp-kv-table td:first-child { width:34%; color:var(--nbp-muted); font-weight:600; }
        .nbp-conn-grid { display:grid; grid-template-columns:1fr 1fr; }
        .nbp-conn-col { padding:10px 14px; border-right:1px solid var(--nbp-border); }
        .nbp-conn-col:last-child { border-right:0; }
        .nbp-conn-sub { font-size:11px; color:var(--nbp-muted); margin-bottom:8px; font-weight:600; }
        .nbp-lane-row { padding:8px 0; border-bottom:1px solid var(--nbp-border); font-size:12px; }
        .nbp-lane-row:last-child { border-bottom:0; }
        .nbp-pill { display:inline-block; padding:2px 8px; border-radius:4px; font-size:11px; font-weight:600; }
        .nbp-svg-box { padding:14px; background:var(--nbp-sub); overflow-x:auto; }
        .nbp-hop { display:inline-flex; align-items:center; gap:6px; padding:4px 9px; border-radius:5px; background:var(--nbp-card); border:1px solid var(--nbp-border); margin:3px 3px 3px 0; font-size:12px; }
        .nbp-vtrace { display:flex; flex-direction:column; align-items:center; padding:12px 10px; background:var(--nbp-sub); }
        .nbp-vt-node { min-width:240px; max-width:320px; width:100%; border:1px solid var(--nbp-border); border-radius:7px; background:var(--nbp-card); padding:8px 12px; text-align:center; }
        .nbp-vt-dev { font-size:12px; font-weight:700; color:var(--nbp-accent); }
        .nbp-vt-sub { font-size:10px; color:var(--nbp-muted); }
        .nbp-vt-port { margin-top:5px; padding:4px 8px; border-radius:5px; border:1px solid var(--nbp-border); background:var(--nbp-sub); font-size:11px; font-weight:650; color:var(--nbp-ink); }
        .nbp-vt-port.origin { border:2px solid #22c55e; }
        .nbp-vt-seg { display:flex; align-items:center; justify-content:center; width:100%; max-width:540px; min-height:64px; position:relative; }
        .nbp-vt-line { width:6px; min-height:64px; border-radius:3px; border:1px solid rgba(0,0,0,.2); }
        .nbp-vt-meta { position:absolute; left:calc(50% + 14px); text-align:left; font-size:11px; line-height:1.35; max-width:230px; }
    </style>

    @if(!$configured)
        <div class="alert alert-info" style="margin:0">
            <strong>Nautobot is not configured.</strong> Set <code>NAUTOBOT_URL</code> and <code>NAUTOBOT_TOKEN</code> in <code>/opt/librenms/.env</code>.
        </div>
    @elseif($error)
        <div class="alert alert-danger" style="margin:0">
            <strong>Nautobot API error:</strong> {{ $error }}
        </div>
    @elseif(!$foundDevice)
        <div class="alert alert-warning" style="margin:0">
            No matching device found in Nautobot for <code>{{ $port->device->hostname ?? '' }}</code>.
        </div>
    @elseif(!$foundIface)
        <div class="alert alert-warning" style="margin:0">
            Interface <code>{{ $port->ifName ?: $port->ifDescr }}</code> was not found on <strong>{{ $info['device']['name'] ?? '' }}</strong> in Nautobot.
        </div>
    @else
        {{-- Port Intent vs. Live Drift Alert --}}
        @if(count($portDrift) > 0)
            <div class="alert alert-warning" style="padding:8px 12px;margin-bottom:12px;font-size:12px">
                <strong><i class="fa fa-exchange"></i> Port Intent vs. Live Drift:</strong>
                @foreach($portDrift as $pd)
                    <span class="nbp-pill" style="background:{{ $pd['severity'] === 'danger' ? '#dc2626' : '#d97706' }};color:#fff;margin-left:6px">
                        {{ $pd['field'] }}: Nautobot "{{ $pd['nautobot'] }}" vs. Live "{{ $pd['librenms'] }}"
                    </span>
                    @if($canWriteCable && strcasecmp((string) $pd['field'], 'Description') === 0 && !empty($info['interface']['id']))
                        <button type="button" class="btn btn-default btn-xs" style="margin-left:6px" id="nbp-sync-desc" data-nbp-if-id="{{ $info['interface']['id'] }}" data-nbp-val="{{ $pd['librenms'] }}"><i class="fa fa-upload"></i> Push to Nautobot</button>
                    @endif
                @endforeach
                <span id="nbp-sync-msg" style="margin-left:8px;font-size:11px" hidden></span>
            </div>
            @if($canWriteCable && !empty($info['interface']['id']))
                <script>
                (function(){
                    const btn = document.getElementById('nbp-sync-desc');
                    if (!btn) return;
                    const ep = @json(url('/device/'.($port->device_id ?? 0).'/nautobot/sync-drift'));
                    const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
                    btn.addEventListener('click', async () => {
                        const msg = document.getElementById('nbp-sync-msg');
                        btn.disabled = true;
                        if (msg) { msg.hidden = false; msg.textContent = 'Pushing to Nautobot…'; }
                        try {
                            const r = await fetch(ep, {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
                                body: JSON.stringify({ field: 'port_description', interface_id: btn.dataset.nbpIfId, value: btn.dataset.nbpVal }),
                            });
                            const d = await r.json();
                            if (!r.ok || !d.ok) throw new Error(d.message || 'Sync failed');
                            window.location.reload();
                        } catch (e) {
                            if (msg) {
                                msg.hidden = false;
                                msg.textContent = '';
                                const sp = document.createElement('span');
                                sp.className = 'text-danger';
                                sp.textContent = String(e.message || 'Error');
                                msg.appendChild(sp);
                            }
                            btn.disabled = false;
                        }
                    });
                })();
                </script>
            @endif
        @endif

        {{-- Full Read-Only Interface Reconciliation Matrix (3.3) --}}
        @if(count($portReconciliation) > 0)
            <div class="nbp-card">
                <div class="nbp-card-head">
                    <span><i class="fa fa-check-square-o"></i> Interface Intent Reconciliation (Read-Only)</span>
                    <span style="text-transform:none;font-weight:500">Nautobot Intent vs. LibreNMS Observation</span>
                </div>
                <table class="nbp-kv-table">
                    <thead>
                        <tr style="border-bottom:1px solid var(--nbp-border);font-size:11px;color:var(--nbp-muted)">
                            <th style="padding:7px 14px">Attribute</th>
                            <th style="padding:7px 14px">Nautobot Intent</th>
                            <th style="padding:7px 14px">LibreNMS Observed</th>
                            <th style="padding:7px 14px;text-align:right">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($portReconciliation as $pr)
                            @php
                                $prBg = $pr['status'] === 'match' ? '#16a34a' : ($pr['status'] === 'drift' ? ($pr['severity'] === 'danger' ? '#dc2626' : '#d97706') : '#64748b');
                                $prLbl = $pr['status'] === 'match' ? 'Match' : ($pr['status'] === 'drift' ? 'Drift' : 'Partial');
                            @endphp
                            <tr>
                                <td>{{ $pr['attribute'] }}</td>
                                <td><code>{{ $pr['nautobot'] }}</code></td>
                                <td><code>{{ $pr['librenms'] }}</code></td>
                                <td style="text-align:right"><span class="nbp-pill" style="background:{{ $prBg }};color:#fff">{{ $prLbl }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        {{-- WAN / ISP Circuit Context on this Port --}}
        @if($portCircuit !== null)
            <div class="nbp-card">
                <div class="nbp-card-head">
                    <span><i class="fa fa-globe"></i> WAN / ISP Circuit on this Port</span>
                    @if(!empty($portCircuit['url']))
                        <a href="{{ $portCircuit['url'] }}" target="_blank" rel="noopener" style="text-transform:none">Open Circuit in Nautobot ↗</a>
                    @endif
                </div>
                <div style="padding:10px 14px;font-size:12px;display:flex;flex-wrap:wrap;gap:16px;align-items:center">
                    <div><span style="color:var(--nbp-muted)">Circuit ID:</span> <strong>{{ $portCircuit['cid'] }}</strong></div>
                    <div><span style="color:var(--nbp-muted)">Provider:</span> <strong>{{ $portCircuit['provider'] }}</strong>@if(!empty($portCircuit['provider_portal'])) <a href="{{ $portCircuit['provider_portal'] }}" target="_blank" rel="noopener">(Portal ↗)</a>@endif</div>
                    @if(!empty($portCircuit['commit_rate']) || !empty($portCircuit['port_speed']))
                        <div><span style="color:var(--nbp-muted)">CIR / Speed:</span> <strong>{{ $portCircuit['commit_rate'] ?: $portCircuit['port_speed'] }}</strong></div>
                    @endif
                    @if(!empty($portCircuit['provider_account']))
                        <div><span style="color:var(--nbp-muted)">Account:</span> <code>{{ $portCircuit['provider_account'] }}</code></div>
                    @endif
                    @if(!empty($portCircuit['provider_noc']))
                        <div><span style="color:var(--nbp-muted)">NOC:</span> {{ $portCircuit['provider_noc'] }}</div>
                    @endif
                </div>
                @if(!empty($portCircuit['maintenances']))
                    <div style="padding:8px 14px;border-top:1px solid var(--nbp-border);background:rgba(217,119,6,.12);font-size:12px">
                        <strong><i class="fa fa-wrench"></i> Active / Upcoming Circuit Maintenances:</strong>
                        @foreach($portCircuit['maintenances'] as $pm)
                            <div style="margin-top:3px"><strong>{{ $pm['name'] }}</strong> ({{ $pm['status'] }}) · {{ $pm['start_time'] }} → {{ $pm['end_time'] }}</div>
                        @endforeach
                    </div>
                @endif
            </div>
        @endif

        @if($cable === null)
            <div class="alert alert-info" style="margin:0">
                No cable is attached to <code>{{ $info['interface']['name'] ?? $port->ifName }}</code> in Nautobot.
                @if(!empty($info['device']['ui_url']))
                    <a href="{{ $info['device']['ui_url'] }}" target="_blank" rel="noopener" style="margin-left:8px">Open device in Nautobot ↗</a>
                @endif
            </div>
        @else
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;flex-wrap:wrap;gap:8px">
            <span style="font-size:12px;color:var(--nbp-muted)">
                <i class="fa fa-sitemap"></i> Nautobot Cable for <code>{{ $info['interface']['name'] ?? $port->ifName }}</code>
            </span>
            <div style="display:flex;gap:6px">
                @if($canWriteCable && !empty($cable['id']))
                    <button type="button" class="btn btn-default btn-xs" id="nbp-open-edit"><i class="fa fa-pencil"></i> Edit Cable</button>
                @endif
                @if(!empty($cable['ui_url']))
                    <a href="{{ $cable['ui_url'] }}" target="_blank" rel="noopener" class="btn btn-warning btn-xs"><i class="fa fa-external-link"></i> Open Cable in Nautobot</a>
                @endif
            </div>
        </div>

        @if($canWriteCable && !empty($cable['id']))
            @php
                $pLenParts = explode(' ', trim((string) ($cable['length'] ?? '')), 2);
                $pLenNum = is_numeric($pLenParts[0] ?? '') ? $pLenParts[0] : '';
                $pLenUnit = $pLenParts[1] ?? 'm';
            @endphp
            <div class="nbp-card" id="nbp-edit-panel" hidden>
                <div class="nbp-card-head">
                    <span><i class="fa fa-pencil"></i> Edit Cable in Nautobot</span>
                    <button type="button" class="btn btn-default btn-xs" id="nbp-edit-close">Close</button>
                </div>
                <div style="padding:12px 14px">
                    <div class="row" style="margin-bottom:8px">
                        <div class="col-md-3"><label style="font-size:11px">Cable Label (Side A)</label><input type="text" class="form-control input-sm" id="nbp-ed-label-a" value="{{ $cable['label_a'] ?? $cable['label'] ?? '' }}" placeholder="Same as Side B if blank"></div>
                        <div class="col-md-3"><label style="font-size:11px">Cable Label (Side B)</label><input type="text" class="form-control input-sm" id="nbp-ed-label-b" value="{{ !empty($cable['has_distinct_labels']) ? ($cable['label_b'] ?? '') : '' }}" placeholder="Same as Side A if blank"></div>
                        <div class="col-md-3"><label style="font-size:11px">Cable Type</label><input type="text" class="form-control input-sm" id="nbp-ed-type" value="{{ $cable['type'] ?? '' }}" placeholder="cat6a, smf-os2…"></div>
                        <div class="col-md-3">
                            <label style="font-size:11px">Color (Hex)</label>
                            <input type="text" class="form-control input-sm" id="nbp-ed-color" value="{{ ltrim((string) ($cable['color'] ?? ''), '#') }}" placeholder="3b82f6">
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-4">
                            <label style="font-size:11px">Length</label>
                            <div style="display:flex;gap:4px">
                                <input type="number" class="form-control input-sm" id="nbp-ed-len" value="{{ $pLenNum }}" min="0">
                                <select class="form-control input-sm" id="nbp-ed-unit" style="width:66px">
                                    @foreach(['m','cm','ft','in'] as $u)
                                        <option value="{{ $u }}" {{ $pLenUnit === $u ? 'selected' : '' }}>{{ $u }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <label style="font-size:11px">Status</label>
                            <select class="form-control input-sm" id="nbp-ed-status">
                                @foreach(['Connected','Planned','Decommissioning'] as $st)
                                    <option value="{{ $st }}" {{ strcasecmp((string) ($cable['status'] ?? ''), $st) === 0 ? 'selected' : '' }}>{{ $st }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-4" style="padding-top:20px;text-align:right">
                            <button type="button" class="btn btn-primary btn-sm" id="nbp-ed-save"><i class="fa fa-save"></i> Save to Nautobot</button>
                        </div>
                    </div>
                    <div id="nbp-ed-msg" style="margin-top:6px;font-size:12px" hidden></div>
                </div>
            </div>
            <script>
            (function(){
                const panel = document.getElementById('nbp-edit-panel');
                const endpoint = @json(url('/device/'.($port->device_id ?? 0).'/nautobot/cable/'.$cable['id']));
                const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
                document.getElementById('nbp-open-edit')?.addEventListener('click', () => { if (panel) panel.hidden = !panel.hidden; });
                document.getElementById('nbp-edit-close')?.addEventListener('click', () => { if (panel) panel.hidden = true; });
                document.getElementById('nbp-ed-save')?.addEventListener('click', async () => {
                    const msg = document.getElementById('nbp-ed-msg');
                    if (msg) { msg.hidden = false; msg.textContent = 'Saving to Nautobot…'; }
                    try {
                        const resp = await fetch(endpoint, {
                            method: 'PATCH',
                            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
                            body: JSON.stringify({
                                label_a: document.getElementById('nbp-ed-label-a').value,
                                label_b: document.getElementById('nbp-ed-label-b').value,
                                type: document.getElementById('nbp-ed-type').value,
                                color: document.getElementById('nbp-ed-color').value,
                                length: document.getElementById('nbp-ed-len').value,
                                length_unit: document.getElementById('nbp-ed-unit').value,
                                status: document.getElementById('nbp-ed-status').value,
                            }),
                        });
                        const data = await resp.json();
                        if (!resp.ok || !data.ok) throw new Error(data.message || 'Update failed');
                        window.location.reload();
                    } catch (e) {
                        if (msg) {
                            msg.hidden = false;
                            msg.textContent = '';
                            const sp = document.createElement('span');
                            sp.className = 'text-danger';
                            sp.textContent = String(e.message || 'Error');
                            msg.appendChild(sp);
                        }
                    }
                });
            })();
            </script>
        @endif

        <div class="nbp-grid">
            {{-- Left Column: CABLE details + TAGS --}}
            <div>
                <div class="nbp-card">
                    <div class="nbp-card-head"><span>Cable</span></div>
                    <table class="nbp-kv-table">
                        <tbody>
                            <tr><td>Type</td><td>{{ $cable['type'] ?: '—' }}</td></tr>
                            <tr>
                                <td>Status</td>
                                <td><span class="nbp-pill" style="background:#{{ ltrim($cable['status_color'] ?: '22c55e', '#') }};color:#fff">{{ $cable['status'] }}</span></td>
                            </tr>
                            @if(!empty($cable['has_distinct_labels']))
                                <tr><td>Label (Side A)</td><td><strong>{{ $cable['label_a'] }}</strong></td></tr>
                                <tr><td>Label (Side B)</td><td><strong>{{ $cable['label_b'] }}</strong></td></tr>
                            @else
                                <tr><td>Label (Both Sides)</td><td><strong>{{ ($cable['label_a'] ?? '') ?: ($cable['label'] ?: '—') }}</strong></td></tr>
                            @endif
                            <tr><td>Cable Type</td><td><span style="color:var(--nbp-accent);font-weight:600">{{ $cable['cable_kind'] }}</span></td></tr>
                            <tr><td>Lanes</td><td><strong>{{ $cable['connected_lanes'] }} / {{ $cable['total_lanes'] }}</strong> connected</td></tr>
                            <tr>
                                <td>Color</td>
                                <td>
                                    @if($cable['color'] !== '')
                                        <span style="display:inline-block;width:11px;height:11px;border-radius:50%;background:#{{ ltrim($cable['color'], '#') }};vertical-align:middle;margin-right:5px;border:1px solid rgba(0,0,0,.25)"></span>
                                        <code>#{{ ltrim($cable['color'], '#') }}</code>
                                    @else
                                        —
                                    @endif
                                </td>
                            </tr>
                            <tr><td>Length</td><td>{{ $cable['length'] ?: '—' }}</td></tr>
                        </tbody>
                    </table>
                </div>

                <div class="nbp-card">
                    <div class="nbp-card-head"><span>Tags</span></div>
                    <div style="padding:10px 14px;font-size:12px">
                        @forelse($cable['tags'] as $t)
                            <span class="nbp-pill" style="background:#{{ ltrim($t['color'], '#') }};color:#fff;margin-right:4px">{{ $t['name'] }}</span>
                        @empty
                            <span style="color:var(--nbp-muted)">No tags assigned</span>
                        @endforelse
                    </div>
                </div>
            </div>

            {{-- Right Column: CONNECTIONS + LANE MAPPING SVG --}}
            <div>
                <div class="nbp-card">
                    <div class="nbp-card-head">
                        <span>Connections</span>
                        <span class="nbp-pill" style="background:#1d4ed8;color:#fff;text-transform:none">{{ $cable['ratio_badge'] }}</span>
                    </div>
                    <div class="nbp-conn-grid">
                        <div class="nbp-conn-col">
                            <div class="nbp-conn-sub">Side A</div>
                            <div style="font-size:12px">
                                <strong>A1</strong>
                                @if($cable['is_breakout'])
                                    <span class="nbp-pill" style="background:rgba(128,128,128,.2);color:var(--nbp-ink);margin-left:4px">{{ $cable['total_lanes'] }} lanes</span>
                                @endif
                                <div style="margin-top:6px;color:var(--nbp-accent);font-weight:600">
                                    <i class="fa fa-plug"></i> {{ $cable['side_a'] }}
                                </div>
                            </div>
                        </div>
                        <div class="nbp-conn-col">
                            <div class="nbp-conn-sub">Side B</div>
                            @foreach($cable['lanes'] as $lane)
                                <div class="nbp-lane-row">
                                    <div><strong>{{ $lane['slot'] }}</strong>@if(!empty($lane['local_sub'])) <small style="color:var(--nbp-muted)">({{ $lane['local_sub'] }})</small>@endif</div>
                                    @if($lane['connected'])
                                        <div style="color:var(--nbp-accent);margin-top:2px">
                                            <i class="fa fa-plug"></i>
                                            @if(!empty($lane['lnms_port_url']))
                                                <a href="{{ url($lane['lnms_port_url']) }}" title="Open peer port in LibreNMS">{{ $lane['endpoint'] }}</a>
                                            @elseif(!empty($lane['lnms_device_url']))
                                                <a href="{{ url($lane['lnms_device_url']) }}" title="Open peer device in LibreNMS">{{ $lane['endpoint'] }}</a>
                                            @else
                                                {{ $lane['endpoint'] }}
                                            @endif
                                        </div>
                                    @else
                                        <span class="nbp-pill" style="background:#d97706;color:#fff;margin-top:3px">Not connected</span>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    </div>
                </div>

                {{-- Visual Lane Mapping SVG --}}
                @php
                    $laneCount = max(1, count($cable['lanes']));
                    $rowH = 34;
                    $svgH = max(110, $laneCount * $rowH + 24);
                    $aBoxH = max(56, min(90, $laneCount * 20));
                    $aBoxY = (int) round(($svgH - $aBoxH) / 2);
                    $aMidY = (int) round($svgH / 2);
                @endphp
                <div class="nbp-card">
                    <div class="nbp-card-head">
                        <span>Lane Mapping</span>
                        <span style="color:var(--nbp-accent)">{{ strtoupper($cable['cable_kind']) }}</span>
                    </div>
                    <div class="nbp-svg-box">
                        <svg viewBox="0 0 640 {{ $svgH }}" width="100%" style="max-width:640px;height:auto;display:block;margin:0 auto" role="img" aria-label="Cable lane mapping diagram">
                            {{-- Side A label --}}
                            <text x="165" y="{{ $aMidY + 4 }}" text-anchor="end" fill="#58a6ff" font-size="11" font-family="ui-monospace,monospace">{{ $cable['side_a'] }}</text>
                            {{-- Side A block --}}
                            <rect x="175" y="{{ $aBoxY }}" width="66" height="{{ $aBoxH }}" rx="6" fill="#22c55e" />
                            <text x="208" y="{{ $aMidY + 4 }}" text-anchor="middle" fill="#0b1220" font-size="12" font-weight="700" font-family="sans-serif">A1{{ $cable['is_breakout'] ? ' ('.$laneCount.')' : '' }}</text>

                            @foreach($cable['lanes'] as $idx => $lane)
                                @php
                                    $ly = 22 + $idx * $rowH;
                                    $lColor = $lane['connected'] ? '#22c55e' : '#64748b';
                                    $dash = $lane['connected'] ? '' : 'stroke-dasharray="4 4"';
                                    $midX = 290;
                                    $midY = (int) round(($aMidY + $ly) / 2);
                                @endphp
                                <line x1="241" y1="{{ $aMidY }}" x2="340" y2="{{ $ly }}" stroke="{{ $lColor }}" stroke-width="2" {!! $dash !!} />
                                <circle cx="{{ $midX }}" cy="{{ $midY }}" r="8" fill="#14181f" stroke="{{ $lColor }}" stroke-width="1.5" />
                                <text x="{{ $midX }}" y="{{ $midY + 3.5 }}" text-anchor="middle" fill="#e2e8f0" font-size="9" font-weight="700">{{ $lane['index'] }}</text>
                                <rect x="340" y="{{ $ly - 12 }}" width="58" height="24" rx="5" fill="{{ $lColor }}" />
                                <text x="369" y="{{ $ly + 4 }}" text-anchor="middle" fill="{{ $lane['connected'] ? '#0b1220' : '#f8fafc' }}" font-size="11" font-weight="700" font-family="sans-serif">{{ $lane['slot'] }}</text>
                                <text x="408" y="{{ $ly + 4 }}" text-anchor="start" fill="{{ $lane['connected'] ? '#58a6ff' : '#94a3b8' }}" font-size="11" font-family="ui-monospace,monospace">{{ $lane['connected'] ? $lane['endpoint'] : 'Not connected' }}</text>
                            @endforeach
                        </svg>
                    </div>
                </div>

                @if(count($cable['trace_hops']) > 0)
                    <div class="nbp-card">
                        <div class="nbp-card-head">
                            <span>Cable Trace</span>
                            <span style="text-transform:none">Total segments: {{ count($cable['trace_hops']) }}</span>
                        </div>
                        <div class="nbp-vtrace">
                            @foreach($cable['trace_hops'] as $hIdx => $h)
                                @php
                                    $rawHex = preg_replace('/[^0-9a-fA-F]/', '', (string) ($h['cable_color'] ?? ''));
                                    $segColor = ($rawHex !== null && (strlen($rawHex) === 3 || strlen($rawHex) === 6)) ? '#'.$rawHex : '#94a3b8';
                                    $segDetails = trim(implode(' · ', array_filter([$h['cable_type'] ?? '', $h['cable_length'] ?? ''])));
                                @endphp
                                @if($hIdx === 0)
                                    <div class="nbp-vt-node">
                                        @if(!empty($h['near_device']))
                                            <div class="nbp-vt-dev">
                                                @if(!empty($h['near_device_url']))<a href="{{ url($h['near_device_url']) }}">{{ $h['near_device'] }}</a>@else{{ $h['near_device'] }}@endif
                                            </div>
                                        @endif
                                        <div class="nbp-vt-port origin">
                                            <div>
                                                @if(!empty($h['near_port_url']))<a href="{{ url($h['near_port_url']) }}" style="color:inherit;text-decoration:underline">{{ $h['near_port'] ?? $h['near'] }}</a>@else{{ $h['near_port'] ?? $h['near'] }}@endif
                                            </div>
                                            @if(!empty($h['near_sub']))<div class="nbp-vt-sub">{{ $h['near_sub'] }}</div>@endif
                                        </div>
                                    </div>
                                @elseif(!empty($h['near_port']))
                                    @php
                                        $prevFar = $cable['trace_hops'][$hIdx - 1]['far_port'] ?? '';
                                    @endphp
                                    @if($h['near_port'] !== $prevFar)
                                        <div style="width:2px;height:12px;background:var(--nbp-border)"></div>
                                        <div class="nbp-vt-node">
                                            @if(!empty($h['near_device']))
                                                <div class="nbp-vt-dev">
                                                    @if(!empty($h['near_device_url']))<a href="{{ url($h['near_device_url']) }}">{{ $h['near_device'] }}</a>@else{{ $h['near_device'] }}@endif
                                                </div>
                                            @endif
                                            <div class="nbp-vt-port">
                                                <div>
                                                    @if(!empty($h['near_port_url']))<a href="{{ url($h['near_port_url']) }}" style="color:inherit;text-decoration:underline">{{ $h['near_port'] }}</a>@else{{ $h['near_port'] }}@endif
                                                </div>
                                                @if(!empty($h['near_sub']))<div class="nbp-vt-sub">{{ $h['near_sub'] }}</div>@endif
                                            </div>
                                        </div>
                                    @endif
                                @endif
                                @if(!empty($h['incomplete']))
                                    <div style="margin-top:10px;font-size:11px;font-weight:650;color:#dc2626">Trace incomplete · End of path</div>
                                @else
                                    <div class="nbp-vt-seg">
                                        <div class="nbp-vt-line" style="background:{{ $segColor }}"></div>
                                        <div class="nbp-vt-meta">
                                            <div style="font-weight:700;color:var(--nbp-accent)">{{ $h['cable_label'] ?? $h['cable'] }}</div>
                                            @if($segDetails !== '')<div class="nbp-vt-sub">{{ $segDetails }}</div>@endif
                                            @if(!empty($h['cable_status']))
                                                <span class="nbp-pill" style="background:#22c55e;color:#fff;font-size:9px;margin-top:2px">{{ $h['cable_status'] }}</span>
                                            @endif
                                        </div>
                                    </div>
                                    <div class="nbp-vt-node">
                                        @if(!empty($h['far_device']))
                                            <div class="nbp-vt-dev">
                                                @if(!empty($h['far_device_url']))<a href="{{ url($h['far_device_url']) }}">{{ $h['far_device'] }}</a>@else{{ $h['far_device'] }}@endif
                                            </div>
                                        @endif
                                        <div class="nbp-vt-port">
                                            <div>
                                                @if(!empty($h['far_port_url']))<a href="{{ url($h['far_port_url']) }}" style="color:inherit;text-decoration:underline">{{ $h['far_port'] ?? $h['far'] }}</a>@else{{ $h['far_port'] ?? $h['far'] }}@endif
                                            </div>
                                            @if(!empty($h['far_sub']))<div class="nbp-vt-sub">{{ $h['far_sub'] }}</div>@endif
                                        </div>
                                    </div>
                                @endif
                            @endforeach
                        </div>
                    </div>
                @endif
            </div>
        </div>
        @endif
    @endif
</div>
