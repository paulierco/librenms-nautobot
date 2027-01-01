<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Http\Controllers;

use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use LibreNMS\Plugins\Nautobot\Http\Middleware\NautobotApiAuth;
use LibreNMS\Plugins\Nautobot\NautobotServiceProvider;
use LibreNMS\Plugins\Nautobot\Services\LocalDeviceResolver;
use LibreNMS\Plugins\Nautobot\Services\NautobotDataService;
use LibreNMS\Plugins\Nautobot\Services\SettingsStore;
use stdClass;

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
     * Supports `initialize`, `ping`, notifications (HTTP 202 empty body), `tools/list`, and `tools/call`.
     * All JSON-RPC protocol errors return HTTP 200 with standard codes (-32700, -32600, -32601, -32602).
     * Tool execution failures return HTTP 200 with `result.isError=true`. Auth failures remain HTTP 401.
     */
    public function jsonRpc(Request $request, NautobotDataService $service): mixed
    {
        abort_unless(NautobotServiceProvider::isEnabled(), 403);

        $raw = (string) $request->getContent();
        if (trim($raw) === '') {
            return $this->rpcError(null, -32700, 'Parse error: empty JSON body');
        }

        $payload = json_decode($raw, false);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return $this->rpcError(null, -32700, 'Parse error: invalid JSON');
        }
        if (! $payload instanceof stdClass) {
            return $this->rpcError(null, -32600, 'Invalid Request: payload must be a JSON object');
        }

        $hasId = property_exists($payload, 'id');
        $id = $hasId ? $payload->id : null;
        if (($payload->jsonrpc ?? null) !== '2.0' || ! isset($payload->method) || ! is_string($payload->method) || trim($payload->method) === '') {
            return $this->rpcError($id, -32600, 'Invalid Request: requires jsonrpc="2.0" and string method');
        }

        $method = trim($payload->method);
        $params = [];
        if (property_exists($payload, 'params')) {
            if (! $payload->params instanceof stdClass && ! is_array($payload->params)) {
                return $this->rpcError($id, -32602, 'Invalid params: expected object');
            }
            $params = (array) $payload->params;
        }

        // JSON-RPC notifications (no `id` key) must return HTTP 202 with an empty body.
        if (! $hasId) {
            return response('', 202);
        }

        $isBearer = (bool) $request->attributes->get(NautobotApiAuth::ATTR_BEARER, false);

        if ($method === 'ping') {
            return response()->json([
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => new stdClass(),
            ], 200);
        }

        if ($method === 'initialize') {
            return response()->json([
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => [
                    'protocolVersion' => '2024-11-05',
                    'capabilities' => ['tools' => ['listChanged' => false]],
                    'serverInfo' => ['name' => 'librenms-nautobot', 'version' => NautobotServiceProvider::VERSION],
                ],
            ], 200);
        }

        if ($method === 'tools/list') {
            return response()->json([
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => ['tools' => self::jsonRpcTools()],
            ], 200);
        }

        if ($method === 'tools/call') {
            $tool = isset($params['name']) && is_string($params['name']) ? trim($params['name']) : '';
            if ($tool === '') {
                return $this->rpcError($id, -32602, 'Invalid params: tool name is required');
            }
            $schemas = self::toolSchemasByName();
            if (! isset($schemas[$tool])) {
                return $this->rpcError($id, -32602, 'Unknown tool: '.$tool);
            }

            $rawArgs = $params['arguments'] ?? new stdClass();
            if (is_array($rawArgs)) {
                $rawArgs = (object) $rawArgs;
            }
            if (! $rawArgs instanceof stdClass) {
                return $this->rpcError($id, -32602, 'Invalid params: arguments must be an object');
            }
            $args = get_object_vars($rawArgs);
            $validationErr = self::validateArguments($args, $schemas[$tool]);
            if ($validationErr !== null) {
                return $this->rpcError($id, -32602, 'Invalid params: '.$validationErr);
            }

            $resp = $this->dispatchTool($request, $tool, $args, $service, $isBearer);
            $status = method_exists($resp, 'getStatusCode') ? (int) $resp->getStatusCode() : 200;
            $data = method_exists($resp, 'getData') ? $resp->getData(true) : [];

            return response()->json([
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => [
                    'isError' => $status >= 400 || empty($data['ok']),
                    'content' => [[
                        'type' => 'text',
                        'text' => (string) json_encode($status >= 400 ? $data : ($data['result'] ?? $data), JSON_UNESCAPED_SLASHES),
                    ]],
                ],
            ], 200);
        }

        return $this->rpcError($id, -32601, 'Method not found: '.$method);
    }

    private function rpcError(mixed $id, int $code, string $message): JsonResponse
    {
        return response()->json([
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => ['code' => $code, 'message' => $message],
        ], 200);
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
            'get_circuit_context' => $this->handleDeviceTool($args, $service, $isBearer, static function (array $ctx): array {
                $maints = [];
                foreach (is_array($ctx['circuits']['maintenances'] ?? null) ? $ctx['circuits']['maintenances'] : [] as $m) {
                    if (! is_array($m)) {
                        continue;
                    }
                    $m['active'] = NautobotDataService::isCircuitMaintenanceActive($m);
                    $maints[] = $m;
                }

                return [
                    'found' => (bool) ($ctx['found'] ?? false),
                    'circuits' => $ctx['circuits'] ?? [],
                    'circuit_maintenances' => $maints,
                ];
            }),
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

    /**
     * Explicit JSON Schemas for all 12 MCP tools (ensuring `interface_id` is string,
     * `device_id` is integer, empty `properties` encodes as `{}`, and `required` is set).
     *
     * @return list<array{name:string,description:string,inputSchema:array<string,mixed>}>
     */
    public static function jsonRpcTools(): array
    {
        $out = [];
        foreach (self::toolManifest() as $t) {
            $out[] = [
                'name' => $t['name'],
                'description' => $t['description'],
                'inputSchema' => $t['inputSchema'],
            ];
        }

        return $out;
    }

    /** @return array<string, array<string, mixed>> */
    public static function toolSchemasByName(): array
    {
        $map = [];
        foreach (self::toolManifest() as $t) {
            $map[$t['name']] = $t['inputSchema'];
        }

        return $map;
    }

    /**
     * Validate MCP tool call arguments against an explicit JSON Schema.
     *
     * @param array<string, mixed> $args
     * @param array<string, mixed> $schema
     */
    public static function validateArguments(array $args, array $schema): ?string
    {
        $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];
        foreach ($required as $key) {
            if (! array_key_exists($key, $args) || $args[$key] === null || $args[$key] === '') {
                return "missing required argument '{$key}'";
            }
        }
        $props = $schema['properties'] ?? [];
        $propMap = $props instanceof stdClass ? [] : (is_array($props) ? $props : []);
        foreach ($args as $k => $val) {
            if (! isset($propMap[$k]) || ! is_array($propMap[$k])) {
                continue;
            }
            $type = $propMap[$k]['type'] ?? '';
            if ($type === 'integer' && ! is_int($val)) {
                return "argument '{$k}' must be an integer";
            }
            if ($type === 'string' && ! is_string($val)) {
                return "argument '{$k}' must be a string";
            }
        }

        return null;
    }

    /** @return list<array{name:string,description:string,read_only:bool,parameters:array<string,string>,inputSchema:array<string,mixed>}> */
    public static function toolManifest(): array
    {
        $deviceProps = [
            'device_id' => ['type' => 'integer', 'description' => 'LibreNMS numeric device_id'],
            'hostname' => ['type' => 'string', 'description' => 'LibreNMS hostname or sysName'],
        ];
        $deviceSchema = ['type' => 'object', 'properties' => $deviceProps];
        $emptySchema = ['type' => 'object', 'properties' => new stdClass()];
        $locationSchema = [
            'type' => 'object',
            'properties' => [
                'location' => ['type' => 'string', 'description' => 'Optional site/location name filter'],
            ],
        ];
        $traceSchema = [
            'type' => 'object',
            'properties' => [
                'device_id' => ['type' => 'integer', 'description' => 'LibreNMS numeric device_id'],
                'hostname' => ['type' => 'string', 'description' => 'LibreNMS hostname or sysName'],
                'interface_id' => ['type' => 'string', 'description' => 'Nautobot interface UUID'],
            ],
            'required' => ['interface_id'],
        ];

        return [
            ['name' => 'get_device_context', 'description' => 'Return full Nautobot Source-of-Truth device context (location, rack, role, status, contacts).', 'read_only' => true, 'parameters' => ['device_id' => 'int (LibreNMS device_id) or hostname: string'], 'inputSchema' => $deviceSchema],
            ['name' => 'get_device_documentation_drift', 'description' => 'Return live LibreNMS vs. Nautobot documentation drift, RMA hardware changes, and LLDP cable discrepancies.', 'read_only' => true, 'parameters' => ['device_id' => 'int or hostname: string'], 'inputSchema' => $deviceSchema],
            ['name' => 'get_cable_trace', 'description' => 'Run end-to-end physical cable & patch-panel trace with live optical Tx/Rx dBm diagnostics and attenuation.', 'read_only' => true, 'parameters' => ['device_id' => 'int', 'interface_id' => 'string (Nautobot interface UUID)'], 'inputSchema' => $traceSchema],
            ['name' => 'get_interface_intent', 'description' => 'Return Nautobot cabled interface intent and LLDP/CDP neighbor audit for a device.', 'read_only' => true, 'parameters' => ['device_id' => 'int or hostname: string'], 'inputSchema' => $deviceSchema],
            ['name' => 'get_location_inventory', 'description' => 'List Nautobot devices filtered by site/location name.', 'read_only' => true, 'parameters' => ['location' => 'string (optional site/location filter)'], 'inputSchema' => $locationSchema],
            ['name' => 'get_monitoring_gaps', 'description' => 'List Active Nautobot devices missing from LibreNMS monitoring.', 'read_only' => true, 'parameters' => [], 'inputSchema' => $emptySchema],
            ['name' => 'get_undocumented_devices', 'description' => 'List LibreNMS monitored devices missing from Nautobot (shadow devices).', 'read_only' => true, 'parameters' => [], 'inputSchema' => $emptySchema],
            ['name' => 'get_circuit_context', 'description' => 'Return WAN/ISP circuits, CIR utilization, and current/upcoming provider maintenances (each with active: true/false) for a device.', 'read_only' => true, 'parameters' => ['device_id' => 'int or hostname: string'], 'inputSchema' => $deviceSchema],
            ['name' => 'get_device_lifecycle', 'description' => 'Return hardware EoL/EoS notices, support contracts, prioritized CVEs, and preferred firmware status.', 'read_only' => true, 'parameters' => ['device_id' => 'int or hostname: string'], 'inputSchema' => $deviceSchema],
            ['name' => 'get_compliance_status', 'description' => 'Return Golden Config compliance status, category breakdown, and diffs for a device.', 'read_only' => true, 'parameters' => ['device_id' => 'int or hostname: string'], 'inputSchema' => $deviceSchema],
            ['name' => 'get_redundancy_issues', 'description' => 'Return single-point-of-failure (SPOF) findings for a device or across the fleet.', 'read_only' => true, 'parameters' => ['device_id' => 'int (optional — omit for fleet SPOF audit)'], 'inputSchema' => $deviceSchema],
            ['name' => 'get_site_documentation_score', 'description' => 'Return weighted documentation quality scores (0-100%) per site/location.', 'read_only' => true, 'parameters' => ['location' => 'string (optional site filter)'], 'inputSchema' => $locationSchema],
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{device:?Device,ambiguous:bool}
     */
    private function resolveDevice(array $args): array
    {
        if (! empty($args['device_id']) && is_int($args['device_id'])) {
            return ['device' => Device::query()->find($args['device_id']), 'ambiguous' => false];
        }
        $host = trim((string) ($args['hostname'] ?? ''));
        if ($host !== '') {
            $res = (new LocalDeviceResolver())->resolveByNameOnly($host, ['*']);

            return ['device' => $res['device'], 'ambiguous' => $res['ambiguous']];
        }

        return ['device' => null, 'ambiguous' => false];
    }

    /**
     * @param array<string, mixed> $args
     * @param callable(array<string, mixed>): array<string, mixed> $projector
     */
    private function handleDeviceTool(array $args, NautobotDataService $service, bool $isBearer, callable $projector): JsonResponse
    {
        $resolved = $this->resolveDevice($args);
        if ($resolved['ambiguous']) {
            $host = trim((string) ($args['hostname'] ?? ''));

            return response()->json(['ok' => false, 'ambiguous' => true, 'error' => "Ambiguous hostname '{$host}': matched multiple devices. Provide device_id instead."], 409);
        }
        $device = $resolved['device'];
        if ($device === null) {
            return response()->json(['ok' => false, 'error' => 'Device not found (provide device_id or hostname).'], 404);
        }
        if (! $isBearer) {
            Gate::authorize('view', $device);
        }
        $ctx = $service->forDevice($device, false);
        if (! SettingsStore::canViewConfigText(request()->user(), $isBearer)) {
            $ctx = NautobotDataService::redactConfigText($ctx);
        }

        return response()->json(['ok' => true, 'result' => $projector($ctx)]);
    }

    /** @param array<string, mixed> $args */
    private function handleCableTrace(array $args, NautobotDataService $service, bool $isBearer): JsonResponse
    {
        $resolved = $this->resolveDevice($args);
        if ($resolved['ambiguous']) {
            $host = trim((string) ($args['hostname'] ?? ''));

            return response()->json(['ok' => false, 'ambiguous' => true, 'error' => "Ambiguous hostname '{$host}': matched multiple devices. Provide device_id instead."], 409);
        }
        $device = $resolved['device'];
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
