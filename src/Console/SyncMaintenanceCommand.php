<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Console;

use App\Models\AlertSchedule;
use App\Models\Device;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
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
        if (! $client->isConfigured()) {
            $this->error('Nautobot is not configured (set NAUTOBOT_URL and NAUTOBOT_TOKEN in .env).');

            return self::FAILURE;
        }

        $lock = SuppressionStateStore::acquireLock('sync-maintenance');
        if ($lock === null) {
            $this->error('Another nautobot:sync-maintenance process is already running. Aborting.');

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
        $hours = max(1, min(168, (int) $this->option('hours')));
        $dryRun = (bool) $this->option('dry-run');
        $expireFinished = (bool) $this->option('expire-finished');
        $force = (bool) $this->option('force');
        $maxChanges = max(1, (int) $this->option('max-changes'));

        $res = $client->listAll('/api/dcim/devices/', [
            'status' => 'Maintenance',
            'limit' => 250,
        ], 50, 20000);
        if (! $res['available']) {
            $this->error('Unable to query Nautobot devices ('.($res['error_type'] ?? 'api_error').'): '.($res['error'] ?? 'unknown error').'. Aborting.');

            return self::FAILURE;
        }
        if (! empty($res['truncated']) && ! $force) {
            $this->error("Safety abort: Nautobot Maintenance device list was truncated ({$res['count']} total, fetched ".count($res['items']).'). Re-run with --force to override.');

            return self::FAILURE;
        }

        // Phase 1: Plan maintenance window updates + optional expirations.
        $planSync = [];
        $activeMaintIds = [];
        $skippedAmbiguous = 0;

        foreach ($res['items'] as $nbDev) {
            $name = trim((string) ($nbDev['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $matched = self::matchSingleDevice($name);
            if ($matched['ambiguous']) {
                $skippedAmbiguous++;
                $this->warn("Skipping ambiguous Nautobot host '{$name}' (matched multiple LibreNMS devices).");
                continue;
            }
            $device = $matched['device'];
            if ($device === null) {
                continue;
            }
            $activeMaintIds[(int) $device->device_id] = true;
            $planSync[] = $device;
        }

        $planExpire = [];
        if ($expireFinished) {
            foreach (SuppressionStateStore::deviceIdsWithReason(SuppressionStateStore::REASON_MAINTENANCE) as $trackedId) {
                if (! isset($activeMaintIds[$trackedId])) {
                    $planExpire[] = $trackedId;
                }
            }
        }

        $totalChanges = count($planSync) + count($planExpire);
        if ($totalChanges > $maxChanges && ! $force) {
            $this->error("Safety abort: planned {$totalChanges} maintenance change(s), which exceeds --max-changes={$maxChanges}. Review with --dry-run or pass --force.");

            return self::FAILURE;
        }

        // Phase 2: Apply planned changes.
        $now = gmdate('Y-m-d H:i:s');
        $end = gmdate('Y-m-d H:i:s', time() + ($hours * 3600));
        $synced = 0;
        $expired = 0;

        foreach ($planSync as $device) {
            $title = '[Nautobot Auto] '.$device->hostname;
            if ($dryRun) {
                $this->line("DRY-RUN: would schedule maintenance for {$device->hostname} (#{$device->device_id}) until {$end} UTC");
                $synced++;
                continue;
            }

            $schedule = AlertSchedule::query()->where('title', $title)->first();
            if ($schedule === null) {
                $schedule = new AlertSchedule();
                $schedule->title = $title;
                $schedule->notes = 'Automatically synced from Nautobot Maintenance status.';
                $schedule->recurring = 0;
            }
            $schedule->start = $now;
            $schedule->end = $end;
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
                ['schedule_title' => $title, 'end' => $end]
            );
            $this->info("Synced maintenance window for {$device->hostname} until {$end} UTC");
            $synced++;
        }

        foreach ($planExpire as $deviceId) {
            $device = Device::query()->find($deviceId, ['device_id', 'hostname']);
            $title = $device !== null ? '[Nautobot Auto] '.$device->hostname : '';
            if ($dryRun) {
                $this->line("DRY-RUN: would expire [Nautobot Auto] maintenance window for device #{$deviceId}");
                $expired++;
                continue;
            }
            if ($title !== '') {
                AlertSchedule::query()
                    ->where('title', $title)
                    ->where('end', '>', $now)
                    ->update(['end' => $now]);
            }
            SuppressionStateStore::clearReason($deviceId, SuppressionStateStore::REASON_MAINTENANCE);
            $this->info("Expired [Nautobot Auto] maintenance window for device #{$deviceId}");
            $expired++;
        }

        $this->info("Done. Synced: {$synced}, Expired: {$expired}, Skipped ambiguous: {$skippedAmbiguous}.");

        return self::SUCCESS;
    }

    /** @return array{device:?Device,ambiguous:bool} */
    private static function matchSingleDevice(string $name): array
    {
        $exact = Device::query()
            ->where('hostname', $name)
            ->limit(2)
            ->get(['device_id', 'hostname', 'disable_notify']);
        if ($exact->count() === 1) {
            return ['device' => $exact->first(), 'ambiguous' => false];
        }
        if ($exact->count() > 1) {
            return ['device' => null, 'ambiguous' => true];
        }

        $broad = Device::query()
            ->where('hostname', 'LIKE', $name.'.%')
            ->orWhere('sysName', $name)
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
}
