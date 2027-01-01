<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Services;

use Throwable;

/**
 * Zero-migration persistence (`storage/app/nautobot-metrics/doc-score.json`) for:
 * - Monthly fleet documentation completeness progress (`YYYY-MM` -> score %).
 * - Accepted documentation exceptions with owner and expiration date (flagging expiring <= 30d).
 */
final class DocumentationScoreStore
{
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

    /**
     * Compute weighted documentation completeness score from category completion percentages (0-100 or null when not measured).
     * Unmeasured categories are excluded from the total weight. If nothing is measured, overall is null.
     *
     * @param array<string, int|float|null> $completions Map of category key => completion % (0..100) or null
     * @param array<string, int>|null       $customWeights Optional custom weight overrides
     * @param array<string, string>         $reasons Optional short explanation per unmeasured category
     * @return array{overall:?int,categories:list<array{key:string,label:string,weight:int,completion:?int,reason:?string}>}
     */
    public static function computeWeightedScore(array $completions, ?array $customWeights = null, array $reasons = []): array
    {
        $rows = [];
        $weightSum = 0;
        $weightedTotal = 0.0;

        foreach (self::DEFAULT_WEIGHTS as $key => $meta) {
            $w = ($customWeights !== null && isset($customWeights[$key]) && is_numeric($customWeights[$key]))
                ? max(0, (int) $customWeights[$key])
                : $meta['weight'];
            $rawVal = $completions[$key] ?? null;
            if ($rawVal === null || ! is_numeric($rawVal)) {
                $reason = trim((string) ($reasons[$key] ?? ''));
                $rows[] = [
                    'key' => $key,
                    'label' => $meta['label'],
                    'weight' => $w,
                    'completion' => null,
                    'reason' => $reason !== '' ? $reason : 'Not measured.',
                ];
                continue;
            }
            $pct = max(0, min(100, (int) round((float) $rawVal)));
            $rows[] = [
                'key' => $key,
                'label' => $meta['label'],
                'weight' => $w,
                'completion' => $pct,
                'reason' => null,
            ];
            $weightSum += $w;
            $weightedTotal += $pct * $w;
        }

        $overall = $weightSum > 0 ? (int) round($weightedTotal / $weightSum) : null;

        return [
            'overall' => $overall,
            'categories' => $rows,
        ];
    }

    /** Record the current month's overall documentation completeness snapshot (skipping null) and return up to 12 months. @return list<array{month:string,score:int}> */
    public static function recordMonthlyProgress(?int $score, ?string $month = null, ?string $pathOverride = null): array
    {
        $m = $month ?? gmdate('Y-m');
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
        foreach ($monthly as $ym => $val) {
            $out[] = ['month' => (string) $ym, 'score' => (int) $val];
        }

        return $out;
    }

    /**
     * Add an accepted documentation exception (e.g. legacy unmanaged device without rack or serial).
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function addException(array $input, ?string $pathOverride = null): array
    {
        $state = self::load($pathOverride);
        $list = is_array($state['exceptions'] ?? null) ? $state['exceptions'] : [];
        $id = 'exc-'.substr(md5(uniqid('', true)), 0, 8);
        $entry = [
            'id' => $id,
            'target' => trim((string) ($input['target'] ?? '')),
            'category' => trim((string) ($input['category'] ?? 'General')),
            'reason' => trim((string) ($input['reason'] ?? '')),
            'owner' => trim((string) ($input['owner'] ?? '')),
            'expires_at' => trim((string) ($input['expires_at'] ?? '')),
            'created_at' => gmdate('Y-m-d'),
        ];
        $list[] = $entry;
        $state['exceptions'] = $list;
        self::save($state, $pathOverride);

        return $entry;
    }

    public static function removeException(string $id, ?string $pathOverride = null): bool
    {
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
     * Check whether an active/expiring exception strictly matches a queue item's category and target.
     *
     * @param array<string, mixed> $exception
     */
    public static function exceptionMatchesItem(array $exception, string $category, string $target): bool
    {
        $status = strtolower(trim((string) ($exception['status'] ?? 'active')));
        if ($status === 'expired') {
            return false;
        }
        $exCat = strtolower(trim((string) ($exception['category'] ?? '')));
        $exTarget = strtolower(trim((string) ($exception['target'] ?? '')));
        if ($exCat === '' || $exTarget === '') {
            return false;
        }

        return $exCat === strtolower(trim($category))
            && $exTarget === strtolower(trim($target));
    }

    /**
     * Return all accepted exceptions classified as active, expiring (<= 30 days), or expired.
     *
     * @return array{all:list<array<string,mixed>>,active_count:int,expiring_count:int,expired_count:int}
     */
    public static function listExceptions(?string $todayYmd = null, ?string $pathOverride = null): array
    {
        $state = self::load($pathOverride);
        $raw = is_array($state['exceptions'] ?? null) ? $state['exceptions'] : [];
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
