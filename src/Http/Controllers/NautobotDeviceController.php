<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Http\Controllers;

use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use LibreNMS\Plugins\Nautobot\NautobotServiceProvider;
use LibreNMS\Plugins\Nautobot\Services\NautobotDataService;
use LibreNMS\Plugins\Nautobot\Tabs\NautobotTab;

final class NautobotDeviceController
{
    public function show(Device $device, Request $request, NautobotTab $tab): mixed
    {
        Gate::authorize('view', $device);
        abort_unless($tab->visible($device), 403);

        return view('device.tabs.nautobot', [
            'device' => $device,
            'data' => $tab->data($device, $request),
        ]);
    }

    /** On-demand cable / patch panel trace for an interface UUID on this device. */
    public function trace(Device $device, string $interfaceId, NautobotDataService $service): JsonResponse
    {
        Gate::authorize('view', $device);
        abort_unless(NautobotServiceProvider::isEnabled(), 403);

        $res = $service->traceInterface($interfaceId);

        return response()->json($res, $res['ok'] ? 200 : 502);
    }

    /** Trigger an allowlisted Nautobot Job for this device. */
    public function runJob(Device $device, Request $request, NautobotDataService $service): JsonResponse
    {
        Gate::authorize('view', $device);
        abort_unless(NautobotServiceProvider::isEnabled(), 403);

        $jobId = trim((string) $request->input('job', ''));
        if ($jobId === '') {
            return response()->json(['ok' => false, 'message' => 'Missing job identifier.'], 422);
        }

        $res = $service->runAllowedJob($jobId, $device);

        return response()->json($res, $res['ok'] ? 200 : 400);
    }
}
