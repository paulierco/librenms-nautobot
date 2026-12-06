<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Services;

/**
 * Resolves a LibreNMS Device to its matching Nautobot 2.x/3.x Device record
 * and normalizes physical/operational fields + Intent-vs-Live drift checks.
 */
final class DeviceMatcher
{
    public function __construct(private readonly NautobotClient $client)
    {
    }

    /**
     * Find the matching Nautobot device record (depth=1) for a LibreNMS Device.
     *
     * @return array{device:array<string,mixed>|null,matched_by:string|null,error:string|null}
     */
    public function find(object $device): array
    {
        $map = self::parseMap((string) SettingsStore::get('device_map', '{}'));
        $idKey = (string) ($device->device_id ?? '');
        $hostname = trim((string) ($device->hostname ?? ''));
        $sysName = trim((string) ($device->sysName ?? ''));
        $ip = self::extractIp($device);

        // 1. Explicit NAUTOBOT_DEVICE_MAP override (UUID or exact device name).
        $override = $map[$idKey] ?? ($hostname !== '' ? ($map[$hostname] ?? null) : null);
        if (is_string($override) && trim($override) !== '') {
            $ov = trim($override);
            if (self::isUuid($ov)) {
                $res = $this->client->get('/api/dcim/devices/'.$ov.'/', ['depth' => 1]);
                if ($res['ok'] && is_array($res['data']) && isset($res['data']['id'])) {
                    return ['device' => $res['data'], 'matched_by' => 'device map (UUID)', 'error' => null];
                }
            } else {
                $hit = $this->findByQuery(['name' => $ov, 'depth' => 1, 'limit' => 1]);
                if ($hit['error'] !== null) {
                    return ['device' => null, 'matched_by' => null, 'error' => $hit['error']];
                }
                if ($hit['device'] !== null) {
                    return ['device' => $hit['device'], 'matched_by' => 'device map', 'error' => null];
                }
            }
        }

        // 2. Exact hostname match (when hostname is not an IP).
        if ($hostname !== '' && filter_var($hostname, FILTER_VALIDATE_IP) === false) {
            $hit = $this->findByQuery(['name' => $hostname, 'depth' => 1, 'limit' => 1]);
            if ($hit['error'] !== null) {
                return ['device' => null, 'matched_by' => null, 'error' => $hit['error']];
            }
            if ($hit['device'] !== null) {
                return ['device' => $hit['device'], 'matched_by' => 'hostname', 'error' => null];
            }

            // 3. Short hostname (strip domain suffix, e.g. switch0-7.bocsig -> switch0-7).
            if (str_contains($hostname, '.')) {
                $short = explode('.', $hostname, 2)[0];
                if ($short !== '') {
                    $hitShort = $this->findByQuery(['name' => $short, 'depth' => 1, 'limit' => 1]);
                    if ($hitShort['device'] !== null) {
                        return ['device' => $hitShort['device'], 'matched_by' => 'short hostname', 'error' => null];
                    }
                }
            }
        }

        // 4. SNMP sysName match.
        if ($sysName !== '' && $sysName !== $hostname) {
            $hitSys = $this->findByQuery(['name' => $sysName, 'depth' => 1, 'limit' => 1]);
            if ($hitSys['device'] !== null) {
                return ['device' => $hitSys['device'], 'matched_by' => 'sysName', 'error' => null];
            }
            if (str_contains($sysName, '.')) {
                $shortSys = explode('.', $sysName, 2)[0];
                if ($shortSys !== '') {
                    $hitShortSys = $this->findByQuery(['name' => $shortSys, 'depth' => 1, 'limit' => 1]);
                    if ($hitShortSys['device'] !== null) {
                        return ['device' => $hitShortSys['device'], 'matched_by' => 'short sysName', 'error' => null];
                    }
                }
            }
        }

        // 5. Fallback: primary IP search.
        if ($ip !== null && $ip !== '') {
            // Nautobot 3 does not include IP addresses in the device `q` search.
            // Resolve the IPAM object first, then query devices carrying that IP.
            $ipRes = $this->client->listEndpoint('/api/ipam/ip-addresses/', [
                'address' => $ip,
                'limit' => 5,
            ]);
            foreach ($ipRes['items'] as $ipObj) {
                $ipId = (string) ($ipObj['id'] ?? '');
                if ($ipId === '') {
                    continue;
                }
                $hitIp = $this->findByQuery(['ip_addresses' => $ipId, 'depth' => 1, 'limit' => 5]);
                if ($hitIp['device'] !== null) {
                    return ['device' => $hitIp['device'], 'matched_by' => 'IP address', 'error' => null];
                }
            }

            // Nautobot 2 fallback.
            $hitIp = $this->findByQuery(['q' => $ip, 'depth' => 1, 'limit' => 5]);
            if ($hitIp['device'] !== null) {
                return ['device' => $hitIp['device'], 'matched_by' => 'IP address', 'error' => null];
            }
        }

        return ['device' => null, 'matched_by' => null, 'error' => null];
    }

    /**
     * Normalize a Nautobot 2.x/3.x device payload into clean view fields.
     *
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    public static function normalizeDevice(array $raw, string $baseUrl): array
    {
        $id = (string) ($raw['id'] ?? '');
        $primaryIp = (string) ($raw['primary_ip4']['address'] ?? $raw['primary_ip']['address'] ?? '');
        $primaryIpClean = str_contains($primaryIp, '/') ? explode('/', $primaryIp, 2)[0] : $primaryIp;

        $tags = [];
        foreach (is_array($raw['tags'] ?? null) ? $raw['tags'] : [] as $t) {
            if (is_array($t) && ! empty($t['name'])) {
                $tags[] = [
                    'name' => (string) $t['name'],
                    'color' => (string) ($t['color'] ?? '6c757d'),
                ];
            }
        }

        $customFields = [];
        foreach (is_array($raw['custom_fields'] ?? null) ? $raw['custom_fields'] : [] as $k => $v) {
            if ($v !== null && $v !== '' && $v !== []) {
                $customFields[(string) $k] = is_scalar($v) ? (string) $v : (string) json_encode($v, JSON_UNESCAPED_SLASHES);
            }
        }

        $rack = is_array($raw['rack'] ?? null) ? $raw['rack'] : null;
        $location = is_array($raw['location'] ?? null) ? $raw['location'] : null;
        $deviceType = is_array($raw['device_type'] ?? null) ? $raw['device_type'] : null;
        $vc = is_array($raw['virtual_chassis'] ?? null) ? $raw['virtual_chassis'] : null;

        return [
            'id' => $id,
            'name' => (string) ($raw['name'] ?? ''),
            'ui_url' => $baseUrl !== '' && $id !== '' ? $baseUrl.'/dcim/devices/'.$id.'/' : '',
            'status' => (string) ($raw['status']['name'] ?? $raw['status']['label'] ?? 'Unknown'),
            'status_color' => (string) ($raw['status']['color'] ?? '6c757d'),
            'role' => (string) ($raw['role']['name'] ?? ''),
            'location' => (string) ($location['display'] ?? $location['name'] ?? ''),
            'location_id' => (string) ($location['id'] ?? ''),
            'location_url' => $baseUrl !== '' && ! empty($location['id']) ? $baseUrl.'/dcim/locations/'.$location['id'].'/' : '',
            'rack' => (string) ($rack['display'] ?? $rack['name'] ?? ''),
            'rack_id' => (string) ($rack['id'] ?? ''),
            'rack_url' => $baseUrl !== '' && ! empty($rack['id']) ? $baseUrl.'/dcim/racks/'.$rack['id'].'/' : '',
            'rack_u_height' => (int) ($rack['u_height'] ?? 42),
            'position' => isset($raw['position']) && $raw['position'] !== null && $raw['position'] !== '' ? 'U'.$raw['position'] : '',
            'position_num' => isset($raw['position']) && is_numeric($raw['position']) ? (int) $raw['position'] : null,
            'u_height' => max(1, (int) ($deviceType['u_height'] ?? 1)),
            'face' => (string) ($raw['face']['label'] ?? $raw['face']['value'] ?? ''),
            'manufacturer' => (string) ($deviceType['manufacturer']['name'] ?? ''),
            'model' => (string) ($deviceType['model'] ?? $deviceType['display'] ?? ''),
            'device_type_id' => (string) ($deviceType['id'] ?? ''),
            'platform' => (string) ($raw['platform']['name'] ?? ''),
            'software_version' => (string) ($raw['software_version']['version'] ?? $raw['software_version']['display'] ?? ''),
            'software_version_id' => (string) ($raw['software_version']['id'] ?? ''),
            'tenant' => (string) ($raw['tenant']['name'] ?? ''),
            'tenant_id' => (string) ($raw['tenant']['id'] ?? ''),
            'virtual_chassis_id' => (string) ($vc['id'] ?? ''),
            'virtual_chassis_name' => (string) ($vc['name'] ?? ''),
            'serial' => (string) ($raw['serial'] ?? ''),
            'asset_tag' => (string) ($raw['asset_tag'] ?? ''),
            'primary_ip' => $primaryIp,
            'primary_ip_clean' => $primaryIpClean,
            'comments' => trim((string) ($raw['comments'] ?? '')),
            'tags' => $tags,
            'custom_fields' => $customFields,
        ];
    }

    /**
     * Compare Nautobot Source-of-Truth fields against LibreNMS live polled fields.
     *
     * @param array<string, mixed> $nbDevice
     * @return list<array{field:string,nautobot:string,librenms:string,severity:string}>
     */
    public static function detectDrift(array $nbDevice, object $lnmsDevice): array
    {
        $drifts = [];

        $nbStatus = strtolower((string) ($nbDevice['status'] ?? ''));
        $lnmsUp = (bool) ($lnmsDevice->status ?? true);
        if ($nbStatus !== '' && $nbStatus !== 'active' && $lnmsUp) {
            $drifts[] = [
                'field' => 'Operational Status',
                'nautobot' => (string) $nbDevice['status'],
                'librenms' => 'Up / Polled',
                'severity' => 'warning',
            ];
        }

        $nbSerial = trim((string) ($nbDevice['serial'] ?? ''));
        $lnmsSerial = trim((string) ($lnmsDevice->serial ?? ''));
        if ($nbSerial !== '' && $lnmsSerial !== '' && strcasecmp($nbSerial, $lnmsSerial) !== 0) {
            $drifts[] = [
                'field' => 'Serial Number',
                'nautobot' => $nbSerial,
                'librenms' => $lnmsSerial,
                'severity' => 'danger',
            ];
        }

        $nbIp = trim((string) ($nbDevice['primary_ip_clean'] ?? ''));
        $lnmsIp = self::extractIp($lnmsDevice) ?? '';
        if ($nbIp !== '' && $lnmsIp !== '' && $nbIp !== $lnmsIp) {
            $drifts[] = [
                'field' => 'Primary Management IP',
                'nautobot' => $nbIp,
                'librenms' => $lnmsIp,
                'severity' => 'warning',
            ];
        }

        $nbSw = trim((string) ($nbDevice['software_version'] ?? ''));
        $lnmsVer = trim((string) ($lnmsDevice->version ?? ''));
        if ($nbSw !== '' && $lnmsVer !== '' && ! str_contains(strtolower($lnmsVer), strtolower($nbSw))) {
            $drifts[] = [
                'field' => 'Software Version',
                'nautobot' => $nbSw,
                'librenms' => $lnmsVer,
                'severity' => 'info',
            ];
        }

        return $drifts;
    }

    public static function extractIp(object $device): ?string
    {
        $raw = $device->ip ?? null;
        if (is_string($raw) && $raw !== '') {
            if (filter_var($raw, FILTER_VALIDATE_IP) !== false) {
                return $raw;
            }
            if (strlen($raw) === 4 || strlen($raw) === 16) {
                $decoded = @inet_ntop($raw);
                if (is_string($decoded) && filter_var($decoded, FILTER_VALIDATE_IP) !== false) {
                    return $decoded;
                }
            }
        }
        $host = trim((string) ($device->hostname ?? ''));

        return filter_var($host, FILTER_VALIDATE_IP) !== false ? $host : null;
    }

    public static function isUuid(string $value): bool
    {
        return (bool) preg_match('/\A[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}\z/i', $value);
    }

    /** @return array<string, mixed> */
    public static function parseMap(string $json): array
    {
        if (trim($json) === '') {
            return [];
        }
        $decoded = json_decode($json, true);

        return is_array($decoded) ? $decoded : [];
    }

    /** @return array{device:array<string,mixed>|null,error:string|null} */
    private function findByQuery(array $query): array
    {
        $res = $this->client->listEndpoint('/api/dcim/devices/', $query);
        if ($res['error'] !== null) {
            return ['device' => null, 'error' => $res['error']];
        }

        return ['device' => $res['items'][0] ?? null, 'error' => null];
    }
}
