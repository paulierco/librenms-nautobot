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
            $ver = trim((string) ($vs['software']['version'] ?? $vs['software_version']['version'] ?? $vs['software']['display'] ?? ''));
            if ($ver === '') {
                continue;
            }
            $keys = [];
            foreach (is_array($vs['device_types'] ?? null) ? $vs['device_types'] : [] as $dt) {
                if (is_array($dt) && ! empty($dt['id'])) {
                    $keys[] = 'dt:'.$dt['id'];
                }
            }
            $platName = strtolower(trim((string) ($vs['software']['platform']['name'] ?? $vs['platform']['name'] ?? '')));
            if ($platName !== '') {
                $keys[] = 'plat:'.$platName;
            }
            foreach ($keys as $k) {
                $validSetByKey[$k][strtolower($ver)] = true;
                if (! empty($vs['preferred'])) {
                    $preferredByKey[$k] = $ver;
                }
            }
        }

        $cveByVer = [];
        foreach ($cves as $cve) {
            foreach (is_array($cve['affected_softwares'] ?? null) ? $cve['affected_softwares'] : [] as $sw) {
                $v = strtolower(trim((string) ($sw['version'] ?? $sw['display'] ?? '')));
                if ($v !== '') {
                    $cveByVer[$v] = ($cveByVer[$v] ?? 0) + 1;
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
            $target = ($dtKey !== '' && isset($preferredByKey[$dtKey])) ? $preferredByKey[$dtKey] : ($preferredByKey[$platKey] ?? '');
            $validSet = ($dtKey !== '' && isset($validSetByKey[$dtKey])) ? $validSetByKey[$dtKey] : ($validSetByKey[$platKey] ?? []);
            if ($target === '' && $validSet === []) {
                continue;
            }

            $curVer = trim((string) $norm['software_version']);
            $isApproved = $curVer !== '' && (isset($validSet[strtolower($curVer)]) || ($target !== '' && DeviceMatcher::versionsMatch($target, $curVer)));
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
                'cve_count' => $curVer !== '' ? (int) ($cveByVer[strtolower($curVer)] ?? 0) : 0,
            ];
        }

        usort($rows, static fn (array $a, array $b): int => ((int) $a['approved'] <=> (int) $b['approved'])
            ?: ($b['cve_count'] <=> $a['cve_count'])
            ?: strcasecmp($a['location'], $b['location']));

        return $rows;
    }

    /**
     * Risk-based CVE Exposure Prioritization (0-100 risk score).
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
        callable $metaExtractor
    ): array {
        if ($cves === []) {
            return [];
        }

        $devsBySw = [];
        foreach ($nbDevices as $raw) {
            $norm = DeviceMatcher::normalizeDevice($raw, $baseUrl);
            $locId = (string) ($norm['location_id'] ?? '');
            $meta = $metaExtractor($norm, $locHierarchy[$locId] ?? [], '');
            $norm = array_merge($norm, $meta);
            $sw = strtolower(trim((string) $norm['software_version']));
            if ($sw !== '') {
                $devsBySw[$sw][] = $norm;
            }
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

        $findings = [];
        foreach ($cves as $cve) {
            $cveName = trim((string) ($cve['name'] ?? $cve['display'] ?? 'CVE'));
            $cvss = is_numeric($cve['cvss'] ?? null) ? (float) $cve['cvss'] : 5.0;
            $desc = strtolower(trim((string) ($cve['description'] ?? '').' '.(string) ($cve['comments'] ?? '')));
            $knownExploited = str_contains($desc, 'kev') || str_contains($desc, 'exploited') || ! empty($cve['known_exploited']);
            $fixAvailable = ! empty($cve['fix']) || ! empty($cve['fixed_software']);

            $affectedDevs = [];
            foreach (is_array($cve['affected_softwares'] ?? null) ? $cve['affected_softwares'] : [] as $sw) {
                $v = strtolower(trim((string) ($sw['version'] ?? $sw['display'] ?? '')));
                if ($v !== '' && isset($devsBySw[$v])) {
                    foreach ($devsBySw[$v] as $d) {
                        $affectedDevs[$d['id'] ?: $d['name']] = $d;
                    }
                }
            }

            if ($affectedDevs === []) {
                $scored = self::scoreCveRisk($cvss, $knownExploited, '', '', '', $fixAvailable);
                $findings[] = [
                    'cve' => $cveName,
                    'cvss' => $cvss,
                    'device' => 'Fleet advisory',
                    'device_url' => '',
                    'role' => '—',
                    'environment' => '—',
                    'score' => $scored['score'],
                    'priority' => $scored['priority'],
                    'factors' => $scored['factors'],
                    'fix_available' => $fixAvailable,
                ];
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

        usort($findings, static fn (array $a, array $b): int => ($b['score'] <=> $a['score']) ?: ($b['cvss'] <=> $a['cvss']));

        return array_slice($findings, 0, 50);
    }

    /**
     * Pure risk scoring function (0-100) for a CVE on a specific device context.
     *
     * @return array{score:int,priority:string,factors:list<string>}
     */
    public static function scoreCveRisk(
        float $cvss,
        bool $knownExploited,
        string $role,
        string $domain,
        string $environment,
        bool $fixAvailable
    ): array {
        $score = (int) round(min(10.0, max(0.0, $cvss)) * 6.0);
        $factors = ['CVSS '.number_format($cvss, 1)];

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
