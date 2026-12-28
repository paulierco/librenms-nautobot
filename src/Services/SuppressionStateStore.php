<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Tracks plugin-owned alert suppression reasons per LibreNMS device and provides
 * non-blocking file locks for sync commands.
 *
 * Uses atomic row-level SQL storage (`nautobot_suppression_state`) when migrations have run,
 * falling back to locked JSON (`storage/app/nautobot-suppression/owned.json`) ONLY when
 * the SQL table does not exist. On a DB error when the table exists, never falls back to JSON:
 * logs the error and fails safe so `disable_notify` is not modified.
 *
 * Guarantees:
 * - A device manually muted by an engineer is NEVER unintentionally unmuted.
 * - Removing one suppression reason (e.g. `nautobot_maintenance`) does NOT unmute if another valid
 *   reason (e.g. `nautobot_status`) still applies.
 * - Two synchronization jobs cannot execute simultaneously.
 */
final class SuppressionStateStore
{
    public const REASON_STATUS = 'nautobot_status';
    public const REASON_MAINTENANCE = 'nautobot_maintenance';
    private const TABLE = 'nautobot_suppression_state';

    /**
     * Record that a plugin sync command wants a device suppressed for `$reason`.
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
                $existing = self::dbLoadDeviceStrict($deviceId);
                $manualPreexisting = $existing !== null
                    ? ! empty($existing['manual_preexisting'])
                    : $wasAlreadyMuted;
                $reasons = is_array($existing['reasons'] ?? null) ? $existing['reasons'] : [];
                $reasons[$reason] = array_merge(['since' => gmdate('Y-m-d\TH:i:s\Z')], $meta);

                DB::table(self::TABLE)->updateOrInsert(
                    ['device_id' => $deviceId],
                    [
                        'manual_preexisting' => $manualPreexisting ? 1 : 0,
                        'reasons_json' => (string) json_encode($reasons, JSON_UNESCAPED_SLASHES),
                        'updated_at' => gmdate('Y-m-d H:i:s'),
                    ]
                );

                return [
                    'took_ownership' => ! $manualPreexisting,
                    'manual_preexisting' => $manualPreexisting,
                    'reasons' => array_values(array_keys($reasons)),
                    'error' => false,
                ];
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

        $state = self::load($pathOverride);
        $key = (string) $deviceId;
        $existing = is_array($state['devices'][$key] ?? null) ? $state['devices'][$key] : null;

        $manualPreexisting = $existing !== null
            ? ! empty($existing['manual_preexisting'])
            : $wasAlreadyMuted;

        $reasons = is_array($existing['reasons'] ?? null) ? $existing['reasons'] : [];
        $reasons[$reason] = array_merge(['since' => gmdate('Y-m-d\TH:i:s\Z')], $meta);

        $state['devices'][$key] = [
            'manual_preexisting' => $manualPreexisting,
            'reasons' => $reasons,
            'updated_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ];
        self::save($state, $pathOverride);

        return [
            'took_ownership' => ! $manualPreexisting,
            'manual_preexisting' => $manualPreexisting,
            'reasons' => array_values(array_keys($reasons)),
            'error' => false,
        ];
    }

    /**
     * Clear a specific suppression reason for `$deviceId` and determine whether it is safe to unmute.
     *
     * @return array{was_owned:bool,manual_preexisting:bool,remaining_reasons:list<string>,should_unmute:bool,error?:bool,error_message?:string}
     */
    public static function clearReason(int $deviceId, string $reason, ?string $pathOverride = null): array
    {
        if ($pathOverride === null && StateTableHelper::hasTable(self::TABLE)) {
            try {
                $existing = self::dbLoadDeviceStrict($deviceId);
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
                unset($reasons[$reason]);

                if ($reasons === []) {
                    DB::table(self::TABLE)->where('device_id', $deviceId)->delete();
                } else {
                    DB::table(self::TABLE)->where('device_id', $deviceId)->update([
                        'manual_preexisting' => $manualPreexisting ? 1 : 0,
                        'reasons_json' => (string) json_encode($reasons, JSON_UNESCAPED_SLASHES),
                        'updated_at' => gmdate('Y-m-d H:i:s'),
                    ]);
                }

                $remaining = array_values(array_keys($reasons));

                return [
                    'was_owned' => true,
                    'manual_preexisting' => $manualPreexisting,
                    'remaining_reasons' => $remaining,
                    'should_unmute' => ! $manualPreexisting && $remaining === [],
                    'error' => false,
                ];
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

        $state = self::load($pathOverride);
        $key = (string) $deviceId;
        $existing = is_array($state['devices'][$key] ?? null) ? $state['devices'][$key] : null;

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
        unset($reasons[$reason]);

        if ($reasons === []) {
            unset($state['devices'][$key]);
        } else {
            $state['devices'][$key] = [
                'manual_preexisting' => $manualPreexisting,
                'reasons' => $reasons,
                'updated_at' => gmdate('Y-m-d\TH:i:s\Z'),
            ];
        }
        self::save($state, $pathOverride);

        $remaining = array_values(array_keys($reasons));

        return [
            'was_owned' => true,
            'manual_preexisting' => $manualPreexisting,
            'remaining_reasons' => $remaining,
            'should_unmute' => ! $manualPreexisting && $remaining === [],
            'error' => false,
        ];
    }

    /**
     * Peek whether clearing `$reason` would allow unmuting (without mutating state).
     *
     * @return array{was_owned:bool,manual_preexisting:bool,remaining_reasons:list<string>,should_unmute:bool,error?:bool,error_message?:string}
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
        unset($reasons[$reason]);
        $remaining = array_values(array_keys($reasons));

        return [
            'was_owned' => true,
            'manual_preexisting' => $manualPreexisting,
            'remaining_reasons' => $remaining,
            'should_unmute' => ! $manualPreexisting && $remaining === [],
            'error' => false,
        ];
    }

    /**
     * Idempotently import legacy `owned.json` into `nautobot_suppression_state`.
     * When a row already exists, reasons are merged and JSON's `manual_preexisting` wins
     * (repairing upgrades already running 1.27.0/1.27.1 that lost mute ownership).
     * Renames the source file to `<path>.migrated` only after a successful import.
     *
     * @return array{imported:int,merged:int,renamed:bool}
     */
    public static function importLegacyJson(?string $jsonPath = null): array
    {
        $path = $jsonPath ?? self::defaultPath();
        if ($path === '' || ! is_file($path)) {
            return ['imported' => 0, 'merged' => 0, 'renamed' => false];
        }
        if (! StateTableHelper::hasTable(self::TABLE)) {
            return ['imported' => 0, 'merged' => 0, 'renamed' => false];
        }

        $raw = @file_get_contents($path);
        if (! is_string($raw)) {
            throw new RuntimeException('Unable to read legacy suppression file: '.$path);
        }
        $decoded = json_decode($raw, true);
        if (! is_array($decoded) || ! is_array($decoded['devices'] ?? null)) {
            throw new RuntimeException('Invalid legacy suppression JSON format in '.$path);
        }

        $imported = 0;
        $merged = 0;
        $nowSql = gmdate('Y-m-d H:i:s');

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
                $merged++;
            } else {
                DB::table(self::TABLE)->insert([
                    'device_id' => $deviceId,
                    'manual_preexisting' => $jsonManual ? 1 : 0,
                    'reasons_json' => (string) json_encode($jsonReasons, JSON_UNESCAPED_SLASHES),
                    'updated_at' => $nowSql,
                ]);
                $imported++;
            }
        }

        $renamed = @rename($path, $path.'.migrated');
        if (! $renamed) {
            throw new RuntimeException('Imported legacy suppression state, but failed to rename '.$path.' to .migrated');
        }

        return ['imported' => $imported, 'merged' => $merged, 'renamed' => true];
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

    /**
     * Acquire a non-blocking exclusive concurrency lock for a sync command.
     *
     * @return resource|null
     */
    public static function acquireLock(string $name, ?string $dirOverride = null)
    {
        $safe = preg_replace('/[^a-z0-9_-]+/i', '_', $name) ?: 'sync';
        $dir = $dirOverride ?? self::defaultDir();
        if ($dir === '') {
            return null;
        }
        try {
            if (! is_dir($dir)) {
                @mkdir($dir, 0750, true);
            }
            $lockPath = rtrim($dir, '/').'/'.$safe.'.lock';
            $fp = @fopen($lockPath, 'c+');
            if (! is_resource($fp)) {
                return null;
            }
            if (! @flock($fp, LOCK_EX | LOCK_NB)) {
                @fclose($fp);

                return null;
            }
            @ftruncate($fp, 0);
            @fwrite($fp, (string) getmypid()."\n".gmdate('Y-m-d\TH:i:s\Z')."\n");
            @fflush($fp);

            return $fp;
        } catch (Throwable) {
            return null;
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

    /** @return array{manual_preexisting:bool,reasons:array<string,mixed>}|null */
    private static function dbLoadDeviceStrict(int $deviceId): ?array
    {
        $row = DB::table(self::TABLE)->where('device_id', $deviceId)->first();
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

    /** @return array{devices:array<string, array<string, mixed>>} */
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

    /** @param array{devices:array<string, array<string, mixed>>} $state */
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
