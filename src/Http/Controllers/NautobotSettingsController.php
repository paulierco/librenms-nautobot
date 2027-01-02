<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use LibreNMS\Plugins\Nautobot\NautobotServiceProvider;
use LibreNMS\Plugins\Nautobot\Services\ApiMetricsStore;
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

        $current = SettingsStore::all(true);
        $oldUrl = rtrim(trim((string) ($current['url'] ?? '')), '/');
        $submittedUrl = rtrim(trim((string) $request->input('url', '')), '/');
        $envUrl = rtrim(trim((string) config('nautobot.url', '')), '/');
        $envToken = trim((string) config('nautobot.token', ''));
        $envWriteToken = trim((string) config('nautobot.write_token', ''));
        $newUrl = $submittedUrl !== '' ? $submittedUrl : $envUrl;
        $newToken = trim((string) $request->input('token', ''));
        $newWriteToken = trim((string) $request->input('write_token', ''));
        $clearToken = filter_var($request->input('clear_token'), FILTER_VALIDATE_BOOL);
        $hasDbToken = ! empty($current['has_db_token']);
        $hasDbWriteToken = ! empty($current['has_db_write_token']);
        $originChanged = $oldUrl !== '' && ! NautobotClient::matchesOrigin($oldUrl, $newUrl);
        $settingUrlFromBlank = $oldUrl === '' && $newUrl !== '';
        $mustGuardReadToken = $originChanged || ($settingUrlFromBlank && $hasDbToken);
        $mustClearWriteToken = $originChanged || ($settingUrlFromBlank && $hasDbWriteToken);

        if ($mustGuardReadToken && $newToken === '' && ! $clearToken) {
            if ($newUrl === '') {
                if ($hasDbToken) {
                    $msg = $envToken !== ''
                        ? 'Settings were not saved. Enter an API token when clearing the Nautobot URL (saved tokens are never kept without a matching URL), or check "Clear saved DB token" to clear it (NAUTOBOT_TOKEN remains set in .env).'
                        : 'Settings were not saved. Enter an API token when clearing the Nautobot URL (saved tokens are never kept without a matching URL), or check "Clear saved DB token" to clear it and leave the token unset.';
                } else {
                    $msg = 'Settings were not saved. Enter an API token when clearing the Nautobot URL (saved DB tokens are never kept without a matching URL). If NAUTOBOT_WRITE_TOKEN is set in .env it may still apply for writes.';
                }
            } elseif ($hasDbToken) {
                $msg = $envToken !== ''
                    ? 'Settings were not saved. Enter an API token when changing the Nautobot URL (the saved token is never reused for a different host, scheme, or port), or check "Clear saved DB token" to clear it and send NAUTOBOT_TOKEN from .env to the new host.'
                    : 'Settings were not saved. Enter an API token when changing the Nautobot URL (the saved token is never reused for a different host, scheme, or port), or check "Clear saved DB token" to clear it and leave the token unset.';
            } else {
                $msg = 'Settings were not saved. Enter an API token when changing the Nautobot URL (saved DB tokens are never reused for a different host, scheme, or port). If NAUTOBOT_WRITE_TOKEN is set in .env it may still apply for writes.';
            }

            return redirect()
                ->route('nautobot.settings')
                ->with('nb_err', $msg);
        }

        $payload = $request->all();
        if ($mustGuardReadToken && $newToken === '' && $clearToken) {
            $payload['clear_token'] = true;
        }
        if ($mustClearWriteToken && $newWriteToken === '') {
            // Never keep an old host's write token after changing or clearing the Nautobot origin.
            $payload['clear_write_token'] = true;
        }

        $saved = SettingsStore::save($payload);
        if ($saved) {
            $effectiveNewUrl = rtrim(trim((string) SettingsStore::get('url', '')), '/');
            $urlChanged = $oldUrl !== '' && $oldUrl !== $effectiveNewUrl;
            try {
                NautobotDataService::forgetFleetCache();
                if ($originChanged || $urlChanged) {
                    $oldHash = sha1($oldUrl);
                    Cache::forget('nautobot.version.'.$oldHash);
                    Cache::forget('nautobot.apps.'.$oldHash);
                    Cache::forget('nautobot.dynamic_groups.members.'.$oldHash);
                    Cache::forget('nautobot.circuit_breaker');
                    // Bump global host cache version to invalidate all device, fleet, & port caches immediately.
                    $hv = (int) Cache::get('nautobot.host_ver', 1);
                    Cache::put('nautobot.host_ver', $hv + 1, 86400 * 30);
                    $knownDevIds = Cache::get('nautobot.cached_device_ids', []);
                    if (is_array($knownDevIds)) {
                        foreach ($knownDevIds as $kid) {
                            $kidInt = (int) $kid;
                            if ($kidInt > 0) {
                                Cache::forget('nautobot.device.'.$kidInt);
                                Cache::forget('nautobot.device.'.$kidInt.'.stale');
                                if ($hv > 1) {
                                    Cache::forget('nautobot.device.h'.$hv.'.'.$kidInt);
                                    Cache::forget('nautobot.device.h'.$hv.'.'.$kidInt.'.stale');
                                }
                            }
                        }
                    }
                    Cache::forget('nautobot.cached_device_ids');
                }
            } catch (\Throwable) {
                // ignore cache driver errors
            }
        }

        if ($mustGuardReadToken && $newToken === '' && $clearToken) {
            if ($newUrl === '') {
                $okMsg = $envToken !== ''
                    ? 'Nautobot settings saved. Saved DB token cleared; Nautobot URL is now unset (NAUTOBOT_TOKEN remains set in .env).'
                    : 'Nautobot settings saved. Saved DB token cleared; Nautobot URL is now unset and no NAUTOBOT_TOKEN is set in .env.';
            } else {
                $okMsg = $envToken !== ''
                    ? 'Nautobot settings saved. Saved DB token cleared; NAUTOBOT_TOKEN from .env will be sent to the new host.'
                    : 'Nautobot settings saved. Saved DB token cleared; no NAUTOBOT_TOKEN is set in .env.';
            }
            if ($envWriteToken !== '' && $newWriteToken === '') {
                $okMsg .= ' Note: NAUTOBOT_WRITE_TOKEN from .env will still apply for writes.';
            }
        } else {
            $okMsg = 'Nautobot settings saved.';
        }

        return redirect()
            ->route('nautobot.settings')
            ->with($saved ? 'nb_ok' : 'nb_err', $saved ? $okMsg : 'Could not save settings to plugins table.');
    }

    /** Test connection using submitted form values (only reuses saved token when URL matches configured origin). */
    public function testConnection(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $current = SettingsStore::all(true);
        $savedUrl = (string) ($current['url'] ?? '');
        $url = trim((string) $request->input('url', $savedUrl));
        $token = trim((string) $request->input('token', ''));
        if ($token === '') {
            if ($savedUrl === '' || ! NautobotClient::matchesOrigin($savedUrl, $url)) {
                return response()->json([
                    'ok' => false,
                    'error' => 'Enter an API token when testing a different Nautobot origin URL (saved token is never sent to another host/scheme/port).',
                ], 422);
            }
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

    /** Render the API Health & Scalability Dashboard. */
    public function health(Request $request, NautobotClient $client): mixed
    {
        $this->authorizeAdmin($request);

        return view('nautobot::health.index', [
            'health' => $this->buildHealthPayload($client),
        ]);
    }

    /** JSON API Health metrics endpoint for external monitoring & automation. */
    public function healthJson(Request $request, NautobotClient $client): JsonResponse
    {
        if (! $request->attributes->get(\LibreNMS\Plugins\Nautobot\Http\Middleware\NautobotApiAuth::ATTR_BEARER, false)) {
            $this->authorizeAdmin($request);
        }

        return response()->json($this->buildHealthPayload($client));
    }

    /** @return array<string, mixed> */
    private function buildHealthPayload(NautobotClient $client): array
    {
        $metrics = ApiMetricsStore::summary();
        $probe = $client->isConfigured() ? $client->testConnection() : [
            'ok' => false,
            'version' => '',
            'latency_ms' => 0,
            'graphql_ok' => false,
            'apps' => [],
            'error' => 'Not configured',
        ];
        $circuit = $client->circuitState();

        $unresolvedCount = 0;
        try {
            $fleet = Cache::get(NautobotDataService::fleetCacheKey());
            if (is_array($fleet) && NautobotDataService::cachedMatchesBaseUrl($fleet, $client->baseUrl()) && is_array($fleet['audit'] ?? null)) {
                $unresolvedCount = count($fleet['audit']['shadowDevices'] ?? []) + count($fleet['audit']['ambiguousDevices'] ?? []);
            }
        } catch (\Throwable) {
        }

        $missingTables = [];
        foreach (['nautobot_doc_exceptions', 'nautobot_doc_monthly', 'nautobot_compliance_trends', 'nautobot_issues'] as $tbl) {
            if (! \LibreNMS\Plugins\Nautobot\Services\StateTableHelper::hasTable($tbl)) {
                $missingTables[] = $tbl;
            }
        }
        $damagedLegacy = array_values(array_filter([
            \LibreNMS\Plugins\Nautobot\Services\DocumentationScoreStore::hasDamagedLegacyFile(),
            \LibreNMS\Plugins\Nautobot\Services\ComplianceTrendStore::hasDamagedLegacyFile(),
        ]));

        return [
            'configured' => $client->isConfigured(),
            'base_url' => $client->baseUrl(),
            'auth_ok' => (bool) ($probe['ok'] ?? false),
            'error' => $probe['error'] ?? null,
            'nautobot_version' => (string) ($probe['version'] ?? ''),
            'adapter_major' => $client->isConfigured() ? $client->adapter()->majorVersion() : 3,
            'probe_latency_ms' => (int) ($probe['latency_ms'] ?? 0),
            'graphql_ok' => (bool) ($probe['graphql_ok'] ?? false),
            'installed_apps' => is_array($probe['apps'] ?? null) ? $probe['apps'] : [],
            'dedicated_write_token' => $client->hasDedicatedWriteToken(),
            'webhook_enabled' => trim((string) SettingsStore::get('webhook_secret', '')) !== '',
            'api_token_enabled' => trim((string) SettingsStore::get('api_token', '')) !== '',
            'storage_backend' => (string) ($metrics['storage_backend'] ?? 'json'),
            'cache_driver' => (string) config('cache.default', 'file'),
            'cache_ttl' => (int) SettingsStore::get('cache_ttl', 60),
            'circuit' => $circuit,
            'metrics' => $metrics,
            'unresolved_devices' => $unresolvedCount,
            'missing_tables' => $missingTables,
            'damaged_legacy_files' => $damagedLegacy,
            'tasks' => ApiMetricsStore::taskStatuses(),
            'freshness_policy' => [
                ['module' => 'Device mapping', 'recommended' => '15–60 minutes'],
                ['module' => 'Rack information', 'recommended' => '1 hour'],
                ['module' => 'Cable documentation', 'recommended' => '15 minutes'],
                ['module' => 'Contacts', 'recommended' => '1 hour'],
                ['module' => 'Lifecycle information', 'recommended' => '6–24 hours'],
                ['module' => 'Compliance status', 'recommended' => '5–15 minutes'],
                ['module' => 'Active jobs', 'recommended' => '10–30 seconds'],
                ['module' => 'Maintenance windows', 'recommended' => '1–5 minutes'],
            ],
        ];
    }

    private function authorizeAdmin(Request $request): void
    {
        abort_unless(
            NautobotServiceProvider::isEnabled() && SettingsStore::isAdmin($request->user()),
            403
        );
    }
}
