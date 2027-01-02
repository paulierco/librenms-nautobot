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
                $err = SuppressionStateStore::formatLockFailure('sync-cache', 0);
                $this->error($err);
                ApiMetricsStore::recordTaskRun('nautobot:sync-cache', ['started_at' => $startedAt, 'ok' => false, 'error' => $err]);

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
                    $err = "LibreNMS device #{$singleId} not found.";
                    $this->error($err);
                    ApiMetricsStore::recordTaskRun('nautobot:sync-cache', ['started_at' => $startedAt, 'ok' => false, 'error' => $err]);

                    return self::FAILURE;
                }
                $ctx = $service->forDevice($dev, true);
                $ok = empty($ctx['error']);
                ApiMetricsStore::recordSync('device_cache', 1, $ok);
                ApiMetricsStore::recordTaskRun('nautobot:sync-cache', [
                    'started_at' => $startedAt,
                    'ok' => $ok,
                    'counts' => ['warmed' => $ok ? 1 : 0, 'errors' => $ok ? 0 : 1],
                    'error' => $ok ? '' : (string) $ctx['error'],
                ]);
                $this->info("Warmed cache for {$dev->hostname} (#{$singleId}): ".(! empty($ctx['found']) ? 'found' : 'unmatched'));

                return $ok ? self::SUCCESS : self::FAILURE;
            }

            $this->info('Warming Fleet Overview reconciliation snapshot...');
            $fleet = $service->fleetOverview(true, false);
            $fleetCount = count($fleet['devices'] ?? []);
            $fleetErr = '';
            if (empty($fleet['connected']) || ! empty($fleet['error'])) {
                $err = 'Fleet cache warm failed: '.($fleet['error'] ?? 'unknown error');
                ApiMetricsStore::recordSync('fleet_cache', 0, false);
                ApiMetricsStore::recordTaskRun('nautobot:sync-cache', ['started_at' => $startedAt, 'ok' => false, 'error' => $err]);
                $this->error($err);

                return self::FAILURE;
            }
            if (! empty($fleet['stale'])) {
                $reason = trim((string) ($fleet['stale_reason'] ?? ''));
                $fleetErr = 'Fleet cache warm fell back to stale snapshot'.($reason !== '' ? ': '.$reason : '.');
                $this->warn($fleetErr);
            } elseif (! empty($fleet['partial'])) {
                $reasons = is_array($fleet['partialReasons'] ?? null)
                    ? array_values(array_filter(array_map('strval', $fleet['partialReasons'])))
                    : [];
                $detail = $reasons !== []
                    ? implode('; ', $reasons)
                    : (! empty($fleet['timedOut']) ? 'time limit reached' : 'one or more datasets incomplete');
                $fleetErr = 'Fleet cache warm was partial: '.$detail;
                $this->warn($fleetErr);
            }
            if ($fleetErr === '') {
                $this->info("Fleet snapshot cached ({$fleetCount} Nautobot devices).");
            }

            if ((bool) $this->option('fleet-only')) {
                $fleetOk = $fleetErr === '';
                ApiMetricsStore::recordSync('fleet_cache', $fleetCount, $fleetOk);
                ApiMetricsStore::recordTaskRun('nautobot:sync-cache', [
                    'started_at' => $startedAt,
                    'ok' => $fleetOk,
                    'counts' => ['fleet_devices' => $fleetCount],
                    'error' => $fleetErr,
                ]);

                return $fleetOk ? self::SUCCESS : self::FAILURE;
            }

            // Build shared dynamic group membership map outside the 15s per-device page budget.
            $dgRes = $service->buildDynamicGroupsCache($client->baseUrl());
            $dgOk = ! empty($dgRes['ok']) && ! empty($dgRes['complete']);
            $dgErr = '';
            if ($dgOk) {
                $this->info("Dynamic group cache refreshed ({$dgRes['groups']} group(s)).");
            } else {
                $dgDetail = trim((string) ($dgRes['error'] ?? ''));
                $dgErr = 'Dynamic group cache incomplete: '.($dgDetail !== '' ? $dgDetail : 'unknown error');
                $this->warn($dgErr);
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

            $runErrors = [];
            if ($fleetErr !== '') {
                $runErrors[] = $fleetErr;
            }
            if ($dgErr !== '') {
                $runErrors[] = $dgErr;
            }
            if ($errors > 0) {
                $runErrors[] = "{$errors} device(s) failed to warm.";
            }
            $allOk = $runErrors === [];

            ApiMetricsStore::recordSync('full_cache', $warmed, $allOk);
            ApiMetricsStore::recordTaskRun('nautobot:sync-cache', [
                'started_at' => $startedAt,
                'ok' => $allOk,
                'counts' => ['warmed' => $warmed, 'errors' => $errors],
                'error' => implode(' ', $runErrors),
            ]);
            $this->info("Done. Warmed {$warmed} device(s), errors: {$errors}.");

            return self::SUCCESS;
        } catch (\Throwable $e) {
            ApiMetricsStore::recordTaskRun('nautobot:sync-cache', ['started_at' => $startedAt, 'ok' => false, 'error' => $e->getMessage()]);
            throw $e;
        } finally {
            SuppressionStateStore::releaseLock($lock);
        }
    }
}
