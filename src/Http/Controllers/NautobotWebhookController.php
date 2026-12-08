<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Http\Controllers;

use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use LibreNMS\Plugins\Nautobot\NautobotServiceProvider;
use LibreNMS\Plugins\Nautobot\Services\SettingsStore;
use Throwable;

/**
 * Receives Nautobot Webhook POST events (`POST /plugin/nautobot/webhook`) signed with
 * HMAC-SHA512 (`X-Hook-Signature`) and immediately invalidates affected device & fleet caches.
 */
final class NautobotWebhookController
{
    public function receive(Request $request): JsonResponse
    {
        if (! NautobotServiceProvider::isEnabled()) {
            return response()->json(['ok' => false, 'error' => 'Plugin disabled'], 404);
        }

        $secret = trim((string) SettingsStore::get('webhook_secret', ''));
        if ($secret === '') {
            return response()->json(['ok' => false, 'error' => 'Webhook receiver not enabled (configure NAUTOBOT_WEBHOOK_SECRET)'], 503);
        }

        $rawBody = (string) $request->getContent();
        $sig = (string) $request->header('X-Hook-Signature', '');
        if (! self::verifySignature($rawBody, $sig, $secret)) {
            return response()->json(['ok' => false, 'error' => 'Invalid X-Hook-Signature'], 401);
        }

        $payload = json_decode($rawBody, true);
        if (! is_array($payload)) {
            return response()->json(['ok' => false, 'error' => 'Invalid JSON payload'], 400);
        }

        $names = self::extractDeviceNames($payload);
        $invalidated = [];

        try {
            Cache::forget('nautobot.fleet.overview');
            if ($names !== [] && class_exists(Device::class)) {
                $q = Device::query();
                foreach ($names as $idx => $name) {
                    $method = $idx === 0 ? 'where' : 'orWhere';
                    $q->{$method}('hostname', $name)
                        ->orWhere('hostname', 'LIKE', $name.'.%')
                        ->orWhere('sysName', $name);
                }
                foreach ($q->limit(20)->pluck('device_id') as $devId) {
                    $id = (int) $devId;
                    Cache::forget('nautobot.device.'.$id);
                    $invalidated[] = $id;
                }
            }
        } catch (Throwable) {
            // ignore cache driver errors
        }

        return response()->json([
            'ok' => true,
            'event' => (string) ($payload['event'] ?? 'unknown'),
            'model' => (string) ($payload['model'] ?? 'unknown'),
            'matched_names' => $names,
            'invalidated_device_ids' => $invalidated,
        ]);
    }

    /** Constant-time HMAC-SHA512 verification matching Nautobot's X-Hook-Signature header. */
    public static function verifySignature(string $rawBody, string $signatureHeader, string $secret): bool
    {
        $sig = strtolower(trim($signatureHeader));
        if ($sig === '' || $secret === '') {
            return false;
        }
        if (str_starts_with($sig, 'sha512=')) {
            $sig = substr($sig, 7);
        }
        $expected = hash_hmac('sha512', $rawBody, $secret);

        return hash_equals($expected, $sig);
    }

    /**
     * Extract candidate device names from Nautobot webhook payloads (Device, Interface, Cable, Circuit, etc.).
     *
     * @param array<string, mixed> $payload
     * @return list<string>
     */
    public static function extractDeviceNames(array $payload): array
    {
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $model = strtolower((string) ($payload['model'] ?? ''));
        $names = [];

        if ($model === 'device' && ! empty($data['name']) && is_string($data['name'])) {
            $names[] = trim($data['name']);
        }
        if (is_array($data['device'] ?? null) && ! empty($data['device']['name'])) {
            $names[] = trim((string) $data['device']['name']);
        }
        foreach (['termination_a', 'termination_b'] as $side) {
            if (is_array($data[$side]['device'] ?? null) && ! empty($data[$side]['device']['name'])) {
                $names[] = trim((string) $data[$side]['device']['name']);
            }
        }
        if (is_array($data['assigned_object']['device'] ?? null) && ! empty($data['assigned_object']['device']['name'])) {
            $names[] = trim((string) $data['assigned_object']['device']['name']);
        }

        return array_values(array_unique(array_filter($names, static fn (string $n): bool => $n !== '')));
    }
}
