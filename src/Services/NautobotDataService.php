<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Services;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Aggregates Nautobot Source-of-Truth data for a single device or the fleet overview:
 *  - Device physical/OOB context
 *  - Circuits & WAN / ISP details (+ Circuit Maintenance app if installed)
 *  - Cabled interfaces & on-demand Patch Panel / Cable Traces
 *  - Golden Config Compliance (+ missing/extra diff details if app installed)
 *  - Device Lifecycle Management (Hardware EoS/EoL, Support Contracts, CVEs if app installed)
 */
final class NautobotDataService
{
    public function __construct(
        private readonly NautobotClient $client,
        private readonly DeviceMatcher $matcher,
    ) {
    }

    /**
     * Load all Nautobot context for one LibreNMS device (cached for NAUTOBOT_CACHE_TTL seconds).
     *
     * @return array<string, mixed>
     */
    public function forDevice(object $lnmsDevice, bool $refresh = false): array
    {
        if (! $this->client->isConfigured()) {
            return [
                'configured' => false,
                'found' => false,
                'error' => null,
            ];
        }

        $ttl = (int) config('nautobot.cache_ttl', 60);
        $cacheKey = 'nautobot.device.'.((int) ($lnmsDevice->device_id ?? 0));

        $loader = fn (): array => $this->loadDeviceUncached($lnmsDevice);

        if ($ttl > 0 && ! $refresh && class_exists(Cache::class)) {
            try {
                return Cache::remember($cacheKey, $ttl, $loader);
            } catch (Throwable) {
                return $loader();
            }
        }

        $data = $loader();
        if ($ttl > 0 && class_exists(Cache::class)) {
            try {
                Cache::put($cacheKey, $data, $ttl);
            } catch (Throwable) {
            }
        }

        return $data;
    }

    /**
     * Run Nautobot's native cable/patch-panel trace for a single interface UUID.
     *
     * @return array{ok:bool,hops:list<array<string,string>>,error:string|null}
     */
    public function traceInterface(string $interfaceId): array
    {
        $res = $this->client->get('/api/dcim/interfaces/'.$interfaceId.'/trace/');
        if (! $res['ok'] || ! is_array($res['data'])) {
            return ['ok' => false, 'hops' => [], 'error' => $res['error'] ?? 'Trace unavailable'];
        }

        return [
            'ok' => true,
            'hops' => self::normalizeTrace($res['data']),
            'error' => null,
        ];
    }

    /**
     * Load detailed Nautobot Cable, Connections (including breakout/fanout lanes),
     * and Patch Panel Trace for a single LibreNMS Port.
     *
     * @return array<string, mixed>
     */
    public function forPort(object $lnmsDevice, object $lnmsPort, bool $refresh = false): array
    {
        if (! $this->client->isConfigured()) {
            return ['configured' => false, 'found_device' => false, 'found_interface' => false, 'cable' => null, 'error' => null];
        }

        $ttl = (int) config('nautobot.cache_ttl', 60);
        $portId = (int) ($lnmsPort->port_id ?? 0);
        $cacheKey = 'nautobot.port.'.$portId;
        $loader = fn (): array => $this->loadPortUncached($lnmsDevice, $lnmsPort);

        if ($ttl > 0 && ! $refresh && $portId > 0 && class_exists(Cache::class)) {
            try {
                return Cache::remember($cacheKey, $ttl, $loader);
            } catch (Throwable) {
                return $loader();
            }
        }

        return $loader();
    }

    /**
     * Match a LibreNMS Port (ifName / ifDescr) to a Nautobot interface from a device's interface list.
     *
     * @param list<array<string, mixed>> $nbInterfaces
     * @return array<string, mixed>|null
     */
    public static function matchInterface(array $nbInterfaces, string $ifName, string $ifDescr = ''): ?array
    {
        $candidates = array_values(array_unique(array_filter([
            trim($ifName),
            trim($ifDescr),
        ], static fn (string $s): bool => $s !== '')));

        if (count($candidates) === 0) {
            return null;
        }

        // 1. Exact case-insensitive match.
        foreach ($candidates as $cand) {
            foreach ($nbInterfaces as $iface) {
                $name = trim((string) ($iface['name'] ?? ''));
                if ($name !== '' && strcasecmp($name, $cand) === 0) {
                    return $iface;
                }
            }
        }

        // 2. Normalized comparison (e.g. 'Gi1/0/1' vs 'GigabitEthernet1/0/1', 'Eth52' vs 'Ethernet52').
        $norm = static function (string $s): string {
            $s = strtolower(trim($s));
            $s = preg_replace('/^(gigabitethernet|tengigabitethernet|twentyfivegige|fortygigabitethernet|hundredgige|fastethernet|ethernet)/', '', $s) ?? $s;
            $s = preg_replace('/^(gi|te|twe|fo|hu|fa|eth|ge|xe|et)/', '', $s) ?? $s;

            return trim($s, " \t-_");
        };

        foreach ($candidates as $cand) {
            $nc = $norm($cand);
            if ($nc === '') {
                continue;
            }
            foreach ($nbInterfaces as $iface) {
                $ni = $norm((string) ($iface['name'] ?? ''));
                if ($ni !== '' && $ni === $nc) {
                    return $iface;
                }
            }
        }

        return null;
    }

    /**
     * Build a structured Cable + Connections + Lane Mapping model from Nautobot cable & trace data.
     * Supports both standard 1:1 cables and breakout / fanout cables (e.g. 1x4 Breakout).
     *
     * @param array<string, mixed> $cable
     * @param array<string, mixed> $localInterface
     * @param list<array<string, mixed>> $breakoutSiblings
     * @param list<array{near:string,cable:string,far:string}> $traceHops
     * @return array<string, mixed>
     */
    public static function normalizeCableDetail(
        array $cable,
        array $localInterface,
        string $localDeviceName,
        string $baseUrl,
        array $breakoutSiblings = [],
        array $traceHops = [],
    ): array {
        $cableId = (string) ($cable['id'] ?? '');
        $localIfName = (string) ($localInterface['name'] ?? '');
        $sideALabel = trim($localDeviceName.' / '.$localIfName, ' /');

        $typeLabel = (string) ($cable['type']['label'] ?? $cable['type']['value'] ?? '');
        $statusLabel = (string) ($cable['status']['name'] ?? $cable['status']['label'] ?? 'Connected');
        $statusColor = (string) ($cable['status']['color'] ?? '22c55e');
        $label = (string) ($cable['label'] ?? $cable['display'] ?? '');
        $color = (string) ($cable['color'] ?? '');
        $len = $cable['length'] ?? null;
        $lenUnit = (string) ($cable['length_unit']['label'] ?? $cable['length_unit']['value'] ?? '');
        $lengthStr = $len !== null && $len !== '' ? trim($len.' '.$lenUnit) : '';

        $tags = [];
        foreach (is_array($cable['tags'] ?? null) ? $cable['tags'] : [] as $t) {
            if (is_array($t) && ! empty($t['name'])) {
                $tags[] = [
                    'name' => (string) $t['name'],
                    'color' => (string) ($t['color'] ?? '6c757d'),
                ];
            }
        }

        // Build Side B lane list (1x4 / 1x8 breakout if multiple terminations or breakout siblings exist, else 1:1).
        $lanes = [];
        if (count($breakoutSiblings) > 0) {
            $laneNum = 1;
            foreach ($breakoutSiblings as $sib) {
                $ep = is_array($sib['connected_endpoint'] ?? null) ? $sib['connected_endpoint'] : null;
                $remote = self::formatEndpointSlash($ep);
                $lanes[] = [
                    'index' => $laneNum,
                    'slot' => 'B'.$laneNum,
                    'connected' => $remote !== '',
                    'endpoint' => $remote,
                    'local_sub' => (string) ($sib['name'] ?? ''),
                ];
                $laneNum++;
            }
        } else {
            // Standard 1:1 cable or Nautobot termination_b object/list.
            $termB = $localInterface['connected_endpoint'] ?? $cable['termination_b'] ?? null;
            if (is_array($termB) && isset($termB[0]) && is_array($termB[0])) {
                $laneNum = 1;
                foreach ($termB as $ep) {
                    $remote = self::formatEndpointSlash($ep);
                    $lanes[] = [
                        'index' => $laneNum,
                        'slot' => 'B'.$laneNum,
                        'connected' => $remote !== '',
                        'endpoint' => $remote,
                        'local_sub' => '',
                    ];
                    $laneNum++;
                }
            } else {
                $remote = self::formatEndpointSlash(is_array($termB) ? $termB : null);
                $lanes[] = [
                    'index' => 1,
                    'slot' => 'B1',
                    'connected' => $remote !== '',
                    'endpoint' => $remote,
                    'local_sub' => '',
                ];
            }
        }

        $totalLanes = count($lanes);
        $connectedLanes = count(array_filter($lanes, static fn (array $l): bool => $l['connected']));
        $isBreakout = $totalLanes > 1;
        $cableKind = $isBreakout ? ('1x'.$totalLanes.' Breakout') : '1:1 Direct';
        $ratioBadge = '1A → '.$totalLanes.'B';

        return [
            'id' => $cableId,
            'ui_url' => $baseUrl !== '' && $cableId !== '' ? $baseUrl.'/dcim/cables/'.$cableId.'/' : '',
            'type' => $typeLabel,
            'status' => $statusLabel,
            'status_color' => $statusColor,
            'label' => $label,
            'cable_kind' => $cableKind,
            'ratio_badge' => $ratioBadge,
            'is_breakout' => $isBreakout,
            'total_lanes' => $totalLanes,
            'connected_lanes' => $connectedLanes,
            'color' => $color,
            'length' => $lengthStr,
            'tags' => $tags,
            'side_a' => $sideALabel,
            'lanes' => $lanes,
            'trace_hops' => $traceHops,
        ];
    }

    /** @return array<string, mixed> */
    private function loadPortUncached(object $lnmsDevice, object $lnmsPort): array
    {
        $match = $this->matcher->find($lnmsDevice);
        if ($match['error'] !== null) {
            return ['configured' => true, 'found_device' => false, 'found_interface' => false, 'cable' => null, 'error' => $match['error']];
        }
        if ($match['device'] === null) {
            return ['configured' => true, 'found_device' => false, 'found_interface' => false, 'cable' => null, 'error' => null];
        }

        $baseUrl = $this->client->baseUrl();
        $nbDev = DeviceMatcher::normalizeDevice($match['device'], $baseUrl);
        $ifRes = $this->client->listEndpoint('/api/dcim/interfaces/', [
            'device_id' => $nbDev['id'],
            'depth' => 1,
            'limit' => 300,
        ]);

        $ifName = (string) ($lnmsPort->ifName ?? '');
        $ifDescr = (string) ($lnmsPort->ifDescr ?? '');
        $iface = self::matchInterface($ifRes['items'], $ifName, $ifDescr);
        if ($iface === null) {
            return [
                'configured' => true,
                'found_device' => true,
                'found_interface' => false,
                'device' => $nbDev,
                'cable' => null,
                'error' => null,
            ];
        }

        // Check for breakout sub-interfaces (e.g. Ethernet52/1..4 or child interfaces with parent_interface = iface.id).
        $ifaceId = (string) ($iface['id'] ?? '');
        $ifaceName = (string) ($iface['name'] ?? '');
        $breakoutSiblings = [];
        foreach ($ifRes['items'] as $cand) {
            $candId = (string) ($cand['id'] ?? '');
            $candName = (string) ($cand['name'] ?? '');
            $parentId = (string) ($cand['parent_interface']['id'] ?? '');
            if ($candId !== $ifaceId && ($parentId === $ifaceId || ($ifaceName !== '' && preg_match('/\A'.preg_quote($ifaceName, '/').'[\/:]\d+\z/', $candName)))) {
                $breakoutSiblings[] = $cand;
            }
        }

        $cableObj = is_array($iface['cable'] ?? null) ? $iface['cable'] : null;
        if ($cableObj === null && count($breakoutSiblings) > 0) {
            foreach ($breakoutSiblings as $sib) {
                if (is_array($sib['cable'] ?? null)) {
                    $cableObj = $sib['cable'];
                    break;
                }
            }
        }

        if ($cableObj === null) {
            return [
                'configured' => true,
                'found_device' => true,
                'found_interface' => true,
                'device' => $nbDev,
                'interface' => $iface,
                'cable' => null,
                'error' => null,
            ];
        }

        $cableUuid = (string) ($cableObj['id'] ?? '');
        if ($cableUuid !== '') {
            $fullCable = $this->client->get('/api/dcim/cables/'.$cableUuid.'/', ['depth' => 1]);
            if ($fullCable['ok'] && is_array($fullCable['data'])) {
                $cableObj = $fullCable['data'];
            }
        }

        $trace = $ifaceId !== '' ? $this->traceInterface($ifaceId) : ['ok' => false, 'hops' => []];
        $detail = self::normalizeCableDetail(
            $cableObj,
            $iface,
            $nbDev['name'],
            $baseUrl,
            $breakoutSiblings,
            $trace['hops'] ?? []
        );

        return [
            'configured' => true,
            'found_device' => true,
            'found_interface' => true,
            'device' => $nbDev,
            'interface' => $iface,
            'cable' => $detail,
            'error' => null,
        ];
    }

    private static function formatEndpointSlash(?array $ep): string
    {
        if ($ep === null) {
            return '';
        }
        $dev = (string) ($ep['device']['name'] ?? $ep['device']['display'] ?? $ep['circuit']['cid'] ?? '');
        $port = (string) ($ep['name'] ?? $ep['display'] ?? '');
        if ($dev !== '' && $port !== '' && $dev !== $port) {
            return $dev.' / '.$port;
        }

        return $port !== '' ? $port : $dev;
    }

    /**
     * Normalize Nautobot's 3-tuple trace array `[ [near_end, cable, far_end], ... ]`
     * into readable hop rows for the UI.
     *
     * @param array<int, mixed> $rawTrace
     * @return list<array{near:string,cable:string,far:string}>
     */
    public static function normalizeTrace(array $rawTrace): array
    {
        $hops = [];
        foreach ($rawTrace as $segment) {
            if (! is_array($segment) || count($segment) < 3) {
                continue;
            }
            $hops[] = [
                'near' => self::formatTraceEndpoint($segment[0]),
                'cable' => self::formatTraceCable($segment[1]),
                'far' => self::formatTraceEndpoint($segment[2]),
            ];
        }

        return $hops;
    }

    /**
     * Load fleet-level Nautobot overview metrics for Overview -> Plugins -> Nautobot.
     *
     * @return array<string, mixed>
     */
    public function fleetOverview(bool $refresh = false): array
    {
        if (! $this->client->isConfigured()) {
            return ['configured' => false, 'error' => null];
        }

        $ttl = (int) config('nautobot.cache_ttl', 60);
        $cacheKey = 'nautobot.fleet.overview';
        $loader = fn (): array => $this->loadFleetUncached();

        if ($ttl > 0 && ! $refresh && class_exists(Cache::class)) {
            try {
                return Cache::remember($cacheKey, $ttl, $loader);
            } catch (Throwable) {
                return $loader();
            }
        }

        return $loader();
    }

    /** @return array<string, mixed> */
    private function loadDeviceUncached(object $lnmsDevice): array
    {
        $match = $this->matcher->find($lnmsDevice);
        if ($match['error'] !== null) {
            return [
                'configured' => true,
                'found' => false,
                'error' => $match['error'],
                'baseUrl' => $this->client->baseUrl(),
            ];
        }
        if ($match['device'] === null) {
            return [
                'configured' => true,
                'found' => false,
                'error' => null,
                'baseUrl' => $this->client->baseUrl(),
            ];
        }

        $baseUrl = $this->client->baseUrl();
        $nb = DeviceMatcher::normalizeDevice($match['device'], $baseUrl);
        $deviceUuid = $nb['id'];

        $consolePorts = $this->fetchConsolePorts($deviceUuid);
        $circuits = config('nautobot.enable_circuits', true) ? $this->fetchCircuits($deviceUuid, $baseUrl) : ['enabled' => false, 'items' => [], 'maintenances' => []];
        $cables = config('nautobot.enable_cables', true) ? $this->fetchCabledInterfaces($deviceUuid, $baseUrl) : ['enabled' => false, 'items' => []];
        $goldenConfig = config('nautobot.enable_golden_config', true) ? $this->fetchGoldenConfig($deviceUuid, $baseUrl) : ['enabled' => false, 'installed' => false, 'items' => []];
        $lifecycle = config('nautobot.enable_lifecycle', true) ? $this->fetchLifecycle($nb, $baseUrl) : ['enabled' => false, 'installed' => false, 'hardware' => [], 'contracts' => [], 'cves' => []];
        $drift = DeviceMatcher::detectDrift($nb, $lnmsDevice);

        return [
            'configured' => true,
            'found' => true,
            'error' => null,
            'matchedBy' => $match['matched_by'],
            'baseUrl' => $baseUrl,
            'device' => $nb,
            'consolePorts' => $consolePorts,
            'circuits' => $circuits,
            'cables' => $cables,
            'goldenConfig' => $goldenConfig,
            'lifecycle' => $lifecycle,
            'drift' => $drift,
            'fetchedAt' => gmdate('Y-m-d H:i:s').' UTC',
        ];
    }

    /** @return list<array{name:string,peer:string,cable:string}> */
    private function fetchConsolePorts(string $deviceUuid): array
    {
        $res = $this->client->listEndpoint('/api/dcim/console-ports/', [
            'device_id' => $deviceUuid,
            'depth' => 1,
            'limit' => 20,
        ]);
        $out = [];
        foreach ($res['items'] as $cp) {
            $peer = is_array($cp['connected_endpoint'] ?? null) ? $cp['connected_endpoint'] : null;
            $peerLabel = '';
            if ($peer !== null) {
                $pDev = (string) ($peer['device']['name'] ?? $peer['device']['display'] ?? '');
                $pName = (string) ($peer['name'] ?? $peer['display'] ?? '');
                $peerLabel = trim($pDev !== '' ? $pDev.' : '.$pName : $pName);
            }
            $out[] = [
                'name' => (string) ($cp['name'] ?? 'console'),
                'peer' => $peerLabel,
                'cable' => (string) ($cp['cable']['label'] ?? $cp['cable']['display'] ?? ''),
            ];
        }

        return $out;
    }

    /** @return array{enabled:bool,items:list<array<string,mixed>>,maintenances:list<array<string,mixed>>} */
    private function fetchCircuits(string $deviceUuid, string $baseUrl): array
    {
        // Find interfaces connected to a circuit termination.
        $ifRes = $this->client->listEndpoint('/api/dcim/interfaces/', [
            'device_id' => $deviceUuid,
            'cabled' => 'true',
            'depth' => 1,
            'limit' => 200,
        ]);

        $circuits = [];
        $circuitIds = [];
        foreach ($ifRes['items'] as $iface) {
            $epType = strtolower((string) ($iface['connected_endpoint_type'] ?? ''));
            $ep = is_array($iface['connected_endpoint'] ?? null) ? $iface['connected_endpoint'] : null;
            if ($ep === null || ! str_contains($epType, 'circuit')) {
                continue;
            }
            $termId = (string) ($ep['id'] ?? '');
            $circuitObj = is_array($ep['circuit'] ?? null) ? $ep['circuit'] : null;
            $circuitUuid = (string) ($circuitObj['id'] ?? '');
            if ($circuitUuid === '' && $termId !== '') {
                $tRes = $this->client->get('/api/circuits/circuit-terminations/'.$termId.'/', ['depth' => 2]);
                if ($tRes['ok'] && is_array($tRes['data'])) {
                    $ep = $tRes['data'];
                    $circuitObj = is_array($ep['circuit'] ?? null) ? $ep['circuit'] : null;
                    $circuitUuid = (string) ($circuitObj['id'] ?? '');
                }
            } elseif ($circuitUuid !== '') {
                $cRes = $this->client->get('/api/circuits/circuits/'.$circuitUuid.'/', ['depth' => 1]);
                if ($cRes['ok'] && is_array($cRes['data'])) {
                    $circuitObj = $cRes['data'];
                }
            }

            if ($circuitObj === null) {
                continue;
            }
            $cid = (string) ($circuitObj['cid'] ?? $circuitObj['display'] ?? $circuitUuid);
            $provider = is_array($circuitObj['provider'] ?? null) ? $circuitObj['provider'] : [];
            $portSpeed = (int) ($ep['port_speed'] ?? 0);
            $commitRate = (int) ($circuitObj['commit_rate'] ?? 0);

            if ($circuitUuid !== '') {
                $circuitIds[] = $circuitUuid;
            }

            $circuits[] = [
                'id' => $circuitUuid,
                'cid' => $cid,
                'url' => $baseUrl !== '' && $circuitUuid !== '' ? $baseUrl.'/circuits/circuits/'.$circuitUuid.'/' : '',
                'interface' => (string) ($iface['name'] ?? ''),
                'term_side' => (string) ($ep['term_side'] ?? ''),
                'provider' => (string) ($provider['name'] ?? 'Unknown ISP'),
                'provider_account' => (string) ($provider['account'] ?? ''),
                'provider_noc' => trim((string) ($provider['noc_contact'] ?? '')),
                'provider_portal' => trim((string) ($provider['portal_url'] ?? '')),
                'type' => (string) ($circuitObj['circuit_type']['name'] ?? ''),
                'status' => (string) ($circuitObj['status']['name'] ?? $circuitObj['status']['label'] ?? ''),
                'commit_rate' => self::formatKbps($commitRate),
                'port_speed' => self::formatKbps($portSpeed),
                'description' => (string) ($circuitObj['description'] ?? ''),
            ];
        }

        // Optional: Nautobot Circuit Maintenance App.
        $maintenances = [];
        foreach (array_unique($circuitIds) as $cUuid) {
            $mRes = $this->client->listEndpoint('/api/plugins/circuit-maintenance/circuit-maintenance/', [
                'circuit' => $cUuid,
                'limit' => 10,
            ]);
            if (! $mRes['available']) {
                break;
            }
            foreach ($mRes['items'] as $m) {
                $maintenances[] = [
                    'name' => (string) ($m['name'] ?? ''),
                    'status' => (string) ($m['status'] ?? ''),
                    'start_time' => (string) ($m['start_time'] ?? ''),
                    'end_time' => (string) ($m['end_time'] ?? ''),
                    'description' => (string) ($m['description'] ?? ''),
                ];
            }
        }

        return ['enabled' => true, 'items' => $circuits, 'maintenances' => $maintenances];
    }

    /** @return array{enabled:bool,items:list<array<string,mixed>>} */
    private function fetchCabledInterfaces(string $deviceUuid, string $baseUrl): array
    {
        $res = $this->client->listEndpoint('/api/dcim/interfaces/', [
            'device_id' => $deviceUuid,
            'cabled' => 'true',
            'depth' => 1,
            'limit' => 200,
        ]);

        $items = [];
        foreach ($res['items'] as $iface) {
            $cable = is_array($iface['cable'] ?? null) ? $iface['cable'] : [];
            $ep = is_array($iface['connected_endpoint'] ?? null) ? $iface['connected_endpoint'] : null;
            $epType = (string) ($iface['connected_endpoint_type'] ?? '');
            $remote = '';
            if ($ep !== null) {
                $rDev = (string) ($ep['device']['name'] ?? $ep['circuit']['cid'] ?? '');
                $rPort = (string) ($ep['name'] ?? $ep['display'] ?? '');
                $remote = $rDev !== '' && $rPort !== '' && $rDev !== $rPort
                    ? $rDev.' : '.$rPort
                    : ($rPort !== '' ? $rPort : $rDev);
            }
            $len = $cable['length'] ?? null;
            $lenUnit = (string) ($cable['length_unit']['label'] ?? $cable['length_unit']['value'] ?? '');
            $items[] = [
                'id' => (string) ($iface['id'] ?? ''),
                'name' => (string) ($iface['name'] ?? ''),
                'type' => (string) ($iface['type']['label'] ?? $iface['type']['value'] ?? ''),
                'description' => (string) ($iface['description'] ?? ''),
                'cable_id' => (string) ($cable['id'] ?? ''),
                'cable_label' => (string) ($cable['label'] ?? $cable['display'] ?? ''),
                'cable_type' => (string) ($cable['type']['label'] ?? $cable['type']['value'] ?? ''),
                'cable_color' => (string) ($cable['color'] ?? ''),
                'cable_length' => $len !== null && $len !== '' ? trim($len.' '.$lenUnit) : '',
                'cable_status' => (string) ($cable['status']['name'] ?? $cable['status']['label'] ?? ''),
                'remote' => $remote,
                'remote_type' => $epType,
                'cable_url' => $baseUrl !== '' && ! empty($cable['id']) ? $baseUrl.'/dcim/cables/'.$cable['id'].'/' : '',
            ];
        }

        return ['enabled' => true, 'items' => $items];
    }

    /** @return array{enabled:bool,installed:bool,compliant:bool|null,summary:array{total:int,compliant:int,non_compliant:int},items:list<array<string,mixed>>,ui_url:string} */
    private function fetchGoldenConfig(string $deviceUuid, string $baseUrl): array
    {
        $res = $this->client->listEndpoint('/api/plugins/golden-config/config-compliance/', [
            'device_id' => $deviceUuid,
            'depth' => 1,
            'limit' => 100,
        ]);

        if (! $res['available']) {
            return [
                'enabled' => true,
                'installed' => false,
                'compliant' => null,
                'summary' => ['total' => 0, 'compliant' => 0, 'non_compliant' => 0],
                'items' => [],
                'ui_url' => '',
            ];
        }

        $items = [];
        $okCount = 0;
        $failCount = 0;
        foreach ($res['items'] as $row) {
            $isCompliant = (bool) ($row['compliance'] ?? false);
            if ($isCompliant) {
                $okCount++;
            } else {
                $failCount++;
            }
            $items[] = [
                'feature' => (string) ($row['rule']['feature']['name'] ?? $row['rule']['display'] ?? 'Rule'),
                'rule' => (string) ($row['rule']['name'] ?? ''),
                'compliant' => $isCompliant,
                'missing' => (string) ($row['missing'] ?? ''),
                'extra' => (string) ($row['extra'] ?? ''),
                'actual' => (string) ($row['actual'] ?? ''),
                'intended' => (string) ($row['intended'] ?? ''),
                'updated' => (string) ($row['last_updated'] ?? $row['created'] ?? ''),
            ];
        }

        $total = count($items);

        return [
            'enabled' => true,
            'installed' => true,
            'compliant' => $total > 0 ? ($failCount === 0) : null,
            'summary' => ['total' => $total, 'compliant' => $okCount, 'non_compliant' => $failCount],
            'items' => $items,
            'ui_url' => $baseUrl !== '' ? $baseUrl.'/plugins/golden-config/config-compliance/overview/?device_id='.$deviceUuid : '',
        ];
    }

    /** @return array{enabled:bool,installed:bool,hardware:list<array<string,mixed>>,contracts:list<array<string,mixed>>,cves:list<array<string,mixed>>} */
    private function fetchLifecycle(array $nbDevice, string $baseUrl): array
    {
        $installed = false;
        $hardware = [];
        $contracts = [];
        $cves = [];

        // 1. Hardware EoS / EoL notices for this device_type.
        if (! empty($nbDevice['device_type_id'])) {
            $hwRes = $this->client->listEndpoint('/api/plugins/nautobot-device-lifecycle-mgmt/hardware/', [
                'device_type' => $nbDevice['device_type_id'],
                'limit' => 10,
            ]);
            if ($hwRes['available']) {
                $installed = true;
                foreach ($hwRes['items'] as $hw) {
                    $hardware[] = [
                        'end_of_sale' => (string) ($hw['end_of_sale'] ?? ''),
                        'end_of_support' => (string) ($hw['end_of_support'] ?? ''),
                        'end_of_sw_releases' => (string) ($hw['end_of_sw_releases'] ?? ''),
                        'end_of_security_patches' => (string) ($hw['end_of_security_patches'] ?? ''),
                        'expired' => (bool) ($hw['expired'] ?? self::isDatePast((string) ($hw['end_of_support'] ?? ''))),
                        'notice_url' => (string) ($hw['documentation_url'] ?? ''),
                    ];
                }
            }
        }

        // 2. Support contracts covering this device.
        $cRes = $this->client->listEndpoint('/api/plugins/nautobot-device-lifecycle-mgmt/contract/', [
            'device' => $nbDevice['id'],
            'depth' => 1,
            'limit' => 10,
        ]);
        if ($cRes['available']) {
            $installed = true;
            foreach ($cRes['items'] as $c) {
                $contracts[] = [
                    'name' => (string) ($c['name'] ?? ''),
                    'provider' => (string) ($c['provider']['name'] ?? ''),
                    'number' => (string) ($c['number'] ?? ''),
                    'start' => (string) ($c['start'] ?? ''),
                    'end' => (string) ($c['end'] ?? ''),
                    'expired' => (bool) ($c['expired'] ?? self::isDatePast((string) ($c['end'] ?? ''))),
                    'url' => $baseUrl !== '' && ! empty($c['id']) ? $baseUrl.'/plugins/nautobot-device-lifecycle-mgmt/contract/'.$c['id'].'/' : '',
                ];
            }
        }

        // 3. CVE advisories affecting this device's software version.
        if (! empty($nbDevice['software_version_id'])) {
            $cveRes = $this->client->listEndpoint('/api/plugins/nautobot-device-lifecycle-mgmt/cve/', [
                'affected_softwares' => $nbDevice['software_version_id'],
                'limit' => 25,
            ]);
            if ($cveRes['available']) {
                $installed = true;
                foreach ($cveRes['items'] as $cve) {
                    $cves[] = [
                        'name' => (string) ($cve['name'] ?? ''),
                        'severity' => (string) ($cve['severity'] ?? 'Unknown'),
                        'cvss' => (string) ($cve['cvss'] ?? $cve['cvss_v3'] ?? ''),
                        'published_date' => (string) ($cve['published_date'] ?? ''),
                        'link' => (string) ($cve['link'] ?? ''),
                    ];
                }
            }
        }

        return [
            'enabled' => true,
            'installed' => $installed,
            'hardware' => $hardware,
            'contracts' => $contracts,
            'cves' => $cves,
        ];
    }

    /** @return array<string, mixed> */
    private function loadFleetUncached(): array
    {
        $statusRes = $this->client->get('/api/status/');
        if (! $statusRes['ok']) {
            return [
                'configured' => true,
                'connected' => false,
                'error' => $statusRes['error'] ?? 'Unable to reach Nautobot',
                'baseUrl' => $this->client->baseUrl(),
            ];
        }

        $statusData = is_array($statusRes['data']) ? $statusRes['data'] : [];
        $nbVersion = (string) ($statusData['nautobot-version'] ?? '2.x');
        $apps = is_array($statusData['installed_apps'] ?? null) ? $statusData['installed_apps'] : [];

        $devicesRes = $this->client->listEndpoint('/api/dcim/devices/', ['depth' => 1, 'limit' => 100]);
        $circuitsRes = $this->client->listEndpoint('/api/circuits/circuits/', ['depth' => 1, 'limit' => 50]);
        $gcNonCompliant = $this->client->listEndpoint('/api/plugins/golden-config/config-compliance/', ['compliance' => 'false', 'depth' => 1, 'limit' => 50]);
        $hwNotices = $this->client->listEndpoint('/api/plugins/nautobot-device-lifecycle-mgmt/hardware/', ['depth' => 1, 'limit' => 50]);
        $maintenances = $this->client->listEndpoint('/api/plugins/circuit-maintenance/circuit-maintenance/', ['limit' => 25]);

        $nonActiveDevices = [];
        foreach ($devicesRes['items'] as $d) {
            $st = (string) ($d['status']['name'] ?? $d['status']['label'] ?? '');
            if ($st !== '' && strcasecmp($st, 'Active') !== 0) {
                $nonActiveDevices[] = DeviceMatcher::normalizeDevice($d, $this->client->baseUrl());
            }
        }

        return [
            'configured' => true,
            'connected' => true,
            'error' => null,
            'baseUrl' => $this->client->baseUrl(),
            'version' => $nbVersion,
            'installedApps' => $apps,
            'counts' => [
                'devices' => $devicesRes['count'],
                'circuits' => $circuitsRes['count'],
                'non_active' => count($nonActiveDevices),
                'gc_non_compliant' => $gcNonCompliant['available'] ? $gcNonCompliant['count'] : null,
                'hw_notices' => $hwNotices['available'] ? $hwNotices['count'] : null,
                'maintenances' => $maintenances['available'] ? $maintenances['count'] : null,
            ],
            'nonActiveDevices' => array_slice($nonActiveDevices, 0, 25),
            'circuits' => array_slice($circuitsRes['items'], 0, 25),
            'gcNonCompliant' => $gcNonCompliant['items'],
            'hwNotices' => $hwNotices['items'],
            'maintenances' => $maintenances['items'],
            'fetchedAt' => gmdate('Y-m-d H:i:s').' UTC',
        ];
    }

    public static function formatKbps(int $kbps): string
    {
        if ($kbps <= 0) {
            return '';
        }
        if ($kbps >= 1_000_000) {
            return round($kbps / 1_000_000, 2).' Gbps';
        }
        if ($kbps >= 1_000) {
            return round($kbps / 1_000, 1).' Mbps';
        }

        return $kbps.' Kbps';
    }

    public static function isDatePast(string $isoDate): bool
    {
        if (trim($isoDate) === '') {
            return false;
        }
        $ts = strtotime($isoDate);

        return $ts !== false && $ts < time();
    }

    private static function formatTraceEndpoint(mixed $ep): string
    {
        if (! is_array($ep)) {
            return '—';
        }
        // Nautobot 2.x may wrap endpoint in a single-element list.
        if (isset($ep[0]) && is_array($ep[0])) {
            $ep = $ep[0];
        }
        $dev = (string) ($ep['device']['name'] ?? $ep['device']['display'] ?? $ep['circuit']['cid'] ?? '');
        $port = (string) ($ep['name'] ?? $ep['display'] ?? '');
        if ($dev !== '' && $port !== '' && $dev !== $port) {
            return $dev.' : '.$port;
        }

        return $port !== '' ? $port : ($dev !== '' ? $dev : '—');
    }

    private static function formatTraceCable(mixed $cable): string
    {
        if (! is_array($cable)) {
            return 'direct';
        }
        $label = (string) ($cable['label'] ?? $cable['display'] ?? '');
        $type = (string) ($cable['type']['label'] ?? $cable['type']['value'] ?? '');

        return trim($label !== '' ? ($type !== '' ? $label.' ('.$type.')' : $label) : ($type !== '' ? $type : 'Cable'));
    }
}
