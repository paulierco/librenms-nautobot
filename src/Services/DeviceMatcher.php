<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Services;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Resolves a LibreNMS Device to its matching Nautobot 2.x/3.x Device record
 * and normalizes physical/operational fields + Intent-vs-Live drift checks.
 */
final class DeviceMatcher
{
    /** @var array{raw:string,matrix:array<string,string>}|null */
    private static ?array $statusMatrixMemo = null;

    public function __construct(private readonly NautobotClient $client)
    {
    }

    /**
     * Find the matching Nautobot device record (depth=1) for a LibreNMS Device,
     * with ambiguity detection, serial/IP/location disambiguation, confidence levels,
     * and persistent UUID binding support.
     *
     * @return array{
     *   device:array<string,mixed>|null,
     *   matched_by:string|null,
     *   confidence:string,
     *   confidence_reason:string,
     *   write_safe:bool,
     *   pinned:bool,
     *   ambiguous:bool,
     *   candidates:list<array<string,string>>,
     *   error:string|null
     * }
     */
    public function find(object $device, ?string $pinnedUuidOverride = null): array
    {
        $map = self::parseMap((string) SettingsStore::get('device_map', '{}'));
        $idKey = (string) ($device->device_id ?? '');
        $hostname = trim((string) ($device->hostname ?? ''));
        $sysName = trim((string) ($device->sysName ?? ''));
        $ip = self::extractIp($device);

        // 0. Persistent LibreNMS device_id -> Nautobot UUID binding (highest confidence).
        // CRITICAL: If a pinned UUID returns HTTP 404 (deleted in Nautobot), NEVER silently fall back
        // to another device with the same hostname! Mark as `broken_binding` and surface unconfirmed
        // replacement candidates for explicit admin reconciliation.
        $pinnedUuid = $pinnedUuidOverride !== null
            ? trim($pinnedUuidOverride)
            : ($idKey !== '' ? SettingsStore::getDeviceBinding($idKey) : null);
        if ($pinnedUuid !== null && self::isUuid($pinnedUuid)) {
            $res = $this->client->get('/api/dcim/devices/'.$pinnedUuid.'/', ['depth' => 1]);
            if ($res['ok'] && is_array($res['data']) && isset($res['data']['id'])) {
                $lnmsSerial = trim((string) ($device->serial ?? ''));
                $nbSerial = trim((string) ($res['data']['serial'] ?? ''));
                $serialChanged = $lnmsSerial !== '' && $nbSerial !== '' && strcasecmp($lnmsSerial, $nbSerial) !== 0;

                return [
                    'device' => $res['data'],
                    'matched_by' => 'pinned UUID binding',
                    'confidence' => 'exact',
                    'confidence_reason' => $serialChanged
                        ? "Pinned Nautobot UUID verified, but hardware serial changed (Nautobot: {$nbSerial} → LibreNMS: {$lnmsSerial}). Start replacement workflow."
                        : 'Explicitly bound to this Nautobot UUID.',
                    'binding_state' => $serialChanged ? 'replacement_suspected' : 'verified_binding',
                    'broken_binding' => false,
                    'broken_uuid' => null,
                    'write_safe' => true,
                    'pinned' => true,
                    'ambiguous' => false,
                    'candidates' => [],
                    'error' => null,
                    'error_type' => 'none',
                ];
            }
            if ($res['status'] === 404) {
                $suggested = $this->collectReplacementCandidates($device, $hostname, $sysName, $ip);

                return [
                    'device' => null,
                    'matched_by' => 'broken pinned UUID binding',
                    'confidence' => 'broken',
                    'confidence_reason' => "Pinned Nautobot UUID ({$pinnedUuid}) was deleted or no longer exists (HTTP 404). Automatic fallback is blocked until an administrator reconciles or unbinds this device.",
                    'binding_state' => 'broken_binding',
                    'broken_binding' => true,
                    'broken_uuid' => $pinnedUuid,
                    'write_safe' => false,
                    'pinned' => true,
                    'ambiguous' => false,
                    'candidates' => $suggested,
                    'error' => null,
                    'error_type' => 'broken_binding',
                ];
            }

            return self::errorResult(
                $res['error'] ?? 'Failed to fetch pinned Nautobot device',
                NautobotClient::classifyHttpError((int) $res['status'], $res['error'] ?? null)
            );
        }

        // 1. Explicit NAUTOBOT_DEVICE_MAP override (UUID or exact device name).
        $override = $map[$idKey] ?? ($hostname !== '' ? ($map[$hostname] ?? null) : null);
        if (is_string($override) && trim($override) !== '') {
            $ov = trim($override);
            if (self::isUuid($ov)) {
                $res = $this->client->get('/api/dcim/devices/'.$ov.'/', ['depth' => 1]);
                if ($res['ok'] && is_array($res['data']) && isset($res['data']['id'])) {
                    return [
                        'device' => $res['data'],
                        'matched_by' => 'device map (UUID)',
                        'confidence' => 'exact',
                        'confidence_reason' => 'Matched via explicit device map UUID.',
                        'binding_state' => 'verified_binding',
                        'broken_binding' => false,
                        'broken_uuid' => null,
                        'write_safe' => true,
                        'pinned' => false,
                        'ambiguous' => false,
                        'candidates' => [],
                        'error' => null,
                        'error_type' => 'none',
                    ];
                }
                if ($res['status'] === 404) {
                    $suggested = $this->collectReplacementCandidates($device, $hostname, $sysName, $ip);

                    return [
                        'device' => null,
                        'matched_by' => 'broken device map UUID',
                        'confidence' => 'broken',
                        'confidence_reason' => "Explicit NAUTOBOT_DEVICE_MAP UUID ({$ov}) returned HTTP 404. Automatic fallback is blocked until reconciled.",
                        'binding_state' => 'broken_binding',
                        'broken_binding' => true,
                        'broken_uuid' => $ov,
                        'write_safe' => false,
                        'pinned' => false,
                        'ambiguous' => false,
                        'candidates' => $suggested,
                        'error' => null,
                        'error_type' => 'broken_binding',
                    ];
                }

                return self::errorResult(
                    $res['error'] ?? 'Failed to fetch mapped Nautobot device',
                    NautobotClient::classifyHttpError((int) $res['status'], $res['error'] ?? null)
                );
            } else {
                $hit = $this->findCandidates(['name' => $ov, 'depth' => 1, 'limit' => 10]);
                if ($hit['error'] !== null) {
                    return self::errorResult($hit['error'], $hit['error_type']);
                }
                if (count($hit['items']) > 0) {
                    return self::evaluateCandidates($hit['items'], $device, 'device map', $this->client->baseUrl(), true);
                }
            }
        }

        // 2. Exact hostname match (when hostname is not an IP).
        if ($hostname !== '' && filter_var($hostname, FILTER_VALIDATE_IP) === false) {
            $hit = $this->findCandidates(['name' => $hostname, 'depth' => 1, 'limit' => 10]);
            if ($hit['error'] !== null) {
                return self::errorResult($hit['error'], $hit['error_type']);
            }
            if (count($hit['items']) > 0) {
                return self::evaluateCandidates($hit['items'], $device, 'hostname', $this->client->baseUrl(), true);
            }

            // 3. Short hostname (strip domain suffix, e.g. switch0-7.bocsig -> switch0-7).
            if (str_contains($hostname, '.')) {
                $short = explode('.', $hostname, 2)[0];
                if ($short !== '') {
                    $hitShort = $this->findCandidates(['name' => $short, 'depth' => 1, 'limit' => 10]);
                    if ($hitShort['error'] !== null) {
                        return self::errorResult($hitShort['error'], $hitShort['error_type']);
                    }
                    if (count($hitShort['items']) > 0) {
                        return self::evaluateCandidates($hitShort['items'], $device, 'short hostname', $this->client->baseUrl(), false);
                    }
                }
            }
        }

        // 4. SNMP sysName match (propagate API errors — never silently fall through to Not Found).
        if ($sysName !== '' && $sysName !== $hostname) {
            $hitSys = $this->findCandidates(['name' => $sysName, 'depth' => 1, 'limit' => 10]);
            if ($hitSys['error'] !== null) {
                return self::errorResult($hitSys['error'], $hitSys['error_type']);
            }
            if (count($hitSys['items']) > 0) {
                return self::evaluateCandidates($hitSys['items'], $device, 'sysName', $this->client->baseUrl(), false);
            }
            if (str_contains($sysName, '.')) {
                $shortSys = explode('.', $sysName, 2)[0];
                if ($shortSys !== '') {
                    $hitShortSys = $this->findCandidates(['name' => $shortSys, 'depth' => 1, 'limit' => 10]);
                    if ($hitShortSys['error'] !== null) {
                        return self::errorResult($hitShortSys['error'], $hitShortSys['error_type']);
                    }
                    if (count($hitShortSys['items']) > 0) {
                        return self::evaluateCandidates($hitShortSys['items'], $device, 'short sysName', $this->client->baseUrl(), false);
                    }
                }
            }
        }

        // 5. Fallback: primary IP search via the active Nautobot v2/v3 adapter (validates primary IPv4/IPv6, ignores secondary/VRRP IPs, detects overlapping namespaces).
        if ($ip !== null && $ip !== '') {
            $canonIp = self::canonicalizeIp($ip);
            $adapter = $this->client->adapter();
            $spec = $adapter->ipLookupSpec($ip);
            $ipCandidates = [];
            $seenIds = [];
            $namespaces = [];
            $sharedVipRole = false;
            if ($adapter->majorVersion() === 2) {
                $devRes = $this->client->listEndpoint($spec['endpoint'], $spec['query']);
                if ($devRes['error'] !== null) {
                    return self::errorResult($devRes['error'], $devRes['error_type']);
                }
                foreach ($devRes['items'] as $cand) {
                    $cid = (string) ($cand['id'] ?? '');
                    if ($cid !== '' && ! isset($seenIds[$cid]) && self::hasMatchingPrimaryIp($cand, $canonIp)) {
                        $seenIds[$cid] = true;
                        $ipCandidates[] = $cand;
                    }
                }
            } else {
                $ipRes = $this->client->listEndpoint($spec['endpoint'], array_merge($spec['query'], [
                    'depth' => 1,
                    'limit' => 20,
                ]));
                if ($ipRes['error'] !== null) {
                    return self::errorResult($ipRes['error'], $ipRes['error_type']);
                }
                foreach ($ipRes['items'] as $ipObj) {
                    $ipId = (string) ($ipObj['id'] ?? '');
                    if ($ipId === '') {
                        continue;
                    }
                    $nsName = trim((string) ($ipObj['namespace']['name'] ?? $ipObj['parent']['namespace']['name'] ?? ''));
                    if ($nsName !== '') {
                        $namespaces[$nsName] = true;
                    }
                    $ipRole = strtolower(trim((string) ($ipObj['role']['name'] ?? $ipObj['role']['slug'] ?? '')));
                    if (in_array($ipRole, ['vrrp', 'hsrp', 'glbp', 'carp', 'vip', 'anycast', 'secondary'], true)) {
                        $sharedVipRole = true;
                    }
                    $hitIp = $this->findCandidates(['ip_addresses' => $ipId, 'depth' => 1, 'limit' => 10]);
                    if ($hitIp['error'] !== null) {
                        return self::errorResult($hitIp['error'], $hitIp['error_type']);
                    }
                    foreach ($hitIp['items'] as $cand) {
                        $cid = (string) ($cand['id'] ?? '');
                        if ($cid !== '' && ! isset($seenIds[$cid]) && self::hasMatchingPrimaryIp($cand, $canonIp)) {
                            $seenIds[$cid] = true;
                            if ($nsName !== '' && empty($cand['_matched_namespace'])) {
                                $cand['_matched_namespace'] = $nsName;
                            }
                            $ipCandidates[] = $cand;
                        }
                    }
                }
            }
            if (count($ipCandidates) > 0) {
                $multiNamespace = count($namespaces) > 1;
                $res = self::evaluateCandidates($ipCandidates, $device, 'primary IP', $this->client->baseUrl(), ! $sharedVipRole && ! $multiNamespace);
                if ($res['device'] !== null && ($sharedVipRole || $multiNamespace) && $res['write_safe'] && ! str_contains($res['confidence_reason'], 'serial')) {
                    $res['confidence'] = 'medium';
                    $res['write_safe'] = false;
                    $res['confidence_reason'] = $sharedVipRole
                        ? 'Matched IP has a shared/VIP role (VRRP/HSRP/VIP). Pin device binding to enable writes.'
                        : 'IP address exists in multiple Nautobot namespaces ('.implode(', ', array_keys($namespaces)).'). Pin device binding to enable writes.';
                }

                return $res;
            }

            // Nautobot 2 fallback (still validates primary IPv4/IPv6 strictly and propagates errors).
            $hitIp = $this->findCandidates(['q' => $ip, 'depth' => 1, 'limit' => 10]);
            if ($hitIp['error'] !== null) {
                return self::errorResult($hitIp['error'], $hitIp['error_type']);
            }
            $v2Primary = array_values(array_filter(
                $hitIp['items'],
                static fn (array $cand): bool => self::hasMatchingPrimaryIp($cand, $canonIp)
            ));
            if (count($v2Primary) > 0) {
                return self::evaluateCandidates($v2Primary, $device, 'primary IP', $this->client->baseUrl(), true);
            }
        }

        return [
            'device' => null,
            'matched_by' => null,
            'confidence' => 'none',
            'confidence_reason' => 'No matching device found in Nautobot.',
            'binding_state' => 'missing_binding',
            'broken_binding' => false,
            'broken_uuid' => null,
            'write_safe' => false,
            'pinned' => false,
            'ambiguous' => false,
            'candidates' => [],
            'error' => null,
            'error_type' => 'not_found',
        ];
    }

    /**
     * Collect unconfirmed replacement candidates when a pinned UUID binding is broken (HTTP 404).
     * Never auto-selects or enables writes; returned purely for administrator review & re-binding.
     *
     * @return list<array<string, string>>
     */
    private function collectReplacementCandidates(object $device, string $hostname, string $sysName, ?string $ip): array
    {
        $seen = [];
        $out = [];
        $baseUrl = $this->client->baseUrl();
        $add = static function (array $items) use (&$seen, &$out, $baseUrl): void {
            foreach ($items as $c) {
                $cid = (string) ($c['id'] ?? '');
                if ($cid !== '' && ! isset($seen[$cid])) {
                    $seen[$cid] = true;
                    $out[] = self::summarizeCandidate($c, $baseUrl);
                }
            }
        };

        if ($hostname !== '' && filter_var($hostname, FILTER_VALIDATE_IP) === false) {
            $h1 = $this->findCandidates(['name' => $hostname, 'depth' => 1, 'limit' => 5]);
            if ($h1['error'] === null) {
                $add($h1['items']);
            }
            if (str_contains($hostname, '.')) {
                $short = explode('.', $hostname, 2)[0];
                if ($short !== '') {
                    $h2 = $this->findCandidates(['name' => $short, 'depth' => 1, 'limit' => 5]);
                    if ($h2['error'] === null) {
                        $add($h2['items']);
                    }
                }
            }
        }
        if ($sysName !== '' && $sysName !== $hostname) {
            $h3 = $this->findCandidates(['name' => $sysName, 'depth' => 1, 'limit' => 5]);
            if ($h3['error'] === null) {
                $add($h3['items']);
            }
        }

        return $out;
    }

    /**
     * Evaluate 1 or more Nautobot device candidates against LibreNMS serial, primary IP, and location/tenant.
     * Never silently picks the first device when multiple candidates are ambiguous; disables write_safe on uncertain matches.
     *
     * @param list<array<string, mixed>> $items
     * @return array{device:array<string,mixed>|null,matched_by:string|null,confidence:string,confidence_reason:string,write_safe:bool,pinned:bool,ambiguous:bool,candidates:list<array<string,string>>,error:string|null}
     */
    public static function evaluateCandidates(
        array $items,
        object $lnmsDevice,
        string $matchedBy,
        string $baseUrl = '',
        bool $isStrongSelector = false
    ): array {
        $lnmsSerial = trim((string) ($lnmsDevice->serial ?? ''));
        $lnmsIp = self::extractIp($lnmsDevice) ?? '';
        $lnmsLocation = self::extractLocation($lnmsDevice);

        // Multiple candidates: attempt deterministic disambiguation before declaring ambiguity.
        if (count($items) > 1) {
            // 1. Disambiguate by exact Serial Number (strongest physical identifier).
            if ($lnmsSerial !== '') {
                $bySerial = array_values(array_filter(
                    $items,
                    static fn (array $c): bool => strcasecmp(trim((string) ($c['serial'] ?? '')), $lnmsSerial) === 0
                ));
                if (count($bySerial) === 1) {
                    return [
                        'device' => $bySerial[0],
                        'matched_by' => $matchedBy.' + serial',
                        'confidence' => 'high',
                        'confidence_reason' => 'Disambiguated among '.count($items).' candidates via matching serial number.',
                        'write_safe' => true,
                        'pinned' => false,
                        'ambiguous' => false,
                        'candidates' => [],
                        'error' => null,
                    ];
                }
            }

            // 2. Disambiguate by exact Primary Management IP (IPv4 or IPv6).
            if ($lnmsIp !== '') {
                $byIp = array_values(array_filter(
                    $items,
                    static fn (array $c): bool => self::hasMatchingPrimaryIp($c, $lnmsIp)
                ));
                if (count($byIp) === 1) {
                    return self::finalizeSingleCandidate($byIp[0], $lnmsDevice, $matchedBy.' + primary IP', true, true);
                }
            }

            // 3. Disambiguate by Location / Tenant name (narrowing heuristic — read-only until pinned).
            if ($lnmsLocation !== '') {
                $locLower = strtolower($lnmsLocation);
                $byLoc = array_values(array_filter($items, static function (array $c) use ($locLower): bool {
                    $cLoc = strtolower(trim((string) ($c['location']['name'] ?? $c['location']['display'] ?? '')));
                    $cTen = strtolower(trim((string) ($c['tenant']['name'] ?? '')));

                    return ($cLoc !== '' && ($cLoc === $locLower || str_contains($locLower, $cLoc) || str_contains($cLoc, $locLower)))
                        || ($cTen !== '' && ($cTen === $locLower || str_contains($locLower, $cTen)));
                }));
                if (count($byLoc) === 1) {
                    return self::finalizeSingleCandidate($byLoc[0], $lnmsDevice, $matchedBy.' + location', false, false);
                }
            }

            // Still ambiguous — do NOT pick items[0]! Return all candidates for manual admin binding.
            return [
                'device' => null,
                'matched_by' => $matchedBy,
                'confidence' => 'ambiguous',
                'confidence_reason' => 'Multiple Nautobot devices ('.count($items).') matched "'.$matchedBy.'". Bind the exact Nautobot device manually.',
                'binding_state' => 'ambiguous',
                'broken_binding' => false,
                'broken_uuid' => null,
                'write_safe' => false,
                'pinned' => false,
                'ambiguous' => true,
                'candidates' => array_map(static fn (array $c): array => self::summarizeCandidate($c, $baseUrl), $items),
                'error' => null,
            ];
        }

        // Single candidate found: verify serial/IP corroboration and assign confidence.
        return self::finalizeSingleCandidate($items[0], $lnmsDevice, $matchedBy, $isStrongSelector, false);
    }

    /**
     * Assign confidence level and write_safe flag to a single candidate match.
     *
     * @param array<string, mixed> $cand
     * @return array{device:array<string,mixed>|null,matched_by:string|null,confidence:string,confidence_reason:string,write_safe:bool,pinned:bool,ambiguous:bool,candidates:list<array<string,string>>,error:string|null}
     */
    private static function finalizeSingleCandidate(
        array $cand,
        object $lnmsDevice,
        string $matchedBy,
        bool $isStrongSelector,
        bool $alreadyDisambiguatedByIp
    ): array {
        $lnmsSerial = trim((string) ($lnmsDevice->serial ?? ''));
        $nbSerial = trim((string) ($cand['serial'] ?? ''));
        $lnmsIp = self::extractIp($lnmsDevice) ?? '';

        $serialMatches = $lnmsSerial !== '' && $nbSerial !== '' && strcasecmp($lnmsSerial, $nbSerial) === 0;
        $serialConflict = $lnmsSerial !== '' && $nbSerial !== '' && strcasecmp($lnmsSerial, $nbSerial) !== 0;
        $ipMatches = $alreadyDisambiguatedByIp || ($lnmsIp !== '' && self::hasMatchingPrimaryIp($cand, $lnmsIp));

        if ($serialConflict) {
            return [
                'device' => $cand,
                'matched_by' => $matchedBy,
                'confidence' => 'low',
                'confidence_reason' => "Serial mismatch (LibreNMS: {$lnmsSerial} vs Nautobot: {$nbSerial}). Writes disabled until device binding is confirmed.",
                'binding_state' => 'replacement_suspected',
                'broken_binding' => false,
                'broken_uuid' => null,
                'write_safe' => false,
                'pinned' => false,
                'ambiguous' => false,
                'candidates' => [],
                'error' => null,
            ];
        }

        if ($serialMatches || $ipMatches || $isStrongSelector) {
            $reason = $serialMatches
                ? 'Verified by matching serial number.'
                : ($ipMatches ? 'Verified by matching primary management IP.' : 'Matched by unique '.$matchedBy.'.');

            return [
                'device' => $cand,
                'matched_by' => $matchedBy,
                'confidence' => 'high',
                'confidence_reason' => $reason,
                'binding_state' => 'missing_binding',
                'broken_binding' => false,
                'broken_uuid' => null,
                'write_safe' => true,
                'pinned' => false,
                'ambiguous' => false,
                'candidates' => [],
                'error' => null,
            ];
        }

        // Weak heuristic match (e.g. short hostname / sysName without serial or IP confirmation): read-only until pinned.
        return [
            'device' => $cand,
            'matched_by' => $matchedBy,
            'confidence' => 'medium',
            'confidence_reason' => 'Matched by '.$matchedBy.' without serial or IP confirmation. Pin device binding to enable writes.',
            'write_safe' => false,
            'pinned' => false,
            'ambiguous' => false,
            'candidates' => [],
            'error' => null,
        ];
    }

    /** @return array<string, string> */
    public static function summarizeCandidate(array $raw, string $baseUrl): array
    {
        $id = (string) ($raw['id'] ?? '');
        $trimmedBase = rtrim(trim($baseUrl), '/');
        $scheme = strtolower((string) parse_url($trimmedBase, PHP_URL_SCHEME));
        $safeBase = ($trimmedBase !== '' && in_array($scheme, ['http', 'https'], true) && ! empty(parse_url($trimmedBase, PHP_URL_HOST)))
            ? $trimmedBase
            : '';

        return [
            'id' => $id,
            'name' => (string) ($raw['name'] ?? ''),
            'location' => (string) ($raw['location']['display'] ?? $raw['location']['name'] ?? ''),
            'tenant' => (string) ($raw['tenant']['name'] ?? ''),
            'primary_ip' => self::extractNautobotPrimaryIp($raw),
            'serial' => (string) ($raw['serial'] ?? ''),
            'role' => (string) ($raw['role']['name'] ?? ''),
            'status' => (string) ($raw['status']['name'] ?? $raw['status']['label'] ?? ''),
            'url' => $safeBase !== '' && $id !== '' ? $safeBase.'/dcim/devices/'.rawurlencode($id).'/' : '',
        ];
    }

    private static function extractNautobotPrimaryIp(array $raw): string
    {
        $ips = self::extractNautobotPrimaryIps($raw);

        return $ips[0] ?? '';
    }

    /**
     * Extract canonical primary IPv4 and/or IPv6 addresses from a Nautobot Device payload.
     *
     * @param array<string, mixed> $raw
     * @return list<string>
     */
    public static function extractNautobotPrimaryIps(array $raw): array
    {
        $out = [];
        foreach (['primary_ip4', 'primary_ip6', 'primary_ip'] as $key) {
            $addr = trim((string) ($raw[$key]['address'] ?? ''));
            if ($addr === '') {
                continue;
            }
            $canon = self::canonicalizeIp($addr);
            if ($canon !== '' && ! in_array($canon, $out, true)) {
                $out[] = $canon;
            }
        }

        return $out;
    }

    /** Check whether a Nautobot Device's primary IPv4 or IPv6 matches the given target IP. */
    public static function hasMatchingPrimaryIp(array $raw, string $targetIp): bool
    {
        $canonTarget = self::canonicalizeIp($targetIp);
        if ($canonTarget === '') {
            return false;
        }

        return in_array($canonTarget, self::extractNautobotPrimaryIps($raw), true);
    }

    /** Strip optional CIDR prefix and canonicalize IPv4/IPv6 strings for exact comparison. */
    public static function canonicalizeIp(string $ip): string
    {
        $clean = trim($ip);
        if (str_contains($clean, '/')) {
            $clean = explode('/', $clean, 2)[0];
        }
        if ($clean === '' || filter_var($clean, FILTER_VALIDATE_IP) === false) {
            return '';
        }
        $packed = @inet_pton($clean);
        if ($packed === false) {
            return strtolower($clean);
        }
        $unpacked = @inet_ntop($packed);

        return is_string($unpacked) ? $unpacked : strtolower($clean);
    }

    private static function extractLocation(object $device): string
    {
        if (isset($device->location)) {
            if (is_string($device->location)) {
                return trim($device->location);
            }
            if (is_object($device->location) && isset($device->location->location)) {
                return trim((string) $device->location->location);
            }
        }

        return '';
    }

    /** @return array{device:null,matched_by:null,confidence:string,confidence_reason:string,write_safe:false,pinned:false,ambiguous:false,candidates:list<array<string,string>>,error:string,error_type:string} */
    private static function errorResult(string $error, string $errorType = 'api_error'): array
    {
        return [
            'device' => null,
            'matched_by' => null,
            'confidence' => 'none',
            'confidence_reason' => $error,
            'write_safe' => false,
            'pinned' => false,
            'ambiguous' => false,
            'candidates' => [],
            'error' => $error,
            'error_type' => $errorType,
        ];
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
        $primaryIp = (string) ($raw['primary_ip4']['address'] ?? $raw['primary_ip6']['address'] ?? $raw['primary_ip']['address'] ?? '');
        $primaryIpClean = self::canonicalizeIp($primaryIp);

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
     * Default status reconciliation matrix (Nautobot lifecycle status when LibreNMS sees device UP).
     * Active/Staged/Planned/Maintenance devices are legitimately reachable; Offline/Retired/Decommissioning are flagged.
     *
     * @var array<string, 'ok'|'info'|'warning'|'danger'>
     */
    public const DEFAULT_STATUS_MATRIX = [
        'active' => 'ok',
        'staged' => 'ok',
        'planned' => 'ok',
        'maintenance' => 'ok',
        'inventory' => 'warning',
        'decommissioning' => 'warning',
        'offline' => 'danger',
        'retired' => 'danger',
        'failed' => 'danger',
    ];

    /**
     * Evaluate Nautobot lifecycle status vs. LibreNMS reachability using a configurable reconciliation matrix.
     *
     * @param array<string, string>|null $matrix
     * @return array{field:string,category:string,nautobot:string,librenms:string,severity:string}|null
     */
    public static function reconcileStatus(string $nbStatus, bool $lnmsUp, ?array $matrix = null): ?array
    {
        $key = strtolower(trim($nbStatus));
        if ($key === '' || ! $lnmsUp) {
            // An Active (or other) device going down is an operational outage, not documentation drift.
            return null;
        }
        $effective = $matrix ?? self::loadStatusMatrix();
        $sev = strtolower((string) ($effective[$key] ?? 'ok'));
        if ($sev === 'ok' || $sev === '') {
            return null;
        }
        if (! in_array($sev, ['info', 'warning', 'danger'], true)) {
            $sev = 'warning';
        }

        return [
            'field' => 'Lifecycle Status',
            'category' => 'status_reconciliation',
            'nautobot' => $nbStatus,
            'librenms' => 'Reachable / Polled',
            'severity' => $sev,
        ];
    }

    /** @return array<string, string> */
    public static function loadStatusMatrix(): array
    {
        $raw = trim((string) SettingsStore::get('status_matrix', ''));
        if ($raw === '') {
            return self::DEFAULT_STATUS_MATRIX;
        }
        // Called once per device, so parse (and log problems) only when the value changes.
        if (self::$statusMatrixMemo !== null && self::$statusMatrixMemo['raw'] === $raw) {
            return self::$statusMatrixMemo['matrix'];
        }

        $merged = self::DEFAULT_STATUS_MATRIX;
        $ignored = [];
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            foreach ($decoded as $k => $v) {
                $level = is_string($v) ? strtolower(trim($v)) : '';
                if (is_string($k) && in_array($level, ['ok', 'info', 'warning', 'danger'], true)) {
                    $merged[strtolower(trim($k))] = $level;
                } else {
                    $ignored[] = (string) $k;
                }
            }
        }
        if (! is_array($decoded)) {
            self::logStatusMatrixProblem('Nautobot status matrix is not valid JSON; using defaults.', []);
        } elseif ($ignored !== []) {
            self::logStatusMatrixProblem('Nautobot status matrix: ignored entries whose level is not ok, info, warning or danger.', ['statuses' => $ignored]);
        }
        self::$statusMatrixMemo = ['raw' => $raw, 'matrix' => $merged];

        return $merged;
    }

    /** @param array<string, mixed> $context */
    private static function logStatusMatrixProblem(string $message, array $context): void
    {
        if (! class_exists(Log::class)) {
            return;
        }
        try {
            Log::warning($message, $context);
        } catch (Throwable) {
        }
    }

    /**
     * Compare Nautobot Source-of-Truth fields against LibreNMS live polled fields.
     *
     * @param array<string, mixed>      $nbDevice
     * @param array<string, string>|null $statusMatrix
     * @param list<string>              $duplicateSerials
     * @return list<array{field:string,category:string,nautobot:string,librenms:string,severity:string}>
     */
    public static function detectDrift(array $nbDevice, object $lnmsDevice, ?array $statusMatrix = null, array $duplicateSerials = []): array
    {
        $drifts = [];

        $nbStatus = trim((string) ($nbDevice['status'] ?? ''));
        $lnmsUp = (bool) ($lnmsDevice->status ?? true);
        $statusDrift = self::reconcileStatus($nbStatus, $lnmsUp, $statusMatrix);
        if ($statusDrift !== null) {
            $drifts[] = $statusDrift;
        }

        $nbSerial = trim((string) ($nbDevice['serial'] ?? ''));
        $lnmsSerial = trim((string) ($lnmsDevice->serial ?? ''));
        if ($nbSerial !== '' && $lnmsSerial !== '' && strcasecmp($nbSerial, $lnmsSerial) !== 0) {
            $drifts[] = [
                'field' => 'Serial Number',
                'category' => 'hardware_replacement_suspected',
                'nautobot' => $nbSerial,
                'librenms' => $lnmsSerial.' (hardware replacement suspected)',
                'severity' => 'danger',
            ];
        } elseif ($nbSerial === '' && $lnmsSerial !== '') {
            $drifts[] = [
                'field' => 'Serial Number',
                'category' => 'serial_missing_in_nautobot',
                'nautobot' => 'Missing in Nautobot',
                'librenms' => $lnmsSerial,
                'severity' => 'warning',
            ];
        } elseif ($nbSerial !== '' && $lnmsSerial === '') {
            $drifts[] = [
                'field' => 'Serial Number',
                'category' => 'serial_unavailable_snmp',
                'nautobot' => $nbSerial,
                'librenms' => 'Unavailable via SNMP',
                'severity' => 'info',
            ];
        }

        $effectiveSerial = $nbSerial !== '' ? strtolower($nbSerial) : strtolower($lnmsSerial);
        if ($effectiveSerial !== '' && in_array($effectiveSerial, $duplicateSerials, true)) {
            $drifts[] = [
                'field' => 'Duplicate Serial',
                'category' => 'duplicate_serial',
                'nautobot' => $nbSerial ?: $lnmsSerial,
                'librenms' => 'Duplicate across multiple devices',
                'severity' => 'danger',
            ];
        }

        $nbIp = trim((string) ($nbDevice['primary_ip_clean'] ?? ''));
        $lnmsIp = self::extractIp($lnmsDevice) ?? '';
        if ($nbIp !== '' && $lnmsIp !== '' && self::canonicalizeIp($nbIp) !== self::canonicalizeIp($lnmsIp)) {
            $drifts[] = [
                'field' => 'Primary Management IP',
                'category' => 'primary_ip_mismatch',
                'nautobot' => $nbIp,
                'librenms' => $lnmsIp,
                'severity' => 'warning',
            ];
        }

        $nbSw = trim((string) ($nbDevice['software_version'] ?? ''));
        $lnmsVer = trim((string) ($lnmsDevice->version ?? ''));
        $lnmsOs = trim((string) ($lnmsDevice->os ?? ''));
        if ($nbSw !== '' && $lnmsVer !== '' && ! self::versionsMatch($nbSw, $lnmsVer, $lnmsOs)) {
            $drifts[] = [
                'field' => 'Software Version',
                'category' => 'software_version_mismatch',
                'nautobot' => $nbSw,
                'librenms' => $lnmsVer,
                'severity' => 'info',
            ];
        }

        return $drifts;
    }

    /**
     * Vendor-aware exact software version comparison (avoids false negatives like '17.9.1' matching '17.9.10').
     * Supports Cisco IOS / IOS-XE / NX-OS, Alcatel-Lucent AOS6 / AOS8, Aruba AOS-CX, FortiOS, PAN-OS, Junos, and Huawei VRP.
     */
    public static function versionsMatch(string $expected, string $detected, string $osHint = ''): bool
    {
        $expNorm = self::normalizeSoftwareVersion($expected, $osHint);
        $detNorm = self::normalizeSoftwareVersion($detected, $osHint);
        if ($expNorm === '' || $detNorm === '') {
            return false;
        }
        if (strcasecmp($expNorm, $detNorm) === 0) {
            return true;
        }
        // Fallback: token-boundary match in raw detected string (never matches 17.9.1 inside 17.9.10).
        $quoted = preg_quote($expNorm, '/');

        return (bool) preg_match('/(?<![a-z0-9.])'.$quoted.'(?![a-z0-9.])/i', $detNorm);
    }

    /**
     * Normalize vendor-specific software version strings into a canonical version token.
     */
    public static function normalizeSoftwareVersion(string $raw, string $osHint = ''): string
    {
        $s = trim($raw);
        if ($s === '') {
            return '';
        }
        $os = strtolower(trim($osHint));

        // 1. Huawei VRP (e.g. "VRP (R) software, Version 5.170 (S5720 V200R022C00SPC500)" -> "V200R022C00SPC500")
        if (preg_match('/\b(V\d{3}R\d{3}C\d{2}(?:SPC\d+)?)\b/i', $s, $m)) {
            return strtoupper($m[1]);
        }

        // 2. Alcatel-Lucent AOS6 / AOS8 (e.g. "8.10.93.R03 GA" or "AOS 6.7.2.150.R04" -> "8.10.93.R03")
        if (preg_match('/\b(\d+\.\d+\.\d+(?:\.\d+)?\.R\d+[A-Z0-9]*)\b/i', $s, $m)) {
            return strtoupper($m[1]);
        }

        // 3. Junos (e.g. "23.4R2-S1.9", "21.4R3.15" -> "23.4R2-S1.9")
        if (preg_match('/\b(\d+\.\d+[A-Z]\d+(?:[-.]S\d+(?:\.\d+)?)?(?:\.\d+)?)\b/i', $s, $m)) {
            return strtoupper($m[1]);
        }

        // 4. Aruba AOS-CX (e.g. "FL.10.13.1000" or "AOS-CX TL.10.10.1050" -> "10.13.1000")
        if (str_contains($os, 'arubaos-cx') || str_contains($os, 'aoscx') || preg_match('/\b[A-Z]{2}\.\d+\.\d+\.\d+\b/', $s)) {
            if (preg_match('/\b(?:[A-Z]{2}\.)?(\d+\.\d+\.\d+(?:\.\d+)?)\b/', $s, $m)) {
                return $m[1];
            }
        }

        // 5. FortiOS (e.g. "v7.4.3,build2573,240514 (GA.F)" -> "7.4.3")
        if (str_contains($os, 'forti') || preg_match('/\bv?\d+\.\d+\.\d+\s*,\s*build\d+/i', $s)) {
            if (preg_match('/\bv?(\d+\.\d+\.\d+)\b/i', $s, $m)) {
                return $m[1];
            }
        }

        // 6. PAN-OS (e.g. "11.1.4-h7" or "PAN-OS 10.2.9-h1" -> "11.1.4-h7")
        if (str_contains($os, 'panos') || preg_match('/\b\d+\.\d+\.\d+-h\d+\b/i', $s)) {
            if (preg_match('/\b(\d+\.\d+\.\d+(?:-h\d+)?)\b/i', $s, $m)) {
                return strtolower($m[1]);
            }
        }

        // 7. Cisco IOS / IOS-XE / NX-OS (e.g. "15.2(4)E7", "10.3(4a)", "17.9.10a", "Version 17.9.1, RELEASE SOFTWARE")
        if (preg_match('/\b(\d+\.\d+\([^)]+\)[A-Za-z0-9]*)\b/', $s, $m)) {
            return strtoupper($m[1]);
        }
        if (preg_match('/\bVersion\s+([0-9]+(?:\.[0-9A-Za-z-]+)+)/i', $s, $m)) {
            return rtrim($m[1], ',;');
        }
        if (preg_match('/\bv?(\d+\.\d+(?:\.\d+)+(?:[a-z]\d*|-[a-z0-9]+)?)\b/i', $s, $m)) {
            return strtolower($m[1]);
        }

        return strtolower($s);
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

    /** @return array{items:list<array<string,mixed>>,error:string|null,error_type:string} */
    private function findCandidates(array $query): array
    {
        $res = $this->client->listEndpoint('/api/dcim/devices/', $query);
        if ($res['error'] !== null) {
            return ['items' => [], 'error' => $res['error'], 'error_type' => $res['error_type']];
        }

        return ['items' => $res['items'], 'error' => null, 'error_type' => 'none'];
    }
}
