<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Http\Controllers;

use Illuminate\Http\Request;
use LibreNMS\Plugins\Nautobot\NautobotServiceProvider;
use LibreNMS\Plugins\Nautobot\Services\NautobotDataService;

final class NautobotOverviewController
{
    public function index(Request $request, NautobotDataService $service): mixed
    {
        abort_unless(NautobotServiceProvider::isEnabled() && $request->user() !== null, 403);

        $refresh = $request->query('refresh') === '1';

        return view('nautobot::overview.index', [
            'fleet' => $service->fleetOverview($refresh),
        ]);
    }
}
