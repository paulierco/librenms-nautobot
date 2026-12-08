<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use LibreNMS\Plugins\Nautobot\NautobotServiceProvider;
use LibreNMS\Plugins\Nautobot\Services\NautobotClient;
use LibreNMS\Plugins\Nautobot\Services\NautobotDataService;
use LibreNMS\Plugins\Nautobot\Services\SettingsStore;

final class NautobotSettingsController
{
    public function show(Request $request): mixed
    {
        $this->authorizeAdmin($request);

        return view('nautobot::settings.index', [
            'settings' => SettingsStore::all(true),
        ]);
    }

    public function save(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $saved = SettingsStore::save($request->all());
        try {
            Cache::forget('nautobot.fleet.overview');
        } catch (\Throwable) {
            // ignore cache driver errors
        }

        return redirect()
            ->route('nautobot.settings')
            ->with($saved ? 'nb_ok' : 'nb_err', $saved ? 'Nautobot settings saved.' : 'Could not save settings to plugins table.');
    }

    /** Test connection using submitted form values (falling back to saved token if token field is blank). */
    public function testConnection(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $current = SettingsStore::all(true);
        $url = trim((string) $request->input('url', $current['url'] ?? ''));
        $token = trim((string) $request->input('token', ''));
        if ($token === '') {
            $token = (string) ($current['token'] ?? '');
        }
        $verifySsl = $request->has('verify_ssl')
            ? filter_var($request->input('verify_ssl'), FILTER_VALIDATE_BOOL)
            : (bool) ($current['verify_ssl'] ?? true);
        $timeout = (int) $request->input('timeout', $current['timeout'] ?? 8);
        $caBundle = trim((string) $request->input('ca_bundle', $current['ca_bundle'] ?? ''));

        $client = new NautobotClient($url, $token, $verifySsl, max(2, min(30, $timeout)), null, null, $caBundle);
        $res = $client->testConnection();

        return response()->json($res, $res['ok'] ? 200 : 502);
    }

    /** List enabled Nautobot Jobs for the Settings UI Job Picker. */
    public function listJobs(Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeAdmin($request);

        $res = $service->listAvailableJobs();

        return response()->json($res, $res['ok'] ? 200 : 502);
    }

    private function authorizeAdmin(Request $request): void
    {
        abort_unless(
            NautobotServiceProvider::isEnabled() && SettingsStore::isAdmin($request->user()),
            403
        );
    }
}
