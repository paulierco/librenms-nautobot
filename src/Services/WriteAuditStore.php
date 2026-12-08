<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Services;

use Throwable;

/**
 * Append-only JSONL audit log for every Nautobot write operation performed from LibreNMS
 * (zero database migrations required). Records individual LibreNMS user identity,
 * timestamp, Nautobot object UUID, before/after values, and execution result.
 */
final class WriteAuditStore
{
    private const MAX_ENTRIES = 2000;

    /**
     * Record a write operation attempt and result.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @return array<string, mixed>
     */
    public static function record(
        ?object $user,
        int $deviceId,
        string $deviceHostname,
        string $action,
        string $objectUuid,
        array $before,
        array $after,
        bool $ok,
        string $message = '',
        ?string $pathOverride = null
    ): array {
        $entry = [
            'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
            'user_id' => $user !== null && isset($user->user_id) ? (int) $user->user_id : ($user !== null && isset($user->id) ? (int) $user->id : 0),
            'username' => $user !== null ? trim((string) ($user->username ?? $user->name ?? 'unknown')) : 'system',
            'device_id' => $deviceId,
            'device_hostname' => $deviceHostname,
            'action' => $action,
            'object_uuid' => $objectUuid,
            'before' => self::sanitizeValues($before),
            'after' => self::sanitizeValues($after),
            'ok' => $ok,
            'message' => substr(trim($message), 0, 240),
        ];

        $path = $pathOverride ?? self::defaultPath();
        if ($path === '') {
            return $entry;
        }

        try {
            $dir = dirname($path);
            if (! is_dir($dir)) {
                @mkdir($dir, 0750, true);
            }
            $line = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (is_string($line)) {
                @file_put_contents($path, $line."\n", FILE_APPEND | LOCK_EX);
                self::trimIfOversized($path);
            }
        } catch (Throwable) {
            // Never block a user response on filesystem audit errors.
        }

        return $entry;
    }

    /**
     * Return the most recent audit entries for a specific LibreNMS device (newest first).
     *
     * @return list<array<string, mixed>>
     */
    public static function recentForDevice(int $deviceId, int $limit = 25, ?string $pathOverride = null): array
    {
        if ($deviceId <= 0) {
            return [];
        }
        $all = self::readAll($pathOverride);
        $filtered = [];
        for ($i = count($all) - 1; $i >= 0 && count($filtered) < $limit; $i--) {
            if ((int) ($all[$i]['device_id'] ?? 0) === $deviceId) {
                $filtered[] = $all[$i];
            }
        }

        return $filtered;
    }

    /**
     * Return the most recent fleet-wide audit entries (newest first).
     *
     * @return list<array<string, mixed>>
     */
    public static function recentAll(int $limit = 50, ?string $pathOverride = null): array
    {
        $all = self::readAll($pathOverride);

        return array_reverse(array_slice($all, -max(1, $limit)));
    }

    /** @return list<array<string, mixed>> */
    private static function readAll(?string $pathOverride = null): array
    {
        $path = $pathOverride ?? self::defaultPath();
        if ($path === '' || ! is_file($path)) {
            return [];
        }
        try {
            $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if (! is_array($lines)) {
                return [];
            }
            $out = [];
            foreach ($lines as $line) {
                $decoded = json_decode($line, true);
                if (is_array($decoded)) {
                    $out[] = $decoded;
                }
            }

            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    private static function trimIfOversized(string $path): void
    {
        try {
            if (@filesize($path) < 1024 * 1024) {
                return;
            }
            $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if (is_array($lines) && count($lines) > self::MAX_ENTRIES) {
                $kept = array_slice($lines, -self::MAX_ENTRIES);
                @file_put_contents($path, implode("\n", $kept)."\n", LOCK_EX);
            }
        } catch (Throwable) {
        }
    }

    /**
     * Strip any accidental secret/token keys and truncate long strings before persisting.
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private static function sanitizeValues(array $values): array
    {
        $out = [];
        foreach ($values as $k => $v) {
            $key = (string) $k;
            if (preg_match('/token|secret|password|authorization/i', $key)) {
                continue;
            }
            if (is_string($v) && strlen($v) > 300) {
                $v = substr($v, 0, 297).'...';
            }
            $out[$key] = $v;
        }

        return $out;
    }

    private static function defaultPath(): string
    {
        if (function_exists('storage_path')) {
            try {
                return storage_path('app/nautobot-audit/writes.jsonl');
            } catch (Throwable) {
            }
        }

        return '';
    }
}
