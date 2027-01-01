<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Services;

/**
 * Pure domain service for firmware upgrade campaign planning,
 * risk-based CVE exposure prioritization, and lifecycle date evaluation.
 */
final class SecurityCampaignService
{
    public static function isDatePast(string $isoDate): bool
    {
        if (trim($isoDate) === '') {
            return false;
        }
        $ts = strtotime($isoDate);

        return $ts !== false && $ts < time();
    }

    /**
     * Firmware upgrade campaign planner joining devices, validated/preferred software,
     * CVEs, and location hierarchy.
     *
     * @param list<array<string, mixed>>          $nbDevices
     * @param list<array<string, mixed>>          $validatedSw
     * @param list<array<string, mixed>>          $cves
     * @param array<string, array<string,string>> $locHierarchy
     * @return list<array<string, mixed>>
     */
    public static function buildFirmwareCampaign(
        array $nbDevices,
        array $validatedSw,
        array $cves,
        array $locHierarchy,
        string $baseUrl
    ): array {
        $preferredByKey = [];
        $validSetByKey = [];
        foreach ($validatedSw as $vs) {
            if (! is_array($vs)) {
                continue;
            }
            $swId = trim((string) ($vs['software']['id'] ?? $vs['software_version']['id'] ?? ''));
            $ver = trim((string) ($vs['software']['version'] ?? $vs['software_version']['version'] ?? $vs['software']['display'] ?? ''));
            if ($swId === '' || $ver === '') {
                continue;
            }
            if (! array_key_exists('device_types', $vs)) {
                // Nautobot 3 excluded M2M field — do not treat as matching no device types silently.
                continue;
            }
            $keys = [];
            foreach (is_array($vs['device_types']) ? $vs['device_types'] : [] as $dt) {
                if (is_array($dt) && ! empty($dt['id'])) {
                    $keys[] = 'dt:'.$dt['id'];
                }
            }
            $platName = strtolower(trim((string) ($vs['software']['platform']['name'] ?? $vs['platform']['name'] ?? '')));
            if ($platName !== '') {
                $keys[] = 'plat:'.$platName;
            }
            foreach ($keys as $k) {
                $validSetByKey[$k][$swId] = true;
                if (! empty($vs['preferred'])) {
                    $preferredByKey[$k] = ['id' => $swId, 'version' => $ver];
                }
            }
        }

        $cveBySwId = [];
        foreach ($cves as $cve) {
            if (! is_array($cve) || ! array_key_exists('affected_softwares', $cve)) {
                continue;
            }
            foreach (is_array($cve['affected_softwares']) ? $cve['affected_softwares'] : [] as $sw) {
                $swId = trim((string) (is_array($sw) ? ($sw['id'] ?? '') : ''));
                if ($swId !== '') {
                    $cveBySwId[$swId] = ($cveBySwId[$swId] ?? 0) + 1;
                }
            }
        }

        $maintSites = [];
        foreach ($nbDevices as $raw) {
            $st = strtolower(trim((string) ($raw['status']['name'] ?? $raw['status']['label'] ?? '')));
            $loc = trim((string) ($raw['location']['name'] ?? $raw['location']['display'] ?? ''));
            if ($st === 'maintenance' && $loc !== '') {
                $maintSites[$loc] = true;
            }
        }

        $rows = [];
        foreach ($nbDevices as $raw) {
            $norm = DeviceMatcher::normalizeDevice($raw, $baseUrl);
            $dtKey = $norm['device_type_id'] !== '' ? 'dt:'.$norm['device_type_id'] : '';
            $platKey = $norm['platform'] !== '' ? 'plat:'.strtolower($norm['platform']) : '';
            $targetMeta = ($dtKey !== '' && isset($preferredByKey[$dtKey])) ? $preferredByKey[$dtKey] : ($preferredByKey[$platKey] ?? null);
            $validSet = ($dtKey !== '' && isset($validSetByKey[$dtKey])) ? $validSetByKey[$dtKey] : ($validSetByKey[$platKey] ?? []);
            if ($targetMeta === null && $validSet === []) {
                continue;
            }

            $curSwId = trim((string) ($norm['software_version_id'] ?? ''));
            $curVer = trim((string) $norm['software_version']);
            $targetId = $targetMeta['id'] ?? '';
            $target = $targetMeta['version'] ?? '';
            $isApproved = $curSwId !== '' && (isset($validSet[$curSwId]) || ($targetId !== '' && $curSwId === $targetId));
            $locId = (string) ($norm['location_id'] ?? '');
            $country = $locHierarchy[$locId]['country'] ?? '';
            $inMaint = strcasecmp((string) $norm['status'], 'Maintenance') === 0 || isset($maintSites[$norm['location']]);

            $rows[] = [
                'name' => $norm['name'],
                'url' => $norm['ui_url'],
                'vendor' => $norm['manufacturer'],
                'model' => $norm['model'],
                'location' => $norm['location'],
                'country' => $country,
                'status' => $norm['status'],
                'in_maintenance' => $inMaint,
                'current_fw' => $curVer !== '' ? $curVer : 'Unknown',
                'target_fw' => $target !== '' ? $target : '—',
                'approved' => $isApproved,
                'cve_count' => $curSwId !== '' ? (int) ($cveBySwId[$curSwId] ?? 0) : 0,
            ];
        }

        usort($rows, static fn (array $a, array $b): int => ((int) $a['approved'] <=> (int) $b['approved'])
            ?: ($b['cve_count'] <=> $a['cve_count'])
            ?: strcasecmp($a['location'], $b['location']));

        return $rows;
    }

    /**
     * Risk-based CVE Exposure Prioritization (0-100 risk score).
     * Returns only the sliced top-50 list for backwards compatibility; use `prioritizeCveExposureWithMeta()` for totals.
     *
     * @param list<array<string, mixed>>          $cves
     * @param list<array<string, mixed>>          $nbDevices
     * @param list<array<string, mixed>>          $validatedSw
     * @param array<string, array<string,string>> $locHierarchy
     * @param callable(array<string, mixed>, array<string, string>, string): array<string, mixed> $metaExtractor
     * @return list<array<string, mixed>>
     */
    public static function prioritizeCveExposure(
        array $cves,
        array $nbDevices,
        array $validatedSw,
        array $locHierarchy,
        string $baseUrl,
        callable $metaExtractor,
        string $exploitedCustomField = ''
    ): array {
        return self::prioritizeCveExposureWithMeta(
            $cves,
            $nbDevices,
            $validatedSw,
            $locHierarchy,
            $baseUrl,
            $metaExtractor,
            $exploitedCustomField
        )['findings'];
    }

    /**
     * Risk-based CVE Exposure Prioritization with real pre-slice totals and separate counts
     * for unlinked CVEs and CVEs whose `affected_softwares` M2M field was omitted by Nautobot.
     *
     * @param list<array<string, mixed>>          $cves
     * @param list<array<string, mixed>>          $nbDevices
     * @param list<array<string, mixed>>          $validatedSw
     * @param array<string, array<string,string>> $locHierarchy
     * @param callable(array<string, mixed>, array<string, string>, string): array<string, mixed> $metaExtractor
     * @return array{findings:list<array<string,mixed>>,total_findings:int,p0_count:int,p1_count:int,with_fix_count:int,unlinked_cves:int,not_affecting_cves:int,unknown_m2m_cves:int,devices_without_software:int}
     */
    public static function prioritizeCveExposureWithMeta(
        array $cves,
        array $nbDevices,
        array $validatedSw,
        array $locHierarchy,
        string $baseUrl,
        callable $metaExtractor,
        string $exploitedCustomField = ''
    ): array {
        $devsBySwId = [];
        $devicesWithoutSoftware = 0;
        foreach ($nbDevices as $raw) {
            $norm = DeviceMatcher::normalizeDevice($raw, $baseUrl);
            $locId = (string) ($norm['location_id'] ?? '');
            $meta = $metaExtractor($norm, $locHierarchy[$locId] ?? [], '');
            $norm = array_merge($norm, $meta);
            $swId = trim((string) ($norm['software_version_id'] ?? ''));
            if ($swId !== '') {
                $devsBySwId[$swId][] = $norm;
            } else {
                $devicesWithoutSoftware++;
            }
        }

        if ($cves === []) {
            return [
                'findings' => [],
                'total_findings' => 0,
                'p0_count' => 0,
                'p1_count' => 0,
                'with_fix_count' => 0,
                'unlinked_cves' => 0,
                'not_affecting_cves' => 0,
                'unknown_m2m_cves' => 0,
                'devices_without_software' => $devicesWithoutSoftware,
            ];
        }

        $preferredPlatforms = [];
        foreach ($validatedSw as $vs) {
            if (! empty($vs['preferred'])) {
                $p = strtolower(trim((string) ($vs['software']['platform']['name'] ?? $vs['platform']['name'] ?? '')));
                $v = trim((string) ($vs['software']['version'] ?? $vs['software_version']['version'] ?? ''));
                if ($p !== '' && $v !== '') {
                    $preferredPlatforms[$p] = $v;
                }
            }
        }

        $cfName = trim($exploitedCustomField);
        $findings = [];
        $unlinkedCves = 0;
        $notAffectingCves = 0;
        $unknownM2mCves = 0;

        foreach ($cves as $cve) {
            if (! is_array($cve)) {
                continue;
            }
            $cveName = trim((string) ($cve['name'] ?? $cve['display'] ?? 'CVE'));
            $cvss = is_numeric($cve['cvss'] ?? null) ? (float) $cve['cvss'] : null;
            // Never guess exploitation from free-text descriptions; only honor an explicitly configured custom field.
            $knownExploited = $cfName !== ''
                && is_array($cve['custom_fields'] ?? null)
                && ! empty($cve['custom_fields'][$cfName]);
            $fixAvailable = ! empty($cve['fix']) || ! empty($cve['fixed_software']);

            if (! array_key_exists('affected_softwares', $cve)) {
                $unknownM2mCves++;
                continue;
            }

            $swIds = [];
            foreach (is_array($cve['affected_softwares']) ? $cve['affected_softwares'] : [] as $sw) {
                $swId = trim((string) (is_array($sw) ? ($sw['id'] ?? '') : ''));
                if ($swId !== '') {
                    $swIds[] = $swId;
                }
            }
            if ($swIds === []) {
                $unlinkedCves++;
                continue;
            }

            $affectedDevs = [];
            foreach ($swIds as $swId) {
                if (isset($devsBySwId[$swId])) {
                    foreach ($devsBySwId[$swId] as $d) {
                        $affectedDevs[$d['id'] ?: $d['name']] = $d;
                    }
                }
            }

            if ($affectedDevs === []) {
                $notAffectingCves++;
                continue;
            }

            foreach ($affectedDevs as $dev) {
                $hasPrefFix = $fixAvailable || isset($preferredPlatforms[strtolower((string) $dev['platform'])]);
                $scored = self::scoreCveRisk(
                    $cvss,
                    $knownExploited,
                    (string) $dev['role'],
                    (string) $dev['domain'],
                    (string) $dev['environment'],
                    $hasPrefFix
                );
                $findings[] = [
                    'cve' => $cveName,
                    'cvss' => $cvss,
                    'device' => $dev['name'],
                    'device_url' => $dev['ui_url'],
                    'role' => $dev['role'] ?: '—',
                    'environment' => trim(($dev['domain'] ?: '').' '.($dev['environment'] ?: '')) ?: '—',
                    'score' => $scored['score'],
                    'priority' => $scored['priority'],
                    'factors' => $scored['factors'],
                    'fix_available' => $hasPrefFix,
                ];
            }
        }

        usort($findings, static fn (array $a, array $b): int => ($b['score'] <=> $a['score']) ?: (($b['cvss'] ?? -1.0) <=> ($a['cvss'] ?? -1.0)));

        $totalFindings = count($findings);
        $p0Count = 0;
        $p1Count = 0;
        $withFixCount = 0;
        foreach ($findings as $f) {
            $prio = (string) ($f['priority'] ?? '');
            if (str_starts_with($prio, 'P0')) {
                $p0Count++;
            } elseif (str_starts_with($prio, 'P1')) {
                $p1Count++;
            }
            if (! empty($f['fix_available'])) {
                $withFixCount++;
            }
        }

        return [
            'findings' => array_slice($findings, 0, 50),
            'total_findings' => $totalFindings,
            'p0_count' => $p0Count,
            'p1_count' => $p1Count,
            'with_fix_count' => $withFixCount,
            'unlinked_cves' => $unlinkedCves,
            'not_affecting_cves' => $notAffectingCves,
            'unknown_m2m_cves' => $unknownM2mCves,
            'devices_without_software' => $devicesWithoutSoftware,
        ];
    }

    /**
     * Pure risk scoring function (0-100) for a CVE on a specific device context.
     *
     * @return array{score:int,priority:string,factors:list<string>}
     */
    public static function scoreCveRisk(
        ?float $cvss,
        bool $knownExploited,
        string $role,
        string $domain,
        string $environment,
        bool $fixAvailable
    ): array {
        $score = $cvss !== null ? (int) round(min(10.0, max(0.0, $cvss)) * 6.0) : 0;
        $factors = [$cvss !== null ? 'CVSS '.number_format($cvss, 1) : 'no score'];

        if ($knownExploited) {
            $score += 15;
            $factors[] = 'Known Exploited';
        }
        $r = strtolower(trim($role));
        if (str_contains($r, 'firewall') || str_contains($r, 'edge') || str_contains($r, 'wan') || str_contains($r, 'border')) {
            $score += 15;
            $factors[] = 'Internet/Edge Exposure';
        } elseif (str_contains($r, 'router') || str_contains($r, 'core')) {
            $score += 8;
            $factors[] = 'Core/Router Role';
        }
        if (strcasecmp($domain, 'OT') === 0) {
            $score += 8;
            $factors[] = 'OT Criticality';
        }
        $env = strtolower(trim($environment));
        if ($env === 'production') {
            $score += 5;
            $factors[] = 'Production';
        } elseif ($env === 'laboratory' || $env === 'lab' || $env === 'staging') {
            $score -= 15;
            $factors[] = 'Isolated Lab (-15)';
        }
        if ($fixAvailable) {
            $score += 5;
            $factors[] = 'Fix Available';
        }

        $score = max(0, min(100, $score));
        $priority = $score >= 80 ? 'P0 Critical' : ($score >= 60 ? 'P1 High' : ($score >= 40 ? 'P2 Medium' : 'P3 Low'));

        return ['score' => $score, 'priority' => $priority, 'factors' => $factors];
    }
}
