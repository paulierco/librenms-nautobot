<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Services;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Telemetry store powering the Nautobot API Health Dashboard: latency (avg/p95), RPM,
 * API error counts, cache hit rate, and last background synchronization status.
 *
 * Uses atomic SQL tables (`nautobot_api_metrics`, `nautobot_api_samples`) when migrations
 * have been run, falling back cleanly to locked JSON (`storage/app/nautobot-metrics/telemetry.json`)
 * for zero-migration setups.
 */
final class ApiMetricsStore
{
    private const MAX_SAMPLES = 200;
    private const METRICS_TABLE = 'nautobot_api_metrics';
    private const SAMPLES_TABLE = 'nautobot_api_samples';
    private const TASK_RUNS_TABLE = 'nautobot_task_runs';

    /** @var array<string, array{label:string,expected_seconds:int|null}> */
    public const SCHEDULED_TASKS = [
        'nautobot:sync-cache' => ['label' => 'Cache warm-up', 'expected_seconds' => 3600],
        'nautobot:record-changes' => ['label' => 'Fleet changes (24h)', 'expected_seconds' => 3600],
        'nautobot:record-topology' => ['label' => 'Topology history', 'expected_seconds' => 3600],
        'nautobot:sync-status' => ['label' => 'Device status mute sync', 'expected_seconds' => 3600],
        'nautobot:sync-maintenance' => ['label' => 'Maintenance window sync', 'expected_seconds' => 300],
        'nautobot:sync-locations' => ['label' => 'Location / GPS sync', 'expected_seconds' => 86400],
        'nautobot:import-legacy-state' => ['label' => 'Legacy JSON import', 'expected_seconds' => null],
    ];

    public static function recordRequest(int $latencyMs, bool $ok, int $status = 200, ?string $pathOverride = null): void
    {
        if ($pathOverride === null && self::useDb()) {
            self::dbIncrement('total_requests', 1);
            if (! $ok) {
                self::dbIncrement('error_count', 1);
                self::dbSetText('last_error_at', gmdate('Y-m-d\TH:i:s\Z'));
                self::dbSetInt('last_error_status', $status);
            }
            try {
                DB::table(self::SAMPLES_TABLE)->insert([
                    'recorded_at' => time(),
                    'latency_ms' => max(0, $latencyMs),
                    'ok' => $ok ? 1 : 0,
                    'status_code' => max(0, $status),
                ]);
                // Keep table bounded to recent samples.
                $cutoffId = DB::table(self::SAMPLES_TABLE)
                    ->orderByDesc('id')
                    ->offset(self::MAX_SAMPLES)
                    ->value('id');
                if ($cutoffId !== null) {
                    DB::table(self::SAMPLES_TABLE)->where('id', '<=', $cutoffId)->delete();
                }
            } catch (Throwable) {
            }

            return;
        }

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
        if ($pathOverride === null && self::useDb()) {
            self::dbIncrement($hit ? 'cache_hits' : 'cache_misses', 1);

            return;
        }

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
        if ($pathOverride === null && self::useDb()) {
            self::dbSetText('last_sync_at', gmdate('Y-m-d\TH:i:s\Z'));
            self::dbSetText('last_sync_type', $syncType);
            self::dbSetInt('last_sync_processed', $processed);
            self::dbSetInt('last_sync_ok', $ok ? 1 : 0);

            return;
        }

        $state = self::load($pathOverride);
        $state['last_sync_at'] = gmdate('Y-m-d\TH:i:s\Z');
        $state['last_sync_type'] = $syncType;
        $state['last_sync_processed'] = $processed;
        $state['last_sync_ok'] = $ok;
        self::save($state, $pathOverride);
    }

    /** Redact tokens, Bearer credentials, and configured secrets from stored task error strings. */
    public static function sanitizeTaskError(string $error): string
    {
        $clean = trim($error);
        if ($clean === '') {
            return '';
        }
        $clean = preg_replace('/\b(Token|Bearer)\s+[A-Za-z0-9._\-+=:\/]+/i', '$1 [REDACTED]', $clean) ?? $clean;
        foreach (['token', 'write_token', 'webhook_secret', 'api_token'] as $sk) {
            try {
                $val = trim((string) SettingsStore::get($sk, ''));
                if (strlen($val) >= 6) {
                    $clean = str_replace($val, '[REDACTED]', $clean);
                }
            } catch (Throwable) {
            }
        }

        return mb_substr($clean, 0, 500, 'UTF-8');
    }

    /**
     * Record the latest execution status for a specific `nautobot:*` Artisan command.
     *
     * @param array{started_at?:string,finished_at?:string,ok?:bool,counts?:array<string,int|string>,error?:string} $meta
     */
    public static function recordTaskRun(string $task, array $meta, ?string $pathOverride = null): void
    {
        $task = trim($task);
        if ($task === '') {
            return;
        }
        $nowIso = gmdate('Y-m-d\TH:i:s\Z');
        $startedAt = trim((string) ($meta['started_at'] ?? '')) ?: $nowIso;
        $finishedAt = trim((string) ($meta['finished_at'] ?? '')) ?: $nowIso;
        $ok = ! empty($meta['ok']);
        $counts = is_array($meta['counts'] ?? null) ? $meta['counts'] : [];
        $error = self::sanitizeTaskError((string) ($meta['error'] ?? ''));

        if ($pathOverride === null && StateTableHelper::hasTable(self::TASK_RUNS_TABLE)) {
            try {
                $prev = DB::table(self::TASK_RUNS_TABLE)->where('task', $task)->first();
                $lastSuccess = $ok ? $finishedAt : (string) ($prev->last_success_at ?? '');
                DB::table(self::TASK_RUNS_TABLE)->updateOrInsert(
                    ['task' => mb_substr($task, 0, 64, 'UTF-8')],
                    [
                        'started_at' => mb_substr($startedAt, 0, 32, 'UTF-8'),
                        'finished_at' => mb_substr($finishedAt, 0, 32, 'UTF-8'),
                        'ok' => $ok ? 1 : 0,
                        'counts_json' => (string) json_encode($counts, JSON_UNESCAPED_SLASHES),
                        'error' => $error !== '' ? $error : null,
                        'last_success_at' => $lastSuccess !== '' ? mb_substr($lastSuccess, 0, 32, 'UTF-8') : null,
                    ]
                );

                return;
            } catch (Throwable) {
            }
        }

        $state = self::load($pathOverride);
        $tasks = is_array($state['tasks'] ?? null) ? $state['tasks'] : [];
        $prev = is_array($tasks[$task] ?? null) ? $tasks[$task] : [];
        $lastSuccess = $ok ? $finishedAt : (string) ($prev['last_success_at'] ?? '');
        $tasks[$task] = [
            'started_at' => $startedAt,
            'finished_at' => $finishedAt,
            'ok' => $ok,
            'counts' => $counts,
            'error' => $error,
            'last_success_at' => $lastSuccess,
        ];
        $state['tasks'] = $tasks;
        self::save($state, $pathOverride);
    }

    /**
     * Return status rows for every scheduled/known `nautobot:*` task.
     *
     * @return list<array{task:string,label:string,expected_seconds:int|null,state:string,state_label:string,started_at:string,finished_at:string,ok:bool,counts:array<string,mixed>,error:string,last_success_at:string}>
     */
    public static function taskStatuses(?int $nowTs = null, ?string $pathOverride = null): array
    {
        $now = $nowTs ?? time();
        $rows = [];
        if ($pathOverride === null && StateTableHelper::hasTable(self::TASK_RUNS_TABLE)) {
            try {
                foreach (DB::table(self::TASK_RUNS_TABLE)->get() as $r) {
                    $k = (string) ($r->task ?? '');
                    if ($k === '') {
                        continue;
                    }
                    $decodedCounts = json_decode((string) ($r->counts_json ?? '{}'), true);
                    $rows[$k] = [
                        'started_at' => (string) ($r->started_at ?? ''),
                        'finished_at' => (string) ($r->finished_at ?? ''),
                        'ok' => ! empty($r->ok),
                        'counts' => is_array($decodedCounts) ? $decodedCounts : [],
                        'error' => (string) ($r->error ?? ''),
                        'last_success_at' => (string) ($r->last_success_at ?? ''),
                    ];
                }
            } catch (Throwable) {
            }
        } else {
            $state = self::load($pathOverride);
            if (is_array($state['tasks'] ?? null)) {
                $rows = $state['tasks'];
            }
        }

        $out = [];
        foreach (self::SCHEDULED_TASKS as $task => $meta) {
            $r = is_array($rows[$task] ?? null) ? $rows[$task] : null;
            $startedAt = (string) ($r['started_at'] ?? '');
            $finishedAt = (string) ($r['finished_at'] ?? '');
            $ok = ! empty($r['ok']);
            $counts = is_array($r['counts'] ?? null) ? $r['counts'] : [];
            $error = (string) ($r['error'] ?? '');
            $lastSuccess = (string) ($r['last_success_at'] ?? '');
            $expected = $meta['expected_seconds'];

            if ($r === null || $startedAt === '') {
                $status = 'never_run';
                $label = 'Never run';
            } elseif ($expected !== null && (
                $lastSuccess === ''
                || (($ts = strtotime($lastSuccess)) !== false && ($now - $ts) > (3 * $expected))
            )) {
                $status = 'stopped';
                $label = 'Stopped';
            } elseif (! $ok) {
                $status = 'failed';
                $label = 'Failed';
            } else {
                $status = 'ok';
                $label = 'OK';
            }

            $out[] = [
                'task' => $task,
                'label' => $meta['label'],
                'expected_seconds' => $expected,
                'state' => $status,
                'state_label' => $label,
                'started_at' => $startedAt,
                'finished_at' => $finishedAt,
                'ok' => $ok,
                'counts' => $counts,
                'error' => $error,
                'last_success_at' => $lastSuccess,
            ];
        }

        return $out;
    }

    /**
     * Compute summarized API health KPIs.
     *
     * @return array{avg_latency_ms:int,p95_latency_ms:int,rpm:int,total_requests:int,error_count:int,error_rate_pct:float,cache_hits:int,cache_misses:int,cache_hit_rate_pct:float,last_error_at:string,last_sync_at:string,last_sync_type:string,last_sync_processed:int,last_sync_ok:bool,storage_backend?:string}
     */
    public static function summary(?string $pathOverride = null): array
    {
        if ($pathOverride === null && self::useDb()) {
            return self::dbSummary();
        }

        $state = self::load($pathOverride);

        return self::formatSummary($state, 'json');
    }

    /** @return array{avg_latency_ms:int,p95_latency_ms:int,rpm:int,total_requests:int,error_count:int,error_rate_pct:float,cache_hits:int,cache_misses:int,cache_hit_rate_pct:float,last_error_at:string,last_sync_at:string,last_sync_type:string,last_sync_processed:int,last_sync_ok:bool,storage_backend:string} */
    private static function dbSummary(): array
    {
        $state = ['samples' => []];
        try {
            $rows = DB::table(self::METRICS_TABLE)->get();
            foreach ($rows as $row) {
                $k = (string) ($row->metric_key ?? '');
                if ($k === '') {
                    continue;
                }
                if (in_array($k, ['last_error_at', 'last_sync_at', 'last_sync_type'], true)) {
                    $state[$k] = (string) ($row->text_val ?? '');
                } else {
                    $state[$k] = (int) ($row->int_val ?? 0);
                }
            }
            $sampleRows = DB::table(self::SAMPLES_TABLE)
                ->orderByDesc('id')
                ->limit(self::MAX_SAMPLES)
                ->get(['recorded_at', 'latency_ms', 'ok']);
            $samples = [];
            foreach ($sampleRows as $s) {
                $samples[] = [
                    'ts' => (int) ($s->recorded_at ?? 0),
                    'ms' => (int) ($s->latency_ms ?? 0),
                    'ok' => ! empty($s->ok),
                ];
            }
            $state['samples'] = $samples;
        } catch (Throwable) {
            return self::formatSummary(self::load(null), 'json');
        }

        return self::formatSummary($state, 'database');
    }

    /**
     * @param array<string, mixed> $state
     * @return array{avg_latency_ms:int,p95_latency_ms:int,rpm:int,total_requests:int,error_count:int,error_rate_pct:float,cache_hits:int,cache_misses:int,cache_hit_rate_pct:float,last_error_at:string,last_sync_at:string,last_sync_type:string,last_sync_processed:int,last_sync_ok:bool,storage_backend:string}
     */
    private static function formatSummary(array $state, string $backend): array
    {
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
            'storage_backend' => $backend,
        ];
    }

    private static function useDb(): bool
    {
        return StateTableHelper::hasTable(self::METRICS_TABLE) && StateTableHelper::hasTable(self::SAMPLES_TABLE);
    }

    private static function dbIncrement(string $key, int $delta): void
    {
        try {
            $updated = DB::table(self::METRICS_TABLE)->where('metric_key', $key)->increment('int_val', $delta, [
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ]);
            if (! $updated) {
                DB::table(self::METRICS_TABLE)->insertOrIgnore([
                    'metric_key' => $key,
                    'int_val' => $delta,
                    'text_val' => null,
                    'updated_at' => gmdate('Y-m-d H:i:s'),
                ]);
            }
        } catch (Throwable) {
        }
    }

    private static function dbSetInt(string $key, int $val): void
    {
        try {
            DB::table(self::METRICS_TABLE)->updateOrInsert(
                ['metric_key' => $key],
                ['int_val' => $val, 'text_val' => null, 'updated_at' => gmdate('Y-m-d H:i:s')]
            );
        } catch (Throwable) {
        }
    }

    private static function dbSetText(string $key, string $val): void
    {
        try {
            DB::table(self::METRICS_TABLE)->updateOrInsert(
                ['metric_key' => $key],
                ['int_val' => 0, 'text_val' => substr($val, 0, 255), 'updated_at' => gmdate('Y-m-d H:i:s')]
            );
        } catch (Throwable) {
        }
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
