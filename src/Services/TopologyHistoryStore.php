<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Services;

use Throwable;

/**
 * Persists per-device observed LLDP/CDP neighbor topology history in lightweight JSON files
 * (zero DB migrations) and requires 2 consecutive missed observations before recording
 * a 'Neighbor disappeared' event to avoid single-poll flaps.
 */
final class TopologyHistoryStore
{
    private const MAX_EVENTS = 100;
    private const MISS_THRESHOLD = 2;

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

        // Check present links (Connected, Peer changed, Restored).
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

        // Check missing links (require MISS_THRESHOLD consecutive misses before declaring disappearance).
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
     * Load, update, and persist a device's observed neighbor history, returning recent events.
     *
     * @param list<array<string, string>> $currentLinks
     * @return list<array{date:string,local_port:string,remote:string,event:string}>
     */
    public static function recordAndRead(int $deviceId, array $currentLinks): array
    {
        if ($deviceId <= 0) {
            return [];
        }
        $file = self::storagePath($deviceId);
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
            @file_put_contents($file, (string) json_encode($updated, JSON_UNESCAPED_SLASHES));
        } catch (Throwable) {
        }

        return $updated['events'];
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
