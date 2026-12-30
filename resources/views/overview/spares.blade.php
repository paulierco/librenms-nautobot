@extends('layouts.librenmsv1')

@section('content')
@php
    $connected = !empty($fleet['connected']);
    $models = is_array($fleet['audit']['sparePlan'] ?? null) ? $fleet['audit']['sparePlan'] : [];
    $modelCount = \LibreNMS\Plugins\Nautobot\Services\NautobotDataService::countSpareModels($models);
    $totalEol = \LibreNMS\Plugins\Nautobot\Services\NautobotDataService::countSpareModels(array_filter($models, static fn (array $m): bool => !empty($m['eol_flagged'])));
    $totalSpares = array_sum(array_column($models, 'spares'));
    $totalDeficit = array_sum(array_column($models, 'deficit'));
@endphp
<div class="container-fluid" style="max-width:1350px;margin:22px auto">
    @include('nautobot::partials._styles')
    <div class="panel panel-default nb-ui nb-ov">
        <div class="panel-heading nb-head">
            <h3 class="nb-title"><i class="fa fa-cubes"></i>Spare planning</h3>
            <div style="display:flex;gap:6px">
                <a href="{{ route('nautobot.export.eol') }}" class="btn btn-default btn-xs"><i class="fa fa-download"></i> Export EoL CSV</a>
                <a href="{{ route('nautobot.spares', ['refresh' => 1]) }}" class="btn btn-default btn-xs"><i class="fa fa-refresh"></i> Refresh</a>
            </div>
        </div>
        <div class="panel-body">
            @include('nautobot::overview._subnav', ['active' => 'spares'])

            @if(!$connected)
                @include('nautobot::partials._empty', ['icon' => 'fa-exclamation-circle', 'title' => 'Nautobot is unavailable', 'body' => $fleet['error'] ?? 'Check API settings and connectivity.', 'tone' => 'is-err', 'settings' => true])
            @else
                <div class="nb-action-strip">
                    <div class="nb-action-card">
                        <span class="nb-action-title">Hardware Models</span>
                        <span class="nb-action-val">{{ $modelCount }}</span>
                        <span class="nb-action-sub">Deployed across fleet</span>
                    </div>
                    <div class="nb-action-card {{ $totalSpares > 0 ? 'is-ok' : '' }}">
                        <span class="nb-action-title">Available Spares</span>
                        <span class="nb-action-val">{{ $totalSpares }}</span>
                        <span class="nb-action-sub">Inventory / Staged spare units</span>
                    </div>
                    <div class="nb-action-card {{ $totalDeficit > 0 ? 'is-warn' : 'is-ok' }}">
                        <span class="nb-action-title">Spares Short</span>
                        <span class="nb-action-val">{{ $totalDeficit }}</span>
                        <span class="nb-action-sub">Below the recommended 5% per region</span>
                    </div>
                    <div class="nb-action-card {{ $totalEol > 0 ? 'is-danger' : 'is-ok' }}">
                        <span class="nb-action-title">EoL Hardware Models</span>
                        <span class="nb-action-val">{{ $totalEol }}</span>
                        <span class="nb-action-sub">Approaching or past End of Support</span>
                    </div>
                </div>

                @if(empty($models))
                    @include('nautobot::partials._empty', ['icon' => 'fa-cubes', 'title' => 'No hardware models yet', 'body' => 'Assign Device Types to your devices in Nautobot to see spare planning here.'])
                @else
                    <div class="table-responsive">
                        <table class="table table-condensed table-hover" style="font-size:12.5px">
                            <thead>
                                <tr>
                                    <th>Vendor / Model</th>
                                    <th>Region</th>
                                    <th class="text-right">Deployed</th>
                                    <th class="text-right">Spares</th>
                                    <th class="text-right">Recommended</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($models as $m)
                                @php
                                    $mCls = $m['status'] === 'Approaching EoL' ? 'label-danger' : ($m['status'] === 'Spare Shortage' ? 'label-warning' : 'label-success');
                                @endphp
                                <tr>
                                    <td><strong>{{ $m['vendor'] }}</strong> · {{ $m['model'] }}</td>
                                    <td>{{ $m['region'] }}</td>
                                    <td class="text-right">{{ (int) $m['deployed'] }}</td>
                                    <td class="text-right">{{ (int) $m['spares'] }}</td>
                                    <td class="text-right">{{ (int) $m['recommended_spares'] }}@if(!empty($m['deficit']) && (int) $m['deficit'] > 0) <span class="text-danger">(-{{ (int) $m['deficit'] }})</span>@endif</td>
                                    <td><span class="label {{ $mCls }}">{{ $m['status'] }}</span></td>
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
