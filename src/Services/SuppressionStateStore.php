<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tracks plugin-owned alert suppression reasons per LibreNMS device and provides
 * non-blocking file locks for sync commands.
 *
 * Ownership rules:
 * - Only `nautobot_status` can own or clear LibreNMS `disable_notify`.
 * - `nautobot_maintenance` tracks AlertSchedule maintenance windows only: it never
 *   establishes `disable_notify` ownership and never blocks unmuting.
 * - `manual_preexisting` is decided when `nautobot_status` is FIRST added, from the
 *   device's `disable_notify` at that moment. An existing maintenance-only row does
 *   not decide it.
 * - Legacy 1.27.x rows containing BOTH reasons without `owned_by_status` cannot have
 *   their true ownership determined: they are never unmuted and a warning is logged.
 * - When the SQL table exists and a DB error occurs, never falls back to JSON: logs
 *   the error and fails safe so `disable_notify` is not modified.
 */
final class SuppressionStateStore
{
    public const REASON_STATUS = 'nautobot_status';
    public const REASON_MAINTENANCE = 'nautobot_maintenance';
    public const SHARED_ALERT_LOCK = 'sync-alerts';
    /** Default wait timeout (seconds) when acquiring the shared alert sync lock. */
    public static int $sharedLockWaitSeconds = 60;
    private static bool $sharedAlertLockHeldInProcess = false;
    /** @var 'busy'|'io'|null Reason the most recent acquireLock() call returned null. */
    private static ?string $lastLockErrorKind = null;
    private static string $lastLockPath = '';
    private const TABLE = 'nautobot_suppression_state';
    private const METRICS_TABLE = 'nautobot_api_metrics';
    private const IMPORT_MARKER_KEY = 'legacy_sup_imported';

    /** Track whether the current command already holds SHARED_ALERT_LOCK (avoids self-deadlock on JSON fallback). */
    public static function setSharedAlertLockHeld(bool $held): void
    {
        self::$sharedAlertLockHeldInProcess = $held;
    }

    /**
     * Record a suppression reason for `$deviceId`.
     *
     * @param array<string, mixed> $meta
     * @return array{took_ownership:bool,manual_preexisting:bool,reasons:list<string>,error?:bool,error_message?:string}
     */
    public static function recordMute(
        int $deviceId,
        string $reason,
        bool $wasAlreadyMuted,
        array $meta = [],
        ?string $pathOverride = null
    ): array {
        if ($pathOverride === null && StateTableHelper::hasTable(self::TABLE)) {
            try {
                return DB::transaction(function () use ($deviceId, $reason, $wasAlreadyMuted, $meta): array {
                    $existing = self::dbLoadDeviceStrict($deviceId, true);
                    $computed = self::applyReasonRecord($existing, $reason, $wasAlreadyMuted, $meta);

                    DB::table(self::TABLE)->updateOrInsert(
                        ['device_id' => $deviceId],
                        [
                            'manual_preexisting' => $computed['manual_preexisting'] ? 1 : 0,
                            'reasons_json' => (string) json_encode($computed['reasons'], JSON_UNESCAPED_SLASHES),
                            'updated_at' => gmdate('Y-m-d H:i:s'),
                        ]
                    );

                    return [
                        'took_ownership' => $computed['took_ownership'],
                        'manual_preexisting' => $computed['manual_preexisting'],
                        'reasons' => array_values(array_keys($computed['reasons'])),
                        'error' => false,
                    ];
                });
            } catch (Throwable $e) {
                self::logDbError('recordMute', $deviceId, $e);

                return [
                    'took_ownership' => false,
                    'manual_preexisting' => $wasAlreadyMuted,
                    'reasons' => [],
                    'error' => true,
                    'error_message' => $e->getMessage(),
                ];
            }
        }

        return self::withJsonLock($pathOverride, function () use ($deviceId, $reason, $wasAlreadyMuted, $meta, $pathOverride): array {
            $state = self::load($pathOverride);
            $key = (string) $deviceId;
            $existing = is_array($state['devices'][$key] ?? null) ? $state['devices'][$key] : null;
            $computed = self::applyReasonRecord($existing, $reason, $wasAlreadyMuted, $meta);

            $state['devices'][$key] = [
                'manual_preexisting' => $computed['manual_preexisting'],
                'reasons' => $computed['reasons'],
                'updated_at' => gmdate('Y-m-d\TH:i:s\Z'),
            ];
            self::save($state, $pathOverride);

            return [
                'took_ownership' => $computed['took_ownership'],
                'manual_preexisting' => $computed['manual_preexisting'],
                'reasons' => array_values(array_keys($computed['reasons'])),
                'error' => false,
            ];
        });
    }

    /**
     * Clear a specific suppression reason for `$deviceId` and determine whether it is safe to unmute.
     *
     * @return array{was_owned:bool,manual_preexisting:bool,remaining_reasons:list<string>,should_unmute:bool,ambiguous_legacy?:bool,error?:bool,error_message?:string}
     */
    public static function clearReason(int $deviceId, string $reason, ?string $pathOverride = null): array
    {
        if ($pathOverride === null && StateTableHelper::hasTable(self::TABLE)) {
            try {
                return DB::transaction(function () use ($deviceId, $reason): array {
                    $existing = self::dbLoadDeviceStrict($deviceId, true);
                    $outcome = self::computeClearOutcome($existing, $reason, $deviceId, true);
                    if ($existing !== null) {
                        $reasons = is_array($existing['reasons'] ?? null) ? $existing['reasons'] : [];
                        if ($reason === self::REASON_MAINTENANCE && isset($reasons[self::REASON_MAINTENANCE])) {
                            self::preserveLegacyUncertaintyOnMaintenanceRemoval($reasons);
                        }
                        unset($reasons[$reason]);
                        if ($reasons === []) {
                            DB::table(self::TABLE)->where('device_id', $deviceId)->delete();
                        } else {
                            DB::table(self::TABLE)->where('device_id', $deviceId)->update([
                                'manual_preexisting' => ! empty($existing['manual_preexisting']) ? 1 : 0,
                                'reasons_json' => (string) json_encode($reasons, JSON_UNESCAPED_SLASHES),
                                'updated_at' => gmdate('Y-m-d H:i:s'),
                            ]);
                        }
                    }

                    return $outcome;
                });
            } catch (Throwable $e) {
                self::logDbError('clearReason', $deviceId, $e);

                return [
                    'was_owned' => false,
                    'manual_preexisting' => false,
                    'remaining_reasons' => [],
                    'should_unmute' => false,
                    'error' => true,
                    'error_message' => $e->getMessage(),
                ];
            }
        }

        return self::withJsonLock($pathOverride, function () use ($deviceId, $reason, $pathOverride): array {
            $state = self::load($pathOverride);
            $key = (string) $deviceId;
            $existing = is_array($state['devices'][$key] ?? null) ? $state['devices'][$key] : null;
            $outcome = self::computeClearOutcome($existing, $reason, $deviceId, true);

            if ($existing !== null) {
                $reasons = is_array($existing['reasons'] ?? null) ? $existing['reasons'] : [];
                if ($reason === self::REASON_MAINTENANCE && isset($reasons[self::REASON_MAINTENANCE])) {
                    self::preserveLegacyUncertaintyOnMaintenanceRemoval($reasons);
                }
                unset($reasons[$reason]);
                if ($reasons === []) {
                    unset($state['devices'][$key]);
                } else {
                    $state['devices'][$key] = [
                        'manual_preexisting' => ! empty($existing['manual_preexisting']),
                        'reasons' => $reasons,
                        'updated_at' => gmdate('Y-m-d\TH:i:s\Z'),
                    ];
                }
                self::save($state, $pathOverride);
            }

            return $outcome;
        });
    }

    /**
     * Peek whether clearing `$reason` would allow unmuting (without mutating state).
     *
     * @return array{was_owned:bool,manual_preexisting:bool,remaining_reasons:list<string>,should_unmute:bool,ambiguous_legacy?:bool,error?:bool,error_message?:string}
     */
    public static function evaluateClear(int $deviceId, string $reason, ?string $pathOverride = null): array
    {
        if ($pathOverride === null && StateTableHelper::hasTable(self::TABLE)) {
            try {
                $existing = self::dbLoadDeviceStrict($deviceId);
            } catch (Throwable $e) {
                self::logDbError('evaluateClear', $deviceId, $e);

                return [
                    'was_owned' => false,
                    'manual_preexisting' => false,
                    'remaining_reasons' => [],
                    'should_unmute' => false,
                    'error' => true,
                    'error_message' => $e->getMessage(),
                ];
            }
        } else {
            $state = self::load($pathOverride);
            $raw = $state['devices'][(string) $deviceId] ?? null;
            $existing = is_array($raw) ? $raw : null;
        }

        return self::computeClearOutcome($existing, $reason, $deviceId, true);
    }

    /** Remove `nautobot_maintenance` reasons whose stored `end` timestamp is already in the past. */
    public static function pruneExpiredMaintenance(?int $nowTs = null, ?string $pathOverride = null): int
    {
        $now = $nowTs ?? time();

        if ($pathOverride === null && StateTableHelper::hasTable(self::TABLE)) {
            try {
                return DB::transaction(function () use ($now): int {
                    $pruned = 0;
                    $rows = DB::table(self::TABLE)->lockForUpdate()->get(['device_id', 'manual_preexisting', 'reasons_json']);
                    foreach ($rows as $row) {
                        $reasons = json_decode((string) ($row->reasons_json ?? ''), true);
                        if (! is_array($reasons) || ! isset($reasons[self::REASON_MAINTENANCE]) || ! is_array($reasons[self::REASON_MAINTENANCE])) {
                            continue;
                        }
                        $endStr = trim((string) ($reasons[self::REASON_MAINTENANCE]['end'] ?? ''));
                        if ($endStr === '') {
                            continue;
                        }
                        $endTs = strtotime($endStr);
                        if ($endTs === false || $endTs >= $now) {
                            continue;
                        }
                        self::preserveLegacyUncertaintyOnMaintenanceRemoval($reasons);
                        unset($reasons[self::REASON_MAINTENANCE]);
                        if ($reasons === []) {
                            DB::table(self::TABLE)->where('device_id', (int) $row->device_id)->delete();
                        } else {
                            DB::table(self::TABLE)->where('device_id', (int) $row->device_id)->update([
                                'reasons_json' => (string) json_encode($reasons, JSON_UNESCAPED_SLASHES),
                                'updated_at' => gmdate('Y-m-d H:i:s'),
                            ]);
                        }
                        $pruned++;
                    }

                    return $pruned;
                });
            } catch (Throwable $e) {
                self::logDbError('pruneExpiredMaintenance', 0, $e);

                return 0;
            }
        }

        return self::withJsonLock($pathOverride, function () use ($now, $pathOverride): int {
            $pruned = 0;
            $state = self::load($pathOverride);
            $dirty = false;
            foreach ($state['devices'] as $id => $entry) {
                $reasons = is_array($entry['reasons'] ?? null) ? $entry['reasons'] : [];
                if (! isset($reasons[self::REASON_MAINTENANCE]) || ! is_array($reasons[self::REASON_MAINTENANCE])) {
                    continue;
                }
                $endStr = trim((string) ($reasons[self::REASON_MAINTENANCE]['end'] ?? ''));
                if ($endStr === '') {
                    continue;
                }
                $endTs = strtotime($endStr);
                if ($endTs === false || $endTs >= $now) {
                    continue;
                }
                self::preserveLegacyUncertaintyOnMaintenanceRemoval($reasons);
                unset($reasons[self::REASON_MAINTENANCE]);
                if ($reasons === []) {
                    unset($state['devices'][$id]);
                } else {
                    $state['devices'][$id]['reasons'] = $reasons;
                    $state['devices'][$id]['updated_at'] = gmdate('Y-m-d\TH:i:s\Z');
                }
                $dirty = true;
                $pruned++;
            }
            if ($dirty) {
                self::save($state, $pathOverride);
            }

            return $pruned;
        });
    }

    /**
     * Safely and idempotently import legacy `owned.json` into `nautobot_suppression_state`.
     * Never throws on unreadable, empty, invalid JSON, or rename failures (logs errors instead
     * so `lnms migrate` cannot block LibreNMS core migrations). Uses a SHA-256 marker in
     * `nautobot_api_metrics` so a repeat run after a failed rename never overwrites newer DB state.
     *
     * @return array{imported:int,merged:int,renamed:bool,failed:int,errors:list<string>}
     */
    public static function importLegacyJson(?string $jsonPath = null): array
    {
        $path = $jsonPath ?? self::defaultPath();
        $out = ['imported' => 0, 'merged' => 0, 'renamed' => false, 'failed' => 0, 'errors' => []];
        if ($path === '' || ! is_file($path)) {
            return $out;
        }
        if (! StateTableHelper::hasTable(self::TABLE)) {
            return $out;
        }

        $raw = @file_get_contents($path);
        if (! is_string($raw)) {
            $msg = 'Unable to read legacy suppression file: '.$path;
            self::logImportError($path, $msg);
            $out['failed'] = 1;
            $out['errors'][] = $msg;

            return $out;
        }

        $decoded = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded) || ! is_array($decoded['devices'] ?? null)) {
            $msg = 'Invalid legacy suppression JSON format in '.$path;
            self::logImportError($path, $msg);
            $out['failed'] = 1;
            $out['errors'][] = $msg;

            return $out;
        }

        $hash = hash('sha256', $raw);
        if (self::readImportMarker(self::IMPORT_MARKER_KEY) === $hash) {
            // Already committed on a prior run (e.g. rename failed); do not overwrite newer DB state.
            return $out;
        }

        try {
            $nowSql = gmdate('Y-m-d H:i:s');
            DB::transaction(function () use ($decoded, $nowSql, $hash, &$out): void {
                foreach ($decoded['devices'] as $idKey => $entry) {
                    $deviceId = (int) $idKey;
                    if ($deviceId <= 0 || ! is_array($entry)) {
                        continue;
                    }
                    $jsonManual = ! empty($entry['manual_preexisting']);
                    $jsonReasons = is_array($entry['reasons'] ?? null) ? $entry['reasons'] : [];

                    $existing = self::dbLoadDeviceStrict($deviceId);
                    if ($existing !== null) {
                        $dbReasons = is_array($existing['reasons'] ?? null) ? $existing['reasons'] : [];
                        $combinedReasons = array_merge($dbReasons, $jsonReasons);
                        DB::table(self::TABLE)->where('device_id', $deviceId)->update([
                            // JSON value of manual_preexisting wins to repair 1.27.x upgrades.
                            'manual_preexisting' => $jsonManual ? 1 : 0,
                            'reasons_json' => (string) json_encode($combinedReasons, JSON_UNESCAPED_SLASHES),
                            'updated_at' => $nowSql,
                        ]);
                        $out['merged']++;
                    } else {
                        DB::table(self::TABLE)->insert([
                            'device_id' => $deviceId,
                            'manual_preexisting' => $jsonManual ? 1 : 0,
                            'reasons_json' => (string) json_encode($jsonReasons, JSON_UNESCAPED_SLASHES),
                            'updated_at' => $nowSql,
                        ]);
                        $out['imported']++;
                    }
                }
                self::writeImportMarker(self::IMPORT_MARKER_KEY, $hash, $nowSql);
            });
        } catch (Throwable $e) {
            $msg = 'DB import failed for '.$path.': '.$e->getMessage();
            self::logImportError($path, $msg);
            $out['imported'] = 0;
            $out['merged'] = 0;
            $out['failed'] = 1;
            $out['errors'][] = $msg;

            return $out;
        }

        if (@rename($path, $path.'.migrated')) {
            $out['renamed'] = true;
        } else {
            $msg = 'Imported legacy suppression state, but failed to rename '.$path.' to .migrated';
            self::logImportError($path, $msg);
            $out['failed'] = 1;
            $out['errors'][] = $msg;
        }

        return $out;
    }

    /** @return list<string> */
    public static function reasonsFor(int $deviceId, ?string $pathOverride = null): array
    {
        if ($pathOverride === null && StateTableHelper::hasTable(self::TABLE)) {
            try {
                $entry = self::dbLoadDeviceStrict($deviceId);
            } catch (Throwable $e) {
                self::logDbError('reasonsFor', $deviceId, $e);

                return [];
            }
        } else {
            $state = self::load($pathOverride);
            $raw = $state['devices'][(string) $deviceId] ?? null;
            $entry = is_array($raw) ? $raw : null;
        }

        if ($entry === null || ! is_array($entry['reasons'] ?? null)) {
            return [];
        }

        return array_values(array_keys($entry['reasons']));
    }

    /** Return all device IDs currently tracked with `$reason`. @return list<int> */
    public static function deviceIdsWithReason(string $reason, ?string $pathOverride = null): array
    {
        if ($pathOverride === null && StateTableHelper::hasTable(self::TABLE)) {
            try {
                $out = [];
                foreach (DB::table(self::TABLE)->get(['device_id', 'reasons_json']) as $row) {
                    $reasons = json_decode((string) ($row->reasons_json ?? ''), true);
                    if (is_array($reasons) && isset($reasons[$reason])) {
                        $out[] = (int) $row->device_id;
                    }
                }

                return $out;
            } catch (Throwable $e) {
                self::logDbError('deviceIdsWithReason', 0, $e);

                return [];
            }
        }

        $state = self::load($pathOverride);
        $out = [];
        foreach (($state['devices'] ?? []) as $id => $entry) {
            if (is_array($entry) && is_array($entry['reasons'] ?? null) && isset($entry['reasons'][$reason])) {
                $out[] = (int) $id;
            }
        }

        return $out;
    }

    /** Return all device IDs currently present in the suppression state store. @return list<int> */
    public static function allDeviceIds(?string $pathOverride = null): array
    {
        if ($pathOverride === null && StateTableHelper::hasTable(self::TABLE)) {
            try {
                $out = [];
                foreach (DB::table(self::TABLE)->pluck('device_id') as $id) {
                    $out[] = (int) $id;
                }

                return $out;
            } catch (Throwable $e) {
                self::logDbError('allDeviceIds', 0, $e);

                return [];
            }
        }

        $state = self::load($pathOverride);
        $out = [];
        foreach (array_keys($state['devices'] ?? []) as $id) {
            $out[] = (int) $id;
        }

        return $out;
    }

    /** Delete the suppression row for a device that no longer exists in LibreNMS. */
    public static function deleteDeviceRow(int $deviceId, ?string $pathOverride = null): bool
    {
        if ($pathOverride === null && StateTableHelper::hasTable(self::TABLE)) {
            try {
                return DB::transaction(function () use ($deviceId): bool {
                    $exists = DB::table(self::TABLE)->where('device_id', $deviceId)->lockForUpdate()->exists();
                    if (! $exists) {
                        return false;
                    }
                    DB::table(self::TABLE)->where('device_id', $deviceId)->delete();

                    return true;
                });
            } catch (Throwable $e) {
                self::logDbError('deleteDeviceRow', $deviceId, $e);

                return false;
            }
        }

        return self::withJsonLock($pathOverride, function () use ($deviceId, $pathOverride): bool {
            $state = self::load($pathOverride);
            $key = (string) $deviceId;
            if (! isset($state['devices'][$key])) {
                return false;
            }
            unset($state['devices'][$key]);
            self::save($state, $pathOverride);

            return true;
        });
    }

    /** @return 'busy'|'io'|null */
    public static function lastLockErrorKind(): ?string
    {
        return self::$lastLockErrorKind;
    }

    public static function lastLockPath(): string
    {
        return self::$lastLockPath;
    }

    public static function formatLockFailure(string $name, int $waitSeconds = 0): string
    {
        $path = self::$lastLockPath !== '' ? self::$lastLockPath : $name;
        if (self::$lastLockErrorKind === 'io') {
            return "Cannot open lock file '{$path}' (check owner and permissions).";
        }
        if ($waitSeconds > 0) {
            return "Timed out after {$waitSeconds}s waiting for shared alert sync lock ({$name}) at '{$path}'.";
        }

        return "Lock '{$name}' ('{$path}') is held by another process.";
    }

    /**
     * Acquire an exclusive concurrency lock for a sync command, waiting up to `$waitSeconds`.
     * Call `lastLockErrorKind()` / `formatLockFailure()` when `null` is returned to distinguish
     * a busy lock (`'busy'`) from an unopenable lock directory/file (`'io'`).
     *
     * @return resource|null
     */
    public static function acquireLock(string $name, ?string $dirOverride = null, int $waitSeconds = 0)
    {
        self::$lastLockErrorKind = null;
        self::$lastLockPath = '';

        $safe = preg_replace('/[^a-z0-9_-]+/i', '_', $name) ?: 'sync';
        $dir = $dirOverride ?? self::defaultDir();
        if ($dir === '') {
            self::$lastLockErrorKind = 'io';
            self::$lastLockPath = '(empty lock directory)';

            return null;
        }
        $lockPath = rtrim($dir, '/').'/'.$safe.'.lock';
        self::$lastLockPath = $lockPath;

        try {
            if (! is_dir($dir) && ! @mkdir($dir, 0750, true) && ! is_dir($dir)) {
                self::$lastLockErrorKind = 'io';

                return null;
            }
            $fp = @fopen($lockPath, 'c+');
            if (! is_resource($fp)) {
                self::$lastLockErrorKind = 'io';

                return null;
            }
            $deadline = microtime(true) + max(0, $waitSeconds);
            while (true) {
                if (@flock($fp, LOCK_EX | LOCK_NB)) {
                    @ftruncate($fp, 0);
                    @fwrite($fp, (string) getmypid()."\n".gmdate('Y-m-d\TH:i:s\Z')."\n");
                    @fflush($fp);

                    return $fp;
                }
                if ($waitSeconds <= 0 || microtime(true) >= $deadline) {
                    @fclose($fp);
                    self::$lastLockErrorKind = 'busy';

                    return null;
                }
                usleep(100_000);
            }
        } catch (Throwable) {
            self::$lastLockErrorKind = 'io';

            return null;
        }
    }

    /**
     * Run a JSON fallback mutation under SHARED_ALERT_LOCK unless the current command already holds it.
     *
     * @template T
     * @param callable():T $fn
     * @return T
     */
    private static function withJsonLock(?string $pathOverride, callable $fn): mixed
    {
        if (self::$sharedAlertLockHeldInProcess) {
            return $fn();
        }
        $lockDir = $pathOverride !== null ? dirname($pathOverride) : null;
        $lock = self::acquireLock(self::SHARED_ALERT_LOCK, $lockDir, self::$sharedLockWaitSeconds);
        if ($lock === null) {
            throw new \RuntimeException(self::formatLockFailure(self::SHARED_ALERT_LOCK, self::$sharedLockWaitSeconds));
        }
        try {
            return $fn();
        } finally {
            self::releaseLock($lock);
        }
    }

    /**
     * Persist uncertainty inside `nautobot_status` whenever `nautobot_maintenance` is removed
     * from a legacy row lacking `owned_by_status`.
     *
     * @param array<string, mixed> $reasons
     */
    private static function preserveLegacyUncertaintyOnMaintenanceRemoval(array &$reasons): void
    {
        if (
            isset($reasons[self::REASON_STATUS])
            && is_array($reasons[self::REASON_STATUS])
            && ! array_key_exists('owned_by_status', $reasons[self::REASON_STATUS])
        ) {
            $reasons[self::REASON_STATUS]['ownership_unknown'] = true;
        }
    }

    /** Release a lock handle obtained from `acquireLock()`. */
    public static function releaseLock(mixed $handle): void
    {
        if (is_resource($handle)) {
            @flock($handle, LOCK_UN);
            @fclose($handle);
        }
    }

    /**
     * @param array<string, mixed>|null $existing
     * @param array<string, mixed>      $meta
     * @return array{took_ownership:bool,manual_preexisting:bool,reasons:array<string,mixed>}
     */
    private static function applyReasonRecord(?array $existing, string $reason, bool $wasAlreadyMuted, array $meta): array
    {
        $reasons = is_array($existing['reasons'] ?? null) ? $existing['reasons'] : [];
        $hasStatusAlready = isset($reasons[self::REASON_STATUS]) && is_array($reasons[self::REASON_STATUS]);

        if ($reason === self::REASON_MAINTENANCE) {
            // Maintenance windows track AlertSchedule only; never establish mute ownership or alter status ownership.
            $manualPreexisting = $hasStatusAlready
                ? ! empty($existing['manual_preexisting'])
                : true;
            $reasons[self::REASON_MAINTENANCE] = array_merge(['since' => gmdate('Y-m-d\TH:i:s\Z')], $meta);

            return [
                'took_ownership' => false,
                'manual_preexisting' => $manualPreexisting,
                'reasons' => $reasons,
            ];
        }

        // REASON_STATUS (or any future mute reason): decide ownership ONLY when REASON_STATUS is FIRST added.
        if (! $hasStatusAlready) {
            $manualPreexisting = $wasAlreadyMuted;
            $reasons[self::REASON_STATUS] = array_merge(
                ['since' => gmdate('Y-m-d\TH:i:s\Z'), 'owned_by_status' => ! $wasAlreadyMuted],
                $meta
            );
        } else {
            $manualPreexisting = ! empty($existing['manual_preexisting']);
            $prevStatus = $reasons[self::REASON_STATUS];
            $merged = array_merge($prevStatus, $meta);
            if (! empty($prevStatus['ownership_unknown'])) {
                $merged['ownership_unknown'] = true;
            }
            if (! isset($merged['since'])) {
                $merged['since'] = gmdate('Y-m-d\TH:i:s\Z');
            }
            $reasons[self::REASON_STATUS] = $merged;
        }

        return [
            'took_ownership' => ! $manualPreexisting,
            'manual_preexisting' => $manualPreexisting,
            'reasons' => $reasons,
        ];
    }

    /**
     * @param array<string, mixed>|null $existing
     * @return array{was_owned:bool,manual_preexisting:bool,remaining_reasons:list<string>,should_unmute:bool,ambiguous_legacy?:bool,error:bool}
     */
    private static function computeClearOutcome(?array $existing, string $reason, int $deviceId, bool $logAmbiguous): array
    {
        if ($existing === null) {
            return [
                'was_owned' => false,
                'manual_preexisting' => false,
                'remaining_reasons' => [],
                'should_unmute' => false,
                'error' => false,
            ];
        }

        $manualPreexisting = ! empty($existing['manual_preexisting']);
        $reasons = is_array($existing['reasons'] ?? null) ? $existing['reasons'] : [];
        $hadReason = isset($reasons[$reason]);
        $statusEntry = is_array($reasons[self::REASON_STATUS] ?? null) ? $reasons[self::REASON_STATUS] : null;
        $hadMaintenance = isset($reasons[self::REASON_MAINTENANCE]);

        unset($reasons[$reason]);
        $remaining = array_values(array_keys($reasons));

        if ($reason !== self::REASON_STATUS) {
            // Clearing nautobot_maintenance never unmutes disable_notify.
            return [
                'was_owned' => $hadReason,
                'manual_preexisting' => $manualPreexisting,
                'remaining_reasons' => $remaining,
                'should_unmute' => false,
                'error' => false,
            ];
        }

        if (! $hadReason || $statusEntry === null) {
            return [
                'was_owned' => false,
                'manual_preexisting' => $manualPreexisting,
                'remaining_reasons' => $remaining,
                'should_unmute' => false,
                'error' => false,
            ];
        }

        // Persisted uncertainty from a legacy both-reasons row (even after maintenance window expired): refuse to unmute.
        if (! empty($statusEntry['ownership_unknown'])) {
            if ($logAmbiguous && class_exists(Log::class)) {
                try {
                    Log::warning('Ambiguous legacy 1.27.x suppression row with ownership_unknown=true; refusing to auto-unmute. Admin review required.', [
                        'device_id' => $deviceId,
                    ]);
                } catch (Throwable) {
                }
            }

            return [
                'was_owned' => true,
                'manual_preexisting' => $manualPreexisting,
                'remaining_reasons' => $remaining,
                'should_unmute' => false,
                'ambiguous_legacy' => true,
                'error' => false,
            ];
        }

        // Modern row with explicit owned_by_status flag: nautobot_maintenance NEVER blocks unmuting.
        if (array_key_exists('owned_by_status', $statusEntry)) {
            $shouldUnmute = ($statusEntry['owned_by_status'] === true) && ! $manualPreexisting;

            return [
                'was_owned' => true,
                'manual_preexisting' => $manualPreexisting,
                'remaining_reasons' => $remaining,
                'should_unmute' => $shouldUnmute,
                'error' => false,
            ];
        }

        // Legacy 1.27.x row without owned_by_status: if both reasons exist, ownership is unknowable -> do NOT unmute.
        if ($hadMaintenance) {
            if ($logAmbiguous && class_exists(Log::class)) {
                try {
                    Log::warning('Ambiguous legacy 1.27.x suppression row with both nautobot_status and nautobot_maintenance; refusing to auto-unmute. Admin review required.', [
                        'device_id' => $deviceId,
                    ]);
                } catch (Throwable) {
                }
            }

            return [
                'was_owned' => true,
                'manual_preexisting' => $manualPreexisting,
                'remaining_reasons' => $remaining,
                'should_unmute' => false,
                'ambiguous_legacy' => true,
                'error' => false,
            ];
        }

        return [
            'was_owned' => true,
            'manual_preexisting' => $manualPreexisting,
            'remaining_reasons' => $remaining,
            'should_unmute' => ! $manualPreexisting,
            'error' => false,
        ];
    }

    private static function readImportMarker(string $key): ?string
    {
        if (! StateTableHelper::hasTable(self::METRICS_TABLE)) {
            return null;
        }
        try {
            $val = DB::table(self::METRICS_TABLE)->where('metric_key', $key)->value('text_val');

            return is_string($val) && $val !== '' ? $val : null;
        } catch (Throwable) {
            return null;
        }
    }

    private static function writeImportMarker(string $key, string $value, string $nowSql): void
    {
        if (! StateTableHelper::hasTable(self::METRICS_TABLE)) {
            return;
        }
        DB::table(self::METRICS_TABLE)->updateOrInsert(
            ['metric_key' => $key],
            ['int_val' => 0, 'text_val' => substr($value, 0, 255), 'updated_at' => $nowSql]
        );
    }

    /** @return array{manual_preexisting:bool,reasons:array<string,mixed>}|null */
    private static function dbLoadDeviceStrict(int $deviceId, bool $forUpdate = false): ?array
    {
        $query = DB::table(self::TABLE)->where('device_id', $deviceId);
        if ($forUpdate) {
            $query->lockForUpdate();
        }
        $row = $query->first();
        if ($row === null) {
            return null;
        }
        $reasons = json_decode((string) ($row->reasons_json ?? ''), true);

        return [
            'manual_preexisting' => ! empty($row->manual_preexisting),
            'reasons' => is_array($reasons) ? $reasons : [],
        ];
    }

    private static function logDbError(string $op, int $deviceId, Throwable $e): void
    {
        if (class_exists(Log::class)) {
            try {
                Log::error('Nautobot suppression state DB error', [
                    'operation' => $op,
                    'device_id' => $deviceId,
                    'error' => $e->getMessage(),
                ]);
            } catch (Throwable) {
            }
        }
    }

    private static function logImportError(string $path, string $msg): void
    {
        if (class_exists(Log::class)) {
            try {
                Log::error('Nautobot legacy suppression import error', ['path' => $path, 'error' => $msg]);
            } catch (Throwable) {
            }
        }
    }

    /** @return array{devices:array<int|string, array<string, mixed>>} */
    private static function load(?string $pathOverride = null): array
    {
        $path = $pathOverride ?? self::defaultPath();
        if ($path === '' || ! is_file($path)) {
            return ['devices' => []];
        }
        try {
            $raw = @file_get_contents($path);
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($decoded) && is_array($decoded['devices'] ?? null)) {
                return ['devices' => $decoded['devices']];
            }
        } catch (Throwable) {
        }

        return ['devices' => []];
    }

    /** @param array{devices:array<int|string, array<string, mixed>>} $state */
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

    private static function defaultDir(): string
    {
        if (function_exists('storage_path')) {
            try {
                return storage_path('app/nautobot-suppression');
            } catch (Throwable) {
            }
        }

        return sys_get_temp_dir().'/librenms-nautobot-suppression';
    }

    private static function defaultPath(): string
    {
        return self::defaultDir().'/owned.json';
    }
}
