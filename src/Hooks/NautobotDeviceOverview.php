<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Hooks;

use App\Models\Device;
use App\Models\User;
use LibreNMS\Plugins\Nautobot\NautobotServiceProvider;
use LibreNMS\Plugins\Nautobot\Services\NautobotDataService;
use LibreNMS\Plugins\Nautobot\Services\SettingsStore;

/**
 * Compact Nautobot Source-of-Truth summary widget on the main LibreNMS Device -> Overview page.
 * Can be enabled/disabled in Settings UI or via NAUTOBOT_ENABLE_OVERVIEW_WIDGET.
 */
final class NautobotDeviceOverview extends \App\Plugins\Hooks\DeviceOverviewHook
{
    public string $view = 'hooks.device-overview';

    public function authorize(User $user, Device $device): bool
    {
        return NautobotServiceProvider::isEnabled()
            && (bool) SettingsStore::get('enable_overview_widget', true);
    }

    public function data(Device $device): array
    {
        $info = app(NautobotDataService::class)->forDevice($device, false);

        return [
            'title' => 'Nautobot Source of Truth',
            'device' => $device,
            'info' => $info,
        ];
    }
}
