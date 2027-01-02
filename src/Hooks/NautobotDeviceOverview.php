<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Hooks;

use App\Models\Device;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Cache;
use LibreNMS\Plugins\Nautobot\NautobotServiceProvider;
use LibreNMS\Plugins\Nautobot\Services\NautobotDataService;
use LibreNMS\Plugins\Nautobot\Services\SettingsStore;
use Throwable;

/**
 * Non-blocking Nautobot Source-of-Truth summary widget on LibreNMS Device -> Overview.
 * Returns cached data immediately when warm; otherwise renders a lightweight placeholder
 * that loads `/device/{id}/nautobot/overview-widget` asynchronously via AJAX so a slow
 * Nautobot server never delays LibreNMS page rendering.
 */
final class NautobotDeviceOverview extends \App\Plugins\Hooks\DeviceOverviewHook
{
    public string $view = 'hooks.device-overview';

    public function authorize(?Authenticatable $user, Device $device): bool
    {
        return NautobotServiceProvider::isEnabled()
            && (bool) SettingsStore::get('enable_overview_widget', true);
    }

    public function data(Device $device): array
    {
        $summary = null;
        $deviceId = (int) ($device->device_id ?? 0);
        if ($deviceId > 0) {
            try {
                $cached = Cache::get(NautobotDataService::deviceCacheKey($deviceId));
                if (is_array($cached) && NautobotDataService::cachedMatchesBaseUrl($cached, (string) SettingsStore::get('url', ''))) {
                    $summary = NautobotDataService::summarizeForOverviewWidget($cached);
                }
            } catch (Throwable) {
            }
        }

        return [
            'title' => 'Nautobot Source of Truth',
            'device' => $device,
            'widgetUrl' => url('/device/'.$deviceId.'/nautobot/overview-widget'),
            'tabUrl' => url('/device/device='.$deviceId.'/tab=nautobot/'),
            'summary' => $summary,
        ];
    }
}
