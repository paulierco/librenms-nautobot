@php
    $activeTab = $active ?? 'overview';
    $fwCount = count(array_filter($fleet['firmwareCampaign'] ?? [], static fn (array $r): bool => empty($r['approved'])));
    $cveCount = count($fleet['cveExposure'] ?? []);
    $spareModels = \LibreNMS\Plugins\Nautobot\Services\NautobotDataService::countSpareModels($fleet['audit']['sparePlan'] ?? []);
@endphp
<style>
    .nb-ov { --nb-border:#e2e8f0; --nb-card:#fff; --nb-muted:#5c6b80; --nb-ink:#1e293b; --nb-accent:#2563eb; --nb-bg:#f8fafc; font-size:13px; }
    .dark .nb-ov { --nb-border:#3e444c; --nb-card:#2e3338; --nb-muted:#9aa3ae; --nb-ink:#e2e6ec; --nb-accent:#60a5fa; --nb-bg:#24282d; }
    .nb-subnav { display:flex; flex-wrap:wrap; gap:6px; margin-bottom:14px; border-bottom:1px solid var(--nb-border); padding-bottom:10px; }
    .nb-subnav a { display:inline-flex; align-items:center; gap:6px; padding:6px 12px; border-radius:6px; font-size:12.5px; font-weight:600; color:var(--nb-muted); text-decoration:none; border:1px solid transparent; transition:background .15s, color .15s; }
    .nb-subnav a:hover { background:var(--nb-bg); color:var(--nb-ink); }
    .nb-subnav a.is-active { background:var(--nb-accent); color:#fff; border-color:var(--nb-accent); }
    .nb-subnav .nb-sbadge { font-size:11px; padding:1px 6px; border-radius:999px; background:rgba(148,163,184,.2); color:inherit; }
    .nb-subnav a.is-active .nb-sbadge { background:rgba(255,255,255,.22); color:#fff; }
    .nb-action-strip { display:grid; grid-template-columns:repeat(auto-fit, minmax(210px, 1fr)); gap:10px; margin-bottom:16px; }
    .nb-action-card { border:1px solid var(--nb-border); border-left:4px solid var(--nb-accent); border-radius:8px; padding:12px 14px; background:var(--nb-card); display:flex; flex-direction:column; gap:4px; text-decoration:none; color:var(--nb-ink); }
    .nb-action-card:hover { background:var(--nb-bg); text-decoration:none; color:var(--nb-ink); }
    .nb-action-card.is-warn { border-left-color:#d97706; }
    .nb-action-card.is-danger { border-left-color:#dc2626; }
    .nb-action-card.is-ok { border-left-color:#16a34a; }
    .nb-action-title { font-size:12px; font-weight:600; color:var(--nb-muted); text-transform:uppercase; letter-spacing:.03em; }
    .nb-action-val { font-size:24px; font-weight:800; line-height:1.15; }
    .nb-action-sub { font-size:12px; color:var(--nb-muted); }
</style>
<nav class="nb-subnav" aria-label="Nautobot Fleet Views">
    <a href="{{ route('nautobot.overview') }}" class="{{ $activeTab === 'overview' ? 'is-active' : '' }}">
        <i class="fa fa-dashboard"></i> Needs Action &amp; Overview
    </a>
    <a href="{{ route('nautobot.firmware') }}" class="{{ $activeTab === 'firmware' ? 'is-active' : '' }}">
        <i class="fa fa-rocket"></i> Firmware Campaigns
        @if($fwCount > 0)<span class="nb-sbadge">{{ $fwCount }}</span>@endif
    </a>
    <a href="{{ route('nautobot.security') }}" class="{{ $activeTab === 'security' ? 'is-active' : '' }}">
        <i class="fa fa-shield"></i> CVE Exposure
        @if($cveCount > 0)<span class="nb-sbadge">{{ $cveCount }}</span>@endif
    </a>
    <a href="{{ route('nautobot.spares') }}" class="{{ $activeTab === 'spares' ? 'is-active' : '' }}">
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
