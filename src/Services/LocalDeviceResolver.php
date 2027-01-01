<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Services;

use App\Models\Device;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Shared resolver mapping Nautobot device records/names to LibreNMS Device rows.
 *
 * Resolution order:
 *   1. Pinned UUID binding (`device_bindings`)
 *   2. Explicit device map (`device_map` by UUID or Nautobot name)
 *   3. Exact LibreNMS `hostname`
 *   4. Exact LibreNMS `sysName`
 *   5. Short name (`hostname LIKE escaped.%` with explicit ESCAPE, or bare `hostname = short` for FQDNs)
 *
 * Bindings and map are loaded once per run via `fromSettings()`.
 * LIKE wildcards (`\`, `%`, `_`) are always escaped with an explicit ESCAPE clause compatible with SQLite and MariaDB.
 */
final class LocalDeviceResolver
{
    /** @var array<string, list<int>> Lowercase Nautobot UUID => list of pinned LibreNMS device IDs */
    private array $pinnedByUuid = [];

    /** @var array<int, string> LibreNMS device_id => lowercase pinned Nautobot UUID */
    private array $pinnedUuidByDeviceId = [];

    /** @var array<string, list<string>> Lowercase Nautobot UUID => list of LibreNMS device_id/hostname keys from device_map */
    private array $mapByUuid = [];

    /** @var array<string, list<string>> Lowercase Nautobot device name => list of LibreNMS device_id/hostname keys from device_map */
    private array $mapByName = [];

    /**
     * @param array<string, string> $deviceBindings Map of LibreNMS device_id => Nautobot UUID
     * @param array<string, mixed>  $deviceMap      Map of LibreNMS device_id/hostname => Nautobot UUID or name
     */
    public function __construct(array $deviceBindings = [], array $deviceMap = [])
    {
        foreach ($deviceBindings as $devId => $uuid) {
            $id = (int) trim((string) $devId);
            $u = strtolower(trim((string) $uuid));
            if ($id > 0 && $u !== '' && DeviceMatcher::isUuid($u)) {
                $this->pinnedUuidByDeviceId[$id] = $u;
                $this->pinnedByUuid[$u][] = $id;
            }
        }

        foreach ($deviceMap as $lnmsKey => $nbTarget) {
            if (! is_string($nbTarget)) {
                continue;
            }
            $k = trim((string) $lnmsKey);
            $t = trim($nbTarget);
            if ($k === '' || $t === '') {
                continue;
            }
            $lower = strtolower($t);
            if (DeviceMatcher::isUuid($lower)) {
                $this->mapByUuid[$lower][] = $k;
            } else {
                $this->mapByName[$lower][] = $k;
            }
        }
    }

    /** Load pinned device bindings and device_map once for a command run or webhook request. */
    public static function fromSettings(): self
    {
        $bindings = SettingsStore::allDeviceBindings();
        $map = DeviceMatcher::parseMap((string) SettingsStore::get('device_map', '{}'));

        return new self($bindings, $map);
    }

    /** @return array<int, string> Map of LibreNMS device_id => lowercase pinned Nautobot UUID */
    public function pinnedUuidMap(): array
    {
        return $this->pinnedUuidByDeviceId;
    }

    /** Escape `\`, `%`, and `_` for SQL LIKE patterns. */
    public static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    /**
     * Explicit SQL ESCAPE clause for backslash-escaped LIKE patterns that works on both SQLite and MariaDB/MySQL.
     */
    public static function likeEscapeClause(?string $driver = null): string
    {
        if ($driver === null && class_exists(DB::class)) {
            try {
                $driver = (string) DB::connection()->getDriverName();
            } catch (Throwable) {
                $driver = 'mysql';
            }
        }

        return strtolower((string) $driver) === 'sqlite' ? "ESCAPE '\\'" : "ESCAPE '\\\\'";
    }

    /**
     * Resolve a Nautobot device record (`name` and optional `id` UUID) to a single LibreNMS Device.
     *
     * @param list<string> $columns
     * @return array{device:?Device,ambiguous:bool,candidate_ids:list<int>,matched_by:?string}
     */
    public function resolve(
        string $nbName,
        ?string $nbUuid = null,
        array $columns = ['device_id', 'hostname', 'disable_notify']
    ): array {
        $name = trim($nbName);
        $uuid = $nbUuid !== null ? strtolower(trim($nbUuid)) : '';
        if ($uuid !== '' && ! DeviceMatcher::isUuid($uuid)) {
            $uuid = '';
        }
        if ($name === '' && $uuid === '') {
            return ['device' => null, 'ambiguous' => false, 'candidate_ids' => [], 'matched_by' => null];
        }
        if (! class_exists(Device::class)) {
            return ['device' => null, 'ambiguous' => false, 'candidate_ids' => [], 'matched_by' => null];
        }

        $cols = self::ensureDeviceIdColumn($columns);

        // 1. Pinned UUID binding (highest priority).
        if ($uuid !== '' && isset($this->pinnedByUuid[$uuid])) {
            $pinnedRows = Device::query()
                ->whereIn('device_id', $this->pinnedByUuid[$uuid])
                ->get($cols);
            $res = self::evaluateRows($pinnedRows, 'pinned_uuid');
            if ($res !== null) {
                return $res;
            }
        }

        // 2. Explicit device_map (UUID target first, then exact Nautobot device name).
        $mapKeys = [];
        if ($uuid !== '' && isset($this->mapByUuid[$uuid])) {
            $mapKeys = $this->mapByUuid[$uuid];
        } elseif ($name !== '' && isset($this->mapByName[strtolower($name)])) {
            $mapKeys = $this->mapByName[strtolower($name)];
        }
        if ($mapKeys !== []) {
            $idKeys = [];
            $hostKeys = [];
            foreach ($mapKeys as $mk) {
                if (ctype_digit($mk) && (int) $mk > 0) {
                    $idKeys[] = (int) $mk;
                } else {
                    $hostKeys[] = $mk;
                }
            }
            $mapRows = Device::query()
                ->where(function ($q) use ($idKeys, $hostKeys): void {
                    if ($idKeys !== []) {
                        $q->whereIn('device_id', $idKeys);
                    }
                    if ($hostKeys !== []) {
                        if ($idKeys !== []) {
                            $q->orWhereIn('hostname', $hostKeys);
                        } else {
                            $q->whereIn('hostname', $hostKeys);
                        }
                    }
                })
                ->get($cols);
            $filtered = $this->excludeDevicesPinnedToOtherUuid($mapRows, $uuid);
            $res = self::evaluateRows($filtered, 'device_map');
            if ($res !== null) {
                return $res;
            }
        }

        if ($name === '') {
            return ['device' => null, 'ambiguous' => false, 'candidate_ids' => [], 'matched_by' => null];
        }

        // 3–5. Exact hostname -> exact sysName -> short name (with escaped LIKE).
        return $this->resolveByNameInternal($name, $cols, $uuid);
    }

    /**
     * Resolve a LibreNMS device by hostname/sysName/short name only (no pinned UUID or device_map lookup).
     * Exact hostname wins over exact sysName, which wins over escaped prefix match.
     * Multiple matches return ambiguous=true and device=null (never silently picking the first row).
     *
     * @param list<string> $columns
     * @return array{device:?Device,ambiguous:bool,candidate_ids:list<int>,matched_by:?string}
     */
    public function resolveByNameOnly(string $name, array $columns = ['device_id', 'hostname']): array
    {
        $clean = trim($name);
        if ($clean === '' || ! class_exists(Device::class)) {
            return ['device' => null, 'ambiguous' => false, 'candidate_ids' => [], 'matched_by' => null];
        }

        return $this->resolveByNameInternal($clean, self::ensureDeviceIdColumn($columns), '');
    }

    /**
     * Group resolved Nautobot records by LibreNMS device_id.
     * When >1 Nautobot record points to the same LibreNMS device:
     *   - if that device has a pinned UUID matching one of the records, pick that record;
     *   - otherwise classify the device as ambiguous with all conflicting Nautobot records.
     *
     * @param list<array{nb:array<string,mixed>,device:mixed,device_id:int,matched_by:?string}> $resolved
     * @param array<int, string> $pinnedUuidByDeviceId Map of device_id => lowercase pinned Nautobot UUID
     * @return array{
     *   unique:array<int, array{nb:array<string,mixed>,device:mixed,device_id:int,matched_by:?string}>,
     *   ambiguous:array<int, array{device:mixed,records:list<array<string,mixed>>}>
     * }
     */
    public static function groupByDeviceId(array $resolved, array $pinnedUuidByDeviceId = []): array
    {
        $byDev = [];
        foreach ($resolved as $entry) {
            $devId = (int) $entry['device_id'];
            if ($devId <= 0) {
                continue;
            }
            $byDev[$devId][] = $entry;
        }

        $unique = [];
        $ambiguous = [];
        foreach ($byDev as $devId => $entries) {
            if (count($entries) === 1) {
                $unique[$devId] = $entries[0];
                continue;
            }

            $pinned = isset($pinnedUuidByDeviceId[$devId]) ? strtolower(trim($pinnedUuidByDeviceId[$devId])) : '';
            if ($pinned !== '') {
                $pinnedHits = array_values(array_filter(
                    $entries,
                    static fn (array $e): bool => strtolower(trim((string) ($e['nb']['id'] ?? ''))) === $pinned
                ));
                if (count($pinnedHits) === 1) {
                    $unique[$devId] = $pinnedHits[0];
                    continue;
                }
            }

            // If no pinned match, a single explicit device_map match wins over name-only matches.
            $mapHits = array_values(array_filter(
                $entries,
                static fn (array $e): bool => ($e['matched_by'] ?? null) === 'device_map'
            ));
            if (count($mapHits) === 1) {
                $unique[$devId] = $mapHits[0];
                continue;
            }

            $records = [];
            foreach ($entries as $e) {
                $records[] = $e['nb'];
            }
            $ambiguous[$devId] = [
                'device' => $entries[0]['device'],
                'records' => $records,
            ];
        }

        return [
            'unique' => $unique,
            'ambiguous' => $ambiguous,
        ];
    }

    /**
     * Disambiguate a name-ambiguous match strictly by UNIQUE serial number, then UNIQUE management IP.
     * Used ONLY by `buildFleetAudit()` — sync commands must continue skipping ambiguous names.
     *
     * Checks that the matching key is non-empty and appears at most once in Nautobot AND at most once
     * in LibreNMS, so duplicate serials/IPs never force a false match.
     *
     * @param list<object>          $lnmsCandidates
     * @param array<string, int>    $nbSerialCounts   Lowercase serial => count across all Nautobot records
     * @param array<string, int>    $lnmsSerialCounts Lowercase serial => count across all LibreNMS devices
     * @param array<string, int>    $nbIpCounts       Lowercase canonical IP => count across all Nautobot records
     * @param array<string, int>    $lnmsIpCounts     Lowercase canonical IP => count across all LibreNMS devices
     */
    public static function disambiguateLnmsCandidatesBySerialOrIp(
        array $nb,
        array $lnmsCandidates,
        array $nbSerialCounts,
        array $lnmsSerialCounts,
        array $nbIpCounts,
        array $lnmsIpCounts
    ): ?object {
        $nbSn = strtolower(trim((string) ($nb['serial'] ?? '')));
        if ($nbSn !== '' && ($nbSerialCounts[$nbSn] ?? 0) === 1 && ($lnmsSerialCounts[$nbSn] ?? 0) === 1) {
            $hits = [];
            foreach ($lnmsCandidates as $ld) {
                $ldSn = strtolower(trim((string) ($ld->serial ?? '')));
                if ($ldSn === $nbSn) {
                    $hits[] = $ld;
                }
            }
            if (count($hits) === 1) {
                return $hits[0];
            }
        }

        $nbIp = self::canonicalIp((string) ($nb['primary_ip_clean'] ?? ''));
        if ($nbIp !== '' && ($nbIpCounts[$nbIp] ?? 0) === 1 && ($lnmsIpCounts[$nbIp] ?? 0) === 1) {
            $hits = [];
            foreach ($lnmsCandidates as $ld) {
                $ldIp = self::canonicalIp(DeviceMatcher::extractIp($ld));
                if ($ldIp === $nbIp) {
                    $hits[] = $ld;
                }
            }
            if (count($hits) === 1) {
                return $hits[0];
            }
        }

        return null;
    }

    /**
     * Reverse direction for `buildFleetAudit()`: when multiple Nautobot records matched one LibreNMS
     * device by name, pick a single Nautobot record only if its serial (or IP) is unique on BOTH sides.
     *
     * @param list<array<string, mixed>> $nbEntries        Entries from `groupByDeviceId()` ambiguous list (`['nb' => ...]`)
     * @param array<string, int>         $nbSerialCounts
     * @param array<string, int>         $lnmsSerialCounts
     * @param array<string, int>         $nbIpCounts
     * @param array<string, int>         $lnmsIpCounts
     * @return array<string, mixed>|null
     */
    public static function disambiguateNbCandidatesBySerialOrIp(
        object $ld,
        array $nbEntries,
        array $nbSerialCounts,
        array $lnmsSerialCounts,
        array $nbIpCounts,
        array $lnmsIpCounts
    ): ?array {
        $ldSn = strtolower(trim((string) ($ld->serial ?? '')));
        if ($ldSn !== '' && ($lnmsSerialCounts[$ldSn] ?? 0) === 1 && ($nbSerialCounts[$ldSn] ?? 0) === 1) {
            $hits = [];
            foreach ($nbEntries as $nb) {
                $nbSn = strtolower(trim((string) ($nb['serial'] ?? '')));
                if ($nbSn === $ldSn) {
                    $hits[] = $nb;
                }
            }
            if (count($hits) === 1) {
                return $hits[0];
            }
        }

        $ldIp = self::canonicalIp(DeviceMatcher::extractIp($ld));
        if ($ldIp !== '' && ($lnmsIpCounts[$ldIp] ?? 0) === 1 && ($nbIpCounts[$ldIp] ?? 0) === 1) {
            $hits = [];
            foreach ($nbEntries as $nb) {
                $nbIp = self::canonicalIp((string) ($nb['primary_ip_clean'] ?? ''));
                if ($nbIp === $ldIp) {
                    $hits[] = $nb;
                }
            }
            if (count($hits) === 1) {
                return $hits[0];
            }
        }

        return null;
    }

    public static function canonicalIp(?string $raw): string
    {
        $ip = trim(explode('/', trim((string) $raw), 2)[0]);
        if ($ip === '') {
            return '';
        }

        return strtolower($ip);
    }

    /**
     * Format conflicting Nautobot records with their UUIDs and locations for warning logs.
     *
     * @param list<array<string, mixed>> $records
     */
    public static function formatDuplicateRecordsSummary(array $records): string
    {
        $parts = [];
        foreach ($records as $rec) {
            $id = trim((string) ($rec['id'] ?? 'unknown-id'));
            $loc = '';
            if (is_array($rec['location'] ?? null)) {
                $loc = trim((string) ($rec['location']['display'] ?? $rec['location']['name'] ?? ''));
            }
            $parts[] = $id.' ['.($loc !== '' ? $loc : 'no location').']';
        }

        return implode(', ', $parts);
    }

    /**
     * @param list<string> $cols
     * @return array{device:?Device,ambiguous:bool,candidate_ids:list<int>,matched_by:?string}
     */
    private function resolveByNameInternal(string $name, array $cols, string $nbUuidLower): array
    {
        // 3. Exact hostname.
        $exactHost = $this->excludeDevicesPinnedToOtherUuid(
            Device::query()->where('hostname', $name)->get($cols),
            $nbUuidLower
        );
        $res = self::evaluateRows($exactHost, 'hostname');
        if ($res !== null) {
            return $res;
        }

        // 4. Exact sysName.
        $exactSys = $this->excludeDevicesPinnedToOtherUuid(
            Device::query()->where('sysName', $name)->get($cols),
            $nbUuidLower
        );
        $res = self::evaluateRows($exactSys, 'sysName');
        if ($res !== null) {
            return $res;
        }

        // 5a. Short name prefix (`hostname LIKE escaped.%` with explicit ESCAPE).
        $escapedPrefix = self::escapeLike($name).'.%';
        $escapeSql = self::likeEscapeClause();
        $prefixRows = $this->excludeDevicesPinnedToOtherUuid(
            Device::query()->whereRaw('hostname LIKE ? '.$escapeSql, [$escapedPrefix])->get($cols),
            $nbUuidLower
        );
        $res = self::evaluateRows($prefixRows, 'short_name');
        if ($res !== null) {
            return $res;
        }

        // 5b. Bare short hostname when Nautobot name is an FQDN (never cross-matches another domain).
        if (str_contains($name, '.') && filter_var($name, FILTER_VALIDATE_IP) === false) {
            $short = trim(explode('.', $name, 2)[0]);
            if ($short !== '') {
                $shortRows = $this->excludeDevicesPinnedToOtherUuid(
                    Device::query()->where('hostname', $short)->get($cols),
                    $nbUuidLower
                );
                $res = self::evaluateRows($shortRows, 'short_name');
                if ($res !== null) {
                    return $res;
                }
            }
        }

        return ['device' => null, 'ambiguous' => false, 'candidate_ids' => [], 'matched_by' => null];
    }

    /**
     * Build an in-memory index of LibreNMS devices so pure callers like `buildFleetAudit()`
     * can reuse the exact same resolution order and `groupByDeviceId()` logic with zero DB queries.
     *
     * @param list<object> $lnmsDevices
     * @return array{by_id:array<int,object>,by_host:array<string,list<object>>,by_sys:array<string,list<object>>,by_short:array<string,list<object>>}
     */
    public static function indexDevices(array $lnmsDevices): array
    {
        $byId = [];
        $byHost = [];
        $bySys = [];
        $byShort = [];
        foreach ($lnmsDevices as $ld) {
            $id = (int) ($ld->device_id ?? 0);
            if ($id > 0) {
                $byId[$id] = $ld;
            }
            $host = strtolower(trim((string) ($ld->hostname ?? '')));
            if ($host !== '') {
                $byHost[$host][] = $ld;
                if (str_contains($host, '.')) {
                    $short = explode('.', $host, 2)[0];
                    if ($short !== '') {
                        $byShort[$short][] = $ld;
                    }
                }
            }
            $sys = strtolower(trim((string) ($ld->sysName ?? '')));
            if ($sys !== '') {
                $bySys[$sys][] = $ld;
            }
        }

        return [
            'by_id' => $byId,
            'by_host' => $byHost,
            'by_sys' => $bySys,
            'by_short' => $byShort,
        ];
    }

    /**
     * Pure resolution of a Nautobot device record against an in-memory index built by `indexDevices()`.
     * Uses the exact same priority order as `resolve()`:
     *   1. Pinned UUID binding
     *   2. Explicit device_map (UUID then name)
     *   3. Exact hostname
     *   4. Exact sysName
     *   5. Short name (`hostname` prefix before `.`, or bare `hostname` when Nautobot name is FQDN)
     *
     * @param array{by_id:array<int,object>,by_host:array<string,list<object>>,by_sys:array<string,list<object>>,by_short:array<string,list<object>>} $index
     * @return array{device:?object,ambiguous:bool,candidate_ids:list<int>,matched_by:?string}
     */
    public function resolveIndexed(string $nbName, ?string $nbUuid, array $index): array
    {
        $name = trim($nbName);
        $nameLower = strtolower($name);
        $uuid = $nbUuid !== null ? strtolower(trim($nbUuid)) : '';
        if ($uuid !== '' && ! DeviceMatcher::isUuid($uuid)) {
            $uuid = '';
        }
        if ($name === '' && $uuid === '') {
            return ['device' => null, 'ambiguous' => false, 'candidate_ids' => [], 'matched_by' => null];
        }

        // 1. Pinned UUID binding (highest priority).
        if ($uuid !== '' && isset($this->pinnedByUuid[$uuid])) {
            $pinnedRows = [];
            foreach ($this->pinnedByUuid[$uuid] as $pid) {
                if (isset($index['by_id'][$pid])) {
                    $pinnedRows[] = $index['by_id'][$pid];
                }
            }
            $res = self::evaluateRows($pinnedRows, 'pinned_uuid');
            if ($res !== null) {
                return $res;
            }
        }

        // 2. Explicit device_map (UUID target first, then exact Nautobot device name).
        $mapKeys = [];
        if ($uuid !== '' && isset($this->mapByUuid[$uuid])) {
            $mapKeys = $this->mapByUuid[$uuid];
        } elseif ($nameLower !== '' && isset($this->mapByName[$nameLower])) {
            $mapKeys = $this->mapByName[$nameLower];
        }
        if ($mapKeys !== []) {
            $mapRows = [];
            $seenIds = [];
            foreach ($mapKeys as $mk) {
                if (ctype_digit($mk) && (int) $mk > 0) {
                    $id = (int) $mk;
                    if (isset($index['by_id'][$id]) && ! isset($seenIds[$id])) {
                        $seenIds[$id] = true;
                        $mapRows[] = $index['by_id'][$id];
                    }
                } else {
                    foreach ($index['by_host'][strtolower($mk)] ?? [] as $row) {
                        $id = (int) ($row->device_id ?? 0);
                        if (! isset($seenIds[$id])) {
                            $seenIds[$id] = true;
                            $mapRows[] = $row;
                        }
                    }
                }
            }
            $filtered = $this->excludeDevicesPinnedToOtherUuid($mapRows, $uuid);
            $res = self::evaluateRows($filtered, 'device_map');
            if ($res !== null) {
                return $res;
            }
        }

        if ($nameLower === '') {
            return ['device' => null, 'ambiguous' => false, 'candidate_ids' => [], 'matched_by' => null];
        }

        // 3. Exact hostname.
        $exactHost = $this->excludeDevicesPinnedToOtherUuid($index['by_host'][$nameLower] ?? [], $uuid);
        $res = self::evaluateRows($exactHost, 'hostname');
        if ($res !== null) {
            return $res;
        }

        // 4. Exact sysName.
        $exactSys = $this->excludeDevicesPinnedToOtherUuid($index['by_sys'][$nameLower] ?? [], $uuid);
        $res = self::evaluateRows($exactSys, 'sysName');
        if ($res !== null) {
            return $res;
        }

        // 5a. Short name prefix (`name.%` against FQDN hostnames).
        $prefixRows = $this->excludeDevicesPinnedToOtherUuid($index['by_short'][$nameLower] ?? [], $uuid);
        $res = self::evaluateRows($prefixRows, 'short_name');
        if ($res !== null) {
            return $res;
        }

        // 5b. Bare short hostname when Nautobot name is an FQDN.
        if (str_contains($nameLower, '.') && filter_var($nameLower, FILTER_VALIDATE_IP) === false) {
            $short = trim(explode('.', $nameLower, 2)[0]);
            if ($short !== '') {
                $shortRows = $this->excludeDevicesPinnedToOtherUuid($index['by_host'][$short] ?? [], $uuid);
                $res = self::evaluateRows($shortRows, 'short_name');
                if ($res !== null) {
                    return $res;
                }
            }
        }

        return ['device' => null, 'ambiguous' => false, 'candidate_ids' => [], 'matched_by' => null];
    }

    /**
     * Exclude any LibreNMS device explicitly pinned to a different Nautobot UUID so another
     * Nautobot object with the same name cannot hijack a pinned device.
     *
     * @param iterable<object> $rows
     * @return list<object>
     */
    private function excludeDevicesPinnedToOtherUuid(iterable $rows, string $nbUuidLower): array
    {
        $out = [];
        foreach ($rows as $row) {
            $devId = (int) ($row->device_id ?? 0);
            if ($nbUuidLower !== '' && isset($this->pinnedUuidByDeviceId[$devId]) && $this->pinnedUuidByDeviceId[$devId] !== $nbUuidLower) {
                continue;
            }
            $out[] = $row;
        }

        return $out;
    }

    /**
     * @param iterable<object> $rows
     * @return array{device:?Device,ambiguous:bool,candidate_ids:list<int>,matched_by:string}|null
     */
    private static function evaluateRows(iterable $rows, string $matchedBy): ?array
    {
        $list = [];
        foreach ($rows as $r) {
            $list[] = $r;
        }
        $count = count($list);
        if ($count === 0) {
            return null;
        }
        if ($count === 1) {
            return ['device' => $list[0], 'ambiguous' => false, 'candidate_ids' => [], 'matched_by' => $matchedBy];
        }
        $ids = [];
        foreach ($list as $cand) {
            $ids[] = (int) ($cand->device_id ?? 0);
        }

        return ['device' => null, 'ambiguous' => true, 'candidate_ids' => $ids, 'matched_by' => $matchedBy];
    }

    /**
     * @param list<string> $columns
     * @return list<string>
     */
    private static function ensureDeviceIdColumn(array $columns): array
    {
        if (in_array('*', $columns, true) || in_array('device_id', $columns, true)) {
            return $columns;
        }

        return array_merge(['device_id'], $columns);
    }
}
