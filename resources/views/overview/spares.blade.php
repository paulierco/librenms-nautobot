@extends('layouts.librenmsv1')

@section('content')
@php
    $connected = !empty($fleet['connected']);
    $plan = is_array($fleet['sparePlan'] ?? null) ? $fleet['sparePlan'] : (is_array($fleet['spares'] ?? null) ? $fleet['spares'] : []);
    $models = is_array($plan['models'] ?? null) ? $plan['models'] : [];
    $totalSpares = (int) ($plan['total_spares'] ?? array_sum(array_map(static fn (array $m): int => (int) ($m['spares'] ?? 0), $models)));
    $totalEol = count(array_filter($models, static fn (array $m): bool => !empty($m['eol'])));
@endphp
<div class="container-fluid" style="max-width:1350px;margin:22px auto">
    <div class="panel panel-default nb-ov">
        <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
            <strong><i class="fa fa-cubes"></i> Nautobot — Spare Equipment Planning</strong>
            <div style="display:flex;gap:6px">
                <a href="{{ route('nautobot.export.eol') }}" class="btn btn-success btn-xs"><i class="fa fa-download"></i> Export EoL CSV</a>
                <a href="{{ route('nautobot.spares', ['refresh' => 1]) }}" class="btn btn-default btn-xs"><i class="fa fa-refresh"></i> Refresh</a>
            </div>
        </div>
        <div class="panel-body">
            @include('nautobot::overview._subnav', ['active' => 'spares'])

            @if(!$connected)
                <div class="alert alert-warning" style="margin:0">
                    <strong>Nautobot unavailable:</strong> {{ $fleet['error'] ?? 'Check API settings and connectivity.' }}
                </div>
            @else
                <div class="nb-action-strip">
                    <div class="nb-action-card">
                        <span class="nb-action-title">Hardware Models</span>
                        <span class="nb-action-val">{{ count($models) }}</span>
                        <span class="nb-action-sub">Deployed across fleet</span>
                    </div>
                    <div class="nb-action-card is-ok">
                        <span class="nb-action-title">Available Spares</span>
                        <span class="nb-action-val">{{ $totalSpares }}</span>
                        <span class="nb-action-sub">Inventory / Staged spare units</span>
                    </div>
                    <div class="nb-action-card {{ $totalEol > 0 ? 'is-danger' : 'is-ok' }}">
                        <span class="nb-action-title">EoL Hardware Models</span>
                        <span class="nb-action-val">{{ $totalEol }}</span>
                        <span class="nb-action-sub">Approaching or past End of Support</span>
                    </div>
                </div>

                @if(empty($models))
                    <div class="alert alert-info" style="margin:0">No spare planning model data available yet. Ensure devices have Device Types assigned in Nautobot.</div>
                @else
                    <div class="table-responsive">
                        <table class="table table-condensed table-hover" style="font-size:12.5px">
                            <thead>
                                <tr>
                                    <th>Vendor / Model</th>
                                    <th>Deployed</th>
                                    <th>Spares</th>
                                    <th>Regions</th>
                                    <th>Lifecycle Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($models as $m)
                                <tr>
                                    <td><strong>{{ $m['vendor'] ?? '—' }}</strong> · {{ $m['model'] ?? $m['device_type'] ?? '—' }}</td>
                                    <td>{{ (int) ($m['deployed'] ?? $m['active'] ?? 0) }}</td>
                                    <td><span class="label {{ ((int) ($m['spares'] ?? 0)) > 0 ? 'label-success' : 'label-warning' }}">{{ (int) ($m['spares'] ?? 0) }}</span></td>
                                    <td>{{ is_array($m['regions'] ?? null) ? implode(', ', $m['regions']) : ($m['regions'] ?? '—') }}</td>
                                    <td>
                                        @if(!empty($m['eol']))
                                            <span class="label label-danger">EoS / EoL Notice</span>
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
            @endif
        </div>
    </div>
</div>
@endsection
