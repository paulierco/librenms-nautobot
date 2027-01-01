<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Console;

use App\Models\Device;
use Illuminate\Console\Command;
use LibreNMS\Plugins\Nautobot\NautobotServiceProvider;
use LibreNMS\Plugins\Nautobot\Services\ApiMetricsStore;
use LibreNMS\Plugins\Nautobot\Services\NautobotClient;
use LibreNMS\Plugins\Nautobot\Services\NautobotDataService;
use LibreNMS\Plugins\Nautobot\Services\SuppressionStateStore;

/**
 * Background cache pre-warmer (`php artisan nautobot:sync-cache`) for large distributed
 * LibreNMS installations. Populates the shared Laravel cache (Redis/file) with Fleet Overview
 * and per-device Nautobot snapshots so UI pages, alert enrichment, and API consumers stay fast
 * without issuing synchronous Nautobot API calls on every page load.
 */
final class SyncCacheCommand extends Command
{
    protected $signature = 'nautobot:sync-cache
        {--fleet-only : Only warm the Fleet Overview reconciliation snapshot}
        {--limit=250 : Maximum number of active LibreNMS devices to warm per run}
        {--device= : Optional single LibreNMS device_id to warm}';

    protected $description = 'Pre-warm shared Nautobot Fleet & Device caches in the background';

    public function handle(NautobotClient $client, NautobotDataService $service): int
    {
        if (! NautobotServiceProvider::isEnabledFresh()) {
            $this->error('Nautobot plugin is disabled in LibreNMS. Skipping.');

            return self::FAILURE;
        }
        $startedAt = gmdate('Y-m-d\TH:i:s\Z');
        if (! $client->isConfigured()) {
            $this->error('Nautobot is not configured.');
            ApiMetricsStore::recordTaskRun('nautobot:sync-cache', ['started_at' => $startedAt, 'ok' => false, 'error' => 'Nautobot is not configured.']);

            return self::FAILURE;
        }

        $lock = SuppressionStateStore::acquireLock('sync-cache');
        if ($lock === null) {
            if (SuppressionStateStore::lastLockErrorKind() === 'io') {
                $this->error(SuppressionStateStore::formatLockFailure('sync-cache', 0));

                return self::FAILURE;
            }
            $this->warn('Another nautobot:sync-cache process is already running. Skipping.');

            return self::SUCCESS;
        }

        try {
            $singleId = (int) ($this->option('device') ?? 0);
            if ($singleId > 0) {
                $dev = Device::query()->find($singleId);
                if ($dev === null) {
                    $this->error("LibreNMS device #{$singleId} not found.");

                    return self::FAILURE;
                }
                $ctx = $service->forDevice($dev, true);
                ApiMetricsStore::recordSync('device_cache', 1, empty($ctx['error']));
                $this->info("Warmed cache for {$dev->hostname} (#{$singleId}): ".(! empty($ctx['found']) ? 'found' : 'unmatched'));

                return self::SUCCESS;
            }

            $this->info('Warming Fleet Overview reconciliation snapshot...');
            $fleet = $service->fleetOverview(true);
            $fleetOk = empty($fleet['error']);
            if (! $fleetOk) {
                ApiMetricsStore::recordSync('fleet_cache', 0, false);
                $this->error('Fleet cache warm failed: '.($fleet['error'] ?? 'unknown error'));

                return self::FAILURE;
            }
            $this->info('Fleet snapshot cached ('.count($fleet['devices'] ?? []).' Nautobot devices).');

            if ((bool) $this->option('fleet-only')) {
                ApiMetricsStore::recordSync('fleet_cache', count($fleet['devices'] ?? []), true);

                return self::SUCCESS;
            }

            $limit = max(1, min(5000, (int) $this->option('limit')));
            $devices = Device::query()
                ->where('disabled', 0)
                ->orderBy('device_id')
                ->limit($limit)
                ->get(['device_id', 'hostname', 'sysName', 'ip', 'serial', 'hardware', 'version', 'os', 'status', 'location_id']);

            $warmed = 0;
            $errors = 0;
            foreach ($devices as $dev) {
                $ctx = $service->forDevice($dev, true);
                if (! empty($ctx['error'])) {
                    $errors++;
                } else {
                    $warmed++;
                }
            }

            ApiMetricsStore::recordSync('full_cache', $warmed, $errors === 0);
            ApiMetricsStore::recordTaskRun('nautobot:sync-cache', [
                'started_at' => $startedAt,
                'ok' => $errors === 0,
                'counts' => ['warmed' => $warmed, 'errors' => $errors],
            ]);
            $this->info("Done. Warmed {$warmed} device(s), errors: {$errors}.");

            return self::SUCCESS;
        } finally {
            SuppressionStateStore::releaseLock($lock);
        }
    }
}
