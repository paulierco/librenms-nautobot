<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Services;

use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Checks whether plugin state migration tables exist in the active Laravel database.
 * Gracefully returns false when running standalone (outside Laravel) or before migrations run,
 * allowing stores to fall back transparently to locked JSON files.
 */
final class StateTableHelper
{
    /** @var array<string, bool> */
    private static array $tableCache = [];

    /** @var array<string, bool> */
    private static array $columnCache = [];

    public static function hasTable(string $table): bool
    {
        if (array_key_exists($table, self::$tableCache)) {
            return self::$tableCache[$table];
        }

        if (! class_exists(Schema::class)) {
            return self::$tableCache[$table] = false;
        }

        try {
            $exists = (bool) Schema::hasTable($table);
            // Cache positive checks and negative checks per request lifecycle.
            return self::$tableCache[$table] = $exists;
        } catch (Throwable) {
            return false;
        }
    }

    public static function hasColumn(string $table, string $column): bool
    {
        $key = $table.'.'.$column;
        if (array_key_exists($key, self::$columnCache)) {
            return self::$columnCache[$key];
        }
        if (! self::hasTable($table) || ! class_exists(Schema::class)) {
            return self::$columnCache[$key] = false;
        }
        try {
            return self::$columnCache[$key] = (bool) Schema::hasColumn($table, $column);
        } catch (Throwable) {
            return false;
        }
    }

    public static function resetCache(): void
    {
        self::$tableCache = [];
        self::$columnCache = [];
    }
}
