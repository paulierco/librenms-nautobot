<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Services;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Persists per-device observed LLDP/CDP neighbor topology history and requires 2 consecutive
 * missed observations before recording a 'Neighbor disappeared' event to avoid single-poll flaps.
 *
 * Uses SQL tables (`nautobot_topology_state`, `nautobot_topology_events`) when migrations have run,
 * falling back cleanly to locked per-device JSON files.
 *
 * IMPORTANT: Call `recordAndRead()` from the scheduled `nautobot:record-topology` Artisan command
 * rather than from web page loads; UI views should call `readOnly()` so viewing a device page
 * twice during a single outage never fabricates neighbor disappearance events.
 */
final class TopologyHistoryStore
{
    private const MAX_EVENTS = 100;
    private const MISS_THRESHOLD = 2;
    private const STATE_TABLE = 'nautobot_topology_state';
    private const EVENTS_TABLE = 'nautobot_topology_events';

    /**
     * Compare a device's current active LLDP/CDP links against its previous snapshot and compute new events.
     *
     * @param array<string, array{peer:string,miss_count:int,disappeared:bool}> $prevState
     * @param list<array<string, string>>                                     $currentLinks
     * @param list<array{date:string,local_port:string,remote:string,event:string}> $existingEvents
     * @return array{state:array<string,array{peer:string,miss_count:int,disappeared:bool}>,events:list<array{date:string,local_port:string,remote:string,event:string}>}
     */
    public static function diffSnapshot(array $prevState, array $currentLinks, array $existingEvents = [], ?string $timestamp = null): array
    {
        $now = $timestamp ?? gmdate('Y-m-d H:i');
        $curByPort = [];
        foreach ($currentLinks as $lnk) {
            $lp = trim((string) ($lnk['local_port'] ?? ''));
            $rd = trim((string) ($lnk['remote_device'] ?? ''));
            $rp = trim((string) ($lnk['remote_port'] ?? ''));
            if ($lp === '' || $rd === '') {
                continue;
            }
            $curByPort[$lp] = $rp !== '' ? $rd.' : '.$rp : $rd;
        }

        $nextState = $prevState;
        $newEvents = [];

        foreach ($curByPort as $port => $peer) {
            if (! isset($prevState[$port])) {
                $nextState[$port] = ['peer' => $peer, 'miss_count' => 0, 'disappeared' => false];
                $newEvents[] = ['date' => $now, 'local_port' => $port, 'remote' => $peer, 'event' => 'Connected'];
                continue;
            }
            $prev = $prevState[$port];
            if (! empty($prev['disappeared'])) {
                $nextState[$port] = ['peer' => $peer, 'miss_count' => 0, 'disappeared' => false];
                $evType = strcasecmp((string) $prev['peer'], $peer) === 0 ? 'Restored' : 'Peer changed';
                $newEvents[] = ['date' => $now, 'local_port' => $port, 'remote' => $peer, 'event' => $evType];
            } elseif (strcasecmp((string) $prev['peer'], $peer) !== 0) {
                $nextState[$port] = ['peer' => $peer, 'miss_count' => 0, 'disappeared' => false];
                $newEvents[] = ['date' => $now, 'local_port' => $port, 'remote' => $peer, 'event' => 'Peer changed'];
            } else {
                $nextState[$port]['miss_count'] = 0;
            }
        }

        foreach ($prevState as $port => $prev) {
            if (isset($curByPort[$port]) || ! empty($prev['disappeared'])) {
                continue;
            }
            $misses = (int) ($prev['miss_count'] ?? 0) + 1;
            if ($misses >= self::MISS_THRESHOLD) {
                $nextState[$port] = ['peer' => (string) ($prev['peer'] ?? ''), 'miss_count' => $misses, 'disappeared' => true];
                $newEvents[] = ['date' => $now, 'local_port' => $port, 'remote' => '—', 'event' => 'Neighbor disappeared'];
            } else {
                $nextState[$port]['miss_count'] = $misses;
            }
        }

        $mergedEvents = array_merge(array_reverse($newEvents), $existingEvents);
        if (count($mergedEvents) > self::MAX_EVENTS) {
            $mergedEvents = array_slice($mergedEvents, 0, self::MAX_EVENTS);
        }

        return ['state' => $nextState, 'events' => $mergedEvents];
    }

    /**
     * Read recorded neighbor history events WITHOUT mutating state or advancing miss counts.
     * Safe to call on every HTTP page view.
     *
     * @return list<array{date:string,local_port:string,remote:string,event:string}>
     */
    public static function readOnly(int $deviceId, ?string $pathOverride = null): array
    {
        if ($deviceId <= 0) {
            return [];
        }

        if ($pathOverride === null && self::useDb()) {
            return self::dbReadEvents($deviceId);
        }

        $file = $pathOverride ?? self::storagePath($deviceId);
        if ($file === null || ! is_file($file)) {
            return [];
        }
        try {
            $decoded = json_decode((string) file_get_contents($file), true);
            if (is_array($decoded) && is_array($decoded['events'] ?? null)) {
                return $decoded['events'];
            }
        } catch (Throwable) {
        }

        return [];
    }

    /**
     * Load, update, and persist a device's observed neighbor history, returning recent events.
     * Intended to be invoked by the scheduled `nautobot:record-topology` command.
     *
     * @param list<array<string, string>> $currentLinks
     * @return list<array{date:string,local_port:string,remote:string,event:string}>
     */
    public static function recordAndRead(int $deviceId, array $currentLinks, ?string $pathOverride = null): array
    {
        if ($deviceId <= 0) {
            return [];
        }

        if ($pathOverride === null && self::useDb()) {
            return self::dbRecordAndRead($deviceId, $currentLinks);
        }

        $file = $pathOverride ?? self::storagePath($deviceId);
        if ($file === null) {
            return [];
        }

        $prevState = [];
        $existingEvents = [];
        try {
            if (is_file($file)) {
                $decoded = json_decode((string) file_get_contents($file), true);
                if (is_array($decoded)) {
                    $prevState = is_array($decoded['state'] ?? null) ? $decoded['state'] : [];
                    $existingEvents = is_array($decoded['events'] ?? null) ? $decoded['events'] : [];
                }
            }
        } catch (Throwable) {
        }

        $updated = self::diffSnapshot($prevState, $currentLinks, $existingEvents);

        try {
            $dir = dirname($file);
            if (! is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            @file_put_contents($file, (string) json_encode($updated, JSON_UNESCAPED_SLASHES), LOCK_EX);
        } catch (Throwable) {
        }

        return $updated['events'];
    }

    private static function useDb(): bool
    {
        return StateTableHelper::hasTable(self::STATE_TABLE) && StateTableHelper::hasTable(self::EVENTS_TABLE);
    }

    /** @return list<array{date:string,local_port:string,remote:string,event:string}> */
    private static function dbReadEvents(int $deviceId): array
    {
        try {
            $rows = DB::table(self::EVENTS_TABLE)
                ->where('device_id', $deviceId)
                ->orderByDesc('id')
                ->limit(self::MAX_EVENTS)
                ->get(['event_date', 'local_port', 'remote', 'event_type']);

            $out = [];
            foreach ($rows as $r) {
                $out[] = [
                    'date' => (string) ($r->event_date ?? ''),
                    'local_port' => (string) ($r->local_port ?? ''),
                    'remote' => (string) ($r->remote ?? ''),
                    'event' => (string) ($r->event_type ?? ''),
                ];
            }

            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param list<array<string, string>> $currentLinks
     * @return list<array{date:string,local_port:string,remote:string,event:string}>
     */
    private static function dbRecordAndRead(int $deviceId, array $currentLinks): array
    {
        try {
            $prevState = [];
            foreach (DB::table(self::STATE_TABLE)->where('device_id', $deviceId)->get() as $row) {
                $port = (string) ($row->local_port ?? '');
                if ($port === '') {
                    continue;
                }
                $prevState[$port] = [
                    'peer' => (string) ($row->peer ?? ''),
                    'miss_count' => (int) ($row->miss_count ?? 0),
                    'disappeared' => ! empty($row->disappeared),
                ];
            }

            $updated = self::diffSnapshot($prevState, $currentLinks, []);
            $nowSql = gmdate('Y-m-d H:i:s');

            foreach ($updated['state'] as $port => $st) {
                DB::table(self::STATE_TABLE)->updateOrInsert(
                    ['device_id' => $deviceId, 'local_port' => substr($port, 0, 191)],
                    [
                        'peer' => substr((string) ($st['peer'] ?? ''), 0, 255),
                        'miss_count' => (int) ($st['miss_count'] ?? 0),
                        'disappeared' => ! empty($st['disappeared']) ? 1 : 0,
                        'updated_at' => $nowSql,
                    ]
                );
            }

            // Insert oldest-first so DESC ordering matches newest-first.
            foreach (array_reverse($updated['events']) as $ev) {
                DB::table(self::EVENTS_TABLE)->insert([
                    'device_id' => $deviceId,
                    'event_date' => substr((string) ($ev['date'] ?? ''), 0, 32),
                    'local_port' => substr((string) ($ev['local_port'] ?? ''), 0, 191),
                    'remote' => substr((string) ($ev['remote'] ?? ''), 0, 255),
                    'event_type' => substr((string) ($ev['event'] ?? ''), 0, 64),
                    'created_at' => $nowSql,
                ]);
            }

            $cutoffId = DB::table(self::EVENTS_TABLE)
                ->where('device_id', $deviceId)
                ->orderByDesc('id')
                ->offset(self::MAX_EVENTS)
                ->value('id');
            if ($cutoffId !== null) {
                DB::table(self::EVENTS_TABLE)
                    ->where('device_id', $deviceId)
                    ->where('id', '<=', $cutoffId)
                    ->delete();
            }

            return self::dbReadEvents($deviceId);
        } catch (Throwable) {
            return [];
        }
    }

    private static function storagePath(int $deviceId): ?string
    {
        if (function_exists('storage_path')) {
            try {
                return storage_path('app/nautobot-topology/device-'.$deviceId.'.json');
            } catch (Throwable) {
            }
        }

        return null;
    }
}
