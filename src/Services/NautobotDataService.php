<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Services;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Aggregates Nautobot Source-of-Truth data for a single device or the fleet overview:
 *  - Device physical/OOB context
 *  - Circuits & WAN / ISP details (+ Circuit Maintenance app if installed)
 *  - Cabled interfaces & on-demand Patch Panel / Cable Traces
 *  - Golden Config Compliance (+ missing/extra diff details if app installed)
 *  - Device Lifecycle Management (Hardware EoS/EoL, Support Contracts, CVEs if app installed)
 */
final class NautobotDataService
{
    public const DYNAMIC_GROUPS_COMPLETE_TTL = 86400;
    public const DYNAMIC_GROUPS_INCOMPLETE_TTL = 300;

    /** @var array<string, string> */
    private array $deviceNameCache = [];

    public function __construct(
        private readonly NautobotClient $client,
        private readonly DeviceMatcher $matcher,
    ) {
    }

    /**
     * Load all Nautobot context for one LibreNMS device (cached for NAUTOBOT_CACHE_TTL seconds).
     *
     * @return array<string, mixed>
     */
    public function forDevice(object $lnmsDevice, bool $refresh = false): array
    {
        if (! $this->client->isConfigured()) {
            return [
                'configured' => false,
                'found' => false,
                'error' => null,
            ];
        }

        $ttl = (int) SettingsStore::get('cache_ttl', 60);
        $deviceId = (int) ($lnmsDevice->device_id ?? 0);
        $cacheKey = self::deviceCacheKey($deviceId);
        $staleKey = $cacheKey.'.stale';

        if ($ttl > 0 && ! $refresh && class_exists(Cache::class)) {
            try {
                $cached = Cache::get($cacheKey);
                if (is_array($cached) && self::cachedMatchesBaseUrl($cached, $this->client->baseUrl())) {
                    ApiMetricsStore::recordCache(true);
                    $cached['write_audit'] = WriteAuditStore::recentForDevice($deviceId, 20);

                    return $cached;
                }
            } catch (Throwable) {
            }
        }

        ApiMetricsStore::recordCache(false);
        $prevDeadline = $this->client->getDeadline();
        $deadline = microtime(true) + 15.0;
        $this->client->setDeadline($prevDeadline !== null ? min($prevDeadline, $deadline) : $deadline);
        try {
            $data = $this->loadDeviceUncached($lnmsDevice);
        } finally {
            $this->client->setDeadline($prevDeadline);
        }
        $data['cached_at'] = gmdate('Y-m-d H:i:s').' UTC';
        if (! empty($data['error']) && class_exists(Cache::class)) {
            try {
                $stale = Cache::get($staleKey);
                if (is_array($stale) && ! empty($stale['found']) && self::cachedMatchesBaseUrl($stale, $this->client->baseUrl())) {
                    $stale['stale'] = true;
                    $stale['stale_reason'] = (string) ($data['error_label'] ?? 'API unavailable').': '.$data['error'];
                    $stale['write_safe'] = false;

                    return $stale;
                }
            } catch (Throwable) {
            }

            return $data;
        }

        $isPartial = ! empty($data['partial']);
        if ($ttl > 0 && class_exists(Cache::class)) {
            try {
                $storeTtl = $isPartial ? min($ttl, 30) : $ttl;
                Cache::put($cacheKey, $data, $storeTtl);
                if (! empty($data['found']) && ! $isPartial) {
                    Cache::put($staleKey, $data, max(3600, $ttl * 10));
                }
                if ($deviceId > 0) {
                    $ids = Cache::get('nautobot.cached_device_ids', []);
                    if (! is_array($ids)) {
                        $ids = [];
                    }
                    if (! in_array($deviceId, $ids, true)) {
                        $ids[] = $deviceId;
                        if (count($ids) > 5000) {
                            $ids = array_slice($ids, -5000);
                        }
                        Cache::put('nautobot.cached_device_ids', $ids, 86400 * 30);
                    }
                }
            } catch (Throwable) {
            }
        }

        $data['write_audit'] = WriteAuditStore::recentForDevice($deviceId, 20);

        return $data;
    }

    /**
     * Backwards-compatible alias for `forDevice()`.
     *
     * @return array<string, mixed>
     */
    public function buildDeviceContext(object $lnmsDevice, bool $refresh = false): array
    {
        return $this->forDevice($lnmsDevice, $refresh);
    }

    /**
     * Lightweight summary payload for the async Device -> Overview widget.
     * Reuses the warm device cache when available; otherwise fetches ONLY the core device match
     * (skipping cables, LLDP, circuits, Golden Config, lifecycle, images, VPN, and topology history)
     * so slow Nautobot instances never slow down LibreNMS page loads.
     *
     * @return array<string, mixed>
     */
    public function overviewWidgetData(object $lnmsDevice): array
    {
        if (! $this->client->isConfigured()) {
            return ['found' => false, 'configured' => false];
        }

        $deviceId = (int) ($lnmsDevice->device_id ?? 0);
        if ($deviceId > 0) {
            try {
                $cached = Cache::get(self::deviceCacheKey($deviceId));
                if (is_array($cached) && self::cachedMatchesBaseUrl($cached, $this->client->baseUrl())) {
                    return self::summarizeForOverviewWidget($cached);
                }
            } catch (Throwable) {
            }
        }

        $prevDeadline = $this->client->getDeadline();
        $deadline = microtime(true) + 15.0;
        $this->client->setDeadline($prevDeadline !== null ? min($prevDeadline, $deadline) : $deadline);
        try {
            $match = $this->matcher->find($lnmsDevice);
        } finally {
            $this->client->setDeadline($prevDeadline);
        }
        if (! empty($match['error']) || ! is_array($match['device'] ?? null)) {
            return [
                'found' => false,
                'configured' => true,
                'error' => $match['error'] ?? null,
            ];
        }

        $nb = $match['device'];
        $statusObj = $nb['status'] ?? null;
        $statusLabel = is_array($statusObj) ? (string) ($statusObj['name'] ?? $statusObj['label'] ?? 'Unknown') : (string) ($statusObj ?: 'Unknown');
        $statusColor = is_array($statusObj) ? (string) ($statusObj['color'] ?? '22c55e') : '22c55e';
        $role = is_array($nb['role'] ?? null) ? (string) ($nb['role']['name'] ?? '') : '';
        $location = is_array($nb['location'] ?? null) ? (string) ($nb['location']['name'] ?? '') : '';
        $rack = is_array($nb['rack'] ?? null) ? (string) ($nb['rack']['name'] ?? '') : '';
        $pos = $nb['position'] ?? null;
        $position = $pos !== null && $pos !== '' ? 'U'.$pos : '';
        $uuid = (string) ($nb['id'] ?? '');
        $uiUrl = $uuid !== '' ? rtrim($this->client->baseUrl(), '/').'/dcim/devices/'.$uuid.'/' : '';

        return [
            'found' => true,
            'configured' => true,
            'lightweight' => true,
            'status' => $statusLabel,
            'status_color' => ltrim($statusColor ?: '22c55e', '#'),
            'role' => $role,
            'location' => $location,
            'rack' => $rack,
            'position' => $position,
            'ui_url' => $uiUrl,
            'software_version' => (string) ($nb['software_version']['version'] ?? ''),
            'software_status' => 'unknown',
            'software_preferred' => '',
            'compliance_installed' => false,
            'compliance_ok' => null,
            'compliance_failed' => 0,
            'primary_contact' => null,
            'pending_approvals' => 0,
        ];
    }

    /**
     * Project a full device bundle down to the minimal overview widget payload.
     *
     * @param array<string, mixed> $info
     * @return array<string, mixed>
     */
    public static function summarizeForOverviewWidget(array $info): array
    {
        if (empty($info['found'])) {
            return ['found' => false, 'configured' => (bool) ($info['configured'] ?? true)];
        }
        $nb = is_array($info['device'] ?? null) ? $info['device'] : [];
        $gc = is_array($info['goldenConfig'] ?? null) ? $info['goldenConfig'] : [];
        $sw = is_array($info['software'] ?? null) ? $info['software'] : [];
        $contacts = is_array($info['contacts'] ?? null) ? $info['contacts'] : [];
        $c0 = is_array($contacts[0] ?? null) ? $contacts[0] : null;
        $approvals = is_array($info['approvals'] ?? null) ? $info['approvals'] : [];

        return [
            'found' => true,
            'configured' => true,
            'lightweight' => false,
            'status' => (string) ($nb['status'] ?? 'Unknown'),
            'status_color' => ltrim((string) ($nb['status_color'] ?? '22c55e'), '#'),
            'role' => (string) ($nb['role'] ?? ''),
            'location' => (string) ($nb['location'] ?? ''),
            'rack' => (string) ($nb['rack'] ?? ''),
            'position' => (string) ($nb['position'] ?? ''),
            'ui_url' => (string) ($nb['ui_url'] ?? ''),
            'software_version' => (string) ($nb['software_version'] ?? ''),
            'software_status' => (string) ($sw['status'] ?? 'unknown'),
            'software_preferred' => (string) ($sw['preferred_version'] ?? ''),
            'compliance_installed' => ! empty($gc['installed']),
            'compliance_ok' => array_key_exists('compliant', $gc) ? $gc['compliant'] : null,
            'compliance_failed' => (int) ($gc['summary']['non_compliant'] ?? 0),
            'primary_contact' => $c0 !== null ? [
                'name' => (string) ($c0['name'] ?? ''),
                'phone' => (string) ($c0['phone'] ?? ''),
                'email' => (string) ($c0['email'] ?? ''),
            ] : null,
            'pending_approvals' => count($approvals),
        ];
    }

    /**
     * Backwards-compatible alias for `fleetOverview()`.
     *
     * @return array<string, mixed>
     */
    public function buildFleetOverview(bool $refresh = false): array
    {
        return $this->fleetOverview($refresh);
    }

    /**
     * Build a compact, cache-backed Nautobot enrichment payload for LibreNMS Alert Templates,
     * Microsoft Teams, Email, ServiceNow incidents, and AI troubleshooting workflows.
     *
     * @return array{found:bool,device:string,location:string,rack:string,role:string,status:string,maintenance:string,golden_config:string,support_contract:string,responsible_contact:string,dependent_devices:int,nautobot_url:string,markdown:string,text:string}
     */
    public function buildAlertContext(object $lnmsDevice): array
    {
        $deviceId = (int) ($lnmsDevice->device_id ?? 0);
        $cacheKey = self::deviceCacheKey($deviceId);
        $ctx = null;
        if ($deviceId > 0 && class_exists(Cache::class)) {
            try {
                $cached = Cache::get($cacheKey);
                if (is_array($cached) && isset($cached['device']) && is_array($cached['device']) && self::cachedMatchesBaseUrl($cached, $this->client->baseUrl())) {
                    $ctx = $cached;
                } else {
                    $stale = Cache::get($cacheKey.'.stale');
                    if (is_array($stale) && ! empty($stale['found']) && isset($stale['device']) && is_array($stale['device']) && self::cachedMatchesBaseUrl($stale, $this->client->baseUrl())) {
                        $stale['stale'] = true;
                        $ctx = $stale;
                    }
                }
            } catch (Throwable) {
            }
        }
        if ($ctx === null) {
            $prevDeadline = $this->client->getDeadline();
            $deadline = microtime(true) + 3.0;
            $this->client->setDeadline($prevDeadline !== null ? min($prevDeadline, $deadline) : $deadline);
            try {
                $ctx = $this->forDevice($lnmsDevice, false);
            } catch (Throwable) {
                $ctx = ['found' => false];
            } finally {
                $this->client->setDeadline($prevDeadline);
            }
        }
        try {
            $dependent = $this->countDependentDevices($deviceId);
        } catch (Throwable) {
            $dependent = 0;
        }

        return self::formatAlertContext($ctx, $dependent);
    }

    /**
     * Static convenience helper for LibreNMS Blade Alert Templates (call with `alert->device_id`).
     *
     * @return array{found:bool,device:string,location:string,rack:string,role:string,status:string,maintenance:string,golden_config:string,support_contract:string,responsible_contact:string,dependent_devices:int,nautobot_url:string,markdown:string,text:string}
     */
    public static function alertContextForDeviceId(int $deviceId): array
    {
        if ($deviceId <= 0 || ! class_exists(\App\Models\Device::class)) {
            return self::formatAlertContext(['found' => false], 0);
        }
        try {
            $device = \App\Models\Device::query()->find($deviceId);
            if ($device === null) {
                return self::formatAlertContext(['found' => false], 0);
            }
            $client = new NautobotClient();
            if (! $client->isConfigured()) {
                return self::formatAlertContext(['found' => false], 0);
            }
            $service = new self($client, new DeviceMatcher($client));

            return $service->buildAlertContext($device);
        } catch (Throwable) {
            return self::formatAlertContext(['found' => false], 0);
        }
    }

    /**
     * Server-side redaction of raw configuration text (config_context, local_config_context_data,
     * and Golden Config actual/intended/missing/extra/diff). Never mutates the caller's cached array.
     *
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    public static function redactConfigText(array $ctx): array
    {
        if (isset($ctx['device']) && is_array($ctx['device']) && array_key_exists('local_config_context_data', $ctx['device'])) {
            $ctx['device']['local_config_context_data'] = null;
            $ctx['device']['local_config_context_redacted'] = true;
        }
        if (isset($ctx['contextInfo']) && is_array($ctx['contextInfo'])) {
            $ctx['contextInfo']['config_context'] = null;
            $ctx['contextInfo']['config_context_redacted'] = true;
        }
        foreach (['goldenConfig', 'golden_config'] as $gcKey) {
            if (! isset($ctx[$gcKey]) || ! is_array($ctx[$gcKey]) || ! isset($ctx[$gcKey]['items']) || ! is_array($ctx[$gcKey]['items'])) {
                continue;
            }
            foreach ($ctx[$gcKey]['items'] as &$item) {
                if (! is_array($item)) {
                    continue;
                }
                $missingText = trim((string) ($item['missing'] ?? ''));
                $extraText = trim((string) ($item['extra'] ?? ''));
                $item['missing_lines'] = $missingText !== '' ? count(preg_split('/\R/', $missingText) ?: []) : 0;
                $item['extra_lines'] = $extraText !== '' ? count(preg_split('/\R/', $extraText) ?: []) : 0;
                foreach (['actual', 'intended', 'missing', 'extra', 'diff'] as $field) {
                    if (array_key_exists($field, $item)) {
                        $item[$field] = '';
                    }
                }
                $item['redacted'] = true;
            }
            unset($item);
        }
        if (isset($ctx['gcNonCompliant']) && is_array($ctx['gcNonCompliant'])) {
            foreach ($ctx['gcNonCompliant'] as &$row) {
                if (! is_array($row)) {
                    continue;
                }
                foreach (['actual', 'intended', 'missing', 'extra', 'diff'] as $field) {
                    if (array_key_exists($field, $row)) {
                        $row[$field] = '';
                    }
                }
                $row['redacted'] = true;
            }
            unset($row);
        }

        return $ctx;
    }

    /**
     * Pure formatter converting a device context array into a standardized alert-enrichment payload.
     *
     * @param array<string, mixed> $ctx
     * @return array{found:bool,device:string,location:string,rack:string,role:string,status:string,maintenance:string,golden_config:string,support_contract:string,responsible_contact:string,dependent_devices:int,nautobot_url:string,markdown:string,text:string}
     */
    public static function formatAlertContext(array $ctx, int $dependentDevices = 0, ?int $nowTs = null): array
    {
        if (empty($ctx['found']) || ! is_array($ctx['device'] ?? null)) {
            return [
                'found' => false,
                'device' => '',
                'location' => '',
                'rack' => '',
                'role' => '',
                'status' => '',
                'maintenance' => 'None',
                'golden_config' => 'N/A',
                'support_contract' => 'Unknown',
                'responsible_contact' => '',
                'dependent_devices' => max(0, $dependentDevices),
                'nautobot_url' => '',
                'markdown' => '',
                'text' => '',
            ];
        }

        $d = $ctx['device'];
        $name = (string) ($d['name'] ?? '');
        $location = (string) ($d['location'] ?? '');
        $rack = (string) ($d['rack'] ?? '');
        $posStr = trim((string) ($d['position'] ?? ''));
        if ($posStr === '' && isset($d['position_num']) && is_numeric($d['position_num'])) {
            $posStr = 'U'.(int) $d['position_num'];
        } elseif ($posStr !== '' && ! str_starts_with(strtoupper($posStr), 'U')) {
            $posStr = 'U'.$posStr;
        }
        $rackStr = $rack !== '' ? ($posStr !== '' ? $rack.' / '.$posStr : $rack) : 'Unracked';
        $role = (string) ($d['role'] ?? '');
        $status = (string) ($d['status'] ?? '');
        $nautobotUrl = (string) ($d['ui_url'] ?? $d['url'] ?? '');

        // Maintenance status (device status = Maintenance or active circuit maintenance)
        $maintenance = 'None';
        $circuitMaints = is_array($ctx['circuits']['maintenances'] ?? null)
            ? $ctx['circuits']['maintenances']
            : (is_array($ctx['circuit_maintenances'] ?? null) ? $ctx['circuit_maintenances'] : []);
        if (strtolower($status) === 'maintenance') {
            $maintenance = 'Active (Device in Maintenance)';
        } elseif ($circuitMaints !== []) {
            foreach ($circuitMaints as $m) {
                if (! is_array($m)) {
                    continue;
                }
                if (strtoupper(trim((string) ($m['impact'] ?? ''))) === 'NO-IMPACT') {
                    continue;
                }
                if (self::isCircuitMaintenanceActive($m, $nowTs)) {
                    $maintenance = trim((string) ($m['name'] ?? $m['description'] ?? 'Active Maintenance'));
                    break;
                }
            }
        }

        // Golden Config compliance (supports both live `goldenConfig` shape and legacy `golden_config` shape)
        $gcLabel = 'N/A';
        $gc = is_array($ctx['goldenConfig'] ?? null)
            ? $ctx['goldenConfig']
            : (is_array($ctx['golden_config'] ?? null) ? $ctx['golden_config'] : []);
        if (! empty($gc['installed']) && array_key_exists('compliant', $gc)) {
            if ($gc['compliant'] === true) {
                $gcLabel = 'Compliant';
            } elseif ($gc['compliant'] === false) {
                $nc = (int) ($gc['summary']['non_compliant'] ?? 0);
                $gcLabel = $nc > 0 ? "Non-Compliant ({$nc})" : 'Non-Compliant';
            }
        } elseif (! empty($gc['available']) && ! empty($gc['compliance']) && is_array($gc['compliance'])) {
            $nonCompliant = 0;
            foreach ($gc['compliance'] as $row) {
                if (is_array($row) && isset($row['compliance']) && $row['compliance'] === false) {
                    $nonCompliant++;
                }
            }
            $gcLabel = $nonCompliant === 0 ? 'Compliant' : "Non-Compliant ({$nonCompliant})";
        }

        // Support contract status
        $contractLabel = 'None';
        $lc = is_array($ctx['lifecycle'] ?? null) ? $ctx['lifecycle'] : [];
        $contracts = is_array($lc['contracts'] ?? null) ? $lc['contracts'] : [];
        if ($contracts !== []) {
            $hasValid = false;
            $hasExpiring = false;
            $hasExpired = false;
            foreach ($contracts as $c) {
                if (! is_array($c)) {
                    continue;
                }
                if (! empty($c['expired'])) {
                    $hasExpired = true;
                } elseif (isset($c['days_left']) && is_numeric($c['days_left']) && (int) $c['days_left'] <= 90) {
                    $hasExpiring = true;
                } else {
                    $hasValid = true;
                }
            }
            $contractLabel = $hasValid ? 'Valid' : ($hasExpiring ? 'Expiring soon' : ($hasExpired ? 'Expired' : 'Valid'));
        }

        // Responsible contact / team
        $contactLabel = '';
        $contacts = is_array($ctx['contacts'] ?? null) ? $ctx['contacts'] : [];
        if ($contacts !== []) {
            $first = $contacts[0];
            if (is_array($first)) {
                $cName = trim((string) ($first['name'] ?? ''));
                $cEmail = trim((string) ($first['email'] ?? ''));
                $contactLabel = $cName.($cEmail !== '' ? " ({$cEmail})" : '');
            }
        }

        $depCount = max(0, $dependentDevices);
        $lines = [
            'Location: '.($location !== '' ? $location : '—'),
            'Rack: '.$rackStr,
            'Device role: '.($role !== '' ? $role : '—'),
            'Status: '.($status !== '' ? $status : '—'),
            'Maintenance: '.$maintenance,
            'Golden Config: '.$gcLabel,
            'Support contract: '.$contractLabel,
            'Dependent devices: '.$depCount,
        ];
        if ($contactLabel !== '') {
            $lines[] = 'Responsible: '.$contactLabel;
        }
        if ($nautobotUrl !== '') {
            $lines[] = 'Nautobot: '.$nautobotUrl;
        }

        $mdLines = [
            '**Nautobot Context — '.$name.'**',
            '- **Location:** '.($location !== '' ? $location : '—'),
            '- **Rack:** '.$rackStr,
            '- **Device role:** '.($role !== '' ? $role : '—'),
            '- **Maintenance:** '.$maintenance,
            '- **Golden Config:** '.$gcLabel,
            '- **Support contract:** '.$contractLabel,
            '- **Dependent devices:** '.$depCount,
        ];
        if ($contactLabel !== '') {
            $mdLines[] = '- **Responsible:** '.$contactLabel;
        }
        if ($nautobotUrl !== '') {
            $mdLines[] = '- [Open in Nautobot]('.$nautobotUrl.')';
        }

        return [
            'found' => true,
            'device' => $name,
            'location' => $location,
            'rack' => $rackStr,
            'role' => $role,
            'status' => $status,
            'maintenance' => $maintenance,
            'golden_config' => $gcLabel,
            'support_contract' => $contractLabel,
            'responsible_contact' => $contactLabel,
            'dependent_devices' => $depCount,
            'nautobot_url' => $nautobotUrl,
            'markdown' => implode("\n", $mdLines),
            'text' => implode("\n", $lines),
        ];
    }

    /** Count distinct active LLDP/CDP neighbor devices connected to this LibreNMS device. */
    private function countDependentDevices(int $deviceId): int
    {
        if ($deviceId <= 0 || ! class_exists(\App\Models\Link::class)) {
            return 0;
        }
        try {
            return (int) \App\Models\Link::query()
                ->where('local_device_id', $deviceId)
                ->where('active', 1)
                ->where('remote_device_id', '>', 0)
                ->distinct('remote_device_id')
                ->count('remote_device_id');
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * Load directly connected LibreNMS neighbours visible to `$user` (never cached globally).
     * Mirrors `countDependentDevices()` conditions (`active = 1`, `remote_device_id > 0`, distinct)
     * and excludes the device itself. Fails closed for missing/non-User callers and reports DB errors.
     *
     * @return array{ok:bool,items:list<array{device_id:int,hostname:string}>,error:?string}
     */
    public function connectedDevicesForUser(object $lnmsDevice, mixed $user = null): array
    {
        $deviceId = (int) ($lnmsDevice->device_id ?? 0);
        if ($deviceId <= 0 || ! class_exists(\App\Models\Link::class) || ! class_exists(\App\Models\Device::class)) {
            return ['ok' => true, 'items' => [], 'error' => null];
        }
        if (! class_exists(\App\Models\User::class) || ! $user instanceof \App\Models\User) {
            return ['ok' => true, 'items' => [], 'error' => null];
        }

        try {
            $peerIds = \App\Models\Link::query()
                ->where('local_device_id', $deviceId)
                ->where('active', 1)
                ->where('remote_device_id', '>', 0)
                ->where('remote_device_id', '!=', $deviceId)
                ->distinct()
                ->pluck('remote_device_id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->filter(static fn (int $id): bool => $id > 0)
                ->values()
                ->all();

            if ($peerIds === []) {
                return ['ok' => true, 'items' => [], 'error' => null];
            }

            $items = [];
            $devices = \App\Models\Device::query()
                ->hasAccess($user)
                ->whereIn('device_id', $peerIds)
                ->orderBy('hostname')
                ->get(['device_id', 'hostname']);
            foreach ($devices as $peer) {
                $items[] = [
                    'device_id' => (int) $peer->device_id,
                    'hostname' => (string) $peer->hostname,
                ];
            }

            return ['ok' => true, 'items' => $items, 'error' => null];
        } catch (Throwable $e) {
            if (class_exists(\Illuminate\Support\Facades\Log::class)) {
                try {
                    \Illuminate\Support\Facades\Log::warning('Nautobot connected devices query failed', [
                        'device_id' => $deviceId,
                        'error' => $e->getMessage(),
                    ]);
                } catch (Throwable) {
                }
            }

            return ['ok' => false, 'items' => [], 'error' => $e->getMessage()];
        }
    }

    /**
     * Run Nautobot's native cable/patch-panel trace for a single interface UUID.
     * When `$lnmsDevice` is provided, verifies the interface belongs to that device in Nautobot.
     *
     * @return array{ok:bool,hops:list<array<string,string>>,optical_diagnostics?:array<string,mixed>|null,forbidden?:bool,error:string|null}
     */
    public function traceInterface(string $interfaceId, ?object $lnmsDevice = null): array
    {
        if ($lnmsDevice !== null) {
            $check = $this->assertObjectOwnedByDevice('interface', $interfaceId, $lnmsDevice);
            if (! $check['ok']) {
                return ['ok' => false, 'hops' => [], 'forbidden' => ! empty($check['forbidden']), 'error' => $check['message']];
            }
        }

        $res = $this->client->get('/api/dcim/interfaces/'.$interfaceId.'/trace/');
        if (! $res['ok'] || ! is_array($res['data'])) {
            return ['ok' => false, 'hops' => [], 'error' => $res['error'] ?? 'Trace unavailable'];
        }

        $hops = self::normalizeTrace($res['data']);
        foreach ($hops as &$hop) {
            // Fill in missing device names when Nautobot's trace payload only includes device.id.
            if ($hop['near_device'] === '' && ! empty($hop['near_device_id'])) {
                $hop['near_device'] = $this->resolveDeviceNameById((string) $hop['near_device_id']);
            }
            if ($hop['far_device'] === '' && ! empty($hop['far_device_id'])) {
                $hop['far_device'] = $this->resolveDeviceNameById((string) $hop['far_device_id']);
            }
            foreach ($hop['far_branches'] as &$br) {
                if (($br['device'] ?? '') === '' && ! empty($br['device_id'])) {
                    $br['device'] = $this->resolveDeviceNameById((string) $br['device_id']);
                }
                $brLinks = ! empty($br['connected']) ? self::resolveLocalEndpointLinks((string) ($br['device'] ?? ''), (string) ($br['port'] ?? '')) : ['device_url' => '', 'port_url' => ''];
                $br['device_url'] = $brLinks['device_url'];
                $br['port_url'] = $brLinks['port_url'];
            }
            unset($br);
            $nearLinks = self::resolveLocalEndpointLinks((string) ($hop['near_device'] ?? ''), (string) ($hop['near_port'] ?? ''));
            $farLinks = self::resolveLocalEndpointLinks((string) ($hop['far_device'] ?? ''), (string) ($hop['far_port'] ?? ''));
            $hop['near_device_url'] = $nearLinks['device_url'];
            $hop['near_port_url'] = $nearLinks['port_url'];
            $hop['far_device_url'] = $farLinks['device_url'];
            $hop['far_port_url'] = $farLinks['port_url'];

            // Detect Nautobot 3.2 breakout / fan-out cables (1x4, 1x8, etc.) if /trace/ returned only a single branch.
            if (empty($hop['incomplete']) && ! empty($hop['cable_id']) && count($hop['far_branches']) <= 1) {
                $breakout = $this->fetchBreakoutBranches((string) $hop['cable_id']);
                if ($breakout !== null && count($breakout['branches']) > 1) {
                    foreach ($breakout['branches'] as &$bBr) {
                        $bLinks = ! empty($bBr['connected'])
                            ? self::resolveLocalEndpointLinks((string) ($bBr['device'] ?? ''), (string) ($bBr['port'] ?? ''))
                            : ['device_url' => '', 'port_url' => ''];
                        $bBr['device_url'] = $bLinks['device_url'];
                        $bBr['port_url'] = $bLinks['port_url'];
                    }
                    unset($bBr);
                    $hop['far_branches'] = $breakout['branches'];
                    if ($breakout['cable_kind'] !== '' && $hop['cable_type'] === '') {
                        $hop['cable_type'] = $breakout['cable_kind'];
                    }
                    if ($breakout['cable_color'] !== '' && $hop['cable_color'] === '') {
                        $hop['cable_color'] = $breakout['cable_color'];
                    }
                    if ($breakout['cable_status'] !== '' && $hop['cable_status'] === '') {
                        $hop['cable_status'] = $breakout['cable_status'];
                    }
                }
            }
        }
        unset($hop);

        $opticalDiag = null;
        if ($hops !== []) {
            $first = $hops[0];
            $last = $hops[count($hops) - 1];
            $nearDiag = self::loadEndpointOpticalDetails((string) ($first['near_device'] ?? ''), (string) ($first['near_port'] ?? ''));
            $farDiag = self::loadEndpointOpticalDetails((string) ($last['far_device'] ?? ''), (string) ($last['far_port'] ?? ''));
            $opticalDiag = self::computeFiberDiagnostics(
                $nearDiag['optical'],
                $farDiag['optical'],
                array_merge($nearDiag['stats'], ['device' => (string) ($first['near_device'] ?? ''), 'port' => (string) ($first['near_port'] ?? '')]),
                array_merge($farDiag['stats'], ['device' => (string) ($last['far_device'] ?? ''), 'port' => (string) ($last['far_port'] ?? '')])
            );
        }

        return [
            'ok' => true,
            'hops' => $hops,
            'optical_diagnostics' => $opticalDiag,
            'error' => null,
        ];
    }

    /**
     * Load live LibreNMS optical power (TX/RX dBm), transceiver temperature, and port CRC/error counters for one endpoint.
     *
     * @return array{optical:?array{tx:?float,rx:?float,status:string,label:string},stats:array{temp_c:?float,crc_errors:int,oper_status:string}}
     */
    private static function loadEndpointOpticalDetails(string $deviceName, string $portName): array
    {
        $empty = ['optical' => null, 'stats' => ['temp_c' => null, 'crc_errors' => 0, 'oper_status' => '']];
        $deviceName = trim($deviceName);
        $portName = trim($portName);
        if ($deviceName === '' || $portName === '' || ! class_exists(\App\Models\Device::class)) {
            return $empty;
        }
        try {
            $devId = self::lookupLocalDeviceId($deviceName);
            if ($devId === null) {
                return $empty;
            }
            $sensors = self::loadDeviceOpticalSensors($devId);
            $optical = self::matchOpticalSensorsToPort($portName, $sensors);

            $crcErrors = 0;
            $operStatus = '';
            $portId = self::lookupLocalPortId($devId, $portName);
            if ($portId !== null && class_exists(\App\Models\Port::class)) {
                $p = \App\Models\Port::query()->find($portId, ['ifInErrors', 'ifOutErrors', 'ifOperStatus']);
                if ($p !== null) {
                    $crcErrors = (int) ($p->ifInErrors ?? 0) + (int) ($p->ifOutErrors ?? 0);
                    $operStatus = strtolower(self::enumOrString($p->ifOperStatus ?? ''));
                }
            }

            $tempC = null;
            if (class_exists(\App\Models\Sensor::class)) {
                $tempRows = \App\Models\Sensor::query()
                    ->where('device_id', $devId)
                    ->where('sensor_class', 'temperature')
                    ->where('sensor_deleted', 0)
                    ->get(['sensor_descr', 'sensor_current']);
                $needle = strtolower($portName);
                foreach ($tempRows as $tr) {
                    $d = strtolower((string) ($tr->sensor_descr ?? ''));
                    if (str_contains($d, $needle) && is_numeric($tr->sensor_current ?? null)) {
                        $tempC = round((float) $tr->sensor_current, 1);
                        break;
                    }
                }
            }

            return [
                'optical' => $optical,
                'stats' => ['temp_c' => $tempC, 'crc_errors' => $crcErrors, 'oper_status' => $operStatus],
            ];
        } catch (Throwable) {
            return $empty;
        }
    }

    /**
     * Pure computation of end-to-end fiber optical diagnostics including estimated A->B and B->A attenuation (dB).
     *
     * @param array{tx:?float,rx:?float,status:string,label:string}|null $nearOpt
     * @param array{tx:?float,rx:?float,status:string,label:string}|null $farOpt
     * @param array<string, mixed> $nearStats
     * @param array<string, mixed> $farStats
     * @return array<string, mixed>|null
     */
    public static function computeFiberDiagnostics(?array $nearOpt, ?array $farOpt, array $nearStats = [], array $farStats = []): ?array
    {
        return FiberDiagnosticsService::computeFiberDiagnostics($nearOpt, $farOpt, $nearStats, $farStats);
    }

    /**
     * Inspect a Nautobot Cable (and Nautobot 3.2 cable-terminations / breakout lanes) to return all Side B branches.
     *
     * @return array{cable_kind:string,cable_color:string,cable_status:string,branches:list<array{slot:string,connector:int,device:string,device_id:string,port:string,sub:string,termination_type:string,termination_id:string,link_id:string,connected:bool}>}|null
     */
    private function fetchBreakoutBranches(string $cableId): ?array
    {
        if (! $this->client->adapter()->supportsStructuredBreakout()) {
            return null;
        }
        $detail = $this->loadCableWithTerminations($cableId);
        if ($detail === null || ! $detail['is_breakout']) {
            return null;
        }
        $kind = $detail['cable_type'] !== '' ? $detail['cable_type'] : $detail['type'];

        return [
            'cable_kind' => $kind !== '' ? $kind : ('1x'.count($detail['side_b']).' Breakout'),
            'cable_color' => $detail['color'],
            'cable_status' => $detail['status'],
            'branches' => $detail['side_b'],
        ];
    }

    /**
     * Public wrapper returning full cable metadata + Side A / Side B terminations for the inline Edit Cable UI.
     * When `$lnmsDevice` is provided, verifies the cable terminates on that device.
     *
     * @return array{ok:bool,cable?:array<string,mixed>,forbidden?:bool,message?:string}
     */
    public function fetchCableDetail(string $cableId, ?object $lnmsDevice = null): array
    {
        $detail = $this->loadCableWithTerminations($cableId);
        if ($detail === null) {
            return ['ok' => false, 'message' => 'Could not load cable details from Nautobot.'];
        }
        if ($lnmsDevice !== null) {
            $devMatch = $this->resolveSafeDeviceUuid($lnmsDevice);
            if (! $devMatch['ok']) {
                return ['ok' => false, 'forbidden' => true, 'message' => $devMatch['message']];
            }
            if (! self::cableDetailBelongsToDevice($detail, $devMatch['uuid'])) {
                return ['ok' => false, 'forbidden' => true, 'message' => 'Cable does not terminate on this device.'];
            }
        }

        return ['ok' => true, 'cable' => $detail];
    }

    /**
     * Load a Nautobot Cable with resolved Side A and Side B terminations (supports standard 1:1 and Nautobot 3.2 breakout cables).
     *
     * @return array{id:string,label:string,type:string,cable_type:string,color:string,length:string,length_unit:string,status:string,url:string,is_breakout:bool,side_a:array<string,mixed>,side_b:list<array<string,mixed>>}|null
     */
    private function loadCableWithTerminations(string $cableId): ?array
    {
        $cRes = $this->client->get('/api/dcim/cables/'.rawurlencode($cableId).'/', ['depth' => 1]);
        if (! $cRes['ok'] || ! is_array($cRes['data'])) {
            return null;
        }
        $cab = $cRes['data'];
        $rawCableType = $cab['cable_type'] ?? null;
        $cableTypeLabel = is_array($rawCableType)
            ? trim((string) ($rawCableType['name'] ?? $rawCableType['label'] ?? $rawCableType['value'] ?? ''))
            : self::choiceLabel($rawCableType);
        $typeLabel = self::choiceLabel($cab['type'] ?? null);
        $cableKind = $cableTypeLabel !== '' ? $cableTypeLabel : $typeLabel;
        $cableColor = ltrim((string) ($cab['color'] ?? ''), '#');
        $cableStatus = (string) ($cab['status']['name'] ?? $cab['status']['label'] ?? 'Connected');
        $lenVal = $cab['length'] ?? null;
        $lenUnit = self::choiceLabel($cab['length_unit'] ?? null);

        // Determine expected Side A / Side B connector counts from Nautobot 3.2+ `cable_type` metadata or legacy fields.
        $expectedLanes = 0;
        $aConnectors = 0;
        $bConnectors = 0;
        if (is_array($rawCableType)) {
            if (isset($rawCableType['a_connectors']) && is_numeric($rawCableType['a_connectors'])) {
                $aConnectors = max(0, (int) $rawCableType['a_connectors']);
            }
            if (isset($rawCableType['b_connectors']) && is_numeric($rawCableType['b_connectors'])) {
                $bConnectors = max(0, (int) $rawCableType['b_connectors']);
            }
            $hasConnectorCounts = ($aConnectors > 0 || $bConnectors > 0);
            if (! $hasConnectorCounts && isset($rawCableType['total_lanes']) && is_numeric($rawCableType['total_lanes']) && (int) $rawCableType['total_lanes'] > 1) {
                $expectedLanes = max($expectedLanes, (int) $rawCableType['total_lanes']);
            }
        }
        if ($aConnectors > 1 || $bConnectors > 1) {
            $expectedLanes = max($expectedLanes, max($aConnectors, $bConnectors));
        }
        foreach (['side_b_lane_count', 'b_lane_count', 'lane_count', 'lanes'] as $lk) {
            if (isset($cab[$lk]) && is_numeric($cab[$lk]) && (int) $cab[$lk] > 1) {
                $expectedLanes = max($expectedLanes, (int) $cab[$lk]);
                break;
            }
        }
        if ($expectedLanes === 0 && preg_match('/1\s*[x×]\s*(\d+)/i', $cableKind.' '.((string) ($cab['label'] ?? '')), $m)) {
            $expectedLanes = max(2, (int) $m[1]);
        }

        // 1. Parse Nautobot 3.2+ `terminations`:
        //    - Real 3.2+ flat keys: {"a1": {...}|null, "b1": {...}|null, "b2": {...}|null}
        //    - Legacy nested shape: {"a": {"1": ...}, "b": {"1": ...}}
        $aBySlot = [];
        $bBySlot = [];
        $terms = $cab['terminations'] ?? null;
        if (is_array($terms)) {
            foreach ($terms as $slotKey => $val) {
                if (is_string($slotKey) && preg_match('/^([ab])(\d+)$/i', $slotKey, $sm) === 1) {
                    $side = strtoupper($sm[1]);
                    $slotNum = max(1, (int) $sm[2]);
                    $parsed = is_array($val)
                        ? $this->resolveCableTerminationSlot([
                            'object_type' => $val['object_type'] ?? '',
                            'id' => $val['id'] ?? '',
                            'object' => $val,
                        ], $side, $slotNum)
                        : self::emptyTerminationSlot($side, $slotNum);
                    if ($side === 'A') {
                        $aBySlot[$slotNum] = $parsed;
                    } else {
                        $bBySlot[$slotNum] = $parsed;
                    }
                }
            }
            if ($aBySlot === [] && $bBySlot === [] && (isset($terms['a']) || isset($terms['b']) || isset($terms['A']) || isset($terms['B']))) {
                $rawA = is_array($terms['a'] ?? $terms['A'] ?? null) ? ($terms['a'] ?? $terms['A']) : [];
                $rawB = is_array($terms['b'] ?? $terms['B'] ?? null) ? ($terms['b'] ?? $terms['B']) : [];
                foreach ($rawA as $slotKey => $val) {
                    $slotNum = max(1, (int) $slotKey);
                    $aBySlot[$slotNum] = is_array($val)
                        ? $this->resolveCableTerminationSlot($val, 'A', $slotNum)
                        : self::emptyTerminationSlot('A', $slotNum);
                }
                foreach ($rawB as $slotKey => $val) {
                    $slotNum = max(1, (int) $slotKey);
                    $bBySlot[$slotNum] = is_array($val)
                        ? $this->resolveCableTerminationSlot($val, 'B', $slotNum)
                        : self::emptyTerminationSlot('B', $slotNum);
                }
            }
            $expectedLanes = max($expectedLanes, count($bBySlot));
        }

        // 2. Also query Nautobot 3.2+ through-model `/api/dcim/cables-to-cable-terminations/?cable=<uuid>&depth=1`
        //    whenever Side B has <= 1 slot or we need link IDs / breakout lanes.
        $needThroughModel = (count($bBySlot) === 0 && ($expectedLanes > 1 || str_contains(strtolower($cableKind), 'breakout')))
            || (count($bBySlot) <= 1 && $expectedLanes > 1);
        if ($needThroughModel) {
            $ctRes = $this->client->listEndpoint('/api/dcim/cables-to-cable-terminations/', [
                'cable' => $cableId,
                'depth' => 1,
                'limit' => 32,
            ]);
            if (! $ctRes['available']) {
                $ctRes = $this->client->listEndpoint('/api/dcim/cable-terminations/', [
                    'cable' => $cableId,
                    'depth' => 1,
                    'limit' => 32,
                ]);
            }
            if ($ctRes['available'] && count($ctRes['items']) > 0) {
                $seqA = 1;
                $seqB = 1;
                foreach ($ctRes['items'] as $ct) {
                    if (! is_array($ct)) {
                        continue;
                    }
                    $side = strtoupper((string) ($ct['side'] ?? $ct['cable_end'] ?? ''));
                    if ($side === 'A') {
                        $slotNum = (int) ($ct['connector'] ?? $ct['lane'] ?? $ct['position'] ?? $seqA);
                        $slotNum = $slotNum >= 1 ? $slotNum : $seqA;
                        $seqA++;
                        $aBySlot[$slotNum] = $this->resolveCableTerminationSlot($ct, 'A', $slotNum);
                    } else {
                        $slotNum = (int) ($ct['connector'] ?? $ct['lane'] ?? $ct['position'] ?? $seqB);
                        $slotNum = $slotNum >= 1 ? $slotNum : $seqB;
                        $seqB++;
                        $bBySlot[$slotNum] = $this->resolveCableTerminationSlot($ct, 'B', $slotNum);
                    }
                }
            }
        }

        // 3. Fallback to legacy flat termination_a / termination_b fields on the cable object.
        if ($aBySlot === []) {
            $aRow = [
                'termination' => is_array($cab['termination_a'] ?? null) ? $cab['termination_a'] : null,
                'termination_type' => $cab['termination_a_type'] ?? '',
                'termination_id' => $cab['termination_a_id'] ?? '',
            ];
            $aBySlot[1] = $this->resolveCableTerminationSlot($aRow, 'A', 1);
        }
        if ($bBySlot === []) {
            $bRow = [
                'termination' => is_array($cab['termination_b'] ?? null) ? $cab['termination_b'] : null,
                'termination_type' => $cab['termination_b_type'] ?? '',
                'termination_id' => $cab['termination_b_id'] ?? '',
            ];
            $bBySlot[1] = $this->resolveCableTerminationSlot($bRow, 'B', 1);
        }

        $maxA = max($aConnectors, count($aBySlot) > 0 ? max(array_keys($aBySlot)) : 1);
        $maxB = max($expectedLanes, $bConnectors, count($bBySlot) > 0 ? max(array_keys($bBySlot)) : 1);
        $isBreakout = $maxA > 1 || $maxB > 1 || count($aBySlot) > 1 || count($bBySlot) > 1 || str_contains(strtolower($cableKind), 'breakout');
        $sideB = [];
        for ($i = 1; $i <= max(1, $maxB); $i++) {
            $sideB[] = $bBySlot[$i] ?? self::emptyTerminationSlot('B', $i);
        }

        $baseUrl = $this->client->baseUrl();
        $baseLabel = (string) ($cab['label'] ?? '');
        $sideLabels = self::resolveCableSideLabels($baseLabel, is_array($cab['custom_fields'] ?? null) ? $cab['custom_fields'] : []);

        return [
            'id' => (string) ($cab['id'] ?? $cableId),
            'label' => $baseLabel,
            'label_a' => $sideLabels['label_a'],
            'label_b' => $sideLabels['label_b'],
            'has_distinct_labels' => $sideLabels['has_distinct'],
            'type' => $typeLabel,
            'cable_type' => $cableTypeLabel,
            'color' => $cableColor,
            'length' => $lenVal !== null && $lenVal !== '' ? (string) $lenVal : '',
            'length_unit' => $lenUnit !== '' ? $lenUnit : 'm',
            'status' => $cableStatus,
            'url' => $baseUrl !== '' ? $baseUrl.'/dcim/cables/'.rawurlencode($cableId).'/' : '',
            'is_breakout' => $isBreakout,
            'side_a' => $aBySlot[1] ?? self::emptyTerminationSlot('A', 1),
            'side_b' => $sideB,
        ];
    }

    /** @return array{slot:string,connector:int,device:string,device_id:string,port:string,sub:string,termination_type:string,termination_id:string,link_id:string,connected:bool} */
    private static function emptyTerminationSlot(string $side, int $slotNum): array
    {
        return [
            'slot' => strtoupper($side).$slotNum,
            'connector' => $slotNum,
            'device' => '',
            'device_id' => '',
            'port' => '',
            'sub' => '',
            'termination_type' => '',
            'termination_id' => '',
            'link_id' => '',
            'connected' => false,
        ];
    }

    /**
     * Resolve a single cable termination row (from Cable.terminations, CableToCableTermination, or legacy fields).
     *
     * @param array<string, mixed> $row
     * @return array{slot:string,connector:int,device:string,device_id:string,port:string,sub:string,termination_type:string,termination_id:string,link_id:string,connected:bool}
     */
    private function resolveCableTerminationSlot(array $row, string $side, int $slotNum): array
    {
        $linkId = isset($row['cable']) ? (string) ($row['id'] ?? '') : '';
        $termType = self::normalizeContentType($row['termination_type'] ?? $row['object_type'] ?? $row['content_type'] ?? '');
        $termId = (string) ($row['termination_id'] ?? $row['object_id'] ?? (! isset($row['cable']) ? ($row['id'] ?? '') : ''));

        $ep = null;
        foreach (['termination', 'object'] as $k) {
            if (is_array($row[$k] ?? null) && (! empty($row[$k]['name']) || ! empty($row[$k]['device']) || ! empty($row[$k]['circuit']))) {
                $ep = $row[$k];
                if ($termId === '' && ! empty($ep['id'])) {
                    $termId = (string) $ep['id'];
                }
                break;
            }
        }
        // If the row itself IS the expanded endpoint (not a CableToCableTermination wrapper).
        if ($ep === null && ! isset($row['cable']) && (! empty($row['name']) || ! empty($row['device']) || ! empty($row['circuit']))) {
            $ep = $row;
            if ($termId === '' && ! empty($ep['id'])) {
                $termId = (string) $ep['id'];
            }
        }

        // Fetch full endpoint from Nautobot REST when only type + UUID were returned (standard in Nautobot 3.2).
        if (($ep === null || (empty($ep['device']['name']) && empty($ep['circuit']['cid']))) && $termType !== '' && $termId !== '') {
            $fetched = $this->fetchTerminationObject($termType, $termId);
            if ($fetched !== null) {
                $ep = $fetched;
            }
        }

        if ($ep === null) {
            $fallbackPort = '';
            $disp = (string) ($row['display'] ?? '');
            if ($disp !== '' && preg_match('/(?:A|B)-side:\s*(.+)\z/i', $disp, $m)) {
                $fallbackPort = trim($m[1]);
            }

            return [
                'slot' => strtoupper($side).$slotNum,
                'connector' => $slotNum,
                'device' => '',
                'device_id' => '',
                'port' => $fallbackPort,
                'sub' => '',
                'termination_type' => $termType,
                'termination_id' => $termId,
                'link_id' => $linkId,
                'connected' => $fallbackPort !== '' || $termId !== '',
            ];
        }

        $meta = self::parseTraceEndpoint($ep);
        $devName = $meta['device'];
        if ($devName === '' && ! empty($meta['device_id'])) {
            $devName = $this->resolveDeviceNameById($meta['device_id']);
        }
        $connected = ($meta['port'] !== '' && $meta['port'] !== '—') || $termId !== '';

        return [
            'slot' => strtoupper($side).$slotNum,
            'connector' => $slotNum,
            'device' => $devName,
            'device_id' => $meta['device_id'],
            'port' => $connected ? $meta['port'] : '',
            'sub' => $meta['sub'],
            'termination_type' => $termType,
            'termination_id' => $termId,
            'link_id' => $linkId,
            'connected' => $connected,
        ];
    }

    /** Normalize a Nautobot content-type string or dict (`['app_label' => 'dcim', 'model' => 'interface']`) to `app.model`. */
    public static function normalizeContentType(mixed $value): string
    {
        if (is_string($value)) {
            $v = strtolower(trim($value));
            if (str_contains($v, '.')) {
                return $v;
            }
            if (str_contains($v, ' | ')) {
                [$app, $model] = array_map('trim', explode(' | ', $v, 2));

                return $app.'.'.str_replace(' ', '', $model);
            }

            return $v;
        }
        if (is_array($value)) {
            if (! empty($value['app_label']) && ! empty($value['model'])) {
                return strtolower(trim((string) $value['app_label']).'.'.trim((string) $value['model']));
            }
            if (! empty($value['value']) && is_string($value['value'])) {
                return self::normalizeContentType($value['value']);
            }
            if (! empty($value['display']) && is_string($value['display'])) {
                return self::normalizeContentType($value['display']);
            }
        }

        return '';
    }

    /**
     * Check whether a cached payload belongs to the current Nautobot base URL.
     * Legacy/fixture entries without a stored `baseUrl` are treated as matching.
     *
     * @param array<string, mixed> $cached
     */
    public static function cachedMatchesBaseUrl(array $cached, string $baseUrl): bool
    {
        $cachedUrl = rtrim(trim((string) ($cached['baseUrl'] ?? '')), '/');
        if ($cachedUrl === '') {
            return true;
        }

        return $cachedUrl === rtrim(trim($baseUrl), '/');
    }

    public static function deviceCacheKey(int $deviceId): string
    {
        $hv = 1;
        if (class_exists(Cache::class)) {
            try {
                $hv = max(1, (int) Cache::get('nautobot.host_ver', 1));
            } catch (Throwable) {
            }
        }

        return $hv > 1 ? 'nautobot.device.h'.$hv.'.'.$deviceId : 'nautobot.device.'.$deviceId;
    }

    public static function fleetCacheKey(): string
    {
        $hv = 1;
        if (class_exists(Cache::class)) {
            try {
                $hv = max(1, (int) Cache::get('nautobot.host_ver', 1));
            } catch (Throwable) {
            }
        }

        return $hv > 1 ? 'nautobot.fleet.overview.h'.$hv : 'nautobot.fleet.overview';
    }

    /**
     * Load detailed Nautobot Cable, Connections (including breakout/fanout lanes),
     * and Patch Panel Trace for a single LibreNMS Port.
     *
     * @return array<string, mixed>
     */
    public function forPort(object $lnmsDevice, object $lnmsPort, bool $refresh = false): array
    {
        if (! $this->client->isConfigured()) {
            return ['configured' => false, 'found_device' => false, 'found_interface' => false, 'cable' => null, 'error' => null];
        }

        $ttl = (int) SettingsStore::get('cache_ttl', 60);
        $deviceId = (int) ($lnmsDevice->device_id ?? 0);
        $portId = (int) ($lnmsPort->port_id ?? 0);
        $hostVer = 1;
        $portVer = 1;
        if (class_exists(Cache::class)) {
            try {
                $hostVer = max(1, (int) Cache::get('nautobot.host_ver', 1));
                $portVer = max(1, (int) Cache::get('nautobot.port_ver.'.$deviceId, 1));
            } catch (Throwable) {
            }
        }
        $cacheKey = 'nautobot.port.'.$deviceId.'.h'.$hostVer.'.v'.$portVer.'.'.$portId;
        $loader = fn (): array => $this->loadPortUncached($lnmsDevice, $lnmsPort);

        if ($ttl > 0 && ! $refresh && $portId > 0 && class_exists(Cache::class)) {
            try {
                $cached = Cache::get($cacheKey);
                if (is_array($cached) && self::cachedMatchesBaseUrl($cached, $this->client->baseUrl())) {
                    return $cached;
                }
            } catch (Throwable) {
            }
        }

        $prevDeadline = $this->client->getDeadline();
        $deadline = microtime(true) + 15.0;
        $this->client->setDeadline($prevDeadline !== null ? min($prevDeadline, $deadline) : $deadline);
        try {
            $result = $loader();
        } finally {
            $this->client->setDeadline($prevDeadline);
        }
        $result['baseUrl'] = $this->client->baseUrl();

        if ($ttl > 0 && $portId > 0 && class_exists(Cache::class)) {
            try {
                // Store errors for at most 30 seconds; always store refreshed data.
                $storeTtl = ! empty($result['error']) ? min($ttl, 30) : $ttl;
                Cache::put($cacheKey, $result, $storeTtl);
            } catch (Throwable) {
            }
        }

        return $result;
    }

    /**
     * Match a LibreNMS Port (ifName / ifDescr) to a Nautobot interface from a device's interface list.
     * Order:
     *  1. Exact case-insensitive match (returns null if more than one fits).
     *  2. Same-type canonical long/short form (e.g. 'Gi1/0/1' = 'GigabitEthernet1/0/1').
     *     Never matches different interface types (e.g. TenGigabitEthernet1/1 vs GigabitEthernet1/1).
     *     Numeric-only names (e.g. '1/1/1') match only identical numeric-only names.
     *     Returns null if ambiguous (>1 interface matches).
     *
     * @param list<array<string, mixed>> $nbInterfaces
     * @return array<string, mixed>|null
     */
    public static function matchInterface(array $nbInterfaces, string $ifName, string $ifDescr = ''): ?array
    {
        $candidates = array_values(array_unique(array_filter([
            trim($ifName),
            trim($ifDescr),
        ], static fn (string $s): bool => $s !== '')));

        if (count($candidates) === 0) {
            return null;
        }

        // 1. Exact case-insensitive match (fail closed on ambiguity).
        foreach ($candidates as $cand) {
            $exact = [];
            foreach ($nbInterfaces as $iface) {
                $name = trim((string) ($iface['name'] ?? ''));
                if ($name !== '' && strcasecmp($name, $cand) === 0) {
                    $exact[] = $iface;
                }
            }
            if (count($exact) === 1) {
                return $exact[0];
            }
            if (count($exact) > 1) {
                return null;
            }
        }

        // 2. Same-type canonical form match (never cross-type, fail closed on ambiguity).
        foreach ($candidates as $cand) {
            $cc = self::canonicalInterfaceParts($cand);
            if ($cc === null || $cc['type'] === 'numeric' || $cc['type'] === 'other') {
                continue;
            }
            $matches = [];
            foreach ($nbInterfaces as $iface) {
                $nc = self::canonicalInterfaceParts((string) ($iface['name'] ?? ''));
                if ($nc !== null && $nc['type'] === $cc['type'] && $nc['rest'] === $cc['rest']) {
                    $matches[] = $iface;
                }
            }
            if (count($matches) === 1) {
                return $matches[0];
            }
            if (count($matches) > 1) {
                return null;
            }
        }

        return null;
    }

    /**
     * Parse an interface name into a canonical same-type key + suffix so different speeds/types
     * never collapse together and numeric-only names (e.g. OmniSwitch '1/1/1') stay exact.
     *
     * @return array{type:string,rest:string}|null
     */
    public static function canonicalInterfaceParts(string $name): ?array
    {
        $s = strtolower(trim($name));
        if ($s === '') {
            return null;
        }
        if (preg_match('/^\d+(?:[\/:\.]\d+)*[a-z]?$/', $s) === 1) {
            return ['type' => 'numeric', 'rest' => $s];
        }
        $patterns = [
            ['twentyfivegigabitethernet', 'twe'],
            ['twentyfivegige', 'twe'],
            ['hundredgigabitethernet', 'hu'],
            ['hundredgige', 'hu'],
            ['fortygigabitethernet', 'fo'],
            ['fortygige', 'fo'],
            ['tengigabitethernet', 'te'],
            ['gigabitethernet', 'gi'],
            ['fastethernet', 'fa'],
            ['port-channel', 'po'],
            ['management', 'mgmt'],
            ['ethernet', 'eth'],
            ['twe', 'twe'],
            ['hu', 'hu'],
            ['fo', 'fo'],
            ['te', 'te'],
            ['gi', 'gi'],
            ['fa', 'fa'],
            ['po', 'po'],
            ['mgmt', 'mgmt'],
            ['eth', 'eth'],
            ['et', 'eth'],
            ['xe', 'xe'],
            ['ge', 'ge'],
        ];
        foreach ($patterns as [$prefix, $type]) {
            if (preg_match('/^'.preg_quote($prefix, '/').'\s*(\d.*)$/', $s, $m) === 1) {
                return ['type' => $type, 'rest' => trim($m[1])];
            }
        }

        return ['type' => 'other', 'rest' => $s];
    }

    /** Normalize vendor interface prefixes without collapsing different interface types. */
    private static function normalizeIfName(string $name): string
    {
        $parts = self::canonicalInterfaceParts($name);
        if ($parts === null) {
            return '';
        }
        if ($parts['type'] === 'numeric' || $parts['type'] === 'other') {
            return $parts['rest'];
        }

        return $parts['type'].$parts['rest'];
    }

    /**
     * Build a structured Cable + Connections + Lane Mapping model from Nautobot cable & trace data.
     * Supports both standard 1:1 cables and breakout / fanout cables (e.g. 1x4 Breakout).
     *
     * @param array<string, mixed> $cable
     * @param array<string, mixed> $localInterface
     * @param list<array<string, mixed>> $breakoutSiblings
     * @param list<array{near:string,cable:string,far:string}> $traceHops
     * @return array<string, mixed>
     */
    public static function normalizeCableDetail(
        array $cable,
        array $localInterface,
        string $localDeviceName,
        string $baseUrl,
        array $breakoutSiblings = [],
        array $traceHops = [],
    ): array {
        $cableId = (string) ($cable['id'] ?? '');
        $localIfName = (string) ($localInterface['name'] ?? '');
        $sideALabel = trim($localDeviceName.' / '.$localIfName, ' /');

        $typeLabel = self::choiceLabel($cable['type'] ?? null);
        $statusLabel = (string) ($cable['status']['name'] ?? $cable['status']['label'] ?? 'Connected');
        $statusColor = (string) ($cable['status']['color'] ?? '22c55e');
        $label = (string) ($cable['label'] ?? $cable['display'] ?? '');
        $color = (string) ($cable['color'] ?? '');
        $len = $cable['length'] ?? null;
        $lenUnit = self::choiceLabel($cable['length_unit'] ?? null);
        $lengthStr = $len !== null && $len !== '' ? trim($len.' '.$lenUnit) : '';

        $tags = [];
        foreach (is_array($cable['tags'] ?? null) ? $cable['tags'] : [] as $t) {
            if (is_array($t) && ! empty($t['name'])) {
                $tags[] = [
                    'name' => (string) $t['name'],
                    'color' => (string) ($t['color'] ?? '6c757d'),
                ];
            }
        }

        // Build Side B lane list (1x4 / 1x8 breakout if multiple terminations or breakout siblings exist, else 1:1).
        $lanes = [];
        if (count($breakoutSiblings) > 0) {
            $laneNum = 1;
            foreach ($breakoutSiblings as $sib) {
                $ep = is_array($sib['connected_endpoint'] ?? null) ? $sib['connected_endpoint'] : null;
                $remote = self::formatEndpointSlash($ep);
                $lanes[] = [
                    'index' => $laneNum,
                    'slot' => 'B'.$laneNum,
                    'connected' => $remote !== '',
                    'endpoint' => $remote,
                    'local_sub' => (string) ($sib['name'] ?? ''),
                ];
                $laneNum++;
            }
        } else {
            // Standard 1:1 cable or Nautobot termination_b object/list.
            $termB = $localInterface['connected_endpoint'] ?? $cable['termination_b'] ?? null;
            if (is_array($termB) && isset($termB[0]) && is_array($termB[0])) {
                $laneNum = 1;
                foreach ($termB as $ep) {
                    $remote = self::formatEndpointSlash($ep);
                    $lanes[] = [
                        'index' => $laneNum,
                        'slot' => 'B'.$laneNum,
                        'connected' => $remote !== '',
                        'endpoint' => $remote,
                        'local_sub' => '',
                    ];
                    $laneNum++;
                }
            } else {
                $remote = self::formatEndpointSlash(is_array($termB) ? $termB : null);
                $lanes[] = [
                    'index' => 1,
                    'slot' => 'B1',
                    'connected' => $remote !== '',
                    'endpoint' => $remote,
                    'local_sub' => '',
                ];
            }
        }

        $totalLanes = count($lanes);
        $connectedLanes = count(array_filter($lanes, static fn (array $l): bool => $l['connected']));
        $isBreakout = $totalLanes > 1;
        $cableKind = $isBreakout ? ('1x'.$totalLanes.' Breakout') : '1:1 Direct';
        $ratioBadge = '1A → '.$totalLanes.'B';

        $sideLabels = self::resolveCableSideLabels($label, is_array($cable['custom_fields'] ?? null) ? $cable['custom_fields'] : []);

        return [
            'id' => $cableId,
            'ui_url' => $baseUrl !== '' && $cableId !== '' ? $baseUrl.'/dcim/cables/'.$cableId.'/' : '',
            'type' => $typeLabel,
            'status' => $statusLabel,
            'status_color' => $statusColor,
            'label' => $label,
            'label_a' => $sideLabels['label_a'],
            'label_b' => $sideLabels['label_b'],
            'has_distinct_labels' => $sideLabels['has_distinct'],
            'cable_kind' => $cableKind,
            'ratio_badge' => $ratioBadge,
            'is_breakout' => $isBreakout,
            'total_lanes' => $totalLanes,
            'connected_lanes' => $connectedLanes,
            'color' => $color,
            'length' => $lengthStr,
            'tags' => $tags,
            'side_a' => $sideALabel,
            'lanes' => $lanes,
            'trace_hops' => $traceHops,
        ];
    }

    /** @return array<string, mixed> */
    private function loadPortUncached(object $lnmsDevice, object $lnmsPort): array
    {
        $match = $this->matcher->find($lnmsDevice);
        if ($match['error'] !== null) {
            return ['configured' => true, 'found_device' => false, 'found_interface' => false, 'cable' => null, 'error' => $match['error']];
        }
        if ($match['device'] === null) {
            return ['configured' => true, 'found_device' => false, 'found_interface' => false, 'cable' => null, 'error' => null];
        }

        $baseUrl = $this->client->baseUrl();
        $nbDev = DeviceMatcher::normalizeDevice($match['device'], $baseUrl);
        $ifRes = $this->listInterfaces($nbDev['id'], 300);
        if (empty($ifRes['available'])) {
            return [
                'configured' => true,
                'found_device' => true,
                'found_interface' => false,
                'interface_list_failed' => true,
                'device' => $nbDev,
                'cable' => null,
                'error' => (string) ($ifRes['error'] ?? 'Could not load interface list from Nautobot.'),
            ];
        }

        $ifName = (string) ($lnmsPort->ifName ?? '');
        $ifDescr = (string) ($lnmsPort->ifDescr ?? '');
        $iface = self::matchInterface($ifRes['items'], $ifName, $ifDescr);
        if ($iface === null) {
            if (! empty($ifRes['truncated']) || ! empty($ifRes['error'])) {
                return [
                    'configured' => true,
                    'found_device' => true,
                    'found_interface' => false,
                    'interface_list_failed' => true,
                    'device' => $nbDev,
                    'cable' => null,
                    'error' => (string) ($ifRes['error'] ?? 'The interface list from Nautobot was incomplete.'),
                ];
            }

            return [
                'configured' => true,
                'found_device' => true,
                'found_interface' => false,
                'device' => $nbDev,
                'cable' => null,
                'error' => null,
            ];
        }

        // Check for breakout sub-interfaces (e.g. Ethernet52/1..4 or child interfaces with parent_interface = iface.id).
        $ifaceId = (string) ($iface['id'] ?? '');
        $ifaceName = (string) ($iface['name'] ?? '');
        $breakoutSiblings = [];
        foreach ($ifRes['items'] as $cand) {
            $candId = (string) ($cand['id'] ?? '');
            $candName = (string) ($cand['name'] ?? '');
            $parentId = (string) ($cand['parent_interface']['id'] ?? '');
            if ($candId !== $ifaceId && ($parentId === $ifaceId || ($ifaceName !== '' && preg_match('/\A'.preg_quote($ifaceName, '/').'[\/:]\d+\z/', $candName)))) {
                $breakoutSiblings[] = $cand;
            }
        }

        $cableObj = is_array($iface['cable'] ?? null) ? $iface['cable'] : null;
        if ($cableObj === null && count($breakoutSiblings) > 0) {
            foreach ($breakoutSiblings as $sib) {
                if (is_array($sib['cable'] ?? null)) {
                    $cableObj = $sib['cable'];
                    break;
                }
            }
        }

        $livePortExtra = $this->collectPortLiveContext($lnmsPort);
        // Ensure connected_endpoint has peer device name populated BEFORE reconciling (depth=1 may only include device.id).
        if (is_array($iface['connected_endpoint'] ?? null)
            && empty($iface['connected_endpoint']['device']['name'])
            && ! empty($iface['connected_endpoint']['device']['id'])) {
            $peerDevName = $this->resolveDeviceNameById((string) $iface['connected_endpoint']['device']['id']);
            if ($peerDevName !== '') {
                $iface['connected_endpoint']['device']['name'] = $peerDevName;
            }
        }
        $portReconciliation = self::reconcilePort($iface, $lnmsPort, $livePortExtra);
        $portDrift = self::detectPortDrift($iface, $lnmsPort, $livePortExtra);
        $portCircuit = SettingsStore::get('enable_circuits', true)
            ? $this->fetchPortCircuit($nbDev['id'], $ifaceName, $baseUrl)
            : null;

        if ($cableObj === null) {
            return [
                'configured' => true,
                'found_device' => true,
                'found_interface' => true,
                'write_safe' => (bool) ($match['write_safe'] ?? false),
                'device' => $nbDev,
                'interface' => $iface,
                'cable' => null,
                'portDrift' => $portDrift,
                'portReconciliation' => $portReconciliation,
                'circuit' => $portCircuit,
                'error' => null,
            ];
        }

        $cableUuid = (string) ($cableObj['id'] ?? '');
        if ($cableUuid !== '') {
            $fullCable = $this->client->get('/api/dcim/cables/'.$cableUuid.'/', ['depth' => 1]);
            if ($fullCable['ok'] && is_array($fullCable['data'])) {
                $cableObj = $fullCable['data'];
            }
        }

        $trace = $ifaceId !== '' ? $this->traceInterface($ifaceId) : ['ok' => false, 'hops' => []];
        $detail = self::normalizeCableDetail(
            $cableObj,
            $iface,
            $nbDev['name'],
            $baseUrl,
            $breakoutSiblings,
            $trace['hops'] ?? []
        );
        // If this is a Nautobot 3.2 breakout cable (single physical cable with multiple Side B connectors), populate lanes from trace/breakout.
        if (! $detail['is_breakout'] && $cableUuid !== '') {
            $nb3Breakout = $this->fetchBreakoutBranches($cableUuid);
            if ($nb3Breakout !== null && count($nb3Breakout['branches']) > 1) {
                $lanes = [];
                foreach ($nb3Breakout['branches'] as $idx => $br) {
                    $epLabel = $br['connected']
                        ? trim(($br['device'] !== '' ? $br['device'].' / ' : '').$br['port'], ' /')
                        : '';
                    $lanes[] = [
                        'index' => $idx + 1,
                        'slot' => $br['slot'],
                        'connected' => $br['connected'],
                        'endpoint' => $epLabel,
                        'local_sub' => '',
                    ];
                }
                $totalLanes = count($lanes);
                $connectedLanes = count(array_filter($lanes, static fn (array $l): bool => $l['connected']));
                $detail['lanes'] = $lanes;
                $detail['total_lanes'] = $totalLanes;
                $detail['connected_lanes'] = $connectedLanes;
                $detail['is_breakout'] = true;
                $detail['cable_kind'] = $nb3Breakout['cable_kind'] ?: ('1x'.$totalLanes.' Breakout');
                $detail['ratio_badge'] = '1A → '.$totalLanes.'B';
            }
        }
        $detail['lanes'] = $this->enrichLanesWithLocalLinks($detail['lanes']);

        return [
            'configured' => true,
            'found_device' => true,
            'found_interface' => true,
            'write_safe' => (bool) ($match['write_safe'] ?? false),
            'device' => $nbDev,
            'interface' => $iface,
            'cable' => $detail,
            'portDrift' => $portDrift,
            'portReconciliation' => $portReconciliation,
            'circuit' => $portCircuit,
            'error' => null,
        ];
    }

    private static function formatEndpointSlash(?array $ep): string
    {
        if ($ep === null) {
            return '';
        }
        $dev = (string) ($ep['device']['name'] ?? $ep['device']['display'] ?? $ep['circuit']['cid'] ?? '');
        $port = (string) ($ep['name'] ?? $ep['display'] ?? '');
        if ($dev !== '' && $port !== '' && $dev !== $port) {
            return $dev.' / '.$port;
        }

        return $port !== '' ? $port : $dev;
    }

    /**
     * Normalize Nautobot's 3-tuple trace array `[ [near_end, cable, far_end], ... ]`
     * into structured hop rows (with cable color, type, status, length, and device/port labels)
     * for rendering Nautobot-style visual vertical Cable Trace diagrams.
     *
     * @param array<int, mixed> $rawTrace
     * @return list<array<string,string>>
     */
    public static function normalizeTrace(array $rawTrace): array
    {
        $hops = [];
        foreach ($rawTrace as $segment) {
            if (! is_array($segment) || count($segment) < 3) {
                continue;
            }
            $nearMeta = self::parseTraceEndpoint($segment[0]);
            $isDanglingEnd = $segment[1] === null && $segment[2] === null;
            $farMeta = $isDanglingEnd ? ['device' => '', 'device_id' => '', 'port' => '', 'sub' => ''] : self::parseTraceEndpoint($segment[2]);
            $farBranches = $isDanglingEnd ? [] : self::parseTraceEndpointBranches($segment[2]);
            $cabMeta = $isDanglingEnd
                ? ['id' => '', 'label' => '', 'type' => '', 'color' => '', 'status' => '', 'length' => '']
                : self::parseTraceCable($segment[1]);

            $hops[] = [
                'near' => self::formatTraceEndpoint($segment[0]),
                'cable' => $isDanglingEnd ? '' : self::formatTraceCable($segment[1]),
                'far' => $isDanglingEnd ? '' : self::formatTraceEndpoint($segment[2]),
                'near_device' => $nearMeta['device'],
                'near_device_id' => $nearMeta['device_id'],
                'near_port' => $nearMeta['port'],
                'near_sub' => $nearMeta['sub'],
                'far_device' => $farMeta['device'],
                'far_device_id' => $farMeta['device_id'],
                'far_port' => $farMeta['port'],
                'far_sub' => $farMeta['sub'],
                'far_branches' => $farBranches,
                'cable_id' => $cabMeta['id'],
                'cable_label' => $cabMeta['label'],
                'cable_label_a' => $cabMeta['label_a'] ?? $cabMeta['label'],
                'cable_label_b' => $cabMeta['label_b'] ?? $cabMeta['label'],
                'cable_has_distinct_labels' => ! empty($cabMeta['has_distinct_labels']),
                'cable_type' => $cabMeta['type'],
                'cable_color' => $cabMeta['color'],
                'cable_status' => $cabMeta['status'],
                'cable_length' => $cabMeta['length'],
                'incomplete' => $isDanglingEnd ? '1' : '',
            ];
        }

        return $hops;
    }

    /**
     * Load fleet-level Nautobot overview metrics for Overview -> Plugins -> Nautobot.
     *
     * @return array<string, mixed>
     */
    public function fleetOverview(bool $refresh = false, bool $enforcePageBudget = true): array
    {
        if (! $this->client->isConfigured()) {
            return ['configured' => false, 'error' => null];
        }

        $ttl = (int) SettingsStore::get('cache_ttl', 60);
        $cacheKey = self::fleetCacheKey();
        $staleKey = $cacheKey.'.stale';

        $existingCached = null;
        if ($ttl > 0 && class_exists(Cache::class)) {
            try {
                $cached = Cache::get($cacheKey);
                if (is_array($cached) && self::cachedMatchesBaseUrl($cached, $this->client->baseUrl())) {
                    $existingCached = $cached;
                    if (! $refresh) {
                        return $cached;
                    }
                }
            } catch (Throwable) {
            }
        }

        $prevDeadline = $this->client->getDeadline();
        if ($enforcePageBudget) {
            $deadline = microtime(true) + 15.0;
            $this->client->setDeadline($prevDeadline !== null ? min($prevDeadline, $deadline) : $deadline);
        }
        try {
            $data = $this->loadFleetUncached($enforcePageBudget);
        } finally {
            if ($enforcePageBudget) {
                $this->client->setDeadline($prevDeadline);
            }
        }
        if (empty($data['connected']) && class_exists(Cache::class)) {
            try {
                $stale = Cache::get($staleKey);
                if (is_array($stale) && ! empty($stale['connected']) && self::cachedMatchesBaseUrl($stale, $this->client->baseUrl())) {
                    $stale['stale'] = true;
                    $stale['stale_reason'] = (string) ($data['error_label'] ?? 'API unavailable').': '.($data['error'] ?? 'Connection failed');

                    return $stale;
                }
            } catch (Throwable) {
            }

            return $data;
        }

        $isPartial = ! empty($data['partial']);
        $hasCompleteCached = is_array($existingCached) && ! empty($existingCached['connected']) && empty($existingCached['partial']);
        if ($isPartial && $hasCompleteCached) {
            $reasons = is_array($data['partialReasons'] ?? null)
                ? array_values(array_filter(array_map('strval', $data['partialReasons'])))
                : [];
            $detail = $reasons !== []
                ? implode('; ', $reasons)
                : (! empty($data['timedOut']) ? 'time limit reached' : 'one or more datasets incomplete');
            $existingCached['stale'] = true;
            $existingCached['stale_partial'] = true;
            $existingCached['stale_reason'] = 'Live refresh incomplete ('.$detail.'); showing previous complete snapshot.';

            return $existingCached;
        }

        if ($ttl > 0 && class_exists(Cache::class)) {
            try {
                $storeTtl = $isPartial ? min($ttl, 30) : $ttl;
                Cache::put($cacheKey, $data, $storeTtl);
                if (! empty($data['connected']) && ! $isPartial) {
                    Cache::put($staleKey, $data, max(3600, $ttl * 10));
                }
            } catch (Throwable) {
            }
        }

        return $data;
    }

    /** @return array<string, mixed> */
    private function loadDeviceUncached(object $lnmsDevice): array
    {
        $match = $this->matcher->find($lnmsDevice);
        if ($match['error'] !== null) {
            return [
                'configured' => true,
                'found' => false,
                'error' => $match['error'],
                'error_type' => $match['error_type'] ?? 'api_error',
                'error_label' => NautobotClient::errorTypeLabel((string) ($match['error_type'] ?? 'api_error')),
                'baseUrl' => $this->client->baseUrl(),
            ];
        }
        if ($match['device'] === null) {
            $isPlainNotFound = empty($match['ambiguous'])
                && empty($match['broken_binding'])
                && (($match['error_type'] ?? 'not_found') === 'not_found');
            $candidates = is_array($match['candidates'] ?? null) ? $match['candidates'] : [];
            if ($isPlainNotFound) {
                $candidates = $this->findUnmatchedCandidates($lnmsDevice, 10);
            }

            return [
                'configured' => true,
                'found' => false,
                'ambiguous' => ! empty($match['ambiguous']),
                'broken_binding' => ! empty($match['broken_binding']),
                'broken_uuid' => $match['broken_uuid'] ?? null,
                'binding_state' => (string) ($match['binding_state'] ?? 'missing_binding'),
                'candidates' => $candidates,
                'confidence' => $match['confidence'] ?? 'none',
                'confidence_reason' => $match['confidence_reason'] ?? '',
                'write_safe' => false,
                'pinned' => ! empty($match['pinned']),
                'error' => null,
                'baseUrl' => $this->client->baseUrl(),
            ];
        }

        $baseUrl = $this->client->baseUrl();
        $nb = DeviceMatcher::normalizeDevice($match['device'], $baseUrl);
        $deviceUuid = $nb['id'];

        $useGraphql = (bool) SettingsStore::get('use_graphql', false);
        $gqlBundle = $useGraphql ? $this->fetchDeviceBundleViaGraphQl($deviceUuid, $baseUrl) : null;

        $enablePowerConsole = (bool) SettingsStore::get('enable_power_console', true);
        $enableContacts = (bool) SettingsStore::get('enable_contacts', true);
        $enableRackPhotos = (bool) SettingsStore::get('enable_rack_photos', true);
        $enableNotesChanges = (bool) SettingsStore::get('enable_notes_changes', true);
        $enableVpn = (bool) SettingsStore::get('enable_vpn', false);
        $enableJobs = (bool) SettingsStore::get('enable_jobs', true);
        $enableSoftwareImages = (bool) SettingsStore::get('enable_software_images', true);
        $enableApprovals = (bool) SettingsStore::get('enable_approvals', true);
        $enableConfigContext = (bool) SettingsStore::get('enable_config_context', true);

        if ($enablePowerConsole) {
            if ($gqlBundle !== null) {
                $consoleRes = ['items' => $gqlBundle['consolePorts'], 'state' => 'ok'];
                $powerRes = ['items' => $gqlBundle['powerPorts'], 'state' => 'ok'];
            } else {
                $consoleRes = $this->fetchConsolePortsWithState($deviceUuid);
                $powerRes = $this->fetchPowerPortsWithState($deviceUuid);
            }
        } else {
            $consoleRes = ['items' => [], 'state' => 'ok'];
            $powerRes = ['items' => [], 'state' => 'ok'];
        }
        $consolePorts = $consoleRes['items'];
        $consolePortsState = $consoleRes['state'];
        $powerPorts = $powerRes['items'];
        $powerPortsState = $powerRes['state'];
        $contactsMeta = $enableContacts ? $this->fetchContactsWithMeta($nb) : ['items' => [], 'complete' => true, 'state' => 'ok'];
        $contacts = $contactsMeta['items'];
        $contactsIncomplete = ! $contactsMeta['complete'];
        $contactsState = (string) ($contactsMeta['state'] ?? 'ok');
        $imagesMeta = $enableRackPhotos ? $this->fetchImagesWithMeta($nb) : ['items' => [], 'complete' => true, 'state' => 'ok'];
        $images = $imagesMeta['items'];
        $imagesIncomplete = ! $imagesMeta['complete'];
        $imagesState = (string) ($imagesMeta['state'] ?? 'ok');
        $rackElevation = $enableRackPhotos ? $this->fetchRackElevation($nb, $baseUrl) : null;
        $notesAndChanges = $enableNotesChanges ? $this->fetchNotesAndChanges($deviceUuid) : ['notes' => [], 'changes' => [], 'notes_state' => 'ok', 'changes_state' => 'ok'];
        $notesState = (string) ($notesAndChanges['notes_state'] ?? 'ok');
        $changesState = (string) ($notesAndChanges['changes_state'] ?? 'ok');
        $vcRes = $this->fetchVirtualChassisPeersWithState($nb, $baseUrl);
        $vcPeers = $vcRes['items'];
        $vcPeersState = $vcRes['state'];
        $vpnTunnels = $enableVpn ? $this->fetchVpnTunnels($deviceUuid, $baseUrl) : ['enabled' => false, 'available' => false, 'state' => 'ok', 'items' => []];
        $jobHistory = $enableJobs ? $this->fetchDeviceJobResults($nb, $baseUrl) : ['enabled' => false, 'state' => 'ok', 'items' => []];
        $software = $enableSoftwareImages ? $this->fetchSoftwareAndImages($nb, $baseUrl) : ['enabled' => false, 'status' => 'unknown', 'preferred_version' => '', 'validated_list' => [], 'image_files' => []];
        $approvals = $enableApprovals ? $this->fetchPendingApprovals($deviceUuid, $baseUrl) : [];
        $contextInfo = $enableConfigContext ? $this->fetchContextAndGroups($deviceUuid, $baseUrl) : ['enabled' => false, 'dynamic_groups' => [], 'config_context' => null];
        $lnmsDeviceId = (int) ($lnmsDevice->device_id ?? 0);
        $circuits = SettingsStore::get('enable_circuits', true) ? $this->fetchCircuits($deviceUuid, $baseUrl) : ['enabled' => false, 'items' => [], 'maintenances' => []];
        if (! empty($circuits['items']) && $lnmsDeviceId > 0) {
            foreach ($circuits['items'] as &$cItem) {
                $pId = self::lookupLocalPortId($lnmsDeviceId, (string) ($cItem['interface'] ?? ''));
                $cItem['local_port_url'] = $pId !== null ? '/device/device='.$lnmsDeviceId.'/tab=port/port='.$pId.'/' : '';
            }
            unset($cItem);
        }
        if (SettingsStore::get('enable_cables', true)) {
            if ($gqlBundle !== null) {
                // Enrich GraphQL cables whose connected_endpoint is null (Nautobot 3 circuit terminations) from already-fetched circuits.
                $circuitByIf = [];
                foreach ($circuits['items'] ?? [] as $ci) {
                    $ifKey = strtolower((string) ($ci['interface'] ?? ''));
                    if ($ifKey !== '' && ! empty($ci['cid'])) {
                        $side = trim((string) ($ci['term_side'] ?? ''));
                        $circuitByIf[$ifKey] = $ci['cid'].($side !== '' ? ' ('.$side.')' : '');
                    }
                }
                $gqlCables = $gqlBundle['cables'];
                foreach ($gqlCables as &$gcItem) {
                    if (($gcItem['remote'] ?? '') === '') {
                        $k = strtolower((string) ($gcItem['name'] ?? ''));
                        if (isset($circuitByIf[$k])) {
                            $gcItem['remote'] = $circuitByIf[$k];
                        }
                    }
                }
                unset($gcItem);
                $cables = ['enabled' => true, 'complete' => true, 'items' => $this->enrichCablesWithLocalLinks($gqlCables, $lnmsDeviceId)];
            } else {
                $restCables = $this->fetchCabledInterfaces($deviceUuid, $baseUrl);
                $restCables['items'] = $this->enrichCablesWithLocalLinks($restCables['items'], $lnmsDeviceId);
                $cables = $restCables;
            }
        } else {
            $cables = ['enabled' => false, 'items' => []];
        }
        $goldenConfig = SettingsStore::get('enable_golden_config', true) ? $this->fetchGoldenConfig($deviceUuid, $baseUrl) : ['enabled' => false, 'installed' => false, 'items' => []];
        $lifecycle = SettingsStore::get('enable_lifecycle', true) ? $this->fetchLifecycle($nb, $baseUrl) : ['enabled' => false, 'installed' => false, 'hardware' => [], 'contracts' => [], 'cves' => []];
        $drift = DeviceMatcher::detectDrift($nb, $lnmsDevice);
        $lnmsStackInfo = count($vcPeers) > 0 ? self::loadLibreNmsStackMemberInfo($lnmsDeviceId) : ['serials' => [], 'uncertain' => []];
        $vcReconciliation = count($vcPeers) > 0
            ? self::reconcileVirtualChassisSerials($vcPeers, $lnmsStackInfo['serials'], $lnmsStackInfo['uncertain'])
            : ['members' => [], 'has_drift' => false, 'replacement_count' => 0, 'unavailable_count' => 0];

        $remainingBudget = $this->client->remainingBudgetSeconds();
        $partial = ($remainingBudget !== null && $remainingBudget <= 0.1)
            || $consolePortsState === 'failed'
            || $powerPortsState === 'failed'
            || $contactsState === 'failed'
            || $imagesState === 'failed'
            || $notesState === 'failed'
            || $changesState === 'failed'
            || $vcPeersState === 'failed'
            || ($vpnTunnels['state'] ?? 'ok') === 'failed'
            || ($jobHistory['state'] ?? 'ok') === 'failed'
            || ($goldenConfig['state'] ?? 'ok') === 'failed'
            || ($lifecycle['state'] ?? 'ok') === 'failed'
            || ! empty($cables['error'])
            || (array_key_exists('complete', $cables) && empty($cables['complete']))
            || (array_key_exists('complete', $circuits) && empty($circuits['complete']));

        return [
            'configured' => true,
            'found' => true,
            'partial' => $partial,
            'error' => null,
            'matchedBy' => $match['matched_by'].($gqlBundle !== null ? ' · GraphQL' : ''),
            'confidence' => $match['confidence'] ?? 'high',
            'confidence_reason' => $match['confidence_reason'] ?? '',
            'binding_state' => (string) ($match['binding_state'] ?? 'missing_binding'),
            'broken_binding' => false,
            'write_safe' => (bool) ($match['write_safe'] ?? false),
            'pinned' => (bool) ($match['pinned'] ?? false),
            'ambiguous' => false,
            'candidates' => [],
            'baseUrl' => $baseUrl,
            'device' => $nb,
            'consolePorts' => $consolePorts,
            'consolePorts_state' => $consolePortsState,
            'powerPorts' => $powerPorts,
            'powerPorts_state' => $powerPortsState,
            'contacts' => $contacts,
            'contactsIncomplete' => $contactsIncomplete,
            'contacts_state' => $contactsState,
            'images' => $images,
            'imagesIncomplete' => $imagesIncomplete,
            'images_state' => $imagesState,
            'rackElevation' => $rackElevation,
            'notes' => $notesAndChanges['notes'],
            'notes_state' => $notesState,
            'changes' => $notesAndChanges['changes'],
            'changes_state' => $changesState,
            'vcPeers' => $vcPeers,
            'vcPeers_state' => $vcPeersState,
            'vcReconciliation' => $vcReconciliation,
            'vpnTunnels' => $vpnTunnels,
            'jobHistory' => $jobHistory,
            'software' => $software,
            'approvals' => $approvals,
            'contextInfo' => $contextInfo,
            'allowedJobs' => self::allowedJobs(),
            'circuits' => $circuits,
            'cables' => $cables,
            'supportsCableReconcile' => self::versionSupportsCableTerminationUpdate($this->client->detectVersion()),
            'lldpAudit' => ! empty($cables['enabled']) ? $this->buildLldpCableAudit($lnmsDevice, $cables['items']) : ['enabled' => false, 'matched' => 0, 'undocumented' => [], 'mismatches' => [], 'history' => []],
            'hardwareReplacement' => self::detectHardwareReplacement($nb, $lnmsDevice, $vcPeers, $vcReconciliation),
            'resilienceChecks' => self::evaluateDeviceResilience($cables['items'] ?? [], $powerPorts, $lnmsDevice),
            'device360Links' => self::buildDevice360Links($lnmsDevice, $nb),
            'goldenConfig' => $goldenConfig,
            'lifecycle' => $lifecycle,
            'drift' => $drift,
            'fetchedAt' => gmdate('Y-m-d H:i:s').' UTC',
        ];
    }

    /**
     * Fetch console ports, power ports, and cabled interfaces in a single Nautobot GraphQL request.
     * Supports both Nautobot 3.x (omits removed FrontPortType/RearPortType union members) and 2.x,
     * returning null on error so the caller seamlessly falls back to REST.
     *
     * @return array{consolePorts:list<array<string,string>>,powerPorts:list<array<string,string>>,cables:list<array<string,string>>}|null
     */
    private function fetchDeviceBundleViaGraphQl(string $deviceUuid, string $baseUrl): ?array
    {
        $queryV3 = <<<'GQL'
query ($id: ID!) {
  device(id: $id) {
    console_ports {
      name
      cable { label }
      connected_endpoint {
        ... on ConsoleServerPortType { name device { name } }
        ... on ConsolePortType { name device { name } }
      }
    }
    power_ports {
      name
      allocated_draw
      maximum_draw
      cable { label }
      connected_endpoint {
        ... on PowerOutletType { name device { name } }
        ... on PowerFeedType { name power_panel { name } }
      }
    }
    interfaces {
      id
      name
      description
      cable { id label type color length length_unit _custom_field_data }
      connected_endpoint {
        ... on InterfaceType { name device { id name } }
        ... on CircuitTerminationType { term_side circuit { cid } }
      }
    }
  }
}
GQL;
        $res = $this->client->graphql($queryV3, ['id' => $deviceUuid]);
        if (! $res['ok'] || ! is_array($res['data']['device'] ?? null)) {
            $queryV2 = <<<'GQL'
query ($id: ID!) {
  device(id: $id) {
    console_ports {
      name
      cable { label }
      connected_endpoint {
        ... on ConsoleServerPortType { name device { name } }
        ... on ConsolePortType { name device { name } }
      }
    }
    power_ports {
      name
      allocated_draw
      maximum_draw
      cable { label }
      connected_endpoint {
        ... on PowerOutletType { name device { name } }
        ... on PowerFeedType { name power_panel { name } }
      }
    }
    interfaces {
      id
      name
      description
      cable { id label type color length length_unit _custom_field_data }
      connected_endpoint {
        ... on InterfaceType { name device { id name } }
        ... on FrontPortType { name device { id name } }
        ... on RearPortType { name device { id name } }
        ... on CircuitTerminationType { term_side circuit { cid } }
      }
    }
  }
}
GQL;
            $res = $this->client->graphql($queryV2, ['id' => $deviceUuid]);
        }

        if (! $res['ok'] || ! is_array($res['data']['device'] ?? null)) {
            return null;
        }

        return self::normalizeGraphQlDeviceBundle($res['data']['device'], $baseUrl);
    }

    /**
     * Normalize a Nautobot GraphQL `device` node into consolePorts, powerPorts, and cabled interfaces.
     *
     * @param array<string, mixed> $gqlDev
     * @return array{consolePorts:list<array<string,string>>,powerPorts:list<array<string,string>>,cables:list<array<string,string>>}
     */
    public static function normalizeGraphQlDeviceBundle(array $gqlDev, string $baseUrl): array
    {
        $consolePorts = [];
        foreach (is_array($gqlDev['console_ports'] ?? null) ? $gqlDev['console_ports'] : [] as $cp) {
            if (! is_array($cp)) {
                continue;
            }
            $ep = is_array($cp['connected_endpoint'] ?? null) ? $cp['connected_endpoint'] : null;
            $dev = (string) ($ep['device']['name'] ?? '');
            $port = (string) ($ep['name'] ?? '');
            $consolePorts[] = [
                'name' => (string) ($cp['name'] ?? ''),
                'peer' => trim($dev !== '' ? $dev.' : '.$port : $port),
                'cable' => (string) ($cp['cable']['label'] ?? ''),
            ];
        }

        $powerPorts = [];
        foreach (is_array($gqlDev['power_ports'] ?? null) ? $gqlDev['power_ports'] : [] as $pp) {
            if (! is_array($pp)) {
                continue;
            }
            $ep = is_array($pp['connected_endpoint'] ?? null) ? $pp['connected_endpoint'] : null;
            $dev = (string) ($ep['device']['name'] ?? $ep['power_panel']['name'] ?? '');
            $port = (string) ($ep['name'] ?? '');
            $draw = ! empty($pp['allocated_draw']) ? $pp['allocated_draw'].'W' : (! empty($pp['maximum_draw']) ? 'max '.$pp['maximum_draw'].'W' : '');
            $powerPorts[] = [
                'name' => (string) ($pp['name'] ?? ''),
                'peer' => trim($dev !== '' ? $dev.' : '.$port : $port),
                'cable' => (string) ($pp['cable']['label'] ?? ''),
                'draw' => $draw,
            ];
        }

        $cables = [];
        foreach (is_array($gqlDev['interfaces'] ?? null) ? $gqlDev['interfaces'] : [] as $if) {
            if (! is_array($if) || empty($if['cable']) || ! is_array($if['cable'])) {
                continue;
            }
            $cab = $if['cable'];
            $ep = is_array($if['connected_endpoint'] ?? null) ? $if['connected_endpoint'] : null;
            $remote = '';
            $remoteDeviceId = '';
            if ($ep !== null) {
                $rDev = (string) ($ep['device']['name'] ?? $ep['circuit']['cid'] ?? '');
                $remoteDeviceId = (string) ($ep['device']['id'] ?? '');
                $rPort = (string) ($ep['name'] ?? (isset($ep['term_side']) ? 'Side '.$ep['term_side'] : ''));
                $remote = trim($rDev !== '' ? $rDev.' : '.$rPort : $rPort);
            }
            $len = $cab['length'] ?? null;
            $lenUnit = (string) ($cab['length_unit'] ?? '');
            $cabId = (string) ($cab['id'] ?? '');
            $baseLabel = (string) ($cab['label'] ?? '');
            $cfData = is_array($cab['_custom_field_data'] ?? null)
                ? $cab['_custom_field_data']
                : (is_array($cab['custom_fields'] ?? null) ? $cab['custom_fields'] : []);
            $sideLabels = self::resolveCableSideLabels($baseLabel, $cfData);
            $cables[] = [
                'id' => (string) ($if['id'] ?? ''),
                'name' => (string) ($if['name'] ?? ''),
                'description' => (string) ($if['description'] ?? ''),
                'cable_id' => $cabId,
                'cable_label' => $baseLabel,
                'cable_label_a' => $sideLabels['label_a'],
                'cable_label_b' => $sideLabels['label_b'],
                'cable_has_distinct_labels' => $sideLabels['has_distinct'],
                'cable_type' => (string) ($cab['type'] ?? ''),
                'cable_color' => (string) ($cab['color'] ?? ''),
                'cable_length' => $len !== null && $len !== '' ? trim($len.' '.$lenUnit) : '',
                'cable_url' => $baseUrl !== '' && $cabId !== '' ? $baseUrl.'/dcim/cables/'.$cabId.'/' : '',
                'remote' => $remote,
                'remote_device_id' => $remoteDeviceId,
            ];
        }

        return [
            'consolePorts' => $consolePorts,
            'powerPorts' => $powerPorts,
            'cables' => $cables,
        ];
    }

    /** @return list<array{name:string,peer:string,cable:string}> */
    private function fetchConsolePorts(string $deviceUuid): array
    {
        return $this->fetchConsolePortsWithState($deviceUuid)['items'];
    }

    /** @return array{items:list<array{name:string,peer:string,cable:string}>,state:string} */
    private function fetchConsolePortsWithState(string $deviceUuid): array
    {
        $res = $this->listDeviceEndpoint('/api/dcim/console-ports/', $deviceUuid, 20);
        $state = (string) ($res['state'] ?? ($res['available'] ? 'ok' : NautobotClient::classifyFetchStatus((int) ($res['http_status'] ?? 0))));
        $out = [];
        foreach ($res['items'] as $cp) {
            $peer = is_array($cp['connected_endpoint'] ?? null) ? $cp['connected_endpoint'] : null;
            $peerLabel = '';
            if ($peer !== null) {
                $pDev = (string) ($peer['device']['name'] ?? $peer['device']['display'] ?? '');
                $pName = (string) ($peer['name'] ?? $peer['display'] ?? '');
                $peerLabel = trim($pDev !== '' ? $pDev.' : '.$pName : $pName);
            }
            $out[] = [
                'name' => (string) ($cp['name'] ?? 'console'),
                'peer' => $peerLabel,
                'cable' => (string) ($cp['cable']['label'] ?? $cp['cable']['display'] ?? ''),
            ];
        }

        return ['items' => $out, 'state' => $state];
    }

    /**
     * Fetch Nautobot 3.x VPN Tunnel Endpoints for a device (distinguishes ok/not_installed/no_permission/failed).
     *
     * @return array{enabled:bool,available:bool,state:string,items:list<array<string,string>>}
     */
    private function fetchVpnTunnels(string $deviceUuid, string $baseUrl): array
    {
        $res = $this->listDeviceEndpoint('/api/vpn/vpn-tunnel-endpoints/', $deviceUuid, 50);
        $state = (string) ($res['state'] ?? ($res['available'] ? 'ok' : NautobotClient::classifyFetchStatus((int) ($res['http_status'] ?? 0))));
        if (! $res['available']) {
            return ['enabled' => true, 'available' => false, 'state' => $state, 'items' => []];
        }

        return [
            'enabled' => true,
            'available' => true,
            'state' => 'ok',
            'items' => self::normalizeVpnTunnels($res['items'], $baseUrl),
        ];
    }

    /**
     * Normalize Nautobot 3.x VPN Tunnel Endpoint payloads into display rows.
     *
     * @param list<array<string, mixed>> $endpoints
     * @return list<array<string, string>>
     */
    public static function normalizeVpnTunnels(array $endpoints, string $baseUrl): array
    {
        $items = [];
        foreach ($endpoints as $ep) {
            if (! is_array($ep)) {
                continue;
            }
            $tunnel = is_array($ep['vpn_tunnel'] ?? null) ? $ep['vpn_tunnel'] : [];
            $tunnelId = (string) ($tunnel['id'] ?? '');
            $tunnelName = (string) ($tunnel['name'] ?? $tunnel['display'] ?? $ep['display'] ?? 'VPN Tunnel');
            $encap = self::choiceLabel($tunnel['encapsulation'] ?? null);
            $status = (string) ($tunnel['status']['name'] ?? $tunnel['status']['label'] ?? '');
            $profile = (string) ($ep['vpn_profile']['name'] ?? $tunnel['vpn_profile']['name'] ?? '');
            $srcIface = (string) ($ep['source_interface']['name'] ?? $ep['source_interface']['display'] ?? '');
            $srcIp = (string) ($ep['source_ipaddress']['address'] ?? $ep['source_fqdn'] ?? '');
            $tunIface = (string) ($ep['tunnel_interface']['name'] ?? '');
            $role = (string) ($ep['role']['name'] ?? $tunnel['role']['name'] ?? '');

            $items[] = [
                'id' => $tunnelId,
                'name' => $tunnelName,
                'url' => $baseUrl !== '' && $tunnelId !== '' ? $baseUrl.'/vpn/vpn-tunnels/'.$tunnelId.'/' : '',
                'status' => $status,
                'encapsulation' => $encap,
                'profile' => $profile,
                'source' => trim($srcIface.($srcIp !== '' ? ($srcIface !== '' ? ' · ' : '').$srcIp : '')),
                'tunnel_interface' => $tunIface,
                'role' => $role,
                'description' => (string) ($tunnel['description'] ?? ''),
            ];
        }

        return $items;
    }

    /** @return array{enabled:bool,complete:bool,items:list<array<string,mixed>>,maintenances:list<array<string,mixed>>} */
    private function fetchCircuits(string $deviceUuid, string $baseUrl): array
    {
        // Nautobot 3 does not populate Interface.connected_endpoint for circuit terminations,
        // so resolve the termination from the interface cable instead.
        $ifRes = $this->listInterfaces($deviceUuid);
        $complete = ! empty($ifRes['available']) && empty($ifRes['truncated']);

        $circuits = [];
        $circuitIds = [];
        foreach ($ifRes['items'] as $iface) {
            $termId = $this->findCircuitTerminationId($iface);
            if ($termId === '') {
                continue;
            }

            $tRes = $this->client->get('/api/circuits/circuit-terminations/'.$termId.'/', ['depth' => 2]);
            if (! $tRes['ok'] || ! is_array($tRes['data'])) {
                $complete = false;
                continue;
            }
            $ep = $tRes['data'];
            $circuitObj = is_array($ep['circuit'] ?? null) ? $ep['circuit'] : null;
            $circuitUuid = (string) ($circuitObj['id'] ?? '');
            if ($circuitUuid !== '') {
                $cRes = $this->client->get('/api/circuits/circuits/'.$circuitUuid.'/', ['depth' => 1]);
                if ($cRes['ok'] && is_array($cRes['data'])) {
                    $circuitObj = $cRes['data'];
                }
            }
            if ($circuitObj === null) {
                $complete = false;
                continue;
            }

            $cid = (string) ($circuitObj['cid'] ?? $circuitObj['display'] ?? $circuitUuid);
            $provider = is_array($circuitObj['provider'] ?? null) ? $circuitObj['provider'] : [];
            $portSpeed = (int) ($ep['port_speed'] ?? 0);
            $commitRate = (int) ($circuitObj['commit_rate'] ?? 0);

            if ($circuitUuid !== '') {
                $circuitIds[] = $circuitUuid;
            }

            $circuits[] = [
                'id' => $circuitUuid,
                'cid' => $cid,
                'commit_rate_kbps' => $commitRate,
                'url' => $baseUrl !== '' && $circuitUuid !== '' ? $baseUrl.'/circuits/circuits/'.$circuitUuid.'/' : '',
                'interface' => (string) ($iface['name'] ?? ''),
                'term_side' => (string) ($ep['term_side'] ?? ''),
                'provider' => (string) ($provider['name'] ?? 'Unknown ISP'),
                'provider_account' => (string) ($provider['account'] ?? ''),
                'provider_noc' => trim((string) ($provider['noc_contact'] ?? '')),
                'provider_portal' => trim((string) ($provider['portal_url'] ?? '')),
                'type' => (string) ($circuitObj['circuit_type']['name'] ?? ''),
                'status' => (string) ($circuitObj['status']['name'] ?? $circuitObj['status']['label'] ?? ''),
                'commit_rate' => self::formatKbps($commitRate),
                'port_speed' => self::formatKbps($portSpeed),
                'description' => (string) ($circuitObj['description'] ?? ''),
            ];
        }

        // Optional: Nautobot Circuit Maintenance App.
        // The app registers `/maintenance/` and `/circuitimpact/` (CircuitMaintenance has no `circuits` field).
        $maintenances = [];
        $seenMaint = [];
        $maintComplete = true;
        foreach (array_unique($circuitIds) as $cUuid) {
            $impRes = $this->client->listEndpoint('/api/plugins/circuit-maintenance/circuitimpact/', [
                'circuit' => $cUuid,
                'depth' => 1,
                'limit' => 25,
            ]);
            if (! $impRes['available']) {
                // HTTP 404 means the Circuit Maintenance app is not installed — stop immediately instead of asking per circuit.
                if (($impRes['error_type'] ?? '') === 'not_found') {
                    break;
                }
                $maintComplete = false;
                continue;
            }
            foreach ($impRes['items'] as $imp) {
                $impact = trim((string) ($imp['impact'] ?? ''));
                $mObj = is_array($imp['maintenance'] ?? null) ? $imp['maintenance'] : null;
                $mId = $mObj !== null ? trim((string) ($mObj['id'] ?? '')) : trim((string) ($imp['maintenance'] ?? ''));
                if ($mObj === null && $mId !== '') {
                    $mFetch = $this->client->get('/api/plugins/circuit-maintenance/maintenance/'.rawurlencode($mId).'/');
                    if ($mFetch['ok'] && is_array($mFetch['data'])) {
                        $mObj = $mFetch['data'];
                    }
                }
                if ($mObj === null) {
                    continue;
                }
                if (! self::isCurrentOrFutureCircuitMaintenance($mObj)) {
                    continue;
                }
                $dedupKey = $mId !== '' ? $mId : strtolower(trim((string) ($mObj['name'] ?? '')).'|'.trim((string) ($mObj['start_time'] ?? '')));
                if (isset($seenMaint[$dedupKey])) {
                    continue;
                }
                $seenMaint[$dedupKey] = true;
                $maintenances[] = [
                    'id' => $mId,
                    'name' => (string) ($mObj['name'] ?? ''),
                    'status' => (string) ($mObj['status'] ?? ''),
                    'start_time' => (string) ($mObj['start_time'] ?? ''),
                    'end_time' => (string) ($mObj['end_time'] ?? ''),
                    'description' => (string) ($mObj['description'] ?? ''),
                    'impact' => $impact,
                    'active' => self::isCircuitMaintenanceActive($mObj),
                ];
            }
        }

        return ['enabled' => true, 'complete' => $complete, 'maintenances_complete' => $maintComplete, 'items' => $circuits, 'maintenances' => $maintenances];
    }

    /**
     * Return true only when a circuit maintenance window is currently active.
     * Excludes CANCELLED, COMPLETED, and RE-SCHEDULED. Missing or unreadable start/end times
     * return false except when status is IN-PROCESS.
     *
     * @param array<string, mixed> $m
     */
    public static function isCircuitMaintenanceActive(array $m, ?int $nowTs = null): bool
    {
        $status = strtoupper(trim((string) ($m['status'] ?? '')));
        if (in_array($status, ['CANCELLED', 'CANCELED', 'COMPLETED', 'RE-SCHEDULED', 'RESCHEDULED'], true)) {
            return false;
        }
        $now = $nowTs ?? time();
        $startRaw = trim((string) ($m['start_time'] ?? ''));
        $endRaw = trim((string) ($m['end_time'] ?? ''));
        $startTs = $startRaw !== '' ? strtotime($startRaw) : false;
        $endTs = $endRaw !== '' ? strtotime($endRaw) : false;

        if ($startTs === false || $endTs === false) {
            return in_array($status, ['IN-PROCESS', 'IN PROCESS'], true);
        }

        return $startTs <= $now && $now <= $endTs;
    }

    /**
     * Return true only for current or future circuit maintenances (excluding cancelled, completed, re-scheduled, and past ones).
     *
     * @param array<string, mixed> $m
     */
    public static function isCurrentOrFutureCircuitMaintenance(array $m, ?int $nowTs = null): bool
    {
        $status = strtoupper(trim((string) ($m['status'] ?? '')));
        if (in_array($status, ['CANCELLED', 'CANCELED', 'COMPLETED', 'RE-SCHEDULED', 'RESCHEDULED'], true)) {
            return false;
        }
        $now = $nowTs ?? time();
        $endRaw = trim((string) ($m['end_time'] ?? ''));
        if ($endRaw !== '') {
            $endTs = strtotime($endRaw);
            if ($endTs !== false && $endTs < $now) {
                return false;
            }
        }

        return true;
    }

    /** @return array{enabled:bool,complete:bool,items:list<array<string,mixed>>} */
    private function fetchCabledInterfaces(string $deviceUuid, string $baseUrl): array
    {
        $res = $this->listInterfaces($deviceUuid, 200);
        $complete = ! empty($res['available']) && empty($res['truncated']);

        $items = [];
        foreach ($res['items'] as $iface) {
            $cable = is_array($iface['cable'] ?? null) ? $iface['cable'] : [];
            if ($cable === []) {
                continue;
            }

            $ep = is_array($iface['connected_endpoint'] ?? null) ? $iface['connected_endpoint'] : null;
            $epType = (string) ($iface['connected_endpoint_type'] ?? '');
            $remote = '';
            $remoteDeviceId = '';
            if ($ep !== null) {
                $rDev = (string) ($ep['device']['name'] ?? $ep['device']['display'] ?? $ep['circuit']['cid'] ?? '');
                $remoteDeviceId = (string) ($ep['device']['id'] ?? '');
                if ($rDev === '' && $remoteDeviceId !== '') {
                    $rDev = $this->resolveDeviceNameById($remoteDeviceId);
                }
                $rPort = (string) ($ep['name'] ?? $ep['display'] ?? '');
                $remote = $rDev !== '' && $rPort !== '' && $rDev !== $rPort
                    ? $rDev.' : '.$rPort
                    : ($rPort !== '' ? $rPort : $rDev);
            }
            $remoteType = $epType;
            // Nautobot 3 does not populate connected_endpoint for circuit/patch-panel peers;
            // only resolve via cable termination GET when connected_endpoint is empty (avoids N+1 on switch links).
            if ($remote === '') {
                $peer = $this->resolveCablePeer($cable, (string) ($iface['id'] ?? ''));
                $remote = $peer['label'];
                if ($peer['type'] !== '') {
                    $remoteType = $peer['type'];
                }
            }

            $len = $cable['length'] ?? null;
            $lenUnit = self::choiceLabel($cable['length_unit'] ?? null);
            $cableType = self::choiceLabel($cable['type'] ?? null);

            $baseLabel = (string) ($cable['label'] ?? $cable['display'] ?? '');
            $sideLabels = self::resolveCableSideLabels($baseLabel, is_array($cable['custom_fields'] ?? null) ? $cable['custom_fields'] : []);

            $items[] = [
                'id' => (string) ($iface['id'] ?? ''),
                'name' => (string) ($iface['name'] ?? ''),
                'type' => self::choiceLabel($iface['type'] ?? null),
                'description' => (string) ($iface['description'] ?? ''),
                'cable_id' => (string) ($cable['id'] ?? ''),
                'cable_label' => $baseLabel,
                'cable_label_a' => $sideLabels['label_a'],
                'cable_label_b' => $sideLabels['label_b'],
                'cable_has_distinct_labels' => $sideLabels['has_distinct'],
                'cable_type' => $cableType,
                'cable_color' => (string) ($cable['color'] ?? ''),
                'cable_length' => $len !== null && $len !== '' ? trim($len.' '.$lenUnit) : '',
                'cable_status' => (string) ($cable['status']['name'] ?? $cable['status']['label'] ?? ''),
                'remote' => $remote,
                'remote_device_id' => $remoteDeviceId,
                'remote_type' => $remoteType,
                'cable_url' => $baseUrl !== '' && ! empty($cable['id']) ? $baseUrl.'/dcim/cables/'.$cable['id'].'/' : '',
            ];
        }

        return ['enabled' => true, 'complete' => $complete, 'items' => $items];
    }

    /** @return array{type:string,id:string,label:string} */
    private function resolveCablePeer(array $cable, string $localId): array
    {
        foreach (['a', 'b'] as $side) {
            $type = (string) ($cable['termination_'.$side.'_type'] ?? '');
            $id = (string) ($cable['termination_'.$side.'_id'] ?? ($cable['termination_'.$side]['id'] ?? ''));
            if ($id === '' || $id === $localId) {
                continue;
            }

            return ['type' => $type, 'id' => $id, 'label' => $this->fetchTerminationLabel($type, $id)];
        }

        return ['type' => '', 'id' => '', 'label' => ''];
    }

    /** @return array<string, mixed>|null */
    private function fetchTerminationObject(string $type, string $id): ?array
    {
        $paths = [
            'dcim.interface' => 'dcim/interfaces',
            'dcim.frontport' => 'dcim/front-ports',
            'dcim.rearport' => 'dcim/rear-ports',
            'dcim.consoleport' => 'dcim/console-ports',
            'dcim.consoleserverport' => 'dcim/console-server-ports',
            'dcim.powerport' => 'dcim/power-ports',
            'dcim.poweroutlet' => 'dcim/power-outlets',
            'dcim.powerfeed' => 'dcim/power-feeds',
            'circuits.circuittermination' => 'circuits/circuit-terminations',
        ];
        $path = $paths[strtolower($type)] ?? null;
        if ($path === null) {
            return null;
        }
        $res = $this->client->get('/api/'.$path.'/'.$id.'/', ['depth' => 1]);

        return ($res['ok'] && is_array($res['data'])) ? $res['data'] : null;
    }

    private function fetchTerminationLabel(string $type, string $id): string
    {
        $paths = [
            'dcim.interface' => 'dcim/interfaces',
            'dcim.frontport' => 'dcim/front-ports',
            'dcim.rearport' => 'dcim/rear-ports',
            'dcim.consoleport' => 'dcim/console-ports',
            'dcim.consoleserverport' => 'dcim/console-server-ports',
            'dcim.powerport' => 'dcim/power-ports',
            'dcim.poweroutlet' => 'dcim/power-outlets',
            'dcim.powerfeed' => 'dcim/power-feeds',
            'circuits.circuittermination' => 'circuits/circuit-terminations',
        ];
        $path = $paths[strtolower($type)] ?? null;
        if ($path === null) {
            return '';
        }

        $res = $this->client->get('/api/'.$path.'/'.$id.'/', ['depth' => 1]);
        if (! $res['ok'] || ! is_array($res['data'])) {
            return '';
        }
        $data = $res['data'];
        if (! empty($data['circuit']['cid'])) {
            $side = trim((string) ($data['term_side'] ?? ''));

            return trim((string) $data['circuit']['cid'].($side !== '' ? ' ('.$side.')' : ''));
        }

        $dev = (string) ($data['device']['name'] ?? $data['device']['display'] ?? '');
        $port = (string) ($data['name'] ?? $data['display'] ?? '');
        if ($dev !== '' && $port !== '' && $dev !== $port) {
            return $dev.' : '.$port;
        }

        return $port !== '' ? $port : $dev;
    }

    private function findCircuitTerminationId(array $iface): string
    {
        $cable = is_array($iface['cable'] ?? null) ? $iface['cable'] : [];
        foreach (['a', 'b'] as $side) {
            $type = strtolower((string) ($cable['termination_'.$side.'_type'] ?? ''));
            $id = (string) ($cable['termination_'.$side.'_id'] ?? ($cable['termination_'.$side]['id'] ?? ''));
            if ($id !== '' && str_contains($type, 'circuit')) {
                return $id;
            }
        }

        // Nautobot 2 compatibility.
        $epType = strtolower((string) ($iface['connected_endpoint_type'] ?? ''));
        $ep = is_array($iface['connected_endpoint'] ?? null) ? $iface['connected_endpoint'] : null;
        if ($ep !== null && str_contains($epType, 'circuit')) {
            return (string) ($ep['id'] ?? '');
        }

        return '';
    }

    /** @return array{available:bool,items:list<array<string,mixed>>,count:int,truncated?:bool,error:string|null} */
    private function listInterfaces(string $deviceUuid, int $limit = 200): array
    {
        $pageSize = max(50, min(250, $limit));
        $m2m = $this->client->adapter()->m2mQueryParams();
        $res = $this->client->listAll('/api/dcim/interfaces/', array_merge([
            'device' => $deviceUuid,
            'depth' => 1,
            'limit' => $pageSize,
        ], $m2m), 10, 2000);
        if (! $res['available']) {
            $res = $this->client->listAll('/api/dcim/interfaces/', array_merge([
                'device_id' => $deviceUuid,
                'depth' => 1,
                'limit' => $pageSize,
            ], $m2m), 10, 2000);
        }

        return $res;
    }

    /** @return array{available:bool,items:list<array<string,mixed>>,count:int,error:string|null,state?:string,http_status?:int} */
    private function listDeviceEndpoint(string $path, string $deviceUuid, int $limit = 20): array
    {
        $res = $this->client->listEndpoint($path, [
            'device' => $deviceUuid,
            'depth' => 1,
            'limit' => $limit,
        ]);
        if (! $res['available'] && (int) ($res['http_status'] ?? 0) === 400) {
            $res = $this->client->listEndpoint($path, [
                'device_id' => $deviceUuid,
                'depth' => 1,
                'limit' => $limit,
            ]);
        }

        return $res;
    }

    /** @return array{enabled:bool,installed:bool,state:string,truncated:bool,compliant:bool|null,summary:array{total:int,compliant:int,non_compliant:int},items:list<array<string,mixed>>,ui_url:string,error?:string|null} */
    private function fetchGoldenConfig(string $deviceUuid, string $baseUrl): array
    {
        $apps = $this->client->installedApps();
        if ($apps !== null && ! in_array('nautobot_golden_config', array_map('strtolower', $apps), true)) {
            return [
                'enabled' => true,
                'installed' => false,
                'state' => 'not_installed',
                'truncated' => false,
                'compliant' => null,
                'summary' => ['total' => 0, 'compliant' => 0, 'non_compliant' => 0],
                'items' => [],
                'ui_url' => '',
            ];
        }

        $res = $this->client->listAll('/api/plugins/golden-config/config-compliance/', [
            'device' => $deviceUuid,
            'depth' => 1,
            'limit' => 100,
        ]);
        if (! $res['available'] && (int) ($res['http_status'] ?? 0) === 400) {
            $res = $this->client->listAll('/api/plugins/golden-config/config-compliance/', [
                'device_id' => $deviceUuid,
                'depth' => 1,
                'limit' => 100,
            ]);
        }

        $state = (string) ($res['state'] ?? ($res['available'] ? 'ok' : NautobotClient::classifyFetchStatus((int) ($res['http_status'] ?? 0), 'nautobot_golden_config', $apps)));
        if (! $res['available']) {
            return [
                'enabled' => true,
                'installed' => $state !== 'not_installed',
                'state' => $state,
                'truncated' => false,
                'compliant' => null,
                'summary' => ['total' => 0, 'compliant' => 0, 'non_compliant' => 0],
                'items' => [],
                'ui_url' => '',
                'error' => $res['error'] ?? null,
            ];
        }

        $items = [];
        $okCount = 0;
        $failCount = 0;
        foreach ($res['items'] as $row) {
            $isCompliant = (bool) ($row['compliance'] ?? false);
            if ($isCompliant) {
                $okCount++;
            } else {
                $failCount++;
            }
            $items[] = [
                'feature' => (string) ($row['rule']['feature']['name'] ?? $row['rule']['display'] ?? 'Rule'),
                'rule' => (string) ($row['rule']['name'] ?? ''),
                'compliant' => $isCompliant,
                'missing' => (string) ($row['missing'] ?? ''),
                'extra' => (string) ($row['extra'] ?? ''),
                'actual' => (string) ($row['actual'] ?? ''),
                'intended' => (string) ($row['intended'] ?? ''),
                'updated' => (string) ($row['last_updated'] ?? $row['created'] ?? ''),
            ];
        }

        $total = count($items);
        $truncated = ! empty($res['truncated']);
        $finalState = ($truncated || $state !== 'ok') ? 'failed' : 'ok';
        // Only mark Compliant when the full compliance list was fetched without errors/truncation.
        $compliant = ($finalState === 'ok' && $total > 0) ? ($failCount === 0) : null;

        return [
            'enabled' => true,
            'installed' => true,
            'state' => $finalState,
            'truncated' => $truncated,
            'compliant' => $compliant,
            'summary' => ['total' => $total, 'compliant' => $okCount, 'non_compliant' => $failCount],
            'items' => $items,
            'ui_url' => $baseUrl !== '' ? $baseUrl.'/plugins/golden-config/config-compliance/overview/?device_id='.$deviceUuid : '',
            'error' => $res['error'] ?? null,
        ];
    }

    /**
     * Fetch Validated / Preferred Software (DLM) and Software Image Files (DCIM) for switch firmware management.
     *
     * @param array<string, mixed> $nbDevice
     * @return array<string, mixed>
     */
    private function fetchSoftwareAndImages(array $nbDevice, string $baseUrl): array
    {
        $validatedRaw = [];
        $dtId = (string) ($nbDevice['device_type_id'] ?? '');
        if ($dtId !== '') {
            $m2m = $this->client->adapter()->m2mQueryParams();
            $vRes = $this->client->listEndpoint('/api/plugins/nautobot-device-lifecycle-mgmt/validated-software/', array_merge([
                'device_types' => $dtId,
                'depth' => 1,
                'limit' => 20,
            ], $m2m));
            if (! $vRes['available']) {
                $vRes = $this->client->listEndpoint('/api/plugins/nautobot-device-lifecycle-mgmt/validated-software/', array_merge([
                    'device_type' => $dtId,
                    'depth' => 1,
                    'limit' => 20,
                ], $m2m));
            }
            if ($vRes['available']) {
                $validatedRaw = $vRes['items'];
            }
        }

        $eval = self::evaluateSoftwareStatus(
            (string) ($nbDevice['software_version'] ?? ''),
            (string) ($nbDevice['software_version_id'] ?? ''),
            $validatedRaw
        );

        // Fetch Software Image Files for current and/or preferred upgrade software version.
        $swIds = array_values(array_unique(array_filter([
            (string) ($nbDevice['software_version_id'] ?? ''),
            (string) ($eval['preferred_version_id'] ?? ''),
        ])));
        $rawImages = [];
        foreach ($swIds as $swId) {
            $imgRes = $this->client->listEndpoint('/api/dcim/software-image-files/', [
                'software_version' => $swId,
                'depth' => 1,
                'limit' => 15,
            ]);
            if ($imgRes['available']) {
                foreach ($imgRes['items'] as $img) {
                    $rawImages[] = $img;
                }
            }
        }

        return [
            'enabled' => true,
            'status' => $eval['status'],
            'preferred_version' => $eval['preferred_version'],
            'validated_list' => $eval['validated_list'],
            'image_files' => self::normalizeSoftwareImages($rawImages, $baseUrl),
        ];
    }

    /**
     * Evaluate whether a device's current software version is Validated / Preferred or has an upgrade available.
     *
     * @param list<array<string, mixed>> $validatedRaw
     * @return array{status:string,preferred_version:string,preferred_version_id:string,validated_list:list<array<string,mixed>>}
     */
    public static function evaluateSoftwareStatus(string $currentVersion, string $currentVersionId, array $validatedRaw): array
    {
        $list = [];
        $isCurrentValid = false;
        $preferredVersion = '';
        $preferredVersionId = '';

        foreach ($validatedRaw as $vs) {
            if (! is_array($vs)) {
                continue;
            }
            $sw = is_array($vs['software'] ?? null) ? $vs['software'] : [];
            $ver = (string) ($sw['version'] ?? $sw['display'] ?? '');
            $verId = (string) ($sw['id'] ?? '');
            $preferred = ! empty($vs['preferred']);
            $valid = array_key_exists('valid', $vs) ? (bool) $vs['valid'] : ! self::isDatePast((string) ($vs['end'] ?? ''));

            if ($valid && (($currentVersionId !== '' && $verId === $currentVersionId)
                || ($currentVersion !== '' && strcasecmp($ver, $currentVersion) === 0))) {
                $isCurrentValid = true;
            }
            if ($valid && $preferred && $preferredVersion === '') {
                $preferredVersion = $ver;
                $preferredVersionId = $verId;
            }

            $list[] = [
                'version' => $ver,
                'preferred' => $preferred,
                'valid' => $valid,
                'start' => (string) ($vs['start'] ?? ''),
                'end' => (string) ($vs['end'] ?? ''),
            ];
        }

        $status = 'unknown';
        if ($isCurrentValid) {
            $status = ($preferredVersion !== '' && strcasecmp($preferredVersion, $currentVersion) !== 0)
                ? 'upgrade_available'
                : 'validated';
        } elseif ($preferredVersion !== '' && $currentVersion !== '') {
            $status = 'upgrade_available';
        } elseif (count($list) > 0 && $currentVersion !== '') {
            $status = 'unvalidated';
        }

        return [
            'status' => $status,
            'preferred_version' => $preferredVersion,
            'preferred_version_id' => $preferredVersionId,
            'validated_list' => $list,
        ];
    }

    /**
     * Normalize Nautobot DCIM Software Image Files for display.
     *
     * @param list<array<string, mixed>> $rawImages
     * @return list<array<string, mixed>>
     */
    public static function normalizeSoftwareImages(array $rawImages, string $baseUrl): array
    {
        $seen = [];
        $out = [];
        foreach ($rawImages as $img) {
            if (! is_array($img)) {
                continue;
            }
            $id = (string) ($img['id'] ?? '');
            $fname = (string) ($img['image_file_name'] ?? $img['display'] ?? '');
            if ($fname === '' || isset($seen[$fname])) {
                continue;
            }
            $seen[$fname] = true;
            $bytes = isset($img['image_file_size']) && is_numeric($img['image_file_size']) ? (int) $img['image_file_size'] : 0;
            $sizeStr = $bytes > 0 ? round($bytes / 1048576, 1).' MB' : '';
            $algo = (string) ($img['hashing_algorithm'] ?? '');
            $hash = (string) ($img['image_file_checksum'] ?? '');

            $out[] = [
                'name' => $fname,
                'version' => (string) ($img['software_version']['version'] ?? $img['software_version']['display'] ?? ''),
                'size' => $sizeStr,
                'checksum' => $hash !== '' ? trim(($algo !== '' ? strtoupper($algo).': ' : '').$hash) : '',
                'download_url' => (string) ($img['download_url'] ?? ''),
                'default_image' => ! empty($img['default_image']),
                'ui_url' => $baseUrl !== '' && $id !== '' ? $baseUrl.'/dcim/software-image-files/'.$id.'/' : '',
            ];
        }

        return $out;
    }

    /**
     * Build (or refresh) the shared dynamic group membership map across all pages.
     * Intended to run from `nautobot:sync-cache` outside the per-device 15s page budget.
     * Preserves the last complete map if a refresh fails or is truncated.
     *
     * @return array{ok:bool,complete:bool,groups:int,error:string|null}
     */
    public function buildDynamicGroupsCache(?string $baseUrl = null): array
    {
        $url = rtrim($baseUrl ?? $this->client->baseUrl(), '/');
        if ($url === '') {
            return ['ok' => false, 'complete' => false, 'groups' => 0, 'error' => 'Nautobot URL is not configured.'];
        }
        $cacheKey = 'nautobot.dynamic_groups.members.'.sha1($url);
        $existing = null;
        if (class_exists(Cache::class)) {
            try {
                $c = Cache::get($cacheKey);
                if (is_array($c)) {
                    $existing = $c;
                }
            } catch (Throwable) {
            }
        }

        $dgRes = $this->client->listAll('/api/extras/dynamic-groups/', [
            'content_type' => 'dcim.device',
            'limit' => 100,
        ], 50, 5000);
        if (! $dgRes['available']) {
            return [
                'ok' => false,
                'complete' => false,
                'groups' => count(is_array($existing['groups'] ?? null) ? $existing['groups'] : []),
                'error' => $dgRes['error'] ?? 'Could not load dynamic groups.',
            ];
        }

        $dgTruncated = ! empty($dgRes['truncated']);
        $dgState = (string) ($dgRes['state'] ?? 'ok');
        $complete = ! $dgTruncated && empty($dgRes['error']);
        $groups = [];
        $firstErr = ! empty($dgRes['error'])
            ? (string) $dgRes['error']
            : ($dgTruncated
                ? ($dgState !== 'ok'
                    ? 'Dynamic groups list interrupted (HTTP '.((int) ($dgRes['http_status'] ?? 0)).').'
                    : 'Dynamic groups list reached pagination cap.')
                : null);

        foreach ($dgRes['items'] as $dg) {
            $dgId = (string) ($dg['id'] ?? '');
            $dgName = (string) ($dg['name'] ?? '');
            if ($dgId === '' || $dgName === '') {
                continue;
            }
            $mem = $this->client->listAll('/api/dcim/devices/', [
                'dynamic_groups' => $dgId,
                'limit' => 250,
            ], 50, 12500);
            $ids = [];
            if ($mem['available']) {
                if (! empty($mem['truncated']) || ! empty($mem['error'])) {
                    $complete = false;
                    $firstErr ??= (string) ($mem['error'] ?? 'Dynamic group membership list truncated.');
                }
                foreach ($mem['items'] as $md) {
                    $mId = (string) ($md['id'] ?? '');
                    if ($mId !== '') {
                        $ids[$mId] = true;
                    }
                }
            } else {
                $complete = false;
                $firstErr ??= (string) ($mem['error'] ?? 'Dynamic group member lookup failed.');
            }
            $groups[] = [
                'id' => $dgId,
                'name' => $dgName,
                'url' => $url.'/extras/dynamic-groups/'.$dgId.'/',
                'member_ids' => array_keys($ids),
            ];
        }

        $payload = [
            'groups' => $groups,
            'complete' => $complete,
            'built_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ];

        if (class_exists(Cache::class)) {
            try {
                if ($complete) {
                    $ttl = max(self::DYNAMIC_GROUPS_COMPLETE_TTL, (int) SettingsStore::get('cache_ttl', 60) * 10);
                    Cache::put($cacheKey, $payload, $ttl);
                } elseif (! is_array($existing) || empty($existing['complete'])) {
                    // Never overwrite a complete cached map with an incomplete one; cache incomplete briefly so callers stop retrying.
                    Cache::put($cacheKey, $payload, self::DYNAMIC_GROUPS_INCOMPLETE_TTL);
                }
            } catch (Throwable) {
            }
        }

        return [
            'ok' => $complete,
            'complete' => $complete,
            'groups' => count($groups),
            'error' => $firstErr,
        ];
    }

    /**
     * Fetch Nautobot Config Context JSON and Dynamic Group memberships for this device.
     * When Nautobot does not return `dynamic_groups` inline, device pages only read the
     * pre-built cache (populated by `nautobot:sync-cache`) instead of scanning all groups inline.
     *
     * @return array{enabled:bool,dynamic_groups:list<array{name:string,url:string}>,dynamic_groups_state:string,dynamic_groups_note:string,config_context:string|null}
     */
    private function fetchContextAndGroups(string $deviceUuid, string $baseUrl): array
    {
        $configContext = null;
        $groups = [];
        $resolvedFromDevice = false;
        $dgState = 'ok';
        $dgNote = '';

        $res = $this->client->get('/api/dcim/devices/'.$deviceUuid.'/', ['include' => 'config_context,dynamic_groups']);
        if ($res['ok'] && is_array($res['data'])) {
            if (! empty($res['data']['config_context']) && is_array($res['data']['config_context'])) {
                $json = json_encode($res['data']['config_context'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
                if (is_string($json) && $json !== '{}' && $json !== '[]') {
                    $configContext = $json;
                }
            }
            if (array_key_exists('dynamic_groups', $res['data']) && is_array($res['data']['dynamic_groups'])) {
                $resolvedFromDevice = true;
                foreach ($res['data']['dynamic_groups'] as $dg) {
                    if (! is_array($dg)) {
                        continue;
                    }
                    $dgId = (string) ($dg['id'] ?? '');
                    $dgName = (string) ($dg['name'] ?? $dg['display'] ?? '');
                    if ($dgId !== '' && $dgName !== '') {
                        $groups[] = [
                            'name' => $dgName,
                            'url' => $baseUrl !== '' ? $baseUrl.'/extras/dynamic-groups/'.$dgId.'/' : '',
                        ];
                    }
                }
            }
        }

        if (! $resolvedFromDevice) {
            $cacheKey = 'nautobot.dynamic_groups.members.'.sha1(rtrim($baseUrl, '/'));
            $membership = null;
            if (class_exists(Cache::class)) {
                try {
                    $cached = Cache::get($cacheKey);
                    if (is_array($cached)) {
                        $membership = $cached;
                    }
                } catch (Throwable) {
                }
            }
            if ($membership === null) {
                $dgState = 'not_loaded';
                $dgNote = 'Dynamic groups not loaded yet. Run php artisan nautobot:sync-cache to populate them.';
            } else {
                if (array_key_exists('complete', $membership) && empty($membership['complete'])) {
                    $dgState = 'incomplete';
                    $dgNote = 'Dynamic group list is incomplete; some groups may be missing.';
                }
                foreach (is_array($membership['groups'] ?? null) ? $membership['groups'] : [] as $gm) {
                    if (is_array($gm) && in_array($deviceUuid, is_array($gm['member_ids'] ?? null) ? $gm['member_ids'] : [], true)) {
                        $groups[] = [
                            'name' => (string) ($gm['name'] ?? ''),
                            'url' => (string) ($gm['url'] ?? ''),
                        ];
                    }
                }
            }
        }

        return [
            'enabled' => true,
            'dynamic_groups' => $groups,
            'dynamic_groups_state' => $dgState,
            'dynamic_groups_note' => $dgNote,
            'config_context' => $configContext,
        ];
    }

    /**
     * Fetch pending Nautobot 3.x Approval Workflows targeting this device (gracefully skipped on 404).
     *
     * @return list<array{name:string,state:string,url:string}>
     */
    private function fetchPendingApprovals(string $deviceUuid, string $baseUrl): array
    {
        $res = $this->client->listEndpoint('/api/extras/approval-workflows/', [
            'object_under_review_id' => $deviceUuid,
            'limit' => 10,
        ]);
        if (! $res['available']) {
            return [];
        }
        $out = [];
        foreach ($res['items'] as $aw) {
            $state = self::choiceLabel($aw['current_state'] ?? null);
            if ($state !== '' && strcasecmp($state, 'Pending') !== 0) {
                continue;
            }
            $id = (string) ($aw['id'] ?? '');
            $out[] = [
                'name' => (string) ($aw['display'] ?? $aw['approval_workflow_definition']['name'] ?? 'Pending Approval'),
                'state' => $state !== '' ? $state : 'Pending',
                'url' => $baseUrl !== '' && $id !== '' ? $baseUrl.'/extras/approval-workflows/'.$id.'/' : '',
            ];
        }

        return $out;
    }

    /** @return array{enabled:bool,installed:bool,state:string,hardware:list<array<string,mixed>>,contracts:list<array<string,mixed>>,cves:list<array<string,mixed>>} */
    private function fetchLifecycle(array $nbDevice, string $baseUrl): array
    {
        $apps = $this->client->installedApps();
        if ($apps !== null && ! in_array('nautobot_device_lifecycle_mgmt', array_map('strtolower', $apps), true)) {
            return [
                'enabled' => true,
                'installed' => false,
                'state' => 'not_installed',
                'hardware' => [],
                'contracts' => [],
                'cves' => [],
            ];
        }

        $installed = false;
        $hardware = [];
        $contracts = [];
        $cves = [];
        $seenStates = [];

        // 1. Hardware EoS / EoL notices for this device_type.
        if (! empty($nbDevice['device_type_id'])) {
            $hwRes = $this->client->listEndpoint('/api/plugins/nautobot-device-lifecycle-mgmt/hardware/', [
                'device_type' => $nbDevice['device_type_id'],
                'limit' => 10,
            ]);
            $seenStates[] = (string) ($hwRes['state'] ?? ($hwRes['available'] ? 'ok' : NautobotClient::classifyFetchStatus((int) ($hwRes['http_status'] ?? 0), 'nautobot_device_lifecycle_mgmt', $apps)));
            if ($hwRes['available']) {
                $installed = true;
                foreach ($hwRes['items'] as $hw) {
                    $hardware[] = [
                        'end_of_sale' => (string) ($hw['end_of_sale'] ?? ''),
                        'end_of_support' => (string) ($hw['end_of_support'] ?? ''),
                        'end_of_sw_releases' => (string) ($hw['end_of_sw_releases'] ?? ''),
                        'end_of_security_patches' => (string) ($hw['end_of_security_patches'] ?? ''),
                        'expired' => (bool) ($hw['expired'] ?? self::isDatePast((string) ($hw['end_of_support'] ?? ''))),
                        'notice_url' => (string) ($hw['documentation_url'] ?? ''),
                    ];
                }
            }
        }

        // 2. Support contracts covering this device.
        $m2m = $this->client->adapter()->m2mQueryParams();
        $cRes = $this->client->listEndpoint('/api/plugins/nautobot-device-lifecycle-mgmt/contract/', array_merge([
            'devices' => $nbDevice['id'],
            'depth' => 1,
            'limit' => 10,
        ], $m2m));
        if (! $cRes['available'] && (int) ($cRes['http_status'] ?? 0) === 400) {
            $cRes = $this->client->listEndpoint('/api/plugins/nautobot-device-lifecycle-mgmt/contract/', array_merge([
                'device' => $nbDevice['id'],
                'depth' => 1,
                'limit' => 10,
            ], $m2m));
        }
        $seenStates[] = (string) ($cRes['state'] ?? ($cRes['available'] ? 'ok' : NautobotClient::classifyFetchStatus((int) ($cRes['http_status'] ?? 0), 'nautobot_device_lifecycle_mgmt', $apps)));
        if ($cRes['available']) {
            $installed = true;
            foreach ($cRes['items'] as $c) {
                $contracts[] = [
                    'id' => (string) ($c['id'] ?? ''),
                    'name' => (string) ($c['name'] ?? ''),
                    'provider' => (string) ($c['provider']['name'] ?? ''),
                    'number' => (string) ($c['number'] ?? ''),
                    'start' => (string) ($c['start'] ?? ''),
                    'end' => (string) ($c['end'] ?? ''),
                    'expired' => (bool) ($c['expired'] ?? self::isDatePast((string) ($c['end'] ?? ''))),
                    'url' => $baseUrl !== '' && ! empty($c['id']) ? $baseUrl.'/plugins/nautobot-device-lifecycle-mgmt/contract/'.$c['id'].'/' : '',
                ];
            }
        }

        // 3. CVE advisories affecting this device's software version.
        if (! empty($nbDevice['software_version_id'])) {
            $cveRes = $this->client->listEndpoint('/api/plugins/nautobot-device-lifecycle-mgmt/cve/', array_merge([
                'affected_softwares' => $nbDevice['software_version_id'],
                'limit' => 25,
            ], $m2m));
            $seenStates[] = (string) ($cveRes['state'] ?? ($cveRes['available'] ? 'ok' : NautobotClient::classifyFetchStatus((int) ($cveRes['http_status'] ?? 0), 'nautobot_device_lifecycle_mgmt', $apps)));
            if ($cveRes['available']) {
                $installed = true;
                foreach ($cveRes['items'] as $cve) {
                    $cves[] = [
                        'name' => (string) ($cve['name'] ?? ''),
                        'severity' => (string) ($cve['severity'] ?? 'Unknown'),
                        'cvss' => (string) ($cve['cvss'] ?? $cve['cvss_v3'] ?? ''),
                        'published_date' => (string) ($cve['published_date'] ?? ''),
                        'link' => (string) ($cve['link'] ?? ''),
                    ];
                }
            }
        }

        $lcState = 'ok';
        if (in_array('failed', $seenStates, true)) {
            $lcState = 'failed';
        } elseif (in_array('no_permission', $seenStates, true)) {
            $lcState = 'no_permission';
        } elseif (! $installed && in_array('not_installed', $seenStates, true)) {
            $lcState = 'not_installed';
        }

        return [
            'enabled' => true,
            'installed' => $installed || $lcState !== 'not_installed',
            'state' => $lcState,
            'hardware' => $hardware,
            'contracts' => $contracts,
            'cves' => $cves,
        ];
    }

    /**
     * Collect live LibreNMS port context (tagged/untagged VLANs, mode, active LLDP/CDP neighbor peer, LAG parent)
     * for read-only interface reconciliation.
     *
     * @return array{tagged_vlans:list<int>,untagged_vlans:list<int>,mode:string,lldp_peer:string,lag:string,lldp_peer_uuid:string,lldp_peer_name:string,lldp_explicit:bool}
     */
    private function collectPortLiveContext(object $lnmsPort): array
    {
        $portId = (int) ($lnmsPort->port_id ?? 0);
        $deviceId = (int) ($lnmsPort->device_id ?? 0);
        $out = [
            'tagged_vlans' => [],
            'untagged_vlans' => [],
            'mode' => '',
            'lldp_peer' => '',
            'lag' => '',
            'lldp_peer_uuid' => '',
            'lldp_peer_name' => '',
            'lldp_explicit' => false,
        ];
        if ($portId <= 0) {
            return $out;
        }
        try {
            if (class_exists(\Illuminate\Support\Facades\DB::class)) {
                $vlanRows = \Illuminate\Support\Facades\DB::table('ports_vlans')
                    ->where('port_id', $portId)
                    ->get(['vlan', 'untagged']);
                $tagged = [];
                $untagged = [];
                foreach ($vlanRows as $vr) {
                    $vid = isset($vr->vlan) && is_numeric($vr->vlan) ? (int) $vr->vlan : 0;
                    if ($vid <= 0) {
                        continue;
                    }
                    if ((int) ($vr->untagged ?? 0) === 1) {
                        $untagged[] = $vid;
                    } else {
                        $tagged[] = $vid;
                    }
                }
                sort($tagged);
                sort($untagged);
                $out['tagged_vlans'] = array_values(array_unique($tagged));
                $out['untagged_vlans'] = array_values(array_unique($untagged));
                $native = isset($lnmsPort->ifVlan) && is_numeric($lnmsPort->ifVlan) && (int) $lnmsPort->ifVlan > 0
                    ? (int) $lnmsPort->ifVlan
                    : ($out['untagged_vlans'][0] ?? 0);
                if ($out['tagged_vlans'] !== []) {
                    $out['mode'] = 'tagged';
                } elseif ($native > 0) {
                    $out['mode'] = 'access';
                }
            }
        } catch (Throwable) {
        }
        try {
            if (class_exists(\Illuminate\Support\Facades\DB::class)) {
                $stackQ = \Illuminate\Support\Facades\DB::table('ports_stack')
                    ->where('ifStackStatus', 'active')
                    ->where(function ($q) use ($portId): void {
                        $q->where('high_port_id', $portId)
                            ->orWhere('low_port_id', $portId);
                    });
                if ($deviceId > 0) {
                    $stackQ->where('device_id', $deviceId);
                }
                $stackRows = $stackQ->get(['low_port_id', 'high_port_id']);
                foreach ($stackRows as $sr) {
                    $lowId = (int) ($sr->low_port_id ?? 0);
                    $highId = (int) ($sr->high_port_id ?? 0);
                    if ($lowId <= 0 || $highId <= 0 || $lowId === $highId) {
                        continue;
                    }
                    $otherId = $highId === $portId ? $lowId : $highId;
                    $otherPort = \Illuminate\Support\Facades\DB::table('ports')
                        ->where('port_id', $otherId)
                        ->first(['ifName', 'ifDescr', 'ifType']);
                    if ($otherPort !== null && strcasecmp(trim((string) ($otherPort->ifType ?? '')), 'ieee8023adLag') === 0) {
                        $out['lag'] = trim((string) ($otherPort->ifName ?: $otherPort->ifDescr ?: ''));
                        break;
                    }
                }
            }
        } catch (Throwable) {
        }
        try {
            if (class_exists(\App\Models\Link::class)) {
                $lnk = \App\Models\Link::query()
                    ->where('local_port_id', $portId)
                    ->where('active', 1)
                    ->with(['remoteDevice:device_id,hostname,sysName', 'remotePort:port_id,ifName'])
                    ->first();
                if ($lnk !== null) {
                    $rDev = trim((string) ($lnk->remoteDevice?->hostname ?: $lnk->remote_hostname ?: ''));
                    $rPort = trim((string) ($lnk->remotePort?->ifName ?: $lnk->remote_port ?: ''));
                    $out['lldp_peer'] = trim($rDev !== '' && $rPort !== '' ? $rDev.' : '.$rPort : ($rDev ?: $rPort));
                    if ($rDev !== '') {
                        $bindings = SettingsStore::allDeviceBindings();
                        $deviceMap = DeviceMatcher::parseMap((string) SettingsStore::get('device_map', '{}'));
                        $localMemo = [];
                        $aliasMemo = [];
                        $sysMemo = [];
                        $alias = self::resolveLldpPeerAlias($lnk->remoteDevice, $rDev, $bindings, $deviceMap, $localMemo, $aliasMemo, $sysMemo);
                        $out['lldp_peer_uuid'] = $alias['uuid'];
                        $out['lldp_peer_name'] = $alias['name'];
                        $out['lldp_explicit'] = $alias['explicit'] !== '';
                    }
                }
            }
        } catch (Throwable) {
        }

        return $out;
    }

    /**
     * Full read-only interface reconciliation matrix across all 9 attributes:
     * Description, Enabled, Speed, MTU, LAG Membership, Native VLAN, Tagged VLANs, MAC Address, and Cable Peer.
     *
     * @param array<string, mixed> $nbIface
     * @param array<string, mixed> $liveExtra Optional: tagged_vlans, lldp_peer, lag
     * @return list<array{attribute:string,nautobot:string,librenms:string,status:string,severity:string}>
     */
    public static function reconcilePort(array $nbIface, object $lnmsPort, array $liveExtra = []): array
    {
        $rows = [];

        $nbDesc = trim((string) ($nbIface['description'] ?? ''));
        $lnmsAlias = trim((string) ($lnmsPort->ifAlias ?? ''));
        if ($nbDesc !== '' || $lnmsAlias !== '') {
            $match = $nbDesc === $lnmsAlias;
            $rows[] = [
                'attribute' => 'Description',
                'nautobot' => $nbDesc !== '' ? $nbDesc : '—',
                'librenms' => $lnmsAlias !== '' ? $lnmsAlias : '—',
                'status' => $match ? 'match' : ($nbDesc !== '' && $lnmsAlias !== '' ? 'drift' : 'info'),
                'severity' => $match ? 'ok' : 'warning',
            ];
        }

        $nbEnabled = array_key_exists('enabled', $nbIface) ? (bool) $nbIface['enabled'] : null;
        $admin = strtolower(self::enumOrString($lnmsPort->ifAdminStatus ?? ''));
        if ($nbEnabled !== null && $admin !== '') {
            $lnmsEnabled = $admin === 'up';
            $match = $nbEnabled === $lnmsEnabled;
            $rows[] = [
                'attribute' => 'Enabled',
                'nautobot' => $nbEnabled ? 'Yes' : 'No',
                'librenms' => $lnmsEnabled ? 'Yes (up)' : 'No ('.$admin.')',
                'status' => $match ? 'match' : 'drift',
                'severity' => $match ? 'ok' : 'danger',
            ];
        }

        $nbSpeedKbps = isset($nbIface['speed']) && is_numeric($nbIface['speed']) ? (int) $nbIface['speed'] : 0;
        $lnmsSpeedBps = isset($lnmsPort->ifSpeed) && is_numeric($lnmsPort->ifSpeed) ? (int) $lnmsPort->ifSpeed : 0;
        $lnmsSpeedKbps = $lnmsSpeedBps > 0 ? (int) round($lnmsSpeedBps / 1000) : 0;
        if ($nbSpeedKbps > 0 || $lnmsSpeedKbps > 0) {
            $match = $nbSpeedKbps > 0 && $lnmsSpeedKbps > 0 && $nbSpeedKbps === $lnmsSpeedKbps;
            $rows[] = [
                'attribute' => 'Speed',
                'nautobot' => $nbSpeedKbps > 0 ? self::formatKbps($nbSpeedKbps) : '—',
                'librenms' => $lnmsSpeedKbps > 0 ? self::formatKbps($lnmsSpeedKbps) : '—',
                'status' => $match ? 'match' : ($nbSpeedKbps > 0 && $lnmsSpeedKbps > 0 ? 'drift' : 'info'),
                'severity' => $match ? 'ok' : 'warning',
            ];
        }

        $nbMtu = isset($nbIface['mtu']) && is_numeric($nbIface['mtu']) ? (int) $nbIface['mtu'] : 0;
        $lnmsMtu = isset($lnmsPort->ifMtu) && is_numeric($lnmsPort->ifMtu) ? (int) $lnmsPort->ifMtu : 0;
        if ($nbMtu > 0 || $lnmsMtu > 0) {
            $match = $nbMtu > 0 && $lnmsMtu > 0 && $nbMtu === $lnmsMtu;
            $rows[] = [
                'attribute' => 'MTU',
                'nautobot' => $nbMtu > 0 ? (string) $nbMtu : '—',
                'librenms' => $lnmsMtu > 0 ? (string) $lnmsMtu : '—',
                'status' => $match ? 'match' : ($nbMtu > 0 && $lnmsMtu > 0 ? 'drift' : 'info'),
                'severity' => $match ? 'ok' : 'warning',
            ];
        }

        $nbLag = trim((string) ($nbIface['lag']['name'] ?? $nbIface['lag']['display'] ?? ''));
        $lnmsLag = trim((string) ($liveExtra['lag'] ?? ($lnmsPort->lag ?? '')));
        if ($nbLag !== '' || $lnmsLag !== '') {
            $match = $nbLag !== '' && $lnmsLag !== '' && self::normalizeIfName($nbLag) === self::normalizeIfName($lnmsLag);
            $rows[] = [
                'attribute' => 'LAG Membership',
                'nautobot' => $nbLag !== '' ? $nbLag : '—',
                'librenms' => $lnmsLag !== '' ? $lnmsLag : '—',
                'status' => $match ? 'match' : ($nbLag !== '' && $lnmsLag !== '' ? 'drift' : 'info'),
                'severity' => $match ? 'ok' : 'warning',
            ];
        }

        $nbNativeVlan = isset($nbIface['untagged_vlan']['vid']) && is_numeric($nbIface['untagged_vlan']['vid']) ? (int) $nbIface['untagged_vlan']['vid'] : 0;
        $lnmsUntagged = array_values(array_unique(array_map('intval', is_array($liveExtra['untagged_vlans'] ?? null) ? $liveExtra['untagged_vlans'] : [])));
        $lnmsNativeVlan = isset($lnmsPort->ifVlan) && is_numeric($lnmsPort->ifVlan) && (int) $lnmsPort->ifVlan > 0
            ? (int) $lnmsPort->ifVlan
            : ($lnmsUntagged[0] ?? 0);
        if ($nbNativeVlan > 0 || $lnmsNativeVlan > 0) {
            $match = $nbNativeVlan > 0 && $lnmsNativeVlan > 0 && $nbNativeVlan === $lnmsNativeVlan;
            $rows[] = [
                'attribute' => 'Native VLAN',
                'nautobot' => $nbNativeVlan > 0 ? (string) $nbNativeVlan : '—',
                'librenms' => $lnmsNativeVlan > 0 ? (string) $lnmsNativeVlan : '—',
                'status' => $match ? 'match' : ($nbNativeVlan > 0 && $lnmsNativeVlan > 0 ? 'drift' : 'info'),
                'severity' => $match ? 'ok' : 'danger',
            ];
        }

        $nbModeRaw = is_array($nbIface['mode'] ?? null)
            ? (string) ($nbIface['mode']['value'] ?? $nbIface['mode']['label'] ?? '')
            : (string) ($nbIface['mode'] ?? '');
        $nbMode = strtolower(trim($nbModeRaw));
        $lnmsMode = strtolower(trim((string) ($liveExtra['mode'] ?? '')));
        if ($nbMode !== '' || $lnmsMode !== '') {
            $nbModeCmp = $nbMode === 'tagged-all' ? 'tagged' : $nbMode;
            $match = $nbModeCmp !== '' && $lnmsMode !== '' && $nbModeCmp === $lnmsMode;
            $rows[] = [
                'attribute' => 'Mode',
                'nautobot' => $nbMode !== '' ? $nbMode : '—',
                'librenms' => $lnmsMode !== '' ? $lnmsMode : '—',
                'status' => $match ? 'match' : ($nbMode !== '' && $lnmsMode !== '' ? 'drift' : 'info'),
                'severity' => $match ? 'ok' : 'warning',
            ];
        }

        $hasNbTaggedKey = array_key_exists('tagged_vlans', $nbIface);
        $nbTagged = [];
        if ($hasNbTaggedKey) {
            foreach (is_array($nbIface['tagged_vlans']) ? $nbIface['tagged_vlans'] : [] as $tv) {
                if (is_array($tv) && isset($tv['vid']) && is_numeric($tv['vid'])) {
                    $nbTagged[] = (int) $tv['vid'];
                }
            }
            sort($nbTagged);
            $nbTagged = array_values(array_unique($nbTagged));
        }
        $lnmsTagged = array_values(array_unique(array_map('intval', is_array($liveExtra['tagged_vlans'] ?? null) ? $liveExtra['tagged_vlans'] : [])));
        sort($lnmsTagged);
        if (! $hasNbTaggedKey && $lnmsTagged !== []) {
            $rows[] = [
                'attribute' => 'Tagged VLANs',
                'nautobot' => 'Unknown',
                'librenms' => implode(', ', $lnmsTagged),
                'status' => 'info',
                'severity' => 'info',
            ];
        } elseif ($nbTagged !== [] || $lnmsTagged !== []) {
            $match = $hasNbTaggedKey && $nbTagged === $lnmsTagged;
            $rows[] = [
                'attribute' => 'Tagged VLANs',
                'nautobot' => $hasNbTaggedKey ? ($nbTagged !== [] ? implode(', ', $nbTagged) : '—') : 'Unknown',
                'librenms' => $lnmsTagged !== [] ? implode(', ', $lnmsTagged) : '—',
                'status' => $match ? 'match' : ($hasNbTaggedKey && $nbTagged !== [] && $lnmsTagged !== [] ? 'drift' : 'info'),
                'severity' => $match ? 'ok' : 'warning',
            ];
        }

        $nbMac = self::normalizeMac((string) ($nbIface['mac_address'] ?? ''));
        $lnmsMac = self::normalizeMac((string) ($lnmsPort->ifPhysAddress ?? ''));
        if ($nbMac !== '' || $lnmsMac !== '') {
            $match = $nbMac !== '' && $lnmsMac !== '' && $nbMac === $lnmsMac;
            $rows[] = [
                'attribute' => 'MAC Address',
                'nautobot' => $nbMac !== '' ? $nbMac : '—',
                'librenms' => $lnmsMac !== '' ? $lnmsMac : '—',
                'status' => $match ? 'match' : ($nbMac !== '' && $lnmsMac !== '' ? 'drift' : 'info'),
                'severity' => $match ? 'ok' : 'warning',
            ];
        }

        $ep = is_array($nbIface['connected_endpoint'] ?? null) ? $nbIface['connected_endpoint'] : null;
        $nbPeerDev = trim((string) ($ep['device']['name'] ?? ''));
        $nbPeerDevId = strtolower(trim((string) ($ep['device']['id'] ?? '')));
        $nbPeerPort = trim((string) ($ep['name'] ?? ''));
        $nbPeer = trim($nbPeerDev !== '' && $nbPeerPort !== '' ? $nbPeerDev.' : '.$nbPeerPort : ($nbPeerDev ?: $nbPeerPort));
        $lldpPeer = trim((string) ($liveExtra['lldp_peer'] ?? ''));
        $lldpUuid = strtolower(trim((string) ($liveExtra['lldp_peer_uuid'] ?? '')));
        $lldpAlias = trim((string) ($liveExtra['lldp_peer_name'] ?? ''));
        $lldpExplicit = ! empty($liveExtra['lldp_explicit']);
        if ($nbPeer !== '' || $lldpPeer !== '') {
            if ($ep !== null && $nbPeerDev === '' && $nbPeerDevId !== '' && $lldpPeer !== '') {
                // Nautobot depth=1 omitted peer device name and bulk resolution could not supply it.
                if ($lldpExplicit && $lldpUuid !== '') {
                    $peerMatch = ($lldpUuid === $nbPeerDevId);
                    $rows[] = [
                        'attribute' => 'Cable Peer',
                        'nautobot' => $nbPeerDevId.($nbPeerPort !== '' ? ' : '.$nbPeerPort : ''),
                        'librenms' => $lldpPeer,
                        'status' => $peerMatch ? 'match' : 'drift',
                        'severity' => $peerMatch ? 'ok' : 'danger',
                    ];
                } else {
                    $rows[] = [
                        'attribute' => 'Cable Peer',
                        'nautobot' => 'Unknown peer device'.($nbPeerPort !== '' ? ' : '.$nbPeerPort : ''),
                        'librenms' => $lldpPeer,
                        'status' => 'info',
                        'severity' => 'info',
                    ];
                }
            } else {
                $peerMatch = false;
                if ($nbPeer !== '' && $lldpPeer !== '') {
                    $llParts = explode(' : ', $lldpPeer, 2);
                    $rawDev = trim($llParts[0]);
                    if ($lldpExplicit && $lldpUuid !== '' && $nbPeerDevId !== '') {
                        $peerMatch = ($lldpUuid === $nbPeerDevId);
                    } elseif ($lldpAlias !== '' && $nbPeerDev !== '') {
                        $peerMatch = self::peerNamesMatch($nbPeerDev, $rawDev) || self::peerNamesMatch($nbPeerDev, $lldpAlias);
                    } else {
                        $peerMatch = self::peerNamesMatch($nbPeerDev, $rawDev);
                    }
                }
                $rows[] = [
                    'attribute' => 'Cable Peer',
                    'nautobot' => $nbPeer !== '' ? $nbPeer : '—',
                    'librenms' => $lldpPeer !== '' ? $lldpPeer : '—',
                    'status' => $peerMatch ? 'match' : ($nbPeer !== '' && $lldpPeer !== '' ? 'drift' : 'info'),
                    'severity' => $peerMatch ? 'ok' : 'danger',
                ];
            }
        }

        return $rows;
    }

    private static function normalizeMac(string $raw): string
    {
        $hex = strtolower(preg_replace('/[^0-9a-f]/i', '', trim($raw)) ?? '');
        if (strlen($hex) !== 12) {
            return '';
        }

        return implode(':', str_split($hex, 2));
    }

    /**
     * Compare Nautobot interface intent against LibreNMS live polled port state.
     *
     * @param array<string, mixed> $nbIface
     * @param array<string, mixed> $liveExtra
     * @return list<array{field:string,nautobot:string,librenms:string,severity:string}>
     */
    public static function detectPortDrift(array $nbIface, object $lnmsPort, array $liveExtra = []): array
    {
        $drifts = [];

        $nbDesc = trim((string) ($nbIface['description'] ?? ''));
        $lnmsAlias = trim((string) ($lnmsPort->ifAlias ?? ''));
        if ($nbDesc !== '' && $lnmsAlias !== '' && $nbDesc !== $lnmsAlias) {
            $drifts[] = [
                'field' => 'Description / ifAlias',
                'nautobot' => $nbDesc,
                'librenms' => $lnmsAlias,
                'severity' => 'warning',
            ];
        }

        $nbStatus = strtolower((string) ($nbIface['status']['name'] ?? $nbIface['status']['label'] ?? ''));
        $oper = strtolower(self::enumOrString($lnmsPort->ifOperStatus ?? ''));
        $admin = strtolower(self::enumOrString($lnmsPort->ifAdminStatus ?? ''));
        if ($nbStatus === 'active' && ($admin === 'down' || $oper === 'down')) {
            $drifts[] = [
                'field' => 'Port Status',
                'nautobot' => 'Active',
                'librenms' => 'admin='.$admin.' / oper='.$oper,
                'severity' => 'danger',
            ];
        } elseif (in_array($nbStatus, ['decommissioning', 'planned', 'failed'], true) && $oper === 'up') {
            $drifts[] = [
                'field' => 'Port Status',
                'nautobot' => ucfirst($nbStatus),
                'librenms' => 'Up (passing traffic)',
                'severity' => 'warning',
            ];
        }

        foreach (self::reconcilePort($nbIface, $lnmsPort, $liveExtra) as $row) {
            if ($row['status'] !== 'drift' || $row['attribute'] === 'Description') {
                continue;
            }
            $drifts[] = [
                'field' => $row['attribute'],
                'nautobot' => $row['nautobot'],
                'librenms' => $row['librenms'],
                'severity' => $row['severity'],
            ];
        }

        return $drifts;
    }

    /**
     * Validate that a URL uses an explicit http or https scheme and has a host.
     */
    public static function isSafeHttpUrl(string $url): bool
    {
        $trimmed = trim($url);
        if ($trimmed === '') {
            return false;
        }
        $parts = parse_url($trimmed);
        if (! is_array($parts)) {
            return false;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));

        return in_array($scheme, ['http', 'https'], true) && ! empty($parts['host']);
    }

    /**
     * Detect whether a LibreNMS device appears to be a multi-member stack / virtual chassis.
     *
     * @param iterable<mixed> $entPhysicalRows
     * @return array{suspected:bool,reasons:list<string>}
     */
    public static function detectSuspectedStack(object $lnmsDevice, iterable $entPhysicalRows = []): array
    {
        $reasons = [];
        $parsed = self::parseStackMemberSerialRows($entPhysicalRows);
        $serialCount = count($parsed['serials']);
        if ($serialCount > 1) {
            $reasons[] = "{$serialCount} distinct chassis/stack member serials detected in LibreNMS entPhysical.";
        }

        $fields = trim(implode(' ', [
            (string) ($lnmsDevice->hostname ?? ''),
            (string) ($lnmsDevice->sysName ?? ''),
            (string) ($lnmsDevice->hardware ?? ''),
            (string) ($lnmsDevice->sysDescr ?? ''),
        ]));
        if ($fields !== '' && preg_match('/\b(?:stack|vsf|vsx|virtual[\s_-]?chassis)\b/i', $fields) === 1) {
            $reasons[] = 'Device naming or hardware metadata indicates a stack or virtual chassis.';
        }

        return [
            'suspected' => $reasons !== [],
            'reasons' => $reasons,
        ];
    }

    /**
     * Read-only lookup of possible existing Nautobot devices for an unmatched LibreNMS device
     * (by serial, sysName/hostname/short names, and IP address on primary or non-primary interfaces).
     * De-duplicated by Nautobot device UUID and capped safely.
     *
     * @return list<array<string, string>>
     */
    public function findUnmatchedCandidates(object $lnmsDevice, int $limit = 10): array
    {
        $limit = max(1, min(25, $limit));
        $baseUrl = rtrim($this->client->baseUrl(), '/');
        $safeBase = self::isSafeHttpUrl($baseUrl) ? $baseUrl : '';
        $serial = trim((string) ($lnmsDevice->serial ?? ''));
        $hostname = trim((string) ($lnmsDevice->hostname ?? ''));
        $sysName = trim((string) ($lnmsDevice->sysName ?? ''));
        $ip = DeviceMatcher::extractIp($lnmsDevice) ?? '';

        $seen = [];
        $out = [];
        $add = static function (array $raw, string $reason) use (&$seen, &$out, $safeBase, $limit): void {
            if (count($out) >= $limit) {
                return;
            }
            $id = trim((string) ($raw['id'] ?? ''));
            if ($id === '' || isset($seen[$id])) {
                return;
            }
            $seen[$id] = true;
            $cand = DeviceMatcher::summarizeCandidate($raw, $safeBase);
            $cand['match_reason'] = $reason;
            $out[] = $cand;
        };

        // 1. Exact serial match (strongest physical identifier).
        if ($serial !== '') {
            $serRes = $this->client->listEndpoint('/api/dcim/devices/', ['serial' => $serial, 'depth' => 1, 'limit' => 5]);
            if (! empty($serRes['available'])) {
                foreach ($serRes['items'] as $item) {
                    if (is_array($item)) {
                        $add($item, 'serial');
                    }
                }
            }
        }

        // 2. Name / short-name / search candidates (non-IP terms only).
        $nameTerms = [];
        foreach ([$sysName, $hostname] as $rawTerm) {
            if ($rawTerm === '' || filter_var($rawTerm, FILTER_VALIDATE_IP) !== false) {
                continue;
            }
            $nameTerms[strtolower($rawTerm)] = $rawTerm;
            if (str_contains($rawTerm, '.')) {
                $short = trim(explode('.', $rawTerm, 2)[0]);
                if ($short !== '') {
                    $nameTerms[strtolower($short)] = $short;
                }
            }
        }
        foreach ($nameTerms as $term) {
            if (count($out) >= $limit) {
                break;
            }
            $exactRes = $this->client->listEndpoint('/api/dcim/devices/', ['name' => $term, 'depth' => 1, 'limit' => 5]);
            if (! empty($exactRes['available'])) {
                foreach ($exactRes['items'] as $item) {
                    if (is_array($item)) {
                        $add($item, 'name');
                    }
                }
            }
            if (count($out) < $limit && strlen($term) >= 3) {
                $qRes = $this->client->listEndpoint('/api/dcim/devices/', ['q' => $term, 'depth' => 1, 'limit' => 5]);
                if (! empty($qRes['available'])) {
                    foreach ($qRes['items'] as $item) {
                        if (is_array($item)) {
                            $add($item, 'name search');
                        }
                    }
                }
            }
        }

        // 3. IP address lookup via IPAM across Nautobot 2.x and 3.x (never use /api/dcim/devices/?q=<ip>, which matches text fields).
        if ($ip !== '' && count($out) < $limit) {
            $canonIp = DeviceMatcher::canonicalizeIp($ip);
            if ($canonIp !== '') {
                $ipRes = $this->client->listEndpoint('/api/ipam/ip-addresses/', [
                    'address' => $canonIp,
                    'depth' => 1,
                    'limit' => 10,
                ]);
                if (! empty($ipRes['available'])) {
                    foreach ($ipRes['items'] as $ipObj) {
                        if (count($out) >= $limit || ! is_array($ipObj)) {
                            break;
                        }
                        $objAddr = DeviceMatcher::canonicalizeIp((string) ($ipObj['address'] ?? ''));
                        if ($objAddr !== $canonIp) {
                            continue;
                        }
                        if (is_array($ipObj['device'] ?? null)) {
                            $add($ipObj['device'], 'IP address');
                        }
                        if (is_array($ipObj['assigned_object']['device'] ?? null)) {
                            $add($ipObj['assigned_object']['device'], 'interface IP');
                        }
                        if (is_array($ipObj['interfaces'] ?? null)) {
                            foreach ($ipObj['interfaces'] as $embIf) {
                                if (is_array($embIf['device'] ?? null)) {
                                    $add($embIf['device'], 'interface IP');
                                }
                            }
                        }
                        $ipId = trim((string) ($ipObj['id'] ?? ''));
                        if ($ipId === '') {
                            continue;
                        }
                        $devRes = $this->client->listEndpoint('/api/dcim/devices/', ['ip_addresses' => $ipId, 'depth' => 1, 'limit' => 10]);
                        if (! empty($devRes['available'])) {
                            foreach ($devRes['items'] as $dev) {
                                if (is_array($dev)) {
                                    $add($dev, 'IP address');
                                }
                            }
                        }
                        if (count($out) < $limit) {
                            $ifRes = $this->client->listEndpoint('/api/dcim/interfaces/', ['ip_addresses' => $ipId, 'depth' => 1, 'limit' => 10]);
                            if (! empty($ifRes['available'])) {
                                foreach ($ifRes['items'] as $ifObj) {
                                    if (is_array($ifObj['device'] ?? null)) {
                                        $add($ifObj['device'], 'interface IP');
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }

        return $out;
    }

    /**
     * Build a Nautobot Device creation proposal from an undocumented LibreNMS device,
     * including prerequisite checks (Manufacturer, Device Type, Platform, Location) and live ports/neighbors count.
     *
     * @return array<string, mixed>
     */
    public function buildDeviceProposal(object $lnmsDevice): array
    {
        $deviceId = (int) ($lnmsDevice->device_id ?? 0);
        $hostname = trim((string) ($lnmsDevice->hostname ?? ''));
        $sysName = trim((string) ($lnmsDevice->sysName ?? ''));
        $hostnameIsIp = $hostname !== '' && filter_var($hostname, FILTER_VALIDATE_IP) !== false;
        $sysNameIsNonIp = $sysName !== '' && filter_var($sysName, FILTER_VALIDATE_IP) === false;
        if (($hostnameIsIp && $sysNameIsNonIp) || ($hostname === '' && $sysName !== '')) {
            $proposedName = $sysName;
            $nameSource = 'sysName';
        } else {
            $proposedName = $hostname;
            $nameSource = 'hostname';
        }
        $nameIsIp = $proposedName !== '' && filter_var($proposedName, FILTER_VALIDATE_IP) !== false;
        $hardware = trim((string) ($lnmsDevice->hardware ?? ''));
        $os = trim((string) ($lnmsDevice->os ?? ''));
        $serial = trim((string) ($lnmsDevice->serial ?? ''));
        $version = trim((string) ($lnmsDevice->version ?? ''));
        $ip = DeviceMatcher::extractIp($lnmsDevice) ?? '';
        $locName = '';
        if (isset($lnmsDevice->location)) {
            $locName = is_object($lnmsDevice->location) ? trim((string) ($lnmsDevice->location->location ?? '')) : trim((string) $lnmsDevice->location);
        }
        $inferredRole = self::inferDeviceRole($proposedName !== '' ? $proposedName : $hostname, $os, $hardware);
        $stackCheck = self::detectSuspectedStack($lnmsDevice, self::loadLibreNmsStackRows($deviceId));

        $portsCount = 0;
        $neighborsCount = 0;
        if ($deviceId > 0) {
            try {
                if (class_exists(\App\Models\Port::class)) {
                    $portsCount = (int) \App\Models\Port::query()->where('device_id', $deviceId)->where('deleted', 0)->count();
                }
                if (class_exists(\App\Models\Link::class)) {
                    $neighborsCount = (int) \App\Models\Link::query()->where('local_device_id', $deviceId)->where('active', 1)->count();
                }
            } catch (Throwable) {
            }
        }

        $dtRes = $this->client->listAll('/api/dcim/device-types/', ['depth' => 1, 'limit' => 250], 10, 2500);
        $platRes = $this->client->listAll('/api/dcim/platforms/', ['limit' => 250], 5, 1000);
        $roleRes = $this->client->listAll('/api/extras/roles/', ['content_types' => 'dcim.device', 'limit' => 250], 5, 1000);
        if (! $roleRes['available'] || count($roleRes['items']) === 0) {
            $roleRes = $this->client->listAll('/api/dcim/device-roles/', ['limit' => 250], 5, 1000);
        }
        $locRes = $this->client->listAll('/api/dcim/locations/', ['limit' => 250], 10, 2500);
        $rackRes = $this->client->listAll('/api/dcim/racks/', ['depth' => 1, 'limit' => 250], 10, 2500);

        $deviceTypes = [];
        $matchedDtId = '';
        $matchedMfg = '';
        $dtMatchType = 'none';
        foreach ($dtRes['items'] as $dt) {
            $id = (string) ($dt['id'] ?? '');
            $model = trim((string) ($dt['model'] ?? $dt['display'] ?? ''));
            $mfg = trim((string) ($dt['manufacturer']['name'] ?? ''));
            if ($id === '' || $model === '') {
                continue;
            }
            $deviceTypes[] = ['id' => $id, 'label' => trim($mfg !== '' ? $mfg.' — '.$model : $model), 'model' => $model, 'manufacturer' => $mfg];
            if ($hardware !== '') {
                if (strcasecmp($model, $hardware) === 0 && $dtMatchType !== 'exact') {
                    $matchedDtId = $id;
                    $matchedMfg = $mfg;
                    $dtMatchType = 'exact';
                } elseif ($matchedDtId === '' && (str_contains(strtolower($hardware), strtolower($model)) || str_contains(strtolower($model), strtolower($hardware)))) {
                    $matchedDtId = $id;
                    $matchedMfg = $mfg;
                    $dtMatchType = 'guess';
                }
            }
        }

        $platforms = [];
        $matchedPlatId = '';
        $platMatchType = 'none';
        foreach ($platRes['items'] as $pl) {
            $id = (string) ($pl['id'] ?? '');
            $name = trim((string) ($pl['name'] ?? ''));
            if ($id === '' || $name === '') {
                continue;
            }
            $platforms[] = ['id' => $id, 'name' => $name];
            if ($os !== '') {
                if (strcasecmp($name, $os) === 0 && $platMatchType !== 'exact') {
                    $matchedPlatId = $id;
                    $platMatchType = 'exact';
                } elseif ($matchedPlatId === '' && str_contains(strtolower($name), strtolower($os))) {
                    $matchedPlatId = $id;
                    $platMatchType = 'guess';
                }
            }
        }

        $roles = [];
        $matchedRoleId = '';
        foreach ($roleRes['items'] as $rl) {
            $id = (string) ($rl['id'] ?? '');
            $name = trim((string) ($rl['name'] ?? ''));
            if ($id === '' || $name === '') {
                continue;
            }
            $roles[] = ['id' => $id, 'name' => $name];
            if ($inferredRole !== '' && $matchedRoleId === '' && strcasecmp($name, $inferredRole) === 0) {
                $matchedRoleId = $id;
            }
        }

        $locations = [];
        $matchedLocId = '';
        $locMatchType = 'none';
        foreach ($locRes['items'] as $lc) {
            $id = (string) ($lc['id'] ?? '');
            $name = trim((string) ($lc['display'] ?? $lc['name'] ?? ''));
            if ($id === '' || $name === '') {
                continue;
            }
            $locations[] = ['id' => $id, 'name' => $name];
            if ($locName !== '') {
                if (strcasecmp($name, $locName) === 0 && $locMatchType !== 'exact') {
                    $matchedLocId = $id;
                    $locMatchType = 'exact';
                } elseif ($matchedLocId === '' && str_contains(strtolower($locName), strtolower($name))) {
                    $matchedLocId = $id;
                    $locMatchType = 'guess';
                }
            }
        }

        $racks = [];
        foreach ($rackRes['items'] as $rk) {
            $id = (string) ($rk['id'] ?? '');
            $name = trim((string) ($rk['display'] ?? $rk['name'] ?? ''));
            $rkLoc = trim((string) ($rk['location']['name'] ?? ''));
            if ($id !== '' && $name !== '') {
                $racks[] = ['id' => $id, 'label' => trim($rkLoc !== '' ? $rkLoc.' / '.$name : $name)];
            }
        }

        return [
            'ok' => true,
            'proposal' => [
                'name' => $proposedName,
                'name_source' => $nameSource,
                'name_is_ip' => $nameIsIp,
                'suspected_stack' => $stackCheck['suspected'],
                'stack_reasons' => $stackCheck['reasons'],
                'hardware' => $hardware,
                'os' => $os,
                'serial' => $serial,
                'software_version' => $version,
                'management_ip' => $ip,
                'location_name' => $locName,
                'inferred_role' => $inferredRole,
                'interfaces_count' => $portsCount,
                'neighbors_count' => $neighborsCount,
                'device_type_id' => $matchedDtId,
                'platform_id' => $matchedPlatId,
                'role_id' => $matchedRoleId,
                'location_id' => $matchedLocId,
            ],
            'prereqs' => [
                'device_type_exists' => $matchedDtId !== '',
                'device_type_match' => $dtMatchType,
                'manufacturer_exists' => $matchedMfg !== '',
                'manufacturer_name' => $matchedMfg,
                'platform_exists' => $matchedPlatId !== '',
                'platform_match' => $platMatchType,
                'location_exists' => $matchedLocId !== '',
                'location_match' => $locMatchType,
            ],
            'options' => [
                'device_types' => $deviceTypes,
                'platforms' => $platforms,
                'roles' => $roles,
                'locations' => $locations,
                'racks' => $racks,
            ],
        ];
    }

    /** Infer a Nautobot Device Role from hostname, OS, or hardware naming conventions (blank if unknown). */
    public static function inferDeviceRole(string $hostname, string $os = '', string $hardware = ''): string
    {
        $hay = strtolower(trim($hostname.' '.$os.' '.$hardware));
        if (preg_match('/\b(fw|firewall|forti|panos|palo|asa|srx)\b/', $hay) || str_contains($hay, 'fortigate')) {
            return 'Firewall';
        }
        if (preg_match('/\b(rtr|router|wan|edge|gw|bgp)\b/', $hay)) {
            return 'Router';
        }
        if (preg_match('/\b(ap|wifi|wlan|unifi)\b/', $hay)) {
            return 'Access Point';
        }
        if (preg_match('/\b(pdu|ups)\b/', $hay)) {
            return 'PDU';
        }
        if (preg_match('/\b(sw|switch\d*|aos\d*|ios(?:xe)?|nxos|aruba|omniswitch|catalyst)\b/', $hay)) {
            return 'Switch';
        }
        if (preg_match('/\b(srv|server|esxi|linux|proxmox)\b/', $hay)) {
            return 'Server';
        }

        return '';
    }

    /**
     * Create a new Nautobot Device from a reviewed proposal, optionally import physical interfaces,
     * and persist the LibreNMS device_id -> Nautobot UUID binding.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createNautobotDeviceFromProposal(object $lnmsDevice, array $input): array
    {
        $name = trim((string) ($input['name'] ?? $lnmsDevice->hostname ?? ''));
        $deviceType = trim((string) ($input['device_type'] ?? ''));
        $role = trim((string) ($input['role'] ?? ''));
        $location = trim((string) ($input['location'] ?? ''));
        $status = trim((string) ($input['status'] ?? 'Active')) ?: 'Active';
        $serial = isset($input['serial']) ? trim((string) $input['serial']) : '';

        if ($name === '' || $deviceType === '' || $role === '' || $location === '') {
            return ['ok' => false, 'message' => 'Name, Device Type, Role, and Location are required to create a Nautobot device.'];
        }

        if (filter_var($name, FILTER_VALIDATE_IP) !== false && empty($input['confirm_ip_name'])) {
            return [
                'ok' => false,
                'message' => "Refusing to create a device named purely as an IP address ({$name}). Enter a real device name or explicitly confirm using an IP address.",
            ];
        }

        $baseUrl = $this->client->baseUrl();

        // 1. Refuse duplicates by exact name across ANY location & ANY status (fail closed on API error).
        $dupCheck = $this->client->listEndpoint('/api/dcim/devices/', [
            'name' => $name,
            'limit' => 5,
        ]);
        if (empty($dupCheck['available'])) {
            return [
                'ok' => false,
                'message' => 'Could not check for duplicate devices in Nautobot: '.($dupCheck['error'] ?? 'API unavailable').'. Nothing was created.',
            ];
        }
        if (count($dupCheck['items']) > 0) {
            $existing = self::formatExistingDevice($dupCheck['items'][0], $baseUrl);

            return [
                'ok' => false,
                'conflict' => true,
                'existing_device' => $existing,
                'message' => "A device named {$existing['name']} already exists in Nautobot (across all locations and statuses).",
            ];
        }

        // 2. Case-insensitive name duplicate check across ALL pages via `listAll()` (fail closed on error or truncation).
        $dupCiCheck = $this->client->listAll('/api/dcim/devices/', [
            'q' => $name,
            'limit' => 100,
        ], 10, 1000);
        if (empty($dupCiCheck['available'])) {
            return [
                'ok' => false,
                'message' => 'Could not check for duplicate devices in Nautobot: '.($dupCiCheck['error'] ?? 'API unavailable').'. Nothing was created.',
            ];
        }
        foreach ($dupCiCheck['items'] as $ciItem) {
            if (is_array($ciItem) && strcasecmp(trim((string) ($ciItem['name'] ?? '')), $name) === 0) {
                $existing = self::formatExistingDevice($ciItem, $baseUrl);

                return [
                    'ok' => false,
                    'conflict' => true,
                    'existing_device' => $existing,
                    'message' => "A device named {$existing['name']} already exists in Nautobot (case-insensitive match across all locations and statuses).",
                ];
            }
        }
        if (! empty($dupCiCheck['truncated'])) {
            return [
                'ok' => false,
                'message' => "Could not complete case-insensitive duplicate check for {$name} in Nautobot (search results truncated). Nothing was created.",
            ];
        }

        // 3. Serial duplicate check across ANY location & ANY status (fail closed on API error).
        if ($serial !== '') {
            $serCheck = $this->client->listEndpoint('/api/dcim/devices/', [
                'serial' => $serial,
                'limit' => 5,
            ]);
            if (empty($serCheck['available'])) {
                return [
                    'ok' => false,
                    'message' => 'Could not check for duplicate serial in Nautobot: '.($serCheck['error'] ?? 'API unavailable').'. Nothing was created.',
                ];
            }
            if (count($serCheck['items']) > 0) {
                $existing = self::formatExistingDevice($serCheck['items'][0], $baseUrl);

                return [
                    'ok' => false,
                    'conflict' => true,
                    'existing_device' => $existing,
                    'message' => "A device with serial {$serial} already exists in Nautobot ({$existing['name']}).",
                ];
            }
        }

        // 4. Management IP duplicate check on any Nautobot device/interface (fail closed on API error).
        $mgmtIp = DeviceMatcher::extractIp($lnmsDevice) ?? '';
        if ($mgmtIp !== '') {
            $ipDup = $this->checkDuplicateDeviceIp($mgmtIp, $baseUrl);
            if ($ipDup !== null) {
                return $ipDup;
            }
        }

        $payload = [
            'name' => $name,
            'device_type' => $deviceType,
            'role' => $role,
            'location' => $location,
            'status' => $status,
        ];
        if (! empty($input['platform'])) {
            $payload['platform'] = trim((string) $input['platform']);
        }
        if (! empty($input['rack'])) {
            $payload['rack'] = trim((string) $input['rack']);
            if (isset($input['position']) && is_numeric($input['position']) && (int) $input['position'] > 0) {
                $payload['position'] = (int) $input['position'];
            }
        }
        if ($serial !== '') {
            $payload['serial'] = $serial;
        }
        if (isset($input['comments']) && trim((string) $input['comments']) !== '') {
            $payload['comments'] = trim((string) $input['comments']);
        }

        $res = $this->client->post('/api/dcim/devices/', $payload);
        if (! $res['ok'] || ! is_array($res['data']) || empty($res['data']['id'])) {
            return ['ok' => false, 'message' => $res['error'] ?? 'Failed to create device in Nautobot'];
        }

        $createdUuid = (string) $res['data']['id'];
        $lnmsId = (int) ($lnmsDevice->device_id ?? 0);
        if ($lnmsId > 0) {
            SettingsStore::setDeviceBinding($lnmsId, $createdUuid);
        }

        $importedIfs = 0;
        $failedIfs = 0;
        $skippedIfs = 0;
        $ifErrors = [];
        if (! empty($input['import_interfaces']) && $lnmsId > 0 && class_exists(\App\Models\Port::class)) {
            try {
                \App\Models\Port::query()
                    ->where('device_id', $lnmsId)
                    ->where('deleted', 0)
                    ->orderBy('port_id')
                    ->select(['port_id', 'ifName', 'ifDescr', 'ifAlias', 'ifType', 'ifMtu'])
                    ->chunkById(200, function ($ports) use ($createdUuid, &$importedIfs, &$failedIfs, &$skippedIfs, &$ifErrors): void {
                        foreach ($ports as $p) {
                            $ifName = trim((string) ($p->ifName ?: $p->ifDescr ?: ''));
                            $ifType = strtolower(trim((string) ($p->ifType ?? '')));
                            if ($ifName === '' || str_contains($ifType, 'loopback') || str_contains($ifType, 'l2vlan') || str_contains($ifType, 'propvirtual')) {
                                $skippedIfs++;
                                continue;
                            }
                            $ifPayload = [
                                'device' => $createdUuid,
                                'name' => $ifName,
                                'type' => 'other',
                                'status' => 'Active',
                                'description' => trim((string) ($p->ifAlias ?? '')),
                            ];
                            if (is_numeric($p->ifMtu) && (int) $p->ifMtu >= 68) {
                                $ifPayload['mtu'] = (int) $p->ifMtu;
                            }
                            $ifRes = $this->client->post('/api/dcim/interfaces/', $ifPayload);
                            if ($ifRes['ok']) {
                                $importedIfs++;
                            } else {
                                $failedIfs++;
                                if (count($ifErrors) < 10) {
                                    $ifErrors[] = $ifName.': '.($ifRes['error'] ?? 'failed');
                                }
                            }
                        }
                    }, 'port_id');
            } catch (Throwable $e) {
                $failedIfs++;
                $ifErrors[] = $e->getMessage();
            }
        }

        $this->forgetDeviceCache($lnmsId);
        $ifSummary = ! empty($input['import_interfaces'])
            ? sprintf(' (interfaces: %d created, %d failed, %d skipped).', $importedIfs, $failedIfs, $skippedIfs)
            : '.';

        return [
            'ok' => true,
            'device_id' => $createdUuid,
            'interfaces_created' => $importedIfs,
            'interfaces_failed' => $failedIfs,
            'interfaces_skipped' => $skippedIfs,
            'interface_errors' => $ifErrors,
            'message' => "Created {$name} in Nautobot and pinned UUID binding".$ifSummary,
        ];
    }

    /**
     * Parse configured allowlist of Nautobot Jobs users may trigger from LibreNMS.
     *
     * @return list<string>
     */
    public static function allowedJobs(): array
    {
        $raw = trim((string) SettingsStore::get('allowed_jobs', ''));
        if ($raw === '') {
            return [];
        }
        $out = [];
        foreach (explode(',', $raw) as $item) {
            $item = trim($item);
            if ($item !== '') {
                $out[] = $item;
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * Resolve the explicit Golden Config remediation job (must be configured AND allowlisted).
     * Never guesses a job by matching its name against a regex.
     *
     * @param list<string> $allowedJobs
     */
    public static function resolveGoldenConfigRemediationJob(string $configured, array $allowedJobs): ?string
    {
        $job = trim($configured);
        if ($job === '') {
            return null;
        }
        foreach ($allowedJobs as $aj) {
            if (strcasecmp($job, trim((string) $aj)) === 0) {
                return trim((string) $aj);
            }
        }

        return null;
    }

    /**
     * Trigger an allowlisted Nautobot Job for a given LibreNMS device.
     * Enforces master write toggle and device match safety checks as defense in depth.
     *
     * @return array{ok:bool,message:string,job_result_url:string,forbidden?:bool,conflict?:bool}
     */
    public function runAllowedJob(string $jobIdentifier, object $lnmsDevice): array
    {
        if (! (bool) SettingsStore::get('enable_write_actions', false)) {
            return ['ok' => false, 'forbidden' => true, 'message' => 'Write actions are disabled (enable NAUTOBOT_ENABLE_WRITE_ACTIONS to trigger Jobs).', 'job_result_url' => ''];
        }

        $allowed = self::allowedJobs();
        if (! in_array($jobIdentifier, $allowed, true)) {
            return ['ok' => false, 'forbidden' => true, 'message' => 'Job is not in NAUTOBOT_ALLOWED_JOBS allowlist.', 'job_result_url' => ''];
        }

        $match = $this->matcher->find($lnmsDevice);
        if ($match['device'] === null) {
            return ['ok' => false, 'message' => 'Device not found in Nautobot.', 'job_result_url' => ''];
        }
        if (empty($match['write_safe'])) {
            return ['ok' => false, 'conflict' => true, 'message' => (string) ($match['confidence_reason'] ?? 'Device match is not verified safe for job execution.'), 'job_result_url' => ''];
        }

        $deviceUuid = (string) ($match['device']['id'] ?? '');
        $res = $this->client->post('/api/extras/jobs/'.rawurlencode($jobIdentifier).'/run/', [
            'data' => ['device' => $deviceUuid],
        ]);
        if (! $res['ok']) {
            return ['ok' => false, 'message' => $res['error'] ?? 'Failed to start job', 'job_result_url' => ''];
        }

        $resultId = (string) ($res['data']['job_result']['id'] ?? $res['data']['id'] ?? '');
        $url = $resultId !== '' ? $this->client->baseUrl().'/extras/job-results/'.$resultId.'/' : '';

        return [
            'ok' => true,
            'message' => 'Job started in Nautobot.',
            'job_result_url' => $url,
        ];
    }

    /**
     * Update a Nautobot Cable's metadata (label, type, color, length, length_unit, status)
     * and optionally update the local interface's description.
     *
     * @param array<string, mixed> $input
     * @return array{ok:bool,message:string,before?:array<string,mixed>,forbidden?:bool}
     */
    public function updateCable(string $cableId, array $input, ?string $interfaceId = null, ?string $interfaceDesc = null, int $lnmsDeviceId = 0, ?object $lnmsDevice = null): array
    {
        $before = [];
        if ($lnmsDevice !== null) {
            $own = $this->assertObjectOwnedByDevice('cable', $cableId, $lnmsDevice);
            if (! $own['ok']) {
                return ['ok' => false, 'forbidden' => ! empty($own['forbidden']), 'message' => $own['message']];
            }
            $before = $own['before'];
            if ($interfaceId !== null && $interfaceId !== '') {
                $ifOwn = $this->assertObjectOwnedByDevice('interface', $interfaceId, $lnmsDevice);
                if (! $ifOwn['ok']) {
                    return ['ok' => false, 'forbidden' => ! empty($ifOwn['forbidden']), 'message' => $ifOwn['message']];
                }
            }
        }
        $payload = self::buildCablePatchPayload($input);
        $hasSideLabels = array_key_exists('label_a', $input) || array_key_exists('label_b', $input);
        if ($hasSideLabels) {
            $a = trim((string) ($input['label_a'] ?? ''));
            $b = trim((string) ($input['label_b'] ?? ''));
            if ($a !== '' && $b !== '' && $a !== $b) {
                $this->ensureCableSideLabelCustomFields();
                $payload['label'] = $a.' / '.$b;
                $payload['custom_fields'] = ['label_a' => $a, 'label_b' => $b];
            } else {
                $shared = $a !== '' ? $a : $b;
                $payload['label'] = $shared;
                // Sync custom_fields if they already exist on this cable (ignore if not defined).
                $existing = $this->client->get('/api/dcim/cables/'.rawurlencode($cableId).'/');
                $cf = ($existing['ok'] && is_array($existing['data']['custom_fields'] ?? null))
                    ? $existing['data']['custom_fields']
                    : [];
                if (array_key_exists('label_a', $cf) || array_key_exists('label_b', $cf)) {
                    $payload['custom_fields'] = ['label_a' => $shared, 'label_b' => $shared];
                }
            }
        }
        if ($payload !== []) {
            $res = $this->client->patch('/api/dcim/cables/'.rawurlencode($cableId).'/', $payload);
            if (! $res['ok'] && isset($payload['custom_fields'])) {
                // Retry once after ensuring custom fields exist; if still rejected, save native label without custom_fields.
                $this->ensureCableSideLabelCustomFields();
                $res = $this->client->patch('/api/dcim/cables/'.rawurlencode($cableId).'/', $payload);
                if (! $res['ok']) {
                    unset($payload['custom_fields']);
                    $res = $this->client->patch('/api/dcim/cables/'.rawurlencode($cableId).'/', $payload);
                }
            }
            if (! $res['ok']) {
                return ['ok' => false, 'message' => $res['error'] ?? 'Failed to update cable'];
            }
        }

        if ($interfaceId !== null && $interfaceId !== '' && $interfaceDesc !== null) {
            $ifRes = $this->client->patch('/api/dcim/interfaces/'.rawurlencode($interfaceId).'/', [
                'description' => trim($interfaceDesc),
            ]);
            if (! $ifRes['ok']) {
                return ['ok' => false, 'message' => 'Cable updated, but interface description failed: '.($ifRes['error'] ?? 'error')];
            }
        }

        $this->forgetDeviceCache($lnmsDeviceId);

        return ['ok' => true, 'message' => 'Cable updated in Nautobot.', 'before' => $before];
    }

    /**
     * Resolve effective Side A and Side B cable labels.
     * Rule: if documented on only one side, the other side automatically inherits the same label.
     *
     * @param array<string, mixed> $customFields
     * @return array{label_a:string,label_b:string,has_distinct:bool}
     */
    public static function resolveCableSideLabels(string $baseLabel, array $customFields = []): array
    {
        $base = trim($baseLabel);
        $rawA = trim((string) ($customFields['label_a'] ?? $customFields['side_a_label'] ?? ''));
        $rawB = trim((string) ($customFields['label_b'] ?? $customFields['side_b_label'] ?? ''));

        $labelA = $rawA !== '' ? $rawA : ($rawB !== '' ? $rawB : $base);
        $labelB = $rawB !== '' ? $rawB : ($rawA !== '' ? $rawA : $base);

        return [
            'label_a' => $labelA,
            'label_b' => $labelB,
            'has_distinct' => $labelA !== '' && $labelB !== '' && $labelA !== $labelB,
        ];
    }

    /** Ensure `label_a` and `label_b` text Custom Fields exist on `dcim.cable` in Nautobot (idempotent). */
    private function ensureCableSideLabelCustomFields(): void
    {
        $defs = [
            ['key' => 'label_a', 'label' => 'Cable Label (Side A)', 'weight' => 100],
            ['key' => 'label_b', 'label' => 'Cable Label (Side B)', 'weight' => 105],
        ];
        foreach ($defs as $def) {
            $check = $this->client->listEndpoint('/api/extras/custom-fields/', ['key' => $def['key'], 'limit' => 1]);
            if ($check['available'] && count($check['items']) > 0) {
                continue;
            }
            $this->client->post('/api/extras/custom-fields/', [
                'key' => $def['key'],
                'label' => $def['label'],
                'type' => 'text',
                'content_types' => ['dcim.cable'],
                'required' => false,
                'weight' => $def['weight'],
            ]);
        }
    }

    /**
     * Build a clean Nautobot PATCH payload for a Cable from user form inputs.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function buildCablePatchPayload(array $input): array
    {
        $payload = [];
        if (array_key_exists('label', $input)) {
            $payload['label'] = trim((string) $input['label']);
        }
        if (array_key_exists('type', $input) && trim((string) $input['type']) !== '') {
            $payload['type'] = trim((string) $input['type']);
        }
        if (array_key_exists('color', $input)) {
            $hex = strtolower(ltrim(trim((string) $input['color']), '#'));
            if ($hex === '' || preg_match('/\A[0-9a-f]{6}\z/', $hex)) {
                $payload['color'] = $hex;
            }
        }
        if (array_key_exists('length', $input)) {
            $lenStr = trim((string) $input['length']);
            if ($lenStr === '') {
                $payload['length'] = null;
                $payload['length_unit'] = '';
            } elseif (is_numeric($lenStr)) {
                $payload['length'] = (int) $lenStr;
                $unit = trim((string) ($input['length_unit'] ?? 'm'));
                $payload['length_unit'] = in_array($unit, ['m', 'cm', 'ft', 'in'], true) ? $unit : 'm';
            }
        }
        if (array_key_exists('status', $input) && trim((string) $input['status']) !== '') {
            $payload['status'] = trim((string) $input['status']);
        }

        return $payload;
    }

    /**
     * Delete / disconnect a Cable in Nautobot (verifying it terminates on `$lnmsDevice` when provided).
     *
     * @return array{ok:bool,message:string,before?:array<string,mixed>,forbidden?:bool}
     */
    public function deleteCable(string $cableId, int $lnmsDeviceId = 0, ?object $lnmsDevice = null): array
    {
        $before = ['cable_id' => $cableId];
        if ($lnmsDevice !== null) {
            $own = $this->assertObjectOwnedByDevice('cable', $cableId, $lnmsDevice);
            if (! $own['ok']) {
                return ['ok' => false, 'forbidden' => ! empty($own['forbidden']), 'message' => $own['message']];
            }
            $before = $own['before'];
        }
        $res = $this->client->delete('/api/dcim/cables/'.rawurlencode($cableId).'/');
        if (! $res['ok']) {
            return ['ok' => false, 'message' => $res['error'] ?? 'Failed to disconnect cable'];
        }
        $this->forgetDeviceCache($lnmsDeviceId);

        return ['ok' => true, 'message' => 'Cable disconnected in Nautobot.', 'before' => $before];
    }

    /**
     * Connect, reassign, or disconnect a single termination slot on a Cable (supports both 1:1 and Nautobot 3.2 breakout lanes).
     *
     * @return array{ok:bool,message:string,before?:array<string,mixed>,forbidden?:bool}
     */
    public function updateCableTermination(
        string $cableId,
        string $side,
        int $connector,
        ?string $termType,
        ?string $termId,
        ?string $linkId = null,
        int $lnmsDeviceId = 0,
        ?object $lnmsDevice = null
    ): array {
        $before = [];
        $detail = $this->loadCableWithTerminations($cableId);
        if ($detail === null) {
            return ['ok' => false, 'forbidden' => true, 'message' => 'Cable not found or inaccessible.'];
        }
        if ($lnmsDevice !== null) {
            $dev = $this->resolveSafeDeviceUuid($lnmsDevice);
            if (! $dev['ok']) {
                return ['ok' => false, 'forbidden' => true, 'message' => $dev['message']];
            }
            if (! self::cableDetailBelongsToDevice($detail, $dev['uuid'])) {
                return ['ok' => false, 'forbidden' => true, 'message' => 'Cable does not terminate on this device.'];
            }
        }
        $before = [
            'label' => (string) ($detail['label'] ?? ''),
            'status' => (string) ($detail['status'] ?? ''),
            'type' => (string) ($detail['type'] ?? ''),
            'color' => (string) ($detail['color'] ?? ''),
        ];

        $sideLower = strtolower(trim($side)) === 'a' ? 'a' : 'b';
        $sideUpper = strtoupper($sideLower);

        // Validate $linkId ownership BEFORE any write request to Nautobot.
        $cleanLinkId = $linkId !== null ? trim($linkId) : '';
        if ($cleanLinkId !== '') {
            $linkCheck = $this->assertLinkBelongsToCable($cleanLinkId, $cableId);
            if (! $linkCheck['ok']) {
                return ['ok' => false, 'forbidden' => true, 'message' => $linkCheck['message']];
            }
        }

        // Validate connector slot against slots that exist on this cable (zero writes on invalid slot).
        $validSlots = $sideLower === 'a'
            ? [(int) ($detail['side_a']['connector'] ?? 1)]
            : array_map(static fn (array $s): int => (int) ($s['connector'] ?? 1), is_array($detail['side_b'] ?? null) ? $detail['side_b'] : [['connector' => 1]]);
        if ($connector < 1 || ! in_array($connector, $validSlots, true)) {
            return ['ok' => false, 'forbidden' => false, 'message' => 'Invalid connector slot '.$sideUpper.$connector.' for this cable.'];
        }
        $slot = $connector;

        $allowedTypes = ['dcim.interface', 'dcim.frontport', 'dcim.rearport', 'circuits.circuittermination'];
        $cleanType = in_array(strtolower(trim((string) $termType)), $allowedTypes, true)
            ? strtolower(trim((string) $termType))
            : 'dcim.interface';
        $cleanId = trim((string) $termId);

        $adapter = $this->client->adapter();
        $patchPayload = $adapter->cableTerminationPatch($sideLower, $slot, $cleanType, $cleanId !== '' ? $cleanId : null);

        // 1. Disconnect a breakout branch (adapter payload first, then verified through-model fallback).
        if ($cleanId === '') {
            $res = $this->client->patch('/api/dcim/cables/'.rawurlencode($cableId).'/', $patchPayload);
            if (! $res['ok'] && $adapter->supportsStructuredBreakout() && $cleanLinkId !== '') {
                $res = $this->client->delete('/api/dcim/cables-to-cable-terminations/'.rawurlencode($cleanLinkId).'/');
            }
            if (! $res['ok']) {
                return ['ok' => false, 'message' => $res['error'] ?? 'Failed to disconnect cable termination'];
            }
            $this->forgetDeviceCache($lnmsDeviceId);

            return ['ok' => true, 'message' => 'Disconnected '.$sideUpper.$slot.' in Nautobot.', 'before' => $before];
        }

        // 2. Connect / reassign using the active Nautobot v2/v3 adapter payload.
        $res = $this->client->patch('/api/dcim/cables/'.rawurlencode($cableId).'/', $patchPayload);

        if (! $res['ok']) {
            return ['ok' => false, 'message' => $res['error'] ?? 'Failed to update cable termination'];
        }
        $this->forgetDeviceCache($lnmsDeviceId);

        return ['ok' => true, 'message' => 'Updated '.$sideUpper.$slot.' termination in Nautobot.', 'before' => $before];
    }

    /**
     * Verify a CableToCableTermination link ID belongs strictly to `$cableId` before any PATCH/DELETE.
     *
     * @return array{ok:bool,message:string}
     */
    private function assertLinkBelongsToCable(string $linkId, string $cableId): array
    {
        if (! DeviceMatcher::isUuid($linkId)) {
            return ['ok' => false, 'message' => 'Invalid cable termination link ID.'];
        }
        $res = $this->client->get('/api/dcim/cables-to-cable-terminations/'.rawurlencode($linkId).'/', ['depth' => 0]);
        if (! $res['ok'] || ! is_array($res['data'])) {
            return ['ok' => false, 'message' => 'Cable termination link not found or inaccessible.'];
        }
        $rowCable = $res['data']['cable'] ?? null;
        $rowCableId = is_array($rowCable) ? (string) ($rowCable['id'] ?? '') : (string) $rowCable;
        if ($rowCableId === '' || strcasecmp($rowCableId, $cableId) !== 0) {
            return ['ok' => false, 'message' => 'Cable termination link does not belong to this cable.'];
        }

        return ['ok' => true, 'message' => ''];
    }

    /**
     * Load uncabled interfaces on this device + Nautobot devices list for the Connect Cable form.
     *
     * @return array{ok:bool,local_interfaces:list<array{id:string,name:string,type:string}>,devices:list<array{id:string,name:string,role:string}>}
     */
    public function fetchCableFormOptions(object $lnmsDevice): array
    {
        $match = $this->matcher->find($lnmsDevice);
        if ($match['device'] === null) {
            return ['ok' => false, 'local_interfaces' => [], 'devices' => []];
        }
        $deviceUuid = (string) ($match['device']['id'] ?? '');
        $ifRes = $this->listInterfaces($deviceUuid, 300);
        $localIfs = [];
        foreach ($ifRes['items'] as $if) {
            if (! empty($if['cable'])) {
                continue;
            }
            $localIfs[] = [
                'id' => (string) ($if['id'] ?? ''),
                'name' => (string) ($if['name'] ?? ''),
                'type' => self::choiceLabel($if['type'] ?? null),
            ];
        }

        $devRes = $this->client->listAll('/api/dcim/devices/', ['depth' => 1, 'limit' => 250], 20, 5000);
        $devices = [];
        foreach ($devRes['items'] as $d) {
            if (! empty($d['id']) && ! empty($d['name'])) {
                $devices[] = [
                    'id' => (string) $d['id'],
                    'name' => (string) $d['name'],
                    'role' => (string) ($d['role']['name'] ?? ''),
                ];
            }
        }
        usort($devices, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return ['ok' => true, 'local_interfaces' => $localIfs, 'devices' => $devices];
    }

    /**
     * Load uncabled ports (interfaces, front-ports, or rear-ports) on a remote Nautobot device.
     *
     * @return array{ok:bool,ports:list<array{id:string,name:string,type:string}>}
     */
    public function fetchPeerPorts(string $peerDeviceUuid, string $termType = 'dcim.interface'): array
    {
        $endpointMap = [
            'dcim.interface' => '/api/dcim/interfaces/',
            'dcim.frontport' => '/api/dcim/front-ports/',
            'dcim.rearport' => '/api/dcim/rear-ports/',
        ];
        $path = $endpointMap[strtolower($termType)] ?? '/api/dcim/interfaces/';
        $res = $this->listDeviceEndpoint($path, $peerDeviceUuid, 300);
        $ports = [];
        foreach ($res['items'] as $p) {
            if (! empty($p['cable'])) {
                continue;
            }
            $ports[] = [
                'id' => (string) ($p['id'] ?? ''),
                'name' => (string) ($p['name'] ?? ''),
                'type' => self::choiceLabel($p['type'] ?? null),
            ];
        }

        return ['ok' => true, 'ports' => $ports];
    }

    /**
     * Create a new Cable in Nautobot connecting Side A (must belong to `$lnmsDevice`) to Side B (peer port).
     *
     * @param array<string, mixed> $input
     * @return array{ok:bool,message:string,forbidden?:bool}
     */
    public function createCable(array $input, int $lnmsDeviceId = 0, ?object $lnmsDevice = null): array
    {
        $rawAType = strtolower(trim((string) ($input['termination_a_type'] ?? 'dcim.interface')));
        $sideAMap = [
            'dcim.interface' => 'interface',
            'dcim.frontport' => 'frontport',
            'dcim.rearport' => 'rearport',
        ];
        if (! isset($sideAMap[$rawAType])) {
            return ['ok' => false, 'forbidden' => true, 'message' => 'Side A termination type must be interface, front port, or rear port.'];
        }

        $payload = self::buildCableCreatePayload($input);
        if (empty($payload['termination_a_id']) || empty($payload['termination_b_id'])) {
            return ['ok' => false, 'message' => 'Select both a Side A interface and a Side B peer port.'];
        }

        if ($lnmsDevice !== null) {
            $own = $this->assertObjectOwnedByDevice($sideAMap[$rawAType], (string) $payload['termination_a_id'], $lnmsDevice);
            if (! $own['ok']) {
                return ['ok' => false, 'forbidden' => true, 'message' => $own['message']];
            }
        }

        $a = trim((string) ($input['label_a'] ?? ''));
        $b = trim((string) ($input['label_b'] ?? ''));
        if ($a !== '' && $b !== '' && $a !== $b) {
            $this->ensureCableSideLabelCustomFields();
            $payload['label'] = $a.' / '.$b;
            $payload['custom_fields'] = ['label_a' => $a, 'label_b' => $b];
        } elseif ($a !== '' || $b !== '') {
            $payload['label'] = $a !== '' ? $a : $b;
        }

        $res = $this->client->post('/api/dcim/cables/', $payload);
        if (! $res['ok'] && isset($payload['custom_fields'])) {
            unset($payload['custom_fields']);
            $res = $this->client->post('/api/dcim/cables/', $payload);
        }
        if (! $res['ok']) {
            return ['ok' => false, 'message' => $res['error'] ?? 'Failed to create cable in Nautobot'];
        }
        $this->forgetDeviceCache($lnmsDeviceId);

        return ['ok' => true, 'message' => 'Cable connected in Nautobot.'];
    }

    /**
     * Compare LibreNMS's active LLDP/CDP neighbor table against documented Nautobot cables on this device.
     * Resolves IP/alias neighbors strictly from local DB + pinned bindings/device_map (memoized, zero Nautobot API calls).
     *
     * @param list<array<string, mixed>> $nbCables
     * @return array{enabled:bool,matched:int,matched_via_alias:int,undocumented:list<array<string,string>>,mismatches:list<array<string,string>>,history?:list<array<string,string>>}
     */
    public function buildLldpCableAudit(object $lnmsDevice, array $nbCables): array
    {
        $deviceId = (int) ($lnmsDevice->device_id ?? 0);
        if ($deviceId <= 0 || ! class_exists(\App\Models\Link::class)) {
            return ['enabled' => true, 'matched' => 0, 'matched_via_alias' => 0, 'undocumented' => [], 'mismatches' => []];
        }

        try {
            $links = \App\Models\Link::query()
                ->where('local_device_id', $deviceId)
                ->where('active', 1)
                ->with([
                    'port:port_id,ifName,ifDescr',
                    'remoteDevice:device_id,hostname,sysName',
                    'remotePort:port_id,ifName,ifDescr',
                ])
                ->get();
        } catch (Throwable) {
            return ['enabled' => true, 'matched' => 0, 'matched_via_alias' => 0, 'undocumented' => [], 'mismatches' => []];
        }

        $bindings = SettingsStore::allDeviceBindings();
        $deviceMap = DeviceMatcher::parseMap((string) SettingsStore::get('device_map', '{}'));
        /** @var array<string, ?object> $localByRemoteStr */
        $localByRemoteStr = [];
        /** @var array<int, array{uuid:string,name:string,explicit:string,via:string}> $aliasByDevId */
        $aliasByDevId = [];
        /** @var array<string, bool> $sysNameUniqueMemo */
        $sysNameUniqueMemo = [];

        $resolveAlias = function (?object $remoteObj, string $rawRemote) use (
            $bindings,
            $deviceMap,
            &$localByRemoteStr,
            &$aliasByDevId,
            &$sysNameUniqueMemo
        ): array {
            return self::resolveLldpPeerAlias(
                $remoteObj,
                $rawRemote,
                $bindings,
                $deviceMap,
                $localByRemoteStr,
                $aliasByDevId,
                $sysNameUniqueMemo
            );
        };

        $lldpRows = [];
        $seen = [];
        foreach ($links as $lnk) {
            $localPort = trim((string) ($lnk->port?->ifName ?: $lnk->port?->ifDescr ?: ''));
            $remoteDev = trim((string) ($lnk->remoteDevice?->hostname ?: $lnk->remote_hostname ?: ''));
            $remotePort = trim((string) ($lnk->remotePort?->ifName ?: $lnk->remotePort?->ifDescr ?: $lnk->remote_port ?: ''));
            if ($localPort === '' || $remoteDev === '' || $remotePort === '') {
                continue;
            }
            $dedupKey = strtolower($localPort.'|'.$remoteDev.'|'.$remotePort);
            if (isset($seen[$dedupKey])) {
                continue;
            }
            $seen[$dedupKey] = true;

            $localPortId = (int) ($lnk->local_port_id ?? 0);
            $remoteDevId = (int) ($lnk->remote_device_id ?? 0);
            $remotePortId = (int) ($lnk->remote_port_id ?? 0);
            $alias = $resolveAlias($lnk->remoteDevice, $remoteDev);
            $lldpRows[] = [
                'local_port' => $localPort,
                'local_port_url' => $localPortId > 0 ? '/device/device='.$deviceId.'/tab=port/port='.$localPortId.'/' : '',
                'remote_device' => $remoteDev,
                'remote_device_url' => $remoteDevId > 0 ? '/device/device='.$remoteDevId.'/' : '',
                'remote_port' => $remotePort,
                'remote_port_url' => ($remoteDevId > 0 && $remotePortId > 0) ? '/device/device='.$remoteDevId.'/tab=port/port='.$remotePortId.'/' : '',
                'protocol' => strtoupper(trim((string) ($lnk->protocol ?: 'LLDP'))),
                'remote_nautobot_uuid' => $alias['uuid'],
                'remote_nautobot_name' => $alias['name'],
                'remote_explicit_binding' => $alias['explicit'],
                'remote_resolved_via' => $alias['via'],
            ];
        }

        $upPortNames = [];
        try {
            if (class_exists(\App\Models\Port::class)) {
                $pRows = \App\Models\Port::query()
                    ->where('device_id', $deviceId)
                    ->where('deleted', 0)
                    ->get(['ifName', 'ifDescr', 'ifOperStatus']);
                foreach ($pRows as $pr) {
                    $oper = strtolower(self::enumOrString($pr->ifOperStatus ?? ''));
                    if ($oper !== 'up') {
                        continue;
                    }
                    $n1 = trim((string) ($pr->ifName ?? ''));
                    $n2 = trim((string) ($pr->ifDescr ?? ''));
                    if ($n1 !== '') {
                        $upPortNames[self::normalizeIfName($n1)] = true;
                    }
                    if ($n2 !== '') {
                        $upPortNames[self::normalizeIfName($n2)] = true;
                    }
                }
            }
        } catch (Throwable) {
        }

        $cmp = self::compareLldpToCables($lldpRows, $nbCables, array_keys($upPortNames));
        $cmp['enabled'] = true;
        $cmp['history'] = TopologyHistoryStore::readOnly($deviceId);

        return $cmp;
    }

    /**
     * Resolve an LLDP/CDP peer device to its authoritative Nautobot alias (pinned UUID binding,
     * explicit device_map entry, non-IP LibreNMS hostname, or unique non-IP sysName).
     * Shared across buildLldpCableAudit(), collectPortLiveContext(), and PortCheckService.
     *
     * @param array<string, string> $bindings
     * @param array<string, string> $deviceMap
     * @param array<string, ?object> $localByRemoteStr
     * @param array<int, array{uuid:string,name:string,explicit:string,via:string}> $aliasByDevId
     * @param array<string, bool> $sysNameUniqueMemo
     * @return array{uuid:string,name:string,explicit:string,via:string}
     */
    public static function resolveLldpPeerAlias(
        ?object $remoteObj,
        string $rawRemote,
        array $bindings,
        array $deviceMap,
        array &$localByRemoteStr,
        array &$aliasByDevId,
        array &$sysNameUniqueMemo
    ): array {
        $empty = ['uuid' => '', 'name' => '', 'explicit' => '', 'via' => ''];
        if ($remoteObj === null) {
            $memoKey = strtolower($rawRemote);
            if (! array_key_exists($memoKey, $localByRemoteStr)) {
                $localByRemoteStr[$memoKey] = self::resolveLocalDeviceByIpOrHost($rawRemote);
            }
            $remoteObj = $localByRemoteStr[$memoKey];
        }
        if ($remoteObj === null) {
            return $empty;
        }
        $rId = (int) ($remoteObj->device_id ?? 0);
        if ($rId > 0 && isset($aliasByDevId[$rId])) {
            return $aliasByDevId[$rId];
        }

        $rHost = trim((string) ($remoteObj->hostname ?? ''));
        $rSys = trim((string) ($remoteObj->sysName ?? ''));
        $out = $empty;

        // 1. Pinned UUID binding (authoritative).
        $pinned = ($rId > 0 && isset($bindings[(string) $rId])) ? trim((string) $bindings[(string) $rId]) : '';
        if ($pinned !== '' && DeviceMatcher::isUuid($pinned)) {
            $out = ['uuid' => strtolower($pinned), 'name' => '', 'explicit' => '1', 'via' => 'pinned binding'];
        } else {
            // 2. Explicit device_map entry (by device_id or hostname).
            $override = ($rId > 0 && isset($deviceMap[(string) $rId]))
                ? $deviceMap[(string) $rId]
                : ($rHost !== '' && isset($deviceMap[$rHost]) ? $deviceMap[$rHost] : null);
            if (is_string($override) && trim($override) !== '') {
                $ov = trim($override);
                if (DeviceMatcher::isUuid($ov)) {
                    $out = ['uuid' => strtolower($ov), 'name' => '', 'explicit' => '1', 'via' => 'device map'];
                } else {
                    $out = ['uuid' => '', 'name' => $ov, 'explicit' => '1', 'via' => 'device map'];
                }
            } elseif ($rHost !== '' && filter_var($rHost, FILTER_VALIDATE_IP) === false) {
                // 3. Unambiguous non-IP hostname from local LibreNMS device (e.g. Link.remote_hostname was an IP).
                $out = ['uuid' => '', 'name' => $rHost, 'explicit' => '', 'via' => 'LibreNMS hostname'];
            } elseif ($rSys !== '' && filter_var($rSys, FILTER_VALIDATE_IP) === false) {
                // 4. Non-IP sysName only when unique across LibreNMS devices (fail closed on duplicates).
                $sysKey = strtolower($rSys);
                if (! array_key_exists($sysKey, $sysNameUniqueMemo)) {
                    $sysNameUniqueMemo[$sysKey] = self::isUniqueLocalSysName($rSys);
                }
                if ($sysNameUniqueMemo[$sysKey]) {
                    $out = ['uuid' => '', 'name' => $rSys, 'explicit' => '', 'via' => 'LibreNMS sysName'];
                }
            }
        }

        if ($rId > 0) {
            $aliasByDevId[$rId] = $out;
        }

        return $out;
    }

    /**
     * Resolve an IP or hostname string to a single unambiguous local LibreNMS Device row.
     * Fails closed (returns null) when 0 or >1 devices match across hostname and binary IP.
     */
    public static function resolveLocalDeviceByIpOrHost(string $remoteStr): ?object
    {
        $needle = trim($remoteStr);
        if ($needle === '' || ! class_exists(\App\Models\Device::class)) {
            return null;
        }
        $cols = ['device_id', 'hostname', 'sysName'];
        $ids = [];
        try {
            $hostIds = \App\Models\Device::query()
                ->where('hostname', $needle)
                ->limit(2)
                ->pluck('device_id')
                ->all();
            foreach ($hostIds as $id) {
                $idInt = (int) $id;
                if ($idInt > 0) {
                    $ids[$idInt] = true;
                }
            }
        } catch (Throwable) {
            return null;
        }

        $packed = filter_var($needle, FILTER_VALIDATE_IP) !== false ? @inet_pton($needle) : false;
        if ($packed !== false && class_exists(\Illuminate\Support\Facades\DB::class)) {
            try {
                $ipIds = \Illuminate\Support\Facades\DB::table('devices')
                    ->where('ip', $packed)
                    ->limit(2)
                    ->pluck('device_id')
                    ->all();
                foreach ($ipIds as $id) {
                    $idInt = (int) $id;
                    if ($idInt > 0) {
                        $ids[$idInt] = true;
                    }
                }
            } catch (Throwable) {
                return null;
            }
        }

        if (count($ids) !== 1) {
            return null;
        }

        $onlyId = (int) array_key_first($ids);
        try {
            return \App\Models\Device::query()->where('device_id', $onlyId)->first($cols);
        } catch (Throwable) {
            return null;
        }
    }

    /** Return true only when exactly one LibreNMS device row has the given SNMP sysName. */
    private static function isUniqueLocalSysName(string $sysName): bool
    {
        if ($sysName === '' || ! class_exists(\App\Models\Device::class)) {
            return false;
        }
        try {
            return \App\Models\Device::query()->where('sysName', $sysName)->limit(2)->count() === 1;
        } catch (Throwable) {
            return false;
        }
    }

    /** Return lowercase short device name, preserving full IPv4/IPv6 strings instead of truncating at the first dot. */
    private static function deviceShortName(string $name): string
    {
        $clean = strtolower(trim($name));
        if ($clean === '') {
            return '';
        }
        if (filter_var($clean, FILTER_VALIDATE_IP) !== false) {
            return $clean;
        }

        return explode('.', $clean, 2)[0];
    }

    /**
     * Compare two device names strictly: exact full name match, or exact match of the first
     * hostname label before the first dot (preserving full IPs). Never uses substring matching
     * (so 'sw10' never matches 'sw1').
     */
    public static function peerNamesMatch(string $peerA, string $peerB): bool
    {
        $a = strtolower(trim($peerA));
        $b = strtolower(trim($peerB));
        if ($a === '' || $b === '') {
            return false;
        }
        if ($a === $b) {
            return true;
        }
        $aIsIp = filter_var($a, FILTER_VALIDATE_IP) !== false;
        $bIsIp = filter_var($b, FILTER_VALIDATE_IP) !== false;
        if ($aIsIp || $bIsIp) {
            return false;
        }
        $aShort = self::deviceShortName($a);
        $bShort = self::deviceShortName($b);

        return $aShort !== '' && $aShort === $bShort;
    }

    /**
     * Pure comparison of LLDP/CDP neighbor rows against documented Nautobot cables.
     *
     * @param list<array<string, string>> $lldpRows
     * @param list<array<string, mixed>>  $nbCables
     * @param list<string>                $upPortNames Optional list of operationally-up local port names (used to report 'Not seen').
     * @return array{matched:int,matched_via_alias:int,undocumented:list<array<string,string>>,mismatches:list<array<string,string>>,not_seen:list<array<string,string>>}
     */
    public static function compareLldpToCables(array $lldpRows, array $nbCables, array $upPortNames = []): array
    {
        $cablesByPort = [];
        foreach ($nbCables as $cb) {
            $ifName = trim((string) ($cb['name'] ?? ''));
            if ($ifName === '') {
                continue;
            }
            $cablesByPort[self::normalizeIfName($ifName)] = $cb;
        }

        $upKeySet = [];
        foreach ($upPortNames as $upName) {
            $k = self::normalizeIfName($upName);
            if ($k !== '') {
                $upKeySet[$k] = true;
            }
        }

        $matched = 0;
        $matchedViaAlias = 0;
        $undocumented = [];
        $mismatches = [];
        $seenCableKeys = [];

        foreach ($lldpRows as $row) {
            $localKey = self::normalizeIfName($row['local_port']);
            $nb = $cablesByPort[$localKey] ?? null;
            if ($nb === null) {
                $undocumented[] = $row;
                continue;
            }
            $seenCableKeys[$localKey] = true;

            $nbRemote = trim((string) ($nb['remote'] ?? ''));
            $nbDev = '';
            $nbPort = '';
            if (str_contains($nbRemote, ' : ')) {
                [$nbDev, $nbPort] = array_map('trim', explode(' : ', $nbRemote, 2));
            } elseif ($nbRemote !== '') {
                $nbDev = $nbRemote;
            }

            $rawDevMatches = self::peerNamesMatch($nbDev, $row['remote_device']);

            $rowNbUuid = strtolower(trim($row['remote_nautobot_uuid'] ?? ''));
            $nbRemoteUuid = strtolower(trim((string) ($nb['remote_device_id'] ?? '')));
            $rowNbName = trim($row['remote_nautobot_name'] ?? '');
            $hasExplicit = ($row['remote_explicit_binding'] ?? '') === '1';

            $devMatches = false;
            $viaAlias = false;

            if ($hasExplicit) {
                if ($rowNbUuid !== '' && $nbRemoteUuid !== '') {
                    // Authoritative UUID comparison: never fall back to name if bindings disagree.
                    $devMatches = ($rowNbUuid === $nbRemoteUuid);
                    $viaAlias = $devMatches && ! $rawDevMatches;
                } elseif ($rowNbName !== '' && $nbDev !== '') {
                    $devMatches = self::peerNamesMatch($rowNbName, $nbDev);
                    $viaAlias = $devMatches && ! $rawDevMatches;
                } else {
                    $devMatches = $rawDevMatches;
                }
            } else {
                $devMatches = $rawDevMatches;
                if (! $devMatches && $rowNbName !== '' && $nbDev !== '') {
                    if (self::peerNamesMatch($rowNbName, $nbDev)) {
                        $devMatches = true;
                        $viaAlias = true;
                    }
                }
            }

            $portMatches = $nbPort === '' || self::normalizeIfName($nbPort) === self::normalizeIfName($row['remote_port']);

            if ($devMatches && $portMatches) {
                $matched++;
                if ($viaAlias) {
                    $matchedViaAlias++;
                }
            } else {
                $row['nautobot_remote'] = $nbRemote !== '' ? $nbRemote : 'Documented (unknown peer)';
                $row['cable_id'] = trim((string) ($nb['cable_id'] ?? ''));
                $row['nautobot_remote_device_id'] = $nbRemoteUuid;
                $mismatches[] = $row;
            }
        }

        $notSeen = [];
        foreach ($cablesByPort as $cableKey => $cb) {
            if (isset($seenCableKeys[$cableKey])) {
                continue;
            }
            $cbOper = strtolower(trim((string) ($cb['oper_status'] ?? '')));
            if (! isset($upKeySet[$cableKey]) && $cbOper !== 'up') {
                continue;
            }
            $nbRemote = trim((string) ($cb['remote'] ?? ''));
            $notSeen[] = [
                'local_port' => trim((string) ($cb['name'] ?? '')),
                'local_port_url' => trim((string) ($cb['local_port_url'] ?? '')),
                'nautobot_remote' => $nbRemote !== '' ? $nbRemote : 'Documented (unknown peer)',
                'cable_id' => trim((string) ($cb['cable_id'] ?? '')),
                'status' => 'Not seen',
                'reason' => 'Port is up, but no LLDP/CDP neighbor was seen (many devices do not send LLDP).',
            ];
        }

        return [
            'matched' => $matched,
            'matched_via_alias' => $matchedViaAlias,
            'undocumented' => $undocumented,
            'mismatches' => $mismatches,
            'not_seen' => $notSeen,
        ];
    }

    /**
     * Format an existing Nautobot device summary with a validated http/https URL.
     *
     * @param array<string, mixed> $raw
     * @return array{id:string,name:string,url:string}
     */
    private static function formatExistingDevice(array $raw, string $baseUrl): array
    {
        $id = trim((string) ($raw['id'] ?? ''));
        $name = trim((string) ($raw['name'] ?? ($id !== '' ? $id : 'unknown')));
        $trimmedBase = rtrim(trim($baseUrl), '/');
        $url = ($id !== '' && self::isSafeHttpUrl($trimmedBase)) ? $trimmedBase.'/dcim/devices/'.rawurlencode($id).'/' : '';

        return ['id' => $id, 'name' => $name, 'url' => $url];
    }

    /**
     * Fail-closed duplicate check for a management IP on any Nautobot device or interface.
     *
     * @return array<string, mixed>|null
     */
    private function checkDuplicateDeviceIp(string $mgmtIp, string $baseUrl): ?array
    {
        $canonIp = DeviceMatcher::canonicalizeIp($mgmtIp);
        if ($canonIp === '') {
            return null;
        }
        // Always query IPAM across both Nautobot 2.x and 3.x (never /api/dcim/devices/?q=<ip>, which searches text fields).
        $ipRes = $this->client->listEndpoint('/api/ipam/ip-addresses/', [
            'address' => $canonIp,
            'depth' => 1,
            'limit' => 10,
        ]);
        if (empty($ipRes['available'])) {
            return [
                'ok' => false,
                'message' => 'Could not check for duplicate management IP in Nautobot: '.($ipRes['error'] ?? 'API unavailable').'. Nothing was created.',
            ];
        }
        foreach ($ipRes['items'] as $ipObj) {
            if (! is_array($ipObj)) {
                continue;
            }
            $objAddr = DeviceMatcher::canonicalizeIp((string) ($ipObj['address'] ?? ''));
            if ($objAddr !== $canonIp) {
                continue;
            }
            if (is_array($ipObj['device'] ?? null) && (! empty($ipObj['device']['id']) || ! empty($ipObj['device']['name']))) {
                $existing = self::formatExistingDevice($ipObj['device'], $baseUrl);

                return [
                    'ok' => false,
                    'conflict' => true,
                    'existing_device' => $existing,
                    'message' => "A device with IP {$canonIp} already exists in Nautobot ({$existing['name']}).",
                ];
            }
            if (is_array($ipObj['assigned_object']['device'] ?? null) && (! empty($ipObj['assigned_object']['device']['id']) || ! empty($ipObj['assigned_object']['device']['name']))) {
                $existing = self::formatExistingDevice($ipObj['assigned_object']['device'], $baseUrl);

                return [
                    'ok' => false,
                    'conflict' => true,
                    'existing_device' => $existing,
                    'message' => "A device with IP {$canonIp} already exists in Nautobot ({$existing['name']}).",
                ];
            }
            if (is_array($ipObj['interfaces'] ?? null)) {
                foreach ($ipObj['interfaces'] as $embIf) {
                    if (is_array($embIf['device'] ?? null) && (! empty($embIf['device']['id']) || ! empty($embIf['device']['name']))) {
                        $existing = self::formatExistingDevice($embIf['device'], $baseUrl);

                        return [
                            'ok' => false,
                            'conflict' => true,
                            'existing_device' => $existing,
                            'message' => "A device with IP {$canonIp} already exists in Nautobot ({$existing['name']}).",
                        ];
                    }
                }
            }
            $ipId = trim((string) ($ipObj['id'] ?? ''));
            if ($ipId === '') {
                continue;
            }
            $devRes = $this->client->listEndpoint('/api/dcim/devices/', ['ip_addresses' => $ipId, 'limit' => 5]);
            if (empty($devRes['available'])) {
                return [
                    'ok' => false,
                    'message' => 'Could not check for duplicate management IP in Nautobot: '.($devRes['error'] ?? 'API unavailable').'. Nothing was created.',
                ];
            }
            if (count($devRes['items']) > 0) {
                $existing = self::formatExistingDevice($devRes['items'][0], $baseUrl);

                return [
                    'ok' => false,
                    'conflict' => true,
                    'existing_device' => $existing,
                    'message' => "A device with IP {$canonIp} already exists in Nautobot ({$existing['name']}).",
                ];
            }
            $ifRes = $this->client->listEndpoint('/api/dcim/interfaces/', ['ip_addresses' => $ipId, 'depth' => 1, 'limit' => 5]);
            if (empty($ifRes['available'])) {
                return [
                    'ok' => false,
                    'message' => 'Could not check for duplicate management IP in Nautobot: '.($ifRes['error'] ?? 'API unavailable').'. Nothing was created.',
                ];
            }
            foreach ($ifRes['items'] as $ifObj) {
                if (is_array($ifObj['device'] ?? null) && (! empty($ifObj['device']['id']) || ! empty($ifObj['device']['name']))) {
                    $existing = self::formatExistingDevice($ifObj['device'], $baseUrl);

                    return [
                        'ok' => false,
                        'conflict' => true,
                        'existing_device' => $existing,
                        'message' => "An interface with IP {$canonIp} already exists on {$existing['name']} in Nautobot.",
                    ];
                }
            }
        }

        return null;
    }

    /**
     * 1-click create a Nautobot Cable from an undocumented LibreNMS LLDP/CDP neighbor.
     * Defaults to 'Planned' (observed/unvalidated until physical patch path is verified).
     *
     * @return array<string, mixed>
     */
    public function createCableFromLldp(
        object $lnmsDevice,
        string $localIfName,
        string $remoteDeviceName,
        string $remotePortName,
        string $protocol = 'LLDP',
        string $status = 'Planned'
    ): array {
        $localIfName = trim($localIfName);
        $remoteDeviceName = trim($remoteDeviceName);
        $remotePortName = trim($remotePortName);
        if ($localIfName === '' || $remoteDeviceName === '' || $remotePortName === '') {
            return ['ok' => false, 'message' => 'Missing local interface, remote device, or remote port.'];
        }

        $localMatch = $this->matcher->find($lnmsDevice);
        $localLabel = trim((string) ($localMatch['device']['name'] ?? $lnmsDevice->hostname ?? 'local device'));
        if ($localMatch['device'] === null) {
            return ['ok' => false, 'message' => self::formatUnmatchedDeviceMessage('Local', $localLabel, $localMatch)];
        }
        if (empty($localMatch['write_safe'])) {
            return ['ok' => false, 'message' => "Refusing to create cable: local device '{$localLabel}' match is not write-safe (".($localMatch['confidence_reason'] ?? 'uncertain match').').'];
        }
        $localDevUuid = (string) ($localMatch['device']['id'] ?? '');
        $localDevName = (string) ($localMatch['device']['name'] ?? $lnmsDevice->hostname ?? '');

        $localIfs = $this->listInterfaces($localDevUuid, 300);
        if (empty($localIfs['available']) || ! empty($localIfs['truncated'])) {
            $why = ! empty($localIfs['truncated']) ? 'interface list was truncated' : ($localIfs['error'] ?? 'API request failed');

            return ['ok' => false, 'message' => "Refusing to create cable: could not load complete interface list for local device '{$localDevName}' ({$why})."];
        }
        $localIf = self::matchInterface($localIfs['items'], $localIfName, '');
        if ($localIf === null || empty($localIf['id'])) {
            return ['ok' => false, 'message' => "Local interface '{$localIfName}' not found on {$localDevName} in Nautobot."];
        }
        if (strcasecmp(trim((string) ($localIf['name'] ?? '')), $localIfName) !== 0) {
            return ['ok' => false, 'message' => "Refusing to create cable: local interface '{$localIfName}' did not match an exact interface name on '{$localDevName}' (matched '{$localIf['name']}')."];
        }
        if (! empty($localIf['cable'])) {
            return ['ok' => false, 'message' => "Local interface '{$localIfName}' already has a cable in Nautobot."];
        }

        $remoteIsIp = filter_var($remoteDeviceName, FILTER_VALIDATE_IP) !== false;
        $resolvedRemoteLnms = null;
        $remoteStub = (object) [
            'hostname' => $remoteDeviceName,
            'sysName' => $remoteDeviceName,
            'ip' => $remoteIsIp ? $remoteDeviceName : '',
            'serial' => '',
        ];
        if ($remoteIsIp) {
            $peerLookup = $this->resolveRemoteLldpPeerByIp($lnmsDevice, $localIfName, $remoteDeviceName, $remotePortName);
            if ($peerLookup['error'] !== null) {
                return ['ok' => false, 'message' => $peerLookup['error']];
            }
            if ($peerLookup['device'] !== null) {
                $remoteStub = $peerLookup['device'];
                $resolvedRemoteLnms = $peerLookup['device'];
            }
        }
        $remoteMatch = $this->matcher->find($remoteStub);
        $remoteLabel = trim((string) ($remoteMatch['device']['name'] ?? $remoteDeviceName));
        if ($remoteMatch['device'] === null) {
            $isPlainNotFound = trim((string) ($remoteMatch['error'] ?? '')) === ''
                && empty($remoteMatch['ambiguous'])
                && empty($remoteMatch['broken_binding'])
                && (($remoteMatch['error_type'] ?? 'not_found') === 'not_found');
            if (! $isPlainNotFound) {
                return ['ok' => false, 'message' => self::formatUnmatchedDeviceMessage('Remote', $remoteDeviceName, $remoteMatch)];
            }
            $remoteLnms = $resolvedRemoteLnms ?? $this->lookupRemoteLnmsPeer($lnmsDevice, $localIfName, $remoteDeviceName, $remotePortName);
            $remoteDeviceId = ($remoteLnms !== null && (int) ($remoteLnms->device_id ?? 0) > 0)
                ? (int) $remoteLnms->device_id
                : null;

            return self::buildRemoteNotFoundResult(
                self::formatUnmatchedDeviceMessage('Remote', $remoteDeviceName, $remoteMatch),
                $remoteDeviceId,
                $remoteDeviceName,
                $this->client->baseUrl()
            );
        }
        if (empty($remoteMatch['write_safe'])) {
            return ['ok' => false, 'message' => "Refusing to create cable: remote device '{$remoteLabel}' match is not write-safe (".($remoteMatch['confidence_reason'] ?? 'uncertain match').').'];
        }
        $remoteDevUuid = (string) ($remoteMatch['device']['id'] ?? '');
        $remoteNbName = (string) ($remoteMatch['device']['name'] ?? $remoteDeviceName);

        $remoteIfs = $this->listInterfaces($remoteDevUuid, 300);
        if (empty($remoteIfs['available']) || ! empty($remoteIfs['truncated'])) {
            $why = ! empty($remoteIfs['truncated']) ? 'interface list was truncated' : ($remoteIfs['error'] ?? 'API request failed');

            return ['ok' => false, 'message' => "Refusing to create cable: could not load complete interface list for remote device '{$remoteNbName}' ({$why})."];
        }
        $remoteIf = self::matchInterface($remoteIfs['items'], $remotePortName, '');
        if ($remoteIf === null || empty($remoteIf['id'])) {
            return ['ok' => false, 'message' => "Remote interface '{$remotePortName}' not found on {$remoteNbName} in Nautobot."];
        }
        if (strcasecmp(trim((string) ($remoteIf['name'] ?? '')), $remotePortName) !== 0) {
            return ['ok' => false, 'message' => "Refusing to create cable: remote interface '{$remotePortName}' did not match an exact interface name on '{$remoteNbName}' (matched '{$remoteIf['name']}')."];
        }
        if (! empty($remoteIf['cable'])) {
            return ['ok' => false, 'message' => "Remote interface '{$remotePortName}' on {$remoteNbName} already has a cable in Nautobot."];
        }

        $protoTag = strtoupper(trim($protocol)) ?: 'LLDP';
        $cleanStatus = in_array(trim($status), ['Planned', 'Connected'], true) ? trim($status) : 'Planned';
        $prefix = $cleanStatus === 'Planned' ? "[{$protoTag} Observed]" : $protoTag.':';
        $label = "{$prefix} {$localDevName} {$localIfName} <-> {$remoteNbName} {$remotePortName}";

        return $this->createCable([
            'termination_a_type' => 'dcim.interface',
            'termination_a_id' => (string) $localIf['id'],
            'termination_b_type' => 'dcim.interface',
            'termination_b_id' => (string) $remoteIf['id'],
            'label' => $label,
            'status' => $cleanStatus,
        ], (int) ($lnmsDevice->device_id ?? 0));
    }

    /**
     * Nautobot only permits modifying cable terminations in place starting in 3.2.0.
     * Versions 2.x, 3.0.x, and 3.1.x always reject termination changes in `Cable.clean`.
     */
    public static function versionSupportsCableTerminationUpdate(string $version): bool
    {
        $clean = ltrim(trim($version), 'vV');
        if (preg_match('/^(\d+)\.(\d+)/', $clean, $m) !== 1) {
            return false;
        }
        $major = (int) $m[1];
        $minor = (int) $m[2];

        return $major > 3 || ($major === 3 && $minor >= 2);
    }

    /**
     * Reconcile an existing Nautobot cable on `$localIfName` to match the live LLDP/CDP neighbor.
     * Updates the remote termination in place via Nautobot 3.2+ structured PATCH (preserving cable UUID,
     * label, type, color, length, status, comments, and tags). Never deletes the existing cable.
     *
     * @return array<string, mixed>
     */
    public function reconcileCableFromLldp(
        object $lnmsDevice,
        string $localIfName,
        string $remoteDeviceName,
        string $remotePortName,
        string $protocol = 'LLDP',
        string $expectedCableId = ''
    ): array {
        $localIfName = trim($localIfName);
        $remoteDeviceName = trim($remoteDeviceName);
        $remotePortName = trim($remotePortName);
        $expectedCableId = trim($expectedCableId);
        if ($localIfName === '' || $remoteDeviceName === '' || $remotePortName === '') {
            return ['ok' => false, 'message' => 'Missing local interface, remote device, or remote port.'];
        }
        if ($expectedCableId !== '' && ! DeviceMatcher::isUuid($expectedCableId)) {
            return ['ok' => false, 'message' => 'Invalid cable ID.'];
        }
        $nbVersion = $this->client->detectVersion();
        if (! self::versionSupportsCableTerminationUpdate($nbVersion)) {
            return [
                'ok' => false,
                'unsupported_version' => true,
                'nautobot_version' => $nbVersion,
                'message' => "In-place cable termination updates require Nautobot 3.2 or newer (detected {$nbVersion}). On earlier versions, delete and recreate the cable in Nautobot manually.",
            ];
        }

        $localMatch = $this->matcher->find($lnmsDevice);
        $localLabel = trim((string) ($localMatch['device']['name'] ?? $lnmsDevice->hostname ?? 'local device'));
        if ($localMatch['device'] === null) {
            return ['ok' => false, 'message' => self::formatUnmatchedDeviceMessage('Local', $localLabel, $localMatch, 'update cable')];
        }
        if (empty($localMatch['write_safe'])) {
            return ['ok' => false, 'message' => "Refusing to update cable: local device '{$localLabel}' match is not write-safe (".($localMatch['confidence_reason'] ?? 'uncertain match').').'];
        }
        $localDevUuid = (string) ($localMatch['device']['id'] ?? '');
        $localDevName = (string) ($localMatch['device']['name'] ?? $lnmsDevice->hostname ?? '');

        $localIfs = $this->listInterfaces($localDevUuid, 300);
        if (empty($localIfs['available']) || ! empty($localIfs['truncated'])) {
            $why = ! empty($localIfs['truncated']) ? 'interface list was truncated' : ($localIfs['error'] ?? 'API request failed');

            return ['ok' => false, 'message' => "Refusing to update cable: could not load complete interface list for local device '{$localDevName}' ({$why})."];
        }
        $localIf = self::matchInterface($localIfs['items'], $localIfName, '');
        if ($localIf === null || empty($localIf['id'])) {
            return ['ok' => false, 'message' => "Local interface '{$localIfName}' not found on {$localDevName} in Nautobot."];
        }
        if (strcasecmp(trim((string) ($localIf['name'] ?? '')), $localIfName) !== 0) {
            return ['ok' => false, 'message' => "Refusing to update cable: local interface '{$localIfName}' did not match an exact interface name on '{$localDevName}' (matched '{$localIf['name']}')."];
        }
        $localIfId = (string) $localIf['id'];
        if (empty($localIf['cable'])) {
            return ['ok' => false, 'conflict' => true, 'message' => "Local interface '{$localIfName}' no longer has a cable in Nautobot. Refresh and use Document in Nautobot instead."];
        }
        $cableId = is_array($localIf['cable']) ? trim((string) ($localIf['cable']['id'] ?? '')) : trim((string) $localIf['cable']);
        if ($cableId === '' || ! DeviceMatcher::isUuid($cableId)) {
            return ['ok' => false, 'message' => "Could not determine valid cable UUID for local interface '{$localIfName}'."];
        }
        if ($expectedCableId !== '' && strcasecmp($cableId, $expectedCableId) !== 0) {
            return ['ok' => false, 'conflict' => true, 'message' => "Cable on '{$localIfName}' changed since the page loaded. Refresh and try again."];
        }

        $detail = $this->loadCableWithTerminations($cableId);
        if ($detail === null) {
            return ['ok' => false, 'message' => "Could not load existing cable '{$cableId}' from Nautobot. Nothing was changed."];
        }
        if (! self::cableDetailBelongsToDevice($detail, $localDevUuid)) {
            return ['ok' => false, 'forbidden' => true, 'message' => 'Cable does not terminate on this device.'];
        }
        $sideBList = is_array($detail['side_b'] ?? null) ? $detail['side_b'] : [];
        if (! empty($detail['is_breakout']) || count($sideBList) > 1) {
            return ['ok' => false, 'cable_id' => $cableId, 'message' => 'Refusing to update cable: breakout or multi-termination cables cannot be reassigned automatically.'];
        }
        $sideA = is_array($detail['side_a'] ?? null) ? $detail['side_a'] : [];
        $sideB = is_array($sideBList[0] ?? null) ? $sideBList[0] : [];
        $onSideA = strcasecmp((string) ($sideA['termination_id'] ?? ''), $localIfId) === 0;
        $onSideB = strcasecmp((string) ($sideB['termination_id'] ?? ''), $localIfId) === 0;
        if ($onSideA === $onSideB) {
            return ['ok' => false, 'cable_id' => $cableId, 'message' => "Refusing to update cable: could not unambiguously identify which cable side connects to '{$localIfName}'."];
        }
        $localSlot = $onSideA ? $sideA : $sideB;
        $peerSlot = $onSideA ? $sideB : $sideA;
        $peerSide = $onSideA ? 'b' : 'a';

        $localTermType = strtolower(trim((string) ($localSlot['termination_type'] ?? '')));
        $peerTermType = strtolower(trim((string) ($peerSlot['termination_type'] ?? '')));
        if ($localTermType !== 'dcim.interface' || $peerTermType !== 'dcim.interface') {
            $shownType = $peerTermType !== '' ? $peerTermType : ($localTermType !== '' ? $localTermType : 'unknown');

            return ['ok' => false, 'cable_id' => $cableId, 'message' => "Refusing to update cable: only direct interface-to-interface cables can be updated automatically (termination type is '{$shownType}')."];
        }

        $before = [
            'cable_id' => $cableId,
            'local_interface' => $localIfName,
            'remote_device' => (string) ($peerSlot['device'] ?? ''),
            'remote_device_id' => (string) ($peerSlot['device_id'] ?? ''),
            'remote_port' => (string) ($peerSlot['port'] ?? ''),
            'termination_side' => strtoupper($peerSide),
            'label' => (string) ($detail['label'] ?? ''),
            'type' => (string) ($detail['type'] ?? ''),
            'color' => (string) ($detail['color'] ?? ''),
            'length' => (string) ($detail['length'] ?? ''),
            'length_unit' => (string) ($detail['length_unit'] ?? ''),
            'status' => (string) ($detail['status'] ?? ''),
        ];

        $remoteIsIp = filter_var($remoteDeviceName, FILTER_VALIDATE_IP) !== false;
        $resolvedRemoteLnms = null;
        $remoteStub = (object) [
            'hostname' => $remoteDeviceName,
            'sysName' => $remoteDeviceName,
            'ip' => $remoteIsIp ? $remoteDeviceName : '',
            'serial' => '',
        ];
        // Resolve the live link's LibreNMS device for BOTH hostnames and IPs so pinned UUID bindings
        // and device_id-keyed device_map entries always win over same-named decoy devices in Nautobot.
        $peerLookup = $this->resolveRemoteLldpPeer($lnmsDevice, $localIfName, $remoteDeviceName, $remotePortName);
        if ($peerLookup['error'] !== null) {
            return ['ok' => false, 'cable_id' => $cableId, 'message' => $peerLookup['error']];
        }
        if ($peerLookup['device'] !== null) {
            $remoteStub = $peerLookup['device'];
            $resolvedRemoteLnms = $peerLookup['device'];
        }
        $remoteMatch = $this->matcher->find($remoteStub);
        $remoteLabel = trim((string) ($remoteMatch['device']['name'] ?? $remoteDeviceName));
        if ($remoteMatch['device'] === null) {
            $isPlainNotFound = trim((string) ($remoteMatch['error'] ?? '')) === ''
                && empty($remoteMatch['ambiguous'])
                && empty($remoteMatch['broken_binding'])
                && (($remoteMatch['error_type'] ?? 'not_found') === 'not_found');
            if (! $isPlainNotFound) {
                return ['ok' => false, 'cable_id' => $cableId, 'message' => self::formatUnmatchedDeviceMessage('Remote', $remoteDeviceName, $remoteMatch, 'update cable')];
            }
            $remoteLnms = $resolvedRemoteLnms ?? $this->lookupRemoteLnmsPeer($lnmsDevice, $localIfName, $remoteDeviceName, $remotePortName);
            $remoteDeviceId = ($remoteLnms !== null && (int) ($remoteLnms->device_id ?? 0) > 0)
                ? (int) $remoteLnms->device_id
                : null;

            return self::buildRemoteNotFoundResult(
                self::formatUnmatchedDeviceMessage('Remote', $remoteDeviceName, $remoteMatch, 'update cable'),
                $remoteDeviceId,
                $remoteDeviceName,
                $this->client->baseUrl()
            ) + ['cable_id' => $cableId];
        }
        if (empty($remoteMatch['write_safe'])) {
            return ['ok' => false, 'cable_id' => $cableId, 'message' => "Refusing to update cable: remote device '{$remoteLabel}' match is not write-safe (".($remoteMatch['confidence_reason'] ?? 'uncertain match').').'];
        }
        $remoteDevUuid = (string) ($remoteMatch['device']['id'] ?? '');
        $remoteNbName = (string) ($remoteMatch['device']['name'] ?? $remoteDeviceName);

        $remoteIfs = $this->listInterfaces($remoteDevUuid, 300);
        if (empty($remoteIfs['available']) || ! empty($remoteIfs['truncated'])) {
            $why = ! empty($remoteIfs['truncated']) ? 'interface list was truncated' : ($remoteIfs['error'] ?? 'API request failed');

            return ['ok' => false, 'cable_id' => $cableId, 'message' => "Refusing to update cable: could not load complete interface list for remote device '{$remoteNbName}' ({$why})."];
        }
        $remoteIf = self::matchInterface($remoteIfs['items'], $remotePortName, '');
        if ($remoteIf === null || empty($remoteIf['id'])) {
            return ['ok' => false, 'cable_id' => $cableId, 'message' => "Remote interface '{$remotePortName}' not found on {$remoteNbName} in Nautobot."];
        }
        if (strcasecmp(trim((string) ($remoteIf['name'] ?? '')), $remotePortName) !== 0) {
            return ['ok' => false, 'cable_id' => $cableId, 'message' => "Refusing to update cable: remote interface '{$remotePortName}' did not match an exact interface name on '{$remoteNbName}' (matched '{$remoteIf['name']}')."];
        }
        $remoteIfId = (string) $remoteIf['id'];
        if (strcasecmp($localIfId, $remoteIfId) === 0) {
            return ['ok' => false, 'cable_id' => $cableId, 'message' => 'Refusing to update cable: cannot cable an interface to itself.'];
        }
        if (strcasecmp((string) ($peerSlot['termination_id'] ?? ''), $remoteIfId) === 0) {
            return [
                'ok' => true,
                'noop' => true,
                'cable_id' => $cableId,
                'message' => "Cable on '{$localIfName}' already connects to {$remoteNbName} : {$remotePortName} in Nautobot.",
                'before' => $before,
                'after' => $before,
            ];
        }
        if (! empty($remoteIf['cable'])) {
            $occCab = is_array($remoteIf['cable']) ? $remoteIf['cable'] : [];
            $occCabLabel = trim((string) ($occCab['label'] ?? $occCab['display'] ?? ''));
            $occCabId = trim((string) ($occCab['id'] ?? (is_string($remoteIf['cable']) ? $remoteIf['cable'] : '')));
            $occEp = is_array($remoteIf['connected_endpoint'] ?? null) ? $remoteIf['connected_endpoint'] : null;
            $occPeer = '';
            if ($occEp !== null) {
                $epDev = trim((string) ($occEp['device']['name'] ?? $occEp['device']['display'] ?? $occEp['circuit']['cid'] ?? ''));
                $epPort = trim((string) ($occEp['name'] ?? $occEp['display'] ?? ''));
                $occPeer = ($epDev !== '' && $epPort !== '') ? "{$epDev} : {$epPort}" : ($epDev !== '' ? $epDev : $epPort);
            }
            $occDetails = [];
            if ($occCabLabel !== '') {
                $occDetails[] = "cable '{$occCabLabel}'";
            } elseif ($occCabId !== '') {
                $occDetails[] = "cable {$occCabId}";
            }
            if ($occPeer !== '') {
                $occDetails[] = "to {$occPeer}";
            }
            $occSuffix = $occDetails !== [] ? ' ('.implode(' ', $occDetails).')' : '';

            return [
                'ok' => false,
                'conflict' => true,
                'cable_id' => $cableId,
                'message' => "Refusing to update cable: target interface '{$remotePortName}' on {$remoteNbName} is already cabled{$occSuffix}.",
                'before' => $before,
            ];
        }

        // Update the remote termination in place via Nautobot 3.2+ structured PATCH (preserves cable UUID & metadata).
        $adapter = $this->client->adapter();
        $patchPayload = $adapter->cableTerminationPatch($peerSide, 1, 'dcim.interface', $remoteIfId);
        $res = $this->client->patch('/api/dcim/cables/'.rawurlencode($cableId).'/', $patchPayload);
        if (! $res['ok']) {
            $status = (int) ($res['status'] ?? 0);
            $err = (string) ($res['error'] ?? 'unknown error');
            $suffix = ($status >= 400 && $status < 500)
                ? 'Existing cable was left unchanged.'
                : 'Outcome is unknown; refresh and check the cable in Nautobot before retrying.';

            return [
                'ok' => false,
                'conflict' => ($status === 409),
                'cable_id' => $cableId,
                'message' => "Failed to update cable termination in Nautobot: {$err}. {$suffix}",
                'before' => $before,
            ];
        }

        $after = [
            'cable_id' => $cableId,
            'local_interface' => $localIfName,
            'remote_device' => $remoteNbName,
            'remote_device_id' => $remoteDevUuid,
            'remote_port' => $remotePortName,
            'termination_side' => strtoupper($peerSide),
            'label' => (string) ($detail['label'] ?? ''),
            'type' => (string) ($detail['type'] ?? ''),
            'color' => (string) ($detail['color'] ?? ''),
            'length' => (string) ($detail['length'] ?? ''),
            'length_unit' => (string) ($detail['length_unit'] ?? ''),
            'status' => (string) ($detail['status'] ?? ''),
        ];
        $this->forgetDeviceCache((int) ($lnmsDevice->device_id ?? 0));

        return [
            'ok' => true,
            'cable_id' => $cableId,
            'message' => "Updated cable on '{$localIfName}' to {$remoteNbName} : {$remotePortName} in Nautobot.",
            'before' => $before,
            'after' => $after,
        ];
    }

    /**
     * Batch-document multiple undocumented LLDP/CDP neighbor links as Nautobot cables (default 'Planned' / observed).
     *
     * @param list<array{local_interface:string,remote_device:string,remote_port:string,protocol?:string}> $links
     * @return array{ok:bool,created:int,failed:int,errors:list<string>,message:string}
     */
    public function bulkCreateCablesFromLldp(object $lnmsDevice, array $links, string $status = 'Planned'): array
    {
        $created = 0;
        $errors = [];
        foreach ($links as $lnk) {
            if (! is_array($lnk)) {
                continue;
            }
            $res = $this->createCableFromLldp(
                $lnmsDevice,
                (string) ($lnk['local_interface'] ?? ''),
                (string) ($lnk['remote_device'] ?? ''),
                (string) ($lnk['remote_port'] ?? ''),
                (string) ($lnk['protocol'] ?? 'LLDP'),
                $status
            );
            if ($res['ok']) {
                $created++;
            } else {
                $errors[] = ((string) ($lnk['local_interface'] ?? '?')).': '.$res['message'];
            }
        }
        $failed = count($errors);

        return [
            'ok' => $created > 0 || $failed === 0,
            'created' => $created,
            'failed' => $failed,
            'errors' => array_slice($errors, 0, 10),
            'message' => "Created {$created} cable(s) in Nautobot as {$status}".($failed > 0 ? " ({$failed} failed)." : '.'),
        ];
    }

    /**
     * Format a clear error message when DeviceMatcher::find() returned no device.
     *
     * @param array<string, mixed> $match
     */
    private static function formatUnmatchedDeviceMessage(string $side, string $label, array $match, string $action = 'create cable'): string
    {
        $lowerSide = strtolower($side);
        $error = trim((string) ($match['error'] ?? ''));
        if ($error !== '') {
            return "Refusing to {$action}: {$lowerSide} device '{$label}' lookup failed ({$error}).";
        }
        if (! empty($match['ambiguous'])) {
            $reason = trim((string) ($match['confidence_reason'] ?? 'multiple matches'));

            return "Refusing to {$action}: {$lowerSide} device '{$label}' match is ambiguous ({$reason}).";
        }
        if (! empty($match['broken_binding'])) {
            $reason = trim((string) ($match['confidence_reason'] ?? 'pinned binding missing'));

            return "Refusing to {$action}: {$lowerSide} device '{$label}' has a broken pinned binding ({$reason}).";
        }

        return "{$side} device '{$label}' not found in Nautobot.";
    }

    /**
     * Resolve an LLDP remote neighbor (hostname or IP) to a single LibreNMS Device record so pinned UUID
     * bindings, device_map entries keyed by device_id, sysName, and serial checks are honored.
     * Fails closed when multiple LibreNMS devices match.
     *
     * @return array{device:?object,error:?string}
     */
    private function resolveRemoteLldpPeer(
        object $lnmsDevice,
        string $localIfName,
        string $remoteDeviceName,
        string $remotePortName
    ): array {
        $cols = ['device_id', 'hostname', 'sysName', 'ip', 'serial'];
        $localDeviceId = (int) ($lnmsDevice->device_id ?? 0);
        $isIp = filter_var($remoteDeviceName, FILTER_VALIDATE_IP) !== false;
        $kind = $isIp ? 'IP' : 'neighbor';

        if ($localDeviceId > 0 && class_exists(\App\Models\Link::class) && class_exists(\App\Models\Device::class)) {
            try {
                $links = \App\Models\Link::query()
                    ->where('local_device_id', $localDeviceId)
                    ->where('active', 1)
                    ->where('remote_device_id', '>', 0)
                    ->with([
                        'port:port_id,ifName,ifDescr',
                        'remoteDevice:device_id,hostname,sysName,ip,serial',
                        'remotePort:port_id,ifName,ifDescr',
                    ])
                    ->get();
                $byId = [];
                foreach ($links as $lnk) {
                    $lPort = trim((string) ($lnk->port?->ifName ?: $lnk->port?->ifDescr ?: ''));
                    $rHost = trim((string) ($lnk->remoteDevice?->hostname ?: $lnk->remote_hostname ?: ''));
                    $rSys = trim((string) ($lnk->remoteDevice?->sysName ?? ''));
                    $rPort = trim((string) ($lnk->remotePort?->ifName ?: $lnk->remotePort?->ifDescr ?: $lnk->remote_port ?: ''));
                    if (
                        strcasecmp($lPort, $localIfName) === 0
                        && strcasecmp($rPort, $remotePortName) === 0
                        && (
                            strcasecmp($rHost, $remoteDeviceName) === 0
                            || ($rSys !== '' && strcasecmp($rSys, $remoteDeviceName) === 0)
                            || strcasecmp(trim((string) ($lnk->remote_hostname ?? '')), $remoteDeviceName) === 0
                        )
                        && $lnk->remoteDevice !== null
                    ) {
                        $byId[(int) $lnk->remoteDevice->device_id] = $lnk->remoteDevice;
                    }
                }
                if (count($byId) === 1) {
                    return ['device' => array_values($byId)[0], 'error' => null];
                }
                if (count($byId) > 1) {
                    return [
                        'device' => null,
                        'error' => "Refusing to update cable: remote {$kind} '{$remoteDeviceName}' matches multiple LibreNMS devices (".implode(', ', array_keys($byId)).').',
                    ];
                }
            } catch (Throwable) {
            }
        }

        if (! class_exists(\App\Models\Device::class)) {
            return ['device' => null, 'error' => null];
        }

        $ids = [];
        try {
            $hostIds = \App\Models\Device::query()->where('hostname', $remoteDeviceName)->limit(2)->pluck('device_id')->all();
            foreach ($hostIds as $id) {
                if ((int) $id > 0) {
                    $ids[(int) $id] = true;
                }
            }
        } catch (Throwable) {
        }

        if ($isIp && class_exists(\Illuminate\Support\Facades\DB::class)) {
            $packed = @inet_pton($remoteDeviceName);
            if ($packed !== false) {
                try {
                    $ipIds = \Illuminate\Support\Facades\DB::table('devices')->where('ip', $packed)->limit(2)->pluck('device_id')->all();
                    foreach ($ipIds as $id) {
                        if ((int) $id > 0) {
                            $ids[(int) $id] = true;
                        }
                    }
                } catch (Throwable) {
                }
            }
        }

        if ($ids === [] && ! $isIp) {
            try {
                $sysIds = \App\Models\Device::query()->where('sysName', $remoteDeviceName)->limit(2)->pluck('device_id')->all();
                foreach ($sysIds as $id) {
                    if ((int) $id > 0) {
                        $ids[(int) $id] = true;
                    }
                }
            } catch (Throwable) {
            }
        }

        if (count($ids) > 1) {
            return [
                'device' => null,
                'error' => "Refusing to update cable: remote {$kind} '{$remoteDeviceName}' matches multiple LibreNMS devices (".implode(', ', array_keys($ids)).').',
            ];
        }
        if (count($ids) === 1) {
            try {
                $dev = \App\Models\Device::query()->where('device_id', (int) array_key_first($ids))->first($cols);
                if ($dev !== null) {
                    return ['device' => $dev, 'error' => null];
                }
            } catch (Throwable) {
            }
        }

        return ['device' => null, 'error' => null];
    }

    /**
     * Resolve an IP-based LLDP remote neighbor to a single LibreNMS Device record so pinned UUID bindings,
     * device_map entries, sysName, and serial checks are honored. Fails closed when multiple devices match.
     *
     * @return array{device:?object,error:?string}
     */
    private function resolveRemoteLldpPeerByIp(
        object $lnmsDevice,
        string $localIfName,
        string $remoteIp,
        string $remotePortName
    ): array {
        $cols = ['device_id', 'hostname', 'sysName', 'ip', 'serial'];
        $localDeviceId = (int) ($lnmsDevice->device_id ?? 0);

        if ($localDeviceId > 0 && class_exists(\App\Models\Link::class) && class_exists(\App\Models\Device::class)) {
            try {
                $links = \App\Models\Link::query()
                    ->where('local_device_id', $localDeviceId)
                    ->where('active', 1)
                    ->where('remote_device_id', '>', 0)
                    ->with([
                        'port:port_id,ifName,ifDescr',
                        'remoteDevice:device_id,hostname,sysName,ip,serial',
                        'remotePort:port_id,ifName,ifDescr',
                    ])
                    ->get();
                $byId = [];
                foreach ($links as $lnk) {
                    $lPort = trim((string) ($lnk->port?->ifName ?: $lnk->port?->ifDescr ?: ''));
                    $rHost = trim((string) ($lnk->remoteDevice?->hostname ?: $lnk->remote_hostname ?: ''));
                    $rPort = trim((string) ($lnk->remotePort?->ifName ?: $lnk->remotePort?->ifDescr ?: $lnk->remote_port ?: ''));
                    if (
                        strcasecmp($lPort, $localIfName) === 0
                        && strcasecmp($rPort, $remotePortName) === 0
                        && ($rHost === $remoteIp || trim((string) ($lnk->remote_hostname ?? '')) === $remoteIp)
                        && $lnk->remoteDevice !== null
                    ) {
                        $byId[(int) $lnk->remoteDevice->device_id] = $lnk->remoteDevice;
                    }
                }
                if (count($byId) === 1) {
                    return ['device' => array_values($byId)[0], 'error' => null];
                }
                if (count($byId) > 1) {
                    return [
                        'device' => null,
                        'error' => "Refusing to create cable: remote IP '{$remoteIp}' matches multiple LibreNMS devices (".implode(', ', array_keys($byId)).').',
                    ];
                }
            } catch (Throwable) {
            }
        }

        if (! class_exists(\App\Models\Device::class)) {
            return ['device' => null, 'error' => null];
        }

        try {
            $byHost = \App\Models\Device::query()->where('hostname', $remoteIp)->get($cols);
            if ($byHost->count() === 1) {
                return ['device' => $byHost->first(), 'error' => null];
            }
            if ($byHost->count() > 1) {
                $ids = $byHost->pluck('device_id')->map(static fn ($v): string => (string) $v)->all();

                return [
                    'device' => null,
                    'error' => "Refusing to create cable: remote IP '{$remoteIp}' matches multiple LibreNMS devices (".implode(', ', $ids).').',
                ];
            }
        } catch (Throwable) {
        }

        $packed = @inet_pton($remoteIp);
        if ($packed !== false && class_exists(\Illuminate\Support\Facades\DB::class)) {
            try {
                $ids = \Illuminate\Support\Facades\DB::table('devices')
                    ->where('ip', $packed)
                    ->pluck('device_id')
                    ->map(static fn ($v): int => (int) $v)
                    ->filter(static fn (int $v): bool => $v > 0)
                    ->values()
                    ->all();
                if (count($ids) === 1) {
                    $dev = \App\Models\Device::query()->where('device_id', $ids[0])->first($cols);
                    if ($dev !== null) {
                        return ['device' => $dev, 'error' => null];
                    }
                } elseif (count($ids) > 1) {
                    return [
                        'device' => null,
                        'error' => "Refusing to create cable: remote IP '{$remoteIp}' matches multiple LibreNMS devices (".implode(', ', $ids).').',
                    ];
                }
            } catch (Throwable) {
            }
        }

        return ['device' => null, 'error' => null];
    }

    /**
     * Detect suspected hardware replacement (serial change, model change, or stack member change).
     *
     * @param array<string, mixed>      $nbDevice
     * @param list<array<string,mixed>> $vcPeers
     * @return array<string, mixed>|null
     */
    public static function detectHardwareReplacement(array $nbDevice, object $lnmsDevice, array $vcPeers = [], ?array $vcReconciliation = null): ?array
    {
        $nbSerial = trim((string) ($nbDevice['serial'] ?? ''));
        $lnmsSerial = trim((string) ($lnmsDevice->serial ?? ''));
        $nbModel = trim((string) ($nbDevice['model'] ?? ''));
        $lnmsModel = trim((string) ($lnmsDevice->hardware ?? ''));

        $reasons = [];
        $targets = [];
        $positionUncertain = false;
        $isVirtualChassis = trim((string) ($nbDevice['virtual_chassis_id'] ?? '')) !== ''
            || count($vcPeers) > 0
            || (is_array($vcReconciliation) && ! empty($vcReconciliation['members']));
        $mainSerialChanged = $nbSerial !== '' && $lnmsSerial !== '' && strcasecmp($nbSerial, $lnmsSerial) !== 0;

        $vcMembers = is_array($vcReconciliation['members'] ?? null) ? $vcReconciliation['members'] : [];
        $hasUsableEntPhysical = false;
        foreach ($vcMembers as $m) {
            $ls = trim((string) ($m['librenms_serial'] ?? ''));
            if ($ls !== '' && strcasecmp($ls, 'Missing') !== 0) {
                $hasUsableEntPhysical = true;
                break;
            }
        }
        $noEntPhysicalSerials = $isVirtualChassis && ! $hasUsableEntPhysical;

        if (! $isVirtualChassis && $mainSerialChanged) {
            $reasons[] = "Serial number changed ({$nbSerial} → {$lnmsSerial})";
        }
        if ($nbModel !== '' && $lnmsModel !== '') {
            $a = strtolower(preg_replace('/[^a-z0-9]/i', '', $nbModel) ?? '');
            $b = strtolower(preg_replace('/[^a-z0-9]/i', '', $lnmsModel) ?? '');
            if ($a !== '' && $b !== '' && ! str_contains($a, $b) && ! str_contains($b, $a)) {
                $reasons[] = "Hardware model changed ({$nbModel} → {$lnmsModel})";
            }
        }

        if ($isVirtualChassis) {
            if ($hasUsableEntPhysical) {
                foreach ($vcMembers as $m) {
                    $st = (string) ($m['status'] ?? '');
                    if ($st === 'replacement_suspected') {
                        $reasons[] = "Stack member #{$m['member']} serial changed ({$m['nautobot_serial']} → {$m['librenms_serial']})";
                        $uncertain = ! empty($m['position_uncertain']);
                        if ($uncertain) {
                            $positionUncertain = true;
                        }
                        $mUuid = trim((string) ($m['id'] ?? ''));
                        $targets[] = [
                            'scope' => 'member',
                            'member' => (int) ($m['member'] ?? 0),
                            'device_uuid' => $mUuid,
                            'device_name' => (string) ($m['name'] ?? 'Member #'.(int) ($m['member'] ?? 0)),
                            'documented_serial' => (string) ($m['nautobot_serial'] ?? ''),
                            'detected_serial' => (string) ($m['librenms_serial'] ?? ''),
                            'position_uncertain' => $uncertain,
                            'can_approve' => ! $uncertain && $mUuid !== '',
                        ];
                    } elseif ($st === 'member_unavailable') {
                        $reasons[] = "Stack member #{$m['member']} ({$m['nautobot_serial']}) unavailable in LibreNMS";
                    } elseif ($st === 'undocumented_member') {
                        $reasons[] = "New undocumented stack member #{$m['member']} ({$m['librenms_serial']}) detected in LibreNMS";
                    }
                }
            } elseif ($mainSerialChanged) {
                // Virtual chassis without usable entPhysical serials: report the difference, but never offer Approve.
                $reasons[] = "Virtual chassis serial differs (Nautobot: {$nbSerial} vs LibreNMS: {$lnmsSerial}), and per-member entPhysical serials are unavailable";
            }
        } elseif ($mainSerialChanged) {
            $targets[] = [
                'scope' => 'device',
                'member' => null,
                'device_uuid' => trim((string) ($nbDevice['id'] ?? '')),
                'device_name' => (string) ($nbDevice['name'] ?? ''),
                'documented_serial' => $nbSerial,
                'detected_serial' => $lnmsSerial,
                'position_uncertain' => false,
                'can_approve' => true,
            ];
        }

        if ($reasons === []) {
            return null;
        }

        $canApprove = false;
        foreach ($targets as $t) {
            if (! empty($t['can_approve'])) {
                $canApprove = true;
                break;
            }
        }

        $docSerialDisplay = $nbSerial ?: '—';
        $detSerialDisplay = $lnmsSerial ?: '—';
        if ($isVirtualChassis && count($targets) === 1 && $targets[0]['scope'] === 'member') {
            $docSerialDisplay = $targets[0]['documented_serial'] ?: $docSerialDisplay;
            $detSerialDisplay = $targets[0]['detected_serial'] ?: $detSerialDisplay;
        }

        return [
            'detected' => true,
            'reasons' => $reasons,
            'documented_model' => $nbModel ?: '—',
            'detected_model' => $lnmsModel ?: '—',
            'documented_serial' => $docSerialDisplay,
            'detected_serial' => $detSerialDisplay,
            'vc_members' => $vcMembers,
            'targets' => $targets,
            'can_approve' => $canApprove,
            'position_uncertain' => $positionUncertain,
            'no_entphysical_serials' => $noEntPhysicalSerials,
        ];
    }

    /**
     * Pure parser for LibreNMS `entPhysical` chassis/stack rows, recording both per-position serials
     * and which positions relied on fallback sequential numbering (uncertain position).
     * Rows with a clear position (explicit name/descr match or positive ParentRelPos) are always
     * read first so a container row (e.g. Cisco `c93xx Stack` sharing Switch 1's serial) cannot
     * steal position 1 by fallback and mark member 1 uncertain.
     *
     * @param iterable<mixed> $rows
     * @return array{serials:array<int,string>,uncertain:array<int,bool>}
     */
    public static function parseStackMemberSerialRows(iterable $rows): array
    {
        $byPos = [];
        $uncertain = [];
        $seenSerials = [];
        $fallbackCandidates = [];

        // Pass 1: Read rows with a clear, explicit member position first.
        foreach ($rows as $r) {
            if (! is_object($r) && ! is_array($r)) {
                continue;
            }
            $row = is_array($r) ? $r : get_object_vars($r);
            $ser = trim((string) ($row['entPhysicalSerialNum'] ?? ''));
            if ($ser === '') {
                continue;
            }
            $label = trim((string) ($row['entPhysicalName'] ?? '')).' '.trim((string) ($row['entPhysicalDescr'] ?? ''));
            $pos = null;
            if (preg_match('/\b(?:chassis|switch|unit|member|slot|cmm|ni)[\s#-]*(\d{1,2})\b/i', $label, $m)) {
                $pos = (int) $m[1];
            } elseif (isset($row['entPhysicalParentRelPos']) && is_numeric($row['entPhysicalParentRelPos']) && (int) $row['entPhysicalParentRelPos'] > 0) {
                $pos = (int) $row['entPhysicalParentRelPos'];
            }

            if ($pos !== null && $pos > 0) {
                $serKey = strtolower($ser);
                if (isset($seenSerials[$serKey]) || isset($byPos[$pos])) {
                    continue;
                }
                $seenSerials[$serKey] = true;
                $byPos[$pos] = $ser;
            } else {
                $fallbackCandidates[] = $ser;
            }
        }

        // Pass 2: Assign remaining unseen serials by sequential fallback and mark them uncertain.
        $fallbackPos = 1;
        foreach ($fallbackCandidates as $ser) {
            $serKey = strtolower($ser);
            if (isset($seenSerials[$serKey])) {
                continue;
            }
            while (isset($byPos[$fallbackPos])) {
                $fallbackPos++;
            }
            $pos = $fallbackPos++;
            $seenSerials[$serKey] = true;
            $byPos[$pos] = $ser;
            $uncertain[$pos] = true;
        }

        ksort($byPos);

        return ['serials' => $byPos, 'uncertain' => $uncertain];
    }

    /**
     * Build a structured `remote_not_found` error response with safe action links.
     *
     * @return array<string, mixed>
     */
    public static function buildRemoteNotFoundResult(
        string $message,
        ?int $remoteDeviceId,
        string $remoteDeviceName,
        string $baseUrl
    ): array {
        $validId = ($remoteDeviceId !== null && $remoteDeviceId > 0) ? $remoteDeviceId : null;
        $remoteDevicePath = $validId !== null ? '/device/device='.$validId.'/tab=nautobot/' : null;
        $remoteDeviceUrl = $remoteDevicePath !== null
            ? (function_exists('url') ? url($remoteDevicePath) : $remoteDevicePath)
            : null;
        $trimmedBase = rtrim(trim($baseUrl), '/');
        $safeBaseUrl = self::isSafeHttpUrl($trimmedBase) ? $trimmedBase : '';

        return [
            'ok' => false,
            'code' => 'remote_not_found',
            'remote_device_id' => $validId,
            'remote_device_url' => $remoteDeviceUrl,
            'nautobot_search_url' => ($validId === null && $safeBaseUrl !== '')
                ? $safeBaseUrl.'/dcim/devices/?q='.rawurlencode($remoteDeviceName)
                : null,
            'nautobot_add_url' => ($validId === null && $safeBaseUrl !== '')
                ? $safeBaseUrl.'/dcim/devices/add/'
                : null,
            'message' => $message,
        ];
    }

    /**
     * Resolve an unmatched LLDP remote peer to a single LibreNMS Device record so the UI
     * can link directly to that device's Nautobot tab. Returns null if missing or ambiguous.
     */
    private function lookupRemoteLnmsPeer(
        object $lnmsDevice,
        string $localIfName,
        string $remoteDeviceName,
        string $remotePortName
    ): ?object {
        $localDeviceId = (int) ($lnmsDevice->device_id ?? 0);
        if ($localDeviceId > 0 && class_exists(\App\Models\Link::class) && class_exists(\App\Models\Device::class)) {
            try {
                $links = \App\Models\Link::query()
                    ->where('local_device_id', $localDeviceId)
                    ->where('active', 1)
                    ->where('remote_device_id', '>', 0)
                    ->with([
                        'port:port_id,ifName,ifDescr',
                        'remoteDevice:device_id,hostname,sysName,ip,serial',
                        'remotePort:port_id,ifName,ifDescr',
                    ])
                    ->get();
                $byId = [];
                foreach ($links as $lnk) {
                    $lPort = trim((string) ($lnk->port?->ifName ?: $lnk->port?->ifDescr ?: ''));
                    $rHost = trim((string) ($lnk->remoteDevice?->hostname ?: $lnk->remote_hostname ?: ''));
                    $rSys = trim((string) ($lnk->remoteDevice?->sysName ?? ''));
                    $rPort = trim((string) ($lnk->remotePort?->ifName ?: $lnk->remotePort?->ifDescr ?: $lnk->remote_port ?: ''));
                    if (
                        strcasecmp($lPort, $localIfName) === 0
                        && strcasecmp($rPort, $remotePortName) === 0
                        && (strcasecmp($rHost, $remoteDeviceName) === 0
                            || ($rSys !== '' && strcasecmp($rSys, $remoteDeviceName) === 0)
                            || strcasecmp(trim((string) ($lnk->remote_hostname ?? '')), $remoteDeviceName) === 0)
                        && $lnk->remoteDevice !== null
                    ) {
                        $byId[(int) $lnk->remoteDevice->device_id] = $lnk->remoteDevice;
                    }
                }
                if (count($byId) === 1) {
                    return array_values($byId)[0];
                }
                if (count($byId) > 1) {
                    return null;
                }
            } catch (Throwable) {
            }
        }

        if (! class_exists(\App\Models\Device::class)) {
            return null;
        }
        try {
            $res = (new LocalDeviceResolver())->resolveByNameOnly($remoteDeviceName, ['device_id', 'hostname', 'sysName', 'ip', 'serial']);

            return (! $res['ambiguous'] && $res['device'] !== null) ? $res['device'] : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Load raw LibreNMS `entPhysical` chassis/stack rows for stack detection.
     *
     * @return list<object>
     */
    private static function loadLibreNmsStackRows(int $deviceId): array
    {
        if ($deviceId <= 0 || ! class_exists(\Illuminate\Support\Facades\DB::class)) {
            return [];
        }
        try {
            return \Illuminate\Support\Facades\DB::table('entPhysical')
                ->where('device_id', $deviceId)
                ->whereIn('entPhysicalClass', ['chassis', 'stack'])
                ->where('entPhysicalSerialNum', '!=', '')
                ->orderBy('entPhysicalParentRelPos')
                ->orderBy('entPhysicalIndex')
                ->get(['entPhysicalName', 'entPhysicalDescr', 'entPhysicalSerialNum', 'entPhysicalParentRelPos'])
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Load per-member chassis/stack serial numbers and position certainty from LibreNMS's `entPhysical` table.
     *
     * @return array{serials:array<int,string>,uncertain:array<int,bool>}
     */
    private static function loadLibreNmsStackMemberInfo(int $deviceId): array
    {
        $rows = self::loadLibreNmsStackRows($deviceId);

        return $rows === [] ? ['serials' => [], 'uncertain' => []] : self::parseStackMemberSerialRows($rows);
    }

    /**
     * Load per-member chassis/stack serial numbers from LibreNMS's `entPhysical` table
     * (supports Alcatel-Lucent OmniSwitch VC/Chassis, Cisco Catalyst stacks, Aruba VSF, Juniper VC).
     *
     * @return array<int, string> Map of 1-based member position => serial number
     */
    private static function loadLibreNmsStackMemberSerials(int $deviceId): array
    {
        return self::loadLibreNmsStackMemberInfo($deviceId)['serials'];
    }

    /**
     * Pure member-level serial reconciliation for Virtual Chassis / stacked switches.
     *
     * @param list<array<string, mixed>> $vcPeers Nautobot VC member records (`id`, `vc_position`, `name`, `serial`, `ui_url`)
     * @param array<int, string>         $lnmsMemberSerials Map of 1-based member position => observed LibreNMS serial
     * @param array<int, bool>           $uncertainLnmsPositions Map of positions where `entPhysical` used fallback numbering
     * @return array{members:list<array<string,mixed>>,has_drift:bool,replacement_count:int,unavailable_count:int}
     */
    public static function reconcileVirtualChassisSerials(array $vcPeers, array $lnmsMemberSerials, array $uncertainLnmsPositions = []): array
    {
        $nbByPos = [];
        $nbUncertain = [];
        $fallbackIdx = 1;
        foreach ($vcPeers as $p) {
            if (isset($p['vc_position']) && is_numeric($p['vc_position']) && (int) $p['vc_position'] > 0) {
                $pos = (int) $p['vc_position'];
            } else {
                while (isset($nbByPos[$fallbackIdx])) {
                    $fallbackIdx++;
                }
                $pos = $fallbackIdx++;
                $nbUncertain[$pos] = true;
            }
            $nbByPos[$pos] = $p;
        }

        $allPositions = array_values(array_unique(array_merge(array_keys($nbByPos), array_keys($lnmsMemberSerials))));
        sort($allPositions);

        $rows = [];
        $replacements = 0;
        $unavailable = 0;
        $hasDrift = false;

        foreach ($allPositions as $pos) {
            $nbPeer = $nbByPos[$pos] ?? null;
            $nbSerial = $nbPeer !== null ? trim((string) ($nbPeer['serial'] ?? '')) : '';
            $lnmsSerial = trim((string) ($lnmsMemberSerials[$pos] ?? ''));
            $posUncertain = ! empty($nbUncertain[$pos]) || ! empty($uncertainLnmsPositions[$pos]);

            if ($nbPeer === null) {
                $status = 'undocumented_member';
                $label = 'Undocumented member';
                $hasDrift = true;
            } elseif ($lnmsSerial === '') {
                $status = 'member_unavailable';
                $label = 'Member unavailable';
                $unavailable++;
                $hasDrift = true;
            } elseif ($nbSerial === '') {
                $status = 'serial_missing_in_nautobot';
                $label = 'Serial missing in Nautobot';
                $hasDrift = true;
            } elseif (strcasecmp($nbSerial, $lnmsSerial) === 0) {
                $status = 'matched';
                $label = 'Matched';
            } else {
                $status = 'replacement_suspected';
                $label = 'Replacement suspected';
                $replacements++;
                $hasDrift = true;
            }

            $peerId = $nbPeer !== null ? trim((string) ($nbPeer['id'] ?? '')) : '';
            $rows[] = [
                'id' => $peerId,
                'member' => $pos,
                'name' => $nbPeer !== null ? (string) ($nbPeer['name'] ?? 'Member #'.$pos) : 'Member #'.$pos,
                'ui_url' => $nbPeer !== null ? (string) ($nbPeer['ui_url'] ?? '') : '',
                'nautobot_serial' => $nbSerial !== '' ? $nbSerial : 'Missing',
                'librenms_serial' => $lnmsSerial !== '' ? $lnmsSerial : 'Missing',
                'status' => $status,
                'status_label' => $label,
                'position_uncertain' => $posUncertain,
                'can_approve' => $status === 'replacement_suspected' && ! $posUncertain && $peerId !== '',
            ];
        }

        return [
            'members' => $rows,
            'has_drift' => $hasDrift,
            'replacement_count' => $replacements,
            'unavailable_count' => $unavailable,
        ];
    }

    /**
     * Format a structured Nautobot Note preserving all hardware replacement / RMA or investigation metadata:
     * old/new serial, replacement date, RMA number, change reference, previous hardware history,
     * preserved rack position, existing cable count, and interface mapping changes.
     *
     * @param array<string, mixed> $ctx
     */
    public static function buildHardwareReplacementNote(array $ctx): string
    {
        $isInvestigate = strtolower(trim((string) ($ctx['action'] ?? 'approve'))) === 'investigate';
        $header = $isInvestigate
            ? '[Hardware Replacement — Investigation Opened]'
            : '[RMA / Hardware Replacement — Approved]';

        $lines = [
            $header,
            'Old serial: '.(trim((string) ($ctx['old_serial'] ?? '')) ?: 'unset'),
            'New serial: '.(trim((string) ($ctx['new_serial'] ?? '')) ?: 'unavailable'),
            'Previous hardware: '.(trim((string) ($ctx['old_model'] ?? '')) ?: '—'),
            'Detected hardware: '.(trim((string) ($ctx['new_model'] ?? '')) ?: '—'),
            'Replacement date: '.(trim((string) ($ctx['replacement_date'] ?? '')) ?: gmdate('Y-m-d')),
        ];
        if (trim((string) ($ctx['rma_number'] ?? '')) !== '') {
            $lines[] = 'RMA number: '.trim((string) $ctx['rma_number']);
        }
        if (trim((string) ($ctx['change_ref'] ?? '')) !== '') {
            $lines[] = 'Change reference: '.trim((string) $ctx['change_ref']);
        }
        if (trim((string) ($ctx['rack_position'] ?? '')) !== '') {
            $lines[] = 'Preserved rack position: '.trim((string) $ctx['rack_position']);
        }
        if (isset($ctx['cable_count']) && is_numeric($ctx['cable_count'])) {
            $lines[] = 'Existing cable relationships preserved: '.(int) $ctx['cable_count'];
        }
        if (trim((string) ($ctx['interface_changes'] ?? '')) !== '') {
            $lines[] = 'Interface mapping changes: '.trim((string) $ctx['interface_changes']);
        }

        return implode("\n", $lines);
    }

    /**
     * Guided hardware replacement reconciliation:
     * - `action = 'approve'` (default): updates Nautobot serial on the target device or specific VC stack member
     *   after re-verifying VC membership and expected serials on the server, and archives RMA history in Notes.
     * - `action = 'investigate'`: keeps Nautobot serial untouched and records an investigation Note.
     *
     * @param array<string, mixed> $meta
     * @return array{ok:bool,message:string,conflict?:bool,serial_updated?:bool,note_saved?:bool,note_error?:string,target_device_uuid?:string,member?:int,old_serial?:string,new_serial?:string}
     */
    public function applyHardwareReplacementUpdate(object $lnmsDevice, array $meta = []): array
    {
        $match = $this->matcher->find($lnmsDevice);
        if ($match['device'] === null) {
            return ['ok' => false, 'message' => 'Device not found in Nautobot.'];
        }
        $nb = DeviceMatcher::normalizeDevice($match['device'], $this->client->baseUrl());
        $lnmsDeviceId = (int) ($lnmsDevice->device_id ?? 0);
        $action = strtolower(trim((string) ($meta['action'] ?? 'approve')));
        $hasMemberParam = array_key_exists('member', $meta) && $meta['member'] !== null && trim((string) $meta['member']) !== '';
        $expectedOld = array_key_exists('expected_old_serial', $meta) && $meta['expected_old_serial'] !== null
            ? trim((string) $meta['expected_old_serial'])
            : '';
        $expectedNew = array_key_exists('expected_new_serial', $meta) && $meta['expected_new_serial'] !== null
            ? trim((string) $meta['expected_new_serial'])
            : '';

        if ($action === 'approve') {
            if (($nb['virtual_chassis_id'] ?? '') !== '' && ! $hasMemberParam) {
                return ['ok' => false, 'message' => "Approving a hardware replacement for a virtual chassis device requires specifying the 'member' position."];
            }
            if ($expectedOld === '' || $expectedNew === '') {
                return ['ok' => false, 'message' => 'Approving a hardware replacement requires both expected_old_serial and expected_new_serial.'];
            }
        }

        $rackPos = trim((string) ($meta['rack_position'] ?? ''));
        if ($rackPos === '' && $nb['rack'] !== '') {
            $posPart = trim((string) ($nb['position'] ?? ''));
            if ($posPart !== '' && ! str_starts_with(strtoupper($posPart), 'U')) {
                $posPart = 'U'.$posPart;
            }
            $rackPos = $nb['rack']
                .($posPart !== '' ? ' / '.$posPart : '')
                .($nb['face'] !== '' ? ' ('.$nb['face'].')' : '');
        }

        // Stack member replacement path: must verify VC membership, position certainty, and live serials on the server.
        if ($hasMemberParam) {
            if (! is_numeric($meta['member']) || (int) $meta['member'] <= 0) {
                return ['ok' => false, 'message' => 'Invalid stack member position.'];
            }
            $memberPos = (int) $meta['member'];
            $vcId = (string) ($nb['virtual_chassis_id'] ?? '');
            if ($vcId === '') {
                return ['ok' => false, 'conflict' => true, 'message' => 'Device is no longer part of a virtual chassis in Nautobot. Refresh the page and try again.'];
            }

            $vcPeers = $this->fetchVirtualChassisPeers($nb, $this->client->baseUrl());
            $stackInfo = self::loadLibreNmsStackMemberInfo($lnmsDeviceId);

            // Check for uncertain fallback numbering on either LibreNMS entPhysical or Nautobot VC peers.
            $nbPeer = null;
            $nbHasUncertainPos = false;
            foreach ($vcPeers as $p) {
                if (! isset($p['vc_position']) || ! is_numeric($p['vc_position']) || (int) $p['vc_position'] <= 0) {
                    $nbHasUncertainPos = true;
                } elseif ((int) $p['vc_position'] === $memberPos) {
                    $nbPeer = $p;
                }
            }
            if ($action === 'approve' && (! empty($stackInfo['uncertain'][$memberPos]) || ($nbPeer === null && $nbHasUncertainPos))) {
                return [
                    'ok' => false,
                    'message' => "Cannot approve replacement for stack member #{$memberPos}: member position numbering is uncertain (fallback numbering was used). Open an investigation instead.",
                ];
            }
            if ($nbPeer === null || trim((string) ($nbPeer['id'] ?? '')) === '') {
                return [
                    'ok' => false,
                    'conflict' => true,
                    'message' => "Stack member #{$memberPos} was not found in virtual chassis '{$nb['virtual_chassis_name']}'. Refresh the page and try again.",
                ];
            }

            $memberUuid = trim((string) $nbPeer['id']);
            // Re-fetch the target member directly from Nautobot to confirm live VC membership, position, and serial.
            $liveMemberRes = $this->client->get('/api/dcim/devices/'.rawurlencode($memberUuid).'/', ['depth' => 1]);
            if (! $liveMemberRes['ok'] || ! is_array($liveMemberRes['data'])) {
                return [
                    'ok' => false,
                    'conflict' => true,
                    'message' => "Could not verify stack member #{$memberPos} in Nautobot. Refresh the page and try again.",
                ];
            }
            $liveMember = $liveMemberRes['data'];
            $liveVcId = (string) ($liveMember['virtual_chassis']['id'] ?? '');
            $liveVcPos = isset($liveMember['vc_position']) && is_numeric($liveMember['vc_position']) ? (int) $liveMember['vc_position'] : 0;
            if ($liveVcId === '' || $liveVcId !== $vcId || $liveVcPos !== $memberPos) {
                return [
                    'ok' => false,
                    'conflict' => true,
                    'message' => "Stack member #{$memberPos} no longer belongs to the same virtual chassis position in Nautobot. Refresh the page and try again.",
                ];
            }

            $memberName = trim((string) ($liveMember['name'] ?? $nbPeer['name'] ?? 'Member #'.$memberPos));
            $oldSerial = trim((string) ($liveMember['serial'] ?? ''));
            $newSerial = trim((string) ($stackInfo['serials'][$memberPos] ?? ''));

            if ($action === 'approve') {
                if (strcasecmp($expectedOld, $oldSerial) !== 0) {
                    return [
                        'ok' => false,
                        'conflict' => true,
                        'message' => "Nautobot serial for stack member #{$memberPos} changed since page load (expected '{$expectedOld}', current '{$oldSerial}'). Refresh the page and try again.",
                    ];
                }
                if (strcasecmp($expectedNew, $newSerial) !== 0) {
                    return [
                        'ok' => false,
                        'conflict' => true,
                        'message' => "LibreNMS observed serial for stack member #{$memberPos} changed since page load (expected '{$expectedNew}', current '{$newSerial}'). Refresh the page and try again.",
                    ];
                }
                foreach ($vcPeers as $peer) {
                    $peerId = trim((string) ($peer['id'] ?? ''));
                    $peerSerial = trim((string) ($peer['serial'] ?? ''));
                    if ($peerId !== '' && $peerId !== $memberUuid && $peerSerial !== '' && strcasecmp($peerSerial, $newSerial) === 0) {
                        $peerName = trim((string) ($peer['name'] ?? $peerId));

                        return [
                            'ok' => false,
                            'conflict' => true,
                            'message' => "Refusing to update stack member #{$memberPos}: serial '{$newSerial}' already belongs to virtual chassis member '{$peerName}' in Nautobot.",
                        ];
                    }
                }
            }

            $note = self::buildHardwareReplacementNote([
                'action' => $action,
                'old_serial' => $oldSerial,
                'new_serial' => $newSerial,
                'old_model' => (string) ($liveMember['device_type']['model'] ?? $nb['model'] ?? ''),
                'new_model' => (string) ($lnmsDevice->hardware ?? ''),
                'replacement_date' => trim((string) ($meta['replacement_date'] ?? '')) ?: gmdate('Y-m-d'),
                'rma_number' => trim((string) ($meta['rma_number'] ?? '')),
                'change_ref' => trim((string) ($meta['change_ref'] ?? '')),
                'rack_position' => $rackPos,
                'cable_count' => isset($meta['cable_count']) && is_numeric($meta['cable_count']) ? (int) $meta['cable_count'] : null,
                'interface_changes' => trim("Stack member #{$memberPos} ({$memberName})".(trim((string) ($meta['interface_changes'] ?? '')) !== '' ? ' — '.trim((string) $meta['interface_changes']) : '')),
            ]);

            if ($action === 'investigate') {
                $nRes = $this->addDeviceNoteByUuid($memberUuid, $note, $lnmsDeviceId);
                if (! $nRes['ok']) {
                    return $nRes;
                }

                return [
                    'ok' => true,
                    'target_device_uuid' => $memberUuid,
                    'member' => $memberPos,
                    'old_serial' => $oldSerial,
                    'new_serial' => $newSerial,
                    'message' => "Investigation note recorded on stack member #{$memberPos} ({$memberName}) in Nautobot (serial left unchanged pending review).",
                ];
            }

            if ($newSerial === '') {
                return ['ok' => false, 'message' => "No live entPhysical serial number available in LibreNMS for stack member #{$memberPos}."];
            }

            $patchRes = $this->client->patch('/api/dcim/devices/'.rawurlencode($memberUuid).'/', ['serial' => $newSerial]);
            if (! $patchRes['ok']) {
                return ['ok' => false, 'message' => $patchRes['error'] ?? "Failed to update serial for stack member #{$memberPos} in Nautobot."];
            }
            $this->forgetDeviceCache($lnmsDeviceId);

            $noteRes = $this->addDeviceNoteByUuid($memberUuid, $note, $lnmsDeviceId);
            if (! $noteRes['ok']) {
                $noteErr = (string) ($noteRes['message'] ?? 'unknown error');

                return [
                    'ok' => true,
                    'serial_updated' => true,
                    'note_saved' => false,
                    'note_error' => $noteErr,
                    'target_device_uuid' => $memberUuid,
                    'member' => $memberPos,
                    'old_serial' => $oldSerial,
                    'new_serial' => $newSerial,
                    'message' => "Serial for stack member #{$memberPos} ({$memberName}) was saved to {$newSerial} in Nautobot, but saving the RMA history note failed: {$noteErr}.",
                ];
            }

            return [
                'ok' => true,
                'serial_updated' => true,
                'note_saved' => true,
                'target_device_uuid' => $memberUuid,
                'member' => $memberPos,
                'old_serial' => $oldSerial,
                'new_serial' => $newSerial,
                'message' => "Approved replacement for stack member #{$memberPos} ({$memberName}): updated serial to {$newSerial}, preserved rack/cables, and archived full RMA history in Nautobot Notes.",
            ];
        }

        // Standalone / main device replacement path.
        $oldSerial = trim((string) ($nb['serial'] ?? ''));
        $newSerial = trim((string) ($lnmsDevice->serial ?? ''));
        $deviceUuid = (string) ($nb['id'] ?? '');

        if ($action === 'approve') {
            if (strcasecmp($expectedOld, $oldSerial) !== 0) {
                return ['ok' => false, 'conflict' => true, 'message' => "Nautobot serial changed since page load (expected '{$expectedOld}', current '{$oldSerial}'). Refresh the page and try again."];
            }
            if (strcasecmp($expectedNew, $newSerial) !== 0) {
                return ['ok' => false, 'conflict' => true, 'message' => "LibreNMS observed serial changed since page load (expected '{$expectedNew}', current '{$newSerial}'). Refresh the page and try again."];
            }
        }

        $note = self::buildHardwareReplacementNote([
            'action' => $action,
            'old_serial' => $oldSerial,
            'new_serial' => $newSerial,
            'old_model' => (string) ($nb['model'] ?? ''),
            'new_model' => (string) ($lnmsDevice->hardware ?? ''),
            'replacement_date' => trim((string) ($meta['replacement_date'] ?? '')) ?: gmdate('Y-m-d'),
            'rma_number' => trim((string) ($meta['rma_number'] ?? '')),
            'change_ref' => trim((string) ($meta['change_ref'] ?? '')),
            'rack_position' => $rackPos,
            'cable_count' => isset($meta['cable_count']) && is_numeric($meta['cable_count']) ? (int) $meta['cable_count'] : null,
            'interface_changes' => trim((string) ($meta['interface_changes'] ?? '')),
        ]);

        if ($action === 'investigate') {
            $nRes = $this->addDeviceNoteByUuid($deviceUuid, $note, $lnmsDeviceId);
            if (! $nRes['ok']) {
                return $nRes;
            }

            return [
                'ok' => true,
                'target_device_uuid' => $deviceUuid,
                'old_serial' => $oldSerial,
                'new_serial' => $newSerial,
                'message' => 'Investigation note recorded in Nautobot (serial left unchanged pending review).',
            ];
        }

        if ($newSerial === '') {
            return ['ok' => false, 'message' => 'No live serial number available in LibreNMS.'];
        }

        $upd = $this->updateDeviceDetails($lnmsDevice, ['serial' => $newSerial]);
        if (! $upd['ok']) {
            return $upd;
        }

        $noteRes = $this->addDeviceNoteByUuid($deviceUuid, $note, $lnmsDeviceId);
        if (! $noteRes['ok']) {
            $noteErr = (string) ($noteRes['message'] ?? 'unknown error');

            return [
                'ok' => true,
                'serial_updated' => true,
                'note_saved' => false,
                'note_error' => $noteErr,
                'target_device_uuid' => $deviceUuid,
                'old_serial' => $oldSerial,
                'new_serial' => $newSerial,
                'message' => "Serial was saved to {$newSerial} in Nautobot, but saving the RMA history note failed: {$noteErr}.",
            ];
        }

        return [
            'ok' => true,
            'serial_updated' => true,
            'note_saved' => true,
            'target_device_uuid' => $deviceUuid,
            'old_serial' => $oldSerial,
            'new_serial' => $newSerial,
            'message' => "Approved replacement: updated serial to {$newSerial}, preserved rack/cables, and archived full RMA history in Nautobot Notes.",
        ];
    }

    /**
     * Create a Note attached to a specific Nautobot Device UUID.
     *
     * @return array{ok:bool,message:string}
     */
    private function addDeviceNoteByUuid(string $deviceUuid, string $noteText, int $lnmsDeviceId = 0): array
    {
        $text = trim($noteText);
        if ($text === '' || $deviceUuid === '') {
            return ['ok' => false, 'message' => 'Note text and device UUID are required.'];
        }
        $res = $this->client->post('/api/extras/notes/', [
            'assigned_object_type' => 'dcim.device',
            'assigned_object_id' => $deviceUuid,
            'note' => $text,
        ]);
        if (! $res['ok']) {
            return ['ok' => false, 'message' => $res['error'] ?? 'Failed to add note'];
        }
        $this->forgetDeviceCache($lnmsDeviceId);

        return ['ok' => true, 'message' => 'Note added to Nautobot.'];
    }

    /**
     * Check whether the matched Nautobot device for this LibreNMS device is safe for write operations.
     *
     * @return array{ok:bool,confidence:string,reason:string}
     */
    public function checkWriteSafety(object $lnmsDevice): array
    {
        $match = $this->matcher->find($lnmsDevice);
        if (! empty($match['write_safe']) && $match['device'] !== null) {
            return [
                'ok' => true,
                'confidence' => (string) ($match['confidence'] ?? 'high'),
                'reason' => (string) ($match['confidence_reason'] ?? ''),
            ];
        }

        $reason = (string) ($match['confidence_reason'] ?? 'Device match is uncertain or ambiguous.');

        return [
            'ok' => false,
            'confidence' => (string) ($match['confidence'] ?? 'none'),
            'reason' => 'Write blocked: '.$reason,
        ];
    }

    /**
     * Persist an explicit LibreNMS device_id -> Nautobot device UUID binding (after verifying the UUID exists).
     *
     * @return array{ok:bool,message:string}
     */
    public function bindDevice(object $lnmsDevice, string $nautobotUuid): array
    {
        $uuid = trim($nautobotUuid);
        $deviceId = (int) ($lnmsDevice->device_id ?? 0);
        if ($deviceId <= 0 || ! DeviceMatcher::isUuid($uuid)) {
            return ['ok' => false, 'message' => 'Invalid device ID or Nautobot UUID.'];
        }
        $check = $this->client->get('/api/dcim/devices/'.rawurlencode($uuid).'/', ['depth' => 1]);
        if (! $check['ok'] || ! is_array($check['data']) || empty($check['data']['id'])) {
            return ['ok' => false, 'message' => 'Nautobot device UUID not found: '.($check['error'] ?? 'not found')];
        }
        if (! SettingsStore::setDeviceBinding($deviceId, $uuid)) {
            return ['ok' => false, 'message' => 'Failed to persist device binding in LibreNMS settings.'];
        }
        $this->forgetDeviceCache($deviceId);
        $nbName = (string) ($check['data']['name'] ?? $uuid);

        return ['ok' => true, 'message' => "Pinned to Nautobot device {$nbName}."];
    }

    /**
     * Clear a persisted LibreNMS device_id -> Nautobot UUID binding.
     *
     * @return array{ok:bool,message:string}
     */
    public function unbindDevice(object $lnmsDevice): array
    {
        $deviceId = (int) ($lnmsDevice->device_id ?? 0);
        if ($deviceId <= 0) {
            return ['ok' => false, 'message' => 'Invalid device ID.'];
        }
        SettingsStore::clearDeviceBinding($deviceId);
        $this->forgetDeviceCache($deviceId);

        return ['ok' => true, 'message' => 'Device UUID binding removed.'];
    }

    /**
     * Push a live LibreNMS discovered field (device serial or port description) into Nautobot to reconcile drift.
     *
     * @return array{ok:bool,message:string}
     */
    public function syncDriftToNautobot(object $lnmsDevice, string $field, ?string $interfaceId = null, ?string $value = null): array
    {
        $deviceId = (int) ($lnmsDevice->device_id ?? 0);
        if ($field === 'serial') {
            $liveSerial = trim((string) ($value !== null && $value !== '' ? $value : ($lnmsDevice->serial ?? '')));
            if ($liveSerial === '') {
                return ['ok' => false, 'message' => 'No live serial number available in LibreNMS.'];
            }

            return $this->updateDeviceDetails($lnmsDevice, ['serial' => $liveSerial]);
        }

        if ($field === 'port_description') {
            $ifUuid = trim((string) $interfaceId);
            if ($ifUuid === '') {
                return ['ok' => false, 'message' => 'Missing Nautobot interface ID.'];
            }
            $own = $this->assertObjectOwnedByDevice('interface', $ifUuid, $lnmsDevice);
            if (! $own['ok']) {
                return ['ok' => false, 'forbidden' => ! empty($own['forbidden']), 'message' => $own['message']];
            }
            $res = $this->client->patch('/api/dcim/interfaces/'.rawurlencode($ifUuid).'/', [
                'description' => trim((string) $value),
            ]);
            if (! $res['ok']) {
                return ['ok' => false, 'message' => $res['error'] ?? 'Failed to sync port description to Nautobot'];
            }
            $this->forgetDeviceCache($deviceId);

            return ['ok' => true, 'message' => 'Port description synced from LibreNMS to Nautobot.', 'before' => $own['before']];
        }

        return ['ok' => false, 'message' => 'Unsupported drift sync field: '.$field];
    }

    /**
     * Build a clean Nautobot POST payload for creating a new Cable.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function buildCableCreatePayload(array $input): array
    {
        $allowedTypes = ['dcim.interface', 'dcim.frontport', 'dcim.rearport', 'circuits.circuittermination'];
        $aType = strtolower(trim((string) ($input['termination_a_type'] ?? 'dcim.interface')));
        $bType = strtolower(trim((string) ($input['termination_b_type'] ?? 'dcim.interface')));

        $payload = array_merge([
            'termination_a_type' => in_array($aType, $allowedTypes, true) ? $aType : 'dcim.interface',
            'termination_a_id' => trim((string) ($input['termination_a_id'] ?? '')),
            'termination_b_type' => in_array($bType, $allowedTypes, true) ? $bType : 'dcim.interface',
            'termination_b_id' => trim((string) ($input['termination_b_id'] ?? '')),
            'status' => trim((string) ($input['status'] ?? 'Connected')) ?: 'Connected',
        ], self::buildCablePatchPayload($input));

        return $payload;
    }

    /**
     * Update a Device's operational status in Nautobot (e.g. Active, Maintenance, Staged, Decommissioning).
     *
     * @return array{ok:bool,message:string,before?:array<string,mixed>,device_uuid?:string}
     */
    public function updateDeviceStatus(object $lnmsDevice, string $statusName): array
    {
        $match = $this->matcher->find($lnmsDevice);
        if ($match['device'] === null) {
            return ['ok' => false, 'message' => 'Device not found in Nautobot.'];
        }
        $deviceUuid = (string) ($match['device']['id'] ?? '');
        $oldStatus = (string) ($match['device']['status']['name'] ?? $match['device']['status']['label'] ?? '');
        $before = ['status' => $oldStatus];
        $res = $this->client->patch('/api/dcim/devices/'.rawurlencode($deviceUuid).'/', [
            'status' => trim($statusName),
        ]);
        if (! $res['ok']) {
            return ['ok' => false, 'message' => $res['error'] ?? 'Failed to update status', 'before' => $before, 'device_uuid' => $deviceUuid];
        }
        $this->forgetDeviceCache((int) ($lnmsDevice->device_id ?? 0));

        return ['ok' => true, 'message' => 'Device status updated to '.$statusName.'.', 'before' => $before, 'device_uuid' => $deviceUuid];
    }

    /**
     * Create a new Note attached to this device in Nautobot.
     *
     * @return array{ok:bool,message:string}
     */
    public function addDeviceNote(object $lnmsDevice, string $noteText): array
    {
        $text = trim($noteText);
        if ($text === '') {
            return ['ok' => false, 'message' => 'Note text cannot be empty.'];
        }
        $match = $this->matcher->find($lnmsDevice);
        if ($match['device'] === null) {
            return ['ok' => false, 'message' => 'Device not found in Nautobot.'];
        }
        $deviceUuid = (string) ($match['device']['id'] ?? '');
        $res = $this->client->post('/api/extras/notes/', [
            'assigned_object_type' => 'dcim.device',
            'assigned_object_id' => $deviceUuid,
            'note' => $text,
        ]);
        if (! $res['ok']) {
            return ['ok' => false, 'message' => $res['error'] ?? 'Failed to add note'];
        }
        $this->forgetDeviceCache((int) ($lnmsDevice->device_id ?? 0));

        return ['ok' => true, 'message' => 'Note added to Nautobot.'];
    }

    /**
     * Upload a photo (ImageAttachment) to a Device, Rack, or Location in Nautobot.
     *
     * @return array{ok:bool,message:string}
     */
    public function uploadImageAttachment(
        object $lnmsDevice,
        string $scope,
        string $name,
        string $fileContents,
        string $fileName,
        int $imgWidth = 0,
        int $imgHeight = 0
    ): array {
        $match = $this->matcher->find($lnmsDevice);
        if ($match['device'] === null) {
            return ['ok' => false, 'message' => 'Device not found in Nautobot.'];
        }
        $nb = DeviceMatcher::normalizeDevice($match['device'], $this->client->baseUrl());

        $scopeMap = [
            'device' => ['type' => 'dcim.device', 'id' => $nb['id']],
            'rack' => ['type' => 'dcim.rack', 'id' => $nb['rack_id']],
            'location' => ['type' => 'dcim.location', 'id' => $nb['location_id']],
        ];
        $chosen = $scopeMap[strtolower($scope)] ?? $scopeMap['device'];
        if ($chosen['id'] === '') {
            return ['ok' => false, 'message' => 'This device has no assigned '.$scope.' in Nautobot.'];
        }

        $fields = [
            'content_type' => $chosen['type'],
            'object_id' => $chosen['id'],
            'name' => trim($name) !== '' ? trim($name) : pathinfo($fileName, PATHINFO_FILENAME),
        ];
        if ($imgWidth > 0 && $imgHeight > 0) {
            $fields['image_width'] = (string) $imgWidth;
            $fields['image_height'] = (string) $imgHeight;
        }

        $res = $this->client->postMultipart('/api/extras/image-attachments/', 'image', $fileContents, $fileName, $fields);
        if (! $res['ok']) {
            return ['ok' => false, 'message' => $res['error'] ?? 'Failed to upload image'];
        }
        $this->forgetDeviceCache((int) ($lnmsDevice->device_id ?? 0));

        return ['ok' => true, 'message' => 'Photo uploaded to Nautobot.'];
    }

    /**
     * Delete an ImageAttachment in Nautobot (verifying it belongs to `$lnmsDevice`, its rack, or its location).
     *
     * @return array{ok:bool,message:string,before?:array<string,mixed>,forbidden?:bool}
     */
    public function deleteImageAttachment(string $attachmentId, int $lnmsDeviceId = 0, ?object $lnmsDevice = null): array
    {
        $before = ['attachment_id' => $attachmentId];
        if ($lnmsDevice !== null) {
            $own = $this->assertObjectOwnedByDevice('attachment', $attachmentId, $lnmsDevice);
            if (! $own['ok']) {
                return ['ok' => false, 'forbidden' => ! empty($own['forbidden']), 'message' => $own['message']];
            }
            $before = $own['before'];
        }
        $res = $this->client->delete('/api/extras/image-attachments/'.rawurlencode($attachmentId).'/');
        if (! $res['ok']) {
            return ['ok' => false, 'message' => $res['error'] ?? 'Failed to delete photo'];
        }
        $this->forgetDeviceCache($lnmsDeviceId);

        return ['ok' => true, 'message' => 'Photo deleted in Nautobot.', 'before' => $before];
    }

    /**
     * Update a Device's physical & operational metadata in Nautobot (rack, position, face, serial, asset_tag, comments).
     *
     * @param array<string, mixed> $input
     * @return array{ok:bool,message:string}
     */
    public function updateDeviceDetails(object $lnmsDevice, array $input): array
    {
        $match = $this->matcher->find($lnmsDevice);
        if ($match['device'] === null) {
            return ['ok' => false, 'message' => 'Device not found in Nautobot.'];
        }
        $deviceUuid = (string) ($match['device']['id'] ?? '');
        $rawFace = $match['device']['face'] ?? '';
        $before = [
            'rack' => (string) ($match['device']['rack']['id'] ?? ''),
            'position' => $match['device']['position'] ?? null,
            'face' => is_array($rawFace) ? (string) ($rawFace['value'] ?? $rawFace['label'] ?? '') : (string) $rawFace,
            'serial' => (string) ($match['device']['serial'] ?? ''),
            'asset_tag' => (string) ($match['device']['asset_tag'] ?? ''),
            'comments' => (string) ($match['device']['comments'] ?? ''),
        ];
        $payload = self::buildDevicePatchPayload($input);
        if ($payload === []) {
            return ['ok' => false, 'message' => 'No valid fields to update.'];
        }

        $res = $this->client->patch('/api/dcim/devices/'.rawurlencode($deviceUuid).'/', $payload);
        if (! $res['ok']) {
            return ['ok' => false, 'message' => $res['error'] ?? 'Failed to update device'];
        }
        $this->forgetDeviceCache((int) ($lnmsDevice->device_id ?? 0));

        return ['ok' => true, 'message' => 'Device updated in Nautobot.', 'before' => $before, 'device_uuid' => $deviceUuid];
    }

    /**
     * Sanitize a Device PATCH payload from admin form inputs.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function buildDevicePatchPayload(array $input): array
    {
        $payload = [];
        if (array_key_exists('rack', $input)) {
            $rack = trim((string) $input['rack']);
            $payload['rack'] = $rack !== '' ? $rack : null;
        }
        if (array_key_exists('position', $input)) {
            $pos = trim((string) $input['position']);
            $payload['position'] = ($pos !== '' && is_numeric($pos)) ? (int) $pos : null;
        }
        if (array_key_exists('face', $input)) {
            $face = strtolower(trim((string) $input['face']));
            $payload['face'] = in_array($face, ['front', 'rear'], true) ? $face : '';
        }
        if (array_key_exists('serial', $input)) {
            $payload['serial'] = trim((string) $input['serial']);
        }
        if (array_key_exists('asset_tag', $input)) {
            $at = trim((string) $input['asset_tag']);
            $payload['asset_tag'] = $at !== '' ? $at : null;
        }
        if (array_key_exists('comments', $input)) {
            $payload['comments'] = trim((string) $input['comments']);
        }

        return $payload;
    }

    /**
     * Load available Racks (for the device's location), Contacts, and Contact Roles for inline edit dropdowns.
     *
     * @return array{ok:bool,racks:list<array{id:string,name:string}>,contacts:list<array{id:string,name:string}>,roles:list<array{id:string,name:string}>}
     */
    public function fetchWriteFormOptions(object $lnmsDevice): array
    {
        $match = $this->matcher->find($lnmsDevice);
        $nb = $match['device'] !== null ? DeviceMatcher::normalizeDevice($match['device'], $this->client->baseUrl()) : [];

        $rackQuery = ['limit' => 100];
        if (! empty($nb['location_id'])) {
            $rackQuery['location'] = $nb['location_id'];
        }
        $rRes = $this->client->listEndpoint('/api/dcim/racks/', $rackQuery);
        $racks = [];
        foreach ($rRes['items'] as $r) {
            if (! empty($r['id'])) {
                $racks[] = ['id' => (string) $r['id'], 'name' => (string) ($r['display'] ?? $r['name'] ?? '')];
            }
        }

        $cRes = $this->client->listEndpoint('/api/extras/contacts/', ['limit' => 100]);
        $contacts = [];
        foreach ($cRes['items'] as $c) {
            if (! empty($c['id'])) {
                $contacts[] = ['id' => (string) $c['id'], 'name' => (string) ($c['name'] ?? $c['display'] ?? '')];
            }
        }

        $roleRes = $this->client->listEndpoint('/api/extras/roles/', ['content_types' => 'extras.contactassociation', 'limit' => 50]);
        $roles = [];
        foreach ($roleRes['items'] as $rl) {
            if (! empty($rl['id'])) {
                $roles[] = ['id' => (string) $rl['id'], 'name' => (string) ($rl['name'] ?? $rl['display'] ?? '')];
            }
        }

        return ['ok' => true, 'racks' => $racks, 'contacts' => $contacts, 'roles' => $roles];
    }

    /**
     * Assign an existing Nautobot Contact + Role to this Device.
     *
     * @return array{ok:bool,message:string}
     */
    public function assignContactToDevice(object $lnmsDevice, string $contactId, string $roleId): array
    {
        $match = $this->matcher->find($lnmsDevice);
        if ($match['device'] === null) {
            return ['ok' => false, 'message' => 'Device not found in Nautobot.'];
        }
        $deviceUuid = (string) ($match['device']['id'] ?? '');
        $res = $this->client->post('/api/extras/contact-associations/', [
            'associated_object_type' => 'dcim.device',
            'associated_object_id' => $deviceUuid,
            'contact' => trim($contactId),
            'role' => trim($roleId),
        ]);
        if (! $res['ok']) {
            return ['ok' => false, 'message' => $res['error'] ?? 'Failed to assign contact'];
        }
        $this->forgetDeviceCache((int) ($lnmsDevice->device_id ?? 0));

        return ['ok' => true, 'message' => 'Contact assigned to device in Nautobot.'];
    }

    /**
     * Remove / unassign a ContactAssociation in Nautobot (verifying it belongs to `$lnmsDevice`).
     *
     * @return array{ok:bool,message:string,before?:array<string,mixed>,forbidden?:bool}
     */
    public function removeContactAssociation(string $assocId, int $lnmsDeviceId = 0, ?object $lnmsDevice = null): array
    {
        $before = ['assoc_id' => $assocId];
        if ($lnmsDevice !== null) {
            $own = $this->assertObjectOwnedByDevice('contact_assoc', $assocId, $lnmsDevice);
            if (! $own['ok']) {
                return ['ok' => false, 'forbidden' => ! empty($own['forbidden']), 'message' => $own['message']];
            }
            $before = $own['before'];
        }
        $res = $this->client->delete('/api/extras/contact-associations/'.rawurlencode($assocId).'/');
        if (! $res['ok']) {
            return ['ok' => false, 'message' => $res['error'] ?? 'Failed to remove contact association'];
        }
        $this->forgetDeviceCache($lnmsDeviceId);

        return ['ok' => true, 'message' => 'Contact removed from device in Nautobot.', 'before' => $before];
    }

    /**
     * Update a WAN / ISP Circuit (status, commit_rate, description) in Nautobot (verifying it terminates on `$lnmsDevice`).
     *
     * @param array<string, mixed> $input
     * @return array{ok:bool,message:string,before?:array<string,mixed>,forbidden?:bool}
     */
    public function updateCircuit(string $circuitId, array $input, int $lnmsDeviceId = 0, ?object $lnmsDevice = null): array
    {
        $before = [];
        if ($lnmsDevice !== null) {
            $own = $this->assertObjectOwnedByDevice('circuit', $circuitId, $lnmsDevice);
            if (! $own['ok']) {
                return ['ok' => false, 'forbidden' => ! empty($own['forbidden']), 'message' => $own['message']];
            }
            $before = $own['before'];
        }
        $payload = self::buildCircuitPatchPayload($input);
        if ($payload === []) {
            return ['ok' => false, 'message' => 'No circuit fields to update.'];
        }
        $res = $this->client->patch('/api/circuits/circuits/'.rawurlencode($circuitId).'/', $payload);
        if (! $res['ok']) {
            return ['ok' => false, 'message' => $res['error'] ?? 'Failed to update circuit'];
        }
        $this->forgetDeviceCache($lnmsDeviceId);

        return ['ok' => true, 'message' => 'Circuit updated in Nautobot.', 'before' => $before];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function buildCircuitPatchPayload(array $input): array
    {
        $payload = [];
        if (array_key_exists('status', $input) && trim((string) $input['status']) !== '') {
            $payload['status'] = trim((string) $input['status']);
        }
        if (array_key_exists('commit_rate', $input)) {
            $cr = trim((string) $input['commit_rate']);
            $payload['commit_rate'] = ($cr !== '' && is_numeric($cr)) ? (int) $cr : null;
        }
        if (array_key_exists('description', $input)) {
            $payload['description'] = trim((string) $input['description']);
        }

        return $payload;
    }

    /**
     * Update a Device's Custom Fields and/or local_config_context_data JSON in Nautobot.
     *
     * @param array<string, mixed> $customFields
     * @return array{ok:bool,message:string,before?:array<string,mixed>,device_uuid?:string}
     */
    public function updateCustomFieldsAndContext(object $lnmsDevice, array $customFields, ?string $localContextJson = null): array
    {
        $match = $this->matcher->find($lnmsDevice);
        if ($match['device'] === null) {
            return ['ok' => false, 'message' => 'Device not found in Nautobot.'];
        }
        $deviceUuid = (string) ($match['device']['id'] ?? '');
        $payload = [];
        $before = [];
        if ($customFields !== []) {
            $payload['custom_fields'] = $customFields;
            $existingCf = is_array($match['device']['custom_fields'] ?? null) ? $match['device']['custom_fields'] : [];
            $beforeCf = [];
            foreach (array_keys($customFields) as $cfKey) {
                $beforeCf[(string) $cfKey] = $existingCf[$cfKey] ?? null;
            }
            $before['custom_fields'] = $beforeCf;
        }
        if ($localContextJson !== null) {
            $before['local_config_context_data'] = $match['device']['local_config_context_data'] ?? null;
            $trimmed = trim($localContextJson);
            if ($trimmed === '') {
                $payload['local_config_context_data'] = null;
            } else {
                $decoded = json_decode($trimmed, true);
                if (! is_array($decoded)) {
                    return ['ok' => false, 'message' => 'Local Config Context must be a valid JSON object.', 'before' => $before, 'device_uuid' => $deviceUuid];
                }
                $payload['local_config_context_data'] = $decoded;
            }
        }
        if ($payload === []) {
            return ['ok' => false, 'message' => 'Nothing to update.'];
        }

        $res = $this->client->patch('/api/dcim/devices/'.rawurlencode($deviceUuid).'/', $payload);
        if (! $res['ok']) {
            return ['ok' => false, 'message' => $res['error'] ?? 'Failed to update device fields', 'before' => $before, 'device_uuid' => $deviceUuid];
        }
        $this->forgetDeviceCache((int) ($lnmsDevice->device_id ?? 0));

        return ['ok' => true, 'message' => 'Updated in Nautobot.', 'before' => $before, 'device_uuid' => $deviceUuid];
    }

    /**
     * Update a DLM Support Contract (number, start, end, comments) in Nautobot (verifying device ownership).
     *
     * @param array<string, mixed> $input
     * @return array{ok:bool,message:string,before?:array<string,mixed>,forbidden?:bool}
     */
    public function updateContract(string $contractId, array $input, int $lnmsDeviceId = 0, ?object $lnmsDevice = null): array
    {
        $before = [];
        if ($lnmsDevice !== null) {
            $own = $this->assertObjectOwnedByDevice('contract', $contractId, $lnmsDevice);
            if (! $own['ok']) {
                return ['ok' => false, 'forbidden' => ! empty($own['forbidden']), 'message' => $own['message']];
            }
            $before = $own['before'];
        }
        $payload = self::buildContractPatchPayload($input);
        if ($payload === []) {
            return ['ok' => false, 'message' => 'No contract fields to update.'];
        }
        $res = $this->client->patch('/api/plugins/nautobot-device-lifecycle-mgmt/contract/'.rawurlencode($contractId).'/', $payload);
        if (! $res['ok']) {
            return ['ok' => false, 'message' => $res['error'] ?? 'Failed to update contract'];
        }
        $this->forgetDeviceCache($lnmsDeviceId);

        return ['ok' => true, 'message' => 'Support contract updated in Nautobot.', 'before' => $before];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function buildContractPatchPayload(array $input): array
    {
        $payload = [];
        if (array_key_exists('number', $input)) {
            $payload['number'] = trim((string) $input['number']);
        }
        foreach (['start', 'end'] as $dateKey) {
            if (array_key_exists($dateKey, $input)) {
                $val = trim((string) $input[$dateKey]);
                if ($val === '' || preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $val)) {
                    $payload[$dateKey] = $val !== '' ? $val : null;
                }
            }
        }
        if (array_key_exists('comments', $input)) {
            $payload['comments'] = trim((string) $input['comments']);
        }

        return $payload;
    }

    /**
     * Update a Nautobot 3.x VPN Tunnel (status, description) (verifying endpoint ownership).
     *
     * @param array<string, mixed> $input
     * @return array{ok:bool,message:string,before?:array<string,mixed>,forbidden?:bool}
     */
    public function updateVpnTunnel(string $tunnelId, array $input, int $lnmsDeviceId = 0, ?object $lnmsDevice = null): array
    {
        $before = [];
        if ($lnmsDevice !== null) {
            $own = $this->assertObjectOwnedByDevice('vpn_tunnel', $tunnelId, $lnmsDevice);
            if (! $own['ok']) {
                return ['ok' => false, 'forbidden' => ! empty($own['forbidden']), 'message' => $own['message']];
            }
            $before = $own['before'];
        }
        $payload = [];
        if (array_key_exists('status', $input) && trim((string) $input['status']) !== '') {
            $payload['status'] = trim((string) $input['status']);
        }
        if (array_key_exists('description', $input)) {
            $payload['description'] = trim((string) $input['description']);
        }
        if ($payload === []) {
            return ['ok' => false, 'message' => 'No VPN tunnel fields to update.'];
        }
        $res = $this->client->patch('/api/vpn/vpn-tunnels/'.rawurlencode($tunnelId).'/', $payload);
        if (! $res['ok']) {
            return ['ok' => false, 'message' => $res['error'] ?? 'Failed to update VPN tunnel'];
        }
        $this->forgetDeviceCache($lnmsDeviceId);

        return ['ok' => true, 'message' => 'VPN tunnel updated in Nautobot.', 'before' => $before];
    }

    /**
     * Check whether a device role represents passive/non-pollable infrastructure
     * that should never be flagged as a LibreNMS Monitoring Gap.
     */
    public static function isPassiveRole(string $role): bool
    {
        $r = strtolower(trim($role));
        if ($r === '') {
            return false;
        }
        foreach (['patch panel', 'patch-panel', 'patchpanel', 'pdu', 'passive', 'cabinet', 'rack', 'cable management', 'odf', 'power panel', 'breaker'] as $needle) {
            if (str_contains($r, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Pure check whether a loaded cable detail array terminates on `$deviceUuid`.
     *
     * @param array<string, mixed> $detail
     */
    public static function cableDetailBelongsToDevice(array $detail, string $deviceUuid): bool
    {
        if ($deviceUuid === '') {
            return false;
        }
        if (isset($detail['side_a']) && is_array($detail['side_a']) && (string) ($detail['side_a']['device_id'] ?? '') === $deviceUuid) {
            return true;
        }
        foreach (($detail['side_b'] ?? []) as $slot) {
            if (is_array($slot) && (string) ($slot['device_id'] ?? '') === $deviceUuid) {
                return true;
            }
        }

        return false;
    }

    /** @return array{ok:bool,uuid:string,device?:array<string,mixed>,message:string} */
    private function resolveSafeDeviceUuid(object $lnmsDevice): array
    {
        $match = $this->matcher->find($lnmsDevice);
        if ($match['device'] === null) {
            return ['ok' => false, 'uuid' => '', 'message' => 'Device not found in Nautobot.'];
        }
        $uuid = (string) ($match['device']['id'] ?? '');
        if ($uuid === '') {
            return ['ok' => false, 'uuid' => '', 'message' => 'Matched Nautobot device has no UUID.'];
        }

        return ['ok' => true, 'uuid' => $uuid, 'device' => $match['device'], 'message' => ''];
    }

    /**
     * Enforce object-level authorization so a user with access to Device A cannot
     * read/modify/delete Nautobot objects belonging to Device B by guessing UUIDs.
     *
     * @return array{ok:bool,forbidden:bool,before:array<string,mixed>,message:string}
     */
    private function assertObjectOwnedByDevice(string $type, string $objectId, object $lnmsDevice): array
    {
        $dev = $this->resolveSafeDeviceUuid($lnmsDevice);
        if (! $dev['ok']) {
            return ['ok' => false, 'forbidden' => true, 'before' => [], 'message' => $dev['message']];
        }
        $deviceUuid = $dev['uuid'];
        $rawDev = $dev['device'] ?? [];

        switch ($type) {
            case 'interface':
                $res = $this->client->get('/api/dcim/interfaces/'.rawurlencode($objectId).'/', ['depth' => 1]);
                if (! $res['ok'] || ! is_array($res['data'])) {
                    return ['ok' => false, 'forbidden' => true, 'before' => [], 'message' => 'Interface not found or inaccessible.'];
                }
                if ((string) ($res['data']['device']['id'] ?? '') !== $deviceUuid) {
                    return ['ok' => false, 'forbidden' => true, 'before' => [], 'message' => 'Interface does not belong to this device.'];
                }

                return ['ok' => true, 'forbidden' => false, 'before' => ['name' => (string) ($res['data']['name'] ?? ''), 'description' => (string) ($res['data']['description'] ?? '')], 'message' => ''];

            case 'frontport':
            case 'rearport':
                $ep = $type === 'frontport' ? 'front-ports' : 'rear-ports';
                $label = $type === 'frontport' ? 'Front port' : 'Rear port';
                $res = $this->client->get('/api/dcim/'.$ep.'/'.rawurlencode($objectId).'/', ['depth' => 1]);
                if (! $res['ok'] || ! is_array($res['data'])) {
                    return ['ok' => false, 'forbidden' => true, 'before' => [], 'message' => $label.' not found or inaccessible.'];
                }
                if ((string) ($res['data']['device']['id'] ?? '') !== $deviceUuid) {
                    return ['ok' => false, 'forbidden' => true, 'before' => [], 'message' => $label.' does not belong to this device.'];
                }

                return ['ok' => true, 'forbidden' => false, 'before' => ['name' => (string) ($res['data']['name'] ?? '')], 'message' => ''];

            case 'cable':
                $detail = $this->loadCableWithTerminations($objectId);
                if ($detail === null) {
                    return ['ok' => false, 'forbidden' => true, 'before' => [], 'message' => 'Cable not found or inaccessible.'];
                }
                if (! self::cableDetailBelongsToDevice($detail, $deviceUuid)) {
                    return ['ok' => false, 'forbidden' => true, 'before' => [], 'message' => 'Cable does not terminate on this device.'];
                }

                return ['ok' => true, 'forbidden' => false, 'before' => ['label' => (string) ($detail['label'] ?? ''), 'status' => (string) ($detail['status'] ?? ''), 'type' => (string) ($detail['type'] ?? ''), 'color' => (string) ($detail['color'] ?? '')], 'message' => ''];

            case 'attachment':
                $res = $this->client->get('/api/extras/image-attachments/'.rawurlencode($objectId).'/', ['depth' => 1]);
                if (! $res['ok'] || ! is_array($res['data'])) {
                    return ['ok' => false, 'forbidden' => true, 'before' => [], 'message' => 'Image attachment not found or inaccessible.'];
                }
                $objId = (string) ($res['data']['object_id'] ?? '');
                $allowedIds = array_filter([
                    $deviceUuid,
                    (string) ($rawDev['rack']['id'] ?? ''),
                    (string) ($rawDev['location']['id'] ?? ''),
                ]);
                if ($objId === '' || ! in_array($objId, $allowedIds, true)) {
                    return ['ok' => false, 'forbidden' => true, 'before' => [], 'message' => 'Image attachment does not belong to this device, rack, or location.'];
                }

                return ['ok' => true, 'forbidden' => false, 'before' => ['name' => (string) ($res['data']['name'] ?? ''), 'object_id' => $objId], 'message' => ''];

            case 'contact_assoc':
                $res = $this->client->get('/api/extras/contact-associations/'.rawurlencode($objectId).'/', ['depth' => 1]);
                if (! $res['ok'] || ! is_array($res['data'])) {
                    return ['ok' => false, 'forbidden' => true, 'before' => [], 'message' => 'Contact association not found or inaccessible.'];
                }
                if ((string) ($res['data']['associated_object_id'] ?? '') !== $deviceUuid) {
                    return ['ok' => false, 'forbidden' => true, 'before' => [], 'message' => 'Contact association does not belong to this device.'];
                }

                return ['ok' => true, 'forbidden' => false, 'before' => ['contact' => (string) ($res['data']['contact']['name'] ?? $res['data']['team']['name'] ?? ''), 'role' => (string) ($res['data']['role']['name'] ?? '')], 'message' => ''];

            case 'circuit':
                $circuits = $this->fetchCircuits($deviceUuid, $this->client->baseUrl());
                foreach ($circuits['items'] as $c) {
                    if ((string) ($c['id'] ?? '') === $objectId) {
                        return ['ok' => true, 'forbidden' => false, 'before' => ['cid' => (string) ($c['cid'] ?? ''), 'status' => (string) ($c['status'] ?? ''), 'commit_rate' => $c['commit_rate'] ?? null, 'description' => (string) ($c['description'] ?? '')], 'message' => ''];
                    }
                }

                return ['ok' => false, 'forbidden' => true, 'before' => [], 'message' => 'Circuit does not terminate on this device.'];

            case 'contract':
                $res = $this->client->get('/api/plugins/nautobot-device-lifecycle-mgmt/contract/'.rawurlencode($objectId).'/', ['depth' => 1]);
                if (! $res['ok'] || ! is_array($res['data'])) {
                    return ['ok' => false, 'forbidden' => true, 'before' => [], 'message' => 'Support contract not found or inaccessible.'];
                }
                $assigned = $res['data']['devices'] ?? [];
                $foundDev = false;
                if (is_array($assigned)) {
                    foreach ($assigned as $ad) {
                        $adId = is_array($ad) ? (string) ($ad['id'] ?? '') : (string) $ad;
                        if ($adId === $deviceUuid) {
                            $foundDev = true;
                            break;
                        }
                    }
                }
                if (! $foundDev) {
                    $lc = $this->fetchLifecycle(DeviceMatcher::normalizeDevice($rawDev, $this->client->baseUrl()), $this->client->baseUrl());
                    foreach (($lc['contracts'] ?? []) as $c) {
                        if ((string) ($c['id'] ?? '') === $objectId) {
                            $foundDev = true;
                            break;
                        }
                    }
                }
                if (! $foundDev) {
                    return ['ok' => false, 'forbidden' => true, 'before' => [], 'message' => 'Support contract is not associated with this device.'];
                }

                return ['ok' => true, 'forbidden' => false, 'before' => ['number' => (string) ($res['data']['number'] ?? ''), 'start' => (string) ($res['data']['start'] ?? ''), 'end' => (string) ($res['data']['end'] ?? ''), 'comments' => (string) ($res['data']['comments'] ?? '')], 'message' => ''];

            case 'vpn_tunnel':
                $tunnels = $this->fetchVpnTunnels($deviceUuid, $this->client->baseUrl());
                foreach (($tunnels['items'] ?? []) as $t) {
                    if ((string) ($t['id'] ?? '') === $objectId) {
                        return ['ok' => true, 'forbidden' => false, 'before' => ['name' => (string) ($t['name'] ?? ''), 'status' => (string) ($t['status'] ?? ''), 'description' => (string) ($t['description'] ?? '')], 'message' => ''];
                    }
                }

                return ['ok' => false, 'forbidden' => true, 'before' => [], 'message' => 'VPN tunnel does not terminate on this device.'];
        }

        return ['ok' => false, 'forbidden' => true, 'before' => [], 'message' => 'Unsupported object ownership check.'];
    }

    /**
     * List enabled Nautobot Jobs for the Settings UI Job Picker.
     *
     * @return array{ok:bool,jobs:list<array{id:string,name:string,grouping:string}>,error:string|null}
     */
    public function listAvailableJobs(): array
    {
        $res = $this->client->listEndpoint('/api/extras/jobs/', ['enabled' => 'true', 'limit' => 100]);
        if (! $res['available']) {
            return ['ok' => false, 'jobs' => [], 'error' => $res['error'] ?? 'Unable to list Nautobot jobs'];
        }
        $jobs = [];
        foreach ($res['items'] as $j) {
            if (! empty($j['id']) && ! empty($j['name'])) {
                $jobs[] = [
                    'id' => (string) $j['id'],
                    'name' => (string) $j['name'],
                    'grouping' => (string) ($j['grouping'] ?? ''),
                ];
            }
        }

        return ['ok' => true, 'jobs' => $jobs, 'error' => null];
    }

    public static function forgetFleetCache(): void
    {
        if (! class_exists(Cache::class)) {
            return;
        }
        try {
            $fleetKey = self::fleetCacheKey();
            Cache::forget('nautobot.fleet.overview');
            Cache::forget('nautobot.fleet.overview.stale');
            Cache::forget($fleetKey);
            Cache::forget($fleetKey.'.stale');
        } catch (Throwable) {
            // ignore cache errors
        }
    }

    public function forgetDeviceCache(int $deviceId): void
    {
        if (! class_exists(Cache::class)) {
            return;
        }
        try {
            if ($deviceId > 0) {
                $devKey = self::deviceCacheKey($deviceId);
                Cache::forget('nautobot.device.'.$deviceId);
                Cache::forget('nautobot.device.'.$deviceId.'.stale');
                Cache::forget($devKey);
                Cache::forget($devKey.'.stale');
                $pcKey = PortCheckService::cacheKey($deviceId);
                Cache::forget($pcKey);
                Cache::forget($pcKey.'.stale');
                $pv = (int) Cache::get('nautobot.port_ver.'.$deviceId, 1);
                Cache::put('nautobot.port_ver.'.$deviceId, $pv + 1, 86400 * 30);
            }
            self::forgetFleetCache();
        } catch (Throwable) {
            // ignore cache errors
        }
    }

    /**
     * Proxy an ImageAttachment from Nautobot by attachment UUID so API credentials stay server-side.
     * When `$lnmsDevice` is provided (restricted users), verifies the attachment belongs to that
     * device, its rack, or its location before fetching image bytes.
     *
     * @return array{ok:bool,status:int,body:string,content_type:string,error:string|null}
     */
    public function proxyImage(string $attachmentId, ?object $lnmsDevice = null): array
    {
        if ($lnmsDevice !== null) {
            $own = $this->assertObjectOwnedByDevice('attachment', $attachmentId, $lnmsDevice);
            if (! $own['ok']) {
                return ['ok' => false, 'status' => 403, 'body' => '', 'content_type' => '', 'nautobot_url' => '', 'error' => $own['message']];
            }
        }

        $meta = $this->client->get('/api/extras/image-attachments/'.rawurlencode($attachmentId).'/');
        if (! $meta['ok'] || ! is_array($meta['data']) || empty($meta['data']['image'])) {
            return ['ok' => false, 'status' => 404, 'body' => '', 'content_type' => '', 'nautobot_url' => '', 'error' => 'Image attachment not found'];
        }

        $imageUrl = (string) $meta['data']['image'];
        $res = $this->client->getRaw($imageUrl);
        $res['nautobot_url'] = $imageUrl;

        return $res;
    }

    /** @return list<array{name:string,role:string,scope:string,phone:string,email:string,team:string,comments:string}> */
    private function fetchContacts(array $nbDevice): array
    {
        return $this->fetchContactsWithMeta($nbDevice)['items'];
    }

    /** @return array{items:list<array{name:string,role:string,scope:string,phone:string,email:string,team:string,comments:string}>,complete:bool,state:string} */
    private function fetchContactsWithMeta(array $nbDevice): array
    {
        $scopes = [
            'Device' => (string) ($nbDevice['id'] ?? ''),
            'Location' => (string) ($nbDevice['location_id'] ?? ''),
            'Tenant' => (string) ($nbDevice['tenant_id'] ?? ''),
        ];
        $scopeTypes = [
            'Device' => 'dcim.device',
            'Location' => 'dcim.location',
            'Tenant' => 'tenancy.tenant',
        ];
        $seen = [];
        $out = [];
        $complete = true;
        $seenStates = [];
        foreach ($scopes as $scope => $objId) {
            if ($objId === '') {
                continue;
            }
            $res = $this->client->listEndpoint('/api/extras/contact-associations/', [
                'associated_object_type' => $scopeTypes[$scope] ?? '',
                'associated_object_id' => $objId,
                'depth' => 1,
                'limit' => 25,
            ]);
            if (! $res['available']) {
                $complete = false;
                $seenStates[] = (string) ($res['state'] ?? NautobotClient::classifyFetchStatus((int) ($res['http_status'] ?? 0)));
                continue;
            }
            $seenStates[] = 'ok';
            foreach ($res['items'] as $assoc) {
                $c = is_array($assoc['contact'] ?? null) ? $assoc['contact'] : [];
                $team = is_array($assoc['team'] ?? null) ? $assoc['team'] : [];
                $name = (string) ($c['name'] ?? $team['name'] ?? '');
                if ($name === '') {
                    continue;
                }
                $role = (string) ($assoc['role']['name'] ?? $assoc['role']['display'] ?? 'Contact');
                $key = strtolower($name.'|'.$role);
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $out[] = [
                    'assoc_id' => (string) ($assoc['id'] ?? ''),
                    'name' => $name,
                    'role' => $role,
                    'scope' => $scope,
                    'phone' => (string) ($c['phone'] ?? $team['phone'] ?? ''),
                    'email' => (string) ($c['email'] ?? $team['email'] ?? ''),
                    'team' => (string) ($team['name'] ?? ''),
                    'comments' => trim((string) ($c['comments'] ?? $team['comments'] ?? '')),
                ];
            }
        }
        $state = self::combineSectionStates($seenStates);

        return ['items' => $out, 'complete' => $complete, 'state' => $state];
    }

    /** @return list<array{id:string,name:string,scope:string,proxy_url:string,nautobot_url:string}> */
    private function fetchImages(array $nbDevice): array
    {
        return $this->fetchImagesWithMeta($nbDevice)['items'];
    }

    /** @return array{items:list<array{id:string,name:string,scope:string,proxy_url:string,nautobot_url:string}>,complete:bool,state:string} */
    private function fetchImagesWithMeta(array $nbDevice): array
    {
        $scopes = [
            'Device' => (string) ($nbDevice['id'] ?? ''),
            'Rack' => (string) ($nbDevice['rack_id'] ?? ''),
            'Location' => (string) ($nbDevice['location_id'] ?? ''),
        ];
        $scopeTypes = [
            'Device' => 'dcim.device',
            'Rack' => 'dcim.rack',
            'Location' => 'dcim.location',
            'Tenant' => 'tenancy.tenant',
        ];
        $out = [];
        $complete = true;
        $seenStates = [];
        foreach ($scopes as $scope => $objId) {
            if ($objId === '') {
                continue;
            }
            $res = $this->client->listEndpoint('/api/extras/image-attachments/', [
                'content_type' => $scopeTypes[$scope] ?? '',
                'object_id' => $objId,
                'limit' => 10,
            ]);
            if (! $res['available']) {
                $complete = false;
                $seenStates[] = (string) ($res['state'] ?? NautobotClient::classifyFetchStatus((int) ($res['http_status'] ?? 0)));
                continue;
            }
            $seenStates[] = 'ok';
            foreach ($res['items'] as $img) {
                $id = (string) ($img['id'] ?? '');
                if ($id === '') {
                    continue;
                }
                $out[] = [
                    'id' => $id,
                    'name' => (string) ($img['name'] ?: ($scope.' photo')),
                    'scope' => $scope,
                    'proxy_url' => '/plugin/nautobot/image/'.rawurlencode($id),
                    'nautobot_url' => (string) ($img['image'] ?? ''),
                ];
            }
        }
        $state = self::combineSectionStates($seenStates);

        return ['items' => $out, 'complete' => $complete, 'state' => $state];
    }

    /** @param list<string> $states */
    private static function combineSectionStates(array $states): string
    {
        if (in_array('failed', $states, true)) {
            return 'failed';
        }
        if (in_array('no_permission', $states, true)) {
            return 'no_permission';
        }
        if ($states !== [] && count(array_filter($states, static fn (string $s): bool => $s === 'not_installed')) === count($states)) {
            return 'not_installed';
        }

        return 'ok';
    }

    /** @return array<string, mixed>|null */
    private function fetchRackElevation(array $nbDevice, string $baseUrl): ?array
    {
        $rackId = (string) ($nbDevice['rack_id'] ?? '');
        if ($rackId === '') {
            return null;
        }
        $res = $this->client->listEndpoint('/api/dcim/devices/', [
            'rack' => $rackId,
            'depth' => 1,
            'limit' => 100,
        ]);
        if (! $res['available']) {
            $res = $this->client->listEndpoint('/api/dcim/devices/', [
                'rack_id' => $rackId,
                'depth' => 1,
                'limit' => 100,
            ]);
        }
        if (! $res['available']) {
            return null;
        }

        $units = [];
        foreach ($res['items'] as $d) {
            $pos = isset($d['position']) && is_numeric($d['position']) ? (int) $d['position'] : null;
            if ($pos === null) {
                continue;
            }
            $name = (string) ($d['name'] ?? '');
            $id = (string) ($d['id'] ?? '');
            $uHeight = max(1, (int) ($d['device_type']['u_height'] ?? 1));
            $units[] = [
                'id' => $id,
                'name' => $name,
                'position' => $pos,
                'u_height' => $uHeight,
                'face' => (string) ($d['face']['label'] ?? $d['face']['value'] ?? 'Front'),
                'is_current' => $id === ($nbDevice['id'] ?? ''),
                'ui_url' => $baseUrl !== '' && $id !== '' ? $baseUrl.'/dcim/devices/'.$id.'/' : '',
                'lnms_url' => self::lookupLocalDeviceUrl($name),
            ];
        }
        usort($units, static fn (array $a, array $b): int => $b['position'] <=> $a['position']);

        $rackHeight = max(12, (int) ($nbDevice['rack_u_height'] ?? 42));
        $curPos = $nbDevice['position_num'] ?? null;
        $minU = $curPos !== null ? max(1, $curPos - 5) : 1;
        $maxU = $curPos !== null ? min($rackHeight, $curPos + 6) : min($rackHeight, 16);

        return [
            'rack_name' => (string) ($nbDevice['rack'] ?? ''),
            'rack_url' => (string) ($nbDevice['rack_url'] ?? ''),
            'u_height' => $rackHeight,
            'window_min' => $minU,
            'window_max' => $maxU,
            'units' => $units,
        ];
    }

    /** @return list<array{name:string,peer:string,cable:string,draw:string}> */
    private function fetchPowerPorts(string $deviceUuid): array
    {
        return $this->fetchPowerPortsWithState($deviceUuid)['items'];
    }

    /** @return array{items:list<array{name:string,peer:string,cable:string,draw:string}>,state:string} */
    private function fetchPowerPortsWithState(string $deviceUuid): array
    {
        $res = $this->listDeviceEndpoint('/api/dcim/power-ports/', $deviceUuid, 20);
        $state = (string) ($res['state'] ?? ($res['available'] ? 'ok' : NautobotClient::classifyFetchStatus((int) ($res['http_status'] ?? 0))));
        $out = [];
        foreach ($res['items'] as $pp) {
            $ep = $pp['connected_endpoint'] ?? null;
            $peer = '';
            if (is_array($ep)) {
                $dev = (string) ($ep['device']['name'] ?? $ep['power_panel']['name'] ?? '');
                $port = (string) ($ep['name'] ?? $ep['display'] ?? '');
                $peer = trim($dev !== '' ? $dev.' : '.$port : $port);
            }
            $draw = '';
            if (! empty($pp['allocated_draw'])) {
                $draw = $pp['allocated_draw'].'W';
            } elseif (! empty($pp['maximum_draw'])) {
                $draw = 'max '.$pp['maximum_draw'].'W';
            }
            $out[] = [
                'name' => (string) ($pp['name'] ?? ''),
                'peer' => $peer,
                'cable' => (string) ($pp['cable']['label'] ?? $pp['cable']['display'] ?? ''),
                'draw' => $draw,
            ];
        }

        return ['items' => $out, 'state' => $state];
    }

    /**
     * Fetch recent & active Nautobot Job Results (up to 5 pages / 200 jobs)
     * associated with this device.
     *
     * @param array<string, mixed> $nbDevice
     * @return array{enabled:bool,state:string,scanned_count:int,note:string,items:list<array<string,string>>}
     */
    private function fetchDeviceJobResults(array $nbDevice, string $baseUrl): array
    {
        $res = $this->client->listAll('/api/extras/job-results/', [
            'limit' => 40,
            'depth' => 1,
        ], 5, 200);
        $state = (string) ($res['state'] ?? ($res['available'] ? 'ok' : NautobotClient::classifyFetchStatus((int) ($res['http_status'] ?? 0))));
        if (! $res['available']) {
            return ['enabled' => true, 'state' => $state, 'scanned_count' => 0, 'note' => '', 'items' => []];
        }
        $scanned = count($res['items']);

        return [
            'enabled' => true,
            'state' => $state,
            'scanned_count' => $scanned,
            'note' => 'Searched in the latest '.$scanned.' jobs',
            'items' => self::filterDeviceJobResults(
                $res['items'],
                (string) ($nbDevice['id'] ?? ''),
                (string) ($nbDevice['name'] ?? ''),
                $baseUrl
            ),
        ];
    }

    /**
     * Filter Nautobot JobResult payloads to those targeting a specific device (by UUID or hostname)
     * or currently running/pending on it.
     *
     * @param list<array<string, mixed>> $results
     * @return list<array<string, string>>
     */
    public static function filterDeviceJobResults(array $results, string $deviceUuid, string $deviceName, string $baseUrl): array
    {
        $out = [];
        $needleUuid = strtolower(trim($deviceUuid));
        $needleName = strtolower(trim($deviceName));

        foreach ($results as $jr) {
            if (! is_array($jr)) {
                continue;
            }
            $blob = strtolower((string) json_encode([
                $jr['task_kwargs'] ?? null,
                $jr['celery_kwargs'] ?? null,
                $jr['task_args'] ?? null,
                $jr['name'] ?? null,
            ], JSON_UNESCAPED_SLASHES));

            $matched = ($needleUuid !== '' && str_contains($blob, $needleUuid))
                || ($needleName !== '' && str_contains($blob, $needleName));
            if (! $matched) {
                continue;
            }

            $id = (string) ($jr['id'] ?? '');
            $status = strtoupper(self::choiceLabel($jr['status'] ?? null));
            $user = is_array($jr['user'] ?? null)
                ? (string) ($jr['user']['username'] ?? $jr['user']['display'] ?? 'system')
                : (string) ($jr['user'] ?? 'system');

            $out[] = [
                'id' => $id,
                'name' => (string) ($jr['name'] ?? $jr['job_model']['name'] ?? 'Nautobot Job'),
                'status' => $status !== '' ? $status : 'UNKNOWN',
                'user' => $user !== '' ? $user : 'system',
                'created' => substr((string) ($jr['date_created'] ?? $jr['created'] ?? ''), 0, 19),
                'done' => substr((string) ($jr['date_done'] ?? ''), 0, 19),
                'url' => $baseUrl !== '' && $id !== '' ? $baseUrl.'/extras/job-results/'.$id.'/' : '',
            ];
            if (count($out) >= 12) {
                break;
            }
        }

        return $out;
    }

    /** @return array{notes:list<array<string,string>>,changes:list<array<string,string>>,notes_state:string,changes_state:string} */
    private function fetchNotesAndChanges(string $deviceUuid): array
    {
        $notes = [];
        $nRes = $this->client->listEndpoint('/api/extras/notes/', [
            'assigned_object_type' => 'dcim.device',
            'assigned_object_id' => $deviceUuid,
            'limit' => 10,
        ]);
        $notesState = (string) ($nRes['state'] ?? ($nRes['available'] ? 'ok' : NautobotClient::classifyFetchStatus((int) ($nRes['http_status'] ?? 0))));
        foreach ($nRes['items'] as $n) {
            $notes[] = [
                'user' => (string) ($n['user_name'] ?? $n['user']['username'] ?? 'Nautobot'),
                'created' => substr((string) ($n['created'] ?? ''), 0, 16),
                'note' => trim((string) ($n['note'] ?? '')),
            ];
        }

        $changes = [];
        $cRes = $this->client->listEndpoint('/api/extras/object-changes/', [
            'changed_object_type' => 'dcim.device',
            'changed_object_id' => $deviceUuid,
            'limit' => 8,
        ]);
        $changesState = (string) ($cRes['state'] ?? ($cRes['available'] ? 'ok' : NautobotClient::classifyFetchStatus((int) ($cRes['http_status'] ?? 0))));
        foreach ($cRes['items'] as $ch) {
            $changes[] = [
                'time' => substr((string) ($ch['time'] ?? ''), 0, 16),
                'user' => (string) ($ch['user_name'] ?? 'system'),
                'action' => (string) ($ch['action']['label'] ?? $ch['action']['value'] ?? 'update'),
                'summary' => (string) ($ch['object_repr'] ?? ''),
            ];
        }

        return ['notes' => $notes, 'changes' => $changes, 'notes_state' => $notesState, 'changes_state' => $changesState];
    }

    /** @return list<array<string, mixed>> */
    private function fetchVirtualChassisPeers(array $nbDevice, string $baseUrl): array
    {
        return $this->fetchVirtualChassisPeersWithState($nbDevice, $baseUrl)['items'];
    }

    /** @return array{items:list<array<string, mixed>>,state:string} */
    private function fetchVirtualChassisPeersWithState(array $nbDevice, string $baseUrl): array
    {
        $vcId = (string) ($nbDevice['virtual_chassis_id'] ?? '');
        if ($vcId === '') {
            return ['items' => [], 'state' => 'ok'];
        }
        $res = $this->client->listEndpoint('/api/dcim/devices/', [
            'virtual_chassis' => $vcId,
            'limit' => 20,
        ]);
        if (! $res['available'] && (int) ($res['http_status'] ?? 0) === 400) {
            $res = $this->client->listEndpoint('/api/dcim/devices/', [
                'virtual_chassis_id' => $vcId,
                'limit' => 20,
            ]);
        }
        $state = (string) ($res['state'] ?? ($res['available'] ? 'ok' : NautobotClient::classifyFetchStatus((int) ($res['http_status'] ?? 0))));
        $out = [];
        foreach ($res['items'] as $d) {
            $name = (string) ($d['name'] ?? '');
            $id = (string) ($d['id'] ?? '');
            $vcPos = isset($d['vc_position']) && is_numeric($d['vc_position']) ? (int) $d['vc_position'] : null;
            $out[] = [
                'id' => $id,
                'virtual_chassis_id' => (string) ($d['virtual_chassis']['id'] ?? $vcId),
                'name' => $name,
                'vc_position' => $vcPos,
                'position' => $vcPos !== null ? '#'.$vcPos : '',
                'serial' => trim((string) ($d['serial'] ?? '')),
                'ui_url' => $baseUrl !== '' && $id !== '' ? $baseUrl.'/dcim/devices/'.$id.'/' : '',
                'lnms_url' => self::lookupLocalDeviceUrl($name),
                'is_current' => $id === ($nbDevice['id'] ?? ''),
            ];
        }
        usort($out, static fn (array $a, array $b): int => ($a['vc_position'] ?? 999) <=> ($b['vc_position'] ?? 999));

        return ['items' => $out, 'state' => $state];
    }

    /** @return array<string, mixed>|null */
    private function fetchPortCircuit(string $deviceUuid, string $ifaceName, string $baseUrl): ?array
    {
        $circuits = $this->fetchCircuits($deviceUuid, $baseUrl);
        foreach ($circuits['items'] as $c) {
            if (strcasecmp((string) ($c['interface'] ?? ''), $ifaceName) === 0) {
                $c['maintenances'] = $circuits['maintenances'];

                return $c;
            }
        }

        return null;
    }

    /**
     * Attach local LibreNMS device/port URLs to Side B lanes when the peer exists in LibreNMS.
     *
     * @param list<array<string, mixed>> $lanes
     * @return list<array<string, mixed>>
     */
    private function enrichLanesWithLocalLinks(array $lanes): array
    {
        foreach ($lanes as &$lane) {
            $lane['lnms_device_url'] = '';
            $lane['lnms_port_url'] = '';
            if (! $lane['connected'] || empty($lane['endpoint']) || ! str_contains((string) $lane['endpoint'], ' / ')) {
                continue;
            }
            [$peerDev, $peerPort] = array_map('trim', explode(' / ', (string) $lane['endpoint'], 2));
            $devId = self::lookupLocalDeviceId($peerDev);
            if ($devId !== null) {
                $lane['lnms_device_url'] = '/device/device='.$devId.'/';
                $portId = self::lookupLocalPortId($devId, $peerPort);
                if ($portId !== null) {
                    $lane['lnms_port_url'] = '/device/device='.$devId.'/tab=port/port='.$portId.'/';
                }
            }
        }
        unset($lane);

        return $lanes;
    }

    /**
     * Attach local LibreNMS device/port URLs to Device-tab cabled interfaces when the remote peer exists in LibreNMS.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function enrichCablesWithLocalLinks(array $items, int $localDeviceId = 0): array
    {
        $opticalSensors = $localDeviceId > 0 ? self::loadDeviceOpticalSensors($localDeviceId) : [];

        foreach ($items as &$item) {
            $item['local_port_url'] = '';
            $item['optical'] = null;
            $item['confidence'] = self::classifyCableConfidence($item);
            if ($localDeviceId > 0 && ! empty($item['name'])) {
                $localPortId = self::lookupLocalPortId($localDeviceId, (string) $item['name']);
                if ($localPortId !== null) {
                    $item['local_port_url'] = '/device/device='.$localDeviceId.'/tab=port/port='.$localPortId.'/';
                }
                if ($opticalSensors !== []) {
                    $item['optical'] = self::matchOpticalSensorsToPort((string) $item['name'], $opticalSensors);
                }
            }
            $item['remote_device_name'] = '';
            $item['remote_port_name'] = '';
            $item['remote_device_url'] = '';
            $item['remote_port_url'] = '';
            $remote = trim((string) ($item['remote'] ?? ''));
            if ($remote === '' || ! str_contains($remote, ' : ')) {
                continue;
            }
            [$peerDev, $peerPort] = array_map('trim', explode(' : ', $remote, 2));
            $links = self::resolveLocalEndpointLinks($peerDev, $peerPort);
            $item['remote_device_name'] = $peerDev;
            $item['remote_port_name'] = $peerPort;
            $item['remote_device_url'] = $links['device_url'];
            $item['remote_port_url'] = $links['port_url'];
        }
        unset($item);

        return $items;
    }

    /**
     * Load optical transceiver (dBm) sensors for a LibreNMS device in a single lightweight query.
     *
     * @return list<array{descr:string,current:float,low_limit:?float,low_warn:?float}>
     */
    private static function loadDeviceOpticalSensors(int $deviceId): array
    {
        if ($deviceId <= 0 || ! class_exists(\App\Models\Sensor::class)) {
            return [];
        }
        try {
            $rows = \App\Models\Sensor::query()
                ->where('device_id', $deviceId)
                ->where('sensor_class', 'dbm')
                ->where('sensor_deleted', 0)
                ->get(['sensor_descr', 'sensor_current', 'sensor_limit_low', 'sensor_limit_low_warn']);
            $out = [];
            foreach ($rows as $r) {
                if (! is_numeric($r->sensor_current ?? null)) {
                    continue;
                }
                $out[] = [
                    'descr' => (string) ($r->sensor_descr ?? ''),
                    'current' => (float) $r->sensor_current,
                    'low_limit' => is_numeric($r->sensor_limit_low ?? null) ? (float) $r->sensor_limit_low : null,
                    'low_warn' => is_numeric($r->sensor_limit_low_warn ?? null) ? (float) $r->sensor_limit_low_warn : null,
                ];
            }

            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Match LibreNMS dBm optical power sensors (TX/RX) to a Nautobot interface name.
     *
     * @param list<array{descr:string,current:float,low_limit:?float,low_warn:?float}> $sensors
     * @return array{tx:?float,rx:?float,status:string,label:string}|null
     */
    public static function matchOpticalSensorsToPort(string $ifName, array $sensors): ?array
    {
        return FiberDiagnosticsService::matchOpticalSensorsToPort($ifName, $sensors);
    }

    /**
     * Classify a documented Nautobot cable as physically verified cabling vs. a discovered
     * logical adjacency (LLDP/CDP — which may traverse patch panels, media converters,
     * passive optical infrastructure, unmanaged switches, or breakout connections).
     *
     * @param array<string, mixed> $cableItem
     * @return array{level:string,label:string,badge:string,tooltip:string}
     */
    public static function classifyCableConfidence(array $cableItem): array
    {
        return FiberDiagnosticsService::classifyCableConfidence($cableItem);
    }

    /** @return array{device_url:string,port_url:string} */
    private static function resolveLocalEndpointLinks(string $peerDev, string $peerPort = ''): array
    {
        $devId = self::lookupLocalDeviceId($peerDev);
        if ($devId === null) {
            return ['device_url' => '', 'port_url' => ''];
        }
        $deviceUrl = '/device/device='.$devId.'/';
        $portUrl = '';
        if ($peerPort !== '') {
            $portId = self::lookupLocalPortId($devId, $peerPort);
            if ($portId !== null) {
                $portUrl = '/device/device='.$devId.'/tab=port/port='.$portId.'/';
            }
        }

        return ['device_url' => $deviceUrl, 'port_url' => $portUrl];
    }

    private static function lookupLocalDeviceUrl(string $nbDeviceName): string
    {
        $id = self::lookupLocalDeviceId($nbDeviceName);

        return $id !== null ? '/device/device='.$id.'/' : '';
    }

    private static function lookupLocalDeviceId(string $nbDeviceName): ?int
    {
        if ($nbDeviceName === '' || ! class_exists(\App\Models\Device::class)) {
            return null;
        }
        try {
            $res = (new LocalDeviceResolver())->resolveByNameOnly($nbDeviceName, ['device_id']);
            if ($res['ambiguous'] || $res['device'] === null) {
                return null;
            }

            return (int) $res['device']->device_id;
        } catch (Throwable) {
            return null;
        }
    }

    private static function lookupLocalPortId(int $deviceId, string $ifName): ?int
    {
        if ($ifName === '' || ! class_exists(\App\Models\Port::class)) {
            return null;
        }
        try {
            $port = \App\Models\Port::query()
                ->where('device_id', $deviceId)
                ->where(function ($q) use ($ifName): void {
                    $q->where('ifName', $ifName)->orWhere('ifDescr', $ifName);
                })
                ->first(['port_id']);

            return $port !== null ? (int) $port->port_id : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Build a full network-wide Source-of-Truth reconciliation & documentation quality audit:
     * correctly matched, missing in Nautobot (shadow), monitoring gaps, ambiguous matches,
     * classified drift, fleet documentation quality bars, per-site quality scores, and 10-dimension filter facets.
     *
     * @param list<array<string, mixed>> $nbDevices
     * @param list<object>               $lnmsDevices
     * @param array<string, mixed>       $context Optional enrichments: locationHierarchy, locationResponsibles, hwDeviceTypeIds
     * @return array<string, mixed>
     */
    public static function buildFleetAudit(array $nbDevices, array $lnmsDevices, string $baseUrl, array $context = []): array
    {
        $locHierarchy = is_array($context['locationHierarchy'] ?? null) ? $context['locationHierarchy'] : [];
        $locResp = is_array($context['locationResponsibles'] ?? null) ? $context['locationResponsibles'] : [];
        $hwTypeIds = is_array($context['hwDeviceTypeIds'] ?? null) ? $context['hwDeviceTypeIds'] : [];
        $deviceBindings = is_array($context['deviceBindings'] ?? null) ? $context['deviceBindings'] : [];
        $deviceMap = is_array($context['deviceMap'] ?? null) ? $context['deviceMap'] : [];

        $nbAll = [];
        $serialCounts = [];
        $nbIpCounts = [];
        foreach ($nbDevices as $raw) {
            $norm = DeviceMatcher::normalizeDevice($raw, $baseUrl);
            $locId = (string) ($norm['location_id'] ?? '');
            $meta = self::extractFleetDeviceMetadata($norm, $locHierarchy[$locId] ?? [], $locResp[$locId] ?? '');
            $norm = array_merge($norm, $meta);
            $norm['has_lifecycle'] = $norm['device_type_id'] !== '' && isset($hwTypeIds[$norm['device_type_id']]);
            $nbAll[] = $norm;

            $sn = strtolower(trim((string) ($norm['serial'] ?? '')));
            if ($sn !== '') {
                $serialCounts[$sn] = ($serialCounts[$sn] ?? 0) + 1;
            }
            $ipKey = LocalDeviceResolver::canonicalIp((string) ($norm['primary_ip_clean'] ?? ''));
            if ($ipKey !== '') {
                $nbIpCounts[$ipKey] = ($nbIpCounts[$ipKey] ?? 0) + 1;
            }
        }
        $dupSerials = array_keys(array_filter($serialCounts, static fn (int $c): bool => $c > 1));

        $lnmsSerialCounts = [];
        $lnmsIpCounts = [];
        foreach ($lnmsDevices as $ld) {
            $lsn = strtolower(trim((string) ($ld->serial ?? '')));
            if ($lsn !== '') {
                $lnmsSerialCounts[$lsn] = ($lnmsSerialCounts[$lsn] ?? 0) + 1;
            }
            $lip = LocalDeviceResolver::canonicalIp(DeviceMatcher::extractIp($ld));
            if ($lip !== '') {
                $lnmsIpCounts[$lip] = ($lnmsIpCounts[$lip] ?? 0) + 1;
            }
        }

        // Reuse LocalDeviceResolver + groupByDeviceId() purely via in-memory index (zero DB queries).
        $resolver = new LocalDeviceResolver($deviceBindings, $deviceMap);
        $lnmsIndex = LocalDeviceResolver::indexDevices($lnmsDevices);
        $resolvedEntries = [];
        $matchedLnmsIds = [];
        $matchedNbIds = [];
        $ambiguousDevices = [];
        $ambiguousNbIds = [];
        $shadowDevices = [];
        $driftDevices = [];

        $pendingAmbiguous = [];
        foreach ($nbAll as $nb) {
            $matched = $resolver->resolveIndexed($nb['name'], $nb['id'] !== '' ? $nb['id'] : null, $lnmsIndex);
            if ($matched['ambiguous']) {
                // Fleet audit only: disambiguate same-name devices using UNIQUE serial, then UNIQUE IP on both sides.
                $lnmsCandidates = [];
                foreach ($matched['candidate_ids'] as $cid) {
                    if (isset($lnmsIndex['by_id'][$cid])) {
                        $lnmsCandidates[] = $lnmsIndex['by_id'][$cid];
                    }
                }
                $disamb = LocalDeviceResolver::disambiguateLnmsCandidatesBySerialOrIp(
                    $nb,
                    $lnmsCandidates,
                    $serialCounts,
                    $lnmsSerialCounts,
                    $nbIpCounts,
                    $lnmsIpCounts
                );
                if ($disamb !== null) {
                    $resolvedEntries[] = [
                        'nb' => $nb,
                        'device' => $disamb,
                        'device_id' => (int) ($disamb->device_id ?? 0),
                        'matched_by' => $matched['matched_by'].'_serial_or_ip',
                    ];
                    continue;
                }

                $pendingAmbiguous[] = [
                    'nb' => $nb,
                    'candidate_ids' => $matched['candidate_ids'],
                ];
                continue;
            }
            if ($matched['device'] === null) {
                continue;
            }
            $devId = (int) ($matched['device']->device_id ?? 0);
            $resolvedEntries[] = [
                'nb' => $nb,
                'device' => $matched['device'],
                'device_id' => $devId,
                'matched_by' => $matched['matched_by'],
            ];
        }

        $grouped = LocalDeviceResolver::groupByDeviceId($resolvedEntries, $resolver->pinnedUuidMap());

        $deferredGroupAmbiguous = [];
        foreach ($grouped['ambiguous'] as $devId => $amb) {
            $ld = $amb['device'];
            // Reverse direction (N Nautobot -> 1 LibreNMS): disambiguate strictly by UNIQUE serial/IP on both sides.
            $disambNb = LocalDeviceResolver::disambiguateNbCandidatesBySerialOrIp(
                $ld,
                $amb['records'],
                $serialCounts,
                $lnmsSerialCounts,
                $nbIpCounts,
                $lnmsIpCounts
            );
            if ($disambNb !== null) {
                $grouped['unique'][$devId] = [
                    'nb' => $disambNb,
                    'device' => $ld,
                    'device_id' => $devId,
                    'matched_by' => 'serial_or_ip',
                ];
                continue;
            }
            $deferredGroupAmbiguous[$devId] = $amb;
        }

        // Track clearly matched LibreNMS device IDs FIRST so they can never also appear as ambiguous or missing.
        $uniqueMatchedLnmsIds = [];
        foreach ($grouped['unique'] as $devId => $entry) {
            $uniqueMatchedLnmsIds[(int) $devId] = true;
            $matchedLnmsIds[(int) $devId] = true;
        }

        foreach ($deferredGroupAmbiguous as $devId => $amb) {
            if (isset($uniqueMatchedLnmsIds[$devId])) {
                continue;
            }
            $ld = $amb['device'];
            $matchedLnmsIds[$devId] = true;
            $pollInfo = self::classifyLastPolled($ld->last_polled ?? null);
            $locs = [];
            foreach ($amb['records'] as $rec) {
                $rKey = ($rec['id'] ?? '') !== '' ? (string) $rec['id'] : strtolower((string) ($rec['name'] ?? ''));
                if ($rKey !== '') {
                    $ambiguousNbIds[$rKey] = true;
                }
                $rLoc = is_array($rec['location'] ?? null)
                    ? (string) ($rec['location']['name'] ?? $rec['location']['display'] ?? '')
                    : (string) ($rec['location'] ?? '');
                if ($rLoc !== '') {
                    $locs[$rLoc] = true;
                }
            }
            $ambiguousDevices[$devId] = [
                'device_id' => $devId,
                'hostname' => (string) ($ld->hostname ?? ''),
                'reason' => 'Two possible matches',
                'candidate_count' => count($amb['records']),
                'locations' => implode(', ', array_keys($locs)),
                'last_polled' => $pollInfo['label'],
                'last_polled_bucket' => $pollInfo['bucket'],
                'issue_types' => ['ambiguous_match'],
            ];
        }

        // Pass 2: remove clearly matched LibreNMS devices from pending ambiguous candidates.
        // Never auto-match the last remaining candidate even if only one is left.
        foreach ($pendingAmbiguous as $pend) {
            $nb = $pend['nb'];
            $remainingIds = [];
            foreach ($pend['candidate_ids'] as $cid) {
                $cid = (int) $cid;
                if ($cid > 0 && ! isset($uniqueMatchedLnmsIds[$cid])) {
                    $remainingIds[] = $cid;
                }
            }
            if ($remainingIds === []) {
                // No LibreNMS candidates left after clear matches — do not hide this Nautobot device;
                // let normal monitoring-gap rules evaluate it.
                continue;
            }
            $ambNbKey = $nb['id'] !== '' ? $nb['id'] : strtolower($nb['name']);
            $ambiguousNbIds[$ambNbKey] = true;
            foreach ($remainingIds as $cid) {
                $matchedLnmsIds[$cid] = true;
                if (isset($ambiguousDevices[$cid])) {
                    continue;
                }
                $ld = $lnmsIndex['by_id'][$cid] ?? null;
                if ($ld !== null) {
                    $pollInfo = self::classifyLastPolled($ld->last_polled ?? null);
                    $ambiguousDevices[$cid] = [
                        'device_id' => $cid,
                        'hostname' => (string) ($ld->hostname ?? ''),
                        'reason' => 'Two possible matches',
                        'candidate_count' => count($pend['candidate_ids']),
                        'locations' => $nb['location'],
                        'last_polled' => $pollInfo['label'],
                        'last_polled_bucket' => $pollInfo['bucket'],
                        'issue_types' => ['ambiguous_match'],
                    ];
                }
            }
        }

        $matchedCount = 0;
        $matchedSiteByDeviceId = [];
        $matchedNbByDeviceId = [];
        $lnmsHostnameByNbKey = [];
        foreach ($grouped['unique'] as $devId => $entry) {
            $nb = $entry['nb'];
            $ld = $entry['device'];
            $matchedLnmsIds[$devId] = true;
            $nbKey = $nb['id'] !== '' ? $nb['id'] : strtolower($nb['name']);
            $matchedNbIds[$nbKey] = true;
            $ldHost = trim((string) ($ld->hostname ?? ''));
            if ($ldHost !== '') {
                $lnmsHostnameByNbKey[$nbKey] = $ldHost;
            }
            if ((int) $devId > 0) {
                if (trim((string) ($nb['location'] ?? '')) !== '') {
                    $matchedSiteByDeviceId[(int) $devId] = trim((string) $nb['location']);
                }
                if (trim((string) ($nb['id'] ?? '')) !== '') {
                    $matchedNbByDeviceId[(int) $devId] = [
                        'id' => (string) $nb['id'],
                        'name' => (string) ($nb['name'] ?? ''),
                    ];
                }
            }
            $matchedCount++;

            $drifts = DeviceMatcher::detectDrift($nb, $ld, null, $dupSerials);
            if (count($drifts) > 0) {
                $pollInfo = self::classifyLastPolled($ld->last_polled ?? null);
                $issueTypes = array_values(array_unique(array_map(static fn (array $d): string => (string) ($d['category'] ?? 'drift'), $drifts)));
                $driftLegacyNames = array_values(array_unique(array_filter(
                    [trim((string) ($nb['name'] ?? '')), $ldHost],
                    static fn (string $v): bool => $v !== ''
                )));
                $driftDevices[] = [
                    'device_id' => $devId,
                    'nautobot_id' => (string) ($nb['id'] ?? ''),
                    'virtual_chassis_id' => (string) ($nb['virtual_chassis_id'] ?? ''),
                    'hostname' => (string) ($ld->hostname ?? ''),
                    'nautobot_name' => $nb['name'],
                    'legacy_names' => $driftLegacyNames,
                    'ui_url' => $nb['ui_url'],
                    'region' => $nb['region'],
                    'country' => $nb['country'],
                    'location' => $nb['location'],
                    'role' => $nb['role'],
                    'vendor' => $nb['manufacturer'],
                    'model' => $nb['model'],
                    'responsible' => $nb['responsible'],
                    'domain' => $nb['domain'],
                    'environment' => $nb['environment'],
                    'last_polled' => $pollInfo['label'],
                    'last_polled_bucket' => $pollInfo['bucket'],
                    'issue_types' => $issueTypes,
                    'drifts' => $drifts,
                ];
            }
        }
        $ambiguousDevices = array_values($ambiguousDevices);

        foreach ($lnmsDevices as $ld) {
            $devId = (int) ($ld->device_id ?? 0);
            if (isset($matchedLnmsIds[$devId])) {
                continue;
            }
            $pollInfo = self::classifyLastPolled($ld->last_polled ?? null);
            $ldLoc = '';
            if (isset($ld->location)) {
                $ldLoc = is_object($ld->location) ? trim((string) ($ld->location->location ?? '')) : trim((string) $ld->location);
            }
            $shadowDevices[] = [
                'device_id' => $devId,
                'hostname' => (string) ($ld->hostname ?? ''),
                'os' => (string) ($ld->os ?? ''),
                'serial' => (string) ($ld->serial ?? ''),
                'location' => $ldLoc,
                'last_polled' => $pollInfo['label'],
                'last_polled_bucket' => $pollInfo['bucket'],
                'issue_types' => ['missing_in_nautobot'],
            ];
        }

        // Virtual chassis stack coverage, canonical device_key, and member names for legacy name matching.
        $coveredVcIds = [];
        $ambiguousVcIds = [];
        $vcCanonicalNbId = [];
        $vcCanonicalActiveNbId = [];
        $vcCanonicalFirstNbId = [];
        $vcMemberNames = [];
        $vcMemberIds = [];
        $vcStackNames = [];
        foreach ($nbAll as $nb) {
            $vcId = (string) ($nb['virtual_chassis_id'] ?? '');
            if ($vcId === '') {
                continue;
            }
            $nbKey = $nb['id'] !== '' ? $nb['id'] : strtolower($nb['name']);
            $nbUuid = trim((string) ($nb['id'] ?? ''));
            $vcNameItem = trim((string) ($nb['virtual_chassis_name'] ?? ''));
            if ($vcNameItem !== '' && ! isset($vcStackNames[$vcId])) {
                $vcStackNames[$vcId] = $vcNameItem;
            }
            if (! isset($vcMemberNames[$vcId])) {
                $vcMemberNames[$vcId] = [];
            }
            if (! isset($vcMemberIds[$vcId])) {
                $vcMemberIds[$vcId] = [];
            }
            if ($nbUuid !== '' && ! in_array($nbUuid, $vcMemberIds[$vcId], true)) {
                $vcMemberIds[$vcId][] = $nbUuid;
            }
            foreach ([$vcNameItem, trim((string) ($nb['name'] ?? '')), $lnmsHostnameByNbKey[$nbKey] ?? ''] as $mn) {
                if ($mn !== '' && ! in_array($mn, $vcMemberNames[$vcId], true)) {
                    $vcMemberNames[$vcId][] = $mn;
                }
            }
            if ($nbUuid !== '' && ! isset($vcCanonicalFirstNbId[$vcId])) {
                $vcCanonicalFirstNbId[$vcId] = $nbUuid;
            }
            if ($nbUuid !== '' && ! isset($vcCanonicalActiveNbId[$vcId]) && strcasecmp((string) $nb['status'], 'Active') === 0 && ! self::isPassiveRole((string) $nb['role'])) {
                $vcCanonicalActiveNbId[$vcId] = $nbUuid;
            }
            if (isset($matchedNbIds[$nbKey])) {
                $coveredVcIds[$vcId] = true;
                if ($nbUuid !== '' && ! isset($vcCanonicalNbId[$vcId])) {
                    $vcCanonicalNbId[$vcId] = $nbUuid;
                }
            } elseif (isset($ambiguousNbIds[$nbKey])) {
                $ambiguousVcIds[$vcId] = true;
            }
        }
        foreach ($vcMemberNames as $vcId => $_) {
            if (! isset($vcCanonicalNbId[$vcId])) {
                $vcCanonicalNbId[$vcId] = $vcCanonicalActiveNbId[$vcId] ?? ($vcCanonicalFirstNbId[$vcId] ?? '');
            }
        }

        $monitoringGaps = [];
        $coveredStackMembers = 0;
        $reportedUncoveredVcIds = [];
        $siteAgg = [];
        $nbTotal = count($nbAll);
        $withSerial = 0;
        $withIp = 0;
        $withRack = 0;
        $withPlatformSw = 0;
        $withLifecycle = 0;

        $facets = [
            'regions' => [], 'countries' => [], 'locations' => [], 'roles' => [],
            'vendors' => [], 'models' => [], 'responsibles' => [], 'domains' => [], 'environments' => [],
        ];

        // Pre-load accepted exceptions & stack rack/IP ownership before per-device scoring (Points 1, 3c, 5, 7a, 8).
        $exceptionsData = isset($context['exceptions']) && is_array($context['exceptions'])
            ? $context['exceptions']
            : DocumentationScoreStore::listExceptions();
        $excAllList = is_array($exceptionsData['all'] ?? null) ? $exceptionsData['all'] : [];
        $vcHasRack = [];
        $vcHasIp = [];
        foreach ($nbAll as $nb) {
            $vcId = (string) ($nb['virtual_chassis_id'] ?? '');
            if ($vcId !== '') {
                if (trim((string) $nb['rack']) !== '') {
                    $vcHasRack[$vcId] = true;
                }
                if (trim((string) $nb['primary_ip_clean']) !== '') {
                    $vcHasIp[$vcId] = true;
                }
            }
        }
        $isAccepted = static function (string $catKey, string $devName, string $siteName, string $targetType = '', string $targetId = '', ?array $legacyNames = null) use ($excAllList): bool {
            foreach ($excAllList as $ex) {
                if (! is_array($ex)) {
                    continue;
                }
                if (DocumentationScoreStore::exceptionMatchesItem($ex, $catKey, $devName, $targetType !== '' ? $targetType : null, $targetId !== '' ? $targetId : null, $legacyNames)
                    || ($siteName !== '' && in_array($catKey, ['rack_missing', 'ip_missing'], true) && DocumentationScoreStore::exceptionMatchesItem($ex, $catKey, $siteName, 'site', strtolower($siteName)))) {
                    return true;
                }
            }

            return false;
        };

        $rackDen = 0;
        $rackEligible = 0;
        $ipDen = 0;
        $ipEligible = 0;
        $serialDen = 0;
        $acceptedByCategory = [
            'rack_placement' => 0,
            'management_addressing' => 0,
            'device_identity' => 0,
        ];
        $missingRackDevices = [];
        $missingIpDevices = [];
        $reportedMissingRackVcIds = [];
        $reportedMissingIpVcIds = [];

        foreach ($nbAll as $nb) {
            $nbKey = $nb['id'] !== '' ? $nb['id'] : strtolower($nb['name']);
            $vcId = (string) ($nb['virtual_chassis_id'] ?? '');
            $vcName = trim((string) ($nb['virtual_chassis_name'] ?? ''));
            if ($vcName === '' && $vcId !== '' && isset($vcStackNames[$vcId])) {
                $vcName = $vcStackNames[$vcId];
            }
            $isDirectlyMatched = isset($matchedNbIds[$nbKey]);
            $isAmbiguous = isset($ambiguousNbIds[$nbKey]) || ($vcId !== '' && isset($ambiguousVcIds[$vcId]));
            $isCoveredByStack = ! $isDirectlyMatched && $vcId !== '' && isset($coveredVcIds[$vcId]);
            $isMonitored = $isDirectlyMatched || $isCoveredByStack;
            if ($isCoveredByStack) {
                $coveredStackMembers++;
            }

            $isActive = strcasecmp((string) $nb['status'], 'Active') === 0;
            $isPassive = self::isPassiveRole((string) $nb['role']);
            $isScoreEligible = $isActive && ! $isPassive;
            $devSite = $nb['location'] !== '' ? $nb['location'] : 'Unassigned';

            $hasSerial = trim((string) $nb['serial']) !== '';
            $hasIp = trim((string) $nb['primary_ip_clean']) !== '' || ($vcId !== '' && isset($vcHasIp[$vcId]));
            $hasRack = trim((string) $nb['rack']) !== '' || ($vcId !== '' && isset($vcHasRack[$vcId]));
            $hasPlatSw = trim((string) $nb['platform']) !== '' || trim((string) $nb['software_version']) !== '';
            $hasLife = ! empty($nb['has_lifecycle']);

            $devTargetType = $vcId !== '' ? 'stack' : 'nautobot_device';
            $devTargetId = $vcId !== '' ? $vcId : (string) $nb['id'];
            $devTargetName = $vcId !== '' && $vcName !== '' ? $vcName : (string) $nb['name'];
            $canonicalNbId = $vcId !== '' && ($vcCanonicalNbId[$vcId] ?? '') !== '' ? $vcCanonicalNbId[$vcId] : (string) $nb['id'];
            $canonicalDeviceKey = $canonicalNbId !== '' ? 'nb:'.$canonicalNbId : ($devTargetId !== '' ? 'nb:'.$devTargetId : '');
            $lnmsHost = $lnmsHostnameByNbKey[$nbKey] ?? '';
            $serialLegacyNames = array_values(array_unique(array_filter(
                [trim((string) $nb['name']), $lnmsHost],
                static fn (string $v): bool => $v !== ''
            )));
            $stackOrDevLegacyNames = $vcId !== ''
                ? ($vcMemberNames[$vcId] ?? array_values(array_unique(array_filter([$vcName, trim((string) $nb['name']), $lnmsHost], static fn (string $v): bool => $v !== ''))))
                : $serialLegacyNames;

            $accSerial = ! $hasSerial && $isAccepted('serial_missing_in_nautobot', (string) $nb['name'], $devSite, 'nautobot_device', (string) $nb['id'], $serialLegacyNames);
            $accIp = ! $hasIp && $isAccepted('ip_missing', $devTargetName, $devSite, $devTargetType, $devTargetId, $stackOrDevLegacyNames);
            $accRack = ! $hasRack && $isAccepted('rack_missing', $devTargetName, $devSite, $devTargetType, $devTargetId, $stackOrDevLegacyNames);
            if ($vcId !== '' && (! $hasIp || ! $hasRack)) {
                foreach ($vcMemberIds[$vcId] ?? [] as $mUuid) {
                    if (! $hasIp && ! $accIp && $isAccepted('ip_missing', (string) $nb['name'], $devSite, 'nautobot_device', $mUuid, $stackOrDevLegacyNames)) {
                        $accIp = true;
                    }
                    if (! $hasRack && ! $accRack && $isAccepted('rack_missing', (string) $nb['name'], $devSite, 'nautobot_device', $mUuid, $stackOrDevLegacyNames)) {
                        $accRack = true;
                    }
                }
            }

            if ($accSerial) {
                $acceptedByCategory['device_identity']++;
            } else {
                $serialDen++;
                if ($hasSerial) { $withSerial++; }
            }
            if ($isScoreEligible) {
                $ipEligible++;
                $rackEligible++;
                if ($accIp) {
                    $acceptedByCategory['management_addressing']++;
                } else {
                    $ipDen++;
                    if ($hasIp) { $withIp++; }
                }
                if ($accRack) {
                    $acceptedByCategory['rack_placement']++;
                } else {
                    $rackDen++;
                    if ($hasRack) { $withRack++; }
                }
            }
            if ($hasPlatSw) { $withPlatformSw++; }
            if ($hasLife) { $withLifecycle++; }

            if ($isScoreEligible) {
                if (! $hasRack) {
                    if ($vcId !== '' && isset($reportedMissingRackVcIds[$vcId])) {
                        // One problem per stack when no member has a rack.
                    } else {
                        if ($vcId !== '') {
                            $reportedMissingRackVcIds[$vcId] = true;
                        }
                        $missingRackDevices[] = [
                            'id' => $vcId !== '' ? $vcId : (string) $nb['id'],
                            'name' => $vcId !== '' && $vcName !== '' ? $vcName : (string) $nb['name'],
                            'device_key' => $canonicalDeviceKey,
                            'target_type' => $vcId !== '' ? 'stack' : 'nautobot_device',
                            'target_id' => $vcId !== '' ? $vcId : (string) $nb['id'],
                            'member_ids' => $vcId !== '' ? ($vcMemberIds[$vcId] ?? []) : [],
                            'legacy_names' => $stackOrDevLegacyNames,
                            'location' => (string) $nb['location'],
                            'region' => (string) $nb['region'],
                            'responsible' => (string) $nb['responsible'],
                            'ui_url' => (string) $nb['ui_url'],
                        ];
                    }
                }
                if (! $hasIp) {
                    if ($vcId !== '' && isset($reportedMissingIpVcIds[$vcId])) {
                        // One problem per stack when no member has a management IP.
                    } else {
                        if ($vcId !== '') {
                            $reportedMissingIpVcIds[$vcId] = true;
                        }
                        $missingIpDevices[] = [
                            'id' => $vcId !== '' ? $vcId : (string) $nb['id'],
                            'name' => $vcId !== '' && $vcName !== '' ? $vcName : (string) $nb['name'],
                            'device_key' => $canonicalDeviceKey,
                            'target_type' => $vcId !== '' ? 'stack' : 'nautobot_device',
                            'target_id' => $vcId !== '' ? $vcId : (string) $nb['id'],
                            'member_ids' => $vcId !== '' ? ($vcMemberIds[$vcId] ?? []) : [],
                            'legacy_names' => $stackOrDevLegacyNames,
                            'location' => (string) $nb['location'],
                            'region' => (string) $nb['region'],
                            'responsible' => (string) $nb['responsible'],
                            'ui_url' => (string) $nb['ui_url'],
                        ];
                    }
                }
            }

            foreach ([
                'regions' => $nb['region'],
                'countries' => $nb['country'],
                'locations' => $nb['location'],
                'roles' => $nb['role'],
                'vendors' => $nb['manufacturer'],
                'models' => $nb['model'],
                'responsibles' => $nb['responsible'],
                'domains' => $nb['domain'],
                'environments' => $nb['environment'],
            ] as $fk => $fv) {
                if (is_string($fv) && $fv !== '') {
                    $facets[$fk][$fv] = true;
                }
            }

            $siteName = $nb['location'] !== '' ? $nb['location'] : 'Unassigned';
            if (! isset($siteAgg[$siteName])) {
                $siteAgg[$siteName] = [
                    'site' => $siteName,
                    'region' => $nb['region'],
                    'country' => $nb['country'],
                    'responsible' => $nb['responsible'],
                    'total' => 0,
                    'serial' => 0,
                    'serial_den' => 0,
                    'ip' => 0,
                    'ip_den' => 0,
                    'ip_eligible' => 0,
                    'rack' => 0,
                    'rack_den' => 0,
                    'rack_eligible' => 0,
                    'monitored' => 0,
                    'covered_stack_members' => 0,
                    'lifecycle' => 0,
                    'domains' => [],
                    'environments' => [],
                ];
            }
            $siteAgg[$siteName]['total']++;
            if (! $accSerial) {
                $siteAgg[$siteName]['serial_den']++;
                if ($hasSerial) { $siteAgg[$siteName]['serial']++; }
            }
            if ($isScoreEligible) {
                $siteAgg[$siteName]['ip_eligible']++;
                $siteAgg[$siteName]['rack_eligible']++;
                if (! $accIp) {
                    $siteAgg[$siteName]['ip_den']++;
                    if ($hasIp) { $siteAgg[$siteName]['ip']++; }
                }
                if (! $accRack) {
                    $siteAgg[$siteName]['rack_den']++;
                    if ($hasRack) { $siteAgg[$siteName]['rack']++; }
                }
            }
            if ($isMonitored) { $siteAgg[$siteName]['monitored']++; }
            if ($isCoveredByStack) { $siteAgg[$siteName]['covered_stack_members']++; }
            if ($hasLife) { $siteAgg[$siteName]['lifecycle']++; }
            if ($nb['domain'] !== '') { $siteAgg[$siteName]['domains'][$nb['domain']] = true; }
            if ($nb['environment'] !== '') { $siteAgg[$siteName]['environments'][$nb['environment']] = true; }

            if (! $isMonitored && ! $isAmbiguous && strcasecmp((string) $nb['status'], 'Active') === 0 && ! self::isPassiveRole((string) $nb['role'])) {
                if ($vcId !== '') {
                    if (isset($reportedUncoveredVcIds[$vcId])) {
                        continue;
                    }
                    $reportedUncoveredVcIds[$vcId] = true;
                }
                $issues = ['monitoring_gap'];
                if (! $hasSerial) { $issues[] = 'serial_missing_in_nautobot'; }
                if (! $hasIp) { $issues[] = 'ip_missing'; }
                if (! $hasRack) { $issues[] = 'rack_missing'; }
                $monitoringGaps[] = [
                    'id' => $nb['id'],
                    'name' => $vcId !== '' && $vcName !== '' ? $vcName : $nb['name'],
                    'device_key' => $canonicalDeviceKey,
                    'virtual_chassis_id' => $vcId,
                    'member_ids' => $vcId !== '' ? ($vcMemberIds[$vcId] ?? []) : [],
                    'legacy_names' => $stackOrDevLegacyNames,
                    'role' => $nb['role'],
                    'region' => $nb['region'],
                    'country' => $nb['country'],
                    'location' => $nb['location'],
                    'vendor' => $nb['manufacturer'],
                    'model' => $nb['model'],
                    'responsible' => $nb['responsible'],
                    'domain' => $nb['domain'],
                    'environment' => $nb['environment'],
                    'primary_ip' => $nb['primary_ip_clean'],
                    'ui_url' => $nb['ui_url'],
                    'issue_types' => $issues,
                ];
            }
        }

        $pct = static fn (int $num, int $den): ?int => $den > 0 ? (int) round(($num / $den) * 100) : null;
        $lnmsTotal = count($lnmsDevices);
        $quality = [
            'device_inventory' => $lnmsTotal > 0 ? $pct($matchedCount, $lnmsTotal) : null,
            'serial_numbers' => $pct($withSerial, $serialDen),
            'management_ips' => $ipDen > 0 ? $pct($withIp, $ipDen) : ($ipEligible > 0 ? 100 : null),
            'rack_placement' => $rackDen > 0 ? $pct($withRack, $rackDen) : ($rackEligible > 0 ? 100 : null),
            'platform_software' => $pct($withPlatformSw, $nbTotal),
            'lifecycle_info' => $pct($withLifecycle, $nbTotal),
        ];

        $siteScores = [];
        foreach ($siteAgg as $sa) {
            $t = $sa['total'];
            $serP = $pct($sa['serial'], $sa['serial_den']);
            $ipP = $sa['ip_den'] > 0 ? $pct($sa['ip'], $sa['ip_den']) : ($sa['ip_eligible'] > 0 ? 100 : null);
            $rackP = $sa['rack_den'] > 0 ? $pct($sa['rack'], $sa['rack_den']) : ($sa['rack_eligible'] > 0 ? 100 : null);
            $monP = $pct($sa['monitored'], $t);
            $lifeP = $pct($sa['lifecycle'], $t);
            $swSum = 0.0;
            $swWt = 0.0;
            foreach ([[$monP, 0.25], [$serP, 0.25], [$ipP, 0.25], [$rackP, 0.15], [$lifeP, 0.10]] as [$val, $wt]) {
                if ($val !== null) {
                    $swSum += $val * $wt;
                    $swWt += $wt;
                }
            }
            $score = $swWt > 0 ? (int) round($swSum / $swWt) : null;
            $siteScores[] = [
                'site' => $sa['site'],
                'region' => $sa['region'],
                'country' => $sa['country'],
                'responsible' => $sa['responsible'],
                'device_count' => $t,
                'serial_pct' => $serP,
                'ip_pct' => $ipP,
                'rack_pct' => $rackP,
                'monitoring_pct' => $monP,
                'lifecycle_pct' => $lifeP,
                'score' => $score,
                'grade' => $score === null ? 'none' : ($score >= 85 ? 'good' : ($score >= 60 ? 'warn' : 'poor')),
                'domains' => implode(',', array_keys($sa['domains'])),
                'environments' => implode(',', array_keys($sa['environments'])),
            ];
        }
        usort($siteScores, static function (array $a, array $b): int {
            $sa = $a['score'] ?? PHP_INT_MAX;
            $sb = $b['score'] ?? PHP_INT_MAX;

            return ($sa <=> $sb) ?: strcasecmp($a['site'], $b['site']);
        });

        $sortedFacets = [];
        foreach ($facets as $fk => $map) {
            $vals = array_keys($map);
            sort($vals, SORT_NATURAL | SORT_FLAG_CASE);
            $sortedFacets[$fk] = $vals;
        }

        // Weighted 7-category Documentation Completeness Assessment + Regional Rankings + Missing Mandatory Fields
        $withOwner = 0;
        $regionAgg = [];
        foreach ($siteScores as &$ss) {
            if ($ss['responsible'] !== '') {
                $withOwner += $ss['device_count'];
            }
            $missing = [];
            if ($ss['serial_pct'] !== null && $ss['serial_pct'] < 100) {
                $missing[] = 'Serial ('.(100 - $ss['serial_pct']).'% missing)';
            }
            if ($ss['ip_pct'] !== null && $ss['ip_pct'] < 100) {
                $missing[] = 'Mgmt IP ('.(100 - $ss['ip_pct']).'% missing)';
            }
            if ($ss['rack_pct'] !== null && $ss['rack_pct'] < 100) {
                $missing[] = 'Rack ('.(100 - $ss['rack_pct']).'% missing)';
            }
            if ($ss['responsible'] === '') {
                $missing[] = 'Owner unassigned';
            }
            if ($ss['lifecycle_pct'] !== null && $ss['lifecycle_pct'] < 100) {
                $missing[] = 'Lifecycle';
            }
            $ss['missing_fields'] = $missing;

            $reg = $ss['region'] !== '' ? $ss['region'] : 'Unassigned';
            if (! isset($regionAgg[$reg])) {
                $regionAgg[$reg] = ['region' => $reg, 'sites' => 0, 'scored_sites' => 0, 'devices' => 0, 'score_sum' => 0];
            }
            $regionAgg[$reg]['sites']++;
            $regionAgg[$reg]['devices'] += $ss['device_count'];
            if ($ss['score'] !== null) {
                $regionAgg[$reg]['scored_sites']++;
                $regionAgg[$reg]['score_sum'] += $ss['score'];
            }
        }
        unset($ss);

        $regionalRankings = [];
        foreach ($regionAgg as $ra) {
            $avg = $ra['scored_sites'] > 0 ? (int) round($ra['score_sum'] / $ra['scored_sites']) : null;
            $regionalRankings[] = [
                'region' => $ra['region'],
                'sites' => $ra['sites'],
                'devices' => $ra['devices'],
                'score' => $avg,
                'grade' => $avg === null ? 'none' : ($avg >= 85 ? 'good' : ($avg >= 60 ? 'warn' : 'poor')),
            ];
        }
        usort($regionalRankings, static function (array $a, array $b): int {
            $sa = $a['score'] ?? -1;
            $sb = $b['score'] ?? -1;

            return ($sb <=> $sa) ?: strcasecmp($a['region'], $b['region']);
        });

        $idParts = array_values(array_filter([$quality['device_inventory'], $quality['serial_numbers']], static fn (?int $v): bool => $v !== null));
        $deviceIdentity = $idParts !== [] ? (int) round(array_sum($idParts) / count($idParts)) : null;

        $cableDocPct = (isset($context['cableDocPct']) && is_numeric($context['cableDocPct'])) ? (int) $context['cableDocPct'] : null;
        $compliancePct = (isset($context['compliancePct']) && is_numeric($context['compliancePct'])) ? (int) $context['compliancePct'] : null;
        $complianceReason = trim((string) ($context['complianceReason'] ?? ''));
        if ($compliancePct === null && $complianceReason === '') {
            $complianceReason = 'Golden Config is not measured.';
        }
        $cableReason = trim((string) ($context['cableDocReason'] ?? ''));
        if ($cableDocPct === null && $cableReason === '') {
            $cableReason = 'Cable documentation is not measured in fleet audit.';
        }

        $catCompletions = [
            'device_identity' => $deviceIdentity,
            'rack_placement' => $quality['rack_placement'],
            'cable_documentation' => $cableDocPct,
            'device_ownership' => $pct($withOwner, $nbTotal),
            'lifecycle' => $quality['lifecycle_info'],
            'management_addressing' => $quality['management_ips'],
            'compliance_information' => $compliancePct,
        ];
        $catReasons = [
            'device_identity' => 'No devices available to measure.',
            'rack_placement' => 'No Nautobot devices available.',
            'cable_documentation' => $cableReason,
            'device_ownership' => 'No Nautobot devices available.',
            'lifecycle' => 'No Nautobot devices available.',
            'management_addressing' => 'No Nautobot devices available.',
            'compliance_information' => $complianceReason,
        ];
        $weighted = DocumentationScoreStore::computeWeightedScore($catCompletions, SettingsStore::docWeights(), $catReasons, $acceptedByCategory);

        $result = [
            'matchedCount' => $matchedCount,
            'matchedSiteByDeviceId' => $matchedSiteByDeviceId,
            'matchedNbByDeviceId' => $matchedNbByDeviceId,
            'coveredStackMembers' => $coveredStackMembers,
            'ambiguousDevices' => $ambiguousDevices,
            'shadowDevices' => $shadowDevices,
            'monitoringGaps' => $monitoringGaps,
            'driftDevices' => $driftDevices,
            'missingRackDevices' => $missingRackDevices,
            'missingIpDevices' => $missingIpDevices,
            'quality' => $quality,
            'siteScores' => $siteScores,
            'facets' => $sortedFacets,
            'docAssessment' => [
                'overall' => $weighted['overall'],
                'categories' => $weighted['categories'],
                'regional_rankings' => $regionalRankings,
                'monthly_progress' => DocumentationScoreStore::recordMonthlyProgress(
                    $weighted['overall'],
                    null,
                    null,
                    DocumentationScoreStore::CURRENT_CALC_VERSION,
                    $weighted['measured_keys']
                ),
                'exceptions' => $exceptionsData,
                'ownership_matrix' => SettingsStore::ownershipMatrix(),
            ],
        ];
        $result['reconciliationQueue'] = self::buildReconciliationQueue($result);
        $result['sparePlan'] = self::buildSpareEquipmentPlan($nbDevices, $locHierarchy, $hwTypeIds);
        $result['siteReadiness'] = self::buildFleetSiteReadiness($result['siteScores']);

        return $result;
    }

    /**
     * Distinct vendor/model pairs in a spare plan. The plan itself has one row per region.
     *
     * @param array<array<string, mixed>> $plan
     */
    public static function countSpareModels(array $plan): int
    {
        $seen = [];
        foreach ($plan as $row) {
            $seen[strtolower(($row['vendor'] ?? '').'|'.($row['model'] ?? ''))] = true;
        }

        return count($seen);
    }

    /**
     * 10. Spare Equipment Planning: combine deployed hardware models per region,
     * EoL exposure, and available spare units (Staged / Inventory / Spare / Planned).
     *
     * @param list<array<string, mixed>> $nautobotDevices
     * @param array<string, array<string, string>> $locHierarchy
     * @param array<string, bool> $hwDeviceTypeIds
     * @return list<array<string, mixed>>
     */
    public static function buildSpareEquipmentPlan(array $nautobotDevices, array $locHierarchy = [], array $hwDeviceTypeIds = []): array
    {
        $buckets = [];
        foreach ($nautobotDevices as $d) {
            if (! is_array($d)) {
                continue;
            }
            $model = trim((string) ($d['device_type']['model'] ?? $d['device_type']['display'] ?? ''));
            if ($model === '') {
                continue;
            }
            $vendor = trim((string) ($d['device_type']['manufacturer']['name'] ?? ''));
            $dtId = (string) ($d['device_type']['id'] ?? '');
            $locId = (string) ($d['location']['id'] ?? '');
            $region = trim((string) ($locHierarchy[$locId]['region'] ?? '')) ?: 'Unassigned';
            $status = strtolower(trim((string) ($d['status']['name'] ?? $d['status']['label'] ?? '')));

            $key = strtolower($region.'|'.$vendor.'|'.$model);
            if (! isset($buckets[$key])) {
                $buckets[$key] = [
                    'region' => $region,
                    'vendor' => $vendor ?: '—',
                    'model' => $model,
                    'deployed' => 0,
                    'spares' => 0,
                    'eol_flagged' => $dtId !== '' && isset($hwDeviceTypeIds[$dtId]),
                ];
            }
            if (in_array($status, ['staged', 'inventory', 'spare', 'planned'], true)) {
                $buckets[$key]['spares']++;
            } elseif (! in_array($status, ['decommissioning', 'offline', 'failed'], true)) {
                $buckets[$key]['deployed']++;
            }
        }

        $out = [];
        foreach ($buckets as $b) {
            if ($b['deployed'] === 0 && $b['spares'] === 0) {
                continue;
            }
            $recommended = $b['deployed'] > 0 ? max(1, (int) ceil($b['deployed'] * 0.05)) : 0;
            $deficit = max(0, $recommended - $b['spares']);
            $out[] = [
                'region' => $b['region'],
                'vendor' => $b['vendor'],
                'model' => $b['model'],
                'deployed' => $b['deployed'],
                'spares' => $b['spares'],
                'recommended_spares' => $recommended,
                'deficit' => $deficit,
                'eol_flagged' => $b['eol_flagged'],
                'status' => $b['eol_flagged'] ? 'Approaching EoL' : ($deficit > 0 ? 'Spare Shortage' : 'Adequate'),
            ];
        }

        usort($out, static fn (array $a, array $b): int => ($b['deficit'] <=> $a['deficit']) ?: ($b['deployed'] <=> $a['deployed']) ?: strcasecmp($a['model'], $b['model']));

        return $out;
    }

    /**
     * 12. Site Readiness Assessment: evaluate each site against 7 centralized-operations
     * onboarding criteria (monitoring, inventory, backup/compliance, contacts, uplinks, firmware, doc quality).
     *
     * @param list<array<string, mixed>> $siteScores
     * @param array<string, array<string, bool>> $siteSignals Optional per-site booleans (`has_spof`, `has_unapproved_fw`, `has_backup`)
     * @return list<array<string, mixed>>
     */
    public static function buildFleetSiteReadiness(array $siteScores, array $siteSignals = []): array
    {
        $out = [];
        foreach ($siteScores as $ss) {
            $site = (string) ($ss['site'] ?? '');
            $sig = $siteSignals[$site] ?? [];
            $monPct = isset($ss['monitoring_pct']) && $ss['monitoring_pct'] !== null ? (int) $ss['monitoring_pct'] : null;
            $serPct = isset($ss['serial_pct']) && $ss['serial_pct'] !== null ? (int) $ss['serial_pct'] : null;
            $ipPct = isset($ss['ip_pct']) && $ss['ip_pct'] !== null ? (int) $ss['ip_pct'] : null;
            $scoreVal = isset($ss['score']) && $ss['score'] !== null ? (int) $ss['score'] : null;

            $makeCheck = static function (string $label, string $state, string $reason): array {
                return [
                    'label' => $label,
                    'state' => $state,
                    'ok' => $state === 'passed' ? true : ($state === 'failed' ? false : null),
                    'reason' => $reason,
                ];
            };

            $checks = [
                'monitoring_coverage' => $monPct === null
                    ? $makeCheck('Monitoring coverage', 'not_measured', 'No devices at this site.')
                    : $makeCheck('Monitoring coverage', $monPct >= 95 ? 'passed' : 'failed', $monPct.'% monitored'),
                'inventory_completeness' => ($serPct === null || $ipPct === null)
                    ? $makeCheck('Inventory completeness', 'not_measured', 'Serial or IP coverage not measured.')
                    : $makeCheck('Inventory completeness', ($serPct >= 90 && $ipPct >= 95) ? 'passed' : 'failed', "Serial {$serPct}%, IP {$ipPct}%"),
                'backup_coverage' => array_key_exists('has_backup', $sig)
                    ? $makeCheck('Backup coverage', ! empty($sig['has_backup']) ? 'passed' : 'failed', ! empty($sig['has_backup']) ? 'Backup configured' : 'Missing backup coverage')
                    : $makeCheck('Backup coverage', 'not_measured', 'No backup source connected.'),
                'contact_details' => $makeCheck('Contact details', trim((string) ($ss['responsible'] ?? '')) !== '' ? 'passed' : 'failed', trim((string) ($ss['responsible'] ?? '')) !== '' ? (string) $ss['responsible'] : 'No responsible contact assigned.'),
                'redundant_uplinks' => (array_key_exists('has_spof', $sig) && $sig['has_spof'] !== null)
                    ? $makeCheck('Redundant uplinks', empty($sig['has_spof']) ? 'passed' : 'failed', empty($sig['has_spof']) ? 'No single point of failure detected.' : 'Single point of failure detected.')
                    : $makeCheck('Redundant uplinks', 'not_measured', 'No circuit redundancy data for this site.'),
                'firmware_compliance' => (array_key_exists('has_unapproved_fw', $sig) && $sig['has_unapproved_fw'] !== null)
                    ? $makeCheck('Firmware compliance', empty($sig['has_unapproved_fw']) ? 'passed' : 'failed', empty($sig['has_unapproved_fw']) ? 'All measured devices approved.' : 'Unapproved firmware detected.')
                    : $makeCheck('Firmware compliance', 'not_measured', 'No validated software data for this site.'),
                'documentation_quality' => $scoreVal === null
                    ? $makeCheck('Documentation quality', 'not_measured', 'Not enough data to score this site.')
                    : $makeCheck('Documentation quality', $scoreVal >= 85 ? 'passed' : 'failed', "Score {$scoreVal}%"),
            ];

            $passed = 0;
            $measured = 0;
            $notMeasured = 0;
            foreach ($checks as $c) {
                if ($c['state'] === 'not_measured') {
                    $notMeasured++;
                } else {
                    $measured++;
                    if ($c['state'] === 'passed') {
                        $passed++;
                    }
                }
            }
            $pct = $measured > 0 ? (int) round(($passed / $measured) * 100) : null;
            if ($measured < 4) {
                $status = 'Not enough data';
            } elseif ($passed === $measured) {
                $status = 'Ready';
            } elseif ($passed >= max(1, $measured - 2)) {
                $status = 'Needs Attention';
            } else {
                $status = 'Not Ready';
            }

            $out[] = [
                'site' => $site,
                'region' => (string) ($ss['region'] ?? ''),
                'responsible' => (string) ($ss['responsible'] ?? ''),
                'passed' => $passed,
                'measured' => $measured,
                'not_measured' => $notMeasured,
                'total' => count($checks),
                'readiness_pct' => $pct,
                'status' => $status,
                'checks' => $checks,
            ];
        }

        return $out;
    }

    /**
     * 11. Change Impact Comparison: compute which discovered LLDP/CDP relationships,
     * documented cables, WAN circuits, and dependent devices may be affected before
     * applying a Nautobot documentation change.
     *
     * @return array{action:string,device:string,cable_count:int,circuit_count:int,dependent_devices:int,lldp_mismatches:int,warnings:list<string>}
     */
    public function buildChangeImpact(object $lnmsDevice, string $action = 'update'): array
    {
        $ctx = $this->buildDeviceContext($lnmsDevice, false);
        $cableCount = count($ctx['cables']['items'] ?? []);
        $circuitCount = count($ctx['circuits']['items'] ?? []);
        $lldpMismatches = count($ctx['lldpAudit']['mismatches'] ?? []);
        $depCount = $this->countDependentDevices((int) ($lnmsDevice->device_id ?? 0));

        return self::summarizeChangeImpact(
            (string) ($lnmsDevice->hostname ?? ''),
            $action,
            $cableCount,
            $circuitCount,
            $depCount,
            $lldpMismatches
        );
    }

    /**
     * Pure change-impact summary generator.
     *
     * @return array{action:string,device:string,cable_count:int,circuit_count:int,dependent_devices:int,lldp_mismatches:int,warnings:list<string>}
     */
    public static function summarizeChangeImpact(
        string $hostname,
        string $action,
        int $cableCount,
        int $circuitCount,
        int $dependentDevices,
        int $lldpMismatches
    ): array {
        $warnings = [];
        if ($circuitCount > 0) {
            $warnings[] = "{$circuitCount} WAN/ISP circuit termination(s) are anchored to this device.";
        }
        if ($dependentDevices > 0) {
            $warnings[] = "{$dependentDevices} active LLDP/CDP neighbor device(s) depend on this host's connectivity.";
        }
        if ($cableCount > 0) {
            $warnings[] = "{$cableCount} documented physical cable relationship(s) should remain preserved and re-verified after change.";
        }
        if ($lldpMismatches > 0) {
            $warnings[] = "{$lldpMismatches} existing LLDP/cable mismatch(es) detected — verify port mapping after applying change.";
        }

        return [
            'action' => $action,
            'device' => $hostname,
            'cable_count' => $cableCount,
            'circuit_count' => $circuitCount,
            'dependent_devices' => $dependentDevices,
            'lldp_mismatches' => $lldpMismatches,
            'warnings' => $warnings,
        ];
    }

    /**
     * Build the centralized Bulk Reconciliation Work Queue grouping fleet-wide discrepancies
     * into actionable batches with confidence levels, regional ownership breakdown, preview items,
     * and expiring documentation exceptions.
     *
     * @param array<string, mixed> $audit
     * @return array{batches:list<array<string,mixed>>,total_items:int,regions:list<string>,approval_history:list<array<string,mixed>>}
     */
    public static function buildReconciliationQueue(array $audit): array
    {
        $defs = [
            'serial_missing_in_nautobot' => ['issue' => 'Missing serial number', 'confidence' => 'High', 'action' => 'Review batch'],
            'serial_unavailable_snmp' => ['issue' => 'Serial unavailable via SNMP', 'confidence' => 'Medium', 'action' => 'Check SNMP'],
            'hardware_replacement_suspected' => ['issue' => 'Serial mismatch / RMA', 'confidence' => 'High', 'action' => 'Review RMA batch'],
            'duplicate_serial' => ['issue' => 'Duplicate serial number', 'confidence' => 'High', 'action' => 'Manual review'],
            'primary_ip_mismatch' => ['issue' => 'Primary IP mismatch', 'confidence' => 'High', 'action' => 'Review batch'],
            'software_version_mismatch' => ['issue' => 'Firmware mismatch', 'confidence' => 'High', 'action' => 'Review campaign'],
            'monitoring_gap' => ['issue' => 'Monitoring gap (missing in LibreNMS)', 'confidence' => 'High', 'action' => 'Review batch'],
            'missing_in_nautobot' => ['issue' => 'Undocumented device (missing in Nautobot)', 'confidence' => 'Medium', 'action' => 'Review batch'],
            'ambiguous_match' => ['issue' => 'Duplicate hostname / ambiguous match', 'confidence' => 'Low', 'action' => 'Manual review'],
            'rack_missing' => ['issue' => 'Missing rack position', 'confidence' => 'Unknown', 'action' => 'Assign owner'],
            'ip_missing' => ['issue' => 'Missing management IP', 'confidence' => 'Medium', 'action' => 'Assign owner'],
            'status_reconciliation' => ['issue' => 'Lifecycle status drift', 'confidence' => 'Medium', 'action' => 'Review batch'],
            'expiring_exception' => ['issue' => 'Expiring / expired exception', 'confidence' => 'High', 'action' => 'Renew or resolve'],
            'other_difference' => ['issue' => 'Other difference', 'confidence' => 'Low', 'action' => 'Manual review'],
        ];

        $excList = is_array($audit['docAssessment']['exceptions']['all'] ?? null) ? $audit['docAssessment']['exceptions']['all'] : [];
        $suppressedCount = 0;
        $acceptedItems = [];
        $buckets = [];
        $allRegions = [];
        $allItems = [];
        $distinctDevices = [];
        $push = static function (string $key, array $item) use (&$buckets, &$allRegions, &$allItems, &$acceptedItems, &$distinctDevices, $excList, &$suppressedCount): void {
            $item['issue_type'] = $key;
            if ($key !== 'expiring_exception' && $excList !== []) {
                $targetDev = trim((string) ($item['device'] ?? ''));
                $rawSite = trim((string) ($item['site'] ?? ''));
                $targetSite = $rawSite !== '' ? $rawSite : (in_array($key, ['rack_missing', 'ip_missing'], true) ? 'Unassigned' : '');
                $targetType = trim((string) ($item['target_type'] ?? ''));
                $targetId = trim((string) ($item['target_id'] ?? ''));
                $legacyNames = is_array($item['legacy_names'] ?? null) ? $item['legacy_names'] : null;
                $memberIds = is_array($item['member_ids'] ?? null) ? $item['member_ids'] : [];
                $isStackItem = $targetType === 'stack' && in_array($key, ['rack_missing', 'ip_missing', 'monitoring_gap'], true) && $memberIds !== [];
                foreach ($excList as $ex) {
                    if (! is_array($ex)) {
                        continue;
                    }
                    $matched = DocumentationScoreStore::exceptionMatchesItem($ex, $key, $targetDev, $targetType !== '' ? $targetType : null, $targetId !== '' ? $targetId : null, $legacyNames)
                        || ($targetSite !== '' && in_array($key, ['rack_missing', 'ip_missing'], true) && DocumentationScoreStore::exceptionMatchesItem($ex, $key, $targetSite, 'site', strtolower($targetSite)));
                    if (! $matched && $isStackItem) {
                        foreach ($memberIds as $mUuid) {
                            $mUuidStr = trim((string) $mUuid);
                            if ($mUuidStr !== '' && DocumentationScoreStore::exceptionMatchesItem($ex, $key, $targetDev, 'nautobot_device', $mUuidStr, $legacyNames)) {
                                $matched = true;
                                break;
                            }
                        }
                    }
                    if ($matched) {
                        $suppressedCount++;
                        $acceptedItems[] = $item;
                        return;
                    }
                }
            }
            $reg = trim((string) ($item['region'] ?? '')) ?: 'Unassigned';
            $allRegions[$reg] = true;
            $item['region'] = $reg;
            if (! empty($item['device_key'])) {
                $distinctDevices[(string) $item['device_key']] = true;
            }
            $allItems[] = $item;
            if (! isset($buckets[$key])) {
                $buckets[$key] = ['items' => [], 'regions' => []];
            }
            $buckets[$key]['regions'][$reg] = ($buckets[$key]['regions'][$reg] ?? 0) + 1;
            if (count($buckets[$key]['items']) < 250) {
                $buckets[$key]['items'][] = $item;
            }
        };

        // 1. Drift items (serial missing, RMA, firmware mismatch, status drift, etc.)
        foreach (($audit['driftDevices'] ?? []) as $d) {
            if (! is_array($d)) {
                continue;
            }
            $rawTypes = $d['issue_types'] ?? '';
            $types = is_array($rawTypes)
                ? array_values(array_filter(array_map('trim', array_map('strval', $rawTypes))))
                : array_values(array_filter(array_map('trim', explode(',', (string) $rawTypes))));
            $drifts = is_array($d['drifts'] ?? null) ? $d['drifts'] : [];
            $devId = (int) ($d['device_id'] ?? 0);
            $deviceName = trim((string) ($d['hostname'] ?? ''));
            if ($deviceName === '') {
                $deviceName = trim((string) ($d['nautobot_name'] ?? ''));
            }
            $stableId = $devId > 0 ? (string) $devId : strtolower($deviceName);
            foreach ($types as $t) {
                $bucketKey = isset($defs[$t]) ? $t : 'other_difference';
                if ($bucketKey === 'other_difference' && class_exists(\Illuminate\Support\Facades\Log::class)) {
                    try {
                        \Illuminate\Support\Facades\Log::warning('buildReconciliationQueue: unknown issue category routed to other_difference', ['category' => $t, 'device' => $deviceName]);
                    } catch (Throwable) {
                    }
                }
                $matchingParts = [];
                foreach ($drifts as $dr) {
                    if (! is_array($dr) || (string) ($dr['category'] ?? '') !== $t) {
                        continue;
                    }
                    $field = trim((string) ($dr['field'] ?? ''));
                    $nbVal = trim((string) ($dr['nautobot'] ?? ''));
                    $lnmsVal = trim((string) ($dr['librenms'] ?? ''));
                    $label = $field !== '' ? $field : $t;
                    if ($nbVal !== '' || $lnmsVal !== '') {
                        $matchingParts[] = $label.': Nautobot '.($nbVal !== '' ? $nbVal : '—').' / LibreNMS '.($lnmsVal !== '' ? $lnmsVal : '—');
                    } else {
                        $matchingParts[] = $label;
                    }
                }
                $nbId = trim((string) ($d['nautobot_id'] ?? ''));
                $dTargetType = $nbId !== '' ? 'nautobot_device' : ($devId > 0 ? 'librenms_device' : '');
                $dTargetId = $nbId !== '' ? $nbId : ($devId > 0 ? (string) $devId : '');
                $dLegacy = is_array($d['legacy_names'] ?? null)
                    ? $d['legacy_names']
                    : array_values(array_unique(array_filter([trim((string) ($d['hostname'] ?? '')), trim((string) ($d['nautobot_name'] ?? ''))], static fn (string $v): bool => $v !== '')));
                $push($bucketKey, [
                    'issue_key' => $t.':'.$stableId,
                    'device_key' => $nbId !== '' ? 'nb:'.$nbId : ($devId > 0 ? 'lnms:'.$devId : ($deviceName !== '' ? 'name:'.strtolower($deviceName) : '')),
                    'target_type' => $dTargetType,
                    'target_id' => $dTargetId,
                    'legacy_names' => $dLegacy,
                    'device_id' => $devId > 0 ? $devId : null,
                    'device' => $deviceName,
                    'site' => (string) ($d['location'] ?? ''),
                    'region' => (string) ($d['region'] ?? ''),
                    'owner' => (string) ($d['responsible'] ?? ''),
                    'current' => $matchingParts !== [] ? implode('; ', $matchingParts) : $t,
                    'proposed' => 'Reconcile via LibreNMS / Nautobot',
                    'url' => $devId > 0 ? '/device/device='.$devId.'/tab=nautobot/' : (string) ($d['ui_url'] ?? ''),
                ]);
            }
        }

        // 2. Monitoring gaps
        foreach (($audit['monitoringGaps'] ?? []) as $g) {
            if (! is_array($g)) {
                continue;
            }
            $gapUuid = trim((string) ($g['id'] ?? ''));
            $gapVcId = trim((string) ($g['virtual_chassis_id'] ?? ''));
            $gapName = (string) ($g['name'] ?? '');
            $gapKey = $gapUuid !== '' ? $gapUuid : strtolower($gapName);
            $gapDevKey = trim((string) ($g['device_key'] ?? ''));
            $gapIp = trim((string) ($g['primary_ip'] ?? ''));
            $push('monitoring_gap', [
                'issue_key' => 'monitoring_gap:'.$gapKey,
                'device_key' => $gapDevKey !== '' ? $gapDevKey : ($gapKey !== '' ? 'nb:'.$gapKey : ''),
                'target_type' => $gapVcId !== '' ? 'stack' : ($gapUuid !== '' ? 'nautobot_device' : ''),
                'target_id' => $gapVcId !== '' ? $gapVcId : $gapUuid,
                'member_ids' => is_array($g['member_ids'] ?? null) ? $g['member_ids'] : [],
                'legacy_names' => is_array($g['legacy_names'] ?? null) ? $g['legacy_names'] : null,
                'device_id' => null,
                'device' => $gapName,
                'site' => (string) ($g['location'] ?? ''),
                'region' => (string) ($g['region'] ?? ''),
                'owner' => (string) ($g['responsible'] ?? ''),
                'current' => 'Not monitored in LibreNMS',
                'proposed' => 'Add to LibreNMS ('.($gapIp !== '' ? $gapIp : 'by hostname').')',
                'url' => (string) ($g['ui_url'] ?? ''),
            ]);
        }

        // 3. Undocumented / shadow devices
        foreach (($audit['shadowDevices'] ?? []) as $s) {
            if (! is_array($s)) {
                continue;
            }
            $sId = (int) ($s['device_id'] ?? 0);
            $sHost = (string) ($s['hostname'] ?? '');
            $stableS = $sId > 0 ? (string) $sId : strtolower($sHost);
            $push('missing_in_nautobot', [
                'issue_key' => 'missing_in_nautobot:'.$stableS,
                'device_key' => $sId > 0 ? 'lnms:'.$sId : ($sHost !== '' ? 'name:'.strtolower($sHost) : ''),
                'target_type' => $sId > 0 ? 'librenms_device' : '',
                'target_id' => $sId > 0 ? (string) $sId : '',
                'device_id' => $sId > 0 ? $sId : null,
                'device' => $sHost,
                'site' => '',
                'region' => 'Unassigned',
                'owner' => '',
                'current' => 'Monitored in LibreNMS only ('.((string) ($s['os'] ?? '')).')',
                'proposed' => 'Create Nautobot device from proposal',
                'url' => $sId > 0 ? '/device/device='.$sId.'/tab=nautobot/' : '',
            ]);
        }

        // 4. Ambiguous / duplicate hostname matches
        foreach (($audit['ambiguousDevices'] ?? []) as $am) {
            if (! is_array($am)) {
                continue;
            }
            $aId = (int) ($am['device_id'] ?? 0);
            $aHost = (string) ($am['hostname'] ?? '');
            $stableA = $aId > 0 ? (string) $aId : strtolower($aHost);
            $push('ambiguous_match', [
                'issue_key' => 'ambiguous_match:'.$stableA,
                'device_key' => $aId > 0 ? 'lnms:'.$aId : ($aHost !== '' ? 'name:'.strtolower($aHost) : ''),
                'target_type' => $aId > 0 ? 'librenms_device' : '',
                'target_id' => $aId > 0 ? (string) $aId : '',
                'device_id' => $aId > 0 ? $aId : null,
                'device' => $aHost,
                'site' => (string) ($am['locations'] ?? ''),
                'region' => 'Unassigned',
                'owner' => '',
                'current' => ((int) ($am['candidate_count'] ?? 2)).' Nautobot candidates',
                'proposed' => 'Pin exact Nautobot UUID binding',
                'url' => $aId > 0 ? '/device/device='.$aId.'/tab=nautobot/' : '',
            ]);
        }

        // 5. Per-device missing rack / management IP (skipping inactive devices, passive roles, and stack members sharing a rack).
        if (array_key_exists('missingRackDevices', $audit) && is_array($audit['missingRackDevices'])) {
            foreach ($audit['missingRackDevices'] as $mr) {
                if (! is_array($mr)) {
                    continue;
                }
                $mId = trim((string) ($mr['id'] ?? ''));
                $mName = (string) ($mr['name'] ?? '');
                $mDevKey = trim((string) ($mr['device_key'] ?? ''));
                $mTargetType = trim((string) ($mr['target_type'] ?? 'nautobot_device'));
                $mTargetId = trim((string) ($mr['target_id'] ?? $mId));
                $stableM = $mId !== '' ? $mId : strtolower($mName);
                $push('rack_missing', [
                    'issue_key' => 'rack_missing:'.$stableM,
                    'device_key' => $mDevKey !== '' ? $mDevKey : ($stableM !== '' ? 'nb:'.$stableM : ''),
                    'target_type' => $mTargetId !== '' ? $mTargetType : '',
                    'target_id' => $mTargetId,
                    'member_ids' => is_array($mr['member_ids'] ?? null) ? $mr['member_ids'] : [],
                    'legacy_names' => is_array($mr['legacy_names'] ?? null) ? $mr['legacy_names'] : null,
                    'device_id' => null,
                    'device' => $mName,
                    'site' => (string) ($mr['location'] ?? ''),
                    'region' => (string) ($mr['region'] ?? ''),
                    'owner' => (string) ($mr['responsible'] ?? ''),
                    'current' => 'No rack assigned',
                    'proposed' => 'Assign rack & U-position in Nautobot',
                    'url' => (string) ($mr['ui_url'] ?? ''),
                ]);
            }
        }
        if (array_key_exists('missingIpDevices', $audit) && is_array($audit['missingIpDevices'])) {
            foreach ($audit['missingIpDevices'] as $mi) {
                if (! is_array($mi)) {
                    continue;
                }
                $mId = trim((string) ($mi['id'] ?? ''));
                $mName = (string) ($mi['name'] ?? '');
                $mDevKey = trim((string) ($mi['device_key'] ?? ''));
                $mTargetType = trim((string) ($mi['target_type'] ?? 'nautobot_device'));
                $mTargetId = trim((string) ($mi['target_id'] ?? $mId));
                $stableM = $mId !== '' ? $mId : strtolower($mName);
                $push('ip_missing', [
                    'issue_key' => 'ip_missing:'.$stableM,
                    'device_key' => $mDevKey !== '' ? $mDevKey : ($stableM !== '' ? 'nb:'.$stableM : ''),
                    'target_type' => $mTargetId !== '' ? $mTargetType : '',
                    'target_id' => $mTargetId,
                    'member_ids' => is_array($mi['member_ids'] ?? null) ? $mi['member_ids'] : [],
                    'legacy_names' => is_array($mi['legacy_names'] ?? null) ? $mi['legacy_names'] : null,
                    'device_id' => null,
                    'device' => $mName,
                    'site' => (string) ($mi['location'] ?? ''),
                    'region' => (string) ($mi['region'] ?? ''),
                    'owner' => (string) ($mi['responsible'] ?? ''),
                    'current' => 'No primary IP assigned',
                    'proposed' => 'Document primary management IP in Nautobot',
                    'url' => (string) ($mi['ui_url'] ?? ''),
                ]);
            }
        }

        // 6. Expiring / expired documentation exceptions
        $excAll = is_array($audit['docAssessment']['exceptions']['all'] ?? null) ? $audit['docAssessment']['exceptions']['all'] : [];
        foreach ($excAll as $ex) {
            if (! is_array($ex) || ! in_array((string) ($ex['status'] ?? ''), ['expiring', 'expired'], true)) {
                continue;
            }
            $exId = trim((string) ($ex['id'] ?? ''));
            $exTarget = (string) ($ex['target'] ?? '');
            $push('expiring_exception', [
                'issue_key' => 'expiring_exception:'.($exId !== '' ? $exId : strtolower($exTarget)),
                'device_key' => '',
                'device_id' => null,
                'device' => $exTarget,
                'site' => (string) ($ex['category'] ?? ''),
                'region' => 'Unassigned',
                'owner' => (string) ($ex['owner'] ?? ''),
                'current' => ucfirst((string) $ex['status']).' ('.((string) ($ex['expires_at'] ?? '')).')',
                'proposed' => 'Resolve gap or renew exception',
                'url' => '',
            ]);
        }

        $batches = [];
        $total = 0;
        foreach ($defs as $key => $meta) {
            if (empty($buckets[$key]['items'])) {
                continue;
            }
            $cnt = array_sum($buckets[$key]['regions']);
            $total += $cnt;
            arsort($buckets[$key]['regions']);
            $batches[] = [
                'key' => $key,
                'issue' => $meta['issue'],
                'count' => $cnt,
                'confidence' => $meta['confidence'],
                'action_label' => $meta['action'],
                'regions' => $buckets[$key]['regions'],
                'items' => $buckets[$key]['items'],
            ];
        }

        $regions = array_keys($allRegions);
        sort($regions, SORT_NATURAL | SORT_FLAG_CASE);

        $approvals = [];
        if (class_exists(WriteAuditStore::class)) {
            foreach (WriteAuditStore::recentAll(30) as $row) {
                if (($row['action'] ?? '') === 'queue_batch_approve') {
                    $approvals[] = $row;
                }
            }
        }

        return [
            'batches' => $batches,
            'items' => $allItems,
            'accepted_items' => $acceptedItems,
            'total_items' => $total,
            'device_count' => count($distinctDevices),
            'suppressed_count' => $suppressedCount,
            'regions' => $regions,
            'approval_history' => array_slice($approvals, 0, 15),
        ];
    }

    /**
     * Extract Region, Country, Responsible Engineer, Domain (IT/OT), and Environment (Production/Laboratory)
     * from a normalized Nautobot device + location hierarchy/contacts.
     *
     * @param array<string, mixed>  $norm
     * @param array<string, string> $locMeta
     * @return array{region:string,country:string,responsible:string,domain:string,environment:string}
     */
    private static function extractFleetDeviceMetadata(array $norm, array $locMeta, string $siteResp): array
    {
        $cf = is_array($norm['custom_fields'] ?? null) ? $norm['custom_fields'] : [];
        $cfLower = [];
        foreach ($cf as $k => $v) {
            $cfLower[strtolower((string) $k)] = trim((string) $v);
        }
        $tagNames = array_map(static fn (array $t): string => strtolower(trim((string) ($t['name'] ?? ''))), is_array($norm['tags'] ?? null) ? $norm['tags'] : []);
        $tenantLower = strtolower(trim((string) ($norm['tenant'] ?? '')));

        $region = $locMeta['region'] ?? ($cfLower['region'] ?? '');
        $country = $locMeta['country'] ?? ($cfLower['country'] ?? '');
        $responsible = $siteResp !== '' ? $siteResp : ($cfLower['responsible'] ?? $cfLower['site_responsible'] ?? $cfLower['owner'] ?? '');

        $domain = '';
        $rawDom = strtolower($cfLower['domain'] ?? $cfLower['network_type'] ?? $cfLower['ot_it'] ?? $cfLower['segment'] ?? '');
        if ($rawDom === 'ot' || str_contains($rawDom, 'operational') || in_array('ot', $tagNames, true) || str_contains($tenantLower, ' ot')) {
            $domain = 'OT';
        } elseif ($rawDom === 'it' || str_contains($rawDom, 'corporate') || in_array('it', $tagNames, true)) {
            $domain = 'IT';
        }

        $env = '';
        $rawEnv = strtolower($cfLower['environment'] ?? $cfLower['env'] ?? '');
        if ($rawEnv === 'lab' || str_contains($rawEnv, 'lab') || in_array('lab', $tagNames, true) || in_array('laboratory', $tagNames, true) || str_contains($tenantLower, 'lab')) {
            $env = 'Laboratory';
        } elseif ($rawEnv === 'prod' || str_contains($rawEnv, 'prod') || in_array('prod', $tagNames, true) || in_array('production', $tagNames, true)) {
            $env = 'Production';
        } elseif ($rawEnv === 'staging' || str_contains($rawEnv, 'stag') || in_array('staging', $tagNames, true)) {
            $env = 'Staging';
        }

        return [
            'region' => $region,
            'country' => $country,
            'responsible' => $responsible,
            'domain' => $domain,
            'environment' => $env,
        ];
    }

    /** @return array{label:string,bucket:string} */
    private static function classifyLastPolled(mixed $raw): array
    {
        $s = trim((string) $raw);
        if ($s === '' || $s === '0000-00-00 00:00:00') {
            return ['label' => 'Never', 'bucket' => 'never'];
        }
        $ts = strtotime($s);
        if ($ts === false) {
            return ['label' => $s, 'bucket' => 'never'];
        }
        $age = max(0, time() - $ts);
        if ($age <= 3600) {
            return ['label' => $s, 'bucket' => '1h'];
        }
        if ($age <= 86400) {
            return ['label' => $s, 'bucket' => '24h'];
        }

        return ['label' => $s, 'bucket' => 'stale'];
    }

    public static function daysUntilDate(string $isoDate): ?int
    {
        if (trim($isoDate) === '') {
            return null;
        }
        $ts = strtotime($isoDate);
        if ($ts === false) {
            return null;
        }

        return (int) floor(($ts - time()) / 86400);
    }

    /** @return array<string, mixed> */
    private function loadFleetUncached(bool $treatOptionalHttpErrorAsPartial = true): array
    {
        $statusRes = $this->client->get('/api/status/');
        if (! $statusRes['ok']) {
            $errType = NautobotClient::classifyHttpError((int) $statusRes['status'], $statusRes['error'] ?? null);

            return [
                'configured' => true,
                'connected' => false,
                'error' => $statusRes['error'] ?? 'Unable to reach Nautobot',
                'error_type' => $errType,
                'error_label' => NautobotClient::errorTypeLabel($errType),
                'baseUrl' => $this->client->baseUrl(),
            ];
        }

        $statusData = is_array($statusRes['data']) ? $statusRes['data'] : [];
        $nbVersion = (string) ($statusData['nautobot-version'] ?? '2.x');
        $apps = NautobotClient::appsFromStatus($statusData);

        $devicesRes = $this->client->listAll('/api/dcim/devices/', ['depth' => 1, 'limit' => 250], 40, 10000);
        if (! $devicesRes['available']) {
            $errType = (string) ($devicesRes['error_type'] ?? 'api_error');

            return [
                'configured' => true,
                'connected' => false,
                'error' => $devicesRes['error'] ?? 'Unable to query Nautobot devices',
                'error_type' => $errType,
                'error_label' => NautobotClient::errorTypeLabel($errType),
                'baseUrl' => $this->client->baseUrl(),
            ];
        }
        $circuitsRes = $this->client->listAll('/api/circuits/circuits/', ['depth' => 1, 'limit' => 250], 20, 5000);
        $gcAll = $this->client->listAll('/api/plugins/golden-config/config-compliance/', ['depth' => 1, 'limit' => 250], 20, 5000);
        $gcNonCompliant = $gcAll['available']
            ? ['available' => true, 'items' => array_values(array_filter($gcAll['items'], static fn (array $r): bool => empty($r['compliance']))), 'count' => 0, 'truncated' => $gcAll['truncated']]
            : ['available' => false, 'items' => [], 'count' => 0, 'truncated' => false];
        $gcNonCompliant['count'] = count($gcNonCompliant['items']);
        $m2m = $this->client->adapter()->m2mQueryParams();
        $hwNotices = $this->client->listAll('/api/plugins/nautobot-device-lifecycle-mgmt/hardware/', ['depth' => 1, 'limit' => 250], 20, 5000);
        $cvesRes = $this->client->listAll('/api/plugins/nautobot-device-lifecycle-mgmt/cve/', array_merge(['limit' => 250], $m2m), 10, 2500);
        $maintenances = $this->client->listAll('/api/plugins/circuit-maintenance/maintenance/', ['limit' => 250], 10, 2500);
        $circuitImpacts = $maintenances['available']
            ? $this->client->listAll('/api/plugins/circuit-maintenance/circuitimpact/', ['depth' => 1, 'limit' => 250], 10, 5000)
            : ['available' => false, 'items' => [], 'count' => 0, 'truncated' => false, 'error' => null];

        $truncatedDatasets = [];
        foreach ([
            'Devices' => [$devicesRes, $devicesRes],
            'Circuits' => [$circuitsRes, $circuitsRes],
            'Non-Compliant Rules' => [$gcAll, $gcNonCompliant],
            'Hardware EoL Notices' => [$hwNotices, $hwNotices],
            'CVEs' => [$cvesRes, $cvesRes],
            'Circuit Maintenances' => [$maintenances, $maintenances],
            'Circuit Impacts' => [$circuitImpacts, $circuitImpacts],
        ] as $dsLabel => [$dsMeta, $dsCountSrc]) {
            if (! empty($dsMeta['truncated']) && ($dsMeta['state'] ?? 'ok') === 'ok' && empty($dsMeta['error'])) {
                $truncatedDatasets[] = $dsLabel.' ('.count($dsCountSrc['items']).' / '.($dsCountSrc['count'] ?? count($dsCountSrc['items'])).')';
            }
        }

        // Filter upcoming/current maintenances once and sort by start_time ascending (used by overview, count, and site package).
        $upcomingMaintenances = array_values(array_filter(
            $maintenances['items'],
            static fn (mixed $m): bool => is_array($m) && self::isCurrentOrFutureCircuitMaintenance($m)
        ));
        usort($upcomingMaintenances, static function (array $a, array $b): int {
            $ta = strtotime(trim((string) ($a['start_time'] ?? '')));
            $tb = strtotime(trim((string) ($b['start_time'] ?? '')));
            $va = $ta !== false ? $ta : PHP_INT_MAX;
            $vb = $tb !== false ? $tb : PHP_INT_MAX;

            return $va <=> $vb;
        });
        $circuitImpactsAvailable = $maintenances['available'] ? (bool) ($circuitImpacts['available'] ?? false) : true;

        $normalizedDevices = [];
        $nonActiveDevices = [];
        $filterLocations = [];
        $filterRoles = [];
        $filterTags = [];
        foreach ($devicesRes['items'] as $d) {
            $normD = DeviceMatcher::normalizeDevice($d, $this->client->baseUrl());
            $normalizedDevices[] = [
                'id' => $normD['id'],
                'name' => $normD['name'],
                'role' => $normD['role'],
                'model' => $normD['model'],
                'serial' => $normD['serial'],
                'primary_ip' => $normD['primary_ip_clean'],
                'location' => $normD['location'],
                'rack' => $normD['rack'],
                'position' => $normD['position_num'],
                'status' => $normD['status'],
                'virtual_chassis_id' => $normD['virtual_chassis_id'],
                'virtual_chassis_name' => $normD['virtual_chassis_name'],
                'ui_url' => $normD['ui_url'],
            ];
            if ($normD['location'] !== '') {
                $filterLocations[$normD['location']] = true;
            }
            if ($normD['role'] !== '') {
                $filterRoles[$normD['role']] = true;
            }
            foreach ($normD['tags'] as $tg) {
                if (! empty($tg['name'])) {
                    $filterTags[$tg['name']] = true;
                }
            }
            $st = (string) ($d['status']['name'] ?? $d['status']['label'] ?? '');
            if ($st !== '' && strcasecmp($st, 'Active') !== 0) {
                $nonActiveDevices[] = $normD;
            }
        }
        $locList = array_keys($filterLocations);
        $roleList = array_keys($filterRoles);
        $tagList = array_keys($filterTags);
        sort($locList);
        sort($roleList);
        sort($tagList);

        $hwEnriched = [];
        foreach ($hwNotices['items'] as $hw) {
            $eos = (string) ($hw['end_of_support'] ?? '');
            $hw['days_until_eol'] = self::daysUntilDate($eos);
            $hwEnriched[] = $hw;
        }
        usort($hwEnriched, static fn (array $a, array $b): int => ($a['days_until_eol'] ?? 99999) <=> ($b['days_until_eol'] ?? 99999));

        $lnmsDevices = [];
        if (class_exists(\App\Models\Device::class)) {
            try {
                $lnmsDevices = \App\Models\Device::query()
                    ->with('location:id,location')
                    ->get(['device_id', 'hostname', 'sysName', 'os', 'ip', 'serial', 'version', 'status', 'last_polled', 'location_id'])
                    ->all();
            } catch (Throwable) {
                $lnmsDevices = [];
            }
        }

        $locHierarchy = [];
        $locRes = $this->client->listAll('/api/dcim/locations/', ['depth' => 1, 'limit' => 250], 10, 2500);
        if ($locRes['available']) {
            $locById = [];
            foreach ($locRes['items'] as $loc) {
                if (! empty($loc['id'])) {
                    $locById[(string) $loc['id']] = $loc;
                }
            }
            foreach ($locById as $lid => $loc) {
                $region = '';
                $country = '';
                $cur = $loc;
                $guard = 0;
                while (is_array($cur) && $guard++ < 6) {
                    $lt = strtolower(trim((string) ($cur['location_type']['name'] ?? '')));
                    $lname = trim((string) ($cur['name'] ?? ''));
                    if ($country === '' && str_contains($lt, 'country')) {
                        $country = $lname;
                    } elseif ($region === '' && str_contains($lt, 'region')) {
                        $region = $lname;
                    }
                    $pid = (string) ($cur['parent']['id'] ?? '');
                    $cur = ($pid !== '' && isset($locById[$pid])) ? $locById[$pid] : null;
                }
                $locHierarchy[$lid] = ['region' => $region, 'country' => $country];
            }
        }

        $locResponsibles = [];
        $caRes = $this->client->listAll('/api/extras/contact-associations/', ['associated_object_type' => 'dcim.location', 'depth' => 1, 'limit' => 250], 10, 2500);
        if ($caRes['available']) {
            foreach ($caRes['items'] as $ca) {
                $oid = (string) ($ca['associated_object_id'] ?? '');
                $cname = trim((string) ($ca['contact']['name'] ?? $ca['team']['name'] ?? ''));
                if ($oid !== '' && $cname !== '' && ! isset($locResponsibles[$oid])) {
                    $locResponsibles[$oid] = $cname;
                }
            }
        }

        $hwTypeIds = [];
        foreach ($hwNotices['items'] as $hw) {
            $dtId = (string) ($hw['device_type']['id'] ?? '');
            if ($dtId !== '') {
                $hwTypeIds[$dtId] = true;
            }
        }

        $gcPct = null;
        $gcReason = '';
        $gcCategories = [];
        $gcTrend = [];
        if (! $gcAll['available']) {
            $gcReason = ($gcAll['error_type'] ?? '') === 'not_found'
                ? 'Golden Config is not installed.'
                : 'Golden Config request failed.';
        } elseif (! empty($gcAll['truncated'])) {
            $gcReason = 'Golden Config data was truncated.';
        } elseif ($gcAll['count'] > 0 && $gcNonCompliant['available']) {
            $gcPct = (int) round((($gcAll['count'] - $gcNonCompliant['count']) / $gcAll['count']) * 100);
            $gcCategories = ComplianceTrendStore::summarizeByCategory($gcAll['items']);
            $gcTrend = ComplianceTrendStore::recordAndRead($gcPct);
        } else {
            $gcReason = 'No Golden Config compliance records returned.';
        }

        $audit = self::buildFleetAudit($devicesRes['items'], $lnmsDevices, $this->client->baseUrl(), [
            'locationHierarchy' => $locHierarchy,
            'locationResponsibles' => $locResponsibles,
            'hwDeviceTypeIds' => $hwTypeIds,
            'deviceBindings' => SettingsStore::allDeviceBindings(),
            'deviceMap' => DeviceMatcher::parseMap((string) SettingsStore::get('device_map', '{}')),
            'compliancePct' => $gcPct,
            'complianceReason' => $gcReason,
        ]);

        $termsFailed = false;
        $termsMeta = null;
        $circuitHealth = $this->buildFleetCircuitHealth($circuitsRes['items'], $maintenances['items'], $lnmsDevices, $this->client->baseUrl(), $circuitImpacts['items'], $termsFailed, $termsMeta);
        $resilienceAudit = self::buildFleetResilienceAudit($circuitHealth, $lnmsDevices);
        $validatedSwRes = $this->client->listAll('/api/plugins/nautobot-device-lifecycle-mgmt/validated-software/', array_merge(['depth' => 1, 'limit' => 250], $m2m), 10, 2500);
        $firmwareCampaign = self::buildFirmwareCampaign(
            $devicesRes['items'],
            $validatedSwRes['items'],
            $cvesRes['items'],
            $locHierarchy,
            $this->client->baseUrl()
        );

        // Point 5: build real per-site readiness signals after circuits, resilience, and firmware data are ready.
        $allResFindings = is_array($resilienceAudit['all_findings'] ?? null)
            ? $resilienceAudit['all_findings']
            : (is_array($resilienceAudit['findings'] ?? null) ? $resilienceAudit['findings'] : []);
        $sitesWithCircuits = [];
        foreach ($circuitHealth as $ch) {
            $loc = trim((string) ($ch['location'] ?? ''));
            if ($loc !== '') {
                $sitesWithCircuits[strtolower($loc)] = true;
            }
        }
        $matchedSiteByDevId = is_array($audit['matchedSiteByDeviceId'] ?? null) ? $audit['matchedSiteByDeviceId'] : [];
        $siteSignals = [];
        foreach ($audit['siteScores'] ?? [] as $ss) {
            $site = (string) ($ss['site'] ?? '');
            $siteLow = strtolower($site);
            $sig = [];
            if (isset($sitesWithCircuits[$siteLow]) && $circuitsRes['available'] && empty($circuitsRes['truncated'])) {
                $hasSpof = false;
                foreach ($allResFindings as $rf) {
                    $rfDevId = (int) ($rf['device_id'] ?? 0);
                    if ($rfDevId > 0) {
                        $rfSite = trim((string) ($matchedSiteByDevId[$rfDevId] ?? ''));
                        if ($rfSite !== '' && strcasecmp($rfSite, $site) === 0) {
                            $hasSpof = true;
                            break;
                        }
                    } elseif (strcasecmp(trim((string) ($rf['target'] ?? '')), $site) === 0) {
                        $hasSpof = true;
                        break;
                    }
                }
                $sig['has_spof'] = $hasSpof;
            }
            $siteFwRows = array_filter($firmwareCampaign, static fn (array $r): bool => strcasecmp((string) ($r['location'] ?? ''), $site) === 0);
            if ($siteFwRows !== []) {
                $hasUnapproved = false;
                foreach ($siteFwRows as $fr) {
                    if (empty($fr['approved'])) {
                        $hasUnapproved = true;
                        break;
                    }
                }
                $sig['has_unapproved_fw'] = $hasUnapproved;
            }
            $siteSignals[$site] = $sig;
        }
        $audit['siteReadiness'] = self::buildFleetSiteReadiness($audit['siteScores'] ?? [], $siteSignals);
        $cveExposureMeta = SecurityCampaignService::prioritizeCveExposureWithMeta(
            $cvesRes['items'],
            $devicesRes['items'],
            $validatedSwRes['items'],
            $locHierarchy,
            $this->client->baseUrl(),
            static fn (array $norm, array $locMeta, string $siteResp): array => self::extractFleetDeviceMetadata($norm, $locMeta, $siteResp),
            (string) SettingsStore::get('cve_exploited_custom_field', '')
        );
        $cveExposure = $cveExposureMeta['findings'];

        $isTimeLimitError = static function (array $dsRes): bool {
            $err = strtolower((string) ($dsRes['error'] ?? ''));

            return str_contains($err, 'time limit exceeded')
                || str_contains($err, 'curl error 28')
                || str_contains($err, 'operation timed out')
                || str_contains($err, 'connection timed out')
                || str_contains($err, 'timed out after');
        };
        $isOptionalPermanentHttpError = static function (array $dsRes): bool {
            if (! empty($dsRes['truncated'])) {
                return false;
            }
            if (($dsRes['state'] ?? 'ok') !== 'failed') {
                return false;
            }
            $status = (int) ($dsRes['http_status'] ?? 0);

            return $status >= 400 && $status < 600 && ! NautobotClient::isRetryableStatus($status);
        };
        $isInterruptedOrFailed = static function (array $dsRes): bool {
            return ($dsRes['state'] ?? 'ok') === 'failed'
                || (! empty($dsRes['truncated']) && (($dsRes['state'] ?? 'ok') !== 'ok' || ! empty($dsRes['error'])));
        };

        $remainingBudget = $this->client->remainingBudgetSeconds();
        $timedOut = $remainingBudget !== null && $remainingBudget <= 0.1;
        $partial = $timedOut;
        $partialDatasets = [];
        $partialReasons = [];
        $fleetChecks = [
            'Devices' => $devicesRes,
            'Circuits' => $circuitsRes,
            'Golden Config' => $gcAll,
            'Hardware EoL Notices' => $hwNotices,
            'CVEs' => $cvesRes,
            'Circuit Maintenances' => $maintenances,
            'Circuit Impacts' => $circuitImpacts,
            'Locations' => $locRes,
            'Contact Associations' => $caRes,
            'Validated Software' => $validatedSwRes,
        ];
        if (is_array($termsMeta)) {
            $fleetChecks['Circuit Terminations'] = $termsMeta;
        }
        // Only interrupted pagination (non-ok state or error) or failed requests mark a load partial;
        // fixed pagination caps (truncated=true, error=null, state='ok') remain cacheable and stay in truncatedDatasets.
        // First-page 404 (not_installed) and 401/403 (no_permission) are never partial.
        // On uncapped CLI runs, permanent first-page HTTP 400/5xx on optional endpoints do not pin the cache at 30s.
        foreach ($fleetChecks as $dsLabel => $dsRes) {
            if (! $isInterruptedOrFailed($dsRes)) {
                continue;
            }
            $dsTimedOut = $isTimeLimitError($dsRes);
            if ($dsTimedOut) {
                $timedOut = true;
            }
            $reason = $dsTimedOut
                ? 'time limit reached'
                : (! empty($dsRes['error'])
                    ? trim((string) $dsRes['error'])
                    : ((($dsRes['state'] ?? 'ok') === 'not_installed')
                        ? 'interrupted (HTTP '.((int) ($dsRes['http_status'] ?? 404)).')'
                        : 'incomplete'));
            $partialDatasets[] = $dsLabel;
            $partialReasons[] = $dsLabel.': '.$reason;
            if ($treatOptionalHttpErrorAsPartial || ! $isOptionalPermanentHttpError($dsRes)) {
                $partial = true;
            }
        }

        return [
            'configured' => true,
            'connected' => true,
            'partial' => $partial,
            'timedOut' => $timedOut,
            'partialDatasets' => $partialDatasets,
            'partialReasons' => $partialReasons,
            'error' => null,
            'baseUrl' => $this->client->baseUrl(),
            'version' => $nbVersion,
            'installedApps' => $apps,
            'counts' => [
                'devices' => $devicesRes['count'],
                'circuits' => $circuitsRes['count'],
                'non_active' => count($nonActiveDevices),
                'gc_non_compliant' => $gcNonCompliant['available'] ? $gcNonCompliant['count'] : null,
                'gc_compliance_pct' => $gcPct,
                'hw_notices' => $hwNotices['available'] ? $hwNotices['count'] : null,
                'cves' => $cvesRes['available'] ? $cvesRes['count'] : null,
                'maintenances' => $maintenances['available'] ? count($upcomingMaintenances) : null,
                'shadow_devices' => count($audit['shadowDevices']),
                'monitoring_gaps' => count($audit['monitoringGaps']),
                'drift_devices' => count($audit['driftDevices']),
                'matched_devices' => (int) ($audit['matchedCount'] ?? 0),
                'covered_stack_members' => (int) ($audit['coveredStackMembers'] ?? 0),
                'ambiguous_devices' => count($audit['ambiguousDevices'] ?? []),
                'spof_findings' => (int) ($resilienceAudit['total_findings'] ?? count($resilienceAudit['findings'])),
            ],
            'nonActiveDevices' => array_slice($nonActiveDevices, 0, 25),
            'devices' => $normalizedDevices,
            'circuits' => array_slice($circuitsRes['items'], 0, 25),
            'circuitHealth' => $circuitHealth,
            'circuitImpacts' => $circuitImpacts['items'],
            'circuitImpactsAvailable' => $circuitImpactsAvailable,
            'maintenancesAvailable' => (bool) $maintenances['available'],
            'resilienceAudit' => $resilienceAudit,
            'firmwareCampaign' => $firmwareCampaign,
            'cveExposure' => $cveExposure,
            'cveExposureTotal' => $cveExposureMeta['total_findings'],
            'cveP0Count' => $cveExposureMeta['p0_count'],
            'cveP1Count' => $cveExposureMeta['p1_count'],
            'cveWithFixCount' => $cveExposureMeta['with_fix_count'],
            'cveUnlinkedCount' => $cveExposureMeta['unlinked_cves'],
            'cveNotAffectingCount' => $cveExposureMeta['not_affecting_cves'],
            'cveUnknownM2mCount' => $cveExposureMeta['unknown_m2m_cves'],
            'cveDevicesWithoutSoftware' => $cveExposureMeta['devices_without_software'],
            'cvesAvailable' => (bool) $cvesRes['available'],
            'cvesTruncated' => ! empty($cvesRes['truncated']),
            'gcNonCompliant' => $gcNonCompliant['items'],
            'gcCategories' => $gcCategories,
            'gcTrend' => $gcTrend,
            'hwNotices' => $hwEnriched,
            'cves' => $cvesRes['items'],
            'maintenances' => $upcomingMaintenances,
            'audit' => $audit,
            'filterOptions' => [
                'locations' => $locList,
                'roles' => $roleList,
                'tags' => $tagList,
            ],
            'truncatedDatasets' => $truncatedDatasets,
            'fetchedAt' => gmdate('Y-m-d H:i:s').' UTC',
        ];
    }

    /**
     * 3.7 Circuit Health Dashboard: combine Nautobot Circuits + Terminations + Maintenances (joined via CircuitImpact)
     * with live LibreNMS Port bandwidth, status, and error counters.
     *
     * @param list<array<string, mixed>> $circuits
     * @param list<array<string, mixed>> $maintenances
     * @param list<object>               $lnmsDevices
     * @param list<array<string, mixed>> $circuitImpacts
     * @param array<string, mixed>|null $termsMeta
     * @return list<array<string, mixed>>
     */
    private function buildFleetCircuitHealth(array $circuits, array $maintenances, array $lnmsDevices, string $baseUrl, array $circuitImpacts = [], bool &$termsFailed = false, ?array &$termsMeta = null): array
    {
        if ($circuits === []) {
            return [];
        }

        // Map circuit_id -> termination location & peer device/port from Nautobot circuit-terminations.
        $termsByCircuit = [];
        $tRes = $this->client->listAll('/api/circuits/circuit-terminations/', ['depth' => 1, 'limit' => 250], 10, 2500);
        $termsMeta = [
            'available' => (bool) ($tRes['available'] ?? false),
            'truncated' => ! empty($tRes['truncated']),
            'state' => (string) ($tRes['state'] ?? 'ok'),
            'error' => $tRes['error'] ?? null,
            'http_status' => (int) ($tRes['http_status'] ?? 0),
        ];
        if ($tRes['available']) {
            if (($tRes['state'] ?? 'ok') === 'failed' || (! empty($tRes['truncated']) && (($tRes['state'] ?? 'ok') !== 'ok' || ! empty($tRes['error'])))) {
                $termsFailed = true;
            }
            foreach ($tRes['items'] as $t) {
                $cid = (string) ($t['circuit']['id'] ?? '');
                if ($cid === '') {
                    continue;
                }
                $ep = is_array($t['connected_endpoint'] ?? null) ? $t['connected_endpoint'] : null;
                $termsByCircuit[$cid][] = [
                    'side' => (string) ($t['term_side'] ?? 'A'),
                    'location' => trim((string) ($t['location']['name'] ?? $t['location']['display'] ?? '')),
                    'port_speed_kbps' => (int) ($t['port_speed'] ?? 0),
                    'device_name' => trim((string) ($ep['device']['name'] ?? '')),
                    'port_name' => trim((string) ($ep['name'] ?? '')),
                ];
            }
        } elseif (($tRes['state'] ?? 'ok') === 'failed') {
            $termsFailed = true;
        }

        // Count active circuits per site for WAN redundancy detection.
        $siteActiveCounts = [];
        foreach ($circuits as $c) {
            $cid = (string) ($c['id'] ?? '');
            $st = strtolower(trim((string) ($c['status']['name'] ?? $c['status']['label'] ?? 'Active')));
            if ($st !== 'active') {
                continue;
            }
            $loc = $termsByCircuit[$cid][0]['location'] ?? '';
            if ($loc !== '') {
                $siteActiveCounts[$loc] = ($siteActiveCounts[$loc] ?? 0) + 1;
            }
        }

        // Index current and future maintenances by circuit ID via CircuitImpact (keeping ALL active/upcoming ones per circuit).
        $maintById = [];
        foreach ($maintenances as $m) {
            if (! is_array($m) || ! self::isCurrentOrFutureCircuitMaintenance($m)) {
                continue;
            }
            $mid = trim((string) ($m['id'] ?? ''));
            if ($mid !== '') {
                $maintById[$mid] = $m;
            }
        }
        $maintListByCid = [];
        foreach ($circuitImpacts as $imp) {
            if (! is_array($imp)) {
                continue;
            }
            $cObj = $imp['circuit'] ?? null;
            $cId = is_array($cObj) ? trim((string) ($cObj['id'] ?? '')) : trim((string) $cObj);
            if ($cId === '') {
                continue;
            }
            $mRef = $imp['maintenance'] ?? null;
            $mId = is_array($mRef) ? trim((string) ($mRef['id'] ?? '')) : trim((string) $mRef);
            $mObj = ($mId !== '' && isset($maintById[$mId])) ? $maintById[$mId] : (is_array($mRef) ? $mRef : null);
            if ($mObj === null || ! self::isCurrentOrFutureCircuitMaintenance($mObj)) {
                continue;
            }
            $mName = trim((string) ($mObj['name'] ?? $mObj['description'] ?? 'Maintenance'));
            $mStart = trim((string) ($mObj['start_time'] ?? ''));
            $label = trim($mName.($mStart !== '' ? ' · '.$mStart : ''));
            if (! isset($maintListByCid[$cId])) {
                $maintListByCid[$cId] = [];
            }
            if (! in_array($label, $maintListByCid[$cId], true)) {
                $maintListByCid[$cId][] = $label;
            }
        }
        $maintByCid = [];
        foreach ($maintListByCid as $cId => $labels) {
            $maintByCid[$cId] = implode('; ', $labels);
        }

        // Index LibreNMS devices by lowercase hostname/short name for fast port counter lookup.
        $lnmsByName = [];
        foreach ($lnmsDevices as $ld) {
            $h = strtolower(trim((string) ($ld->hostname ?? '')));
            if ($h !== '') {
                $lnmsByName[$h] = (int) ($ld->device_id ?? 0);
                if (str_contains($h, '.')) {
                    $lnmsByName[explode('.', $h, 2)[0]] = (int) ($ld->device_id ?? 0);
                }
            }
        }

        $out = [];
        foreach ($circuits as $c) {
            $cidUuid = (string) ($c['id'] ?? '');
            $cidStr = (string) ($c['cid'] ?? $c['display'] ?? 'Circuit');
            $provider = (string) ($c['provider']['name'] ?? '—');
            $type = (string) ($c['circuit_type']['name'] ?? '—');
            $nbStatus = (string) ($c['status']['name'] ?? $c['status']['label'] ?? 'Active');
            $cirKbps = (int) ($c['commit_rate'] ?? 0);

            $term = $termsByCircuit[$cidUuid][0] ?? null;
            $loc = (string) ($term['location'] ?? '');
            $devName = (string) ($term['device_name'] ?? '');
            $portName = (string) ($term['port_name'] ?? '');
            if ($cirKbps <= 0 && ! empty($term['port_speed_kbps'])) {
                $cirKbps = (int) $term['port_speed_kbps'];
            }

            // Look up live LibreNMS port counters if terminated device + port are monitored.
            $liveInBps = null;
            $liveOutBps = null;
            $operUp = null;
            $errRate = 0.0;
            $portUrl = '';
            $devKey = strtolower($devName);
            $lnmsDevId = $lnmsByName[$devKey] ?? ($devKey !== '' && str_contains($devKey, '.') ? ($lnmsByName[explode('.', $devKey, 2)[0]] ?? 0) : 0);
            if ($lnmsDevId > 0 && $portName !== '' && class_exists(\App\Models\Port::class)) {
                try {
                    $port = \App\Models\Port::query()
                        ->where('device_id', $lnmsDevId)
                        ->where(static function ($q) use ($portName): void {
                            $q->where('ifName', $portName)->orWhere('ifDescr', $portName);
                        })
                        ->first(['port_id', 'ifOperStatus', 'ifInOctets_rate', 'ifOutOctets_rate', 'ifInErrors_rate', 'ifOutErrors_rate', 'ifInDiscards_rate', 'ifOutDiscards_rate']);
                    if ($port !== null) {
                        $oper = strtolower(self::enumOrString($port->ifOperStatus ?? ''));
                        $operUp = $oper === 'up';
                        $liveInBps = is_numeric($port->ifInOctets_rate) ? ((float) $port->ifInOctets_rate * 8.0) : 0.0;
                        $liveOutBps = is_numeric($port->ifOutOctets_rate) ? ((float) $port->ifOutOctets_rate * 8.0) : 0.0;
                        $errRate = (float) ($port->ifInErrors_rate ?? 0) + (float) ($port->ifOutErrors_rate ?? 0)
                            + (float) ($port->ifInDiscards_rate ?? 0) + (float) ($port->ifOutDiscards_rate ?? 0);
                        $portUrl = '/device/device='.$lnmsDevId.'/tab=port/port='.((int) $port->port_id).'/';
                    }
                } catch (Throwable) {
                }
            }

            $eval = self::evaluateCircuitUtilization($cirKbps, $liveInBps, $liveOutBps, $operUp, $errRate);
            $siteCount = $loc !== '' ? (int) ($siteActiveCounts[$loc] ?? 1) : 0;

            $out[] = [
                'id' => $cidUuid,
                'cid' => $cidStr,
                'url' => $baseUrl !== '' && $cidUuid !== '' ? $baseUrl.'/circuits/circuits/'.$cidUuid.'/' : '',
                'provider' => $provider,
                'type' => $type,
                'location' => $loc,
                'nb_status' => $nbStatus,
                'cir_kbps' => $cirKbps,
                'cir_label' => self::formatKbps($cirKbps) ?: '—',
                'device_name' => $devName,
                'port_name' => $portName,
                'port_url' => $portUrl,
                'utilization_pct' => $eval['utilization_pct'],
                'live_label' => $eval['live_label'],
                'health' => $eval['health'],
                'sizing' => $eval['sizing'],
                'errors_per_sec' => round($errRate, 2),
                'redundant' => $siteCount >= 2,
                'site_circuit_count' => $siteCount,
                'maintenance' => $maintByCid[$cidUuid] ?? '',
            ];
        }

        // Sort worst health first (Down -> Congested -> High -> Up -> Unmonitored).
        $rank = ['Down' => 0, 'Congested' => 1, 'High' => 2, 'Up' => 3, 'Unmonitored' => 4];
        usort($out, static fn (array $a, array $b): int => ($rank[$a['health']] ?? 9) <=> ($rank[$b['health']] ?? 9) ?: ($b['utilization_pct'] <=> $a['utilization_pct']));

        return $out;
    }

    /**
     * Pure circuit health & sizing classifier (actual bandwidth vs. contracted CIR).
     *
     * @return array{utilization_pct:int,live_label:string,health:string,sizing:string}
     */
    public static function evaluateCircuitUtilization(int $cirKbps, ?float $inBps, ?float $outBps, ?bool $operUp, float $errorRate = 0.0): array
    {
        return ResilienceService::evaluateCircuitUtilization($cirKbps, $inBps, $outBps, $operUp, $errorRate);
    }

    /**
     * 3.8 Fleet-level Network Resilience & SPOF Audit:
     * detects sites without redundant WAN circuits and single-uplink switches/firewalls.
     *
     * @param list<array<string, mixed>> $circuitHealth
     * @param list<object>               $lnmsDevices
     * @return array{findings:list<array{type:string,severity:string,target:string,detail:string,url:string}>}
     */
    public static function buildFleetResilienceAudit(array $circuitHealth, array $lnmsDevices): array
    {
        return ResilienceService::buildFleetResilienceAudit($circuitHealth, $lnmsDevices);
    }

    /**
     * 3.8 Device-level Redundancy & SPOF Checks:
     * detects single-uplink topology, single-PDU power SPOF, and degraded redundancy when a live uplink is down.
     *
     * @param list<array<string, mixed>> $cables
     * @param list<array<string, string>> $powerPorts
     * @return list<array{type:string,severity:string,detail:string}>
     */
    public static function evaluateDeviceResilience(array $cables, array $powerPorts, object $lnmsDevice): array
    {
        return ResilienceService::evaluateDeviceResilience($cables, $powerPorts);
    }

    /**
     * 3.9 Device 360° View: build context-aware deep links to installed LibreNMS plugins/tabs
     * (Oxidized, Graylog, Akvorado, WebSSH, Semaphore/Automation, Latency/MTR, NAC) plus
     * optional external tools (ServiceNow, LibreNMS AI, custom URL templates).
     *
     * @param array<string, mixed> $nbDevice
     * @param list<string>|null    $availableTabs Optional override of installed LibreNMS tab slugs (for testing)
     * @return list<array{label:string,context:string,icon:string,url:string,external:bool}>
     */
    public static function buildDevice360Links(object $lnmsDevice, array $nbDevice = [], ?array $availableTabs = null): array
    {
        $deviceId = (int) ($lnmsDevice->device_id ?? 0);
        $hostname = trim((string) ($lnmsDevice->hostname ?? ''));
        $shortHost = str_contains($hostname, '.') ? explode('.', $hostname, 2)[0] : $hostname;
        $ip = DeviceMatcher::extractIp($lnmsDevice) ?? '';
        $serial = trim((string) ($lnmsDevice->serial ?? ($nbDevice['serial'] ?? '')));
        $nbId = (string) ($nbDevice['id'] ?? '');
        $location = (string) ($nbDevice['location'] ?? '');

        $tabs = $availableTabs;
        if ($tabs === null) {
            $tabs = [];
            if (class_exists(\App\View\Components\Device\PageTabs::class) && property_exists(\App\View\Components\Device\PageTabs::class, 'tabsClasses')) {
                $tabs = array_keys(\App\View\Components\Device\PageTabs::$tabsClasses);
            }
        }
        $tabSet = array_fill_keys(array_map('strtolower', $tabs), true);

        $links = [];
        if ($deviceId > 0) {
            $links[] = [
                'label' => 'LibreNMS',
                'context' => 'Health, alerts & metrics',
                'icon' => 'fa-heartbeat',
                'url' => '/device/device='.$deviceId.'/tab=overview/',
                'external' => false,
            ];
        }
        if (! empty($nbDevice['ui_url'])) {
            $links[] = [
                'label' => 'Nautobot',
                'context' => 'Intended state & physical infrastructure',
                'icon' => 'fa-sitemap',
                'url' => (string) $nbDevice['ui_url'],
                'external' => true,
            ];
        }

        // Map installed LibreNMS device tabs to context-aware 360° links.
        $pluginTabMap = [
            'showconfig' => ['label' => 'Oxidized', 'context' => 'Configuration & change history', 'icon' => 'fa-file-code-o'],
            'graylog' => ['label' => 'Graylog', 'context' => 'Device logs', 'icon' => 'fa-align-left'],
            'akvorado' => ['label' => 'Akvorado', 'context' => 'Traffic flows', 'icon' => 'fa-area-chart'],
            'ssh' => ['label' => 'WebSSH', 'context' => 'Direct troubleshooting', 'icon' => 'fa-terminal'],
            'automation' => ['label' => 'Semaphore', 'context' => 'Automation playbooks', 'icon' => 'fa-cogs'],
            'latency' => ['label' => 'MTR / Latency', 'context' => 'Network path diagnostics', 'icon' => 'fa-tachometer'],
            'nac' => ['label' => 'NAC', 'context' => 'Network access control', 'icon' => 'fa-lock'],
        ];
        if ($deviceId > 0) {
            foreach ($pluginTabMap as $slug => $meta) {
                if (isset($tabSet[$slug])) {
                    $links[] = [
                        'label' => $meta['label'],
                        'context' => $meta['context'],
                        'icon' => $meta['icon'],
                        'url' => '/device/device='.$deviceId.'/tab='.$slug.'/',
                        'external' => false,
                    ];
                }
            }
        }

        $vars = [
            '{hostname}' => rawurlencode($hostname),
            '{short_hostname}' => rawurlencode($shortHost),
            '{ip}' => rawurlencode($ip),
            '{serial}' => rawurlencode($serial),
            '{device_id}' => (string) $deviceId,
            '{nautobot_id}' => rawurlencode($nbId),
            '{location}' => rawurlencode($location),
        ];
        $expand = static function (string $tpl) use ($vars): string {
            $url = strtr(trim($tpl), $vars);
            if ($url === '' || ! preg_match('/\A(?:https?:\/\/|\/)/i', $url)) {
                return '';
            }

            return $url;
        };

        $snowTpl = (string) SettingsStore::get('servicenow_url', '');
        if ($snowTpl !== '' && ($u = $expand($snowTpl)) !== '') {
            $links[] = [
                'label' => 'ServiceNow',
                'context' => 'Incidents & changes',
                'icon' => 'fa-ticket',
                'url' => $u,
                'external' => str_starts_with(strtolower($u), 'http'),
            ];
        }

        $aiTpl = (string) SettingsStore::get('ai_url', '');
        if ($aiTpl !== '' && ($u = $expand($aiTpl)) !== '') {
            $links[] = [
                'label' => 'LibreNMS AI',
                'context' => 'Correlated investigation',
                'icon' => 'fa-magic',
                'url' => $u,
                'external' => str_starts_with(strtolower($u), 'http'),
            ];
        }

        $customJson = trim((string) SettingsStore::get('custom_links', '[]'));
        if ($customJson !== '' && $customJson !== '[]') {
            $decoded = json_decode($customJson, true);
            if (is_array($decoded)) {
                foreach ($decoded as $cl) {
                    if (! is_array($cl) || empty($cl['label']) || empty($cl['url'])) {
                        continue;
                    }
                    $u = $expand((string) $cl['url']);
                    if ($u === '') {
                        continue;
                    }
                    $links[] = [
                        'label' => trim((string) $cl['label']),
                        'context' => trim((string) ($cl['context'] ?? 'External tool')),
                        'icon' => preg_replace('/[^a-z0-9-]/i', '', (string) ($cl['icon'] ?? 'fa-external-link')) ?: 'fa-external-link',
                        'url' => $u,
                        'external' => str_starts_with(strtolower($u), 'http'),
                    ];
                }
            }
        }

        return $links;
    }

    /**
     * 4.2 Firmware Upgrade Campaign Planner: identify devices running unapproved/outdated firmware,
     * match preferred target firmware, count applicable CVEs, and flag maintenance sites.
     *
     * @param list<array<string, mixed>>        $nbDevices
     * @param list<array<string, mixed>>        $validatedSw
     * @param list<array<string, mixed>>        $cves
     * @param array<string, array<string,string>> $locHierarchy
     * @return list<array<string, mixed>>
     */
    public static function buildFirmwareCampaign(
        array $nbDevices,
        array $validatedSw,
        array $cves,
        array $locHierarchy,
        string $baseUrl
    ): array {
        return SecurityCampaignService::buildFirmwareCampaign($nbDevices, $validatedSw, $cves, $locHierarchy, $baseUrl);
    }

    /**
     * 4.3 Risk-Based CVE Exposure Prioritization: scores CVEs by CVSS, known exploitation,
     * device role/internet exposure, IT/OT & production/lab criticality, and fix availability.
     *
     * @param list<array<string, mixed>>          $cves
     * @param list<array<string, mixed>>          $nbDevices
     * @param list<array<string, mixed>>          $validatedSw
     * @param array<string, array<string,string>> $locHierarchy
     * @return list<array<string, mixed>>
     */
    public static function prioritizeCveExposure(
        array $cves,
        array $nbDevices,
        array $validatedSw,
        array $locHierarchy,
        string $baseUrl
    ): array {
        return SecurityCampaignService::prioritizeCveExposure(
            $cves,
            $nbDevices,
            $validatedSw,
            $locHierarchy,
            $baseUrl,
            static fn (array $norm, array $locMeta, string $siteResp): array => self::extractFleetDeviceMetadata($norm, $locMeta, $siteResp)
        );
    }

    /**
     * Pure risk scoring function (0-100) for a CVE on a specific device context.
     *
     * @return array{score:int,priority:string,factors:list<string>}
     */
    public static function scoreCveRisk(
        ?float $cvss,
        bool $knownExploited,
        string $role,
        string $domain,
        string $environment,
        bool $fixAvailable
    ): array {
        return SecurityCampaignService::scoreCveRisk($cvss, $knownExploited, $role, $domain, $environment, $fixAvailable);
    }

    public static function formatKbps(int $kbps): string
    {
        return ResilienceService::formatKbps($kbps);
    }

    public static function isDatePast(string $isoDate): bool
    {
        return SecurityCampaignService::isDatePast($isoDate);
    }

    private static function formatTraceEndpoint(mixed $ep): string
    {
        if (! is_array($ep)) {
            return '—';
        }
        // Nautobot 2.x may wrap endpoint in a single-element list.
        if (isset($ep[0]) && is_array($ep[0])) {
            $ep = $ep[0];
        }
        $dev = (string) ($ep['device']['name'] ?? $ep['device']['display'] ?? $ep['circuit']['cid'] ?? '');
        $port = (string) ($ep['name'] ?? $ep['display'] ?? '');
        if ($dev !== '' && $port !== '' && $dev !== $port) {
            return $dev.' : '.$port;
        }

        return $port !== '' ? $port : ($dev !== '' ? $dev : '—');
    }

    private static function formatTraceCable(mixed $cable): string
    {
        if (! is_array($cable)) {
            return 'direct';
        }
        $label = (string) ($cable['label'] ?? $cable['display'] ?? '');
        $type = self::choiceLabel($cable['type'] ?? null);

        return trim($label !== '' ? ($type !== '' ? $label.' ('.$type.')' : $label) : ($type !== '' ? $type : 'Cable'));
    }

    /** Resolve and memoize a Nautobot device name by UUID (avoids repeated GETs for the same peer device). */
    private function resolveDeviceNameById(string $deviceId): string
    {
        if ($deviceId === '') {
            return '';
        }
        if (array_key_exists($deviceId, $this->deviceNameCache)) {
            return $this->deviceNameCache[$deviceId];
        }
        $res = $this->client->get('/api/dcim/devices/'.$deviceId.'/');
        $name = ($res['ok'] && is_array($res['data']))
            ? (string) ($res['data']['name'] ?? $res['data']['display'] ?? '')
            : '';

        return $this->deviceNameCache[$deviceId] = $name;
    }

    /** @return array{device:string,device_id:string,port:string,sub:string} */
    private static function parseTraceEndpoint(mixed $ep): array
    {
        if (! is_array($ep)) {
            return ['device' => '', 'device_id' => '', 'port' => '—', 'sub' => ''];
        }
        if (isset($ep[0]) && is_array($ep[0])) {
            $ep = $ep[0];
        }
        if (! empty($ep['circuit']['cid'])) {
            $side = trim((string) ($ep['term_side'] ?? ''));
            $loc = (string) ($ep['location']['name'] ?? $ep['location']['display'] ?? '');
            $portLabel = 'Termination '.($side !== '' ? $side : '').($loc !== '' ? ': '.$loc : '');
            $prov = (string) ($ep['circuit']['provider']['name'] ?? '');

            return [
                'device' => (string) $ep['circuit']['cid'],
                'device_id' => '',
                'port' => trim($portLabel) !== 'Termination' ? trim($portLabel) : 'Circuit Termination',
                'sub' => $prov !== '' ? 'Circuit · '.$prov : 'Circuit Termination',
            ];
        }
        $dev = (string) ($ep['device']['name'] ?? $ep['device']['display'] ?? '');
        $devId = (string) ($ep['device']['id'] ?? '');
        $port = (string) ($ep['name'] ?? $ep['display'] ?? '');
        $sub = self::choiceLabel($ep['type'] ?? null);

        return [
            'device' => $dev,
            'device_id' => $devId,
            'port' => $port !== '' ? $port : ($dev !== '' ? $dev : '—'),
            'sub' => $sub,
        ];
    }

    /**
     * Parse all branches when a trace far-end is a list of breakout endpoints (`[ep1, ep2, ep3, null]`).
     *
     * @return list<array{slot:string,device:string,device_id:string,port:string,sub:string,connected:bool}>
     */
    private static function parseTraceEndpointBranches(mixed $ep): array
    {
        if (! is_array($ep)) {
            return [];
        }
        // Only treat as multi-branch list if numerically indexed.
        if (! array_is_list($ep)) {
            $one = self::parseTraceEndpoint($ep);

            return [[
                'slot' => 'B1',
                'device' => $one['device'],
                'device_id' => $one['device_id'],
                'port' => $one['port'],
                'sub' => $one['sub'],
                'connected' => $one['port'] !== '' && $one['port'] !== '—',
            ]];
        }
        $branches = [];
        foreach ($ep as $idx => $item) {
            $slot = 'B'.($idx + 1);
            if (! is_array($item)) {
                $branches[] = ['slot' => $slot, 'device' => '', 'device_id' => '', 'port' => '', 'sub' => '', 'connected' => false];
                continue;
            }
            $meta = self::parseTraceEndpoint($item);
            $branches[] = [
                'slot' => $slot,
                'device' => $meta['device'],
                'device_id' => $meta['device_id'],
                'port' => $meta['port'],
                'sub' => $meta['sub'],
                'connected' => $meta['port'] !== '' && $meta['port'] !== '—',
            ];
        }

        return $branches;
    }

    /** @return array{id:string,label:string,label_a:string,label_b:string,has_distinct_labels:bool,type:string,color:string,status:string,length:string} */
    private static function parseTraceCable(mixed $cable): array
    {
        if (! is_array($cable)) {
            return ['id' => '', 'label' => 'Pass-through', 'label_a' => '', 'label_b' => '', 'has_distinct_labels' => false, 'type' => '', 'color' => '', 'status' => '', 'length' => ''];
        }
        $len = $cable['length'] ?? null;
        $lenUnit = self::choiceLabel($cable['length_unit'] ?? null);
        $lengthStr = $len !== null && $len !== '' ? trim($len.' '.$lenUnit) : '';
        $baseLabel = (string) ($cable['label'] ?? $cable['display'] ?? 'Cable');
        $sideLabels = self::resolveCableSideLabels($baseLabel, is_array($cable['custom_fields'] ?? null) ? $cable['custom_fields'] : []);

        return [
            'id' => (string) ($cable['id'] ?? ''),
            'label' => $baseLabel,
            'label_a' => $sideLabels['label_a'],
            'label_b' => $sideLabels['label_b'],
            'has_distinct_labels' => $sideLabels['has_distinct'],
            'type' => self::choiceLabel($cable['type'] ?? null),
            'color' => ltrim((string) ($cable['color'] ?? ''), '#'),
            'status' => (string) ($cable['status']['name'] ?? $cable['status']['label'] ?? ''),
            'length' => $lengthStr,
        ];
    }

    /** Extract a choice field label whether Nautobot returns a 2.x array (`['label' => ...]`) or a 3.x string. */
    private static function choiceLabel(mixed $value): string
    {
        if (is_array($value)) {
            return (string) ($value['label'] ?? $value['value'] ?? '');
        }

        return self::enumOrString($value);
    }

    /** Safely convert a PHP BackedEnum / UnitEnum (e.g. LibreNMS IfOperStatus) or scalar to string. */
    private static function enumOrString(mixed $value): string
    {
        if ($value instanceof \BackedEnum) {
            return (string) $value->value;
        }
        if ($value instanceof \UnitEnum) {
            return $value->name;
        }

        return is_scalar($value) ? (string) $value : '';
    }
}
