<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use LibreNMS\Plugins\Nautobot\Adapters\NautobotAdapterInterface;
use LibreNMS\Plugins\Nautobot\Adapters\NautobotV3Adapter;
use Throwable;

/**
 * Lightweight, fault-tolerant HTTP client for Nautobot 2.x/3.x REST API.
 * Includes separate connect/read timeouts, idempotent GET retries with exponential backoff
 * and Retry-After support, circuit breaker, correlation IDs, and structured logging.
 */
class NautobotClient
{
    public const REDIRECT_WRITE_ERROR = 'Nautobot redirected the request, so nothing was saved. Check the Nautobot URL in Settings (for example http instead of https).';

    private const CIRCUIT_KEY = 'nautobot.circuit_breaker';
    private const CIRCUIT_FAILURE_THRESHOLD = 5;
    private const CIRCUIT_OPEN_SECONDS = 30;
    private const MAX_GET_RETRIES = 2;

    private string $baseUrl;
    private string $token;
    private string $writeToken;
    private bool $verifySsl;
    private string $caBundle;
    private int $timeout;
    private int $connectTimeout;
    private ?float $deadlineAt = null;
    private ?NautobotAdapterInterface $adapterOverride = null;
    private ?string $detectedVersion = null;
    /** @var list<string>|null */
    private ?array $installedApps = null;

    public function __construct(
        ?string $baseUrl = null,
        ?string $token = null,
        ?bool $verifySsl = null,
        ?int $timeout = null,
        ?int $connectTimeout = null,
        ?string $writeToken = null,
        ?string $caBundle = null,
    ) {
        $this->baseUrl = rtrim($baseUrl ?? (string) SettingsStore::get('url', ''), '/');
        $this->token = trim($token ?? (string) SettingsStore::get('token', ''));
        $this->writeToken = trim($writeToken ?? (string) SettingsStore::get('write_token', ''));
        $this->verifySsl = $verifySsl ?? (bool) SettingsStore::get('verify_ssl', true);
        $this->caBundle = trim($caBundle ?? (string) SettingsStore::get('ca_bundle', ''));
        $this->timeout = $timeout ?? (int) SettingsStore::get('timeout', 8);
        $this->connectTimeout = $connectTimeout ?? min($this->timeout, (int) config('nautobot.connect_timeout', 4));
    }

    /** Effective token for write operations (uses dedicated NAUTOBOT_WRITE_TOKEN when configured, else read token). */
    public function writeToken(): string
    {
        return $this->writeToken !== '' ? $this->writeToken : $this->token;
    }

    /** Whether a separate write API token is configured. */
    public function hasDedicatedWriteToken(): bool
    {
        return $this->writeToken !== '' && $this->writeToken !== $this->token;
    }

    /** Effective Guzzle TLS `verify` option: false, custom CA PEM path, or true. */
    public function effectiveVerifyOption(): bool|string
    {
        if (! $this->verifySsl) {
            return false;
        }
        if ($this->caBundle !== '' && is_file($this->caBundle) && is_readable($this->caBundle)) {
            return $this->caBundle;
        }

        return true;
    }

    public function isConfigured(): bool
    {
        return $this->baseUrl !== '' && $this->token !== '';
    }

    public function baseUrl(): string
    {
        return $this->baseUrl;
    }

    /** Set a total wall-clock budget (in seconds) for subsequent HTTP calls on this client instance. */
    public function setBudgetSeconds(float $seconds): void
    {
        $this->deadlineAt = microtime(true) + max(0.5, $seconds);
    }

    /** Set or clear an explicit absolute microtime deadline. */
    public function setDeadline(?float $deadlineAt): void
    {
        $this->deadlineAt = $deadlineAt;
    }

    public function getDeadline(): ?float
    {
        return $this->deadlineAt;
    }

    public function clearDeadline(): void
    {
        $this->deadlineAt = null;
    }

    public function remainingBudgetSeconds(): ?float
    {
        if ($this->deadlineAt === null) {
            return null;
        }

        return max(0.0, $this->deadlineAt - microtime(true));
    }

    /** Return cached list of installed Nautobot apps from `/api/status/`, or null if unknown. @return list<string>|null */
    public function installedApps(): ?array
    {
        if ($this->installedApps !== null) {
            return $this->installedApps;
        }
        if (! $this->isConfigured()) {
            return null;
        }
        $cacheKey = 'nautobot.apps.'.sha1($this->baseUrl);
        try {
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                return $this->installedApps = array_values(array_map('strval', $cached));
            }
        } catch (Throwable) {
        }

        return null;
    }

    /** Classify a Nautobot fetch result into ok / not_installed / no_permission / failed. @param list<string>|null $installedApps */
    public static function classifyFetchStatus(int $httpStatus, ?string $appName = null, ?array $installedApps = null): string
    {
        if ($appName !== null && $appName !== '' && $installedApps !== null) {
            $lower = array_map('strtolower', $installedApps);
            if (! in_array(strtolower($appName), $lower, true)) {
                return 'not_installed';
            }
        }
        if ($httpStatus >= 200 && $httpStatus < 300) {
            return 'ok';
        }
        if ($httpStatus === 404) {
            return 'not_installed';
        }
        if ($httpStatus === 401 || $httpStatus === 403) {
            return 'no_permission';
        }

        return 'failed';
    }

    /** Inject a specific Nautobot API version adapter (primarily for tests or explicit pinning). */
    public function setAdapter(NautobotAdapterInterface $adapter): void
    {
        $this->adapterOverride = $adapter;
        $this->detectedVersion = $adapter->majorVersion().'.x';
    }

    /** Detect and cache the remote Nautobot server version from `/api/status/`. */
    public function detectVersion(): string
    {
        if ($this->detectedVersion !== null) {
            return $this->detectedVersion;
        }
        if (! $this->isConfigured()) {
            return $this->detectedVersion = '3.x';
        }
        $cacheKey = 'nautobot.version.'.sha1($this->baseUrl);
        try {
            $cached = Cache::get($cacheKey);
            if (is_string($cached) && $cached !== '') {
                return $this->detectedVersion = $cached;
            }
        } catch (Throwable) {
        }

        $res = $this->get('/api/status/');
        if ($res['ok'] && is_array($res['data'])) {
            if (isset($res['data']['nautobot-apps']) && is_array($res['data']['nautobot-apps'])) {
                $apps = array_values(array_map('strval', array_keys($res['data']['nautobot-apps'])));
                $this->installedApps = $apps;
                try {
                    Cache::put('nautobot.apps.'.sha1($this->baseUrl), $apps, 600);
                } catch (Throwable) {
                }
            }
            if (! empty($res['data']['nautobot-version'])) {
                $ver = trim((string) $res['data']['nautobot-version']);
                try {
                    Cache::put($cacheKey, $ver, 600);
                } catch (Throwable) {
                }

                return $this->detectedVersion = $ver;
            }
        }

        return $this->detectedVersion = '3.x';
    }

    /** Return the major-version REST API adapter (Nautobot 2.x vs 3.x). */
    public function adapter(): NautobotAdapterInterface
    {
        if ($this->adapterOverride !== null) {
            return $this->adapterOverride;
        }

        return $this->adapterOverride = NautobotV3Adapter::forVersion($this->detectVersion());
    }

    /**
     * Perform an idempotent GET request against a Nautobot API path (e.g. '/api/dcim/devices/').
     * Retries transient 429 (honoring Retry-After), 502/503/504, and transport failures with exponential backoff.
     *
     * @param array<string, mixed> $query
     * @return array{ok:bool,status:int,data:mixed,error:string|null}
     */
    public function get(string $path, array $query = []): array
    {
        if (! $this->isConfigured()) {
            return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'Nautobot URL or API token is not configured.'];
        }
        if ($this->isCircuitOpen()) {
            return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'Nautobot circuit breaker open after repeated failures'];
        }

        $url = $this->baseUrl.'/'.ltrim($path, '/');
        $reqId = self::newCorrelationId();
        $lastError = 'Nautobot request failed';
        $lastStatus = 0;

        for ($attempt = 0; $attempt <= self::MAX_GET_RETRIES; $attempt++) {
            $remaining = $this->remainingBudgetSeconds();
            if ($remaining !== null && $remaining <= 0.05) {
                return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'Nautobot request time limit exceeded.'];
            }
            $reqTimeout = $remaining !== null ? max(1, (int) min($this->timeout, ceil($remaining))) : $this->timeout;
            $budgetConstrained = $remaining !== null && $reqTimeout < $this->timeout;
            $reqConnectTimeout = min($reqTimeout, $this->connectTimeout);

            $t0 = microtime(true);
            try {
                $httpReq = Http::connectTimeout($reqConnectTimeout)
                    ->timeout($reqTimeout)
                    ->withOptions(['verify' => $this->effectiveVerifyOption()])
                    ->withHeaders([
                        'Authorization' => 'Token '.$this->token,
                        'Accept' => 'application/json',
                        'X-Request-ID' => $reqId,
                    ]);
                // Omit the 2nd argument when $query is empty so Laravel/Guzzle preserves any query string in $url (e.g. repeated id=...).
                $resp = $query === [] ? $httpReq->get($url) : $httpReq->get($url, $query);

                $elapsedMs = (int) round((microtime(true) - $t0) * 1000);
                $lastStatus = $resp->status();
                if ($resp->ok()) {
                    $this->recordSuccess();
                    ApiMetricsStore::recordRequest($elapsedMs, true, $lastStatus);

                    return ['ok' => true, 'status' => $lastStatus, 'data' => $resp->json(), 'error' => null];
                }

                $lastError = 'Nautobot HTTP '.$lastStatus;
                if (self::isRetryableStatus($lastStatus) && $attempt < self::MAX_GET_RETRIES) {
                    $delayMs = self::computeRetryDelayMs($attempt, $resp->header('Retry-After'));
                    $remAfter = $this->remainingBudgetSeconds();
                    if ($remAfter === null || ($remAfter * 1000) > $delayMs + 250) {
                        $this->logEvent('warning', 'Transient Nautobot GET error; retrying', [
                            'request_id' => $reqId,
                            'path' => $path,
                            'status' => $lastStatus,
                            'attempt' => $attempt + 1,
                            'delay_ms' => $delayMs,
                        ]);
                        usleep($delayMs * 1000);
                        continue;
                    }
                }

                if ($lastStatus >= 500) {
                    $this->recordFailure($reqId, $path, $lastStatus, $lastError);
                }
                ApiMetricsStore::recordRequest($elapsedMs, false, $lastStatus);

                return [
                    'ok' => false,
                    'status' => $lastStatus,
                    'data' => $resp->json(),
                    'error' => $lastError,
                ];
            } catch (\Illuminate\Http\Client\ConnectionException $e) {
                // Never retry a failed connection. Only skip opening the shared breaker for a
                // timeout (cURL error 28) whose request timeout was shortened by a per-call budget.
                // Refused connections, DNS, and TLS errors always open it immediately.
                $elapsedMs = (int) round((microtime(true) - $t0) * 1000);
                $lastStatus = 0;
                $lastError = $e->getMessage();
                ApiMetricsStore::recordRequest($elapsedMs, false, 0);
                if (! ($budgetConstrained && self::isTimeoutException($e))) {
                    $this->recordFailure($reqId, $path, 0, $lastError, true);
                }

                return ['ok' => false, 'status' => 0, 'data' => null, 'error' => $lastError];
            } catch (Throwable $e) {
                $elapsedMs = (int) round((microtime(true) - $t0) * 1000);
                $lastStatus = 0;
                $lastError = $e->getMessage();
                ApiMetricsStore::recordRequest($elapsedMs, false, 0);
                if (! ($budgetConstrained && self::isTimeoutException($e))) {
                    $this->recordFailure($reqId, $path, 0, $lastError, true);
                }

                return ['ok' => false, 'status' => 0, 'data' => null, 'error' => $lastError];
            }
        }

        return ['ok' => false, 'status' => $lastStatus, 'data' => null, 'error' => $lastError];
    }

    /** Detect transport timeouts (cURL error 28) as distinct from refused/DNS/TLS connection failures. */
    public static function isTimeoutException(Throwable $e): bool
    {
        $msg = strtolower($e->getMessage());

        return str_contains($msg, 'curl error 28')
            || str_contains($msg, 'operation timed out')
            || str_contains($msg, 'connection timed out')
            || str_contains($msg, 'timed out after');
    }

    /** Determine whether an HTTP status code is safe to retry for idempotent GET requests. */
    public static function isRetryableStatus(int $status): bool
    {
        return in_array($status, [429, 502, 503, 504], true);
    }

    /** Compute exponential backoff delay in milliseconds, honoring numeric Retry-After headers (capped at 5s). */
    public static function computeRetryDelayMs(int $attempt, ?string $retryAfterHeader): int
    {
        if ($retryAfterHeader !== null && trim($retryAfterHeader) !== '') {
            $raw = trim($retryAfterHeader);
            if (is_numeric($raw)) {
                return max(100, min(5000, (int) round(((float) $raw) * 1000)));
            }
            $ts = strtotime($raw);
            if ($ts !== false) {
                $delta = $ts - time();
                if ($delta > 0) {
                    return max(100, min(5000, $delta * 1000));
                }
            }
        }
        $base = 200 * (2 ** max(0, $attempt));

        return min(3000, $base + random_int(0, 100));
    }

    public static function newCorrelationId(): string
    {
        try {
            return 'nb-'.bin2hex(random_bytes(6));
        } catch (Throwable) {
            return 'nb-'.substr(md5((string) microtime(true)), 0, 12);
        }
    }

    /** Return current circuit breaker state for the API Health Dashboard. @return array{open:bool,failures:int,open_until:int} */
    public function circuitState(): array
    {
        if (! class_exists(Cache::class)) {
            return ['open' => false, 'failures' => 0, 'open_until' => 0];
        }
        try {
            $state = Cache::get(self::CIRCUIT_KEY);
            if (is_array($state)) {
                $openUntil = (int) ($state['open_until'] ?? 0);

                return [
                    'open' => time() < $openUntil,
                    'failures' => (int) ($state['failures'] ?? 0),
                    'open_until' => $openUntil,
                ];
            }
        } catch (Throwable) {
        }

        return ['open' => false, 'failures' => 0, 'open_until' => 0];
    }

    private function isCircuitOpen(): bool
    {
        if (! class_exists(Cache::class)) {
            return false;
        }
        try {
            $state = Cache::get(self::CIRCUIT_KEY);
            if (is_array($state) && isset($state['open_until']) && time() < (int) $state['open_until']) {
                return true;
            }
        } catch (Throwable) {
            return false;
        }

        return false;
    }

    private function recordSuccess(): void
    {
        if (! class_exists(Cache::class)) {
            return;
        }
        try {
            if (Cache::has(self::CIRCUIT_KEY)) {
                Cache::forget(self::CIRCUIT_KEY);
            }
        } catch (Throwable) {
        }
    }

    private function recordFailure(string $reqId, string $path, int $status, string $error, bool $openImmediately = false): void
    {
        $this->logEvent('error', 'Nautobot API request failed', [
            'request_id' => $reqId,
            'path' => $path,
            'status' => $status,
            'error' => $error,
        ]);
        if (! class_exists(Cache::class)) {
            return;
        }
        try {
            $state = Cache::get(self::CIRCUIT_KEY);
            $failures = is_array($state) ? ((int) ($state['failures'] ?? 0) + 1) : 1;
            $openUntil = ($openImmediately || $failures >= self::CIRCUIT_FAILURE_THRESHOLD) ? (time() + self::CIRCUIT_OPEN_SECONDS) : 0;
            Cache::put(self::CIRCUIT_KEY, ['failures' => $failures, 'open_until' => $openUntil], self::CIRCUIT_OPEN_SECONDS * 2);
        } catch (Throwable) {
        }
    }

    /** @param array<string, mixed> $context */
    private function logEvent(string $level, string $message, array $context = []): void
    {
        if (! class_exists(Log::class)) {
            return;
        }
        try {
            Log::{$level}('[librenms-nautobot] '.$message, $context);
        } catch (Throwable) {
        }
    }

    /**
     * Perform a PATCH request against a Nautobot API path (e.g. '/api/dcim/cables/{id}/').
     *
     * @param array<string, mixed> $payload
     * @return array{ok:bool,status:int,data:mixed,error:string|null,redirected?:bool}
     */
    public function patch(string $path, array $payload = []): array
    {
        if (! $this->isConfigured()) {
            return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'Nautobot URL or API token is not configured.'];
        }

        $url = $this->baseUrl.'/'.ltrim($path, '/');
        try {
            $resp = Http::connectTimeout($this->connectTimeout)
                ->timeout($this->timeout)
                ->withOptions(['verify' => $this->effectiveVerifyOption(), 'allow_redirects' => false])
                ->withHeaders([
                    'Authorization' => 'Token '.$this->writeToken(),
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                    'X-Request-ID' => self::newCorrelationId(),
                ])
                ->patch($url, $payload);

            if ($resp->status() >= 300 && $resp->status() < 400) {
                return ['ok' => false, 'status' => $resp->status(), 'data' => null, 'error' => self::REDIRECT_WRITE_ERROR, 'redirected' => true];
            }
            if ($resp->successful()) {
                return ['ok' => true, 'status' => $resp->status(), 'data' => $resp->json(), 'error' => null];
            }

            return [
                'ok' => false,
                'status' => $resp->status(),
                'data' => $resp->json(),
                'error' => self::extractApiError($resp->json(), $resp->status()),
            ];
        } catch (Throwable $e) {
            return ['ok' => false, 'status' => 0, 'data' => null, 'error' => $e->getMessage()];
        }
    }

    /**
     * Perform a multipart file upload POST against a Nautobot API path (e.g. '/api/extras/image-attachments/').
     *
     * @param array<string, mixed> $fields
     * @return array{ok:bool,status:int,data:mixed,error:string|null,redirected?:bool}
     */
    public function postMultipart(string $path, string $fileField, string $fileContents, string $fileName, array $fields = []): array
    {
        if (! $this->isConfigured()) {
            return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'Nautobot URL or API token is not configured.'];
        }

        $url = $this->baseUrl.'/'.ltrim($path, '/');
        try {
            $resp = Http::timeout(max($this->timeout, 20))
                ->withOptions(['verify' => $this->effectiveVerifyOption(), 'allow_redirects' => false])
                ->withHeaders([
                    'Authorization' => 'Token '.$this->writeToken(),
                    'Accept' => 'application/json',
                ])
                ->attach($fileField, $fileContents, $fileName)
                ->post($url, $fields);

            if ($resp->status() >= 300 && $resp->status() < 400) {
                return ['ok' => false, 'status' => $resp->status(), 'data' => null, 'error' => self::REDIRECT_WRITE_ERROR, 'redirected' => true];
            }
            if ($resp->successful()) {
                return ['ok' => true, 'status' => $resp->status(), 'data' => $resp->json(), 'error' => null];
            }

            return [
                'ok' => false,
                'status' => $resp->status(),
                'data' => $resp->json(),
                'error' => self::extractApiError($resp->json(), $resp->status()),
            ];
        } catch (Throwable $e) {
            return ['ok' => false, 'status' => 0, 'data' => null, 'error' => $e->getMessage()];
        }
    }

    /**
     * Perform a DELETE request against a Nautobot API path (e.g. '/api/dcim/cables/{id}/').
     *
     * @return array{ok:bool,status:int,data:mixed,error:string|null,redirected?:bool}
     */
    public function delete(string $path): array
    {
        if (! $this->isConfigured()) {
            return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'Nautobot URL or API token is not configured.'];
        }

        $url = $this->baseUrl.'/'.ltrim($path, '/');
        try {
            $resp = Http::connectTimeout($this->connectTimeout)
                ->timeout($this->timeout)
                ->withOptions(['verify' => $this->effectiveVerifyOption(), 'allow_redirects' => false])
                ->withHeaders([
                    'Authorization' => 'Token '.$this->writeToken(),
                    'Accept' => 'application/json',
                    'X-Request-ID' => self::newCorrelationId(),
                ])
                ->delete($url);

            if ($resp->status() >= 300 && $resp->status() < 400) {
                return ['ok' => false, 'status' => $resp->status(), 'data' => null, 'error' => self::REDIRECT_WRITE_ERROR, 'redirected' => true];
            }
            if ($resp->successful()) {
                return ['ok' => true, 'status' => $resp->status(), 'data' => $resp->json(), 'error' => null];
            }

            return [
                'ok' => false,
                'status' => $resp->status(),
                'data' => $resp->json(),
                'error' => self::extractApiError($resp->json(), $resp->status()),
            ];
        } catch (Throwable $e) {
            return ['ok' => false, 'status' => 0, 'data' => null, 'error' => $e->getMessage()];
        }
    }

    private static function extractApiError(mixed $json, int $status): string
    {
        if (is_array($json)) {
            if (isset($json['detail']) && is_string($json['detail'])) {
                return $json['detail'];
            }
            $parts = [];
            foreach ($json as $field => $val) {
                if (is_array($val)) {
                    $parts[] = $field.': '.implode(', ', array_map('strval', $val));
                } elseif (is_scalar($val)) {
                    $parts[] = $field.': '.(string) $val;
                }
            }
            if ($parts !== []) {
                return implode(' | ', array_slice($parts, 0, 3));
            }
        }

        return 'Nautobot HTTP '.$status;
    }

    /** Allowed image MIME types for the media proxy (excludes SVG/HTML to prevent stored XSS). */
    public const ALLOWED_IMAGE_MIMES = [
        'image/png',
        'image/jpeg',
        'image/jpg',
        'image/gif',
        'image/webp',
        'image/bmp',
        'image/avif',
    ];

    /** Maximum image download size in bytes (8 MB). */
    public const MAX_MEDIA_BYTES = 8 * 1024 * 1024;

    /** Classify a Nautobot HTTP status code into a structured UI error type. */
    public static function classifyHttpError(int $status, ?string $error = null): string
    {
        if ($status === 0) {
            return 'connection_failed';
        }
        if ($status === 401) {
            return 'auth_failed';
        }
        if ($status === 403) {
            return 'access_denied';
        }
        if ($status === 429) {
            return 'rate_limited';
        }
        if ($status >= 500) {
            return 'connection_failed';
        }

        return $error !== null && $error !== '' ? 'api_error' : 'none';
    }

    /** Human-readable label for a classified error type. */
    public static function errorTypeLabel(string $errorType): string
    {
        return match ($errorType) {
            'connection_failed' => 'Connection failed',
            'auth_failed' => 'Authentication failed',
            'access_denied' => 'Access denied',
            'rate_limited' => 'Rate limited',
            'incomplete' => 'Incomplete results',
            default => 'API error',
        };
    }

    /**
     * Fetch a single page of a paginated Nautobot list endpoint, returning [] on 404 (app not installed)
     * and explicitly reporting `next` URL, `truncated` flag, and classified `error_type`.
     *
     * @param array<string, mixed> $query
     * @return array{available:bool,items:list<array<string,mixed>>,count:int,next:string|null,truncated:bool,error:string|null,error_type:string}
     */
    public function listPage(string $path, array $query = []): array
    {
        $res = $this->get($path, $query);
        $httpStatus = (int) ($res['status'] ?? 0);
        if ($httpStatus === 404) {
            return ['available' => false, 'items' => [], 'count' => 0, 'next' => null, 'truncated' => false, 'error' => null, 'error_type' => 'not_found', 'state' => 'not_installed', 'http_status' => 404];
        }
        if (! $res['ok'] || ! is_array($res['data'])) {
            $err = $res['error'] ?? 'Invalid response';
            $errType = self::classifyHttpError($httpStatus, $err);
            $state = self::classifyFetchStatus($httpStatus);

            return ['available' => false, 'items' => [], 'count' => 0, 'next' => null, 'truncated' => false, 'error' => $err, 'error_type' => $errType, 'state' => $state, 'http_status' => $httpStatus];
        }
        $items = isset($res['data']['results']) && is_array($res['data']['results'])
            ? array_values(array_filter($res['data']['results'], 'is_array'))
            : [];
        $count = (int) ($res['data']['count'] ?? count($items));
        $next = isset($res['data']['next']) && is_string($res['data']['next']) && trim($res['data']['next']) !== ''
            ? trim($res['data']['next'])
            : null;
        $truncated = $next !== null || $count > count($items);

        return [
            'available' => true,
            'items' => $items,
            'count' => $count,
            'next' => $next,
            'truncated' => $truncated,
            'error' => null,
            'error_type' => 'none',
            'state' => 'ok',
            'http_status' => $httpStatus,
        ];
    }

    /**
     * Backwards-compatible alias for single-page list fetch (use `listAll()` or `paginate()` when full datasets are needed).
     *
     * @param array<string, mixed> $query
     * @return array{available:bool,items:list<array<string,mixed>>,count:int,next:string|null,truncated:bool,error:string|null}
     */
    public function listEndpoint(string $path, array $query = []): array
    {
        return $this->listPage($path, $query);
    }

    /**
     * Stream pages from a paginated Nautobot endpoint, following `next` safely (same-origin only)
     * up to $maxPages / $maxItems.
     *
     * @param array<string, mixed> $query
     * @return \Generator<int, array{available:bool,items:list<array<string,mixed>>,count:int,page:int,truncated:bool,error:string|null}>
     */
    public function paginate(string $path, array $query = [], int $maxPages = 50, int $maxItems = 10000): \Generator
    {
        $nextPath = $path;
        $nextQuery = $query;
        $pageNum = 0;
        $seenItems = 0;
        $maxPages = max(1, $maxPages);
        $maxItems = max(1, $maxItems);

        while ($nextPath !== null && $pageNum < $maxPages && $seenItems < $maxItems) {
            $pageNum++;
            $page = $this->listPage($nextPath, $nextQuery);
            if (! $page['available']) {
                yield [
                    'available' => false,
                    'items' => [],
                    'count' => 0,
                    'page' => $pageNum,
                    'truncated' => false,
                    'error' => $page['error'],
                    'error_type' => $page['error_type'],
                    'state' => $page['state'] ?? 'failed',
                    'http_status' => $page['http_status'] ?? 0,
                ];

                return;
            }

            $remaining = $maxItems - $seenItems;
            $slice = count($page['items']) > $remaining ? array_slice($page['items'], 0, $remaining) : $page['items'];
            $seenItems += count($slice);

            $resolvedNext = $page['next'] !== null ? $this->resolveSameOriginNext($page['next'], $path) : null;
            $rejectedNext = $page['next'] !== null && $resolvedNext === null;
            $hitLimit = $resolvedNext !== null && ($pageNum >= $maxPages || $seenItems >= $maxItems);
            $hitItemCap = count($slice) < count($page['items']);

            yield [
                'available' => true,
                'items' => $slice,
                'count' => $page['count'],
                'page' => $pageNum,
                'truncated' => $hitLimit || $hitItemCap || $rejectedNext,
                'error' => $rejectedNext ? 'Pagination next URL was rejected (unexpected path).' : null,
                'state' => $rejectedNext ? 'failed' : 'ok',
                'http_status' => $page['http_status'] ?? 200,
            ];

            if ($resolvedNext === null || $hitLimit || $hitItemCap) {
                return;
            }
            $nextPath = $resolvedNext['path'];
            $nextQuery = $resolvedNext['query'];
        }
    }

    /**
     * Retrieve all pages from a Nautobot list endpoint (following `next`), with explicit
     * safety limits and incomplete-result (`truncated`) detection.
     *
     * @param array<string, mixed> $query
     * @return array{available:bool,items:list<array<string,mixed>>,count:int,pages:int,truncated:bool,error:string|null}
     */
    public function listAll(string $path, array $query = [], int $maxPages = 50, int $maxItems = 10000): array
    {
        if (! isset($query['limit'])) {
            $query['limit'] = 250;
        }
        $all = [];
        $totalCount = 0;
        $pages = 0;
        $truncated = false;
        $available = false;
        $lastError = null;
        $lastState = 'ok';

        foreach ($this->paginate($path, $query, $maxPages, $maxItems) as $page) {
            if (! $page['available']) {
                if ($pages === 0) {
                    return [
                        'available' => false, 'items' => [], 'count' => 0, 'pages' => 0, 'truncated' => false,
                        'error' => $page['error'], 'error_type' => $page['error_type'] ?? 'api_error',
                        'state' => $page['state'] ?? 'failed', 'http_status' => $page['http_status'] ?? 0,
                    ];
                }
                // Partial failure mid-pagination: mark truncated & surface error.
                return [
                    'available' => true, 'items' => $all, 'count' => $totalCount, 'pages' => $pages, 'truncated' => true,
                    'error' => $page['error'], 'error_type' => $page['error_type'] ?? 'incomplete',
                    'state' => $page['state'] ?? 'failed', 'http_status' => $page['http_status'] ?? 0,
                ];
            }
            $available = true;
            $pages = $page['page'];
            $totalCount = max($totalCount, $page['count']);
            foreach ($page['items'] as $item) {
                $all[] = $item;
            }
            if ($page['truncated']) {
                $truncated = true;
            }
            if (! empty($page['error'])) {
                $lastError = (string) $page['error'];
                $lastState = (string) ($page['state'] ?? 'failed');
            }
        }

        if ($totalCount > count($all)) {
            $truncated = true;
        }

        return [
            'available' => $available,
            'items' => $all,
            'count' => $totalCount > 0 ? $totalCount : count($all),
            'pages' => $pages,
            'truncated' => $truncated,
            'error' => $lastError,
            'error_type' => $truncated ? 'incomplete' : 'none',
            'state' => $lastError !== null ? $lastState : 'ok',
            'http_status' => 200,
        ];
    }

    /**
     * Extract ONLY path and query from a Nautobot pagination `next` URL so requests behind a
     * reverse proxy (different scheme/host) always go to the configured base URL and never leak
     * the API token to the host inside `next`. Rejects path traversal and mismatched API paths.
     *
     * @return array{path:string,query:array<string,mixed>}|null
     */
    public function resolveSameOriginNext(string $nextUrl, string $expectedPath = ''): ?array
    {
        $nextUrl = trim($nextUrl);
        if ($nextUrl === '') {
            return null;
        }
        $parsed = parse_url($nextUrl);
        if (! is_array($parsed) || empty($parsed['path'])) {
            return null;
        }
        $nextPath = (string) $parsed['path'];
        // Reject path traversal sequences.
        if (str_contains($nextPath, '..') || str_contains(rawurldecode($nextPath), '..')) {
            return null;
        }
        // Strip baseUrl path prefix (e.g. '/nautobot') so subsequent get($path) does not double it.
        $basePath = rtrim((string) (parse_url($this->baseUrl, PHP_URL_PATH) ?? ''), '/');
        if ($basePath !== '' && $basePath !== '/') {
            if (str_starts_with($nextPath, $basePath.'/')) {
                $nextPath = substr($nextPath, strlen($basePath));
            } elseif ($nextPath === $basePath) {
                $nextPath = '/';
            }
        }
        $nextPath = '/'.ltrim($nextPath, '/');
        if ($expectedPath !== '') {
            $expNorm = rtrim('/'.ltrim(trim($expectedPath), '/'), '/');
            $gotNorm = rtrim($nextPath, '/');
            if ($expNorm !== $gotNorm) {
                return null;
            }
        }
        $query = [];
        if (! empty($parsed['query'])) {
            parse_str((string) $parsed['query'], $query);
        }

        return [
            'path' => $nextPath,
            'query' => $query,
        ];
    }

    /** Strictly compare scheme, host, and effective port (blocks HTTPS->HTTP downgrade & cross-port SSRF). */
    public static function matchesOrigin(string $baseUrl, string $targetUrl): bool
    {
        $b = parse_url($baseUrl);
        $t = parse_url($targetUrl);
        if (! is_array($b) || ! is_array($t)) {
            return false;
        }
        if (! empty($t['user']) || ! empty($t['pass'])) {
            return false;
        }
        $bScheme = strtolower((string) ($b['scheme'] ?? ''));
        $tScheme = strtolower((string) ($t['scheme'] ?? ''));
        $bHost = strtolower((string) ($b['host'] ?? ''));
        $tHost = strtolower((string) ($t['host'] ?? ''));
        if ($bScheme === '' || $bHost === '' || $tScheme !== $bScheme || $tHost !== $bHost) {
            return false;
        }
        $bPort = (int) ($b['port'] ?? ($bScheme === 'https' ? 443 : 80));
        $tPort = (int) ($t['port'] ?? ($tScheme === 'https' ? 443 : 80));

        return $bPort === $tPort;
    }

    /**
     * Validate a Nautobot media URL or relative path: enforces same scheme/host/port,
     * prevents HTTPS-to-HTTP downgrade, blocks path traversal, and restricts to Nautobot media paths.
     *
     * @return array{ok:bool,url:string,error:string|null}
     */
    public function validateMediaUrl(string $urlOrPath): array
    {
        $target = trim($urlOrPath);
        if ($target === '') {
            return ['ok' => false, 'url' => '', 'error' => 'Empty media URL'];
        }

        if (preg_match('/\A[a-z][a-z0-9+.-]*:/i', $target)) {
            if (! self::matchesOrigin($this->baseUrl, $target)) {
                return ['ok' => false, 'url' => '', 'error' => 'Off-origin, downgraded, or cross-port media URL blocked'];
            }
            $path = (string) (parse_url($target, PHP_URL_PATH) ?? '');
            $fullUrl = $target;
        } else {
            if (str_starts_with($target, '//')) {
                return ['ok' => false, 'url' => '', 'error' => 'Protocol-relative media URL blocked'];
            }
            $path = '/'.ltrim((string) (parse_url($target, PHP_URL_PATH) ?? ''), '/');
            $fullUrl = $this->baseUrl.$path;
        }

        if (str_contains($path, '..') || str_contains($path, '\\')) {
            return ['ok' => false, 'url' => '', 'error' => 'Invalid media path'];
        }
        $allowedPrefix = str_starts_with($path, '/media/')
            || str_starts_with($path, '/api/extras/image-attachments/');
        if (! $allowedPrefix) {
            return ['ok' => false, 'url' => '', 'error' => 'Media path outside allowed Nautobot media prefixes'];
        }

        return ['ok' => true, 'url' => $fullUrl, 'error' => null];
    }

    /**
     * Perform a POST request against a Nautobot API path (e.g. '/api/extras/jobs/{id}/run/').
     *
     * @param array<string, mixed> $payload
     * @return array{ok:bool,status:int,data:mixed,error:string|null,redirected?:bool}
     */
    public function post(string $path, array $payload = [], bool $useWriteToken = true): array
    {
        if (! $this->isConfigured()) {
            return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'Nautobot URL or API token is not configured.'];
        }

        $url = $this->baseUrl.'/'.ltrim($path, '/');
        $tok = $useWriteToken ? $this->writeToken() : $this->token;
        try {
            $resp = Http::connectTimeout($this->connectTimeout)
                ->timeout($this->timeout)
                ->withOptions(['verify' => $this->effectiveVerifyOption(), 'allow_redirects' => false])
                ->withHeaders([
                    'Authorization' => 'Token '.$tok,
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                    'X-Request-ID' => self::newCorrelationId(),
                ])
                ->post($url, $payload);

            if ($resp->status() >= 300 && $resp->status() < 400) {
                return ['ok' => false, 'status' => $resp->status(), 'data' => null, 'error' => self::REDIRECT_WRITE_ERROR, 'redirected' => true];
            }
            if ($resp->successful()) {
                return ['ok' => true, 'status' => $resp->status(), 'data' => $resp->json(), 'error' => null];
            }

            return [
                'ok' => false,
                'status' => $resp->status(),
                'data' => $resp->json(),
                'error' => 'Nautobot HTTP '.$resp->status(),
            ];
        } catch (Throwable $e) {
            return ['ok' => false, 'status' => 0, 'data' => null, 'error' => $e->getMessage()];
        }
    }

    /**
     * Fetch a binary media asset (e.g. Nautobot ImageAttachment) from the configured Nautobot host.
     * Enforces strict scheme/host/port origin match, allowed media path, image MIME allowlist,
     * disabled redirects, and streaming max-size cap (8 MB).
     *
     * @return array{ok:bool,status:int,body:string,content_type:string,error:string|null}
     */
    public function getRaw(string $urlOrPath, int $maxBytes = self::MAX_MEDIA_BYTES): array
    {
        if (! $this->isConfigured()) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'content_type' => '', 'error' => 'Not configured'];
        }

        $check = $this->validateMediaUrl($urlOrPath);
        if (! $check['ok']) {
            return ['ok' => false, 'status' => 403, 'body' => '', 'content_type' => '', 'error' => $check['error']];
        }
        $url = $check['url'];

        try {
            $resp = Http::timeout($this->timeout)
                ->withOptions(['verify' => $this->effectiveVerifyOption(), 'allow_redirects' => false, 'stream' => true])
                ->withHeaders(['Authorization' => 'Token '.$this->token])
                ->get($url);

            if ($resp->status() >= 300 && $resp->status() < 400) {
                return ['ok' => false, 'status' => 401, 'body' => '', 'content_type' => '', 'error' => 'Nautobot redirected media request to login'];
            }
            if (! $resp->ok()) {
                return ['ok' => false, 'status' => $resp->status(), 'body' => '', 'content_type' => '', 'error' => 'HTTP '.$resp->status()];
            }

            $rawCt = (string) ($resp->header('Content-Type') ?: '');
            $mime = strtolower(trim(explode(';', $rawCt, 2)[0]));
            if (! in_array($mime, self::ALLOWED_IMAGE_MIMES, true)) {
                return ['ok' => false, 'status' => 415, 'body' => '', 'content_type' => '', 'error' => 'Unsupported media Content-Type: '.($mime ?: 'unknown')];
            }

            $contentLen = $resp->header('Content-Length');
            if (is_numeric($contentLen) && (int) $contentLen > $maxBytes) {
                return ['ok' => false, 'status' => 413, 'body' => '', 'content_type' => '', 'error' => 'Image exceeds maximum allowed size'];
            }

            // Stream response in 64 KB chunks so oversized payloads never exhaust PHP memory.
            $stream = $resp->toPsrResponse()->getBody();
            $body = '';
            $readBytes = 0;
            while (! $stream->eof()) {
                $chunk = $stream->read(65536);
                if ($chunk === '') {
                    break;
                }
                $readBytes += strlen($chunk);
                if ($readBytes > $maxBytes) {
                    $stream->close();

                    return ['ok' => false, 'status' => 413, 'body' => '', 'content_type' => '', 'error' => 'Image exceeds maximum allowed size'];
                }
                $body .= $chunk;
            }
            $stream->close();

            return [
                'ok' => true,
                'status' => $resp->status(),
                'body' => $body,
                'content_type' => $mime,
                'error' => null,
            ];
        } catch (Throwable $e) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'content_type' => '', 'error' => $e->getMessage()];
        }
    }

    /**
     * Execute a Nautobot GraphQL query at /api/graphql/.
     *
     * @param array<string, mixed> $variables
     * @return array{ok:bool,data:array<string,mixed>|null,error:string|null}
     */
    public function graphql(string $query, array $variables = []): array
    {
        $res = $this->post('/api/graphql/', [
            'query' => $query,
            'variables' => $variables === [] ? new \stdClass() : $variables,
        ], false);
        if (! $res['ok'] || ! is_array($res['data'])) {
            return ['ok' => false, 'data' => null, 'error' => $res['error'] ?? 'GraphQL request failed'];
        }
        if (! empty($res['data']['errors']) && is_array($res['data']['errors'])) {
            $first = $res['data']['errors'][0]['message'] ?? 'GraphQL error';

            return ['ok' => false, 'data' => null, 'error' => (string) $first];
        }

        return [
            'ok' => true,
            'data' => is_array($res['data']['data'] ?? null) ? $res['data']['data'] : [],
            'error' => null,
        ];
    }

    /**
     * Installed Nautobot Apps from /api/status/ as "name version" strings.
     *
     * @param array<string, mixed> $status
     * @return list<string>
     */
    public static function appsFromStatus(array $status): array
    {
        $apps = $status['nautobot-apps'] ?? $status['plugins'] ?? null;
        $out = [];
        foreach (is_array($apps) ? $apps : [] as $name => $version) {
            $out[] = trim($name.' '.(is_scalar($version) ? $version : ''));
        }

        return $out;
    }

    /**
     * Test connectivity to Nautobot (/api/status/ + optional GraphQL probe) and return latency & app info.
     * Refuses redirects to another scheme/host so misconfigured URLs (e.g. http instead of https)
     * surface immediately without leaking the API token.
     *
     * @return array{ok:bool,version:string,latency_ms:int,graphql_ok:bool,apps:list<string>,error:string|null,redirected?:bool}
     */
    public function testConnection(): array
    {
        if (! $this->isConfigured()) {
            return [
                'ok' => false,
                'version' => '',
                'latency_ms' => 0,
                'graphql_ok' => false,
                'apps' => [],
                'error' => 'Nautobot URL or API token is not configured.',
            ];
        }

        $t0 = microtime(true);
        $url = $this->baseUrl.'/api/status/';
        $res = null;
        try {
            $resp = Http::connectTimeout($this->connectTimeout)
                ->timeout($this->timeout)
                ->withOptions(['verify' => $this->effectiveVerifyOption(), 'allow_redirects' => false])
                ->withHeaders([
                    'Authorization' => 'Token '.$this->token,
                    'Accept' => 'application/json',
                    'X-Request-ID' => self::newCorrelationId(),
                ])
                ->get($url);
            $ms = (int) round((microtime(true) - $t0) * 1000);
            $status = $resp->status();
            if ($status >= 300 && $status < 400) {
                $loc = trim((string) $resp->header('Location'));
                $crossOrigin = $loc === ''
                    || str_starts_with($loc, '//')
                    || (preg_match('/\A[a-z][a-z0-9+.-]*:/i', $loc) === 1 && ! self::matchesOrigin($this->baseUrl, $loc));

                return [
                    'ok' => false,
                    'version' => '',
                    'latency_ms' => $ms,
                    'graphql_ok' => false,
                    'apps' => [],
                    'error' => $crossOrigin ? self::REDIRECT_WRITE_ERROR : 'Nautobot redirected /api/status/ (HTTP '.$status.'). Check the configured Nautobot URL.',
                    'redirected' => true,
                ];
            }
            if ($resp->ok()) {
                $res = ['ok' => true, 'data' => $resp->json(), 'error' => null];
            } else {
                $res = ['ok' => false, 'data' => null, 'error' => 'Nautobot HTTP '.$status];
            }
        } catch (Throwable $e) {
            $ms = (int) round((microtime(true) - $t0) * 1000);
            $res = ['ok' => false, 'data' => null, 'error' => $e->getMessage()];
        }

        if (! $res['ok'] || ! is_array($res['data'])) {
            return [
                'ok' => false,
                'version' => '',
                'latency_ms' => $ms,
                'graphql_ok' => false,
                'apps' => [],
                'error' => $res['error'] ?? 'Unable to reach Nautobot',
            ];
        }

        $gql = $this->graphql('{ __typename }');
        $apps = self::appsFromStatus($res['data']);

        return [
            'ok' => true,
            'version' => (string) ($res['data']['nautobot-version'] ?? '2.x'),
            'latency_ms' => $ms,
            'graphql_ok' => $gql['ok'],
            'apps' => $apps,
            'error' => null,
        ];
    }
}
