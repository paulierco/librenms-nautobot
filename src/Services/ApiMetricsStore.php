<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Services;

use Throwable;

/**
 * Lightweight zero-migration telemetry store (`storage/app/nautobot-metrics/telemetry.json`)
 * powering the Nautobot API Health Dashboard: latency (avg/p95), RPM, API error counts,
 * cache hit rate, and last background synchronization status.
 */
final class ApiMetricsStore
{
    private const MAX_SAMPLES = 200;

    public static function recordRequest(int $latencyMs, bool $ok, int $status = 200, ?string $pathOverride = null): void
    {
        $state = self::load($pathOverride);
        $now = time();
        $state['total_requests'] = (int) ($state['total_requests'] ?? 0) + 1;
        if (! $ok) {
            $state['error_count'] = (int) ($state['error_count'] ?? 0) + 1;
            $state['last_error_at'] = gmdate('Y-m-d\TH:i:s\Z', $now);
            $state['last_error_status'] = $status;
        }
        $samples = is_array($state['samples'] ?? null) ? $state['samples'] : [];
        $samples[] = ['ts' => $now, 'ms' => max(0, $latencyMs), 'ok' => $ok];
        if (count($samples) > self::MAX_SAMPLES) {
            $samples = array_slice($samples, -self::MAX_SAMPLES);
        }
        $state['samples'] = $samples;
        self::save($state, $pathOverride);
    }

    public static function recordCache(bool $hit, ?string $pathOverride = null): void
    {
        $state = self::load($pathOverride);
        if ($hit) {
            $state['cache_hits'] = (int) ($state['cache_hits'] ?? 0) + 1;
        } else {
            $state['cache_misses'] = (int) ($state['cache_misses'] ?? 0) + 1;
        }
        self::save($state, $pathOverride);
    }

    public static function recordSync(string $syncType, int $processed, bool $ok, ?string $pathOverride = null): void
    {
        $state = self::load($pathOverride);
        $state['last_sync_at'] = gmdate('Y-m-d\TH:i:s\Z');
        $state['last_sync_type'] = $syncType;
        $state['last_sync_processed'] = $processed;
        $state['last_sync_ok'] = $ok;
        self::save($state, $pathOverride);
    }

    /**
     * Compute summarized API health KPIs.
     *
     * @return array{avg_latency_ms:int,p95_latency_ms:int,rpm:int,total_requests:int,error_count:int,error_rate_pct:float,cache_hits:int,cache_misses:int,cache_hit_rate_pct:float,last_error_at:string,last_sync_at:string,last_sync_type:string,last_sync_processed:int,last_sync_ok:bool}
     */
    public static function summary(?string $pathOverride = null): array
    {
        $state = self::load($pathOverride);
        $now = time();
        $samples = is_array($state['samples'] ?? null) ? $state['samples'] : [];

        $latencies = [];
        $rpm = 0;
        foreach ($samples as $s) {
            if (! is_array($s)) {
                continue;
            }
            $latencies[] = (int) ($s['ms'] ?? 0);
            if ($now - (int) ($s['ts'] ?? 0) <= 60) {
                $rpm++;
            }
        }

        $avgMs = 0;
        $p95Ms = 0;
        if ($latencies !== []) {
            $avgMs = (int) round(array_sum($latencies) / count($latencies));
            sort($latencies);
            $idx = (int) max(0, min(count($latencies) - 1, (int) floor((count($latencies) - 1) * 0.95)));
            $p95Ms = $latencies[$idx];
        }

        $totalReq = (int) ($state['total_requests'] ?? 0);
        $errors = (int) ($state['error_count'] ?? 0);
        $errRate = $totalReq > 0 ? round(($errors / $totalReq) * 100, 1) : 0.0;

        $hits = (int) ($state['cache_hits'] ?? 0);
        $misses = (int) ($state['cache_misses'] ?? 0);
        $cacheTotal = $hits + $misses;
        $hitRate = $cacheTotal > 0 ? round(($hits / $cacheTotal) * 100, 1) : 0.0;

        return [
            'avg_latency_ms' => $avgMs,
            'p95_latency_ms' => $p95Ms,
            'rpm' => $rpm,
            'total_requests' => $totalReq,
            'error_count' => $errors,
            'error_rate_pct' => $errRate,
            'cache_hits' => $hits,
            'cache_misses' => $misses,
            'cache_hit_rate_pct' => $hitRate,
            'last_error_at' => (string) ($state['last_error_at'] ?? ''),
            'last_sync_at' => (string) ($state['last_sync_at'] ?? ''),
            'last_sync_type' => (string) ($state['last_sync_type'] ?? ''),
            'last_sync_processed' => (int) ($state['last_sync_processed'] ?? 0),
            'last_sync_ok' => (bool) ($state['last_sync_ok'] ?? false),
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
            $json = json_encode($state, JSON_UNESCAPED_SLASHES);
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
                return storage_path('app/nautobot-metrics/telemetry.json');
            } catch (Throwable) {
            }
        }

        return '';
    }
}
