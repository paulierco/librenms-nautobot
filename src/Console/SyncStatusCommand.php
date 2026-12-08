<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Console;

use App\Models\Device;
use Illuminate\Console\Command;
use LibreNMS\Plugins\Nautobot\Services\NautobotClient;

/**
 * Opt-in Artisan command that synchronizes Nautobot Device operational status
 * into LibreNMS alerting (`disable_notify`): mutes alerts for Planned / Staged /
 * Maintenance / Decommissioning / Offline devices, and optionally unmutes Active devices.
 */
final class SyncStatusCommand extends Command
{
    protected $signature = 'nautobot:sync-status
        {--mute-statuses=Planned,Staged,Maintenance,Decommissioning,Offline : Comma-separated Nautobot statuses that should mute LibreNMS alerts}
        {--unmute-active : Re-enable LibreNMS alerting (disable_notify=0) when a device status is Active in Nautobot}
        {--dry-run : Preview alerting changes without writing to the LibreNMS database}';

    protected $description = 'Sync Nautobot Device operational statuses into LibreNMS alert muting (disable_notify)';

    public function handle(NautobotClient $client): int
    {
        if (! $client->isConfigured()) {
            $this->error('Nautobot is not configured (set NAUTOBOT_URL and NAUTOBOT_TOKEN in .env or Settings UI).');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $unmuteActive = (bool) $this->option('unmute-active');
        $muteStatuses = self::parseStatusList((string) $this->option('mute-statuses'));

        $devRes = $client->listAll('/api/dcim/devices/', ['depth' => 1, 'limit' => 250], 50, 20000);
        if (! $devRes['available']) {
            $this->error('Unable to query Nautobot devices: '.($devRes['error'] ?? 'unknown error'));

            return self::FAILURE;
        }
        if (! empty($devRes['truncated'])) {
            $this->warn("Warning: Nautobot device list was truncated ({$devRes['count']} total, fetched ".count($devRes['items']).').');
        }

        $muted = 0;
        $unmuted = 0;
        foreach ($devRes['items'] as $nbDev) {
            $devName = trim((string) ($nbDev['name'] ?? ''));
            $status = trim((string) ($nbDev['status']['name'] ?? $nbDev['status']['label'] ?? ''));
            if ($devName === '' || $status === '') {
                continue;
            }

            $device = Device::query()
                ->where('hostname', $devName)
                ->orWhere('hostname', 'LIKE', $devName.'.%')
                ->orWhere('sysName', $devName)
                ->first(['device_id', 'hostname', 'disable_notify']);

            if ($device === null) {
                continue;
            }

            $action = self::decideAlertAction($status, (bool) $device->disable_notify, $muteStatuses, $unmuteActive);
            if ($action === 'noop') {
                continue;
            }

            if ($action === 'mute') {
                if ($dryRun) {
                    $this->line("DRY-RUN: would mute alerts on {$device->hostname} (Nautobot status: {$status})");
                } else {
                    $device->disable_notify = 1;
                    $device->save();
                    $this->info("Muted alerts on {$device->hostname} (Nautobot status: {$status})");
                }
                $muted++;
            } elseif ($action === 'unmute') {
                if ($dryRun) {
                    $this->line("DRY-RUN: would unmute alerts on {$device->hostname} (Nautobot status: {$status})");
                } else {
                    $device->disable_notify = 0;
                    $device->save();
                    $this->info("Unmuted alerts on {$device->hostname} (Nautobot status: {$status})");
                }
                $unmuted++;
            }
        }

        $this->info("Done. Muted: {$muted}, Unmuted: {$unmuted}.");

        return self::SUCCESS;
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
