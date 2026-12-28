@php
    $hasCached = is_array($summary ?? null);
    $found = $hasCached && !empty($summary['found']);
    $deviceId = (int) ($device->device_id ?? 0);
    $wUrl = $widgetUrl ?? url('/device/'.$deviceId.'/nautobot/overview-widget');
    $tUrl = $tabUrl ?? url('/device/device='.$deviceId.'/tab=nautobot/');
@endphp
<div class="row" data-nautobot-overview-widget data-widget-url="{{ $wUrl }}" @if($hasCached && !$found) hidden @endif>
    <div class="col-md-12">
        <div class="panel panel-default panel-condensed">
            <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:6px">
                <strong><i class="fa fa-sitemap"></i> Nautobot Source of Truth</strong>
                <div style="display:flex;gap:6px" data-nb-ov-actions>
                    <a href="{{ $tUrl }}" class="btn btn-default btn-xs">Full Nautobot Tab →</a>
                    @if($found && !empty($summary['ui_url']))
                        <a href="{{ $summary['ui_url'] }}" target="_blank" rel="noopener" class="btn btn-primary btn-xs" data-nb-ov-ext>Open in Nautobot ↗</a>
                    @endif
                </div>
            </div>
            <div class="panel-body" style="padding:10px 14px;font-size:12px" data-nb-ov-body>
                @if($found)
                <div style="display:flex;flex-wrap:wrap;gap:14px 24px;align-items:center">
                    <div>
                        <span class="text-muted">Status:</span>
                        <span class="label" style="background:#{{ ltrim($summary['status_color'] ?: '22c55e', '#') }};color:#fff">{{ $summary['status'] ?? 'Unknown' }}</span>
                        @if(!empty($summary['role'])) <strong>{{ $summary['role'] }}</strong> @endif
                    </div>
                    @if(!empty($summary['location']) || !empty($summary['rack']))
                        <div>
                            <span class="text-muted">Location / Rack:</span>
                            <strong>{{ $summary['location'] ?: '—' }}</strong>
                            @if(!empty($summary['rack'])) · {{ $summary['rack'] }}@if(!empty($summary['position'])) ({{ $summary['position'] }})@endif @endif
                        </div>
                    @endif
                    @if(!empty($summary['compliance_installed']) && $summary['compliance_ok'] !== null)
                        <div>
                            <span class="text-muted">Compliance:</span>
                            @if($summary['compliance_ok'])
                                <span class="label label-success">Compliant</span>
                            @else
                                <span class="label label-danger">Non-Compliant ({{ (int) ($summary['compliance_failed'] ?? 0) }} failed)</span>
                            @endif
                        </div>
                    @endif
                    @if(($summary['software_status'] ?? 'unknown') !== 'unknown')
                        <div>
                            <span class="text-muted">Software:</span>
                            @if($summary['software_status'] === 'validated')
                                <span class="label label-success">Validated ({{ $summary['software_version'] ?? '' }})</span>
                            @elseif($summary['software_status'] === 'upgrade_available')
                                <span class="label label-warning">Upgrade → {{ $summary['software_preferred'] ?? '' }}</span>
                            @else
                                <span class="label label-default">Unvalidated OS</span>
                            @endif
                        </div>
                    @endif
                    @if(!empty($summary['primary_contact']['name']))
                        <div>
                            <span class="text-muted">Contact:</span>
                            <strong>{{ $summary['primary_contact']['name'] }}</strong>
                            @if(!empty($summary['primary_contact']['phone'])) · <a href="tel:{{ $summary['primary_contact']['phone'] }}">{{ $summary['primary_contact']['phone'] }}</a> @endif
                            @if(!empty($summary['primary_contact']['email'])) · <a href="mailto:{{ $summary['primary_contact']['email'] }}">{{ $summary['primary_contact']['email'] }}</a> @endif
                        </div>
                    @endif
                    @if((int) ($summary['pending_approvals'] ?? 0) > 0)
                        <div>
                            <span class="label label-warning"><i class="fa fa-gavel"></i> {{ (int) $summary['pending_approvals'] }} Pending Approval(s)</span>
                        </div>
                    @endif
                </div>
                @else
                <span class="text-muted"><i class="fa fa-spinner fa-spin"></i> Loading Nautobot context…</span>
                @endif
            </div>
        </div>
    </div>
</div>
@if(!$hasCached)
<script>
(function () {
    var root = document.querySelector('[data-nautobot-overview-widget]');
    if (!root) return;
    var url = root.getAttribute('data-widget-url');
    if (!url) return;
    var body = root.querySelector('[data-nb-ov-body]');
    var actions = root.querySelector('[data-nb-ov-actions]');

    function safeHex(c) {
        c = String(c || '22c55e').replace(/^#/, '');
        return /^[0-9a-f]{3,6}$/i.test(c) ? '#' + c : '#22c55e';
    }
    function el(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined && text !== null) n.textContent = String(text);
        return n;
    }

    fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
        .then(function (r) { return r.ok ? r.json() : null; })
        .then(function (d) {
            if (!d || !d.found) {
                root.hidden = true;
                return;
            }
            if (d.ui_url && /^https?:\/\//i.test(d.ui_url) && actions && !actions.querySelector('[data-nb-ov-ext]')) {
                var a = el('a', 'btn btn-primary btn-xs', 'Open in Nautobot ↗');
                a.href = d.ui_url;
                a.target = '_blank';
                a.rel = 'noopener';
                a.setAttribute('data-nb-ov-ext', '1');
                actions.appendChild(a);
            }
            if (!body) return;
            var wrap = el('div');
            wrap.style.cssText = 'display:flex;flex-wrap:wrap;gap:14px 24px;align-items:center';

            var st = el('div');
            st.appendChild(el('span', 'text-muted', 'Status: '));
            var pill = el('span', 'label', d.status || 'Unknown');
            pill.style.background = safeHex(d.status_color);
            pill.style.color = '#fff';
            st.appendChild(pill);
            if (d.role) {
                st.appendChild(document.createTextNode(' '));
                st.appendChild(el('strong', '', d.role));
            }
            wrap.appendChild(st);

            if (d.location || d.rack) {
                var loc = el('div');
                loc.appendChild(el('span', 'text-muted', 'Location / Rack: '));
                loc.appendChild(el('strong', '', d.location || '—'));
                if (d.rack) {
                    loc.appendChild(document.createTextNode(' · ' + d.rack + (d.position ? ' (' + d.position + ')' : '')));
                }
                wrap.appendChild(loc);
            }
            if (d.compliance_installed && d.compliance_ok !== null) {
                var gc = el('div');
                gc.appendChild(el('span', 'text-muted', 'Compliance: '));
                gc.appendChild(el('span', d.compliance_ok ? 'label label-success' : 'label label-danger',
                    d.compliance_ok ? 'Compliant' : 'Non-Compliant (' + (d.compliance_failed || 0) + ' failed)'));
                wrap.appendChild(gc);
            }
            if (d.software_status && d.software_status !== 'unknown') {
                var sw = el('div');
                sw.appendChild(el('span', 'text-muted', 'Software: '));
                if (d.software_status === 'validated') {
                    sw.appendChild(el('span', 'label label-success', 'Validated' + (d.software_version ? ' (' + d.software_version + ')' : '')));
                } else if (d.software_status === 'upgrade_available') {
                    sw.appendChild(el('span', 'label label-warning', 'Upgrade → ' + (d.software_preferred || '')));
                } else {
                    sw.appendChild(el('span', 'label label-default', 'Unvalidated OS'));
                }
                wrap.appendChild(sw);
            }
            if (d.primary_contact && d.primary_contact.name) {
                var ct = el('div');
                ct.appendChild(el('span', 'text-muted', 'Contact: '));
                ct.appendChild(el('strong', '', d.primary_contact.name));
                if (d.primary_contact.phone) ct.appendChild(document.createTextNode(' · ' + d.primary_contact.phone));
                if (d.primary_contact.email) ct.appendChild(document.createTextNode(' · ' + d.primary_contact.email));
                wrap.appendChild(ct);
            }
            if (d.pending_approvals > 0) {
                var ap = el('div');
                ap.appendChild(el('span', 'label label-warning', d.pending_approvals + ' Pending Approval(s)'));
                wrap.appendChild(ap);
            }
            body.textContent = '';
            body.appendChild(wrap);
        })
        .catch(function () { root.hidden = true; });
})();
</script>
@endif
