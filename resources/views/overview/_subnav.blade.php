@php
    $activeTab = $active ?? 'overview';
    $fwCount = count(array_filter($fleet['firmwareCampaign'] ?? [], static fn (array $r): bool => empty($r['approved'])));
    $cveCount = (int) ($fleet['cveExposureTotal'] ?? count($fleet['cveExposure'] ?? []));
    $spareModels = \LibreNMS\Plugins\Nautobot\Services\NautobotDataService::countSpareModels($fleet['audit']['sparePlan'] ?? []);
@endphp
<nav class="nb-subnav" aria-label="Nautobot Fleet Views">
    <a href="{{ route('nautobot.overview') }}" @if($activeTab === 'overview') aria-current="page" @endif class="{{ $activeTab === 'overview' ? 'is-active' : '' }}">
        <i class="fa fa-dashboard"></i> Needs Action &amp; Overview
    </a>
    <a href="{{ route('nautobot.firmware') }}" @if($activeTab === 'firmware') aria-current="page" @endif class="{{ $activeTab === 'firmware' ? 'is-active' : '' }}">
        <i class="fa fa-rocket"></i> Firmware Campaigns
        @if($fwCount > 0)<span class="nb-sbadge">{{ $fwCount }}</span>@endif
    </a>
    <a href="{{ route('nautobot.security') }}" @if($activeTab === 'security') aria-current="page" @endif class="{{ $activeTab === 'security' ? 'is-active' : '' }}">
        <i class="fa fa-shield"></i> CVE Exposure
        @if($cveCount > 0)<span class="nb-sbadge">{{ $cveCount }}</span>@endif
    </a>
    <a href="{{ route('nautobot.spares') }}" @if($activeTab === 'spares') aria-current="page" @endif class="{{ $activeTab === 'spares' ? 'is-active' : '' }}">
        <i class="fa fa-cubes"></i> Spare Planning
        @if($spareModels > 0)<span class="nb-sbadge">{{ $spareModels }}</span>@endif
    </a>
    @if(!empty($isAdmin))
        <a href="{{ route('nautobot.health') }}">
            <i class="fa fa-heartbeat"></i> API Health
        </a>
        <a href="{{ route('nautobot.settings') }}">
            <i class="fa fa-cog"></i> Settings
        </a>
    @endif
</nav>
