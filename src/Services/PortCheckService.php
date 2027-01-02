<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Read-only per-device Port check comparing LibreNMS polled port state against Nautobot interfaces.
 * Loads LibreNMS data in a fixed number of queries (no per-port N+1 queries).
 */
final class PortCheckService
{
    public static function cacheKey(int $deviceId): string
    {
        $hv = 1;
        if (class_exists(Cache::class)) {
            try {
                $hv = max(1, (int) Cache::get('nautobot.host_ver', 1));
            } catch (Throwable) {
            }
        }

        return $hv > 1 ? 'nautobot.port_check.h'.$hv.'.'.$deviceId : 'nautobot.port_check.'.$deviceId;
    }

    /**
     * Load, compare, and cache a device's Port check report.
     * Uses the shared 15s page budget and falls back to the last good `.stale` copy if Nautobot is down.
     *
     * @return array<string, mixed>
     */
    public function forDevice(
        object $lnmsDevice,
        NautobotClient $client,
        DeviceMatcher $matcher,
        bool $refresh = false,
    ): array {
        $deviceId = (int) ($lnmsDevice->device_id ?? 0);
        $lnmsAt = gmdate('Y-m-d H:i:s').' UTC';
        if (! $client->isConfigured()) {
            return [
                'ok' => false,
                'configured' => false,
                'error' => 'Nautobot is not configured yet.',
                'stale' => false,
                'stale_reason' => '',
                'title' => 'Could not run port check',
                'librenms_at' => $lnmsAt,
                'nautobot_at' => '',
                'summary' => self::emptySummary(),
                'faceplate' => [],
                'rows' => [],
                'could_not_check' => [],
            ];
        }

        $ttl = (int) SettingsStore::get('cache_ttl', 60);
        $cacheKey = self::cacheKey($deviceId);
        $staleKey = $cacheKey.'.stale';
        $currentBaseUrl = $client->baseUrl();

        if ($ttl > 0 && ! $refresh && $deviceId > 0 && class_exists(Cache::class)) {
            try {
                $cached = Cache::get($cacheKey);
                if (is_array($cached) && NautobotDataService::cachedMatchesBaseUrl($cached, $currentBaseUrl)) {
                    return $cached;
                }
            } catch (Throwable) {
            }
        }

        // Fixed-query LibreNMS bulk load (independent of port count).
        $live = self::loadLibreNmsPortData($deviceId);

        $prevDeadline = $client->getDeadline();
        $deadline = microtime(true) + 15.0;
        $client->setDeadline($prevDeadline !== null ? min($prevDeadline, $deadline) : $deadline);
        try {
            $match = $matcher->find($lnmsDevice);
            $ifRes = null;
            $nbDeviceName = '';
            $nbError = null;
            if (! empty($match['error'])) {
                $nbError = (string) $match['error'];
            } elseif (! is_array($match['device'] ?? null)) {
                $nbError = 'Device not found in Nautobot.';
            } else {
                $nbUuid = (string) ($match['device']['id'] ?? '');
                $nbDeviceName = (string) ($match['device']['name'] ?? '');
                $m2m = $client->adapter()->m2mQueryParams();
                $ifRes = $client->listAll('/api/dcim/interfaces/', array_merge([
                    'device' => $nbUuid,
                    'depth' => 1,
                    'limit' => 250,
                ], $m2m), 10, 2500);
                if (! $ifRes['available'] && (int) ($ifRes['http_status'] ?? 0) === 400) {
                    $ifRes = $client->listAll('/api/dcim/interfaces/', array_merge([
                        'device_id' => $nbUuid,
                        'depth' => 1,
                        'limit' => 250,
                    ], $m2m), 10, 2500);
                }
                if (! $ifRes['available']) {
                    $nbError = (string) ($ifRes['error'] ?? 'Could not load interfaces from Nautobot.');
                }
            }
        } finally {
            $client->setDeadline($prevDeadline);
        }

        $nbAt = gmdate('Y-m-d H:i:s').' UTC';
        if ($nbError === null && $ifRes === null) {
            $nbError = 'Nautobot is unavailable.';
        }
        if ($nbError !== null) {
            if ($deviceId > 0 && class_exists(Cache::class)) {
                try {
                    $stale = Cache::get($staleKey);
                    if (is_array($stale) && ! empty($stale['ok']) && NautobotDataService::cachedMatchesBaseUrl($stale, $currentBaseUrl)) {
                        $stale['stale'] = true;
                        $stale['stale_reason'] = $nbError;

                        return $stale;
                    }
                } catch (Throwable) {
                }
            }

            return [
                'ok' => false,
                'configured' => true,
                'baseUrl' => $currentBaseUrl,
                'error' => $nbError,
                'stale' => false,
                'stale_reason' => '',
                'title' => 'Could not run port check',
                'librenms_at' => $lnmsAt,
                'nautobot_at' => $nbAt,
                'summary' => self::emptySummary(),
                'faceplate' => [],
                'rows' => [],
                'could_not_check' => [],
            ];
        }

        $nbComplete = empty($ifRes['truncated']) && empty($ifRes['error']) && (($ifRes['state'] ?? 'ok') === 'ok');
        $payload = self::comparePorts(
            $live['ports'],
            $ifRes['items'],
            $live['vlans_by_port'],
            $live['lag_by_port'],
            $live['links_by_port'],
            $nbComplete,
            $nbAt,
            $lnmsAt,
            [
                'baseUrl' => $currentBaseUrl,
                'device_id' => $deviceId,
                'nautobot_device' => $nbDeviceName,
                'nb_error' => $ifRes['error'] ?? null,
                'nb_truncated' => ! empty($ifRes['truncated']),
            ]
        );

        if ($ttl > 0 && $deviceId > 0 && class_exists(Cache::class)) {
            try {
                $storeTtl = $nbComplete ? $ttl : min($ttl, 30);
                Cache::put($cacheKey, $payload, $storeTtl);
                if ($nbComplete) {
                    Cache::put($staleKey, $payload, max(3600, $ttl * 10));
                }
            } catch (Throwable) {
            }
        }

        return $payload;
    }

    /**
     * Load all LibreNMS port data needed for comparison using a fixed number of queries.
     *
     * @return array{ports:list<object>,vlans_by_port:array<int,array{tagged:list<int>,untagged:list<int>}>,lag_by_port:array<int,string>,links_by_port:array<int,string>}
     */
    public static function loadLibreNmsPortData(int $deviceId): array
    {
        $ports = [];
        $vlansByPort = [];
        $lagByPort = [];
        $linksByPort = [];
        if ($deviceId <= 0 || ! class_exists(DB::class)) {
            return ['ports' => [], 'vlans_by_port' => [], 'lag_by_port' => [], 'links_by_port' => []];
        }

        try {
            $portRows = DB::table('ports')
                ->where('device_id', $deviceId)
                ->where('deleted', 0)
                ->orderBy('ifIndex')
                ->get(['port_id', 'device_id', 'ifIndex', 'ifName', 'ifDescr', 'ifAlias', 'ifType', 'ifAdminStatus', 'ifOperStatus', 'ifSpeed', 'ifMtu', 'ifVlan', 'ifPhysAddress']);
            foreach ($portRows as $pr) {
                $ports[] = $pr;
            }
        } catch (Throwable) {
            return ['ports' => [], 'vlans_by_port' => [], 'lag_by_port' => [], 'links_by_port' => []];
        }

        if ($ports === []) {
            return ['ports' => [], 'vlans_by_port' => [], 'lag_by_port' => [], 'links_by_port' => []];
        }

        $portIds = [];
        $portNameById = [];
        foreach ($ports as $pr) {
            $pid = (int) ($pr->port_id ?? 0);
            if ($pid > 0) {
                $portIds[] = $pid;
                $portNameById[$pid] = trim((string) ($pr->ifName ?: $pr->ifDescr ?: ''));
            }
        }

        // Query 2: bulk VLAN memberships (split untagged=0 tagged vs untagged=1 untagged).
        try {
            $vlanRows = DB::table('ports_vlans')
                ->whereIn('port_id', $portIds)
                ->get(['port_id', 'vlan', 'untagged']);
            foreach ($vlanRows as $vr) {
                $pid = (int) ($vr->port_id ?? 0);
                $vid = isset($vr->vlan) && is_numeric($vr->vlan) ? (int) $vr->vlan : 0;
                if ($pid <= 0 || $vid <= 0) {
                    continue;
                }
                if (! isset($vlansByPort[$pid])) {
                    $vlansByPort[$pid] = ['tagged' => [], 'untagged' => []];
                }
                if ((int) ($vr->untagged ?? 0) === 1) {
                    $vlansByPort[$pid]['untagged'][] = $vid;
                } else {
                    $vlansByPort[$pid]['tagged'][] = $vid;
                }
            }
            foreach ($vlansByPort as &$vb) {
                sort($vb['tagged']);
                $vb['tagged'] = array_values(array_unique($vb['tagged']));
                sort($vb['untagged']);
                $vb['untagged'] = array_values(array_unique($vb['untagged']));
            }
            unset($vb);
        } catch (Throwable) {
        }

        // Query 3: bulk LAG parent memberships from ports_stack.
        try {
            $stackRows = DB::table('ports_stack')
                ->where('device_id', $deviceId)
                ->where('ifStackStatus', 'active')
                ->where('port_id_high', '>', 0)
                ->get(['port_id_low', 'port_id_high']);
            foreach ($stackRows as $sr) {
                $low = (int) ($sr->port_id_low ?? 0);
                $high = (int) ($sr->port_id_high ?? 0);
                if ($low > 0 && $high > 0 && ! empty($portNameById[$high])) {
                    $lagByPort[$low] = $portNameById[$high];
                }
            }
        } catch (Throwable) {
        }

        // Query 4: bulk active LLDP/CDP neighbor links (with eager-loaded remote device & port).
        try {
            if (class_exists(\App\Models\Link::class)) {
                $linkRows = \App\Models\Link::query()
                    ->where('local_device_id', $deviceId)
                    ->where('active', 1)
                    ->with(['remoteDevice:device_id,hostname', 'remotePort:port_id,ifName'])
                    ->get(['local_port_id', 'remote_device_id', 'remote_port_id', 'remote_hostname', 'remote_port']);
                foreach ($linkRows as $lnk) {
                    $pid = (int) ($lnk->local_port_id ?? 0);
                    if ($pid <= 0 || isset($linksByPort[$pid])) {
                        continue;
                    }
                    $rDev = trim((string) ($lnk->remoteDevice?->hostname ?: $lnk->remote_hostname ?: ''));
                    $rPort = trim((string) ($lnk->remotePort?->ifName ?: $lnk->remote_port ?: ''));
                    $linksByPort[$pid] = trim($rDev !== '' && $rPort !== '' ? $rDev.' : '.$rPort : ($rDev ?: $rPort));
                }
            }
        } catch (Throwable) {
        }

        return [
            'ports' => $ports,
            'vlans_by_port' => $vlansByPort,
            'lag_by_port' => $lagByPort,
            'links_by_port' => $linksByPort,
        ];
    }

    /** Return true for virtual VLAN, loopback, and tunnel interfaces that should be skipped. */
    public static function isSkippablePort(object $port): bool
    {
        $type = strtolower(trim((string) ($port->ifType ?? '')));
        if ($type !== '' && (
            str_contains($type, 'loopback')
            || str_contains($type, 'l2vlan')
            || str_contains($type, 'l3ipvlan')
            || str_contains($type, 'propvirtual')
            || str_contains($type, 'tunnel')
        )) {
            return true;
        }
        $name = strtolower(trim((string) ($port->ifName ?? $port->ifDescr ?? '')));
        if ($name === '') {
            return true;
        }

        return preg_match('/^(vlan|vl|svi|bvi|irb|loopback|lo|tunnel|tun|gre|ipsec|vxlan|null)\b|^(vlan|vl|lo|tun)\d+/i', $name) === 1;
    }

    /**
     * Pure port-by-port comparison producing summary, title, faceplate layout, diff rows, and unchecked list.
     *
     * @param list<object> $lnmsPorts
     * @param list<array<string, mixed>> $nbInterfaces
     * @param array<int, array{tagged:list<int>,untagged:list<int>}> $vlansByPort
     * @param array<int, string> $lagByPort
     * @param array<int, string> $linksByPort
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    public static function comparePorts(
        array $lnmsPorts,
        array $nbInterfaces,
        array $vlansByPort = [],
        array $lagByPort = [],
        array $linksByPort = [],
        bool $nbComplete = true,
        string $nbFetchedAt = '',
        string $lnmsFetchedAt = '',
        array $meta = [],
    ): array {
        $deviceId = (int) ($meta['device_id'] ?? 0);
        $rows = [];
        $couldNotCheck = [];
        $faceplateInput = [];

        $diffPorts = 0;
        $matchedPorts = 0;
        $notInNautobotPorts = 0;
        $skippedPorts = 0;

        foreach ($lnmsPorts as $port) {
            if (self::isSkippablePort($port)) {
                $skippedPorts++;
                continue;
            }
            $portId = (int) ($port->port_id ?? 0);
            $ifName = trim((string) ($port->ifName ?: $port->ifDescr ?: ''));
            $ifDescr = trim((string) ($port->ifDescr ?? ''));
            $portUrl = ($deviceId > 0 && $portId > 0) ? '/device/device='.$deviceId.'/tab=port/port='.$portId.'/' : '';
            $oper = strtolower(self::enumOrString($port->ifOperStatus ?? ''));
            $isDown = ($oper !== '' && $oper !== 'up');

            $nbIface = NautobotDataService::matchInterface($nbInterfaces, $ifName, $ifDescr);
            if ($nbIface === null) {
                $ambiguous = self::isAmbiguousMatch($nbInterfaces, $ifName, $ifDescr);
                if ($ambiguous) {
                    $couldNotCheck[] = [
                        'port' => $ifName,
                        'port_url' => $portUrl,
                        'reason' => 'More than one Nautobot interface matches this port name.',
                    ];
                    $faceplateInput[] = ['name' => $ifName, 'url' => $portUrl, 'status' => 'not_checked', 'down' => $isDown, 'summary' => 'Could not be checked (ambiguous match)'];
                } elseif (! $nbComplete) {
                    $couldNotCheck[] = [
                        'port' => $ifName,
                        'port_url' => $portUrl,
                        'reason' => ! empty($meta['nb_error']) ? 'Nautobot interface list was incomplete: '.$meta['nb_error'] : 'Nautobot interface list was incomplete.',
                    ];
                    $faceplateInput[] = ['name' => $ifName, 'url' => $portUrl, 'status' => 'not_checked', 'down' => $isDown, 'summary' => 'Could not be checked (incomplete list)'];
                } else {
                    $notInNautobotPorts++;
                    $rows[] = [
                        'port' => $ifName,
                        'port_url' => $portUrl,
                        'checked' => 'Interface',
                        'nautobot' => 'Not in Nautobot',
                        'librenms' => 'Present'.($oper !== '' ? ' ('.$oper.')' : ''),
                        'meaning' => 'This port is not in Nautobot',
                        'status' => 'not_in_nautobot',
                        'down' => $isDown,
                    ];
                    $faceplateInput[] = ['name' => $ifName, 'url' => $portUrl, 'status' => 'not_in_nautobot', 'down' => $isDown, 'summary' => 'Not in Nautobot'];
                }
                continue;
            }

            $vInfo = $vlansByPort[$portId] ?? ['tagged' => [], 'untagged' => []];
            $native = isset($port->ifVlan) && is_numeric($port->ifVlan) && (int) $port->ifVlan > 0
                ? (int) $port->ifVlan
                : ($vInfo['untagged'][0] ?? 0);
            $mode = '';
            if ($vInfo['tagged'] !== []) {
                $mode = 'tagged';
            } elseif ($native > 0) {
                $mode = 'access';
            }

            $liveExtra = [
                'tagged_vlans' => $vInfo['tagged'],
                'untagged_vlans' => $vInfo['untagged'],
                'mode' => $mode,
                'lag' => $lagByPort[$portId] ?? '',
                'lldp_peer' => $linksByPort[$portId] ?? '',
            ];

            $attrs = NautobotDataService::reconcilePort($nbIface, $port, $liveExtra);
            $portDrifts = [];
            $portMatches = [];
            foreach ($attrs as $a) {
                if ($a['status'] === 'drift') {
                    $portDrifts[] = [
                        'port' => $ifName,
                        'port_url' => $portUrl,
                        'checked' => $a['attribute'],
                        'nautobot' => $a['nautobot'],
                        'librenms' => $a['librenms'],
                        'meaning' => self::describeDifference($a['attribute'], $a['nautobot'], $a['librenms']),
                        'status' => 'different',
                        'down' => $isDown,
                    ];
                } elseif ($a['status'] === 'match') {
                    $portMatches[] = [
                        'port' => $ifName,
                        'port_url' => $portUrl,
                        'checked' => $a['attribute'],
                        'nautobot' => $a['nautobot'],
                        'librenms' => $a['librenms'],
                        'meaning' => 'Same',
                        'status' => 'same',
                        'down' => $isDown,
                    ];
                }
            }

            // Documented cable with no LLDP neighbor on an up port -> informational "Not seen" (not a difference).
            $ep = is_array($nbIface['connected_endpoint'] ?? null) ? $nbIface['connected_endpoint'] : null;
            if ($ep !== null && $liveExtra['lldp_peer'] === '' && ! $isDown) {
                $nbPeerDev = trim((string) ($ep['device']['name'] ?? ''));
                $nbPeerPort = trim((string) ($ep['name'] ?? ''));
                $nbPeer = trim($nbPeerDev !== '' && $nbPeerPort !== '' ? $nbPeerDev.' : '.$nbPeerPort : ($nbPeerDev ?: $nbPeerPort));
                $portMatches[] = [
                    'port' => $ifName,
                    'port_url' => $portUrl,
                    'checked' => 'Cable Peer',
                    'nautobot' => $nbPeer !== '' ? $nbPeer : 'Documented',
                    'librenms' => 'No LLDP/CDP neighbor',
                    'meaning' => 'Not seen (many devices do not send LLDP)',
                    'status' => 'not_seen',
                    'down' => false,
                ];
            }

            if ($portDrifts !== []) {
                $diffPorts++;
                foreach ($portDrifts as $d) {
                    $rows[] = $d;
                }
                foreach ($portMatches as $m) {
                    $rows[] = $m;
                }
                $faceplateInput[] = [
                    'name' => $ifName,
                    'url' => $portUrl,
                    'status' => 'different',
                    'down' => $isDown,
                    'summary' => count($portDrifts).' difference'.(count($portDrifts) === 1 ? '' : 's').': '.$portDrifts[0]['meaning'],
                ];
            } elseif ($portMatches !== []) {
                $matchedPorts++;
                foreach ($portMatches as $m) {
                    $rows[] = $m;
                }
                $faceplateInput[] = ['name' => $ifName, 'url' => $portUrl, 'status' => 'same', 'down' => $isDown, 'summary' => 'Same'];
            } else {
                $couldNotCheck[] = [
                    'port' => $ifName,
                    'port_url' => $portUrl,
                    'reason' => 'No shared attributes were available to compare.',
                ];
                $faceplateInput[] = ['name' => $ifName, 'url' => $portUrl, 'status' => 'not_checked', 'down' => $isDown, 'summary' => 'Could not be checked'];
            }
        }

        if ($diffPorts > 0) {
            $title = $diffPorts === 1 ? '1 port is different from Nautobot' : "{$diffPorts} ports are different from Nautobot";
        } elseif ($matchedPorts > 0) {
            $title = $matchedPorts === 1 ? 'All 1 port matches Nautobot' : "All {$matchedPorts} ports match Nautobot";
        } else {
            $title = 'No ports could be verified against Nautobot';
        }

        return [
            'ok' => true,
            'configured' => true,
            'baseUrl' => (string) ($meta['baseUrl'] ?? ''),
            'nautobot_device' => (string) ($meta['nautobot_device'] ?? ''),
            'error' => null,
            'stale' => false,
            'stale_reason' => '',
            'partial' => ! $nbComplete,
            'title' => $title,
            'librenms_at' => $lnmsFetchedAt !== '' ? $lnmsFetchedAt : gmdate('Y-m-d H:i:s').' UTC',
            'nautobot_at' => $nbFetchedAt !== '' ? $nbFetchedAt : gmdate('Y-m-d H:i:s').' UTC',
            'summary' => [
                'different' => $diffPorts,
                'matched' => $matchedPorts,
                'not_in_nautobot' => $notInNautobotPorts,
                'could_not_check' => count($couldNotCheck),
                'skipped_virtual' => $skippedPorts,
            ],
            'faceplate' => self::buildFaceplateGroups($faceplateInput),
            'rows' => $rows,
            'could_not_check' => $couldNotCheck,
        ];
    }

    /** Produce a clear plain-English sentence explaining one port difference. */
    public static function describeDifference(string $attribute, string $nautobot, string $librenms): string
    {
        if ($attribute === 'Tagged VLANs') {
            $nbList = self::parseVlanList($nautobot);
            $swList = self::parseVlanList($librenms);
            $missing = array_values(array_diff($nbList, $swList));
            $extra = array_values(array_diff($swList, $nbList));
            $parts = [];
            if ($missing !== []) {
                $parts[] = 'VLAN '.implode(', ', $missing).' is missing on the switch';
            }
            if ($extra !== []) {
                $parts[] = 'Extra VLAN '.implode(', ', $extra).' on the switch';
            }
            if ($parts !== []) {
                return implode('; ', $parts);
            }
        }

        return match ($attribute) {
            'Native VLAN' => "Native VLAN is {$librenms} on the switch (Nautobot has {$nautobot})",
            'Mode' => "Port mode is {$librenms} on the switch (Nautobot has {$nautobot})",
            'Speed' => "Speed is {$librenms} on the switch (Nautobot has {$nautobot})",
            'MTU' => "MTU is {$librenms} on the switch (Nautobot has {$nautobot})",
            'Enabled' => "Admin state differs (Nautobot: {$nautobot}, switch: {$librenms})",
            'Description' => 'Description differs from Nautobot',
            'LAG Membership' => "LAG is {$librenms} on the switch (Nautobot has {$nautobot})",
            'MAC Address' => "MAC address differs (Nautobot: {$nautobot}, switch: {$librenms})",
            'Cable Peer' => "Peer is {$librenms} on the switch (Nautobot has {$nautobot})",
            default => "{$attribute} differs (Nautobot: {$nautobot}, switch: {$librenms})",
        };
    }

    /**
     * Build two-row switch faceplate groups (odd numbers on top, even on bottom), grouped by member/slot.
     * Returns an empty list when the layout is unclear so the UI omits the picture cleanly.
     *
     * @param list<array{name:string,url:string,status:string,down:bool,summary:string}> $ports
     * @return list<array{label:string,top:list<array<string,mixed>>,bottom:list<array<string,mixed>>}>
     */
    public static function buildFaceplateGroups(array $ports): array
    {
        $groups = [];
        $seenSlots = [];
        $parsedCount = 0;

        foreach ($ports as $p) {
            $parsed = self::parseFaceplatePort($p['name']);
            if ($parsed === null) {
                continue;
            }
            $gKey = $parsed['group'];
            $num = $parsed['num'];
            if (isset($seenSlots[$gKey][$num])) {
                // Ambiguous duplicate port slot -> omit faceplate picture.
                return [];
            }
            $seenSlots[$gKey][$num] = true;
            $parsedCount++;
            $groups[$gKey][] = [
                'num' => $num,
                'label' => (string) $num,
                'name' => $p['name'],
                'url' => $p['url'],
                'status' => $p['status'],
                'down' => $p['down'],
                'summary' => $p['summary'],
                'marker' => match ($p['status']) {
                    'different' => '!',
                    'not_in_nautobot' => '?',
                    'same' => '✓',
                    default => '—',
                },
            ];
        }

        if ($parsedCount < 4 || $groups === []) {
            return [];
        }

        uksort($groups, 'strnatcasecmp');
        $out = [];
        foreach ($groups as $gLabel => $items) {
            if (count($items) > 96) {
                return [];
            }
            usort($items, static fn (array $a, array $b): int => $a['num'] <=> $b['num']);
            $top = [];
            $bottom = [];
            foreach ($items as $it) {
                if ($it['num'] % 2 === 1) {
                    $top[] = $it;
                } else {
                    $bottom[] = $it;
                }
            }
            $out[] = [
                'label' => $gLabel,
                'top' => $top,
                'bottom' => $bottom,
            ];
        }

        return $out;
    }

    /** @return array{group:string,num:int}|null */
    private static function parseFaceplatePort(string $name): ?array
    {
        $clean = trim($name);
        // e.g. 1/1/24 -> group "1/1", num 24
        if (preg_match('/^(\d+(?:\/\d+)+)\/(\d+)$/', $clean, $m) === 1) {
            return ['group' => $m[1], 'num' => (int) $m[2]];
        }
        // e.g. 1/24 -> group "1", num 24
        if (preg_match('/^(\d+)\/(\d+)$/', $clean, $m) === 1) {
            return ['group' => 'Slot '.$m[1], 'num' => (int) $m[2]];
        }
        // e.g. Gi1/0/24 or GigabitEthernet1/0/24 -> group "1/0", num 24
        if (preg_match('/^[a-z\-]+(\d+(?:\/\d+)*)\/(\d+)$/i', $clean, $m) === 1) {
            return ['group' => $m[1], 'num' => (int) $m[2]];
        }
        // e.g. Ethernet52 -> group "Ports", num 52
        if (preg_match('/^(?:ethernet|eth|et|gi|ge|te|xe|fa|fo|hu|twe)\s*(\d+)$/i', $clean, $m) === 1) {
            return ['group' => 'Ports', 'num' => (int) $m[1]];
        }

        return null;
    }

    /** Protect spreadsheet CSV exports against formula injection (=, +, -, @, tab, CR). */
    public static function csvCell(string $value): string
    {
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            $value = "'".$value;
        }

        return '"'.str_replace('"', '""', $value).'"';
    }

    /**
     * Export the Port check rows (and unchecked list) as formula-safe RFC-4180 CSV.
     *
     * @param array<string, mixed> $payload
     */
    public static function toCsv(array $payload, bool $includeMatching = false): string
    {
        $lines = [implode(',', array_map([self::class, 'csvCell'], ['Port', 'Checked', 'Nautobot', 'On the switch', 'What it means', 'Status']))];
        foreach (is_array($payload['rows'] ?? null) ? $payload['rows'] : [] as $r) {
            if (! $includeMatching && in_array($r['status'] ?? '', ['same', 'not_seen'], true)) {
                continue;
            }
            $lines[] = implode(',', array_map([self::class, 'csvCell'], [
                (string) ($r['port'] ?? ''),
                (string) ($r['checked'] ?? ''),
                (string) ($r['nautobot'] ?? ''),
                (string) ($r['librenms'] ?? ''),
                (string) ($r['meaning'] ?? ''),
                (string) ($r['status'] ?? ''),
            ]));
        }
        foreach (is_array($payload['could_not_check'] ?? null) ? $payload['could_not_check'] : [] as $u) {
            $lines[] = implode(',', array_map([self::class, 'csvCell'], [
                (string) ($u['port'] ?? ''),
                'Could not be checked',
                '—',
                '—',
                (string) ($u['reason'] ?? ''),
                'not_checked',
            ]));
        }

        return implode("\r\n", $lines)."\r\n";
    }

    /** @param list<array<string, mixed>> $nbInterfaces */
    private static function isAmbiguousMatch(array $nbInterfaces, string $ifName, string $ifDescr): bool
    {
        foreach (array_values(array_unique(array_filter([trim($ifName), trim($ifDescr)]))) as $cand) {
            $exact = 0;
            foreach ($nbInterfaces as $iface) {
                if (strcasecmp(trim((string) ($iface['name'] ?? '')), $cand) === 0) {
                    $exact++;
                }
            }
            if ($exact > 1) {
                return true;
            }
            $cc = NautobotDataService::canonicalInterfaceParts($cand);
            if ($cc === null || $cc['type'] === 'numeric' || $cc['type'] === 'other') {
                continue;
            }
            $hits = 0;
            foreach ($nbInterfaces as $iface) {
                $nc = NautobotDataService::canonicalInterfaceParts((string) ($iface['name'] ?? ''));
                if ($nc !== null && $nc['type'] === $cc['type'] && $nc['rest'] === $cc['rest']) {
                    $hits++;
                }
            }
            if ($hits > 1) {
                return true;
            }
        }

        return false;
    }

    /** @return list<int> */
    private static function parseVlanList(string $raw): array
    {
        $out = [];
        foreach (explode(',', $raw) as $part) {
            $p = trim($part);
            if ($p !== '' && ctype_digit($p) && (int) $p > 0) {
                $out[] = (int) $p;
            }
        }
        sort($out);

        return array_values(array_unique($out));
    }

    /** @return array{different:int,matched:int,not_in_nautobot:int,could_not_check:int,skipped_virtual:int} */
    private static function emptySummary(): array
    {
        return ['different' => 0, 'matched' => 0, 'not_in_nautobot' => 0, 'could_not_check' => 0, 'skipped_virtual' => 0];
    }

    private static function enumOrString(mixed $value): string
    {
        if ($value instanceof \BackedEnum) {
            return (string) $value->value;
        }
        if ($value instanceof \UnitEnum) {
            return $value->name;
        }

        return is_scalar($value) ? (string) $value : '';
    }
}
