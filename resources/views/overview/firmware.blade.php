@extends('layouts.librenmsv1')

@section('content')
@php
    $connected = !empty($fleet['connected']);
    $rows = is_array($fleet['firmwareCampaign'] ?? null) ? $fleet['firmwareCampaign'] : [];
    $pending = count(array_filter($rows, static fn (array $r): bool => empty($r['approved'])));
    $maint = count(array_filter($rows, static fn (array $r): bool => !empty($r['in_maintenance'])));
    $withCve = count(array_filter($rows, static fn (array $r): bool => (int) ($r['cve_count'] ?? 0) > 0 && empty($r['approved'])));
@endphp
<div class="container-fluid" style="max-width:1350px;margin:22px auto">
    <div class="panel panel-default nb-ov">
        <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
            <strong><i class="fa fa-rocket"></i> Nautobot — Firmware Upgrade Campaign Planner</strong>
            <a href="{{ route('nautobot.firmware', ['refresh' => 1]) }}" class="btn btn-default btn-xs"><i class="fa fa-refresh"></i> Refresh</a>
        </div>
        <div class="panel-body">
            @include('nautobot::overview._subnav', ['active' => 'firmware'])

            @if(!$connected)
                <div class="alert alert-warning" style="margin:0">
                    <strong>Nautobot unavailable:</strong> {{ $fleet['error'] ?? 'Check API settings and connectivity.' }}
                </div>
            @else
                <div class="nb-action-strip">
                    <div class="nb-action-card {{ $pending > 0 ? 'is-warn' : 'is-ok' }}">
                        <span class="nb-action-title">Upgrades Needed</span>
                        <span class="nb-action-val">{{ $pending }}</span>
                        <span class="nb-action-sub">Devices on unapproved firmware</span>
                    </div>
                    <div class="nb-action-card {{ $withCve > 0 ? 'is-danger' : 'is-ok' }}">
                        <span class="nb-action-title">With Known CVEs</span>
                        <span class="nb-action-val">{{ $withCve }}</span>
                        <span class="nb-action-sub">Unapproved &amp; affected by CVEs</span>
                    </div>
                    <div class="nb-action-card">
                        <span class="nb-action-title">In Maintenance</span>
                        <span class="nb-action-val">{{ $maint }}</span>
                        <span class="nb-action-sub">Excluded when filter is checked</span>
                    </div>
                    <div class="nb-action-card is-ok">
                        <span class="nb-action-title">Total Evaluated</span>
                        <span class="nb-action-val">{{ count($rows) }}</span>
                        <span class="nb-action-sub">Devices matching validated software rules</span>
                    </div>
                </div>

                <div style="display:flex;flex-wrap:wrap;gap:10px;align-items:center;margin-bottom:12px">
                    <input type="search" id="nb-fw-search" class="form-control input-sm" placeholder="Filter device, model, country, site…" style="max-width:280px">
                    <label style="margin:0;font-weight:normal;font-size:12.5px"><input type="checkbox" id="nb-fw-unapproved" checked> Unapproved only</label>
                    <label style="margin:0;font-weight:normal;font-size:12.5px"><input type="checkbox" id="nb-fw-no-maint" checked> Exclude maintenance sites</label>
                    <span class="text-muted" style="font-size:12px">Showing <strong id="nb-fw-count">{{ $pending }}</strong> device(s)</span>
                    <button type="button" class="btn btn-success btn-sm" id="nb-fw-export-csv" style="margin-left:auto"><i class="fa fa-download"></i> Export CSV</button>
                </div>

                @if(empty($rows))
                    <div class="alert alert-info" style="margin:0">No validated software rules returned by Nautobot Device Lifecycle Management.</div>
                @else
                    <div class="table-responsive">
                        <table class="table table-condensed table-hover" id="nb-fw-table" style="font-size:12.5px">
                            <thead>
                                <tr>
                                    <th>Device</th>
                                    <th>Vendor / Model</th>
                                    <th>Site / Country</th>
                                    <th>Current FW</th>
                                    <th>Target FW</th>
                                    <th>CVEs</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($rows as $r)
                                <tr data-approved="{{ !empty($r['approved']) ? '1' : '0' }}" data-maint="{{ !empty($r['in_maintenance']) ? '1' : '0' }}">
                                    <td>
                                        @if(!empty($r['url']))<a href="{{ $r['url'] }}" target="_blank" rel="noopener"><strong>{{ $r['name'] }}</strong> ↗</a>@else<strong>{{ $r['name'] }}</strong>@endif
                                    </td>
                                    <td>{{ $r['vendor'] ?: '—' }} / {{ $r['model'] ?: '—' }}</td>
                                    <td>{{ $r['location'] ?: '—' }}@if(!empty($r['country'])) · <span class="text-muted">{{ $r['country'] }}</span>@endif</td>
                                    <td><code>{{ $r['current_fw'] }}</code></td>
                                    <td><code>{{ $r['target_fw'] }}</code></td>
                                    <td>
                                        @if((int) ($r['cve_count'] ?? 0) > 0)<span class="label label-danger">{{ (int) $r['cve_count'] }}</span>@else<span class="text-muted">0</span>@endif
                                    </td>
                                    <td>
                                        @if(!empty($r['approved']))
                                            <span class="label label-success">Approved</span>
                                        @else
                                            <span class="label label-warning">Upgrade needed</span>
                                        @endif
                                        @if(!empty($r['in_maintenance']))
                                            <span class="label label-default">Maintenance</span>
                                        @endif
                                    </td>
                                </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <p class="text-muted" style="font-size:12px;margin-top:8px">Execute approved firmware upgrades via Semaphore or Nautobot Jobs rather than directly from LibreNMS.</p>
                @endif
            @endif
        </div>
    </div>
</div>
<script>
(function () {
    var search = document.getElementById('nb-fw-search');
    var onlyUnapp = document.getElementById('nb-fw-unapproved');
    var noMaint = document.getElementById('nb-fw-no-maint');
    var countEl = document.getElementById('nb-fw-count');
    var table = document.getElementById('nb-fw-table');
    if (!table) return;

    function csvCell(v) {
        var s = String(v == null ? '' : v).replace(/\s+/g, ' ').trim();
        if (/^[=+\-@\t\r]/.test(s)) s = "'" + s;
        return '"' + s.replace(/"/g, '""') + '"';
    }
    function applyFilter() {
        var q = search ? search.value.toLowerCase().trim() : '';
        var u = onlyUnapp && onlyUnapp.checked;
        var m = noMaint && noMaint.checked;
        var shown = 0;
        table.querySelectorAll('tbody tr').forEach(function (tr) {
            var hide = (u && tr.getAttribute('data-approved') === '1')
                || (m && tr.getAttribute('data-maint') === '1')
                || (q && tr.textContent.toLowerCase().indexOf(q) === -1);
            tr.hidden = hide;
            if (!hide) shown++;
        });
        if (countEl) countEl.textContent = String(shown);
    }
    if (search) search.addEventListener('input', applyFilter);
    if (onlyUnapp) onlyUnapp.addEventListener('change', applyFilter);
    if (noMaint) noMaint.addEventListener('change', applyFilter);
    applyFilter();

    var expBtn = document.getElementById('nb-fw-export-csv');
    if (expBtn) expBtn.addEventListener('click', function () {
        var lines = ['Device,Vendor / Model,Site / Country,Current FW,Target FW,CVEs,Status'];
        table.querySelectorAll('tbody tr').forEach(function (tr) {
            if (tr.hidden) return;
            var cols = [];
            tr.querySelectorAll('td').forEach(function (td) { cols.push(csvCell(td.textContent)); });
            lines.push(cols.join(','));
        });
        var blob = new Blob([lines.join('\n') + '\n'], { type: 'text/csv;charset=utf-8' });
        var a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = 'nautobot-firmware-campaign.csv';
        a.click();
        URL.revokeObjectURL(a.href);
    });
})();
</script>
@endsection
