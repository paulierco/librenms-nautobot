<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Console;

use App\Models\Device;
use Illuminate\Console\Command;
use LibreNMS\Plugins\Nautobot\Services\NautobotClient;
use LibreNMS\Plugins\Nautobot\Services\SuppressionStateStore;

/**
 * Opt-in Artisan command that synchronizes Nautobot Device operational status
 * into LibreNMS alerting (`disable_notify`): mutes alerts for Planned / Staged /
 * Maintenance / Decommissioning / Offline devices, and optionally unmutes Active devices.
 *
 * Safety guards:
 * - Exclusive concurrency lock (prevents overlapping runs).
 * - Aborts on incomplete/truncated Nautobot inventory (unless --force).
 * - Plan-before-apply with --max-changes safety cap (unless --force).
 * - Skips ambiguous hostname matches (>1 LibreNMS device).
 * - Ownership-aware suppression: never unmutes manually muted devices or devices
 *   that still have another active suppression reason (e.g. maintenance window).
 */
final class SyncStatusCommand extends Command
{
    protected $signature = 'nautobot:sync-status
        {--mute-statuses=Planned,Staged,Maintenance,Decommissioning,Offline : Comma-separated Nautobot statuses that should mute LibreNMS alerts}
        {--unmute-active : Re-enable LibreNMS alerting (disable_notify=0) when a device status is Active in Nautobot (only for plugin-owned mutes)}
        {--max-changes=50 : Safety cap on maximum alert state changes per run (abort if exceeded unless --force)}
        {--force : Override truncation and max-changes safety aborts}
        {--dry-run : Preview alerting changes without writing to the LibreNMS database}';

    protected $description = 'Sync Nautobot Device operational statuses into LibreNMS alert muting (disable_notify)';

    public function handle(NautobotClient $client): int
    {
        if (! $client->isConfigured()) {
            $this->error('Nautobot is not configured (set NAUTOBOT_URL and NAUTOBOT_TOKEN in .env or Settings UI).');

            return self::FAILURE;
        }

        $lock = SuppressionStateStore::acquireLock('sync-status');
        if ($lock === null) {
            $this->error('Another nautobot:sync-status process is already running. Aborting to prevent concurrent mutations.');

            return self::FAILURE;
        }

        try {
            return $this->runLocked($client);
        } finally {
            SuppressionStateStore::releaseLock($lock);
        }
    }

    private function runLocked(NautobotClient $client): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $unmuteActive = (bool) $this->option('unmute-active');
        $force = (bool) $this->option('force');
        $maxChanges = max(1, (int) $this->option('max-changes'));
        $muteStatuses = self::parseStatusList((string) $this->option('mute-statuses'));

        $devRes = $client->listAll('/api/dcim/devices/', ['depth' => 1, 'limit' => 250], 50, 20000);
        if (! $devRes['available']) {
            $this->error('Unable to query Nautobot devices ('.($devRes['error_type'] ?? 'api_error').'): '.($devRes['error'] ?? 'unknown error').'. Aborting without modifying alerts.');

            return self::FAILURE;
        }
        if (! empty($devRes['truncated']) && ! $force) {
            $this->error("Safety abort: Nautobot device inventory was truncated ({$devRes['count']} total, fetched ".count($devRes['items']).'). Re-run with --force to override.');

            return self::FAILURE;
        }

        // Phase 1: Plan all changes safely before mutating any device.
        $plan = [];
        $skippedAmbiguous = 0;
        $preservedManual = 0;
        $skippedErrors = 0;

        foreach ($devRes['items'] as $nbDev) {
            $devName = trim((string) ($nbDev['name'] ?? ''));
            $status = trim((string) ($nbDev['status']['name'] ?? $nbDev['status']['label'] ?? ''));
            if ($devName === '' || $status === '') {
                continue;
            }

            $matched = self::matchSingleDevice($devName);
            if ($matched['ambiguous']) {
                $skippedAmbiguous++;
                $this->warn("Skipping ambiguous Nautobot host '{$devName}' (matched multiple LibreNMS devices).");
                continue;
            }
            $device = $matched['device'];
            if ($device === null) {
                continue;
            }

            $deviceId = (int) $device->device_id;
            $currentlyMuted = (bool) $device->disable_notify;
            $action = self::decideAlertAction($status, $currentlyMuted, $muteStatuses, $unmuteActive);

            if ($action === 'mute') {
                $plan[] = ['action' => 'mute', 'device' => $device, 'status' => $status, 'was_muted' => $currentlyMuted];
            } elseif ($action === 'unmute') {
                $eval = SuppressionStateStore::evaluateClear($deviceId, SuppressionStateStore::REASON_STATUS);
                if (! empty($eval['error'])) {
                    $this->error("Skipping {$device->hostname}: suppression store DB error ({$eval['error_message']}). Leaving disable_notify unchanged.");
                    $skippedErrors++;
                    continue;
                }
                if (! $eval['should_unmute']) {
                    $preservedManual++;
                    continue;
                }
                $plan[] = ['action' => 'unmute', 'device' => $device, 'status' => $status, 'was_muted' => $currentlyMuted];
            } elseif (in_array(strtolower($status), $muteStatuses, true) && $currentlyMuted) {
                // Already muted: record status reason (preserving manual_preexisting if not owned).
                if (! $dryRun) {
                    $rec = SuppressionStateStore::recordMute($deviceId, SuppressionStateStore::REASON_STATUS, true, ['status' => $status]);
                    if (! empty($rec['error'])) {
                        $this->error("Skipping {$device->hostname}: suppression store DB error ({$rec['error_message']}). Leaving disable_notify unchanged.");
                        $skippedErrors++;
                    }
                }
            }
        }

        if (count($plan) > $maxChanges && ! $force) {
            $this->error('Safety abort: planned '.count($plan)." alert state change(s), which exceeds --max-changes={$maxChanges}. Review with --dry-run or pass --force.");

            return self::FAILURE;
        }

        // Phase 2: Apply planned changes.
        $muted = 0;
        $unmuted = 0;
        foreach ($plan as $item) {
            $device = $item['device'];
            $status = $item['status'];
            $deviceId = (int) $device->device_id;

            if ($item['action'] === 'mute') {
                if ($dryRun) {
                    $this->line("DRY-RUN: would mute alerts on {$device->hostname} (Nautobot status: {$status})");
                    $muted++;
                } else {
                    $rec = SuppressionStateStore::recordMute($deviceId, SuppressionStateStore::REASON_STATUS, (bool) $item['was_muted'], ['status' => $status]);
                    if (! empty($rec['error'])) {
                        $this->error("Failed to record mute ownership for {$device->hostname}: {$rec['error_message']}. Leaving disable_notify unchanged.");
                        $skippedErrors++;
                        continue;
                    }
                    $device->disable_notify = 1;
                    $device->save();
                    $this->info("Muted alerts on {$device->hostname} (Nautobot status: {$status})");
                    $muted++;
                }
            } elseif ($item['action'] === 'unmute') {
                if ($dryRun) {
                    $this->line("DRY-RUN: would unmute alerts on {$device->hostname} (Nautobot status: {$status})");
                    $unmuted++;
                } else {
                    $cleared = SuppressionStateStore::clearReason($deviceId, SuppressionStateStore::REASON_STATUS);
                    if (! empty($cleared['error'])) {
                        $this->error("Failed to clear mute ownership for {$device->hostname}: {$cleared['error_message']}. Leaving disable_notify unchanged.");
                        $skippedErrors++;
                        continue;
                    }
                    if ($cleared['should_unmute']) {
                        $device->disable_notify = 0;
                        $device->save();
                        $this->info("Unmuted alerts on {$device->hostname} (Nautobot status: {$status})");
                    }
                    $unmuted++;
                }
            }
        }

        $this->info("Done. Muted: {$muted}, Unmuted: {$unmuted}, Preserved (manual/other reason): {$preservedManual}, Skipped ambiguous: {$skippedAmbiguous}, Errors: {$skippedErrors}.");

        return $skippedErrors > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Match a Nautobot device name to a single unambiguous LibreNMS Device.
     *
     * @return array{device:?Device,ambiguous:bool}
     */
    private static function matchSingleDevice(string $devName): array
    {
        $exact = Device::query()
            ->where('hostname', $devName)
            ->limit(2)
            ->get(['device_id', 'hostname', 'disable_notify']);
        if ($exact->count() === 1) {
            return ['device' => $exact->first(), 'ambiguous' => false];
        }
        if ($exact->count() > 1) {
            return ['device' => null, 'ambiguous' => true];
        }

        $broad = Device::query()
            ->where('hostname', 'LIKE', $devName.'.%')
            ->orWhere('sysName', $devName)
            ->limit(2)
            ->get(['device_id', 'hostname', 'disable_notify']);
        if ($broad->count() === 1) {
            return ['device' => $broad->first(), 'ambiguous' => false];
        }
        if ($broad->count() > 1) {
            return ['device' => null, 'ambiguous' => true];
        }

        return ['device' => null, 'ambiguous' => false];
    }

    /** @return list<string> */
    public static function parseStatusList(string $csv): array
    {
        $out = [];
        foreach (explode(',', $csv) as $item) {
            $s = strtolower(trim($item));
            if ($s !== '') {
                $out[] = $s;
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * Decide whether to mute, unmute, or leave a device's LibreNMS `disable_notify` unchanged.
     *
     * @param list<string> $muteStatusesLower
     * @return 'mute'|'unmute'|'noop'
     */
    public static function decideAlertAction(string $nbStatus, bool $currentlyMuted, array $muteStatusesLower, bool $unmuteActive): string
    {
        $st = strtolower(trim($nbStatus));
        if ($st === '') {
            return 'noop';
        }
        if (in_array($st, $muteStatusesLower, true)) {
            return $currentlyMuted ? 'noop' : 'mute';
        }
        if ($unmuteActive && $st === 'active' && $currentlyMuted) {
            return 'unmute';
        }

        return 'noop';
    }
}
