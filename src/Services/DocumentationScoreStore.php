<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Persistence for monthly documentation progress (`nautobot_doc_monthly`) and
 * accepted documentation exceptions (`nautobot_doc_exceptions`), with legacy
 * JSON fallback only when the database tables have not been migrated yet.
 */
final class DocumentationScoreStore
{
    public const EXCEPTIONS_TABLE = 'nautobot_doc_exceptions';
    public const MONTHLY_TABLE = 'nautobot_doc_monthly';
    /** Default 7-category documentation completeness weights (sum = 100). */
    public const DEFAULT_WEIGHTS = [
        'device_identity' => ['label' => 'Device identity', 'weight' => 20],
        'rack_placement' => ['label' => 'Rack placement', 'weight' => 15],
        'cable_documentation' => ['label' => 'Cable documentation', 'weight' => 25],
        'device_ownership' => ['label' => 'Device ownership', 'weight' => 10],
        'lifecycle' => ['label' => 'Lifecycle', 'weight' => 10],
        'management_addressing' => ['label' => 'Management addressing', 'weight' => 10],
        'compliance_information' => ['label' => 'Compliance information', 'weight' => 10],
    ];

    public const CURRENT_CALC_VERSION = 2;

    /**
     * Compute weighted documentation completeness score from category completion percentages (0-100 or null when not measured).
     * Unmeasured categories are excluded from the total weight. If nothing is measured, overall is null.
     *
     * @param array<string, int|float|null> $completions Map of category key => completion % (0..100) or null
     * @param array<string, int>|null       $customWeights Optional custom weight overrides
     * @param array<string, string>         $reasons Optional short explanation per unmeasured category
     * @param array<string, int>            $acceptedCounts Optional accepted-exception count per category
     * @return array{overall:?int,categories:list<array{key:string,label:string,weight:int,completion:?int,reason:?string,accepted_count:int}>,measured_keys:list<string>}
     */
    public static function computeWeightedScore(array $completions, ?array $customWeights = null, array $reasons = [], array $acceptedCounts = []): array
    {
        $rows = [];
        $measuredKeys = [];
        $weightSum = 0;
        $weightedTotal = 0.0;

        foreach (self::DEFAULT_WEIGHTS as $key => $meta) {
            $w = ($customWeights !== null && isset($customWeights[$key]) && is_numeric($customWeights[$key]))
                ? max(0, (int) $customWeights[$key])
                : $meta['weight'];
            $accCnt = max(0, (int) ($acceptedCounts[$key] ?? 0));
            $rawVal = $completions[$key] ?? null;
            if ($rawVal === null || ! is_numeric($rawVal)) {
                $reason = trim((string) ($reasons[$key] ?? ''));
                $rows[] = [
                    'key' => $key,
                    'label' => $meta['label'],
                    'weight' => $w,
                    'completion' => null,
                    'reason' => $reason !== '' ? $reason : 'Not measured.',
                    'accepted_count' => $accCnt,
                ];
                continue;
            }
            $pct = max(0, min(100, (int) round((float) $rawVal)));
            $measuredKeys[] = $key;
            $rows[] = [
                'key' => $key,
                'label' => $meta['label'],
                'weight' => $w,
                'completion' => $pct,
                'reason' => null,
                'accepted_count' => $accCnt,
            ];
            $weightSum += $w;
            $weightedTotal += $pct * $w;
        }

        sort($measuredKeys);
        $overall = $weightSum > 0 ? (int) round($weightedTotal / $weightSum) : null;

        return [
            'overall' => $overall,
            'categories' => $rows,
            'measured_keys' => $measuredKeys,
        ];
    }

    /**
     * Translate known legacy free-text exception category names to canonical internal keys.
     * Returns null when the old label is unclear (so the UI can display "Needs a category").
     */
    public static function translateLegacyCategory(string $raw): ?string
    {
        $clean = strtolower(trim($raw));
        if ($clean === '') {
            return null;
        }
        if (isset(IssueHistoryStore::TYPE_LABELS[$clean])) {
            return $clean;
        }
        $map = [
            'rack placement' => 'rack_missing',
            'missing rack' => 'rack_missing',
            'missing rack position' => 'rack_missing',
            'rack' => 'rack_missing',
            'serial' => 'serial_missing_in_nautobot',
            'serial number' => 'serial_missing_in_nautobot',
            'missing serial' => 'serial_missing_in_nautobot',
            'missing serial number' => 'serial_missing_in_nautobot',
            'serial mismatch' => 'hardware_replacement_suspected',
            'rma' => 'hardware_replacement_suspected',
            'duplicate serial' => 'duplicate_serial',
            'management ip' => 'ip_missing',
            'mgmt ip' => 'ip_missing',
            'missing management ip' => 'ip_missing',
            'primary ip mismatch' => 'primary_ip_mismatch',
            'firmware' => 'software_version_mismatch',
            'firmware mismatch' => 'software_version_mismatch',
            'software version' => 'software_version_mismatch',
            'monitoring gap' => 'monitoring_gap',
            'missing in nautobot' => 'missing_in_nautobot',
            'ambiguous match' => 'ambiguous_match',
            'lifecycle status' => 'status_reconciliation',
            'lifecycle status drift' => 'status_reconciliation',
        ];

        return $map[$clean] ?? null;
    }

    /**
     * Record the current month's overall documentation completeness snapshot (skipping null) and return up to 12 months.
     *
     * @param list<string>|null $measuredCategories
     * @return list<array{month:string,score:int,calc_version:int,measured_categories:list<string>,calculated_differently:bool,delta:?int}>
     */
    public static function recordMonthlyProgress(
        ?int $score,
        ?string $month = null,
        ?string $pathOverride = null,
        int $calcVersion = self::CURRENT_CALC_VERSION,
        ?array $measuredCategories = null
    ): array {
        $m = $month ?? gmdate('Y-m');
        $catsNorm = $measuredCategories !== null ? array_values($measuredCategories) : null;
        if ($catsNorm !== null) {
            sort($catsNorm);
        }
        if ($pathOverride === null && self::useDatabase(self::MONTHLY_TABLE)) {
            try {
                $hasMetaCols = StateTableHelper::hasColumn(self::MONTHLY_TABLE, 'calc_version')
                    && StateTableHelper::hasColumn(self::MONTHLY_TABLE, 'measured_categories');
                if ($score !== null) {
                    $row = ['month' => $m, 'score' => max(0, min(100, $score)), 'updated_at' => gmdate('Y-m-d H:i:s')];
                    $updateCols = ['score', 'updated_at'];
                    if ($hasMetaCols) {
                        $row['calc_version'] = $calcVersion;
                        $row['measured_categories'] = $catsNorm !== null ? (string) json_encode($catsNorm) : null;
                        $updateCols[] = 'calc_version';
                        $updateCols[] = 'measured_categories';
                    }
                    DB::table(self::MONTHLY_TABLE)->upsert([$row], ['month'], $updateCols);
                }
                $selectCols = $hasMetaCols ? ['month', 'score', 'calc_version', 'measured_categories'] : ['month', 'score'];
                $rows = DB::table(self::MONTHLY_TABLE)->orderBy('month')->get($selectCols);
                $out = [];
                $prev = null;
                foreach ($rows as $r) {
                    $cv = $hasMetaCols ? (int) ($r->calc_version ?? 1) : 1;
                    $mc = [];
                    if ($hasMetaCols && isset($r->measured_categories) && is_string($r->measured_categories) && trim($r->measured_categories) !== '') {
                        $dec = json_decode($r->measured_categories, true);
                        if (is_array($dec)) {
                            $mc = array_values(array_map('strval', $dec));
                            sort($mc);
                        }
                    }
                    $diff = $prev !== null && ($prev['calc_version'] !== $cv || $prev['measured_categories'] !== $mc);
                    $delta = ($prev !== null && ! $diff) ? ((int) $r->score - $prev['score']) : null;
                    $entry = [
                        'month' => (string) $r->month,
                        'score' => (int) $r->score,
                        'calc_version' => $cv,
                        'measured_categories' => $mc,
                        'calculated_differently' => $diff,
                        'delta' => $delta,
                    ];
                    $out[] = $entry;
                    $prev = $entry;
                }
                if (count($out) > 12) {
                    $out = array_slice($out, -12);
                }

                return $out;
            } catch (Throwable $e) {
                self::logError('recordMonthlyProgress', $e->getMessage());

                return [];
            }
        }

        $state = self::load($pathOverride);
        $monthly = is_array($state['monthly'] ?? null) ? $state['monthly'] : [];
        if ($score !== null) {
            $monthly[$m] = max(0, min(100, $score));
            ksort($monthly);
            if (count($monthly) > 12) {
                $monthly = array_slice($monthly, -12, null, true);
            }
            $state['monthly'] = $monthly;
            self::save($state, $pathOverride);
        }

        $out = [];
        $prevScore = null;
        foreach ($monthly as $ym => $val) {
            $iv = (int) $val;
            $out[] = [
                'month' => (string) $ym,
                'score' => $iv,
                'calc_version' => 1,
                'measured_categories' => [],
                'calculated_differently' => false,
                'delta' => $prevScore !== null ? ($iv - $prevScore) : null,
            ];
            $prevScore = $iv;
        }

        return $out;
    }

    /**
     * Add or update an accepted documentation exception (e.g. legacy unmanaged device without rack or serial).
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function addException(array $input, ?string $pathOverride = null): array
    {
        $existingId = trim((string) ($input['id'] ?? ''));
        $id = $existingId !== '' ? $existingId : ('exc-'.substr(md5(uniqid('', true)), 0, 8));
        $targetType = trim((string) ($input['target_type'] ?? ''));
        $targetId = trim((string) ($input['target_id'] ?? ''));
        $entry = [
            'id' => $id,
            'target' => trim((string) ($input['target'] ?? '')),
            'target_type' => $targetType !== '' ? $targetType : null,
            'target_id' => $targetId !== '' ? $targetId : null,
            'category' => trim((string) ($input['category'] ?? 'General')),
            'reason' => trim((string) ($input['reason'] ?? '')),
            'owner' => trim((string) ($input['owner'] ?? '')),
            'expires_at' => trim((string) ($input['expires_at'] ?? '')),
            'created_at' => gmdate('Y-m-d'),
        ];

        if ($pathOverride === null && self::useDatabase(self::EXCEPTIONS_TABLE)) {
            $row = [
                'id' => $entry['id'],
                'target' => mb_substr($entry['target'], 0, 255, 'UTF-8'),
                'category' => mb_substr($entry['category'], 0, 128, 'UTF-8'),
                'reason' => $entry['reason'],
                'owner' => mb_substr($entry['owner'], 0, 128, 'UTF-8'),
                'expires_at' => $entry['expires_at'] !== '' ? mb_substr($entry['expires_at'], 0, 32, 'UTF-8') : null,
                'created_at' => $entry['created_at'],
            ];
            $updateCols = ['target', 'category', 'reason', 'owner', 'expires_at'];
            if (StateTableHelper::hasColumn(self::EXCEPTIONS_TABLE, 'target_type')) {
                $row['target_type'] = $entry['target_type'] !== null ? mb_substr($entry['target_type'], 0, 32, 'UTF-8') : null;
                $updateCols[] = 'target_type';
            }
            if (StateTableHelper::hasColumn(self::EXCEPTIONS_TABLE, 'target_id')) {
                $row['target_id'] = $entry['target_id'] !== null ? mb_substr($entry['target_id'], 0, 191, 'UTF-8') : null;
                $updateCols[] = 'target_id';
            }
            if ($existingId !== '') {
                DB::table(self::EXCEPTIONS_TABLE)->upsert([$row], ['id'], $updateCols);
            } else {
                DB::table(self::EXCEPTIONS_TABLE)->insert($row);
            }

            return $entry;
        }

        $state = self::load($pathOverride);
        $list = is_array($state['exceptions'] ?? null) ? $state['exceptions'] : [];
        if ($existingId !== '') {
            $list = array_values(array_filter($list, static fn (array $e): bool => (string) ($e['id'] ?? '') !== $existingId));
        }
        $list[] = $entry;
        $state['exceptions'] = $list;
        self::save($state, $pathOverride);

        return $entry;
    }

    public static function removeException(string $id, ?string $pathOverride = null): bool
    {
        if ($pathOverride === null && self::useDatabase(self::EXCEPTIONS_TABLE)) {
            return DB::table(self::EXCEPTIONS_TABLE)->where('id', $id)->delete() > 0;
        }

        $state = self::load($pathOverride);
        $list = is_array($state['exceptions'] ?? null) ? $state['exceptions'] : [];
        $next = array_values(array_filter($list, static fn (array $e): bool => (string) ($e['id'] ?? '') !== $id));
        if (count($next) === count($list)) {
            return false;
        }
        $state['exceptions'] = $next;
        self::save($state, $pathOverride);

        return true;
    }

    /**
     * Evaluate exception expiry in the LibreNMS timezone, valid through 23:59:59 of that local day.
     *
     * @return array{status:string,days_left:?int}
     */
    public static function evaluateExpiry(string $expiresAt, ?int $nowTs = null, ?string $tz = null): array
    {
        $exp = trim($expiresAt);
        if ($exp === '') {
            return ['status' => 'active', 'days_left' => null];
        }
        $tzName = trim((string) ($tz ?? ''));
        if ($tzName === '' && function_exists('config')) {
            try {
                $tzName = trim((string) config('app.timezone', ''));
            } catch (Throwable) {
                $tzName = '';
            }
        }
        if ($tzName === '') {
            $tzName = date_default_timezone_get() ?: 'UTC';
        }
        try {
            $zone = new \DateTimeZone($tzName);
        } catch (Throwable) {
            $zone = new \DateTimeZone('UTC');
        }
        $now = $nowTs ?? time();
        $nowDt = (new \DateTimeImmutable('@'.$now))->setTimezone($zone);
        // Parse YYYY-MM-DD (or full date string) and extend to end of that local calendar day (23:59:59).
        if (preg_match('/\A(\d{4}-\d{2}-\d{2})\z/', $exp, $m)) {
            $endDt = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $m[1].' 23:59:59', $zone);
        } else {
            try {
                $parsed = new \DateTimeImmutable($exp, $zone);
                $endDt = $parsed->setTimezone($zone)->setTime(23, 59, 59);
            } catch (Throwable) {
                return ['status' => 'active', 'days_left' => null];
            }
        }
        if (! $endDt instanceof \DateTimeImmutable) {
            return ['status' => 'active', 'days_left' => null];
        }
        if ($nowDt->getTimestamp() > $endDt->getTimestamp()) {
            $daysPast = (int) floor(($endDt->getTimestamp() - $nowDt->getTimestamp()) / 86400);

            return ['status' => 'expired', 'days_left' => min(-1, $daysPast)];
        }
        $todayStart = $nowDt->setTime(0, 0, 0);
        $expStart = $endDt->setTime(0, 0, 0);
        $daysLeft = (int) round(($expStart->getTimestamp() - $todayStart->getTimestamp()) / 86400);

        return ['status' => $daysLeft <= 30 ? 'expiring' : 'active', 'days_left' => $daysLeft];
    }

    /**
     * Allowed exception target_type values for a canonical issue category.
     *
     * @return list<string>
     */
    public static function allowedTargetTypesForCategory(string $categoryKey): array
    {
        $cat = strtolower(trim($categoryKey));

        return match ($cat) {
            'rack_missing', 'ip_missing' => ['site', 'stack', 'nautobot_device'],
            'monitoring_gap' => ['stack', 'nautobot_device'],
            'missing_in_nautobot', 'ambiguous_match' => ['librenms_device'],
            'expiring_exception' => [],
            default => ['nautobot_device'],
        };
    }

    /**
     * Check whether an active/expiring exception strictly matches a queue item's category and target.
     * Matches by stored target_type + target_id first; falls back to name(s) only for legacy rows without an ID.
     *
     * @param array<string, mixed> $exception
     * @param list<string>|null    $legacyNames
     */
    public static function exceptionMatchesItem(
        array $exception,
        string $category,
        string $target,
        ?string $targetType = null,
        ?string $targetId = null,
        ?array $legacyNames = null
    ): bool {
        $status = strtolower(trim((string) ($exception['status'] ?? 'active')));
        if ($status === 'expired') {
            return false;
        }
        $exCat = array_key_exists('category_key', $exception)
            ? $exception['category_key']
            : self::translateLegacyCategory((string) ($exception['category'] ?? ''));
        if (! is_string($exCat) || trim($exCat) === '') {
            return false;
        }
        if (strtolower(trim($exCat)) !== strtolower(trim($category))) {
            return false;
        }

        $exType = strtolower(trim((string) ($exception['target_type'] ?? '')));
        $exId = trim((string) ($exception['target_id'] ?? ''));
        if ($exType !== '' && $exId !== '') {
            $itemType = strtolower(trim((string) ($targetType ?? '')));
            $itemId = trim((string) ($targetId ?? ''));
            if ($itemType === '' || $itemId === '') {
                return false;
            }
            if ($exType === 'site' && $itemType === 'site') {
                return strtolower($exId) === strtolower($itemId);
            }

            return $exType === $itemType && $exId === $itemId;
        }

        $exTarget = strtolower(trim((string) ($exception['target'] ?? '')));
        if ($exTarget === '') {
            return false;
        }

        $candidates = [];
        $tLow = strtolower(trim($target));
        if ($tLow !== '') {
            $candidates[$tLow] = true;
        }
        if ($legacyNames !== null) {
            foreach ($legacyNames as $ln) {
                $lnLow = strtolower(trim((string) $ln));
                if ($lnLow !== '') {
                    $candidates[$lnLow] = true;
                }
            }
        }

        return isset($candidates[$exTarget]);
    }

    /**
     * Return all accepted exceptions classified as active, expiring (<= 30 days), or expired.
     *
     * @return array{all:list<array<string,mixed>>,active_count:int,expiring_count:int,expired_count:int}
     */
    public static function listExceptions(?string $todayYmd = null, ?string $pathOverride = null): array
    {
        $raw = [];
        if ($pathOverride === null && self::useDatabase(self::EXCEPTIONS_TABLE)) {
            try {
                foreach (DB::table(self::EXCEPTIONS_TABLE)->orderBy('created_at')->get() as $r) {
                    $raw[] = [
                        'id' => (string) $r->id,
                        'target' => (string) $r->target,
                        'target_type' => property_exists($r, 'target_type') ? ($r->target_type !== null ? (string) $r->target_type : null) : null,
                        'target_id' => property_exists($r, 'target_id') ? ($r->target_id !== null ? (string) $r->target_id : null) : null,
                        'category' => (string) $r->category,
                        'reason' => (string) $r->reason,
                        'owner' => (string) $r->owner,
                        'expires_at' => (string) ($r->expires_at ?? ''),
                        'created_at' => (string) ($r->created_at ?? ''),
                    ];
                }
            } catch (Throwable $e) {
                self::logError('listExceptions', $e->getMessage());
            }
        } else {
            $state = self::load($pathOverride);
            $raw = is_array($state['exceptions'] ?? null) ? $state['exceptions'] : [];
        }
        $nowTs = $todayYmd !== null ? (strtotime($todayYmd.' 12:00:00') ?: time()) : time();

        $all = [];
        $active = 0;
        $expiring = 0;
        $expired = 0;

        foreach ($raw as $e) {
            if (! is_array($e)) {
                continue;
            }
            $eval = self::evaluateExpiry((string) ($e['expires_at'] ?? ''), $nowTs);
            $status = $eval['status'];
            if ($status === 'expired') {
                $expired++;
            } elseif ($status === 'expiring') {
                $expiring++;
            } else {
                $active++;
            }
            $canonicalCat = self::translateLegacyCategory((string) ($e['category'] ?? ''));
            $e['category_key'] = $canonicalCat;
            $e['needs_category'] = $canonicalCat === null;
            $e['status'] = $status;
            $e['days_left'] = $eval['days_left'];
            $all[] = $e;
        }

        return [
            'all' => $all,
            'active_count' => $active,
            'expiring_count' => $expiring,
            'expired_count' => $expired,
        ];
    }

    /** @return array<string, mixed> */
    private static function load(?string $pathOverride = null): array
    {
        $path = $pathOverride ?? self::defaultPath();
        if ($path === '' || ! is_file($path)) {
            return [];
        }
        try {
            $raw = @file_get_contents($path);
            $decoded = is_string($raw) ? json_decode($raw, true) : null;

            return is_array($decoded) ? $decoded : [];
        } catch (Throwable) {
            return [];
        }
    }

    /** @param array<string, mixed> $state */
    private static function save(array $state, ?string $pathOverride = null): void
    {
        $path = $pathOverride ?? self::defaultPath();
        if ($path === '') {
            return;
        }
        try {
            $dir = dirname($path);
            if (! is_dir($dir)) {
                @mkdir($dir, 0750, true);
            }
            $json = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            if (is_string($json)) {
                @file_put_contents($path, $json, LOCK_EX);
            }
        } catch (Throwable) {
        }
    }

    /**
     * Import legacy `doc-score.json` into `nautobot_doc_exceptions` and `nautobot_doc_monthly`
     * inside a DB transaction. Renames to `.migrated` only after commit succeeds.
     * Damaged or unreadable files are NEVER overwritten or deleted.
     */
    public static function importLegacyJson(?string $pathOverride = null): bool
    {
        $path = $pathOverride ?? self::defaultPath();
        if ($path === '' || ! is_file($path)) {
            return true;
        }
        if (! self::useDatabase(self::EXCEPTIONS_TABLE) || ! self::useDatabase(self::MONTHLY_TABLE)) {
            return false;
        }
        $raw = @file_get_contents($path);
        if (! is_string($raw) || trim($raw) === '') {
            self::logError('importLegacyJson', "Unreadable or empty legacy file (kept in place): {$path}");

            return false;
        }
        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            self::logError('importLegacyJson', "Invalid JSON in legacy file (kept in place): {$path}");

            return false;
        }
        try {
            DB::transaction(static function () use ($decoded): void {
                foreach (is_array($decoded['exceptions'] ?? null) ? $decoded['exceptions'] : [] as $ex) {
                    if (! is_array($ex) || empty($ex['id'])) {
                        continue;
                    }
                    DB::table(self::EXCEPTIONS_TABLE)->updateOrInsert(
                        ['id' => (string) $ex['id']],
                        [
                            'target' => mb_substr(trim((string) ($ex['target'] ?? '')), 0, 255, 'UTF-8'),
                            'category' => mb_substr(trim((string) ($ex['category'] ?? 'General')), 0, 128, 'UTF-8'),
                            'reason' => trim((string) ($ex['reason'] ?? '')),
                            'owner' => mb_substr(trim((string) ($ex['owner'] ?? '')), 0, 128, 'UTF-8'),
                            'expires_at' => trim((string) ($ex['expires_at'] ?? '')) !== '' ? mb_substr(trim((string) $ex['expires_at']), 0, 32, 'UTF-8') : null,
                            'created_at' => trim((string) ($ex['created_at'] ?? '')),
                        ]
                    );
                }
                foreach (is_array($decoded['monthly'] ?? null) ? $decoded['monthly'] : [] as $ym => $val) {
                    if (! is_string($ym) || ! preg_match('/\A\d{4}-\d{2}\z/', $ym) || ! is_numeric($val)) {
                        continue;
                    }
                    DB::table(self::MONTHLY_TABLE)->insertOrIgnore([
                        'month' => $ym,
                        'score' => max(0, min(100, (int) $val)),
                        'updated_at' => gmdate('Y-m-d H:i:s'),
                    ]);
                }
            });
            @rename($path, $path.'.migrated');

            return true;
        } catch (Throwable $e) {
            self::logError('importLegacyJson', "Failed importing {$path}: ".$e->getMessage());

            return false;
        }
    }

    /** Return the legacy JSON path if it still exists (either damaged or not yet imported). */
    public static function hasDamagedLegacyFile(?string $pathOverride = null): ?string
    {
        $path = $pathOverride ?? self::defaultPath();
        if ($path === '' || ! is_file($path)) {
            return null;
        }

        return $path;
    }

    private static function useDatabase(string $table): bool
    {
        return class_exists(DB::class) && StateTableHelper::hasTable($table);
    }

    private static function logError(string $op, string $msg): void
    {
        if (class_exists(Log::class)) {
            try {
                Log::warning('DocumentationScoreStore '.$op.': '.$msg);
            } catch (Throwable) {
            }
        }
    }

    private static function defaultPath(): string
    {
        if (function_exists('storage_path')) {
            try {
                return storage_path('app/nautobot-metrics/doc-score.json');
            } catch (Throwable) {
            }
        }

        return '';
    }
}
