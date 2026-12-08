<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Services;

use Throwable;

/**
 * Tracks plugin-owned alert suppression reasons per LibreNMS device (`storage/app/nautobot-suppression/owned.json`,
 * zero DB migrations required) and provides non-blocking file locks for sync commands.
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

    /**
     * Record that a plugin sync command wants a device suppressed for `$reason`.
     * If `$wasAlreadyMuted` is true and the plugin did not previously own the mute,
     * `manual_preexisting` is flagged so the plugin will never unmute it automatically.
     *
     * @param array<string, mixed> $meta
     * @return array{took_ownership:bool,manual_preexisting:bool,reasons:list<string>}
     */
    public static function recordMute(
        int $deviceId,
        string $reason,
        bool $wasAlreadyMuted,
        array $meta = [],
        ?string $pathOverride = null
    ): array {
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
        ];
    }

    /**
     * Clear a specific suppression reason for `$deviceId` and determine whether it is safe to unmute.
     * Returns `should_unmute = true` ONLY when:
     *   1. The plugin tracked this device (`was_owned = true`),
     *   2. It was NOT manually muted prior to plugin suppression (`manual_preexisting = false`), AND
     *   3. No other suppression reasons remain active.
     *
     * @return array{was_owned:bool,manual_preexisting:bool,remaining_reasons:list<string>,should_unmute:bool}
     */
    public static function clearReason(int $deviceId, string $reason, ?string $pathOverride = null): array
    {
        $state = self::load($pathOverride);
        $key = (string) $deviceId;
        $existing = is_array($state['devices'][$key] ?? null) ? $state['devices'][$key] : null;

        if ($existing === null) {
            return [
                'was_owned' => false,
                'manual_preexisting' => false,
                'remaining_reasons' => [],
                'should_unmute' => false,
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
        ];
    }

    /**
     * Peek whether clearing `$reason` would allow unmuting (without mutating state — for dry-run / planning).
     *
     * @return array{was_owned:bool,manual_preexisting:bool,remaining_reasons:list<string>,should_unmute:bool}
     */
    public static function evaluateClear(int $deviceId, string $reason, ?string $pathOverride = null): array
    {
        $state = self::load($pathOverride);
        $key = (string) $deviceId;
        $existing = is_array($state['devices'][$key] ?? null) ? $state['devices'][$key] : null;
        if ($existing === null) {
            return [
                'was_owned' => false,
                'manual_preexisting' => false,
                'remaining_reasons' => [],
                'should_unmute' => false,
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
        ];
    }

    /** @return list<string> */
    public static function reasonsFor(int $deviceId, ?string $pathOverride = null): array
    {
        $state = self::load($pathOverride);
        $entry = $state['devices'][(string) $deviceId] ?? null;
        if (! is_array($entry) || ! is_array($entry['reasons'] ?? null)) {
            return [];
        }

        return array_values(array_keys($entry['reasons']));
    }

    /** Return all device IDs currently tracked with `$reason`. @return list<int> */
    public static function deviceIdsWithReason(string $reason, ?string $pathOverride = null): array
    {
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
     * Returns an open file handle on success, or null if another instance holds the lock.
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
