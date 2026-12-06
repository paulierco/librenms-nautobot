<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Services;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Lightweight, fault-tolerant HTTP client for Nautobot 2.x/3.x REST API.
 * Gracefully handles missing optional apps (404) without throwing.
 */
class NautobotClient
{
    private string $baseUrl;
    private string $token;
    private bool $verifySsl;
    private int $timeout;

    public function __construct(
        ?string $baseUrl = null,
        ?string $token = null,
        ?bool $verifySsl = null,
        ?int $timeout = null,
    ) {
        $this->baseUrl = rtrim($baseUrl ?? (string) SettingsStore::get('url', ''), '/');
        $this->token = trim($token ?? (string) SettingsStore::get('token', ''));
        $this->verifySsl = $verifySsl ?? (bool) SettingsStore::get('verify_ssl', true);
        $this->timeout = $timeout ?? (int) SettingsStore::get('timeout', 8);
    }

    public function isConfigured(): bool
    {
        return $this->baseUrl !== '' && $this->token !== '';
    }

    public function baseUrl(): string
    {
        return $this->baseUrl;
    }

    /**
     * Perform a GET request against a Nautobot API path (e.g. '/api/dcim/devices/').
     *
     * @param array<string, mixed> $query
     * @return array{ok:bool,status:int,data:mixed,error:string|null}
     */
    public function get(string $path, array $query = []): array
    {
        if (! $this->isConfigured()) {
            return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'Nautobot URL or API token is not configured.'];
        }

        $url = $this->baseUrl.'/'.ltrim($path, '/');
        try {
            $resp = Http::timeout($this->timeout)
                ->withOptions(['verify' => $this->verifySsl])
                ->withHeaders([
                    'Authorization' => 'Token '.$this->token,
                    'Accept' => 'application/json',
                ])
                ->get($url, $query);

            if ($resp->ok()) {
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
     * Perform a PATCH request against a Nautobot API path (e.g. '/api/dcim/cables/{id}/').
     *
     * @param array<string, mixed> $payload
     * @return array{ok:bool,status:int,data:mixed,error:string|null}
     */
    public function patch(string $path, array $payload = []): array
    {
        if (! $this->isConfigured()) {
            return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'Nautobot URL or API token is not configured.'];
        }

        $url = $this->baseUrl.'/'.ltrim($path, '/');
        try {
            $resp = Http::timeout($this->timeout)
                ->withOptions(['verify' => $this->verifySsl])
                ->withHeaders([
                    'Authorization' => 'Token '.$this->token,
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                ])
                ->patch($url, $payload);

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
     * @return array{ok:bool,status:int,data:mixed,error:string|null}
     */
    public function postMultipart(string $path, string $fileField, string $fileContents, string $fileName, array $fields = []): array
    {
        if (! $this->isConfigured()) {
            return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'Nautobot URL or API token is not configured.'];
        }

        $url = $this->baseUrl.'/'.ltrim($path, '/');
        try {
            $resp = Http::timeout(max($this->timeout, 20))
                ->withOptions(['verify' => $this->verifySsl])
                ->withHeaders([
                    'Authorization' => 'Token '.$this->token,
                    'Accept' => 'application/json',
                ])
                ->attach($fileField, $fileContents, $fileName)
                ->post($url, $fields);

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
     * @return array{ok:bool,status:int,data:mixed,error:string|null}
     */
    public function delete(string $path): array
    {
        if (! $this->isConfigured()) {
            return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'Nautobot URL or API token is not configured.'];
        }

        $url = $this->baseUrl.'/'.ltrim($path, '/');
        try {
            $resp = Http::timeout($this->timeout)
                ->withOptions(['verify' => $this->verifySsl])
                ->withHeaders([
                    'Authorization' => 'Token '.$this->token,
                    'Accept' => 'application/json',
                ])
                ->delete($url);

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

    /**
     * Fetch a paginated list (`results`) from Nautobot, returning [] on 404 (app not installed).
     *
     * @param array<string, mixed> $query
     * @return array{available:bool,items:list<array<string,mixed>>,count:int,error:string|null}
     */
    public function listEndpoint(string $path, array $query = []): array
    {
        $res = $this->get($path, $query);
        if ($res['status'] === 404) {
            return ['available' => false, 'items' => [], 'count' => 0, 'error' => null];
        }
        if (! $res['ok'] || ! is_array($res['data'])) {
            return ['available' => false, 'items' => [], 'count' => 0, 'error' => $res['error'] ?? 'Invalid response'];
        }
        $items = isset($res['data']['results']) && is_array($res['data']['results'])
            ? array_values(array_filter($res['data']['results'], 'is_array'))
            : [];
        $count = (int) ($res['data']['count'] ?? count($items));

        return ['available' => true, 'items' => $items, 'count' => $count, 'error' => null];
    }

    /**
     * Perform a POST request against a Nautobot API path (e.g. '/api/extras/jobs/{id}/run/').
     *
     * @param array<string, mixed> $payload
     * @return array{ok:bool,status:int,data:mixed,error:string|null}
     */
    public function post(string $path, array $payload = []): array
    {
        if (! $this->isConfigured()) {
            return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'Nautobot URL or API token is not configured.'];
        }

        $url = $this->baseUrl.'/'.ltrim($path, '/');
        try {
            $resp = Http::timeout($this->timeout)
                ->withOptions(['verify' => $this->verifySsl])
                ->withHeaders([
                    'Authorization' => 'Token '.$this->token,
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                ])
                ->post($url, $payload);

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
     * Rejects off-origin URLs to prevent SSRF.
     *
     * @return array{ok:bool,status:int,body:string,content_type:string,error:string|null}
     */
    public function getRaw(string $urlOrPath): array
    {
        if (! $this->isConfigured()) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'content_type' => '', 'error' => 'Not configured'];
        }

        $target = trim($urlOrPath);
        if (str_starts_with($target, 'http://') || str_starts_with($target, 'https://')) {
            $baseHost = strtolower((string) parse_url($this->baseUrl, PHP_URL_HOST));
            $targetHost = strtolower((string) parse_url($target, PHP_URL_HOST));
            if ($baseHost === '' || $baseHost !== $targetHost) {
                return ['ok' => false, 'status' => 403, 'body' => '', 'content_type' => '', 'error' => 'Off-origin media URL blocked'];
            }
            $url = $target;
        } else {
            $url = $this->baseUrl.'/'.ltrim($target, '/');
        }

        try {
            $resp = Http::timeout($this->timeout)
                ->withOptions(['verify' => $this->verifySsl, 'allow_redirects' => false])
                ->withHeaders(['Authorization' => 'Token '.$this->token])
                ->get($url);

            $ct = (string) ($resp->header('Content-Type') ?: 'application/octet-stream');
            if ($resp->status() >= 300 && $resp->status() < 400) {
                return ['ok' => false, 'status' => 401, 'body' => '', 'content_type' => '', 'error' => 'Nautobot redirected media request to login'];
            }
            if ($resp->ok()) {
                if (str_contains(strtolower($ct), 'text/html')) {
                    return ['ok' => false, 'status' => 401, 'body' => '', 'content_type' => '', 'error' => 'Nautobot returned HTML instead of image'];
                }

                return [
                    'ok' => true,
                    'status' => $resp->status(),
                    'body' => $resp->body(),
                    'content_type' => $ct,
                    'error' => null,
                ];
            }

            return ['ok' => false, 'status' => $resp->status(), 'body' => '', 'content_type' => '', 'error' => 'HTTP '.$resp->status()];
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
        ]);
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
     * Test connectivity to Nautobot (/api/status/ + optional GraphQL probe) and return latency & app info.
     *
     * @return array{ok:bool,version:string,latency_ms:int,graphql_ok:bool,apps:list<string>,error:string|null}
     */
    public function testConnection(): array
    {
        $t0 = microtime(true);
        $res = $this->get('/api/status/');
        $ms = (int) round((microtime(true) - $t0) * 1000);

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
        $apps = is_array($res['data']['installed_apps'] ?? null) ? array_values($res['data']['installed_apps']) : [];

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
