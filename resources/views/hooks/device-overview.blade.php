@php
    $found = !empty($info['found']);
    $nb = $info['device'] ?? [];
    $gc = $info['goldenConfig'] ?? [];
    $sw = $info['software'] ?? [];
    $contacts = $info['contacts'] ?? [];
    $primaryContact = $contacts[0] ?? null;
    $approvals = $info['approvals'] ?? [];
@endphp
@if($found)
<div class="row" data-nautobot-overview-widget>
    <div class="col-md-12">
        <div class="panel panel-default panel-condensed">
            <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:6px">
                <strong><i class="fa fa-sitemap"></i> Nautobot Source of Truth</strong>
                <div style="display:flex;gap:6px">
                    <a href="{{ url('/device/device='.$device->device_id.'/tab=nautobot/') }}" class="btn btn-default btn-xs">Full Nautobot Tab →</a>
                    @if(!empty($nb['ui_url']))
                        <a href="{{ $nb['ui_url'] }}" target="_blank" rel="noopener" class="btn btn-primary btn-xs">Open in Nautobot ↗</a>
                    @endif
                </div>
            </div>
            <div class="panel-body" style="padding:10px 14px;font-size:12px">
                <div style="display:flex;flex-wrap:wrap;gap:14px 24px;align-items:center">
                    <div>
                        <span class="text-muted">Status:</span>
                        <span class="label" style="background:#{{ ltrim($nb['status_color'] ?: '22c55e', '#') }};color:#fff">{{ $nb['status'] ?? 'Unknown' }}</span>
                        @if(!empty($nb['role'])) <strong>{{ $nb['role'] }}</strong> @endif
                    </div>
                    @if(!empty($nb['location']) || !empty($nb['rack']))
                        <div>
                            <span class="text-muted">Location / Rack:</span>
                            <strong>{{ $nb['location'] ?: '—' }}</strong>
                            @if(!empty($nb['rack'])) · {{ $nb['rack'] }}@if(!empty($nb['position'])) ({{ $nb['position'] }})@endif @endif
                        </div>
                    @endif
                    @if(!empty($gc['installed']) && $gc['compliant'] !== null)
                        <div>
                            <span class="text-muted">Compliance:</span>
                            @if($gc['compliant'])
                                <span class="label label-success">Compliant</span>
                            @else
                                <span class="label label-danger">Non-Compliant ({{ $gc['summary']['non_compliant'] ?? 0 }} failed)</span>
                            @endif
                        </div>
                    @endif
                    @if(!empty($sw['enabled']) && ($sw['status'] ?? 'unknown') !== 'unknown')
                        <div>
                            <span class="text-muted">Software:</span>
                            @if($sw['status'] === 'validated')
                                <span class="label label-success">Validated ({{ $nb['software_version'] ?? '' }})</span>
                            @elseif($sw['status'] === 'upgrade_available')
                                <span class="label label-warning">Upgrade → {{ $sw['preferred_version'] }}</span>
                            @else
                                <span class="label label-default">Unvalidated OS</span>
                            @endif
                        </div>
                    @endif
                    @if($primaryContact !== null)
                        <div>
                            <span class="text-muted">Contact:</span>
                            <strong>{{ $primaryContact['name'] }}</strong>
                            @if(!empty($primaryContact['phone'])) · <a href="tel:{{ $primaryContact['phone'] }}">{{ $primaryContact['phone'] }}</a> @endif
                            @if(!empty($primaryContact['email'])) · <a href="mailto:{{ $primaryContact['email'] }}">{{ $primaryContact['email'] }}</a> @endif
                        </div>
                    @endif
                    @if(count($approvals) > 0)
                        <div>
                            <span class="label label-warning"><i class="fa fa-gavel"></i> {{ count($approvals) }} Pending Approval(s)</span>
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </div>
</div>
@endif
