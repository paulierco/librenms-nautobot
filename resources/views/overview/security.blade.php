@extends('layouts.librenmsv1')

@section('content')
@php
    $connected = !empty($fleet['connected']);
    $rows = is_array($fleet['cveExposure'] ?? null) ? $fleet['cveExposure'] : [];
    $totalFindings = (int) ($fleet['cveExposureTotal'] ?? count($rows));
    $unlinkedCves = (int) ($fleet['cveUnlinkedCount'] ?? 0);
    $p0 = count(array_filter($rows, static fn (array $r): bool => str_starts_with((string) ($r['priority'] ?? ''), 'P0')));
    $p1 = count(array_filter($rows, static fn (array $r): bool => str_starts_with((string) ($r['priority'] ?? ''), 'P1')));
    $withFix = count(array_filter($rows, static fn (array $r): bool => !empty($r['fix_available'])));
@endphp
<div class="container-fluid" style="max-width:1350px;margin:22px auto">
    @include('nautobot::partials._styles')
    <div class="panel panel-default nb-ui nb-ov">
        <div class="panel-heading nb-head">
            <h3 class="nb-title"><i class="fa fa-shield"></i>CVE exposure</h3>
            <a href="{{ route('nautobot.security', ['refresh' => 1]) }}" class="btn btn-default btn-xs"><i class="fa fa-refresh"></i> Refresh</a>
        </div>
        <div class="panel-body">
            @include('nautobot::overview._subnav', ['active' => 'security'])

            @if(!$connected)
                @include('nautobot::partials._empty', ['icon' => 'fa-exclamation-circle', 'title' => 'Nautobot is unavailable', 'body' => $fleet['error'] ?? 'Check API settings and connectivity.', 'tone' => 'is-err', 'settings' => true])
            @else
                <div class="nb-action-strip">
                    <div class="nb-action-card {{ $p0 > 0 ? 'is-danger' : 'is-ok' }}">
                        <span class="nb-action-title">P0 Critical (80–100)</span>
                        <span class="nb-action-val">{{ $p0 }}</span>
                        <span class="nb-action-sub">Internet/edge, OT, or known exploited</span>
                    </div>
                    <div class="nb-action-card {{ $p1 > 0 ? 'is-warn' : 'is-ok' }}">
                        <span class="nb-action-title">P1 High (60–79)</span>
                        <span class="nb-action-val">{{ $p1 }}</span>
                        <span class="nb-action-sub">Prioritize in next upgrade window</span>
                    </div>
                    <div class="nb-action-card is-ok">
                        <span class="nb-action-title">Fix Available</span>
                        <span class="nb-action-val">{{ $withFix }}</span>
                        <span class="nb-action-sub">Supported fix or preferred firmware exists</span>
                    </div>
                    <div class="nb-action-card">
                        <span class="nb-action-title">Total Findings</span>
                        <span class="nb-action-val">{{ $totalFindings }}</span>
                        <span class="nb-action-sub">
                            @if($totalFindings > count($rows))Showing {{ count($rows) }} of {{ $totalFindings }}@else Ranked by contextual risk score @endif
                            @if($unlinkedCves > 0) · {{ $unlinkedCves }} CVEs not linked to a software version @endif
                        </span>
                    </div>
                </div>

                @if($unlinkedCves > 0)
                    <div class="text-muted" style="font-size:12px;margin-bottom:8px">
                        CVEs not linked to a software version: <strong>{{ $unlinkedCves }}</strong>
                    </div>
                @endif

                @if(empty($rows))
                    @include('nautobot::partials._empty', ['icon' => 'fa-check', 'title' => 'No open CVE findings', 'body' => 'Nautobot Device Lifecycle Management reports nothing that affects your devices.', 'tone' => 'is-ok'])
                @else
                    <div class="table-responsive">
                        <table class="table table-condensed table-hover" style="font-size:12.5px">
                            <thead>
                                <tr>
                                    <th>Priority</th>
                                    <th>Score</th>
                                    <th>CVE</th>
                                    <th>CVSS</th>
                                    <th>Device</th>
                                    <th>Role / Env</th>
                                    <th>Risk Factors</th>
                                    <th>Fix</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($rows as $f)
                                @php
                                    $prio = (string) ($f['priority'] ?? 'P3 Low');
                                    $cls = str_starts_with($prio, 'P0') ? 'label-danger' : (str_starts_with($prio, 'P1') ? 'label-warning' : (str_starts_with($prio, 'P2') ? 'label-info' : 'label-default'));
                                @endphp
                                <tr>
                                    <td><span class="label {{ $cls }}">{{ $prio }}</span></td>
                                    <td><strong>{{ (int) ($f['score'] ?? 0) }}</strong>/100</td>
                                    <td><code>{{ $f['cve'] }}</code></td>
                                    <td>@if($f['cvss'] !== null && is_numeric($f['cvss'])){{ number_format((float) $f['cvss'], 1) }}@else no score @endif</td>
                                    <td>
                                        @if(!empty($f['device_url']))<a href="{{ $f['device_url'] }}" target="_blank" rel="noopener">{{ $f['device'] }} ↗</a>@else{{ $f['device'] }}@endif
                                    </td>
                                    <td>{{ $f['role'] }} · <span class="text-muted">{{ $f['environment'] }}</span></td>
                                    <td class="text-muted">{{ implode(', ', is_array($f['factors'] ?? null) ? $f['factors'] : []) }}</td>
                                    <td>@if(!empty($f['fix_available']))<span class="label label-success">Yes</span>@else<span class="label label-default">Pending</span>@endif</td>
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
