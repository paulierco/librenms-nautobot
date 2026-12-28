{{-- Empty / problem state. Params: icon, title, body (escaped), tone ('', 'is-err', 'is-ok'), settings (bool: show Open Settings to admins). --}}
<div class="nb-empty {{ $tone ?? '' }}">
    <div class="nb-empty-icon"><i class="fa {{ $icon }}"></i></div>
    <div>
        <div class="nb-empty-title">{{ $title }}</div>
        <div class="nb-empty-body">{{ $body ?? '' }}</div>
        @if(!empty($settings) && \LibreNMS\Plugins\Nautobot\Services\SettingsStore::isAdmin(auth()->user()))
            <div class="nb-empty-action"><a href="{{ route('nautobot.settings') }}" class="btn btn-default btn-xs"><i class="fa fa-cog"></i> Open Settings</a></div>
        @endif
    </div>
</div>
