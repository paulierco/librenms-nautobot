<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Console;

use App\Models\Device;
use App\Models\Link;
use App\Models\Port;
use Illuminate\Console\Command;
use LibreNMS\Plugins\Nautobot\Services\ApiMetricsStore;
use LibreNMS\Plugins\Nautobot\Services\SuppressionStateStore;
use LibreNMS\Plugins\Nautobot\Services\TopologyHistoryStore;
use Throwable;

/**
 * Scheduled job that snapshots LibreNMS LLDP/CDP neighbor topology per poll interval
 * instead of recording on web page views. Prevents false "Neighbor disappeared" events
 * when engineers refresh a device tab twice during a single outage.
 *
 * Example cron:
 *   * /15 * * * * php /opt/librenms/artisan nautobot:record-topology
 */
final class RecordTopologyHistoryCommand extends Command
{
    protected $signature = 'nautobot:record-topology
        {--device= : Snapshot a single LibreNMS device_id}
        {--limit=1000 : Maximum number of devices to process per run}
        {--dry-run : Report link counts without persisting topology snapshots}';

    protected $description = 'Record LLDP/CDP neighbor topology snapshots for Nautobot drift history (scheduled job).';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $lock = null;
        if (! $dryRun) {
            $lock = SuppressionStateStore::acquireLock('topology_history');
            if ($lock === null) {
                $this->warn('Another nautobot:record-topology run is already active; skipping.');

                return self::SUCCESS;
            }
        }

        try {
            $singleId = (int) ($this->option('device') ?? 0);
            $limit = max(1, min(10000, (int) ($this->option('limit') ?? 1000)));

            $query = Device::query()->where('disabled', 0)->orderBy('device_id');
            if ($singleId > 0) {
                $query->where('device_id', $singleId);
            } else {
                $query->limit($limit);
            }

            $devices = $query->get(['device_id', 'hostname']);
            $processed = 0;
            $eventsTotal = 0;

            foreach ($devices as $dev) {
                $deviceId = (int) ($dev->device_id ?? 0);
                if ($deviceId <= 0) {
                    continue;
                }
                $links = self::collectLinksForDevice($deviceId);
                if ($dryRun) {
                    $this->line(sprintf('[dry-run] device #%d (%s): %d active link(s)', $deviceId, (string) ($dev->hostname ?? ''), count($links)));
                } else {
                    $events = TopologyHistoryStore::recordAndRead($deviceId, $links);
                    $eventsTotal += count($events);
                }
                $processed++;
            }

            if (! $dryRun) {
                ApiMetricsStore::recordSync('topology_history', $processed, true);
            }

            $this->info(sprintf('Processed %d device(s)%s.', $processed, $dryRun ? ' (dry-run)' : ' (stored '.$eventsTotal.' total event entries)'));

            return self::SUCCESS;
        } catch (Throwable $e) {
            if (! $dryRun) {
                ApiMetricsStore::recordSync('topology_history', 0, false);
            }
            $this->error('Topology snapshot failed: '.$e->getMessage());

            return self::FAILURE;
        } finally {
            SuppressionStateStore::releaseLock($lock);
        }
    }

    /** @return list<array{local_port:string,remote_device:string,remote_port:string}> */
    public static function collectLinksForDevice(int $deviceId): array
    {
        if ($deviceId <= 0 || ! class_exists(Link::class) || ! class_exists(Port::class)) {
            return [];
        }
        try {
            $portMap = Port::query()
                ->where('device_id', $deviceId)
                ->pluck('ifName', 'port_id')
                ->all();

            $rows = Link::query()
                ->where('local_device_id', $deviceId)
                ->get(['local_port_id', 'remote_hostname', 'remote_port']);

            $out = [];
            foreach ($rows as $row) {
                $lp = trim((string) ($portMap[(int) ($row->local_port_id ?? 0)] ?? ''));
                $rd = trim((string) ($row->remote_hostname ?? ''));
                $rp = trim((string) ($row->remote_port ?? ''));
                if ($lp === '' || $rd === '') {
                    continue;
                }
                $out[] = ['local_port' => $lp, 'remote_device' => $rd, 'remote_port' => $rp];
            }

            return $out;
        } catch (Throwable) {
            return [];
        }
    }
}
