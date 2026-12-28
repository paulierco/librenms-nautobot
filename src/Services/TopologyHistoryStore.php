<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Persists per-device observed LLDP/CDP neighbor topology history and requires 2 consecutive
 * missed discovery cycles before recording a 'Neighbor disappeared' event.
 *
 * Uses SQL tables (`nautobot_topology_state`, `nautobot_topology_events`, `nautobot_topology_meta`)
 * when migrations have run, falling back cleanly to locked per-device JSON files only when the
 * SQL tables do not exist.
 *
 * IMPORTANT: Call `recordIfDiscovered()` from the scheduled `nautobot:record-topology` Artisan
 * command rather than from web page loads; UI views should call `readOnly()`.
 */
final class TopologyHistoryStore
{
    private const MAX_EVENTS = 100;
    private const MISS_THRESHOLD = 2;
    private const STATE_TABLE = 'nautobot_topology_state';
    private const EVENTS_TABLE = 'nautobot_topology_events';
    private const META_TABLE = 'nautobot_topology_meta';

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
     * Record a snapshot ONLY if the device's `last_discovered` timestamp has changed since
     * the previous snapshot. Prevents repeated cron runs after one missed discovery cycle
     * from counting as multiple misses and fabricating "Neighbor disappeared" events.
     *
     * @param list<array<string, string>> $currentLinks
     * @return array{skipped:bool,events:list<array{date:string,local_port:string,remote:string,event:string}>}
     */
    public static function recordIfDiscovered(
        int $deviceId,
        array $currentLinks,
        ?string $lastDiscovered,
        ?string $pathOverride = null
    ): array {
        if ($deviceId <= 0) {
            return ['skipped' => true, 'events' => []];
        }
        $disc = trim((string) $lastDiscovered);
        if ($disc === '') {
            // Never discovered yet — do not fabricate missing-neighbor counts.
            return ['skipped' => true, 'events' => self::readOnly($deviceId, $pathOverride)];
        }

        $prevDisc = self::readLastDiscovered($deviceId, $pathOverride);
        if ($prevDisc !== null && $prevDisc === $disc) {
            return ['skipped' => true, 'events' => self::readOnly($deviceId, $pathOverride)];
        }

        $events = self::recordAndRead($deviceId, $currentLinks, $pathOverride, $disc);

        return ['skipped' => false, 'events' => $events];
    }

    /**
     * Load, update, and persist a device's observed neighbor history, returning recent events.
     *
     * @param list<array<string, string>> $currentLinks
     * @return list<array{date:string,local_port:string,remote:string,event:string}>
     */
    public static function recordAndRead(
        int $deviceId,
        array $currentLinks,
        ?string $pathOverride = null,
        ?string $lastDiscovered = null
    ): array {
        if ($deviceId <= 0) {
            return [];
        }

        if ($pathOverride === null && self::useDb()) {
            return self::dbRecordAndRead($deviceId, $currentLinks, $lastDiscovered);
        }

        $file = $pathOverride ?? self::storagePath($deviceId);
        if ($file === null) {
            return [];
        }

        $prevState = [];
        $existingEvents = [];
        $prevDisc = null;
        try {
            if (is_file($file)) {
                $decoded = json_decode((string) file_get_contents($file), true);
                if (is_array($decoded)) {
                    $prevState = is_array($decoded['state'] ?? null) ? $decoded['state'] : [];
                    $existingEvents = is_array($decoded['events'] ?? null) ? $decoded['events'] : [];
                    $prevDisc = isset($decoded['last_discovered']) ? (string) $decoded['last_discovered'] : null;
                }
            }
        } catch (Throwable) {
        }

        $updated = self::diffSnapshot($prevState, $currentLinks, $existingEvents);
        if ($lastDiscovered !== null && trim($lastDiscovered) !== '') {
            $updated['last_discovered'] = trim($lastDiscovered);
        } elseif ($prevDisc !== null) {
            $updated['last_discovered'] = $prevDisc;
        }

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

    /**
     * Idempotently import legacy `storage/app/nautobot-topology/device-*.json` files into SQL tables.
     * Renames each imported file to `.migrated` only after a successful DB import.
     *
     * @return array{files:int,events_imported:int}
     */
    public static function importLegacyJson(?string $dirOverride = null): array
    {
        if (! self::useDb()) {
            return ['files' => 0, 'events_imported' => 0];
        }
        $dir = $dirOverride ?? self::storageDir();
        if ($dir === null || ! is_dir($dir)) {
            return ['files' => 0, 'events_imported' => 0];
        }

        $files = glob(rtrim($dir, '/').'/device-*.json') ?: [];
        $migratedFiles = 0;
        $eventsImported = 0;
        $nowSql = gmdate('Y-m-d H:i:s');

        foreach ($files as $file) {
            if (! preg_match('/device-(\d+)\.json$/', basename($file), $m)) {
                continue;
            }
            $deviceId = (int) $m[1];
            if ($deviceId <= 0) {
                continue;
            }
            $raw = @file_get_contents($file);
            if (! is_string($raw)) {
                throw new RuntimeException('Unable to read legacy topology file: '.$file);
            }
            $decoded = json_decode($raw, true);
            if (! is_array($decoded)) {
                throw new RuntimeException('Invalid legacy topology JSON in '.$file);
            }

            $state = is_array($decoded['state'] ?? null) ? $decoded['state'] : [];
            foreach ($state as $port => $st) {
                $portStr = trim((string) $port);
                if ($portStr === '' || ! is_array($st)) {
                    continue;
                }
                DB::table(self::STATE_TABLE)->updateOrInsert(
                    ['device_id' => $deviceId, 'local_port' => substr($portStr, 0, 191)],
                    [
                        'peer' => substr((string) ($st['peer'] ?? ''), 0, 255),
                        'miss_count' => (int) ($st['miss_count'] ?? 0),
                        'disappeared' => ! empty($st['disappeared']) ? 1 : 0,
                        'updated_at' => $nowSql,
                    ]
                );
            }

            $events = is_array($decoded['events'] ?? null) ? array_reverse($decoded['events']) : [];
            foreach ($events as $ev) {
                if (! is_array($ev)) {
                    continue;
                }
                $evDate = substr((string) ($ev['date'] ?? ''), 0, 32);
                $evPort = substr((string) ($ev['local_port'] ?? ''), 0, 191);
                $evRemote = substr((string) ($ev['remote'] ?? ''), 0, 255);
                $evType = substr((string) ($ev['event'] ?? ''), 0, 64);

                $exists = DB::table(self::EVENTS_TABLE)
                    ->where('device_id', $deviceId)
                    ->where('event_date', $evDate)
                    ->where('local_port', $evPort)
                    ->where('remote', $evRemote)
                    ->where('event_type', $evType)
                    ->exists();
                if (! $exists) {
                    DB::table(self::EVENTS_TABLE)->insert([
                        'device_id' => $deviceId,
                        'event_date' => $evDate,
                        'local_port' => $evPort,
                        'remote' => $evRemote,
                        'event_type' => $evType,
                        'created_at' => $nowSql,
                    ]);
                    $eventsImported++;
                }
            }

            if (! empty($decoded['last_discovered']) && StateTableHelper::hasTable(self::META_TABLE)) {
                DB::table(self::META_TABLE)->updateOrInsert(
                    ['device_id' => $deviceId],
                    ['last_discovered' => substr(trim((string) $decoded['last_discovered']), 0, 64), 'updated_at' => $nowSql]
                );
            }

            if (! @rename($file, $file.'.migrated')) {
                throw new RuntimeException('Imported legacy topology state, but failed to rename '.$file.' to .migrated');
            }
            $migratedFiles++;
        }

        return ['files' => $migratedFiles, 'events_imported' => $eventsImported];
    }

    private static function readLastDiscovered(int $deviceId, ?string $pathOverride = null): ?string
    {
        if ($pathOverride === null && self::useDb() && StateTableHelper::hasTable(self::META_TABLE)) {
            try {
                $val = DB::table(self::META_TABLE)->where('device_id', $deviceId)->value('last_discovered');

                return is_string($val) && $val !== '' ? $val : null;
            } catch (Throwable) {
                return null;
            }
        }

        $file = $pathOverride ?? self::storagePath($deviceId);
        if ($file === null || ! is_file($file)) {
            return null;
        }
        try {
            $decoded = json_decode((string) file_get_contents($file), true);
            $val = is_array($decoded) ? ($decoded['last_discovered'] ?? null) : null;

            return is_string($val) && $val !== '' ? $val : null;
        } catch (Throwable) {
            return null;
        }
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
        } catch (Throwable $e) {
            if (class_exists(Log::class)) {
                try {
                    Log::error('Nautobot topology DB read error', ['device_id' => $deviceId, 'error' => $e->getMessage()]);
                } catch (Throwable) {
                }
            }

            return [];
        }
    }

    /**
     * @param list<array<string, string>> $currentLinks
     * @return list<array{date:string,local_port:string,remote:string,event:string}>
     */
    private static function dbRecordAndRead(int $deviceId, array $currentLinks, ?string $lastDiscovered = null): array
    {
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

        if ($lastDiscovered !== null && trim($lastDiscovered) !== '' && StateTableHelper::hasTable(self::META_TABLE)) {
            DB::table(self::META_TABLE)->updateOrInsert(
                ['device_id' => $deviceId],
                ['last_discovered' => substr(trim($lastDiscovered), 0, 64), 'updated_at' => $nowSql]
            );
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
    }

    private static function storageDir(): ?string
    {
        if (function_exists('storage_path')) {
            try {
                return storage_path('app/nautobot-topology');
            } catch (Throwable) {
            }
        }

        return null;
    }

    private static function storagePath(int $deviceId): ?string
    {
        $dir = self::storageDir();

        return $dir !== null ? $dir.'/device-'.$deviceId.'.json' : null;
    }
}
