<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Services;

use Throwable;

/**
 * Classifies Nautobot Golden Config compliance rules into standard operational/security categories
 * and persists daily fleet compliance percentage snapshots for historical trend visualization.
 */
final class ComplianceTrendStore
{
    private const MAX_DAYS = 90;

    /** Classify a Golden Config rule/feature name into a standard compliance category. */
    public static function classifyCategory(string $ruleName): string
    {
        $s = strtolower(trim($ruleName));
        if ($s === '') {
            return 'Base / Other';
        }
        $patterns = [
            'NTP' => '/\b(ntp|clock|time|sntp)\b/',
            'SNMPv3' => '/\b(snmp|snmpv3)\b/',
            'RADIUS / TACACS+' => '/\b(radius|tacacs)\b/',
            'Syslog' => '/\b(syslog|logging)\b/',
            'AAA' => '/\b(aaa|authentication|authorization)\b/',
            'SSH' => '/\b(ssh|vty|crypto|tls)\b/',
            'Management ACLs' => '/\b(acl|access[-_ ]?list|mgmt|management[-_ ]?access)\b/',
            '802.1X' => '/(802\.1x|\bdot1x\b|\bnac\b|\bmab\b)/',
            'Spanning Tree' => '/\b(stp|rstp|mstp|spanning[-_ ]?tree|bpdu)\b/',
            'Routing Security' => '/\b(bgp|ospf|isis|routing|urpf|rpki|prefix[-_ ]?list)\b/',
            'Firmware Standards' => '/\b(firmware|software|image|version|os[-_ ]?standard)\b/',
        ];
        foreach ($patterns as $cat => $regex) {
            if (preg_match($regex, $s)) {
                return $cat;
            }
        }

        return 'Base / Other';
    }

    /**
     * Compute per-category compliance breakdown across Golden Config compliance records.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array{category:string,total:int,compliant:int,non_compliant:int,pct:int}>
     */
    public static function summarizeByCategory(array $items): array
    {
        $agg = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $ruleName = trim((string) ($item['rule']['feature']['name'] ?? $item['rule']['name'] ?? $item['feature']['name'] ?? $item['display'] ?? ''));
            $cat = self::classifyCategory($ruleName);
            if (! isset($agg[$cat])) {
                $agg[$cat] = ['category' => $cat, 'total' => 0, 'compliant' => 0, 'non_compliant' => 0, 'pct' => 0];
            }
            $agg[$cat]['total']++;
            if (! empty($item['compliance'])) {
                $agg[$cat]['compliant']++;
            } else {
                $agg[$cat]['non_compliant']++;
            }
        }

        $out = [];
        foreach ($agg as $row) {
            $row['pct'] = $row['total'] > 0 ? (int) round(($row['compliant'] / $row['total']) * 100) : 0;
            $out[] = $row;
        }
        usort($out, static fn (array $a, array $b): int => $a['pct'] <=> $b['pct'] ?: strcasecmp($a['category'], $b['category']));

        return $out;
    }

    /**
     * Merge today's compliance percentage into an existing series of daily snapshots (pure/testable).
     *
     * @param list<array{date:string,pct:int}> $existing
     * @return list<array{date:string,pct:int}>
     */
    public static function mergeSnapshot(array $existing, int $overallPct, ?string $date = null): array
    {
        $day = $date ?? gmdate('Y-m-d');
        $byDate = [];
        foreach ($existing as $pt) {
            if (is_array($pt) && ! empty($pt['date']) && isset($pt['pct'])) {
                $byDate[(string) $pt['date']] = ['date' => (string) $pt['date'], 'pct' => max(0, min(100, (int) $pt['pct']))];
            }
        }
        $byDate[$day] = ['date' => $day, 'pct' => max(0, min(100, $overallPct))];
        ksort($byDate);
        $list = array_values($byDate);
        if (count($list) > self::MAX_DAYS) {
            $list = array_slice($list, -self::MAX_DAYS);
        }

        return $list;
    }

    /**
     * Persist today's fleet compliance snapshot (skipping null) and return the historical trend series.
     *
     * @return list<array{date:string,pct:int}>
     */
    public static function recordAndRead(?int $overallPct): array
    {
        $file = self::storagePath();
        $existing = [];
        if ($file !== null && is_file($file)) {
            try {
                $decoded = json_decode((string) file_get_contents($file), true);
                if (is_array($decoded)) {
                    $existing = $decoded;
                }
            } catch (Throwable) {
            }
        }
        if ($overallPct === null) {
            return $existing;
        }
        $updated = self::mergeSnapshot($existing, $overallPct);
        if ($file !== null) {
            try {
                $dir = dirname($file);
                if (! is_dir($dir)) {
                    @mkdir($dir, 0775, true);
                }
                @file_put_contents($file, (string) json_encode($updated, JSON_UNESCAPED_SLASHES));
            } catch (Throwable) {
            }
        }

        return $updated;
    }

    private static function storagePath(): ?string
    {
        if (function_exists('storage_path')) {
            try {
                return storage_path('app/nautobot-compliance/trends.json');
            } catch (Throwable) {
            }
        }

        return null;
    }
}
