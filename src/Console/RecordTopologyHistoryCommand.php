<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Console;

use App\Models\Device;
use App\Models\Link;
use App\Models\Port;
use DateTimeInterface;
use Illuminate\Console\Command;
use LibreNMS\Plugins\Nautobot\NautobotServiceProvider;
use LibreNMS\Plugins\Nautobot\Services\ApiMetricsStore;
use LibreNMS\Plugins\Nautobot\Services\SuppressionStateStore;
use LibreNMS\Plugins\Nautobot\Services\TopologyHistoryStore;
use Throwable;

/**
 * Scheduled job that snapshots LibreNMS LLDP/CDP neighbor topology whenever a device's
 * `last_discovered` timestamp advances. Repeated runs between discovery cycles are safely
 * skipped so one missed discovery can never count as multiple misses.
 *
 * Example cron (safe to run hourly; LibreNMS discovers every 6h by default):
 *   0 * * * * php /opt/librenms/artisan nautobot:record-topology
 */
final class RecordTopologyHistoryCommand extends Command
{
    protected $signature = 'nautobot:record-topology
        {--device= : Snapshot a single LibreNMS device_id}
        {--limit=0 : Maximum number of devices to process per run (0 = all devices in chunks)}
        {--dry-run : Report link counts without persisting topology snapshots}';

    protected $description = 'Record LLDP/CDP neighbor topology snapshots for Nautobot drift history (scheduled job).';

    public function handle(): int
    {
        if (! NautobotServiceProvider::isEnabledFresh()) {
            $this->error('Nautobot plugin is disabled in LibreNMS. Skipping.');

            return self::FAILURE;
        }
        $startedAt = gmdate('Y-m-d\TH:i:s\Z');
        $dryRun = (bool) $this->option('dry-run');
        $lock = null;
        if (! $dryRun) {
            $lock = SuppressionStateStore::acquireLock('topology_history');
            if ($lock === null) {
                if (SuppressionStateStore::lastLockErrorKind() === 'io') {
                    $err = SuppressionStateStore::formatLockFailure('topology_history', 0);
                    $this->error($err);
                    ApiMetricsStore::recordTaskRun('nautobot:record-topology', ['started_at' => $startedAt, 'ok' => false, 'error' => $err]);

                    return self::FAILURE;
                }
                $this->warn('Another nautobot:record-topology run is already active; skipping.');

                return self::SUCCESS;
            }
        }

        try {
            $singleId = (int) ($this->option('device') ?? 0);
            $limit = max(0, (int) ($this->option('limit') ?? 0));

            $query = Device::query()->where('disabled', 0)->orderBy('device_id');
            if ($singleId > 0) {
                $query->where('device_id', $singleId);
            }

            $recorded = 0;
            $skippedUnchanged = 0;
            $failed = 0;
            $eventsTotal = 0;
            $stop = false;

            $query->select(['device_id', 'hostname', 'last_discovered'])->chunkById(200, function ($devices) use (
                &$recorded, &$skippedUnchanged, &$failed, &$eventsTotal, &$stop, $dryRun, $limit
            ): bool {
                foreach ($devices as $dev) {
                    if ($limit > 0 && $recorded >= $limit) {
                        $stop = true;

                        return false;
                    }
                    $deviceId = (int) ($dev->device_id ?? 0);
                    if ($deviceId <= 0) {
                        continue;
                    }
                    $lastDisc = self::formatLastDiscovered($dev->last_discovered ?? null);

                    try {
                        $links = self::collectLinksForDevice($deviceId);
                    } catch (Throwable $e) {
                        $failed++;
                        $this->error(sprintf('Failed reading links for device #%d (%s): %s — skipping snapshot.', $deviceId, (string) ($dev->hostname ?? ''), $e->getMessage()));
                        continue;
                    }

                    if ($dryRun) {
                        $this->line(sprintf('[dry-run] device #%d (%s, last_discovered=%s): %d active link(s)', $deviceId, (string) ($dev->hostname ?? ''), $lastDisc ?: 'never', count($links)));
                        $recorded++;
                    } else {
                        try {
                            $res = TopologyHistoryStore::recordIfDiscovered($deviceId, $links, $lastDisc);
                            if (! empty($res['skipped'])) {
                                $skippedUnchanged++;
                            } else {
                                $eventsTotal += count($res['events']);
                                $recorded++;
                            }
                        } catch (Throwable $e) {
                            $failed++;
                            $this->error(sprintf('Failed recording topology for device #%d (%s): %s — continuing.', $deviceId, (string) ($dev->hostname ?? ''), $e->getMessage()));
                            continue;
                        }
                    }
                }

                return ! $stop;
            }, 'device_id');

            if (! $dryRun) {
                ApiMetricsStore::recordSync('topology_history', $recorded, $failed === 0);
                ApiMetricsStore::recordTaskRun('nautobot:record-topology', [
                    'started_at' => $startedAt,
                    'ok' => $failed === 0,
                    'counts' => ['recorded' => $recorded, 'skipped' => $skippedUnchanged, 'failed' => $failed],
                    'error' => $failed > 0 ? "{$failed} device(s) failed during topology snapshot." : '',
                ]);
            }

            $this->info(sprintf(
                'Recorded %d device(s), skipped %d unchanged, failed %d%s.',
                $recorded,
                $skippedUnchanged,
                $failed,
                $dryRun ? ' (dry-run)' : ' (stored '.$eventsTotal.' total event entries)'
            ));

            return $failed > 0 ? self::FAILURE : self::SUCCESS;
        } catch (Throwable $e) {
            if (! $dryRun) {
                ApiMetricsStore::recordSync('topology_history', 0, false);
                ApiMetricsStore::recordTaskRun('nautobot:record-topology', [
                    'started_at' => $startedAt,
                    'ok' => false,
                    'error' => $e->getMessage(),
                ]);
            }
            $this->error('Topology snapshot failed: '.$e->getMessage());

            return self::FAILURE;
        } finally {
            SuppressionStateStore::releaseLock($lock);
        }
    }

    public static function formatLastDiscovered(mixed $raw): string
    {
        if ($raw instanceof DateTimeInterface) {
            return gmdate('Y-m-d H:i:s', $raw->getTimestamp());
        }
        $s = trim((string) $raw);
        if ($s === '' || $s === '0000-00-00 00:00:00') {
            return '';
        }

        return $s;
    }

    /**
     * Load active LLDP/CDP links for `$deviceId`.
     * Intentionally lets DB exceptions propagate so callers never mistake a DB outage for
     * "every neighbor disappeared".
     *
     * @return list<array{local_port:string,remote_device:string,remote_port:string}>
     */
    public static function collectLinksForDevice(int $deviceId): array
    {
        if ($deviceId <= 0 || ! class_exists(Link::class) || ! class_exists(Port::class)) {
            return [];
        }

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
    }
}
