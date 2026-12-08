<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Console;

use App\Models\Device;
use App\Models\Location;
use Illuminate\Console\Command;
use LibreNMS\Plugins\Nautobot\Services\NautobotClient;

/**
 * Opt-in Artisan command that synchronizes Nautobot Locations (and GPS lat/lng coordinates)
 * into LibreNMS `locations` and updates matched LibreNMS devices' `location_id`.
 */
final class SyncLocationsCommand extends Command
{
    protected $signature = 'nautobot:sync-locations
        {--dry-run : Preview location & GPS updates without writing to the LibreNMS database}';

    protected $description = 'Sync Nautobot Locations and GPS coordinates into LibreNMS devices';

    public function handle(NautobotClient $client): int
    {
        if (! $client->isConfigured()) {
            $this->error('Nautobot is not configured (set NAUTOBOT_URL and NAUTOBOT_TOKEN in .env or Settings UI).');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $locRes = $client->listAll('/api/dcim/locations/', ['limit' => 250], 20, 5000);
        if (! $locRes['available']) {
            $this->error('Unable to query Nautobot locations: '.($locRes['error'] ?? 'unknown error'));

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
            $this->error('Unable to query Nautobot devices: '.($devRes['error'] ?? 'unknown error'));

            return self::FAILURE;
        }
        if (! empty($devRes['truncated'])) {
            $this->warn("Warning: Nautobot device list was truncated ({$devRes['count']} total, fetched ".count($devRes['items']).').');
        }

        $updated = 0;
        foreach ($devRes['items'] as $nbDev) {
            $devName = trim((string) ($nbDev['name'] ?? ''));
            $locId = (string) ($nbDev['location']['id'] ?? '');
            if ($devName === '' || $locId === '' || ! isset($nbLocationsById[$locId])) {
                continue;
            }

            $device = Device::query()
                ->where('hostname', $devName)
                ->orWhere('hostname', 'LIKE', $devName.'.%')
                ->orWhere('sysName', $devName)
                ->first(['device_id', 'hostname', 'location_id']);

            if ($device === null) {
                continue;
            }

            $locMeta = $nbLocationsById[$locId];
            $coordStr = ($locMeta['lat'] !== null && $locMeta['lng'] !== null)
                ? " ({$locMeta['lat']}, {$locMeta['lng']})"
                : '';

            if ($dryRun) {
                $this->line("DRY-RUN: would assign {$device->hostname} -> {$locMeta['name']}{$coordStr}");
                $updated++;
                continue;
            }

            $lnmsLoc = Location::query()->firstOrNew(['location' => $locMeta['name']]);
            if ($locMeta['lat'] !== null && $locMeta['lng'] !== null) {
                $lnmsLoc->lat = $locMeta['lat'];
                $lnmsLoc->lng = $locMeta['lng'];
                $lnmsLoc->fixed_coordinates = 1;
            }
            $lnmsLoc->save();

            if ((int) $device->location_id !== (int) $lnmsLoc->id) {
                $device->location_id = $lnmsLoc->id;
                $device->save();
            }
            $this->info("Synced {$device->hostname} -> {$locMeta['name']}{$coordStr}");
            $updated++;
        }

        $this->info("Done. {$updated} device(s) processed.");

        return self::SUCCESS;
    }
}
