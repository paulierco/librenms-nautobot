<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Http\Controllers;

use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use LibreNMS\Plugins\Nautobot\NautobotServiceProvider;
use LibreNMS\Plugins\Nautobot\Services\DocumentationScoreStore;
use LibreNMS\Plugins\Nautobot\Services\IssueHistoryStore;
use LibreNMS\Plugins\Nautobot\Services\NautobotDataService;
use LibreNMS\Plugins\Nautobot\Services\SettingsStore;
use LibreNMS\Plugins\Nautobot\Services\WriteAuditStore;

final class NautobotOverviewController
{
    public function index(Request $request, NautobotDataService $service): mixed
    {
        abort_unless(NautobotServiceProvider::isEnabled() && SettingsStore::canViewFleet($request->user()), 403);

        $refresh = $request->query('refresh') === '1';
        $fleet = $service->fleetOverview($refresh);
        if (! SettingsStore::canViewConfigText($request->user(), false)) {
            $fleet = NautobotDataService::redactConfigText($fleet);
        }

        return view('nautobot::overview.index', [
            'fleet' => $fleet,
            'last24Hours' => IssueHistoryStore::last24HoursSummary(),
            'eolWindow' => (int) $request->query('eol_days', 0),
            'filterLocation' => trim((string) $request->query('location', '')),
            'filterRole' => trim((string) $request->query('role', '')),
            'filterTag' => trim((string) $request->query('tag', '')),
            'isAdmin' => SettingsStore::isAdmin($request->user()),
        ]);
    }

    /** Dedicated Firmware Upgrade Campaign Planner page. */
    public function firmware(Request $request, NautobotDataService $service): mixed
    {
        abort_unless(NautobotServiceProvider::isEnabled() && SettingsStore::canViewFleet($request->user()), 403);

        return view('nautobot::overview.firmware', [
            'fleet' => $service->fleetOverview($request->query('refresh') === '1'),
            'isAdmin' => SettingsStore::isAdmin($request->user()),
        ]);
    }

    /** Dedicated Prioritized CVE Exposure page. */
    public function security(Request $request, NautobotDataService $service): mixed
    {
        abort_unless(NautobotServiceProvider::isEnabled() && SettingsStore::canViewFleet($request->user()), 403);

        return view('nautobot::overview.security', [
            'fleet' => $service->fleetOverview($request->query('refresh') === '1'),
            'isAdmin' => SettingsStore::isAdmin($request->user()),
        ]);
    }

    /** Dedicated Spare Equipment Planning page. */
    public function spares(Request $request, NautobotDataService $service): mixed
    {
        abort_unless(NautobotServiceProvider::isEnabled() && SettingsStore::canViewFleet($request->user()), 403);

        return view('nautobot::overview.spares', [
            'fleet' => $service->fleetOverview($request->query('refresh') === '1'),
            'isAdmin' => SettingsStore::isAdmin($request->user()),
        ]);
    }

    /** Proxy a Nautobot ImageAttachment (Device / Rack / Location photo) without exposing the API token. */
    public function image(string $attachmentId, Request $request, NautobotDataService $service): mixed
    {
        $user = $request->user();
        abort_unless(NautobotServiceProvider::isEnabled() && $user !== null, 403);

        $device = null;
        if (! SettingsStore::canViewFleet($user)) {
            $deviceId = (int) $request->query('device', 0);
            abort_unless($deviceId > 0, 403, 'A device parameter is required for restricted users.');
            $device = Device::query()->find($deviceId);
            abort_unless($device !== null, 403, 'Device not found or inaccessible.');
            Gate::authorize('view', $device);
        }

        $res = $service->proxyImage($attachmentId, $device);
        if (! $res['ok']) {
            if ($res['status'] === 401 && ! empty($res['nautobot_url']) && str_contains((string) $request->header('Accept', ''), 'text/html')) {
                return redirect()->away((string) $res['nautobot_url']);
            }
            abort(in_array($res['status'], [401, 403, 404], true) ? $res['status'] : 502, $res['error'] ?? 'Image unavailable');
        }

        return response($res['body'], 200, [
            'Content-Type' => $res['content_type'],
            'Cache-Control' => 'private, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Export Hardware EoS / EoL notices as CSV for lifecycle planning (formula-injection safe). */
    public function exportEolCsv(Request $request, NautobotDataService $service): mixed
    {
        abort_unless(NautobotServiceProvider::isEnabled() && SettingsStore::canViewFleet($request->user()), 403);

        $fleet = $service->fleetOverview(false);
        $rows = is_array($fleet['hwNotices'] ?? null) ? $fleet['hwNotices'] : [];

        $lines = ['Device Type,End of Sale,End of Support,Days Until EoL,Documentation URL'];
        foreach ($rows as $hw) {
            $dt = (string) ($hw['device_type']['model'] ?? $hw['device_type']['display'] ?? '');
            $eosale = (string) ($hw['end_of_sale'] ?? '');
            $eos = (string) ($hw['end_of_support'] ?? '');
            $days = $hw['days_until_eol'] !== null ? (string) $hw['days_until_eol'] : '';
            $url = (string) ($hw['documentation_url'] ?? '');
            $lines[] = implode(',', array_map([self::class, 'csvCell'], [$dt, $eosale, $eos, $days, $url]));
        }

        return response(implode("\n", $lines)."\n", 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="nautobot-lifecycle-eol.csv"',
        ]);
    }

    /** Quote a CSV cell and neutralize spreadsheet formula injection (`=`, `+`, `-`, `@`, `\t`, `\r`). */
    public static function csvCell(string $value): string
    {
        if ($value !== '' && preg_match('/\A[=+\-@\t\r]/', $value)) {
            $value = "'".$value;
        }

        return '"'.str_replace('"', '""', $value).'"';
    }

    /** 1-click admin action to add a Nautobot Monitoring Gap device directly into LibreNMS. */
    public function addDevice(Request $request): JsonResponse
    {
        abort_unless(
            NautobotServiceProvider::isEnabled() && SettingsStore::isAdmin($request->user()),
            403
        );

        $name = trim((string) $request->input('name', ''));
        $ip = trim((string) $request->input('ip', ''));
        $target = $ip !== '' ? $ip : $name;

        if ($target === '' || ! preg_match('/\A[A-Za-z0-9._:-]{1,253}\z/', $target)) {
            return response()->json(['ok' => false, 'message' => 'Invalid hostname or IP address.'], 422);
        }

        $args = ['device spec' => $target];
        if ($name !== '' && $name !== $target) {
            $args['--display-name'] = $name;
        }

        try {
            $code = Artisan::call('device:add', $args);
            $output = trim((string) Artisan::output());
            if ($code !== 0) {
                return response()->json(['ok' => false, 'message' => $output !== '' ? $output : 'LibreNMS device:add failed (code '.$code.').'], 422);
            }
            try {
                Cache::forget('nautobot.fleet.overview');
            } catch (\Throwable) {
                // ignore cache errors
            }

            return response()->json([
                'ok' => true,
                'message' => $output !== '' ? $output : "Added {$target} to LibreNMS.",
            ]);
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /** Record or update an accepted documentation exception (admin only). */
    public function addException(Request $request, NautobotDataService $service): JsonResponse
    {
        abort_unless(NautobotServiceProvider::isEnabled() && SettingsStore::isAdmin($request->user()), 403);

        $target = trim((string) $request->input('target', ''));
        $reason = trim((string) $request->input('reason', ''));
        $rawCat = trim((string) $request->input('category', ''));
        if ($target === '' || $reason === '') {
            return response()->json(['ok' => false, 'message' => 'Target device/site and reason are required.'], 422);
        }
        $catKey = DocumentationScoreStore::translateLegacyCategory($rawCat);
        if ($catKey === null) {
            return response()->json(['ok' => false, 'message' => 'Unknown exception category. Please select a valid problem type from the list.'], 422);
        }
        $allowedTypes = DocumentationScoreStore::allowedTargetTypesForCategory($catKey);
        if ($allowedTypes === []) {
            return response()->json(['ok' => false, 'message' => 'This problem type cannot be accepted as an exception.'], 422);
        }

        $existingId = trim((string) $request->input('id', ''));
        $explicitType = strtolower(trim((string) $request->input('target_type', '')));
        $explicitId = trim((string) $request->input('target_id', ''));
        if (($explicitType === '') !== ($explicitId === '')) {
            return response()->json(['ok' => false, 'message' => 'No device or site with this name.'], 422);
        }
        if ($explicitType !== '' && ! in_array($explicitType, ['site', 'stack', 'nautobot_device', 'librenms_device'], true)) {
            return response()->json(['ok' => false, 'message' => 'No device or site with this name.'], 422);
        }

        // Preserve unchanged target_type & target_id when editing an existing row (even if renamed/deleted),
        // while still validating the category against allowed target types.
        $preservedExisting = null;
        if ($existingId !== '' && $explicitType !== '' && $explicitId !== '') {
            foreach (DocumentationScoreStore::listExceptions()['all'] as $exRow) {
                if ((string) ($exRow['id'] ?? '') === $existingId) {
                    $exType = strtolower(trim((string) ($exRow['target_type'] ?? '')));
                    $exId = trim((string) ($exRow['target_id'] ?? ''));
                    if ($exType !== '' && $exId !== '' && $exType === $explicitType && $exId === $explicitId) {
                        $preservedExisting = $exRow;
                    }
                    break;
                }
            }
        }

        $resolvedType = '';
        $resolvedId = '';
        $resolvedName = $target;

        $isStackCategory = in_array($catKey, ['rack_missing', 'ip_missing', 'monitoring_gap'], true);
        if ($preservedExisting !== null) {
            if (! in_array($explicitType, $allowedTypes, true)) {
                return response()->json(['ok' => false, 'message' => 'This exception category does not apply to a '.$explicitType.'.'], 422);
            }
            $resolvedType = $explicitType;
            $resolvedId = $explicitId;
            $resolvedName = trim((string) ($preservedExisting['target'] ?? '')) ?: $target;
            // Convert stack member -> stack when editing into a stack-scoped category (rack/ip/monitoring_gap).
            // Keep the raw ID if the device is no longer in the fleet or fleet data is unavailable.
            if ($isStackCategory && $explicitType === 'nautobot_device') {
                $editFleet = $service->fleetOverview(false);
                if (! empty($editFleet['connected']) && is_array($editFleet['devices'] ?? null)) {
                    $vcIdFound = '';
                    $vcNameFound = '';
                    foreach ($editFleet['devices'] as $nbd) {
                        if (trim((string) ($nbd['id'] ?? '')) === $explicitId) {
                            $vcIdFound = trim((string) ($nbd['virtual_chassis_id'] ?? ''));
                            $vcNameFound = trim((string) ($nbd['virtual_chassis_name'] ?? ''));
                            break;
                        }
                    }
                    if ($vcIdFound !== '') {
                        if ($vcNameFound === '') {
                            foreach ($editFleet['devices'] as $nbd) {
                                if (trim((string) ($nbd['virtual_chassis_id'] ?? '')) === $vcIdFound && trim((string) ($nbd['virtual_chassis_name'] ?? '')) !== '') {
                                    $vcNameFound = trim((string) $nbd['virtual_chassis_name']);
                                    break;
                                }
                            }
                        }
                        $resolvedType = 'stack';
                        $resolvedId = $vcIdFound;
                        $resolvedName = $vcNameFound !== '' ? $vcNameFound : $resolvedName;
                    }
                }
            }
        } else {
            // Validate target against Nautobot sites, stacks, Nautobot devices, and LibreNMS devices.
            $fleet = $service->fleetOverview(false);
            if (empty($fleet['connected'])) {
                return response()->json(['ok' => false, 'message' => 'Cannot validate target: Nautobot fleet data is unavailable.'], 503);
            }
            $fleetDevices = is_array($fleet['devices'] ?? null) ? $fleet['devices'] : [];
            $siteScores = is_array($fleet['audit']['siteScores'] ?? null) ? $fleet['audit']['siteScores'] : [];
            $filterLocs = is_array($fleet['filterOptions']['locations'] ?? null) ? $fleet['filterOptions']['locations'] : [];
            $monitoringGaps = is_array($fleet['audit']['monitoringGaps'] ?? null) ? $fleet['audit']['monitoringGaps'] : [];
            $matchedNbByDevId = is_array($fleet['audit']['matchedNbByDeviceId'] ?? null) ? $fleet['audit']['matchedNbByDeviceId'] : [];
            $isDriftCategory = ! $isStackCategory && ! in_array($catKey, ['missing_in_nautobot', 'ambiguous_match'], true);

            // Authoritative site map (lowercase name => canonical name).
            $knownSites = [];
            foreach ($filterLocs as $locName) {
                $ln = trim((string) $locName);
                if ($ln !== '') {
                    $knownSites[strtolower($ln)] = $ln;
                }
            }
            foreach ($siteScores as $ss) {
                $sn = trim((string) ($ss['site'] ?? ''));
                if ($sn !== '' && ! isset($knownSites[strtolower($sn)])) {
                    $knownSites[strtolower($sn)] = $sn;
                }
            }

            // Authoritative stack map (vc id => canonical stack name).
            $knownStacks = [];
            foreach ($fleetDevices as $nbd) {
                $vcId = trim((string) ($nbd['virtual_chassis_id'] ?? ''));
                $vcName = trim((string) ($nbd['virtual_chassis_name'] ?? ''));
                if ($vcId !== '' && ! isset($knownStacks[$vcId])) {
                    $knownStacks[$vcId] = $vcName !== '' ? $vcName : trim((string) ($nbd['name'] ?? $vcId));
                }
            }
            foreach ($monitoringGaps as $gap) {
                $vcId = trim((string) ($gap['virtual_chassis_id'] ?? ''));
                $gapName = trim((string) ($gap['name'] ?? ''));
                if ($vcId !== '' && ! isset($knownStacks[$vcId])) {
                    $knownStacks[$vcId] = $gapName !== '' ? $gapName : $vcId;
                }
            }

            // Authoritative Nautobot device map (uuid => device array).
            $knownNbDevices = [];
            foreach ($fleetDevices as $nbd) {
                $id = trim((string) ($nbd['id'] ?? ''));
                $name = trim((string) ($nbd['name'] ?? ''));
                if ($id !== '' && $name !== '') {
                    $knownNbDevices[$id] = $nbd;
                }
            }

            if ($explicitType !== '' && $explicitId !== '') {
                if (! in_array($explicitType, $allowedTypes, true)) {
                    return response()->json(['ok' => false, 'message' => 'This exception category does not apply to a '.$explicitType.'.'], 422);
                }
                if ($explicitType === 'site') {
                    $siteKey = strtolower($explicitId);
                    if (isset($knownSites[$siteKey])) {
                        $resolvedType = 'site';
                        $resolvedId = $siteKey;
                        $resolvedName = $knownSites[$siteKey];
                    }
                } elseif ($explicitType === 'stack') {
                    if (isset($knownStacks[$explicitId])) {
                        $resolvedType = 'stack';
                        $resolvedId = $explicitId;
                        $resolvedName = $knownStacks[$explicitId];
                    }
                } elseif ($explicitType === 'nautobot_device') {
                    if (isset($knownNbDevices[$explicitId])) {
                        $nbd = $knownNbDevices[$explicitId];
                        $vcId = trim((string) ($nbd['virtual_chassis_id'] ?? ''));
                        if ($isStackCategory && $vcId !== '') {
                            $resolvedType = 'stack';
                            $resolvedId = $vcId;
                            $resolvedName = $knownStacks[$vcId] ?? trim((string) ($nbd['name'] ?? $vcId));
                        } else {
                            $resolvedType = 'nautobot_device';
                            $resolvedId = $explicitId;
                            $resolvedName = trim((string) ($nbd['name'] ?? ''));
                        }
                    }
                } elseif ($explicitType === 'librenms_device') {
                    if (ctype_digit($explicitId) && class_exists(Device::class)) {
                        $ldRow = Device::query()->where('device_id', (int) $explicitId)->first(['device_id', 'hostname']);
                        if ($ldRow !== null) {
                            $resolvedType = 'librenms_device';
                            $resolvedId = (string) ((int) $ldRow->device_id);
                            $resolvedName = (string) $ldRow->hostname;
                        }
                    }
                }
            } else {
                $targetLow = strtolower($target);
                $siteMatches = [];
                $stackMatches = [];
                $nbExact = [];
                $nbShort = [];
                $lnmsExact = [];
                $lnmsShort = [];

                if (in_array('site', $allowedTypes, true) && isset($knownSites[$targetLow])) {
                    $siteMatches[$targetLow] = ['type' => 'site', 'id' => $targetLow, 'name' => $knownSites[$targetLow]];
                }

                if (in_array('stack', $allowedTypes, true)) {
                    foreach ($knownStacks as $vcId => $vcName) {
                        if (strtolower($vcName) === $targetLow) {
                            $stackMatches[$vcId] = ['type' => 'stack', 'id' => $vcId, 'name' => $vcName];
                        }
                    }
                }

                if (in_array('nautobot_device', $allowedTypes, true)) {
                    foreach ($knownNbDevices as $id => $nbd) {
                        $name = trim((string) ($nbd['name'] ?? ''));
                        $nLow = strtolower($name);
                        $short = str_contains($nLow, '.') ? explode('.', $nLow, 2)[0] : $nLow;
                        $vcId = trim((string) ($nbd['virtual_chassis_id'] ?? ''));
                        $entryType = ($isStackCategory && $vcId !== '') ? 'stack' : 'nautobot_device';
                        $entryId = ($isStackCategory && $vcId !== '') ? $vcId : $id;
                        $entryName = ($isStackCategory && $vcId !== '') ? ($knownStacks[$vcId] ?? $name) : $name;
                        if ($nLow === $targetLow) {
                            $nbExact[$entryId] = ['type' => $entryType, 'id' => $entryId, 'name' => $entryName];
                        } elseif ($short !== '' && $short === $targetLow) {
                            $nbShort[$entryId] = ['type' => $entryType, 'id' => $entryId, 'name' => $entryName];
                        }
                    }
                    // For drift categories, allow typing a matched LibreNMS hostname/sysName and resolve to its Nautobot UUID.
                    if ($isDriftCategory && $matchedNbByDevId !== [] && class_exists(Device::class)) {
                        $exactRows = Device::query()
                            ->whereRaw('LOWER(hostname) = ?', [$targetLow])
                            ->orWhereRaw('LOWER(sysName) = ?', [$targetLow])
                            ->get(['device_id', 'hostname', 'sysName']);
                        foreach ($exactRows as $ld) {
                            $m = $matchedNbByDevId[(int) $ld->device_id] ?? null;
                            if (is_array($m) && trim((string) ($m['id'] ?? '')) !== '') {
                                $mId = (string) $m['id'];
                                $nbExact[$mId] = ['type' => 'nautobot_device', 'id' => $mId, 'name' => (string) ($m['name'] ?? $ld->hostname)];
                            }
                        }
                        if ($nbExact === []) {
                            $likeTarget = \LibreNMS\Plugins\Nautobot\Services\LocalDeviceResolver::escapeLike($targetLow);
                            $escapeSql = \LibreNMS\Plugins\Nautobot\Services\LocalDeviceResolver::likeEscapeClause();
                            $shortRows = Device::query()
                                ->whereRaw("LOWER(hostname) LIKE ? {$escapeSql}", [$likeTarget.'.%'])
                                ->get(['device_id', 'hostname', 'sysName']);
                            foreach ($shortRows as $ld) {
                                $m = $matchedNbByDevId[(int) $ld->device_id] ?? null;
                                if (is_array($m) && trim((string) ($m['id'] ?? '')) !== '') {
                                    $mId = (string) $m['id'];
                                    $nbShort[$mId] = ['type' => 'nautobot_device', 'id' => $mId, 'name' => (string) ($m['name'] ?? $ld->hostname)];
                                }
                            }
                        }
                    }
                }

                if (in_array('librenms_device', $allowedTypes, true) && class_exists(Device::class)) {
                    $rows = Device::query()
                        ->whereRaw('LOWER(hostname) = ?', [$targetLow])
                        ->orWhereRaw('LOWER(sysName) = ?', [$targetLow])
                        ->get(['device_id', 'hostname', 'sysName']);
                    foreach ($rows as $ld) {
                        $lid = (string) ((int) $ld->device_id);
                        $lnmsExact[$lid] = ['type' => 'librenms_device', 'id' => $lid, 'name' => (string) $ld->hostname];
                    }
                    if ($lnmsExact === []) {
                        $likeTarget = \LibreNMS\Plugins\Nautobot\Services\LocalDeviceResolver::escapeLike($targetLow);
                        $escapeSql = \LibreNMS\Plugins\Nautobot\Services\LocalDeviceResolver::likeEscapeClause();
                        $shortRows = Device::query()
                            ->whereRaw("LOWER(hostname) LIKE ? {$escapeSql}", [$likeTarget.'.%'])
                            ->get(['device_id', 'hostname', 'sysName']);
                        foreach ($shortRows as $ld) {
                            $lid = (string) ((int) $ld->device_id);
                            $lnmsShort[$lid] = ['type' => 'librenms_device', 'id' => $lid, 'name' => (string) $ld->hostname];
                        }
                    }
                }

                $pick = $siteMatches !== [] ? $siteMatches
                    : ($stackMatches !== [] ? $stackMatches
                    : ($nbExact !== [] ? $nbExact
                    : ($nbShort !== [] ? $nbShort
                    : ($lnmsExact !== [] ? $lnmsExact : $lnmsShort))));

                if (count($pick) > 1) {
                    return response()->json(['ok' => false, 'message' => 'More than one device has this name. Use the full name.'], 422);
                }
                if (count($pick) === 1) {
                    $only = array_values($pick)[0];
                    $resolvedType = $only['type'];
                    $resolvedId = $only['id'];
                    $resolvedName = $only['name'];
                } else {
                    // Distinguish wrong-type match from truly unknown target.
                    $disallowedHit = null;
                    if (! in_array('site', $allowedTypes, true) && isset($knownSites[$targetLow])) {
                        $disallowedHit = 'site';
                    } elseif (! in_array('stack', $allowedTypes, true)) {
                        foreach ($knownStacks as $vcName) {
                            if (strtolower($vcName) === $targetLow) {
                                $disallowedHit = 'stack';
                                break;
                            }
                        }
                    }
                    if ($disallowedHit === null && ! in_array('nautobot_device', $allowedTypes, true)) {
                        foreach ($knownNbDevices as $nbd) {
                            $nLow = strtolower(trim((string) ($nbd['name'] ?? '')));
                            $short = str_contains($nLow, '.') ? explode('.', $nLow, 2)[0] : $nLow;
                            if ($nLow === $targetLow || ($short !== '' && $short === $targetLow)) {
                                $disallowedHit = 'nautobot_device';
                                break;
                            }
                        }
                    }
                    if ($disallowedHit === null && ! in_array('librenms_device', $allowedTypes, true) && class_exists(Device::class)) {
                        $likeTarget = \LibreNMS\Plugins\Nautobot\Services\LocalDeviceResolver::escapeLike($targetLow);
                        $escapeSql = \LibreNMS\Plugins\Nautobot\Services\LocalDeviceResolver::likeEscapeClause();
                        $hasLnms = Device::query()
                            ->whereRaw('LOWER(hostname) = ?', [$targetLow])
                            ->orWhereRaw('LOWER(sysName) = ?', [$targetLow])
                            ->orWhereRaw("LOWER(hostname) LIKE ? {$escapeSql}", [$likeTarget.'.%'])
                            ->exists();
                        if ($hasLnms) {
                            $disallowedHit = 'librenms_device';
                        }
                    }
                    if ($disallowedHit !== null) {
                        return response()->json(['ok' => false, 'message' => 'This exception category does not apply to a '.$disallowedHit.'.'], 422);
                    }
                }
            }
        }

        if ($resolvedType === '' || $resolvedId === '') {
            return response()->json(['ok' => false, 'message' => 'No device or site with this name.'], 422);
        }

        try {
            $entry = DocumentationScoreStore::addException([
                'id' => $existingId,
                'target' => $resolvedName,
                'target_type' => $resolvedType,
                'target_id' => $resolvedId,
                'category' => $catKey,
                'reason' => $reason,
                'owner' => trim((string) $request->input('owner', '')) ?: (string) ($request->user()->username ?? 'admin'),
                'expires_at' => (string) $request->input('expires_at', ''),
            ]);
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'message' => 'Could not save exception: '.$e->getMessage()], 500);
        }
        try {
            Cache::forget('nautobot.fleet.overview');
        } catch (\Throwable) {
        }

        return response()->json(['ok' => true, 'exception' => $entry]);
    }

    /** Remove an accepted documentation exception (admin only). */
    public function removeException(string $exceptionId, Request $request): JsonResponse
    {
        abort_unless(NautobotServiceProvider::isEnabled() && SettingsStore::isAdmin($request->user()), 403);

        try {
            $removed = DocumentationScoreStore::removeException($exceptionId);
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'message' => 'Could not remove exception: '.$e->getMessage()], 500);
        }
        try {
            Cache::forget('nautobot.fleet.overview');
        } catch (\Throwable) {
        }

        return response()->json(['ok' => $removed], $removed ? 200 : 404);
    }

    /** Record an administrator batch approval in the Bulk Reconciliation Work Queue audit trail. */
    public function approveQueueBatch(Request $request): JsonResponse
    {
        abort_unless(NautobotServiceProvider::isEnabled() && SettingsStore::isAdmin($request->user()), 403);

        $batchKey = trim((string) $request->input('batch_key', ''));
        $issue = trim((string) $request->input('issue', $batchKey));
        $region = trim((string) $request->input('region', 'All Regions'));
        $count = max(0, (int) $request->input('count', 0));
        $notes = trim((string) $request->input('notes', ''));
        if ($batchKey === '') {
            return response()->json(['ok' => false, 'message' => 'Missing batch key.'], 422);
        }

        $entry = WriteAuditStore::record(
            $request->user(),
            0,
            'fleet-queue',
            'queue_batch_approve',
            $batchKey,
            ['region' => $region, 'count' => $count],
            ['issue' => $issue, 'region' => $region, 'count' => $count, 'notes' => $notes],
            true,
            "Marked reviewed: {$issue} ({$count} item(s), {$region})"
        );
        try {
            Cache::forget('nautobot.fleet.overview');
        } catch (\Throwable) {
        }

        $resp = ['ok' => true, 'approval' => $entry];
        if (empty($entry['audit_saved'])) {
            $resp['audit_saved'] = false;
        }

        return response()->json($resp);
    }

    /** Generate a complete offline/printable Site Documentation Package for local IT & field engineers. */
    public function sitePackage(Request $request, NautobotDataService $service): mixed
    {
        abort_unless(NautobotServiceProvider::isEnabled() && SettingsStore::canViewFleet($request->user()), 403);

        $siteName = trim((string) $request->query('site', ''));
        $fleet = $service->fleetOverview(false);
        if (! SettingsStore::canViewConfigText($request->user(), false)) {
            $fleet = NautobotDataService::redactConfigText($fleet);
        }
        $audit = is_array($fleet['audit'] ?? null) ? $fleet['audit'] : [];

        $siteScore = null;
        foreach (($audit['siteScores'] ?? []) as $ss) {
            if (strcasecmp((string) ($ss['site'] ?? ''), $siteName) === 0) {
                $siteScore = $ss;
                break;
            }
        }
        $siteReadiness = null;
        foreach (($audit['siteReadiness'] ?? []) as $sr) {
            if (strcasecmp((string) ($sr['site'] ?? ''), $siteName) === 0) {
                $siteReadiness = $sr;
                break;
            }
        }

        $devices = array_values(array_filter(
            is_array($fleet['devices'] ?? null) ? $fleet['devices'] : [],
            static fn (array $d): bool => $siteName === '' || strcasecmp((string) ($d['location'] ?? ''), $siteName) === 0
        ));
        $racks = [];
        foreach ($devices as $d) {
            $rk = trim((string) ($d['rack'] ?? '')) ?: 'Unracked';
            $racks[$rk][] = $d;
        }
        ksort($racks);

        $circuits = array_values(array_filter(
            is_array($fleet['circuitHealth'] ?? null) ? $fleet['circuitHealth'] : [],
            static fn (array $c): bool => $siteName === '' || strcasecmp((string) ($c['location'] ?? ''), $siteName) === 0
        ));
        $drift = array_values(array_filter(
            is_array($audit['driftDevices'] ?? null) ? $audit['driftDevices'] : [],
            static fn (array $d): bool => $siteName === '' || strcasecmp((string) ($d['location'] ?? ''), $siteName) === 0
        ));
        $gaps = array_values(array_filter(
            is_array($audit['monitoringGaps'] ?? null) ? $audit['monitoringGaps'] : [],
            static fn (array $g): bool => $siteName === '' || strcasecmp((string) ($g['location'] ?? ''), $siteName) === 0
        ));

        $rawMaintenances = is_array($fleet['maintenances'] ?? null) ? $fleet['maintenances'] : [];
        $upcomingMaintenances = array_values(array_filter(
            $rawMaintenances,
            static fn (mixed $m): bool => is_array($m) && NautobotDataService::isCurrentOrFutureCircuitMaintenance($m)
        ));
        $circuitImpactsAvailable = ! array_key_exists('circuitImpactsAvailable', $fleet) || ! empty($fleet['circuitImpactsAvailable']);
        $circuitImpacts = is_array($fleet['circuitImpacts'] ?? null) ? $fleet['circuitImpacts'] : [];
        $maintAllSites = false;

        if ($siteName !== '') {
            if (! $circuitImpactsAvailable) {
                $maintAllSites = true;
            } else {
                $siteCircuitIds = [];
                foreach ($circuits as $c) {
                    $cid = trim((string) ($c['id'] ?? ''));
                    if ($cid !== '') {
                        $siteCircuitIds[$cid] = true;
                    }
                }
                $siteMaintIds = [];
                foreach ($circuitImpacts as $imp) {
                    if (! is_array($imp)) {
                        continue;
                    }
                    $cObj = $imp['circuit'] ?? null;
                    $cId = is_array($cObj) ? trim((string) ($cObj['id'] ?? '')) : trim((string) $cObj);
                    if ($cId === '' || ! isset($siteCircuitIds[$cId])) {
                        continue;
                    }
                    $mObj = $imp['maintenance'] ?? null;
                    $mId = is_array($mObj) ? trim((string) ($mObj['id'] ?? '')) : trim((string) $mObj);
                    if ($mId !== '') {
                        $siteMaintIds[$mId] = true;
                    }
                }
                $upcomingMaintenances = array_values(array_filter(
                    $upcomingMaintenances,
                    static fn (array $m): bool => isset($siteMaintIds[trim((string) ($m['id'] ?? ''))])
                ));
            }
        }

        return view('nautobot::site.package', [
            'siteName' => $siteName !== '' ? $siteName : 'All Sites',
            'generatedAt' => gmdate('Y-m-d H:i').' UTC',
            'siteScore' => $siteScore,
            'siteReadiness' => $siteReadiness,
            'devices' => $devices,
            'racks' => $racks,
            'circuits' => $circuits,
            'maintenances' => $upcomingMaintenances,
            'maintenancesAllSites' => $maintAllSites,
            'circuitImpactsAvailable' => $circuitImpactsAvailable,
            'hwNotices' => is_array($fleet['hwNotices'] ?? null) ? $fleet['hwNotices'] : [],
            'drift' => $drift,
            'gaps' => $gaps,
            'exceptions' => is_array($audit['docAssessment']['exceptions']['all'] ?? null) ? $audit['docAssessment']['exceptions']['all'] : [],
        ]);
    }
}
