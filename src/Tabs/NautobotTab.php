<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Tabs;

use App\Models\Device;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use LibreNMS\Interfaces\UI\DeviceTab;
use LibreNMS\Plugins\Nautobot\NautobotServiceProvider;
use LibreNMS\Plugins\Nautobot\Services\NautobotDataService;

final class NautobotTab implements DeviceTab
{
    public function visible(Device $device): bool
    {
        return NautobotServiceProvider::isEnabled()
            && config('nautobot.device_tab', true)
            && Gate::allows('view', $device);
    }

    public function slug(): string { return 'nautobot'; }
    public function icon(): string { return 'fa-sitemap'; }
    public function name(): string { return 'Nautobot'; }

    public function data(Device $device, Request $request): array
    {
        Gate::authorize('view', $device);
        abort_unless($this->visible($device), 403);

        $refresh = $request->query('refresh') === '1';
        $data = app(NautobotDataService::class)->forDevice($device, $refresh);
        if (! \LibreNMS\Plugins\Nautobot\Services\SettingsStore::canViewConfigText($request->user(), false)) {
            $data = NautobotDataService::redactConfigText($data);
        }
        // Load per-user neighbours outside the shared Nautobot cache.
        if (! empty($data['found'])) {
            $data['connectedDevices'] = app(NautobotDataService::class)->connectedDevicesForUser($device, $request->user());
        }

        return $data;
    }
}
