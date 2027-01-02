<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tracks fleet reconciliation issues over time in `nautobot_issues` so the Fleet Overview
 * "Last 24 hours" card can highlight newly detected and no longer reported problems without
 * making extra Nautobot API calls or writing during web requests.
 */
final class IssueHistoryStore
{
    public const TABLE = 'nautobot_issues';
    public const METRICS_TABLE = 'nautobot_api_metrics';
    public const MARKER_KEY = 'issues_last_checked_at';
    public const HISTORY_VERSION_KEY = 'issues_history_version';
    public const CURRENT_HISTORY_VERSION = 2;
    public const LOCK_NAME = 'record-changes';
    public const PRUNE_DAYS = 90;
    public const STALE_HOURS = 3;
    public const MAX_LIST_ITEMS = 10;
    private const CHUNK_SIZE = 200;

    /** @var list<string> */
    public const DRIFT_ISSUE_TYPES = [
        'hardware_replacement_suspected',
        'serial_missing_in_nautobot',
        'duplicate_serial',
        'primary_ip_mismatch',
        'software_version_mismatch',
        'status_reconciliation',
    ];

    /** @var array<string, string> */
    public const TYPE_LABELS = [
        'missing_in_nautobot' => 'Missing in Nautobot',
        'ambiguous_match' => 'Ambiguous match',
        'monitoring_gap' => 'Monitoring gap',
        'hardware_replacement_suspected' => 'Hardware replacement suspected',
        'serial_missing_in_nautobot' => 'Serial missing in Nautobot',
        'serial_unavailable_snmp' => 'Serial unavailable via SNMP',
        'duplicate_serial' => 'Duplicate serial',
        'primary_ip_mismatch' => 'Primary IP mismatch',
        'software_version_mismatch' => 'Software version mismatch',
        'status_reconciliation' => 'Lifecycle status drift',
        'rack_missing' => 'Missing rack position',
        'ip_missing' => 'Missing management IP',
        'expiring_exception' => 'Expiring / expired exception',
        'other_difference' => 'Other difference',
    ];

    /**
     * Extract tracked fleet issues from a `fleetOverview()` payload.
     *
     * @param array<string, mixed> $fleet
     * @return array<string, array{issue_key:string,issue_type:string,subject:string,device_id:?int,url:?string}>
     */
    public static function extractIssuesFromFleet(array $fleet): array
    {
        $audit = is_array($fleet['audit'] ?? null) ? $fleet['audit'] : [];

        // Single source of truth: when reconciliationQueue['items'] is present, use those exact items & stable keys.
        if (isset($audit['reconciliationQueue']['items']) && is_array($audit['reconciliationQueue']['items'])) {
            $issues = [];
            foreach ($audit['reconciliationQueue']['items'] as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $key = self::clip(trim((string) ($item['issue_key'] ?? '')), 191);
                if ($key === '') {
                    continue;
                }
                $type = self::clip(trim((string) ($item['issue_type'] ?? 'drift')), 64);
                $devId = isset($item['device_id']) && is_numeric($item['device_id']) && (int) $item['device_id'] > 0 ? (int) $item['device_id'] : null;
                $url = trim((string) ($item['url'] ?? ''));
                $subject = trim((string) ($item['device'] ?? '')) ?: $key;
                $issues[$key] = [
                    'issue_key' => $key,
                    'issue_type' => $type,
                    'subject' => self::clip($subject, 255),
                    'device_id' => $devId,
                    'url' => $url !== '' ? self::clip($url, 512) : null,
                ];
            }

            return $issues;
        }

        $issues = [];

        foreach (($audit['shadowDevices'] ?? []) as $s) {
            if (! is_array($s)) {
                continue;
            }
            $devId = (int) ($s['device_id'] ?? 0);
            if ($devId <= 0) {
                continue;
            }
            $key = self::clip('missing_in_nautobot:'.$devId, 191);
            $issues[$key] = [
                'issue_key' => $key,
                'issue_type' => 'missing_in_nautobot',
                'subject' => self::clip(trim((string) ($s['hostname'] ?? '')) ?: ('Device #'.$devId), 255),
                'device_id' => $devId,
                'url' => '/device/device='.$devId.'/tab=nautobot/',
            ];
        }

        foreach (($audit['ambiguousDevices'] ?? []) as $am) {
            if (! is_array($am)) {
                continue;
            }
            $devId = (int) ($am['device_id'] ?? 0);
            if ($devId <= 0) {
                continue;
            }
            $key = self::clip('ambiguous_match:'.$devId, 191);
            $issues[$key] = [
                'issue_key' => $key,
                'issue_type' => 'ambiguous_match',
                'subject' => self::clip(trim((string) ($am['hostname'] ?? '')) ?: ('Device #'.$devId), 255),
                'device_id' => $devId,
                'url' => '/device/device='.$devId.'/tab=nautobot/',
            ];
        }

        foreach (($audit['monitoringGaps'] ?? []) as $g) {
            if (! is_array($g)) {
                continue;
            }
            $uuid = trim((string) ($g['id'] ?? ''));
            if ($uuid === '') {
                continue;
            }
            $key = self::clip('monitoring_gap:'.$uuid, 191);
            $uiUrl = trim((string) ($g['ui_url'] ?? ''));
            $issues[$key] = [
                'issue_key' => $key,
                'issue_type' => 'monitoring_gap',
                'subject' => self::clip(trim((string) ($g['name'] ?? '')) ?: $uuid, 255),
                'device_id' => null,
                'url' => $uiUrl !== '' ? self::clip($uiUrl, 512) : null,
            ];
        }

        foreach (($audit['driftDevices'] ?? []) as $d) {
            if (! is_array($d)) {
                continue;
            }
            $devId = (int) ($d['device_id'] ?? 0);
            if ($devId <= 0) {
                continue;
            }
            $subject = trim((string) ($d['hostname'] ?? ''));
            if ($subject === '') {
                $subject = trim((string) ($d['nautobot_name'] ?? ''));
            }
            if ($subject === '') {
                $subject = 'Device #'.$devId;
            }
            $cats = [];
            foreach (($d['drifts'] ?? []) as $dr) {
                if (is_array($dr) && isset($dr['category'])) {
                    $c = trim((string) $dr['category']);
                    if ($c !== '') {
                        $cats[$c] = true;
                    }
                }
            }
            if ($cats === [] && isset($d['issue_types'])) {
                $rawTypes = is_array($d['issue_types']) ? $d['issue_types'] : explode(',', (string) $d['issue_types']);
                foreach ($rawTypes as $rt) {
                    $c = trim((string) $rt);
                    if ($c !== '') {
                        $cats[$c] = true;
                    }
                }
            }
            foreach (array_keys($cats) as $cat) {
                if (! in_array($cat, self::DRIFT_ISSUE_TYPES, true)) {
                    continue;
                }
                $key = self::clip($cat.':'.$devId, 191);
                $issues[$key] = [
                    'issue_key' => $key,
                    'issue_type' => $cat,
                    'subject' => self::clip($subject, 255),
                    'device_id' => $devId,
                    'url' => '/device/device='.$devId.'/tab=nautobot/',
                ];
            }
        }

        return $issues;
    }

    /**
     * Extract accepted-exception fleet issues from `reconciliationQueue['accepted_items']`.
     *
     * @param array<string, mixed> $fleet
     * @return array<string, array{issue_key:string,issue_type:string,subject:string,device_id:?int,url:?string}>
     */
    public static function extractAcceptedIssuesFromFleet(array $fleet): array
    {
        $audit = is_array($fleet['audit'] ?? null) ? $fleet['audit'] : [];
        $items = $audit['reconciliationQueue']['accepted_items'] ?? [];
        if (! is_array($items)) {
            return [];
        }
        $out = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $key = self::clip(trim((string) ($item['issue_key'] ?? '')), 191);
            if ($key === '') {
                continue;
            }
            $type = self::clip(trim((string) ($item['issue_type'] ?? 'drift')), 64);
            $devId = isset($item['device_id']) && is_numeric($item['device_id']) && (int) $item['device_id'] > 0 ? (int) $item['device_id'] : null;
            $url = trim((string) ($item['url'] ?? ''));
            $subject = trim((string) ($item['device'] ?? '')) ?: $key;
            $out[$key] = [
                'issue_key' => $key,
                'issue_type' => $type,
                'subject' => self::clip($subject, 255),
                'device_id' => $devId,
                'url' => $url !== '' ? self::clip($url, 512) : null,
            ];
        }

        return $out;
    }

    /**
     * Pure snapshot comparison: computes inserts, updates, and 90-day prunes without touching the database.
     *
     * @param array<string, array{issue_key:string,issue_type:string,subject:string,device_id:?int,url:?string,baseline:bool,accepted?:bool,miss_count:int,first_seen_at:string,last_seen_at:string,gone_at:?string}> $existingByKey
     * @param array<string, array{issue_key:string,issue_type:string,subject:string,device_id:?int,url:?string}> $currentByKey
     * @param array<string, array{issue_key:string,issue_type:string,subject:string,device_id:?int,url:?string}> $acceptedByKey
     * @return array{
     *   inserts:list<array{issue_key:string,issue_type:string,subject:string,device_id:?int,url:?string,baseline:bool,accepted:bool,miss_count:int,first_seen_at:string,last_seen_at:string,gone_at:?string}>,
     *   updates:list<array{issue_key:string,issue_type:string,subject:string,device_id:?int,url:?string,baseline:bool,accepted:bool,miss_count:int,first_seen_at:string,last_seen_at:string,gone_at:?string}>,
     *   delete_keys:list<string>,
     *   stats:array{first_run:bool,baselined:int,new:int,reopened:int,still_open:int,pending_gone:int,gone:int,pruned:int}
     * }
     */
    public static function reconcileSnapshot(
        array $existingByKey,
        array $currentByKey,
        string $nowIso,
        bool $isFirstRun,
        int $pruneDays = self::PRUNE_DAYS,
        array $acceptedByKey = [],
        bool $isUpgradeRun = false
    ): array {
        $inserts = [];
        $updates = [];
        $deleteKeys = [];
        $stats = [
            'first_run' => $isFirstRun,
            'baselined' => 0,
            'new' => 0,
            'reopened' => 0,
            'still_open' => 0,
            'pending_gone' => 0,
            'gone' => 0,
            'pruned' => 0,
        ];

        $nowTs = strtotime($nowIso.' UTC');
        $cutoffTs = $nowTs !== false ? $nowTs - (max(1, $pruneDays) * 86400) : null;

        // Active (non-accepted) problems.
        foreach ($currentByKey as $key => $cur) {
            if (! isset($existingByKey[$key])) {
                $inserts[] = [
                    'issue_key' => $cur['issue_key'],
                    'issue_type' => $cur['issue_type'],
                    'subject' => $cur['subject'],
                    'device_id' => $cur['device_id'],
                    'url' => $cur['url'],
                    'baseline' => $isFirstRun,
                    'accepted' => false,
                    'miss_count' => 0,
                    'first_seen_at' => $nowIso,
                    'last_seen_at' => $nowIso,
                    'gone_at' => null,
                ];
                if ($isFirstRun) {
                    $stats['baselined']++;
                } else {
                    $stats['new']++;
                }
                continue;
            }

            $ex = $existingByKey[$key];
            if (! empty($ex['accepted'])) {
                // Exception ended or removed — restore with original first_seen_at, never count as new or reopened.
                $updates[] = [
                    'issue_key' => $cur['issue_key'],
                    'issue_type' => $cur['issue_type'],
                    'subject' => $cur['subject'],
                    'device_id' => $cur['device_id'],
                    'url' => $cur['url'],
                    'baseline' => (bool) $ex['baseline'],
                    'accepted' => false,
                    'miss_count' => 0,
                    'first_seen_at' => $ex['first_seen_at'],
                    'last_seen_at' => $nowIso,
                    'gone_at' => null,
                ];
                $stats['still_open']++;
                continue;
            }
            if ($ex['gone_at'] !== null) {
                $updates[] = [
                    'issue_key' => $cur['issue_key'],
                    'issue_type' => $cur['issue_type'],
                    'subject' => $cur['subject'],
                    'device_id' => $cur['device_id'],
                    'url' => $cur['url'],
                    'baseline' => false,
                    'accepted' => false,
                    'miss_count' => 0,
                    'first_seen_at' => $nowIso,
                    'last_seen_at' => $nowIso,
                    'gone_at' => null,
                ];
                $stats['reopened']++;
                continue;
            }

            $updates[] = [
                'issue_key' => $cur['issue_key'],
                'issue_type' => $cur['issue_type'],
                'subject' => $cur['subject'],
                'device_id' => $cur['device_id'],
                'url' => $cur['url'],
                'baseline' => (bool) $ex['baseline'],
                'accepted' => false,
                'miss_count' => 0,
                'first_seen_at' => $ex['first_seen_at'],
                'last_seen_at' => $nowIso,
                'gone_at' => null,
            ];
            $stats['still_open']++;
        }

        // Accepted problems: keep open with accepted=1, never counted as new/gone/reopened, preserving first_seen_at.
        foreach ($acceptedByKey as $key => $acc) {
            if (isset($currentByKey[$key])) {
                continue;
            }
            if (! isset($existingByKey[$key])) {
                $inserts[] = [
                    'issue_key' => $acc['issue_key'],
                    'issue_type' => $acc['issue_type'],
                    'subject' => $acc['subject'],
                    'device_id' => $acc['device_id'],
                    'url' => $acc['url'],
                    'baseline' => true,
                    'accepted' => true,
                    'miss_count' => 0,
                    'first_seen_at' => $nowIso,
                    'last_seen_at' => $nowIso,
                    'gone_at' => null,
                ];
                $stats['baselined']++;
                continue;
            }
            $ex = $existingByKey[$key];
            $updates[] = [
                'issue_key' => $acc['issue_key'],
                'issue_type' => $acc['issue_type'],
                'subject' => $acc['subject'],
                'device_id' => $acc['device_id'],
                'url' => $acc['url'],
                'baseline' => (bool) $ex['baseline'],
                'accepted' => true,
                'miss_count' => 0,
                'first_seen_at' => $ex['first_seen_at'],
                'last_seen_at' => $nowIso,
                'gone_at' => null,
            ];
            $stats['still_open']++;
        }

        foreach ($existingByKey as $key => $ex) {
            if (isset($currentByKey[$key]) || isset($acceptedByKey[$key])) {
                continue;
            }

            if ($ex['gone_at'] !== null) {
                if ($cutoffTs !== null) {
                    $goneTs = strtotime($ex['gone_at'].' UTC');
                    if ($goneTs !== false && $goneTs < $cutoffTs) {
                        $deleteKeys[] = $key;
                        $stats['pruned']++;
                    }
                }
                continue;
            }

            // On an upgrade version change, delete old keys that the new version no longer produces (0 gone).
            if ($isUpgradeRun) {
                $deleteKeys[] = $key;
                $stats['pruned']++;
                continue;
            }
            if ($isFirstRun) {
                continue;
            }

            // If a problem was solved while accepted, close it silently without listing it as gone.
            if (! empty($ex['accepted'])) {
                $updates[] = [
                    'issue_key' => $ex['issue_key'],
                    'issue_type' => $ex['issue_type'],
                    'subject' => $ex['subject'],
                    'device_id' => $ex['device_id'],
                    'url' => $ex['url'],
                    'baseline' => true,
                    'accepted' => true,
                    'miss_count' => 0,
                    'first_seen_at' => $ex['first_seen_at'],
                    'last_seen_at' => $ex['last_seen_at'],
                    'gone_at' => $nowIso,
                ];
                continue;
            }

            $newMiss = $ex['miss_count'] + 1;
            if ($newMiss >= 2) {
                $updates[] = [
                    'issue_key' => $ex['issue_key'],
                    'issue_type' => $ex['issue_type'],
                    'subject' => $ex['subject'],
                    'device_id' => $ex['device_id'],
                    'url' => $ex['url'],
                    'baseline' => (bool) $ex['baseline'],
                    'accepted' => false,
                    'miss_count' => $newMiss,
                    'first_seen_at' => $ex['first_seen_at'],
                    'last_seen_at' => $ex['last_seen_at'],
                    'gone_at' => $nowIso,
                ];
                $stats['gone']++;
            } else {
                $updates[] = [
                    'issue_key' => $ex['issue_key'],
                    'issue_type' => $ex['issue_type'],
                    'subject' => $ex['subject'],
                    'device_id' => $ex['device_id'],
                    'url' => $ex['url'],
                    'baseline' => (bool) $ex['baseline'],
                    'accepted' => false,
                    'miss_count' => $newMiss,
                    'first_seen_at' => $ex['first_seen_at'],
                    'last_seen_at' => $ex['last_seen_at'],
                    'gone_at' => null,
                ];
                $stats['pending_gone']++;
            }
        }

        return [
            'inserts' => $inserts,
            'updates' => $updates,
            'delete_keys' => $deleteKeys,
            'stats' => $stats,
        ];
    }

    /**
     * Check whether `truncatedDatasets` or `partialDatasets` indicates the Nautobot Devices dataset was incomplete.
     *
     * @param array<string, mixed> $fleet
     */
    public static function isDevicesDatasetTruncated(array $fleet): bool
    {
        foreach (array_merge(
            is_array($fleet['truncatedDatasets'] ?? null) ? $fleet['truncatedDatasets'] : [],
            is_array($fleet['partialDatasets'] ?? null) ? $fleet['partialDatasets'] : []
        ) as $entry) {
            $s = trim((string) $entry);
            if ($s === 'Devices' || str_starts_with($s, 'Devices (')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Extract Nautobot and LibreNMS device counts from a `fleetOverview()` payload.
     *
     * @param array<string, mixed> $fleet
     * @return array{nautobot:int,librenms:int}
     */
    public static function fleetDeviceCounts(array $fleet): array
    {
        $nbCount = is_array($fleet['devices'] ?? null)
            ? count($fleet['devices'])
            : (int) ($fleet['counts']['devices'] ?? 0);

        $counts = is_array($fleet['counts'] ?? null) ? $fleet['counts'] : [];
        $audit = is_array($fleet['audit'] ?? null) ? $fleet['audit'] : [];
        $lnmsCount = (int) ($counts['matched_devices'] ?? ($audit['matchedCount'] ?? 0))
            + count(is_array($audit['shadowDevices'] ?? null) ? $audit['shadowDevices'] : [])
            + count(is_array($audit['ambiguousDevices'] ?? null) ? $audit['ambiguousDevices'] : []);

        return [
            'nautobot' => $nbCount,
            'librenms' => $lnmsCount,
        ];
    }

    public static function tableExists(): bool
    {
        return StateTableHelper::hasTable(self::TABLE) && StateTableHelper::hasTable(self::METRICS_TABLE);
    }

    public static function typeLabel(string $issueType): string
    {
        return self::TYPE_LABELS[$issueType] ?? ucfirst(str_replace('_', ' ', $issueType));
    }

    /**
     * Record a fresh `fleetOverview()` snapshot into `nautobot_issues` (or simulate when `$dryRun = true`).
     * Writes happen in one database transaction in chunks, along with the first-run / last-checked marker.
     *
     * @param array<string, mixed> $fleet
     * @return array{first_run:bool,baselined:int,new:int,reopened:int,still_open:int,pending_gone:int,gone:int,pruned:int,current_total:int,checked_at:string}
     */
    public static function recordFromFleet(array $fleet, bool $dryRun = false, ?int $nowTs = null): array
    {
        $ts = $nowTs ?? time();
        $nowIso = gmdate('Y-m-d H:i:s', $ts);
        $currentByKey = self::extractIssuesFromFleet($fleet);
        $acceptedByKey = self::extractAcceptedIssuesFromFleet($fleet);
        $hasAcceptedCol = StateTableHelper::hasColumn(self::TABLE, 'accepted');

        if ($dryRun) {
            $marker = DB::table(self::METRICS_TABLE)->where('metric_key', self::MARKER_KEY)->first();
            $verRow = DB::table(self::METRICS_TABLE)->where('metric_key', self::HISTORY_VERSION_KEY)->first();
            $storedVer = $verRow !== null ? (int) ($verRow->int_val ?? 0) : 0;
            $isUpgradeRun = $marker !== null && $storedVer < self::CURRENT_HISTORY_VERSION;
            $isFirstRun = $marker === null || $isUpgradeRun;
            $existingByKey = self::loadAllRows();
            $diff = self::reconcileSnapshot($existingByKey, $currentByKey, $nowIso, $isFirstRun, self::PRUNE_DAYS, $acceptedByKey, $isUpgradeRun);

            return array_merge($diff['stats'], [
                'current_total' => count($currentByKey),
                'checked_at' => $nowIso,
            ]);
        }

        /** @var array{first_run:bool,baselined:int,new:int,reopened:int,still_open:int,pending_gone:int,gone:int,pruned:int} $stats */
        $stats = DB::transaction(function () use ($currentByKey, $acceptedByKey, $hasAcceptedCol, $nowIso, $ts): array {
            $marker = DB::table(self::METRICS_TABLE)->where('metric_key', self::MARKER_KEY)->first();
            $verRow = DB::table(self::METRICS_TABLE)->where('metric_key', self::HISTORY_VERSION_KEY)->first();
            $storedVer = $verRow !== null ? (int) ($verRow->int_val ?? 0) : 0;
            $isUpgradeRun = $marker !== null && $storedVer < self::CURRENT_HISTORY_VERSION;
            $isFirstRun = $marker === null || $isUpgradeRun;
            $existingByKey = self::loadAllRows();
            $diff = self::reconcileSnapshot($existingByKey, $currentByKey, $nowIso, $isFirstRun, self::PRUNE_DAYS, $acceptedByKey, $isUpgradeRun);

            $updateCols = ['issue_type', 'subject', 'device_id', 'url', 'baseline', 'miss_count', 'first_seen_at', 'last_seen_at', 'gone_at'];
            if ($hasAcceptedCol) {
                $updateCols[] = 'accepted';
            }

            foreach (array_chunk($diff['inserts'], self::CHUNK_SIZE) as $chunk) {
                DB::table(self::TABLE)->insert(array_map(static fn (array $r): array => self::toDbRow($r, $hasAcceptedCol), $chunk));
            }

            foreach (array_chunk($diff['updates'], self::CHUNK_SIZE) as $chunk) {
                DB::table(self::TABLE)->upsert(
                    array_map(static fn (array $r): array => self::toDbRow($r, $hasAcceptedCol), $chunk),
                    ['issue_key'],
                    $updateCols
                );
            }

            foreach (array_chunk($diff['delete_keys'], self::CHUNK_SIZE) as $chunk) {
                DB::table(self::TABLE)->whereIn('issue_key', $chunk)->delete();
            }

            DB::table(self::METRICS_TABLE)->updateOrInsert(
                ['metric_key' => self::MARKER_KEY],
                [
                    'int_val' => $ts,
                    'text_val' => $nowIso,
                    'updated_at' => $nowIso,
                ]
            );
            DB::table(self::METRICS_TABLE)->updateOrInsert(
                ['metric_key' => self::HISTORY_VERSION_KEY],
                [
                    'int_val' => self::CURRENT_HISTORY_VERSION,
                    'text_val' => (string) self::CURRENT_HISTORY_VERSION,
                    'updated_at' => $nowIso,
                ]
            );

            return $diff['stats'];
        });

        return array_merge($stats, [
            'current_total' => count($currentByKey),
            'checked_at' => $nowIso,
        ]);
    }

    /**
     * Read-only summary of issues first seen or no longer reported in the last 24 hours.
     * Never writes to the database and degrades gracefully if the table is missing or a query fails.
     *
     * @return array{
     *   available:bool,
     *   recorded:bool,
     *   last_checked_at:string,
     *   stale:bool,
     *   new_count:int,
     *   new_items:list<array{subject:string,issue_type:string,type_label:string,url:?string}>,
     *   gone_count:int,
     *   gone_items:list<array{subject:string,issue_type:string,type_label:string,url:?string}>
     * }
     */
    public static function last24HoursSummary(?int $nowTs = null): array
    {
        $empty = [
            'available' => false,
            'recorded' => false,
            'last_checked_at' => '',
            'stale' => false,
            'new_count' => 0,
            'new_items' => [],
            'gone_count' => 0,
            'gone_items' => [],
        ];

        if (! StateTableHelper::hasTable(self::TABLE) || ! StateTableHelper::hasTable(self::METRICS_TABLE)) {
            return $empty;
        }

        try {
            $ts = $nowTs ?? time();
            $sinceIso = gmdate('Y-m-d H:i:s', $ts - 86400);

            $marker = DB::table(self::METRICS_TABLE)->where('metric_key', self::MARKER_KEY)->first();
            if ($marker === null) {
                return [
                    'available' => true,
                    'recorded' => false,
                    'last_checked_at' => '',
                    'stale' => false,
                    'new_count' => 0,
                    'new_items' => [],
                    'gone_count' => 0,
                    'gone_items' => [],
                ];
            }

            $checkedText = trim((string) ($marker->text_val ?? ''));
            $checkedTs = $checkedText !== '' ? strtotime($checkedText.' UTC') : false;
            if ($checkedTs === false) {
                $checkedTs = (int) ($marker->int_val ?? 0);
            }
            $lastCheckedDisplay = $checkedText !== ''
                ? $checkedText.' UTC'
                : ($checkedTs > 0 ? gmdate('Y-m-d H:i:s', $checkedTs).' UTC' : '');
            $stale = $checkedTs > 0 && ($ts - $checkedTs) > (self::STALE_HOURS * 3600);

            $hasAcceptedCol = StateTableHelper::hasColumn(self::TABLE, 'accepted');
            $newQuery = DB::table(self::TABLE)
                ->where('baseline', 0)
                ->whereNull('gone_at')
                ->where('first_seen_at', '>=', $sinceIso);
            if ($hasAcceptedCol) {
                $newQuery->where('accepted', 0);
            }
            $newCount = (int) (clone $newQuery)->count();
            $newRows = (clone $newQuery)
                ->orderByDesc('first_seen_at')
                ->orderByDesc('id')
                ->limit(self::MAX_LIST_ITEMS)
                ->get(['subject', 'issue_type', 'url']);

            $goneQuery = DB::table(self::TABLE)
                ->whereNotNull('gone_at')
                ->where('gone_at', '>=', $sinceIso);
            if ($hasAcceptedCol) {
                $goneQuery->where('accepted', 0);
            }
            $goneCount = (int) (clone $goneQuery)->count();
            $goneRows = (clone $goneQuery)
                ->orderByDesc('gone_at')
                ->orderByDesc('id')
                ->limit(self::MAX_LIST_ITEMS)
                ->get(['subject', 'issue_type', 'url']);

            $mapRow = static function (object $row): array {
                $type = (string) ($row->issue_type ?? '');
                $rawUrl = trim((string) ($row->url ?? ''));
                $safeUrl = ($rawUrl !== '' && (str_starts_with($rawUrl, '/') || str_starts_with($rawUrl, 'http://') || str_starts_with($rawUrl, 'https://')))
                    ? $rawUrl
                    : null;

                return [
                    'subject' => (string) ($row->subject ?? ''),
                    'issue_type' => $type,
                    'type_label' => self::typeLabel($type),
                    'url' => $safeUrl,
                ];
            };

            $newItems = [];
            foreach ($newRows as $r) {
                $newItems[] = $mapRow($r);
            }
            $goneItems = [];
            foreach ($goneRows as $r) {
                $goneItems[] = $mapRow($r);
            }

            return [
                'available' => true,
                'recorded' => true,
                'last_checked_at' => $lastCheckedDisplay,
                'stale' => $stale,
                'new_count' => $newCount,
                'new_items' => $newItems,
                'gone_count' => $goneCount,
                'gone_items' => $goneItems,
            ];
        } catch (Throwable $e) {
            if (class_exists(Log::class)) {
                try {
                    Log::warning('Failed to read Nautobot Last 24 hours issue summary: '.$e->getMessage());
                } catch (Throwable) {
                }
            }

            return $empty;
        }
    }

    /**
     * @return array<string, array{issue_key:string,issue_type:string,subject:string,device_id:?int,url:?string,baseline:bool,miss_count:int,first_seen_at:string,last_seen_at:string,gone_at:?string}>
     */
    private static function loadAllRows(): array
    {
        $out = [];
        foreach (DB::table(self::TABLE)->get() as $row) {
            $key = (string) ($row->issue_key ?? '');
            if ($key === '') {
                continue;
            }
            $out[$key] = [
                'issue_key' => $key,
                'issue_type' => (string) ($row->issue_type ?? ''),
                'subject' => (string) ($row->subject ?? ''),
                'device_id' => $row->device_id !== null ? (int) $row->device_id : null,
                'url' => $row->url !== null ? (string) $row->url : null,
                'baseline' => ! empty($row->baseline),
                'accepted' => ! empty($row->accepted),
                'miss_count' => (int) ($row->miss_count ?? 0),
                'first_seen_at' => (string) ($row->first_seen_at ?? ''),
                'last_seen_at' => (string) ($row->last_seen_at ?? ''),
                'gone_at' => $row->gone_at !== null ? (string) $row->gone_at : null,
            ];
        }

        return $out;
    }

    /**
     * @param array{issue_key:string,issue_type:string,subject:string,device_id:?int,url:?string,baseline:bool,accepted?:bool,miss_count:int,first_seen_at:string,last_seen_at:string,gone_at:?string} $row
     * @return array<string, mixed>
     */
    private static function toDbRow(array $row, bool $includeAccepted = true): array
    {
        $db = [
            'issue_key' => $row['issue_key'],
            'issue_type' => $row['issue_type'],
            'subject' => $row['subject'],
            'device_id' => $row['device_id'],
            'url' => $row['url'],
            'baseline' => $row['baseline'] ? 1 : 0,
            'miss_count' => $row['miss_count'],
            'first_seen_at' => $row['first_seen_at'],
            'last_seen_at' => $row['last_seen_at'],
            'gone_at' => $row['gone_at'],
        ];
        if ($includeAccepted) {
            $db['accepted'] = ! empty($row['accepted']) ? 1 : 0;
        }

        return $db;
    }

    public static function clip(string $value, int $max): string
    {
        $clean = mb_scrub($value, 'UTF-8');

        return mb_strlen($clean, 'UTF-8') > $max ? mb_substr($clean, 0, $max, 'UTF-8') : $clean;
    }
}
