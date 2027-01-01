<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Services;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Append-only JSONL audit log for every Nautobot write operation performed from LibreNMS
 * (zero database migrations required). Records individual LibreNMS user identity,
 * timestamp, Nautobot object UUID, before/after values, and execution result.
 */
final class WriteAuditStore
{
    private const MAX_ENTRIES = 2000;

    /** Keys whose values are masked with `[hidden]` in audit records (case-insensitive substring match). */
    private const SECRET_KEY_PATTERN = '/token|secret|password|authorization|community|psk|passphrase|private_key|api_key|credential|hash/i';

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
        $hasContext = array_key_exists('local_config_context_data', $before) || array_key_exists('local_config_context_data', $after);
        $beforeClean = $before;
        $afterClean = $after;
        if ($hasContext) {
            $ctxDiff = self::diffConfigContextTopLevelKeys(
                $before['local_config_context_data'] ?? null,
                $after['local_config_context_data'] ?? null
            );
            if (array_key_exists('local_config_context_data', $beforeClean)) {
                $beforeClean['local_config_context_data'] = [
                    'removed' => $ctxDiff['removed'],
                    'changed' => $ctxDiff['changed'],
                ];
            }
            if (array_key_exists('local_config_context_data', $afterClean)) {
                $afterClean['local_config_context_data'] = $ctxDiff;
            }
        }

        $entry = [
            'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
            'user_id' => $user !== null && isset($user->user_id) ? (int) $user->user_id : ($user !== null && isset($user->id) ? (int) $user->id : 0),
            'username' => self::cleanString($user !== null ? trim((string) ($user->username ?? $user->name ?? 'unknown')) : 'system', 120),
            'device_id' => $deviceId,
            'device_hostname' => self::cleanString($deviceHostname, 255),
            'action' => self::cleanString($action, 100),
            'object_uuid' => self::cleanString($objectUuid, 128),
            'before' => self::sanitizeValues($beforeClean),
            'after' => self::sanitizeValues($afterClean),
            'ok' => $ok,
            'message' => self::cleanString(trim($message), 240),
        ];

        $saved = false;
        $path = $pathOverride ?? self::defaultPath();
        if ($path === '') {
            self::logFailure('Audit path could not be resolved.', ['action' => $action, 'device_id' => $deviceId]);

            return $entry + ['audit_saved' => false];
        }

        try {
            $dir = dirname($path);
            if (! is_dir($dir)) {
                @mkdir($dir, 0750, true);
            }
            $line = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            if (! is_string($line)) {
                self::logFailure('Failed to JSON-encode audit entry: '.json_last_error_msg(), ['path' => $path, 'action' => $action, 'device_id' => $deviceId]);
            } elseif (is_dir($path)) {
                self::logFailure('Audit path is a directory, not a writable file.', ['path' => $path, 'action' => $action, 'device_id' => $deviceId]);
            } else {
                $written = @file_put_contents($path, $line."\n", FILE_APPEND | LOCK_EX);
                if ($written === false) {
                    self::logFailure('Failed to write audit entry to disk.', ['path' => $path, 'action' => $action, 'device_id' => $deviceId]);
                } else {
                    $saved = true;
                    self::trimIfOversized($path);
                }
            }
        } catch (Throwable $e) {
            self::logFailure('Unexpected error saving audit entry: '.$e->getMessage(), ['path' => $path, 'action' => $action, 'device_id' => $deviceId]);
        }

        return $entry + ['audit_saved' => $saved];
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
     * Recursively mask secret/credential keys with "[hidden]" and UTF-8-safely truncate long strings before persisting.
     *
     * @param array<mixed> $values
     * @return array<mixed>
     */
    private static function sanitizeValues(array $values, int $depth = 0): array
    {
        $out = [];
        foreach ($values as $k => $v) {
            $key = is_string($k) ? self::cleanString($k, 128) : $k;
            if (is_string($key) && preg_match(self::SECRET_KEY_PATTERN, $key)) {
                $out[$key] = '[hidden]';
                continue;
            }
            if (is_string($key) && $key === 'local_config_context_data' && $depth > 0) {
                $out[$key] = '[hidden]';
                continue;
            }
            if (is_string($v)) {
                $v = self::cleanString($v, 300);
            } elseif (is_array($v)) {
                $v = $depth < 8 ? self::sanitizeValues($v, $depth + 1) : '[nested array truncated]';
            }
            $out[$key] = $v;
        }

        return $out;
    }

    /**
     * Compute top-level key diff (added, removed, changed) for `local_config_context_data`
     * without ever retaining any context values in the audit log.
     *
     * @return array{added:list<string>,removed:list<string>,changed:list<string>}
     */
    public static function diffConfigContextTopLevelKeys(mixed $beforeRaw, mixed $afterRaw): array
    {
        $beforeMap = self::decodeContextMap($beforeRaw);
        $afterMap = self::decodeContextMap($afterRaw);

        $added = [];
        $removed = [];
        $changed = [];

        foreach ($afterMap as $k => $afterVal) {
            $keyName = self::cleanString((string) $k, 128);
            if (! array_key_exists($k, $beforeMap)) {
                $added[] = $keyName;
            } elseif ($beforeMap[$k] !== $afterVal) {
                $changed[] = $keyName;
            }
        }
        foreach ($beforeMap as $k => $_) {
            if (! array_key_exists($k, $afterMap)) {
                $removed[] = self::cleanString((string) $k, 128);
            }
        }

        sort($added);
        sort($removed);
        sort($changed);

        return ['added' => $added, 'removed' => $removed, 'changed' => $changed];
    }

    /** @return array<string, mixed> */
    private static function decodeContextMap(mixed $raw): array
    {
        if (is_array($raw)) {
            $out = [];
            foreach ($raw as $k => $v) {
                $out[(string) $k] = $v;
            }

            return $out;
        }
        if (is_string($raw)) {
            $trimmed = trim($raw);
            if ($trimmed === '') {
                return [];
            }
            $decoded = json_decode($trimmed, true);
            if (is_array($decoded)) {
                $out = [];
                foreach ($decoded as $k => $v) {
                    $out[(string) $k] = $v;
                }

                return $out;
            }
        }

        return [];
    }

    /** Ensure valid UTF-8 and truncate by character count (never splitting a multibyte sequence). */
    private static function cleanString(string $value, int $maxChars): string
    {
        $clean = function_exists('mb_scrub') ? mb_scrub($value, 'UTF-8') : $value;
        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            if (mb_strlen($clean, 'UTF-8') > $maxChars) {
                return mb_substr($clean, 0, max(1, $maxChars - 3), 'UTF-8').'...';
            }

            return $clean;
        }
        if (strlen($clean) > $maxChars) {
            return substr($clean, 0, max(1, $maxChars - 3)).'...';
        }

        return $clean;
    }

    /** @param array<string, mixed> $context */
    private static function logFailure(string $message, array $context = []): void
    {
        if (! class_exists(Log::class)) {
            return;
        }
        try {
            Log::warning('[librenms-nautobot] '.$message, $context);
        } catch (Throwable) {
        }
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
