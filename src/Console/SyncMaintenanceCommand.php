<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Console;

use App\Models\AlertSchedule;
use App\Models\Device;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use LibreNMS\Plugins\Nautobot\Services\NautobotClient;

/**
 * Opt-in Artisan command that synchronizes Nautobot devices in 'Maintenance' status
 * into LibreNMS Alert Maintenance Windows (prefixed with '[Nautobot Auto]').
 */
final class SyncMaintenanceCommand extends Command
{
    protected $signature = 'nautobot:sync-maintenance
        {--hours=4 : Duration in hours for synced maintenance windows}
        {--dry-run : Preview actions without writing to the LibreNMS database}';

    protected $description = 'Sync Nautobot Maintenance-status devices into LibreNMS alert maintenance windows';

    public function handle(NautobotClient $client): int
    {
        if (! $client->isConfigured()) {
            $this->error('Nautobot is not configured (set NAUTOBOT_URL and NAUTOBOT_TOKEN in .env).');

            return self::FAILURE;
        }

        $hours = max(1, min(168, (int) $this->option('hours')));
        $dryRun = (bool) $this->option('dry-run');

        $res = $client->listAll('/api/dcim/devices/', [
            'status' => 'Maintenance',
            'limit' => 250,
        ], 50, 20000);
        if (! $res['available']) {
            $this->error('Unable to query Nautobot devices: '.($res['error'] ?? 'unknown error'));

            return self::FAILURE;
        }
        if (! empty($res['truncated'])) {
            $this->warn("Warning: Nautobot device list was truncated ({$res['count']} total, fetched ".count($res['items']).').');
        }

        $now = gmdate('Y-m-d H:i:s');
        $end = gmdate('Y-m-d H:i:s', time() + ($hours * 3600));
        $synced = 0;

        foreach ($res['items'] as $nbDev) {
            $name = trim((string) ($nbDev['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $device = Device::query()
                ->where('hostname', $name)
                ->orWhere('hostname', 'LIKE', $name.'.%')
                ->orWhere('sysName', $name)
                ->first(['device_id', 'hostname']);

            if ($device === null) {
                continue;
            }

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
            $this->info("Synced maintenance window for {$device->hostname} until {$end} UTC");
            $synced++;
        }

        $this->info("Done. {$synced} device(s) processed.");

        return self::SUCCESS;
    }
}
