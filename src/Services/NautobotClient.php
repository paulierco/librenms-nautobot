<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Services;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Lightweight, fault-tolerant HTTP client for Nautobot 2.x REST API.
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
        $this->baseUrl = rtrim($baseUrl ?? (string) config('nautobot.url', ''), '/');
        $this->token = trim($token ?? (string) config('nautobot.token', ''));
        $this->verifySsl = $verifySsl ?? (bool) config('nautobot.verify_ssl', true);
        $this->timeout = $timeout ?? (int) config('nautobot.timeout', 8);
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
                ->withOptions(['verify' => $this->verifySsl])
                ->withHeaders(['Authorization' => 'Token '.$this->token])
                ->get($url);

            if ($resp->ok()) {
                return [
                    'ok' => true,
                    'status' => $resp->status(),
                    'body' => $resp->body(),
                    'content_type' => (string) ($resp->header('Content-Type') ?: 'application/octet-stream'),
                    'error' => null,
                ];
            }

            return ['ok' => false, 'status' => $resp->status(), 'body' => '', 'content_type' => '', 'error' => 'HTTP '.$resp->status()];
        } catch (Throwable $e) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'content_type' => '', 'error' => $e->getMessage()];
        }
    }
}
