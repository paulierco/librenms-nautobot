<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Http\Controllers;

use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use LibreNMS\Plugins\Nautobot\Http\Middleware\NautobotApiAuth;
use LibreNMS\Plugins\Nautobot\NautobotServiceProvider;
use LibreNMS\Plugins\Nautobot\Services\NautobotDataService;
use LibreNMS\Plugins\Nautobot\Services\SettingsStore;

/**
 * Strictly read-only AI & MCP (Model Context Protocol) tool registry and dispatcher
 * for internal AI troubleshooting platforms and automation agents.
 *
 * All tools are read-only by design; remediation must go through approved Nautobot/Semaphore workflows.
 */
final class NautobotMcpController
{
    /** Return the 12 read-only MCP tool definitions and input schemas. */
    public function tools(): JsonResponse
    {
        abort_unless(NautobotServiceProvider::isEnabled(), 403);

        return response()->json([
            'protocol' => 'mcp-http-v1',
            'read_only' => true,
            'tools' => self::toolManifest(),
        ]);
    }

    /** Execute a single read-only MCP tool by name (HTTP helper endpoint). */
    public function call(Request $request, NautobotDataService $service): JsonResponse
    {
        abort_unless(NautobotServiceProvider::isEnabled(), 403);

        $tool = trim((string) $request->input('tool', ''));
        $args = is_array($request->input('arguments')) ? $request->input('arguments') : [];
        $isBearer = (bool) $request->attributes->get(NautobotApiAuth::ATTR_BEARER, false);

        return $this->dispatchTool($request, $tool, $args, $service, $isBearer);
    }

    /**
     * Standard MCP JSON-RPC 2.0 endpoint (`POST /api/nautobot/v1/mcp`).
     * Supports `initialize`, `notifications/initialized`, `tools/list`, and `tools/call`.
     * Protected by `NautobotApiAuth` (Bearer API token or authenticated LibreNMS session).
     */
    public function jsonRpc(Request $request, NautobotDataService $service): JsonResponse
    {
        abort_unless(NautobotServiceProvider::isEnabled(), 403);

        $payload = json_decode((string) $request->getContent(), true);
        if (! is_array($payload)) {
            $payload = $request->all();
        }
        $id = $payload['id'] ?? null;
        $method = trim((string) ($payload['method'] ?? ''));
        $params = is_array($payload['params'] ?? null) ? $payload['params'] : [];
        $isBearer = (bool) $request->attributes->get(NautobotApiAuth::ATTR_BEARER, false);

        if ($method === 'notifications/initialized') {
            return response()->json(['jsonrpc' => '2.0', 'id' => $id, 'result' => new \stdClass()], 200);
        }

        if ($method === 'initialize') {
            return response()->json([
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => [
                    'protocolVersion' => '2024-11-05',
                    'capabilities' => ['tools' => ['listChanged' => false]],
                    'serverInfo' => ['name' => 'librenms-nautobot', 'version' => '1.27.0'],
                ],
            ]);
        }

        if ($method === 'tools/list') {
            $tools = array_map(static function (array $t): array {
                $props = [];
                foreach ($t['parameters'] as $k => $desc) {
                    $props[$k] = ['type' => str_contains($desc, 'int') ? 'integer' : 'string', 'description' => $desc];
                }

                return [
                    'name' => $t['name'],
                    'description' => $t['description'],
                    'inputSchema' => ['type' => 'object', 'properties' => $props],
                ];
            }, self::toolManifest());

            return response()->json([
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => ['tools' => $tools],
            ]);
        }

        if ($method === 'tools/call') {
            $tool = trim((string) ($params['name'] ?? ''));
            $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
            $resp = $this->dispatchTool($request, $tool, $args, $service, $isBearer);
            $status = method_exists($resp, 'getStatusCode') ? (int) $resp->getStatusCode() : 200;
            $data = method_exists($resp, 'getData') ? $resp->getData(true) : [];
            if ($status >= 400) {
                return response()->json([
                    'jsonrpc' => '2.0',
                    'id' => $id,
                    'result' => [
                        'isError' => true,
                        'content' => [['type' => 'text', 'text' => (string) json_encode($data, JSON_UNESCAPED_SLASHES)]],
                    ],
                ], $status);
            }

            return response()->json([
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => [
                    'isError' => false,
                    'content' => [['type' => 'text', 'text' => (string) json_encode($data['result'] ?? $data, JSON_UNESCAPED_SLASHES)]],
                ],
            ]);
        }

        return response()->json([
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => ['code' => -32601, 'message' => 'Method not found: '.$method],
        ], 404);
    }

    /** @param array<string, mixed> $args */
    private function dispatchTool(Request $request, string $tool, array $args, NautobotDataService $service, bool $isBearer): JsonResponse
    {
        return match ($tool) {
            'get_device_context' => $this->handleDeviceTool($args, $service, $isBearer, static fn (array $ctx): array => [
                'found' => (bool) ($ctx['found'] ?? false),
                'device' => $ctx['device'] ?? null,
                'match_confidence' => $ctx['confidence'] ?? null,
                'contacts' => $ctx['contacts'] ?? [],
                'cached_at' => $ctx['cached_at'] ?? null,
            ]),
            'get_device_documentation_drift' => $this->handleDeviceTool($args, $service, $isBearer, static fn (array $ctx): array => [
                'found' => (bool) ($ctx['found'] ?? false),
                'drift' => $ctx['drift'] ?? [],
                'hardware_replacement' => $ctx['hardwareReplacement'] ?? null,
                'lldp_audit' => $ctx['lldpAudit'] ?? null,
            ]),
            'get_cable_trace' => $this->handleCableTrace($args, $service, $isBearer),
            'get_interface_intent' => $this->handleDeviceTool($args, $service, $isBearer, static fn (array $ctx): array => [
                'found' => (bool) ($ctx['found'] ?? false),
                'cables' => $ctx['cables']['items'] ?? [],
                'lldp_audit' => $ctx['lldpAudit'] ?? null,
            ]),
            'get_circuit_context' => $this->handleDeviceTool($args, $service, $isBearer, static fn (array $ctx): array => [
                'found' => (bool) ($ctx['found'] ?? false),
                'circuits' => $ctx['circuits'] ?? [],
                'circuit_maintenances' => $ctx['circuits']['maintenances'] ?? [],
            ]),
            'get_device_lifecycle' => $this->handleDeviceTool($args, $service, $isBearer, static fn (array $ctx): array => [
                'found' => (bool) ($ctx['found'] ?? false),
                'lifecycle' => $ctx['lifecycle'] ?? [],
                'software' => $ctx['software'] ?? [],
            ]),
            'get_compliance_status' => $this->handleDeviceTool($args, $service, $isBearer, static fn (array $ctx): array => [
                'found' => (bool) ($ctx['found'] ?? false),
                'golden_config' => $ctx['goldenConfig'] ?? [],
            ]),
            'get_location_inventory' => $this->handleLocationInventory($request, $args, $service, $isBearer),
            'get_monitoring_gaps' => $this->handleFleetSlice($request, $service, 'monitoringGaps', $isBearer),
            'get_undocumented_devices' => $this->handleFleetSlice($request, $service, 'shadowDevices', $isBearer),
            'get_redundancy_issues' => $this->handleRedundancy($request, $args, $service, $isBearer),
            'get_site_documentation_score' => $this->handleSiteScore($request, $args, $service, $isBearer),
            default => response()->json(['ok' => false, 'error' => 'Unknown read-only MCP tool: '.$tool], 404),
        };
    }

    /** @return list<array{name:string,description:string,read_only:bool,parameters:array<string,string>}> */
    public static function toolManifest(): array
    {
        return [
            ['name' => 'get_device_context', 'description' => 'Return full Nautobot Source-of-Truth device context (location, rack, role, status, contacts).', 'read_only' => true, 'parameters' => ['device_id' => 'int (LibreNMS device_id) or hostname: string']],
            ['name' => 'get_device_documentation_drift', 'description' => 'Return live LibreNMS vs. Nautobot documentation drift, RMA hardware changes, and LLDP cable discrepancies.', 'read_only' => true, 'parameters' => ['device_id' => 'int or hostname: string']],
            ['name' => 'get_cable_trace', 'description' => 'Run end-to-end physical cable & patch-panel trace with live optical Tx/Rx dBm diagnostics and attenuation.', 'read_only' => true, 'parameters' => ['device_id' => 'int', 'interface_id' => 'string (Nautobot interface UUID)']],
            ['name' => 'get_interface_intent', 'description' => 'Return Nautobot cabled interface intent and LLDP/CDP neighbor audit for a device.', 'read_only' => true, 'parameters' => ['device_id' => 'int or hostname: string']],
            ['name' => 'get_location_inventory', 'description' => 'List Nautobot devices filtered by site/location name.', 'read_only' => true, 'parameters' => ['location' => 'string (optional site/location filter)']],
            ['name' => 'get_monitoring_gaps', 'description' => 'List Active Nautobot devices missing from LibreNMS monitoring.', 'read_only' => true, 'parameters' => []],
            ['name' => 'get_undocumented_devices', 'description' => 'List LibreNMS monitored devices missing from Nautobot (shadow devices).', 'read_only' => true, 'parameters' => []],
            ['name' => 'get_circuit_context', 'description' => 'Return WAN/ISP circuits, CIR utilization, and active provider maintenances for a device.', 'read_only' => true, 'parameters' => ['device_id' => 'int or hostname: string']],
            ['name' => 'get_device_lifecycle', 'description' => 'Return hardware EoL/EoS notices, support contracts, prioritized CVEs, and preferred firmware status.', 'read_only' => true, 'parameters' => ['device_id' => 'int or hostname: string']],
            ['name' => 'get_compliance_status', 'description' => 'Return Golden Config compliance status, category breakdown, and diffs for a device.', 'read_only' => true, 'parameters' => ['device_id' => 'int or hostname: string']],
            ['name' => 'get_redundancy_issues', 'description' => 'Return single-point-of-failure (SPOF) findings for a device or across the fleet.', 'read_only' => true, 'parameters' => ['device_id' => 'int (optional — omit for fleet SPOF audit)']],
            ['name' => 'get_site_documentation_score', 'description' => 'Return weighted documentation quality scores (0-100%) per site/location.', 'read_only' => true, 'parameters' => ['location' => 'string (optional site filter)']],
        ];
    }

    /** @param array<string, mixed> $args */
    private function resolveDevice(array $args): ?Device
    {
        if (! empty($args['device_id']) && is_numeric($args['device_id'])) {
            return Device::query()->find((int) $args['device_id']);
        }
        $host = trim((string) ($args['hostname'] ?? ''));
        if ($host !== '') {
            return Device::query()
                ->where('hostname', $host)
                ->orWhere('hostname', 'LIKE', $host.'.%')
                ->orWhere('sysName', $host)
                ->first();
        }

        return null;
    }

    /**
     * @param array<string, mixed> $args
     * @param callable(array<string, mixed>): array<string, mixed> $projector
     */
    private function handleDeviceTool(array $args, NautobotDataService $service, bool $isBearer, callable $projector): JsonResponse
    {
        $device = $this->resolveDevice($args);
        if ($device === null) {
            return response()->json(['ok' => false, 'error' => 'Device not found (provide device_id or hostname).'], 404);
        }
        if (! $isBearer) {
            Gate::authorize('view', $device);
        }
        $ctx = $service->forDevice($device, false);

        return response()->json(['ok' => true, 'result' => $projector($ctx)]);
    }

    /** @param array<string, mixed> $args */
    private function handleCableTrace(array $args, NautobotDataService $service, bool $isBearer): JsonResponse
    {
        $device = $this->resolveDevice($args);
        if ($device === null) {
            return response()->json(['ok' => false, 'error' => 'Device not found.'], 404);
        }
        if (! $isBearer) {
            Gate::authorize('view', $device);
        }
        $ifId = trim((string) ($args['interface_id'] ?? ''));
        if ($ifId === '') {
            return response()->json(['ok' => false, 'error' => 'interface_id (Nautobot interface UUID) is required.'], 422);
        }
        $res = $service->traceInterface($ifId, $device);

        return response()->json(['ok' => ! empty($res['ok']), 'result' => $res], ! empty($res['ok']) ? 200 : (! empty($res['forbidden']) ? 403 : 502));
    }

    /** @param array<string, mixed> $args */
    private function handleLocationInventory(Request $request, array $args, NautobotDataService $service, bool $isBearer): JsonResponse
    {
        if (! $isBearer) {
            abort_unless(SettingsStore::canViewFleet($request->user()), 403);
        }
        $fleet = $service->fleetOverview(false);
        $loc = strtolower(trim((string) ($args['location'] ?? '')));
        $items = is_array($fleet['devices'] ?? null) ? $fleet['devices'] : [];
        if ($loc !== '') {
            $items = array_values(array_filter($items, static fn (array $d): bool => str_contains(strtolower((string) ($d['location'] ?? '')), $loc)));
        }

        return response()->json(['ok' => true, 'count' => count($items), 'result' => array_slice($items, 0, 500)]);
    }

    private function handleFleetSlice(Request $request, NautobotDataService $service, string $key, bool $isBearer): JsonResponse
    {
        if (! $isBearer) {
            abort_unless(SettingsStore::canViewFleet($request->user()), 403);
        }
        $fleet = $service->fleetOverview(false);
        $items = is_array($fleet['audit'][$key] ?? null) ? $fleet['audit'][$key] : [];

        return response()->json(['ok' => true, 'count' => count($items), 'result' => $items]);
    }

    /** @param array<string, mixed> $args */
    private function handleRedundancy(Request $request, array $args, NautobotDataService $service, bool $isBearer): JsonResponse
    {
        if (! empty($args['device_id']) || ! empty($args['hostname'])) {
            return $this->handleDeviceTool($args, $service, $isBearer, static fn (array $ctx): array => [
                'found' => (bool) ($ctx['found'] ?? false),
                'resilience_findings' => $ctx['resilienceChecks'] ?? [],
            ]);
        }
        if (! $isBearer) {
            abort_unless(SettingsStore::canViewFleet($request->user()), 403);
        }
        $fleet = $service->fleetOverview(false);

        return response()->json(['ok' => true, 'result' => $fleet['resilienceAudit'] ?? []]);
    }

    /** @param array<string, mixed> $args */
    private function handleSiteScore(Request $request, array $args, NautobotDataService $service, bool $isBearer): JsonResponse
    {
        if (! $isBearer) {
            abort_unless(SettingsStore::canViewFleet($request->user()), 403);
        }
        $fleet = $service->fleetOverview(false);
        $sites = is_array($fleet['audit']['siteScores'] ?? null) ? $fleet['audit']['siteScores'] : [];
        $loc = strtolower(trim((string) ($args['location'] ?? '')));
        if ($loc !== '') {
            $sites = array_values(array_filter($sites, static fn (array $s): bool => str_contains(strtolower((string) ($s['site'] ?? '')), $loc)));
        }

        return response()->json(['ok' => true, 'count' => count($sites), 'result' => $sites]);
    }
}
