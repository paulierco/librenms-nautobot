<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Console;

use App\Models\Device;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use LibreNMS\Plugins\Nautobot\NautobotServiceProvider;
use LibreNMS\Plugins\Nautobot\Services\ApiMetricsStore;
use LibreNMS\Plugins\Nautobot\Services\LocalDeviceResolver;
use LibreNMS\Plugins\Nautobot\Services\NautobotClient;
use LibreNMS\Plugins\Nautobot\Services\SuppressionStateStore;
use RuntimeException;
use Throwable;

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
        if (! NautobotServiceProvider::isEnabledFresh()) {
            $this->error('Nautobot plugin is disabled in LibreNMS. Skipping.');

            return self::FAILURE;
        }
        $startedAt = gmdate('Y-m-d\TH:i:s\Z');
        if (! $client->isConfigured()) {
            $this->error('Nautobot is not configured (set NAUTOBOT_URL and NAUTOBOT_TOKEN in .env or Settings UI).');
            ApiMetricsStore::recordTaskRun('nautobot:sync-status', ['started_at' => $startedAt, 'ok' => false, 'error' => 'Nautobot is not configured.']);

            return self::FAILURE;
        }

        $wait = SuppressionStateStore::$sharedLockWaitSeconds;
        $lock = SuppressionStateStore::acquireLock(SuppressionStateStore::SHARED_ALERT_LOCK, null, $wait);
        if ($lock === null) {
            $err = SuppressionStateStore::formatLockFailure(SuppressionStateStore::SHARED_ALERT_LOCK, $wait).' Aborting to prevent concurrent mutations.';
            $this->error($err);
            if (! (bool) $this->option('dry-run')) {
                ApiMetricsStore::recordTaskRun('nautobot:sync-status', ['started_at' => $startedAt, 'ok' => false, 'error' => $err]);
            }

            return self::FAILURE;
        }

        SuppressionStateStore::setSharedAlertLockHeld(true);
        try {
            return $this->runLocked($client, $startedAt);
        } catch (Throwable $e) {
            if (! (bool) $this->option('dry-run')) {
                ApiMetricsStore::recordTaskRun('nautobot:sync-status', ['started_at' => $startedAt, 'ok' => false, 'error' => $e->getMessage()]);
            }
            throw $e;
        } finally {
            SuppressionStateStore::setSharedAlertLockHeld(false);
            SuppressionStateStore::releaseLock($lock);
        }
    }

    private function runLocked(NautobotClient $client, ?string $startedAt = null): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $unmuteActive = (bool) $this->option('unmute-active');
        $force = (bool) $this->option('force');
        $maxChanges = max(1, (int) $this->option('max-changes'));
        $muteStatuses = self::parseStatusList((string) $this->option('mute-statuses'));

        $ts = $startedAt ?? gmdate('Y-m-d\TH:i:s\Z');
        $devRes = $client->listAll('/api/dcim/devices/', ['depth' => 1, 'limit' => 250], 50, 20000);
        if (! $devRes['available']) {
            $err = 'Unable to query Nautobot devices ('.($devRes['error_type'] ?? 'api_error').'): '.($devRes['error'] ?? 'unknown error').'. Aborting without modifying alerts.';
            $this->error($err);
            if (! $dryRun) {
                ApiMetricsStore::recordTaskRun('nautobot:sync-status', ['started_at' => $ts, 'ok' => false, 'error' => $err]);
            }

            return self::FAILURE;
        }
        if (count($devRes['items']) === 0) {
            $err = 'Nautobot returned no devices. Check the token permissions. Nothing was changed.';
            $this->error($err);
            if (! $dryRun) {
                ApiMetricsStore::recordTaskRun('nautobot:sync-status', ['started_at' => $ts, 'ok' => false, 'error' => $err]);
            }

            return self::FAILURE;
        }
        if (! empty($devRes['truncated']) && ! $force) {
            $err = "Safety abort: Nautobot device inventory was truncated ({$devRes['count']} total, fetched ".count($devRes['items']).'). Re-run with --force to override.';
            $this->error($err);
            if (! $dryRun) {
                ApiMetricsStore::recordTaskRun('nautobot:sync-status', ['started_at' => $ts, 'ok' => false, 'error' => $err]);
            }

            return self::FAILURE;
        }

        // Phase 1: Plan all changes safely before mutating any device.
        $plan = [];
        $matchedDeviceIds = [];
        $skippedAmbiguous = 0;
        $preservedManual = 0;
        $missingCount = 0;
        $otherStatusCount = 0;
        $skippedErrors = 0;

        if (! $dryRun) {
            // Remove orphaned suppression rows whose LibreNMS device no longer exists.
            foreach (SuppressionStateStore::allDeviceIds() as $trackedId) {
                if (Device::query()->find($trackedId, ['device_id']) === null) {
                    SuppressionStateStore::deleteDeviceRow($trackedId);
                }
            }
            SuppressionStateStore::pruneExpiredMaintenance();
            // Drop nautobot_status for any tracked device whose disable_notify is already 0
            // (covers devices unmuted by engineers regardless of current Nautobot status).
            foreach (SuppressionStateStore::deviceIdsWithReason(SuppressionStateStore::REASON_STATUS) as $trackedId) {
                $trackedDev = Device::query()->find($trackedId, ['device_id', 'disable_notify']);
                if ($trackedDev !== null && ! (bool) $trackedDev->disable_notify) {
                    SuppressionStateStore::clearReason($trackedId, SuppressionStateStore::REASON_STATUS);
                }
            }
        }

        // Phase 1a: Resolve all Nautobot records using the shared resolver (bindings loaded once per run),
        // then group by LibreNMS device_id so duplicate Nautobot records pointing to the same device are detected.
        $resolver = LocalDeviceResolver::fromSettings();
        $resolvedEntries = [];

        foreach ($devRes['items'] as $nbDev) {
            $devName = trim((string) ($nbDev['name'] ?? ''));
            $nbUuid = trim((string) ($nbDev['id'] ?? ''));
            if ($devName === '' && $nbUuid === '') {
                continue;
            }

            $matched = $resolver->resolve($devName, $nbUuid !== '' ? $nbUuid : null, ['device_id', 'hostname', 'disable_notify']);
            if ($matched['ambiguous']) {
                $skippedAmbiguous++;
                $mutedCandidates = [];
                foreach ($matched['candidate_ids'] as $candId) {
                    $matchedDeviceIds[$candId] = true;
                    if (in_array(SuppressionStateStore::REASON_STATUS, SuppressionStateStore::reasonsFor($candId), true)) {
                        $candDev = Device::query()->find($candId, ['device_id', 'hostname']);
                        $mutedCandidates[] = $candDev !== null ? "{$candDev->hostname} (#{$candId})" : "#{$candId}";
                    }
                }
                if ($mutedCandidates !== []) {
                    $this->warn("Skipping ambiguous Nautobot host '{$devName}' (matched multiple LibreNMS devices; plugin-muted candidate(s): ".implode(', ', $mutedCandidates).'; leaving disable_notify unchanged).');
                } else {
                    $this->warn("Skipping ambiguous Nautobot host '{$devName}' (matched multiple LibreNMS devices).");
                }
                continue;
            }
            $device = $matched['device'];
            if ($device === null) {
                continue;
            }

            $resolvedEntries[] = [
                'nb' => $nbDev,
                'device' => $device,
                'device_id' => (int) $device->device_id,
                'matched_by' => $matched['matched_by'],
            ];
        }

        $grouped = LocalDeviceResolver::groupByDeviceId($resolvedEntries, $resolver->pinnedUuidMap());

        foreach ($grouped['ambiguous'] as $deviceId => $amb) {
            $skippedAmbiguous++;
            $matchedDeviceIds[$deviceId] = true;
            $dev = $amb['device'];
            $summary = LocalDeviceResolver::formatDuplicateRecordsSummary($amb['records']);
            $hasStatusMute = in_array(SuppressionStateStore::REASON_STATUS, SuppressionStateStore::reasonsFor($deviceId), true);
            $suffix = $hasStatusMute
                ? ' Leaving plugin-muted disable_notify unchanged.'
                : ' Leaving disable_notify unchanged.';
            $this->warn("Skipping ambiguous device {$dev->hostname} (#{$deviceId}): matched ".count($amb['records'])." Nautobot records ({$summary}). Pin the intended Nautobot UUID to disambiguate.{$suffix}");
        }

        foreach ($grouped['unique'] as $deviceId => $entry) {
            $nbDev = $entry['nb'];
            /** @var Device $device */
            $device = $entry['device'];
            $status = trim((string) ($nbDev['status']['name'] ?? $nbDev['status']['label'] ?? ''));
            $matchedDeviceIds[$deviceId] = true;
            $currentlyMuted = (bool) $device->disable_notify;

            // Drop nautobot_status before deciding whenever disable_notify is already 0.
            $trackedReasons = SuppressionStateStore::reasonsFor($deviceId);
            $hasStatusReason = in_array(SuppressionStateStore::REASON_STATUS, $trackedReasons, true);
            if (! $currentlyMuted && ! $dryRun && $hasStatusReason) {
                $dropped = SuppressionStateStore::clearReason($deviceId, SuppressionStateStore::REASON_STATUS);
                if (! empty($dropped['error'])) {
                    $this->error("Skipping {$device->hostname}: suppression store DB error ({$dropped['error_message']}). Leaving disable_notify unchanged.");
                    $skippedErrors++;
                    continue;
                }
                $hasStatusReason = false;
            }

            $statusLower = strtolower($status);
            $isActive = $statusLower === 'active';
            $isMuteStatus = in_array($statusLower, $muteStatuses, true);

            if ($status === '' || (! $isActive && ! $isMuteStatus)) {
                if ($hasStatusReason && $currentlyMuted) {
                    $label = $status !== '' ? $status : '(empty)';
                    $this->warn("Warning: {$device->hostname} (#{$deviceId}) has nautobot_status mute but Nautobot status is '{$label}' (neither Active nor in mute list). Leaving disable_notify unchanged.");
                    $otherStatusCount++;
                }
                continue;
            }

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
                if (! empty($eval['ambiguous_legacy'])) {
                    $this->warn("Preserving mute on {$device->hostname} (#{$deviceId}): legacy row has ambiguous ownership (manual review required).");
                    $preservedManual++;
                    continue;
                }
                if (! $eval['should_unmute']) {
                    $preservedManual++;
                    continue;
                }
                $plan[] = ['action' => 'unmute', 'device' => $device, 'status' => $status, 'was_muted' => $currentlyMuted];
            } elseif ($isMuteStatus && $currentlyMuted) {
                // Already muted: record status reason if not present yet (manual_preexisting=true).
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
            $err = 'Safety abort: planned '.count($plan)." alert state change(s), which exceeds --max-changes={$maxChanges}. Review with --dry-run or pass --force.";
            $this->error($err);
            if (! $dryRun) {
                ApiMetricsStore::recordTaskRun('nautobot:sync-status', ['started_at' => $ts, 'ok' => false, 'error' => $err]);
            }

            return self::FAILURE;
        }

        // Phase 2: Apply planned changes atomically (ownership row + disable_notify in the same transaction).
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
                    try {
                        DB::transaction(function () use ($deviceId, $device, $status, $item): void {
                            $rec = SuppressionStateStore::recordMute($deviceId, SuppressionStateStore::REASON_STATUS, (bool) $item['was_muted'], ['status' => $status]);
                            if (! empty($rec['error'])) {
                                throw new RuntimeException((string) ($rec['error_message'] ?? 'suppression store DB error'));
                            }
                            $device->disable_notify = 1;
                            $device->save();
                        });
                        $this->info("Muted alerts on {$device->hostname} (Nautobot status: {$status})");
                        $muted++;
                    } catch (Throwable $e) {
                        $this->error("Failed to mute {$device->hostname}: {$e->getMessage()}. Leaving disable_notify unchanged.");
                        $skippedErrors++;
                    }
                }
            } elseif ($item['action'] === 'unmute') {
                if ($dryRun) {
                    $this->line("DRY-RUN: would unmute alerts on {$device->hostname} (Nautobot status: {$status})");
                    $unmuted++;
                } else {
                    try {
                        $didUnmute = false;
                        DB::transaction(function () use ($deviceId, $device, &$didUnmute): void {
                            $cleared = SuppressionStateStore::clearReason($deviceId, SuppressionStateStore::REASON_STATUS);
                            if (! empty($cleared['error'])) {
                                throw new RuntimeException((string) ($cleared['error_message'] ?? 'suppression store DB error'));
                            }
                            if ($cleared['should_unmute']) {
                                $device->disable_notify = 0;
                                $device->save();
                                $didUnmute = true;
                            }
                        });
                        if ($didUnmute) {
                            $this->info("Unmuted alerts on {$device->hostname} (Nautobot status: {$status})");
                        }
                        $unmuted++;
                    } catch (Throwable $e) {
                        $this->error("Failed to unmute {$device->hostname}: {$e->getMessage()}. Leaving disable_notify unchanged.");
                        $skippedErrors++;
                    }
                }
            }
        }

        // Only report missing devices after a COMPLETE inventory (never truncated, even with --force).
        if (empty($devRes['truncated'])) {
            foreach (SuppressionStateStore::deviceIdsWithReason(SuppressionStateStore::REASON_STATUS) as $trackedId) {
                if (isset($matchedDeviceIds[$trackedId])) {
                    continue;
                }
                $trackedDev = Device::query()->find($trackedId, ['device_id', 'hostname', 'disable_notify']);
                if ($trackedDev === null) {
                    continue;
                }
                $this->warn("Warning: {$trackedDev->hostname} (#{$trackedId}) has nautobot_status mute but was not matched in Nautobot inventory (deleted or renamed?). Leaving disable_notify unchanged.");
                $missingCount++;
            }
        }

        if (! $dryRun) {
            ApiMetricsStore::recordTaskRun('nautobot:sync-status', [
                'started_at' => $ts,
                'ok' => $skippedErrors === 0,
                'counts' => [
                    'muted' => $muted,
                    'unmuted' => $unmuted,
                    'preserved' => $preservedManual,
                    'errors' => $skippedErrors,
                ],
                'error' => $skippedErrors > 0 ? "{$skippedErrors} device error(s) skipped during sync." : '',
            ]);
        }

        $this->info("Done. Muted: {$muted}, Unmuted: {$unmuted}, Preserved (manual/other reason): {$preservedManual}, Missing from Nautobot: {$missingCount}, Other status: {$otherStatusCount}, Skipped ambiguous: {$skippedAmbiguous}, Errors: {$skippedErrors}.");

        return $skippedErrors > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Match a Nautobot device name to a single unambiguous LibreNMS Device.
     * Shared across sync commands (`sync-status`, `sync-maintenance`, `sync-locations`).
     *
     * @param list<string> $columns
     * @return array{device:?Device,ambiguous:bool,candidate_ids:list<int>}
     */
    public static function matchSingleDevice(string $devName, array $columns = ['device_id', 'hostname', 'disable_notify']): array
    {
        $res = (new LocalDeviceResolver())->resolveByNameOnly($devName, $columns);

        return [
            'device' => $res['device'],
            'ambiguous' => $res['ambiguous'],
            'candidate_ids' => $res['candidate_ids'],
        ];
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
