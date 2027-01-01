<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Console;

use App\Models\AlertSchedule;
use App\Models\Device;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use LibreNMS\Plugins\Nautobot\NautobotServiceProvider;
use LibreNMS\Plugins\Nautobot\Services\ApiMetricsStore;
use LibreNMS\Plugins\Nautobot\Services\LocalDeviceResolver;
use LibreNMS\Plugins\Nautobot\Services\NautobotClient;
use LibreNMS\Plugins\Nautobot\Services\SuppressionStateStore;

/**
 * Opt-in Artisan command that synchronizes Nautobot devices in 'Maintenance' status
 * into LibreNMS Alert Maintenance Windows (prefixed with '[Nautobot Auto]').
 *
 * Safety guards:
 * - Exclusive concurrency lock (prevents overlapping runs).
 * - Aborts on incomplete/truncated Nautobot inventory (unless --force).
 * - Plan-before-apply with --max-changes safety cap (unless --force).
 * - Skips ambiguous hostname matches (>1 LibreNMS device).
 * - Tracks `nautobot_maintenance` ownership in SuppressionStateStore so expiring a window
 *   never interferes with manual mutes or lifecycle-status suppression.
 */
final class SyncMaintenanceCommand extends Command
{
    protected $signature = 'nautobot:sync-maintenance
        {--hours=4 : Duration in hours for synced maintenance windows}
        {--expire-finished : Expire [Nautobot Auto] maintenance windows for devices no longer in Maintenance status}
        {--max-changes=50 : Safety cap on maximum maintenance window changes per run (abort if exceeded unless --force)}
        {--force : Override truncation and max-changes safety aborts}
        {--dry-run : Preview actions without writing to the LibreNMS database}';

    protected $description = 'Sync Nautobot Maintenance-status devices into LibreNMS alert maintenance windows';

    public function handle(NautobotClient $client): int
    {
        if (! NautobotServiceProvider::isEnabledFresh()) {
            $this->error('Nautobot plugin is disabled in LibreNMS. Skipping.');

            return self::FAILURE;
        }
        $startedAt = gmdate('Y-m-d\TH:i:s\Z');
        if (! $client->isConfigured()) {
            $this->error('Nautobot is not configured (set NAUTOBOT_URL and NAUTOBOT_TOKEN in .env).');
            ApiMetricsStore::recordTaskRun('nautobot:sync-maintenance', ['started_at' => $startedAt, 'ok' => false, 'error' => 'Nautobot is not configured.']);

            return self::FAILURE;
        }

        $wait = SuppressionStateStore::$sharedLockWaitSeconds;
        $lock = SuppressionStateStore::acquireLock(SuppressionStateStore::SHARED_ALERT_LOCK, null, $wait);
        if ($lock === null) {
            $err = SuppressionStateStore::formatLockFailure(SuppressionStateStore::SHARED_ALERT_LOCK, $wait).' Aborting.';
            $this->error($err);
            if (! (bool) $this->option('dry-run')) {
                ApiMetricsStore::recordTaskRun('nautobot:sync-maintenance', ['started_at' => $startedAt, 'ok' => false, 'error' => $err]);
            }

            return self::FAILURE;
        }

        SuppressionStateStore::setSharedAlertLockHeld(true);
        try {
            return $this->runLocked($client, $startedAt);
        } catch (\Throwable $e) {
            if (! (bool) $this->option('dry-run')) {
                ApiMetricsStore::recordTaskRun('nautobot:sync-maintenance', ['started_at' => $startedAt, 'ok' => false, 'error' => $e->getMessage()]);
            }
            throw $e;
        } finally {
            SuppressionStateStore::setSharedAlertLockHeld(false);
            SuppressionStateStore::releaseLock($lock);
        }
    }

    private function runLocked(NautobotClient $client, ?string $startedAt = null): int
    {
        $hours = max(1, min(168, (int) $this->option('hours')));
        $dryRun = (bool) $this->option('dry-run');
        $expireFinished = (bool) $this->option('expire-finished');
        $force = (bool) $this->option('force');
        $maxChanges = max(1, (int) $this->option('max-changes'));

        $ts = $startedAt ?? gmdate('Y-m-d\TH:i:s\Z');
        // Fetch all devices (depth=1) so duplicate Nautobot names (e.g. one Maintenance + one Active)
        // are detected as ambiguous rather than silently acting on a single record, and locations are available for logs.
        $res = $client->listAll('/api/dcim/devices/', [
            'depth' => 1,
            'limit' => 250,
        ], 50, 20000);
        if (! $res['available']) {
            $err = 'Unable to query Nautobot devices ('.($res['error_type'] ?? 'api_error').'): '.($res['error'] ?? 'unknown error').'. Aborting.';
            $this->error($err);
            if (! $dryRun) {
                ApiMetricsStore::recordTaskRun('nautobot:sync-maintenance', ['started_at' => $ts, 'ok' => false, 'error' => $err]);
            }

            return self::FAILURE;
        }
        if (count($res['items']) === 0) {
            $err = 'Nautobot returned no devices. Check the token permissions. Nothing was changed.';
            $this->error($err);
            if (! $dryRun) {
                ApiMetricsStore::recordTaskRun('nautobot:sync-maintenance', ['started_at' => $ts, 'ok' => false, 'error' => $err]);
            }

            return self::FAILURE;
        }
        if (! empty($res['truncated']) && ! $force) {
            $err = "Safety abort: Nautobot device list was truncated ({$res['count']} total, fetched ".count($res['items']).'). Re-run with --force to override.';
            $this->error($err);
            if (! $dryRun) {
                ApiMetricsStore::recordTaskRun('nautobot:sync-maintenance', ['started_at' => $ts, 'ok' => false, 'error' => $err]);
            }

            return self::FAILURE;
        }

        // AlertSchedule::setStartAttribute()/setEndAttribute() parse naive strings in config('app.timezone')
        // before converting to UTC, so always pass explicit UTC ISO-8601 ('Z') strings to the model setters,
        // and keep raw UTC 'Y-m-d H:i:s' for query-builder checks/updates that bypass mutators.
        $window = self::buildUtcWindow(time(), $hours);
        $nowSql = $window['now_sql'];
        $startIso = $window['start_iso'];
        $endIso = $window['end_iso'];
        $endLabel = $window['end_label'];

        // Phase 1: Resolve all Nautobot records and group by LibreNMS device_id.
        $planNew = [];
        $planRenew = [];
        $activeMaintIds = [];
        $ambiguousDeviceIds = [];
        $skippedAmbiguous = 0;

        if (! $dryRun) {
            SuppressionStateStore::pruneExpiredMaintenance();
        }

        $trackedMaintIds = array_fill_keys(
            SuppressionStateStore::deviceIdsWithReason(SuppressionStateStore::REASON_MAINTENANCE),
            true
        );

        $resolver = LocalDeviceResolver::fromSettings();
        $resolvedEntries = [];

        foreach ($res['items'] as $nbDev) {
            $name = trim((string) ($nbDev['name'] ?? ''));
            $nbUuid = trim((string) ($nbDev['id'] ?? ''));
            if ($name === '' && $nbUuid === '') {
                continue;
            }
            $matched = $resolver->resolve($name, $nbUuid !== '' ? $nbUuid : null, ['device_id', 'hostname', 'disable_notify']);
            if ($matched['ambiguous']) {
                $skippedAmbiguous++;
                foreach ($matched['candidate_ids'] as $candId) {
                    $ambiguousDeviceIds[$candId] = true;
                }
                $this->warn("Skipping ambiguous Nautobot host '{$name}' (matched multiple LibreNMS devices).");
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
            $ambiguousDeviceIds[$deviceId] = true;
            $dev = $amb['device'];
            $summary = LocalDeviceResolver::formatDuplicateRecordsSummary($amb['records']);
            $this->warn("Skipping ambiguous device {$dev->hostname} (#{$deviceId}): matched ".count($amb['records'])." Nautobot records ({$summary}). Leaving maintenance window unchanged.");
        }

        foreach ($grouped['unique'] as $deviceId => $entry) {
            $nbDev = $entry['nb'];
            $status = strtolower(trim((string) ($nbDev['status']['name'] ?? $nbDev['status']['label'] ?? '')));
            if ($status !== 'maintenance') {
                continue;
            }
            /** @var Device $device */
            $device = $entry['device'];
            $activeMaintIds[$deviceId] = true;
            $title = '[Nautobot Auto] '.$device->hostname;
            $isActiveRenewal = isset($trackedMaintIds[$deviceId])
                && AlertSchedule::query()->where('title', $title)->where('end', '>', $nowSql)->exists();
            if ($isActiveRenewal) {
                $planRenew[] = $device;
            } else {
                $planNew[] = $device;
            }
        }

        $planExpire = [];
        if ($expireFinished) {
            foreach (array_keys($trackedMaintIds) as $trackedId) {
                if (isset($activeMaintIds[$trackedId]) || isset($ambiguousDeviceIds[$trackedId])) {
                    continue;
                }
                $planExpire[] = (int) $trackedId;
            }
        }

        // Only new windows and ended windows count against --max-changes; renewals of plugin-owned active windows are always allowed.
        $totalChanges = count($planNew) + count($planExpire);
        if ($totalChanges > $maxChanges && ! $force) {
            $err = "Safety abort: planned {$totalChanges} maintenance change(s) (".count($planNew).' new, '.count($planExpire).' ended; '.count($planRenew)." renewal(s) excluded), which exceeds --max-changes={$maxChanges}. Review with --dry-run or pass --force.";
            $this->error($err);
            if (! $dryRun) {
                ApiMetricsStore::recordTaskRun('nautobot:sync-maintenance', ['started_at' => $ts, 'ok' => false, 'error' => $err]);
            }

            return self::FAILURE;
        }

        // Phase 2: Apply planned changes.
        $created = 0;
        $renewed = 0;
        $expired = 0;

        $applySchedule = function (Device $device, bool $isRenewal) use ($dryRun, $startIso, $endIso, $endLabel): void {
            $title = '[Nautobot Auto] '.$device->hostname;
            if ($dryRun) {
                $verb = $isRenewal ? 'renew' : 'create';
                $this->line("DRY-RUN: would {$verb} maintenance for {$device->hostname} (#{$device->device_id}) until {$endLabel} UTC");

                return;
            }

            $schedule = AlertSchedule::query()->where('title', $title)->first();
            if ($schedule === null) {
                $schedule = new AlertSchedule();
                $schedule->title = $title;
                $schedule->notes = 'Automatically synced from Nautobot Maintenance status.';
                $schedule->recurring = 0;
            }
            $schedule->start = $startIso;
            $schedule->end = $endIso;
            $schedule->save();

            DB::table('alert_schedulables')->updateOrInsert([
                'schedule_id' => $schedule->schedule_id,
                'alert_schedulable_id' => $device->device_id,
                'alert_schedulable_type' => 'device',
            ]);
            SuppressionStateStore::recordMute(
                (int) $device->device_id,
                SuppressionStateStore::REASON_MAINTENANCE,
                (bool) ($device->disable_notify ?? false),
                ['schedule_title' => $title, 'end' => $endIso]
            );
            $verb = $isRenewal ? 'Renewed' : 'Created';
            $this->info("{$verb} maintenance window for {$device->hostname} until {$endLabel} UTC");
        };

        foreach ($planNew as $device) {
            $applySchedule($device, false);
            $created++;
        }
        foreach ($planRenew as $device) {
            $applySchedule($device, true);
            $renewed++;
        }

        foreach ($planExpire as $deviceId) {
            $device = Device::query()->find($deviceId, ['device_id', 'hostname']);
            $title = $device !== null ? '[Nautobot Auto] '.$device->hostname : '';
            if ($dryRun) {
                $this->line("DRY-RUN: would end [Nautobot Auto] maintenance window for device #{$deviceId}");
                $expired++;
                continue;
            }
            if ($title !== '') {
                AlertSchedule::query()
                    ->where('title', $title)
                    ->where('end', '>', $nowSql)
                    ->update(['end' => $nowSql]);
            }
            SuppressionStateStore::clearReason($deviceId, SuppressionStateStore::REASON_MAINTENANCE);
            $this->info("Ended [Nautobot Auto] maintenance window for device #{$deviceId}");
            $expired++;
        }

        if (! $dryRun) {
            ApiMetricsStore::recordTaskRun('nautobot:sync-maintenance', [
                'started_at' => $startedAt ?? gmdate('Y-m-d\TH:i:s\Z'),
                'ok' => true,
                'counts' => [
                    'created' => $created,
                    'renewed' => $renewed,
                    'ended' => $expired,
                    'skipped_ambiguous' => $skippedAmbiguous,
                ],
            ]);
        }

        $this->info("Done. New: {$created}, Renewed: {$renewed}, Ended: {$expired}, Skipped ambiguous: {$skippedAmbiguous}.");

        return self::SUCCESS;
    }

    /**
     * Build timezone-safe UTC window timestamps for LibreNMS AlertSchedule.
     *
     * @return array{start_iso:string,end_iso:string,now_sql:string,end_label:string}
     */
    public static function buildUtcWindow(int $nowTs, int $hours): array
    {
        $endTs = $nowTs + (max(1, $hours) * 3600);

        return [
            'start_iso' => gmdate('Y-m-d\TH:i:s\Z', $nowTs),
            'end_iso' => gmdate('Y-m-d\TH:i:s\Z', $endTs),
            'now_sql' => gmdate('Y-m-d H:i:s', $nowTs),
            'end_label' => gmdate('Y-m-d H:i:s', $endTs),
        ];
    }
}
