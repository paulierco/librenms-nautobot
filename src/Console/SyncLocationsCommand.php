<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Console;

use App\Models\Location;
use Illuminate\Console\Command;
use LibreNMS\Plugins\Nautobot\NautobotServiceProvider;
use LibreNMS\Plugins\Nautobot\Services\ApiMetricsStore;
use LibreNMS\Plugins\Nautobot\Services\LocalDeviceResolver;
use LibreNMS\Plugins\Nautobot\Services\NautobotClient;
use LibreNMS\Plugins\Nautobot\Services\SuppressionStateStore;

/**
 * Opt-in Artisan command that synchronizes Nautobot Locations (and GPS lat/lng coordinates)
 * into LibreNMS `locations` and assigns them to matched devices via `Device::setLocation()`
 * with `override_sysLocation=1` so LibreNMS discovery does not overwrite them with SNMP values.
 *
 * Safety guards:
 * - Exclusive concurrency lock (prevents overlapping runs).
 * - Aborts on incomplete/truncated Nautobot inventory (unless --force).
 * - Plan-before-apply with --max-changes safety cap (unless --force).
 * - Reuses SyncStatusCommand::matchSingleDevice() and skips ambiguous hostnames.
 * - Skips devices where override_sysLocation=1 already points to a different location (unless --force).
 */
final class SyncLocationsCommand extends Command
{
    private const SYNCED_ATTRIB = 'nautobot_synced_location';

    protected $signature = 'nautobot:sync-locations
        {--max-changes=50 : Safety cap on maximum location changes per run (abort if exceeded unless --force)}
        {--force : Override truncation, max-changes, and conflicting override_sysLocation guards}
        {--dry-run : Preview location & GPS updates without writing to the LibreNMS database}';

    protected $description = 'Sync Nautobot Locations and GPS coordinates into LibreNMS devices';

    public function handle(NautobotClient $client): int
    {
        if (! NautobotServiceProvider::isEnabledFresh()) {
            $this->error('Nautobot plugin is disabled in LibreNMS. Skipping.');

            return self::FAILURE;
        }
        $startedAt = gmdate('Y-m-d\TH:i:s\Z');
        if (! $client->isConfigured()) {
            $this->error('Nautobot is not configured (set NAUTOBOT_URL and NAUTOBOT_TOKEN in .env or Settings UI).');
            ApiMetricsStore::recordTaskRun('nautobot:sync-locations', ['started_at' => $startedAt, 'ok' => false, 'error' => 'Nautobot is not configured.']);

            return self::FAILURE;
        }

        $lock = SuppressionStateStore::acquireLock('sync-locations');
        if ($lock === null) {
            $err = SuppressionStateStore::formatLockFailure('sync-locations', 0).' Aborting.';
            $this->error($err);
            if (! (bool) $this->option('dry-run')) {
                ApiMetricsStore::recordTaskRun('nautobot:sync-locations', ['started_at' => $startedAt, 'ok' => false, 'error' => $err]);
            }

            return self::FAILURE;
        }

        try {
            return $this->runLocked($client, $startedAt);
        } catch (\Throwable $e) {
            if (! (bool) $this->option('dry-run')) {
                ApiMetricsStore::recordTaskRun('nautobot:sync-locations', ['started_at' => $startedAt, 'ok' => false, 'error' => $e->getMessage()]);
            }
            throw $e;
        } finally {
            SuppressionStateStore::releaseLock($lock);
        }
    }

    private function runLocked(NautobotClient $client, ?string $startedAt = null): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $force = (bool) $this->option('force');
        $maxChanges = max(1, (int) $this->option('max-changes'));

        $ts = $startedAt ?? gmdate('Y-m-d\TH:i:s\Z');
        $locRes = $client->listAll('/api/dcim/locations/', ['limit' => 250], 20, 5000);
        if (! $locRes['available']) {
            $err = 'Unable to query Nautobot locations: '.($locRes['error'] ?? 'unknown error');
            $this->error($err);
            if (! $dryRun) {
                ApiMetricsStore::recordTaskRun('nautobot:sync-locations', ['started_at' => $ts, 'ok' => false, 'error' => $err]);
            }

            return self::FAILURE;
        }
        if (! empty($locRes['truncated']) && ! $force) {
            $err = "Safety abort: Nautobot location list was truncated ({$locRes['count']} total, fetched ".count($locRes['items']).'). Re-run with --force to override.';
            $this->error($err);
            if (! $dryRun) {
                ApiMetricsStore::recordTaskRun('nautobot:sync-locations', ['started_at' => $ts, 'ok' => false, 'error' => $err]);
            }

            return self::FAILURE;
        }

        $nbLocationsById = [];
        foreach ($locRes['items'] as $loc) {
            $id = (string) ($loc['id'] ?? '');
            $name = trim((string) ($loc['display'] ?? $loc['name'] ?? ''));
            if ($id === '' || $name === '') {
                continue;
            }
            $nbLocationsById[$id] = [
                'name' => $name,
                'lat' => isset($loc['latitude']) && is_numeric($loc['latitude']) ? (float) $loc['latitude'] : null,
                'lng' => isset($loc['longitude']) && is_numeric($loc['longitude']) ? (float) $loc['longitude'] : null,
            ];
        }

        $devRes = $client->listAll('/api/dcim/devices/', ['depth' => 1, 'limit' => 250], 50, 20000);
        if (! $devRes['available']) {
            $err = 'Unable to query Nautobot devices: '.($devRes['error'] ?? 'unknown error');
            $this->error($err);
            if (! $dryRun) {
                ApiMetricsStore::recordTaskRun('nautobot:sync-locations', ['started_at' => $ts, 'ok' => false, 'error' => $err]);
            }

            return self::FAILURE;
        }
        if (count($devRes['items']) === 0) {
            $err = 'Nautobot returned no devices. Check the token permissions. Nothing was changed.';
            $this->error($err);
            if (! $dryRun) {
                ApiMetricsStore::recordTaskRun('nautobot:sync-locations', ['started_at' => $ts, 'ok' => false, 'error' => $err]);
            }

            return self::FAILURE;
        }
        if (! empty($devRes['truncated']) && ! $force) {
            $err = "Safety abort: Nautobot device inventory was truncated ({$devRes['count']} total, fetched ".count($devRes['items']).'). Re-run with --force to override.';
            $this->error($err);
            if (! $dryRun) {
                ApiMetricsStore::recordTaskRun('nautobot:sync-locations', ['started_at' => $ts, 'ok' => false, 'error' => $err]);
            }

            return self::FAILURE;
        }

        // Phase 1: Resolve all Nautobot records and group by LibreNMS device_id before planning location changes.
        $plan = [];
        $adoptions = [];
        $skippedAmbiguous = 0;
        $skippedOverride = 0;

        $resolver = LocalDeviceResolver::fromSettings();
        $resolvedEntries = [];

        foreach ($devRes['items'] as $nbDev) {
            $devName = trim((string) ($nbDev['name'] ?? ''));
            $nbUuid = trim((string) ($nbDev['id'] ?? ''));
            if ($devName === '' && $nbUuid === '') {
                continue;
            }

            $matched = $resolver->resolve($devName, $nbUuid !== '' ? $nbUuid : null, ['device_id', 'hostname', 'location_id', 'override_sysLocation']);
            if ($matched['ambiguous']) {
                $skippedAmbiguous++;
                $this->warn("Skipping ambiguous Nautobot host '{$devName}' (matched multiple LibreNMS devices).");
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
            $dev = $amb['device'];
            $summary = LocalDeviceResolver::formatDuplicateRecordsSummary($amb['records']);
            $this->warn("Skipping ambiguous device {$dev->hostname} (#{$deviceId}): matched ".count($amb['records'])." Nautobot records ({$summary}). Pin the intended Nautobot UUID to disambiguate.");
        }

        foreach ($grouped['unique'] as $entry) {
            $nbDev = $entry['nb'];
            $device = $entry['device'];
            $locId = (string) ($nbDev['location']['id'] ?? '');
            if ($locId === '' || ! isset($nbLocationsById[$locId])) {
                continue;
            }

            $locMeta = $nbLocationsById[$locId];
            $currentLoc = $device->location;
            $currentLocName = trim((string) ($currentLoc->location ?? ''));
            $hasOverride = ! empty($device->override_sysLocation);
            $storedLoc = trim((string) ($device->getAttrib(self::SYNCED_ATTRIB) ?? ''));

            if ($hasOverride) {
                if ($storedLoc === '') {
                    if ($currentLocName === $locMeta['name']) {
                        // Adopt 1.27.3 plugin-synced devices that have not moved since without counting as a change.
                        $adoptions[] = ['device' => $device, 'loc_name' => $locMeta['name']];
                    } elseif (! $force) {
                        $skippedOverride++;
                        $this->warn("Skipping {$device->hostname}: override_sysLocation is already set to '{$currentLocName}' (Nautobot has '{$locMeta['name']}'). Re-run with --force to replace.");
                        continue;
                    }
                } elseif ($currentLocName !== $storedLoc && ! $force) {
                    $skippedOverride++;
                    $this->warn("Skipping {$device->hostname}: override_sysLocation points to '{$currentLocName}' (plugin last synced '{$storedLoc}', Nautobot has '{$locMeta['name']}'). Re-run with --force to replace.");
                    continue;
                }
            } elseif ($storedLoc !== '' && ! $force) {
                // Engineer turned override_sysLocation back off after plugin set it: do not fight them.
                $skippedOverride++;
                $this->warn("Skipping {$device->hostname}: override_sysLocation was turned off after plugin synced '{$storedLoc}'. Re-run with --force to re-enable.");
                continue;
            }

            $existingLoc = Location::query()->where('location', $locMeta['name'])->first();
            $hasCoords = $locMeta['lat'] !== null && $locMeta['lng'] !== null;
            $coordsDiffer = $hasCoords && (
                $existingLoc === null
                || $existingLoc->lat === null
                || $existingLoc->lng === null
                || (float) $existingLoc->lat !== $locMeta['lat']
                || (float) $existingLoc->lng !== $locMeta['lng']
                || empty($existingLoc->fixed_coordinates)
            );
            $deviceNeedsChange = ($currentLocName !== $locMeta['name']) || ! $hasOverride;

            if (! $deviceNeedsChange && ! $coordsDiffer) {
                continue;
            }

            $plan[] = ['device' => $device, 'loc' => $locMeta];
        }

        if (count($plan) > $maxChanges && ! $force) {
            $err = 'Safety abort: planned '.count($plan)." location change(s), which exceeds --max-changes={$maxChanges}. Review with --dry-run or pass --force.";
            $this->error($err);
            if (! $dryRun) {
                ApiMetricsStore::recordTaskRun('nautobot:sync-locations', ['started_at' => $ts, 'ok' => false, 'error' => $err]);
            }

            return self::FAILURE;
        }

        // Phase 2: Adopt matching 1.27.3 overrides (not counted as changes) and apply planned updates.
        if (! $dryRun) {
            foreach ($adoptions as $adopt) {
                $adopt['device']->setAttrib(self::SYNCED_ATTRIB, $adopt['loc_name']);
            }
        }

        $changed = 0;
        foreach ($plan as $item) {
            $device = $item['device'];
            $locMeta = $item['loc'];
            $hasCoords = $locMeta['lat'] !== null && $locMeta['lng'] !== null;
            $coordStr = $hasCoords ? " ({$locMeta['lat']}, {$locMeta['lng']})" : '';

            if ($dryRun) {
                $this->line("DRY-RUN: would assign {$device->hostname} -> {$locMeta['name']}{$coordStr} (override_sysLocation=1)");
                $changed++;
                continue;
            }

            $lnmsLoc = Location::query()->firstOrNew(['location' => $locMeta['name']]);
            if ($hasCoords) {
                $lnmsLoc->lat = $locMeta['lat'];
                $lnmsLoc->lng = $locMeta['lng'];
                $lnmsLoc->fixed_coordinates = 1;
            }
            $lnmsLoc->save();

            $device->setLocation($lnmsLoc, false, true);
            $device->override_sysLocation = 1;
            $device->save();
            $device->setAttrib(self::SYNCED_ATTRIB, $locMeta['name']);

            $this->info("Synced {$device->hostname} -> {$locMeta['name']}{$coordStr} (override_sysLocation=1)");
            $changed++;
        }

        if (! $dryRun) {
            ApiMetricsStore::recordTaskRun('nautobot:sync-locations', [
                'started_at' => $startedAt ?? gmdate('Y-m-d\TH:i:s\Z'),
                'ok' => true,
                'counts' => [
                    'changed' => $changed,
                    'skipped_override' => $skippedOverride,
                    'skipped_ambiguous' => $skippedAmbiguous,
                ],
            ]);
        }

        $this->info("Done. Changed: {$changed}, Skipped override: {$skippedOverride}, Skipped ambiguous: {$skippedAmbiguous}.");

        return self::SUCCESS;
    }
}
