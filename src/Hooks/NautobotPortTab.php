<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Hooks;

use App\Models\Port;
use Illuminate\Contracts\Auth\Authenticatable;
use LibreNMS\Plugins\Nautobot\NautobotServiceProvider;
use LibreNMS\Plugins\Nautobot\Services\NautobotDataService;
use LibreNMS\Plugins\Nautobot\Services\SettingsStore;

/**
 * Adds a "Nautobot Cable" tab directly inside every LibreNMS Port page,
 * displaying Cable details, Side A -> Side B connections (including breakout lanes),
 * an inline SVG lane mapping diagram, and multi-hop patch panel trace.
 */
final class NautobotPortTab extends \App\Plugins\Hooks\PortTabHook
{
    public $view = 'hooks.port-cable';

    public function authorize(?Authenticatable $user, Port $port): bool
    {
        return NautobotServiceProvider::isEnabled()
            && (bool) SettingsStore::get('enable_port_tab', true);
    }

    public function data(Port $port): array
    {
        $device = $port->device;
        $info = $device !== null
            ? app(NautobotDataService::class)->forPort($device, $port, request()->query('refresh') === '1')
            : ['configured' => false, 'found_device' => false, 'found_interface' => false, 'cable' => null, 'error' => null];

        return [
            'title' => 'Nautobot Cable',
            'port' => $port,
            'info' => $info,
        ];
    }
}
