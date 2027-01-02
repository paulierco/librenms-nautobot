<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Adapters/NautobotAdapterInterface.php';
require_once __DIR__.'/../src/Adapters/NautobotV2Adapter.php';
require_once __DIR__.'/../src/Adapters/NautobotV3Adapter.php';
require_once __DIR__.'/../src/Services/StateTableHelper.php';
require_once __DIR__.'/../src/Services/FiberDiagnosticsService.php';
require_once __DIR__.'/../src/Services/ResilienceService.php';
require_once __DIR__.'/../src/Services/SecurityCampaignService.php';
require_once __DIR__.'/../src/Http/Middleware/NautobotApiAuth.php';
require_once __DIR__.'/../src/Services/SettingsStore.php';
require_once __DIR__.'/../src/Services/DocumentationScoreStore.php';
require_once __DIR__.'/../src/Services/IssueHistoryStore.php';
require_once __DIR__.'/../src/Services/NautobotClient.php';
require_once __DIR__.'/../src/Services/DeviceMatcher.php';
require_once __DIR__.'/../src/Services/LocalDeviceResolver.php';
require_once __DIR__.'/../src/Services/NautobotDataService.php';

use LibreNMS\Plugins\Nautobot\Services\DeviceMatcher;
use LibreNMS\Plugins\Nautobot\Services\IssueHistoryStore;
use LibreNMS\Plugins\Nautobot\Services\LocalDeviceResolver;
use LibreNMS\Plugins\Nautobot\Services\NautobotClient;
use LibreNMS\Plugins\Nautobot\Services\NautobotDataService;
use LibreNMS\Plugins\Nautobot\Services\SettingsStore;

$GLOBALS['nb_cfg'] = [
    'nautobot.url' => 'https://nautobot.example.com',
    'nautobot.token' => '0123456789abcdef0123456789abcdef01234567',
    'nautobot.verify_ssl' => true,
    'nautobot.timeout' => 8,
    'nautobot.cache_ttl' => 0,
    'nautobot.device_map' => '{"42":"core-sw01"}',
];

function config(string $key, mixed $default = null): mixed
{
    return $GLOBALS['nb_cfg'][$key] ?? $default;
}

function ok(bool $cond, string $label): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "PASS {$label}\n";
}

// 1. Client configuration check.
$client = new NautobotClient();
ok($client->isConfigured() === true && $client->baseUrl() === 'https://nautobot.example.com', 'NautobotClient reads configured URL and token');
$emptyClient = new NautobotClient('', '');
ok($emptyClient->isConfigured() === false, 'NautobotClient detects missing credentials');

// 2. DeviceMatcher normalization & drift detection.
$rawNb = [
    'id' => '11111111-2222-3333-4444-555555555555',
    'name' => 'core-sw01',
    'status' => ['name' => 'Maintenance', 'color' => 'f59e0b'],
    'role' => ['name' => 'Core Switch'],
    'location' => ['id' => 'loc-1', 'name' => 'DC1 / Room A'],
    'rack' => ['id' => 'rack-1', 'name' => 'R04'],
    'position' => 24,
    'face' => ['label' => 'Front'],
    'device_type' => ['id' => 'dt-1', 'model' => 'OS6900-X48C6', 'manufacturer' => ['name' => 'Alcatel-Lucent']],
    'platform' => ['name' => 'AOS8'],
    'software_version' => ['id' => 'sw-1', 'version' => '8.9.221.R03'],
    'tenant' => ['name' => 'NetOps'],
    'serial' => 'SN-NAUTOBOT-01',
    'asset_tag' => 'AST-9001',
    'primary_ip4' => ['address' => '10.0.1.10/24'],
    'tags' => [['name' => 'tier-1', 'color' => '00aa00']],
    'custom_fields' => ['change_window' => 'Sun 02:00 UTC', 'empty_cf' => null],
];
$norm = DeviceMatcher::normalizeDevice($rawNb, 'https://nautobot.example.com');
ok($norm['name'] === 'core-sw01' && $norm['position'] === 'U24' && $norm['primary_ip_clean'] === '10.0.1.10'
    && $norm['ui_url'] === 'https://nautobot.example.com/dcim/devices/11111111-2222-3333-4444-555555555555/'
    && isset($norm['custom_fields']['change_window']) && ! isset($norm['custom_fields']['empty_cf']),
    'DeviceMatcher::normalizeDevice normalizes Nautobot 2.x payload cleanly');

$lnmsDev = new stdClass();
$lnmsDev->device_id = 42;
$lnmsDev->hostname = 'core-sw01.example.com';
$lnmsDev->ip = inet_pton('10.0.1.11');
$lnmsDev->serial = 'SN-LIVE-99';
$lnmsDev->version = '8.8.100.R01';
$lnmsDev->status = 1;

ok(DeviceMatcher::extractIp($lnmsDev) === '10.0.1.11', 'DeviceMatcher::extractIp decodes binary inet_pton IP');
$drifts = DeviceMatcher::detectDrift(array_merge($norm, ['status' => 'Decommissioning']), $lnmsDev);
ok(count($drifts) === 4, 'DeviceMatcher::detectDrift flags decommissioning-reachable, serial, primary IP, and software drift');

// 3. UUID & map parsing.
ok(DeviceMatcher::isUuid('11111111-2222-3333-4444-555555555555') === true && DeviceMatcher::isUuid('core-sw01') === false,
    'DeviceMatcher::isUuid distinguishes UUIDs from device names');
ok((DeviceMatcher::parseMap($GLOBALS['nb_cfg']['nautobot.device_map'])['42'] ?? '') === 'core-sw01',
    'DeviceMatcher::parseMap parses NAUTOBOT_DEVICE_MAP');

// 4. Trace normalization & bandwidth/date helpers.
$rawTrace = [
    [
        [['device' => ['name' => 'core-sw01'], 'name' => '1/1/1']],
        ['label' => 'CAB-01', 'type' => ['label' => 'SMF OS2']],
        [['device' => ['name' => 'pp-row1'], 'name' => 'Front-01']],
    ],
    [
        [['device' => ['name' => 'pp-row1'], 'name' => 'Rear-01']],
        ['label' => 'TRUNK-A', 'type' => ['label' => 'MPO']],
        [['device' => ['name' => 'edge-rtr01'], 'name' => 'xe-0/0/0']],
    ],
];
$hops = NautobotDataService::normalizeTrace($rawTrace);
ok(count($hops) === 2 && $hops[0]['near'] === 'core-sw01 : 1/1/1' && $hops[0]['cable'] === 'CAB-01 (SMF OS2)'
    && $hops[1]['far'] === 'edge-rtr01 : xe-0/0/0',
    'NautobotDataService::normalizeTrace formats multi-hop patch panel traces');

ok(NautobotDataService::formatKbps(1_000_000) === '1 Gbps'
    && NautobotDataService::formatKbps(500_000) === '500 Mbps'
    && NautobotDataService::formatKbps(512) === '512 Kbps',
    'NautobotDataService::formatKbps formats Gbps/Mbps/Kbps');

ok(NautobotDataService::isDatePast('2020-01-01') === true && NautobotDataService::isDatePast('2099-01-01') === false,
    'NautobotDataService::isDatePast detects expired EoL/contract dates');

// 5. Port interface matching & Cable + Breakout Lane Mapping normalization.
$nbIfaces = [
    ['id' => 'if-1', 'name' => 'GigabitEthernet1/0/1'],
    ['id' => 'if-2', 'name' => 'Ethernet52'],
];
ok((NautobotDataService::matchInterface($nbIfaces, 'Ethernet52')['id'] ?? '') === 'if-2',
    'NautobotDataService::matchInterface matches exact interface name');
ok((NautobotDataService::matchInterface($nbIfaces, 'Gi1/0/1')['id'] ?? '') === 'if-1',
    'NautobotDataService::matchInterface normalizes abbreviated vendor prefixes');

$breakoutCable = [
    'id' => 'cab-breakout-1',
    'label' => 'ash01-leaf-02-Ethernet52--fanout',
    'status' => ['name' => 'Connected', 'color' => '22c55e'],
    'type' => ['label' => ''],
    'tags' => [],
];
$breakoutSiblings = [
    ['name' => 'Ethernet52/1', 'connected_endpoint' => ['device' => ['name' => 'ash01-qa-cl01-esxi02'], 'name' => 'enp94s0f1']],
    ['name' => 'Ethernet52/2', 'connected_endpoint' => ['device' => ['name' => 'ash01-qa-cl02-esxi01'], 'name' => 'enp94s0f1']],
    ['name' => 'Ethernet52/3', 'connected_endpoint' => ['device' => ['name' => 'ash01-qa-cl02-esxi02'], 'name' => 'enp94s0f1']],
    ['name' => 'Ethernet52/4', 'connected_endpoint' => null],
];
$detail = NautobotDataService::normalizeCableDetail(
    $breakoutCable,
    ['id' => 'if-2', 'name' => 'Ethernet52'],
    'ash01-leaf-02',
    'https://nautobot.example.com',
    $breakoutSiblings,
    []
);
ok($detail['cable_kind'] === '1x4 Breakout'
    && $detail['ratio_badge'] === '1A → 4B'
    && $detail['total_lanes'] === 4
    && $detail['connected_lanes'] === 3
    && $detail['lanes'][0]['slot'] === 'B1'
    && $detail['lanes'][0]['endpoint'] === 'ash01-qa-cl01-esxi02 / enp94s0f1'
    && $detail['lanes'][3]['connected'] === false,
    'NautobotDataService::normalizeCableDetail builds 1x4 Breakout lane mapping (3/4 connected)');

$directDetail = NautobotDataService::normalizeCableDetail(
    ['id' => 'cab-1', 'label' => 'CAB-01', 'type' => ['label' => 'SMF OS2'], 'status' => ['name' => 'Connected'], 'length' => 5, 'length_unit' => ['label' => 'm']],
    ['id' => 'if-1', 'name' => 'GigabitEthernet1/0/1', 'connected_endpoint' => ['device' => ['name' => 'core-sw02'], 'name' => 'GigabitEthernet1/0/1']],
    'core-sw01',
    'https://nautobot.example.com',
    [],
    []
);
ok($directDetail['cable_kind'] === '1:1 Direct'
    && $directDetail['ratio_badge'] === '1A → 1B'
    && $directDetail['connected_lanes'] === 1
    && $directDetail['length'] === '5 m',
    'NautobotDataService::normalizeCableDetail builds standard 1:1 Direct cable detail');

// 6. Port Intent-vs-Live drift, Fleet Sync/Drift Audit, Allowed Jobs, & SSRF guard.
$lnmsPort = new stdClass();
$lnmsPort->ifAlias = 'Old description';
$lnmsPort->ifAdminStatus = 'up';
$lnmsPort->ifOperStatus = 'down';
$lnmsPort->ifMtu = 1500;
$portDrifts = NautobotDataService::detectPortDrift(
    ['description' => 'Uplink to spine-01', 'status' => ['name' => 'Active'], 'mtu' => 9000],
    $lnmsPort
);
ok(count($portDrifts) === 3, 'NautobotDataService::detectPortDrift flags description, status, and MTU drift');

enum TestIfOperStatus: string { case Up = 'up'; case Down = 'down'; }
$enumPort = new stdClass();
$enumPort->ifAlias = '';
$enumPort->ifAdminStatus = TestIfOperStatus::Up;
$enumPort->ifOperStatus = TestIfOperStatus::Down;
$enumPort->ifMtu = 1500;
$enumDrifts = NautobotDataService::detectPortDrift(['status' => ['name' => 'Active']], $enumPort);
ok(count($enumDrifts) === 1 && $enumDrifts[0]['field'] === 'Port Status',
    'NautobotDataService::detectPortDrift safely handles LibreNMS 26.x BackedEnum IfOperStatus');

$GLOBALS['nb_cfg']['nautobot.allowed_jobs'] = 'golden-config-backup, compliance-check, golden-config-backup';
SettingsStore::clearMemo();
ok(NautobotDataService::allowedJobs() === ['golden-config-backup', 'compliance-check'],
    'NautobotDataService::allowedJobs parses and deduplicates NAUTOBOT_ALLOWED_JOBS');

// GraphQL bundle normalization test.
$gqlNorm = NautobotDataService::normalizeGraphQlDeviceBundle([
    'console_ports' => [
        ['name' => 'con0', 'cable' => ['label' => 'CON-1'], 'connected_endpoint' => ['name' => 'port1', 'device' => ['name' => 'ts-01']]],
    ],
    'power_ports' => [
        ['name' => 'PSU1', 'allocated_draw' => 250, 'cable' => ['label' => 'PWR-A'], 'connected_endpoint' => ['name' => 'Out-03', 'device' => ['name' => 'pdu-a01']]],
    ],
    'interfaces' => [
        ['id' => 'if-gql-1', 'name' => 'Ethernet1', 'description' => 'Spine uplink', 'cable' => ['id' => 'cab-9', 'label' => 'FIB-09', 'type' => 'smf-os2', 'color' => 'ffff00', 'length' => 10, 'length_unit' => 'm'], 'connected_endpoint' => ['name' => 'Ethernet49', 'device' => ['name' => 'spine-01']]],
        ['id' => 'if-gql-2', 'name' => 'Ethernet2', 'description' => 'Unused', 'cable' => null, 'connected_endpoint' => null],
    ],
], 'https://nautobot.example.com');
ok(count($gqlNorm['consolePorts']) === 1 && $gqlNorm['consolePorts'][0]['peer'] === 'ts-01 : port1'
    && count($gqlNorm['powerPorts']) === 1 && $gqlNorm['powerPorts'][0]['peer'] === 'pdu-a01 : Out-03' && $gqlNorm['powerPorts'][0]['draw'] === '250W'
    && count($gqlNorm['cables']) === 1 && $gqlNorm['cables'][0]['remote'] === 'spine-01 : Ethernet49' && $gqlNorm['cables'][0]['cable_length'] === '10 m',
    'NautobotDataService::normalizeGraphQlDeviceBundle parses GraphQL console, power, and cabled interfaces');

$audit = NautobotDataService::buildFleetAudit(
    [
        ['id' => 'nb-1', 'name' => 'core-sw01', 'status' => ['name' => 'Active'], 'serial' => 'SN-1', 'primary_ip4' => ['address' => '10.0.0.1/24']],
        ['id' => 'nb-2', 'name' => 'unmonitored-sw02', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Access'], 'location' => ['name' => 'DC1']],
    ],
    [
        (object) ['device_id' => 1, 'hostname' => 'core-sw01.example.com', 'sysName' => 'core-sw01', 'os' => 'ios', 'serial' => 'SN-DIFF', 'ip' => inet_pton('10.0.0.1'), 'version' => '', 'status' => 1],
        (object) ['device_id' => 2, 'hostname' => 'shadow-box', 'sysName' => 'shadow-box', 'os' => 'linux', 'serial' => '', 'ip' => null, 'version' => '', 'status' => 1],
    ],
    'https://nautobot.example.com'
);
ok(count($audit['monitoringGaps']) === 1 && $audit['monitoringGaps'][0]['name'] === 'unmonitored-sw02'
    && count($audit['shadowDevices']) === 1 && $audit['shadowDevices'][0]['hostname'] === 'shadow-box'
    && count($audit['driftDevices']) === 1 && $audit['driftDevices'][0]['nautobot_name'] === 'core-sw01',
    'NautobotDataService::buildFleetAudit detects monitoring gaps, shadow devices, and live drift');

$ssrfCheck = $client->getRaw('https://evil.example.org/secret.png');
ok($ssrfCheck['ok'] === false && $ssrfCheck['status'] === 403,
    'NautobotClient::getRaw blocks off-origin image proxy URLs (SSRF protection)');

// Nautobot 3 cable termination resolution (circuits / patch panels).
$svc = new NautobotDataService(new NautobotClient(), new DeviceMatcher(new NautobotClient()));
$findCt = new ReflectionMethod(NautobotDataService::class, 'findCircuitTerminationId');
$findCt->setAccessible(true);
$ctId = $findCt->invoke($svc, [
    'name' => '1/1/1',
    'cable' => [
        'termination_a_type' => 'dcim.interface',
        'termination_a_id' => 'iface-1',
        'termination_b_type' => 'circuits.circuittermination',
        'termination_b_id' => 'term-1',
    ],
]);
ok($ctId === 'term-1', 'NautobotDataService::findCircuitTerminationId resolves Nautobot 3 cable terminations');
$ctId = $findCt->invoke($svc, [
    'connected_endpoint_type' => 'circuits.circuittermination',
    'connected_endpoint' => ['id' => 'term-2'],
]);
ok($ctId === 'term-2', 'NautobotDataService::findCircuitTerminationId keeps the Nautobot 2 fallback');

// Nautobot 3 string choice fields (type, length_unit) in cable detail & trace.
$nb3Detail = NautobotDataService::normalizeCableDetail(
    ['id' => 'cab-nb3', 'label' => 'WAN-01', 'type' => 'smf-os2', 'length' => 15, 'length_unit' => 'm', 'status' => ['name' => 'Connected']],
    ['id' => 'if-nb3', 'name' => '1/1/1', 'connected_endpoint' => ['device' => ['name' => 'pe-01'], 'name' => 'xe-0/0/0']],
    'edge-sw01',
    'https://nautobot.example.com'
);
ok($nb3Detail['type'] === 'smf-os2' && $nb3Detail['length'] === '15 m',
    'NautobotDataService::normalizeCableDetail handles Nautobot 3 string type and length_unit');

$nb3Trace = NautobotDataService::normalizeTrace([
    [
        [['device' => ['name' => 'edge-sw01'], 'name' => '1/1/1', 'type' => '1000base-t']],
        ['label' => 'WAN-01', 'type' => 'smf-os2', 'color' => 'f59e0b', 'status' => ['name' => 'Connected'], 'length' => 12, 'length_unit' => 'm'],
        [['circuit' => ['cid' => 'ISP-A-DIA-0001', 'provider' => ['name' => 'ISP Alpha']], 'term_side' => 'A', 'location' => ['name' => 'Bocsig']]],
    ],
]);
ok(count($nb3Trace) === 1
    && $nb3Trace[0]['cable'] === 'WAN-01 (smf-os2)'
    && $nb3Trace[0]['cable_color'] === 'f59e0b'
    && $nb3Trace[0]['cable_status'] === 'Connected'
    && $nb3Trace[0]['cable_length'] === '12 m'
    && $nb3Trace[0]['far_device'] === 'ISP-A-DIA-0001'
    && $nb3Trace[0]['far_port'] === 'Termination A: Bocsig',
    'NautobotDataService::normalizeTrace extracts Nautobot-style vertical trace metadata and cable color');

// VPN Tunnels normalization & default opt-in toggle check.
SettingsStore::clearMemo();
ok(SettingsStore::get('enable_vpn') === false && SettingsStore::get('enable_rack_photos') === true,
    'SettingsStore defaults enable_vpn to false (opt-in) and enable_rack_photos to true');
$vpns = NautobotDataService::normalizeVpnTunnels([
    [
        'vpn_tunnel' => ['id' => 'vpn-1', 'name' => 'HQ-to-AWS-IPsec', 'encapsulation' => 'ipsec-tunnel', 'status' => ['name' => 'Active']],
        'vpn_profile' => ['name' => 'IKEv2-AES256'],
        'source_interface' => ['name' => 'GigabitEthernet0/0'],
        'source_ipaddress' => ['address' => '198.51.100.1/30'],
        'tunnel_interface' => ['name' => 'Tunnel10'],
        'role' => ['name' => 'Hub'],
    ],
], 'https://nautobot.example.com');
ok(count($vpns) === 1
    && $vpns[0]['name'] === 'HQ-to-AWS-IPsec'
    && $vpns[0]['encapsulation'] === 'ipsec-tunnel'
    && $vpns[0]['profile'] === 'IKEv2-AES256'
    && $vpns[0]['source'] === 'GigabitEthernet0/0 · 198.51.100.1/30'
    && $vpns[0]['tunnel_interface'] === 'Tunnel10'
    && $vpns[0]['url'] === 'https://nautobot.example.com/vpn/vpn-tunnels/vpn-1/',
    'NautobotDataService::normalizeVpnTunnels parses Nautobot 3 VPN tunnel endpoints');

// Trailing incomplete trace segment & Nautobot Job Results filtering.
$incompleteTrace = NautobotDataService::normalizeTrace([
    [
        [['circuit' => ['cid' => 'ISP-A-DIA-0001'], 'term_side' => 'Z', 'location' => ['name' => 'ISP Alpha Core']]],
        null,
        null,
    ],
]);
ok(count($incompleteTrace) === 1 && $incompleteTrace[0]['incomplete'] === '1' && $incompleteTrace[0]['far'] === '',
    'NautobotDataService::normalizeTrace marks trailing unconnected segments as incomplete');

$jobHits = NautobotDataService::filterDeviceJobResults([
    ['id' => 'jr-1', 'name' => 'Golden Config Backup', 'status' => 'SUCCESS', 'user' => ['username' => 'admin'], 'task_kwargs' => ['device' => 'dev-uuid-1'], 'date_created' => '2026-12-06T10:00:00Z', 'date_done' => '2026-12-06T10:00:12Z'],
    ['id' => 'jr-2', 'name' => 'Ansible NTP Playbook', 'status' => 'STARTED', 'user' => ['username' => 'netops'], 'task_kwargs' => ['target' => 'switch0-7.bocsig'], 'date_created' => '2026-12-06T10:05:00Z'],
    ['id' => 'jr-3', 'name' => 'Unrelated Job', 'status' => 'SUCCESS', 'user' => ['username' => 'admin'], 'task_kwargs' => ['device' => 'other-device']],
], 'dev-uuid-1', 'switch0-7.bocsig', 'https://nautobot.example.com');
ok(count($jobHits) === 2 && $jobHits[0]['status'] === 'SUCCESS' && $jobHits[1]['status'] === 'STARTED'
    && $jobHits[1]['url'] === 'https://nautobot.example.com/extras/job-results/jr-2/',
    'NautobotDataService::filterDeviceJobResults matches active & historical jobs/playbooks for this device');

// Software Validation & Firmware Image Files tests.
$swEval = NautobotDataService::evaluateSoftwareStatus('8.10.93.R03', 'sw-old', [
    ['software' => ['id' => 'sw-old', 'version' => '8.10.93.R03'], 'preferred' => false, 'valid' => true, 'start' => '2025-01-01', 'end' => '2028-01-01'],
    ['software' => ['id' => 'sw-new', 'version' => '8.10.105.R02'], 'preferred' => true, 'valid' => true, 'start' => '2026-06-01', 'end' => '2029-01-01'],
]);
ok($swEval['status'] === 'upgrade_available' && $swEval['preferred_version'] === '8.10.105.R02' && $swEval['preferred_version_id'] === 'sw-new',
    'NautobotDataService::evaluateSoftwareStatus detects Preferred Upgrade availability');

$swImages = NautobotDataService::normalizeSoftwareImages([
    ['id' => 'img-1', 'image_file_name' => 'Uos.img', 'image_file_size' => 104857600, 'hashing_algorithm' => 'sha256', 'image_file_checksum' => 'abc123', 'default_image' => true, 'download_url' => 'https://repo.example/Uos.img', 'software_version' => ['version' => '8.10.105.R02']],
], 'https://nautobot.example.com');
ok(count($swImages) === 1 && $swImages[0]['name'] === 'Uos.img' && $swImages[0]['size'] === '100 MB'
    && $swImages[0]['checksum'] === 'SHA256: abc123' && $swImages[0]['default_image'] === true,
    'NautobotDataService::normalizeSoftwareImages formats firmware image filename, size, and checksum');

// Admin check compatibility (LibreNMS 26.x Spatie hasRole/can + legacy level).
$spatieAdmin = new class {
    public function hasRole(string $r): bool { return $r === 'admin'; }
};
$normalUser = new class {
    public function hasRole(string $r): bool { return false; }
};
ok(SettingsStore::isAdmin($spatieAdmin) === true && SettingsStore::isAdmin($normalUser) === false && SettingsStore::isAdmin(null) === false,
    'SettingsStore::isAdmin supports LibreNMS 26.x Spatie admin role');

// Opt-in write actions default & cable PATCH payload normalization.
SettingsStore::clearMemo();
ok(SettingsStore::get('enable_write_actions') === false,
    'SettingsStore defaults enable_write_actions to false (opt-in)');
$patchPayload = NautobotDataService::buildCablePatchPayload([
    'label' => 'PATCH-01',
    'type' => 'cat6a',
    'color' => '#3B82F6',
    'length' => '10',
    'length_unit' => 'm',
    'status' => 'Connected',
]);
ok($patchPayload['label'] === 'PATCH-01' && $patchPayload['type'] === 'cat6a' && $patchPayload['color'] === '3b82f6'
    && $patchPayload['length'] === 10 && $patchPayload['length_unit'] === 'm' && $patchPayload['status'] === 'Connected',
    'NautobotDataService::buildCablePatchPayload sanitizes cable PATCH payload cleanly');

$createPayload = NautobotDataService::buildCableCreatePayload([
    'termination_a_type' => 'dcim.interface',
    'termination_a_id' => 'if-a-1',
    'termination_b_type' => 'dcim.frontport',
    'termination_b_id' => 'fp-b-1',
    'label' => 'SW -> PP-01 FP-4',
    'type' => 'cat6a',
    'color' => '#22c55e',
    'length' => '3',
    'length_unit' => 'm',
]);
ok($createPayload['termination_a_type'] === 'dcim.interface'
    && $createPayload['termination_a_id'] === 'if-a-1'
    && $createPayload['termination_b_type'] === 'dcim.frontport'
    && $createPayload['termination_b_id'] === 'fp-b-1'
    && $createPayload['color'] === '22c55e'
    && $createPayload['status'] === 'Connected',
    'NautobotDataService::buildCableCreatePayload builds clean Side A <-> Side B cable POST payload');

$devPatch = NautobotDataService::buildDevicePatchPayload([
    'rack' => 'rack-uuid-1',
    'position' => '20',
    'face' => 'Front',
    'serial' => 'SN-12345',
    'asset_tag' => '',
    'comments' => 'Core lab switch',
]);
ok($devPatch['rack'] === 'rack-uuid-1' && $devPatch['position'] === 20 && $devPatch['face'] === 'front'
    && $devPatch['serial'] === 'SN-12345' && $devPatch['asset_tag'] === null && $devPatch['comments'] === 'Core lab switch',
    'NautobotDataService::buildDevicePatchPayload sanitizes device/rack PATCH payload cleanly');

// Per-module admin write scope checks (always false for non-admins or when master toggle is off).
$GLOBALS['nb_cfg']['nautobot.enable_write_actions'] = true;
$GLOBALS['nb_cfg']['nautobot.write_circuits'] = false;
$GLOBALS['nb_cfg']['nautobot.write_cables'] = true;
SettingsStore::clearMemo();
ok(SettingsStore::canWrite($spatieAdmin, 'cables') === true
    && SettingsStore::canWrite($spatieAdmin, 'circuits') === false
    && SettingsStore::canWrite($normalUser, 'cables') === false,
    'SettingsStore::canWrite enforces admin role and per-module write toggles');
$GLOBALS['nb_cfg']['nautobot.enable_write_actions'] = false;
SettingsStore::clearMemo();

$cirPatch = NautobotDataService::buildCircuitPatchPayload(['status' => 'Active', 'commit_rate' => '1000000', 'description' => 'Primary DIA']);
ok($cirPatch['status'] === 'Active' && $cirPatch['commit_rate'] === 1000000 && $cirPatch['description'] === 'Primary DIA',
    'NautobotDataService::buildCircuitPatchPayload sanitizes circuit PATCH payload');

$conPatch = NautobotDataService::buildContractPatchPayload(['number' => 'ALE-2026-002', 'end' => '2028-12-31']);
ok($conPatch['number'] === 'ALE-2026-002' && $conPatch['end'] === '2028-12-31',
    'NautobotDataService::buildContractPatchPayload sanitizes support contract PATCH payload');

// Breakout fan-out trace parsing (multiple Side B endpoints + unconnected branch).
$fanoutTrace = NautobotDataService::normalizeTrace([
    [
        [['device' => ['name' => 'switch0-7.bocsig'], 'name' => '1/1/7', 'type' => '40gbase-x-qsfpp']],
        ['id' => 'cab-fan-1', 'label' => 'switch0-7 1/1/7 1x4 breakout', 'type' => '1x4 Breakout', 'status' => ['name' => 'Connected']],
        [
            ['device' => ['name' => 'srv-01.bocsig'], 'name' => 'enp94s0f1', 'type' => '10gbase-x-sfpp'],
            ['device' => ['name' => 'srv-02.bocsig'], 'name' => 'enp94s0f1', 'type' => '10gbase-x-sfpp'],
            ['device' => ['name' => 'srv-03.bocsig'], 'name' => 'enp94s0f1', 'type' => '10gbase-x-sfpp'],
            null,
        ],
    ],
]);
ok(count($fanoutTrace) === 1
    && count($fanoutTrace[0]['far_branches']) === 4
    && $fanoutTrace[0]['far_branches'][0]['slot'] === 'B1'
    && $fanoutTrace[0]['far_branches'][0]['device'] === 'srv-01.bocsig'
    && $fanoutTrace[0]['far_branches'][2]['device'] === 'srv-03.bocsig'
    && $fanoutTrace[0]['far_branches'][3]['connected'] === false,
    'NautobotDataService::normalizeTrace preserves all 4 breakout fan-out branches (including unconnected B4)');

ok(NautobotDataService::normalizeContentType('dcim.interface') === 'dcim.interface'
    && NautobotDataService::normalizeContentType(['app_label' => 'dcim', 'model' => 'frontport']) === 'dcim.frontport'
    && NautobotDataService::normalizeContentType('dcim | rear port') === 'dcim.rearport',
    'NautobotDataService::normalizeContentType normalizes string, dict, and display content-types');

$slSame = NautobotDataService::resolveCableSideLabels('CAB-042', []);
$slOnlyA = NautobotDataService::resolveCableSideLabels('', ['label_a' => 'A-101', 'label_b' => '']);
$slOnlyB = NautobotDataService::resolveCableSideLabels('', ['label_a' => '', 'label_b' => 'B-202']);
$slDiff = NautobotDataService::resolveCableSideLabels('CAB-042', ['label_a' => 'A-101', 'label_b' => 'B-202']);
ok($slSame['label_a'] === 'CAB-042' && $slSame['label_b'] === 'CAB-042' && $slSame['has_distinct'] === false
    && $slOnlyA['label_a'] === 'A-101' && $slOnlyA['label_b'] === 'A-101' && $slOnlyA['has_distinct'] === false
    && $slOnlyB['label_a'] === 'B-202' && $slOnlyB['label_b'] === 'B-202' && $slOnlyB['has_distinct'] === false
    && $slDiff['label_a'] === 'A-101' && $slDiff['label_b'] === 'B-202' && $slDiff['has_distinct'] === true,
    'NautobotDataService::resolveCableSideLabels mirrors single-side labels and distinguishes A/B labels');

// LLDP vs Nautobot cable audit comparison (matched, undocumented, mismatch).
$lldpCmp = NautobotDataService::compareLldpToCables(
    [
        ['local_port' => '1/2/1A', 'remote_device' => 'switch0-1-primarie.bocsig', 'remote_port' => '2/49', 'protocol' => 'LLDP'],
        ['local_port' => '1/1/9', 'remote_device' => 'ap-01.bocsig', 'remote_port' => 'eth0', 'protocol' => 'LLDP'],
        ['local_port' => '1/1/5', 'remote_device' => 'switch-new.bocsig', 'remote_port' => 'Gi0/2', 'protocol' => 'CDP'],
    ],
    [
        ['name' => '1/2/1A', 'remote' => 'switch0-1-primarie.bocsig : 2/49'],
        ['name' => '1/1/5', 'remote' => 'wan-router-01.bocsig : Gi0/1'],
    ]
);
ok($lldpCmp['matched'] === 1
    && count($lldpCmp['undocumented']) === 1
    && $lldpCmp['undocumented'][0]['local_port'] === '1/1/9'
    && count($lldpCmp['mismatches']) === 1
    && $lldpCmp['mismatches'][0]['local_port'] === '1/1/5',
    'NautobotDataService::compareLldpToCables classifies matched, undocumented, and mismatched LLDP links');

if (! class_exists(\Illuminate\Console\Command::class)) {
    eval('namespace Illuminate\Console; class Command { public const SUCCESS = 0; public const FAILURE = 1; }');
}
require_once __DIR__.'/../src/Console/SyncStatusCommand.php';
$muteList = \LibreNMS\Plugins\Nautobot\Console\SyncStatusCommand::parseStatusList('Planned,Maintenance,Decommissioning');
ok(\LibreNMS\Plugins\Nautobot\Console\SyncStatusCommand::decideAlertAction('Maintenance', false, $muteList, false) === 'mute'
    && \LibreNMS\Plugins\Nautobot\Console\SyncStatusCommand::decideAlertAction('Maintenance', true, $muteList, false) === 'noop'
    && \LibreNMS\Plugins\Nautobot\Console\SyncStatusCommand::decideAlertAction('Active', true, $muteList, true) === 'unmute'
    && \LibreNMS\Plugins\Nautobot\Console\SyncStatusCommand::decideAlertAction('Active', true, $muteList, false) === 'noop',
    'SyncStatusCommand::decideAlertAction mutes non-active devices and only unmutes Active when opted in');

// P0 DeviceMatcher ambiguity detection, serial/IP/location disambiguation, confidence levels & write safety.
$dupCandidates = [
    ['id' => '11111111-1111-1111-1111-111111111111', 'name' => 'core-sw01', 'location' => ['name' => 'Romania'], 'primary_ip4' => ['address' => '10.10.1.1/24'], 'serial' => 'SN-RO-1', 'status' => ['name' => 'Active']],
    ['id' => '22222222-2222-2222-2222-222222222222', 'name' => 'core-sw01', 'location' => ['name' => 'Germany'], 'primary_ip4' => ['address' => '10.20.1.1/24'], 'serial' => 'SN-DE-2', 'status' => ['name' => 'Active']],
    ['id' => '33333333-3333-3333-3333-333333333333', 'name' => 'core-sw01', 'location' => ['name' => 'Mexico'], 'primary_ip4' => ['address' => '10.30.1.1/24'], 'serial' => 'SN-MX-3', 'status' => ['name' => 'Active']],
];
$ambigRes = DeviceMatcher::evaluateCandidates($dupCandidates, (object) ['hostname' => 'core-sw01.corp', 'ip' => '10.99.99.99', 'serial' => ''], 'short hostname');
ok($ambigRes['device'] === null && $ambigRes['ambiguous'] === true && $ambigRes['write_safe'] === false && count($ambigRes['candidates']) === 3,
    'DeviceMatcher::evaluateCandidates refuses to pick first device on ambiguous core-sw01 matches');

$byIpRes = DeviceMatcher::evaluateCandidates($dupCandidates, (object) ['hostname' => 'core-sw01.de', 'ip' => '10.20.1.1', 'serial' => ''], 'short hostname');
ok(($byIpRes['device']['id'] ?? '') === '22222222-2222-2222-2222-222222222222' && $byIpRes['confidence'] === 'high' && $byIpRes['write_safe'] === true,
    'DeviceMatcher::evaluateCandidates disambiguates duplicate names via primary IP');

$bySerialRes = DeviceMatcher::evaluateCandidates($dupCandidates, (object) ['hostname' => 'core-sw01.mx', 'ip' => '10.99.1.1', 'serial' => 'SN-MX-3'], 'short hostname');
ok(($bySerialRes['device']['id'] ?? '') === '33333333-3333-3333-3333-333333333333' && $bySerialRes['confidence'] === 'high' && $bySerialRes['write_safe'] === true,
    'DeviceMatcher::evaluateCandidates disambiguates duplicate names via serial number');

$byLocRes = DeviceMatcher::evaluateCandidates($dupCandidates, (object) ['hostname' => 'core-sw01.ro', 'ip' => '10.99.1.1', 'serial' => '', 'location' => (object) ['location' => 'Romania']], 'short hostname');
ok(($byLocRes['device']['id'] ?? '') === '11111111-1111-1111-1111-111111111111' && $byLocRes['confidence'] === 'medium' && $byLocRes['write_safe'] === false,
    'DeviceMatcher::evaluateCandidates narrows by location but keeps write_safe=false until pinned');

$serialMismatchRes = DeviceMatcher::evaluateCandidates([$dupCandidates[0]], (object) ['hostname' => 'core-sw01', 'ip' => '10.10.1.1', 'serial' => 'WRONG-SN'], 'hostname', '', true);
ok($serialMismatchRes['confidence'] === 'low' && $serialMismatchRes['write_safe'] === false,
    'DeviceMatcher::evaluateCandidates disables writes on serial number mismatch');

$weakShortRes = DeviceMatcher::evaluateCandidates([$dupCandidates[0]], (object) ['hostname' => 'core-sw01.corp', 'ip' => '', 'serial' => ''], 'short hostname', '', false);
ok($weakShortRes['confidence'] === 'medium' && $weakShortRes['write_safe'] === false,
    'DeviceMatcher::evaluateCandidates disables writes on uncorroborated short hostname match');

// P0 2.2: IPv6-only primary IP normalization & strict primary IP matching (rejects secondary/VRRP IPs).
$v6Dev = ['id' => '66666666-6666-6666-6666-666666666666', 'name' => 'ipv6-sw01', 'primary_ip6' => ['address' => '2001:0db8:0000::0001/64'], 'status' => ['name' => 'Active']];
$normV6 = DeviceMatcher::normalizeDevice($v6Dev, 'https://nb.local');
ok($normV6['primary_ip_clean'] === '2001:db8::1'
    && DeviceMatcher::hasMatchingPrimaryIp($v6Dev, '2001:db8::1') === true
    && DeviceMatcher::hasMatchingPrimaryIp($v6Dev, '2001:db8::99') === false,
    'DeviceMatcher supports IPv6-only primary_ip6 canonicalization and strict primary IP validation');

// P0 2.3: NautobotClient multi-page pagination (listAll, paginate, truncation detection, off-origin next SSRF guard).
class FakePaginatedClient extends NautobotClient {
    public int $calls = 0;
    public function get(string $path, array $query = []): array {
        $this->calls++;
        $offset = (int) ($query['offset'] ?? 0);
        if ($offset === 0) {
            return ['ok' => true, 'status' => 200, 'error' => null, 'data' => [
                'count' => 5,
                'next' => 'https://nb.local/api/dcim/devices/?limit=2&offset=2',
                'results' => [['id' => '1'], ['id' => '2']],
            ]];
        }
        if ($offset === 2) {
            return ['ok' => true, 'status' => 200, 'error' => null, 'data' => [
                'count' => 5,
                'next' => 'https://nb.local/api/dcim/devices/?limit=2&offset=4',
                'results' => [['id' => '3'], ['id' => '4']],
            ]];
        }
        return ['ok' => true, 'status' => 200, 'error' => null, 'data' => [
            'count' => 5,
            'next' => null,
            'results' => [['id' => '5']],
        ]];
    }
}
$fakeClient = new FakePaginatedClient('https://nb.local', 'tok');
$allRes = $fakeClient->listAll('/api/dcim/devices/', ['limit' => 2], 10, 100);
ok($allRes['available'] === true && count($allRes['items']) === 5 && $allRes['pages'] === 3 && $allRes['truncated'] === false,
    'NautobotClient::listAll follows next links across all pages cleanly');

$cappedRes = $fakeClient->listAll('/api/dcim/devices/', ['limit' => 2], 2, 100);
ok(count($cappedRes['items']) === 4 && $cappedRes['truncated'] === true,
    'NautobotClient::listAll flags truncated=true when maxPages cap is reached');

$pr3NextProxy = $fakeClient->resolveSameOriginNext('http://proxy.internal/api/dcim/devices/?offset=2', '/api/dcim/devices/');
$pr3NextWrongPath = $fakeClient->resolveSameOriginNext('https://nb.local/api/users/tokens/?offset=2', '/api/dcim/devices/');
ok($pr3NextProxy !== null
    && $pr3NextProxy['path'] === '/api/dcim/devices/'
    && ($pr3NextProxy['query']['offset'] ?? '') === '2'
    && $pr3NextWrongPath === null
    && $fakeClient->resolveSameOriginNext('https://nb.local/api/dcim/devices/../users/tokens/?offset=2', '/api/dcim/devices/') === null,
    'pr3-2: NautobotClient::resolveSameOriginNext takes only path+query for same API path (proxy-safe, token stays on configured baseUrl)');

// P0 2.4: Strict media proxy origin (scheme, host, port), path prefix, and HTTPS downgrade blocking.
$httpsClient = new NautobotClient('https://nb.local:8443', 'tok');
ok($httpsClient->validateMediaUrl('https://nb.local:8443/media/image-attachments/rack.png')['ok'] === true
    && $httpsClient->validateMediaUrl('http://nb.local:8443/media/image-attachments/rack.png')['ok'] === false
    && $httpsClient->validateMediaUrl('https://nb.local:9443/media/image-attachments/rack.png')['ok'] === false
    && $httpsClient->validateMediaUrl('https://nb.local:8443/api/users/tokens/')['ok'] === false
    && $httpsClient->validateMediaUrl('/media/../etc/passwd')['ok'] === false
    && $httpsClient->resolveSameOriginNext('http://nb.local:8443/api/dcim/devices/?offset=2', '/api/dcim/devices/') !== null
    && $httpsClient->resolveSameOriginNext('http://nb.local:8443/api/dcim/racks/?offset=2', '/api/dcim/devices/') === null,
    'NautobotClient::validateMediaUrl enforces scheme+host+port, blocks HTTPS downgrade and non-media paths');

// P1 2.5: API errors (401/403/500/unreachable) propagate cleanly instead of returning Not Found.
ok(NautobotClient::classifyHttpError(0) === 'connection_failed'
    && NautobotClient::classifyHttpError(401) === 'auth_failed'
    && NautobotClient::classifyHttpError(403) === 'access_denied'
    && NautobotClient::classifyHttpError(503) === 'connection_failed',
    'NautobotClient::classifyHttpError distinguishes connection, auth, and permission errors');

class FakeAuthErrorClient extends NautobotClient {
    public function get(string $path, array $query = []): array {
        return ['ok' => false, 'status' => 401, 'data' => null, 'error' => 'Nautobot HTTP 401'];
    }
}
$authErrMatcher = new DeviceMatcher(new FakeAuthErrorClient('https://nb.local', 'expired'));
$authErrRes = $authErrMatcher->find((object) ['hostname' => 'sw01.lab', 'sysName' => 'sw01', 'ip' => '10.0.0.1']);
ok($authErrRes['error'] !== null && $authErrRes['error_type'] === 'auth_failed',
    'DeviceMatcher::find propagates 401 Authentication failed instead of treating device as Not Found');

// P1 2.6: Vendor-aware exact software version comparison (fixes 17.9.1 vs 17.9.10 false negative).
ok(DeviceMatcher::versionsMatch('17.9.1', '17.9.10', 'iosxe') === false
    && DeviceMatcher::versionsMatch('17.9.1', 'Cisco IOS XE Software, Version 17.9.1, RELEASE SOFTWARE', 'iosxe') === true
    && DeviceMatcher::versionsMatch('15.2(4)E7', '15.2(4)E7', 'ios') === true
    && DeviceMatcher::versionsMatch('10.3(4a)', '10.3(4a)', 'nxos') === true
    && DeviceMatcher::versionsMatch('8.10.93.R03', 'AOS 8.10.93.R03 GA', 'aos8') === true
    && DeviceMatcher::versionsMatch('10.13.1000', 'FL.10.13.1000', 'arubaos-cx') === true
    && DeviceMatcher::versionsMatch('10.13.100', 'FL.10.13.1000', 'arubaos-cx') === false
    && DeviceMatcher::versionsMatch('7.4.3', 'v7.4.3,build2573,240514 (GA.F)', 'fortigate') === true
    && DeviceMatcher::versionsMatch('11.1.4-h7', 'PAN-OS 11.1.4-h7', 'panos') === true
    && DeviceMatcher::versionsMatch('23.4R2-S1.9', '23.4R2-S1.9', 'junos') === true
    && DeviceMatcher::versionsMatch('V200R022C00SPC500', 'VRP (R) software, Version 5.170 (S5720 V200R022C00SPC500)', 'vrp') === true,
    'DeviceMatcher::versionsMatch handles multi-vendor versions accurately and rejects 17.9.1 vs 17.9.10');

// P1 2.7: Serial drift classifications (missing in Nautobot, unavailable SNMP, mismatch/RMA, duplicate).
$dMissNb = DeviceMatcher::detectDrift(['status' => 'Active', 'serial' => ''], (object) ['status' => 1, 'serial' => 'SN-LIVE-1']);
$dMissSnmp = DeviceMatcher::detectDrift(['status' => 'Active', 'serial' => 'SN-NB-1'], (object) ['status' => 1, 'serial' => '']);
$dMismatch = DeviceMatcher::detectDrift(['status' => 'Active', 'serial' => 'SN-OLD'], (object) ['status' => 1, 'serial' => 'SN-NEW']);
$dDup = DeviceMatcher::detectDrift(['status' => 'Active', 'serial' => 'SN-DUP'], (object) ['status' => 1, 'serial' => 'SN-DUP'], null, ['sn-dup']);
ok(($dMissNb[0]['category'] ?? '') === 'serial_missing_in_nautobot'
    && ($dMissSnmp[0]['category'] ?? '') === 'serial_unavailable_snmp'
    && ($dMismatch[0]['category'] ?? '') === 'hardware_replacement_suspected'
    && ($dDup[0]['category'] ?? '') === 'duplicate_serial',
    'DeviceMatcher::detectDrift classifies missing, SNMP-unavailable, RMA-suspected, and duplicate serials');

// P1 2.8: Status reconciliation matrix separates lifecycle status from reachability.
ok(DeviceMatcher::reconcileStatus('Active', false) === null
    && DeviceMatcher::reconcileStatus('Staged', true) === null
    && DeviceMatcher::reconcileStatus('Maintenance', true) === null
    && (DeviceMatcher::reconcileStatus('Decommissioning', true)['severity'] ?? '') === 'warning'
    && (DeviceMatcher::reconcileStatus('Offline', true)['severity'] ?? '') === 'danger'
    && (DeviceMatcher::reconcileStatus('Staged', true, ['staged' => 'warning'])['severity'] ?? '') === 'warning',
    'DeviceMatcher::reconcileStatus uses configurable lifecycle vs reachability matrix');

// P1 2.9: HTTP resilience helpers (retryable status, Retry-After parsing, correlation ID).
ok(NautobotClient::isRetryableStatus(429) === true
    && NautobotClient::isRetryableStatus(503) === true
    && NautobotClient::isRetryableStatus(400) === false
    && NautobotClient::isRetryableStatus(401) === false
    && NautobotClient::computeRetryDelayMs(0, '2') === 2000
    && NautobotClient::computeRetryDelayMs(0, '99') === 5000
    && str_starts_with(NautobotClient::newCorrelationId(), 'nb-'),
    'NautobotClient resilience helpers handle 429/5xx retryability, Retry-After capping, and correlation IDs');

// 3.1: Fleet Reconciliation, Documentation Quality Scores, Site Scorecards & 10-Dimension Facets.
$fleetAudit = NautobotDataService::buildFleetAudit(
    [
        [
            'id' => 'd1', 'name' => 'ro-sw01', 'status' => ['name' => 'Active'],
            'location' => ['id' => 'loc-ro', 'name' => 'Bocsig'],
            'role' => ['name' => 'Switch'],
            'device_type' => ['id' => 'dt-1', 'model' => 'OS6860N', 'manufacturer' => ['name' => 'Alcatel-Lucent']],
            'rack' => ['id' => 'r1', 'name' => 'R01'],
            'primary_ip4' => ['address' => '10.10.1.1/24'],
            'serial' => 'SN-1',
            'platform' => ['name' => 'Alcatel AOS 8'],
            'custom_fields' => ['domain' => 'OT', 'environment' => 'Production'],
        ],
        [
            'id' => 'd2', 'name' => 'de-sw01', 'status' => ['name' => 'Active'],
            'location' => ['id' => 'loc-de', 'name' => 'Munich'],
            'role' => ['name' => 'Switch'],
            'device_type' => ['id' => 'dt-2', 'model' => 'C9300', 'manufacturer' => ['name' => 'Cisco']],
            'primary_ip4' => ['address' => '10.20.1.1/24'],
            'serial' => '',
            'custom_fields' => ['domain' => 'IT', 'environment' => 'Laboratory'],
        ],
    ],
    [
        (object) ['device_id' => 1, 'hostname' => 'ro-sw01.bocsig', 'sysName' => 'ro-sw01', 'os' => 'aos8', 'ip' => '10.10.1.1', 'serial' => 'SN-1', 'status' => 1, 'last_polled' => gmdate('Y-m-d H:i:s')],
        (object) ['device_id' => 2, 'hostname' => 'shadow-01', 'sysName' => 'shadow-01', 'os' => 'linux', 'ip' => '10.99.0.1', 'serial' => '', 'status' => 1, 'last_polled' => ''],
    ],
    'https://nb.local',
    [
        'locationHierarchy' => [
            'loc-ro' => ['region' => 'EMEA', 'country' => 'Romania'],
            'loc-de' => ['region' => 'EMEA', 'country' => 'Germany'],
        ],
        'locationResponsibles' => ['loc-ro' => 'Paul Iercosan'],
        'hwDeviceTypeIds' => ['dt-1' => true],
    ]
);
ok($fleetAudit['matchedCount'] === 1
    && count($fleetAudit['shadowDevices']) === 1
    && count($fleetAudit['monitoringGaps']) === 1
    && $fleetAudit['quality']['serial_numbers'] === 50
    && $fleetAudit['quality']['management_ips'] === 100
    && count($fleetAudit['siteScores']) === 2
    && $fleetAudit['siteScores'][0]['site'] === 'Munich'
    && $fleetAudit['siteScores'][1]['site'] === 'Bocsig'
    && $fleetAudit['siteScores'][1]['score'] === 100
    && in_array('EMEA', $fleetAudit['facets']['regions'], true)
    && in_array('OT', $fleetAudit['facets']['domains'], true)
    && in_array('Laboratory', $fleetAudit['facets']['environments'], true),
    'NautobotDataService::buildFleetAudit computes reconciliation KPIs, quality bars, per-site scores, and 10-dimension facets');

// 3.2: Role inference for Nautobot Device creation proposals.
ok(NautobotDataService::inferDeviceRole('fw-edge-01', 'fortigate') === 'Firewall'
    && NautobotDataService::inferDeviceRole('wan-rtr-01', 'iosxe') === 'Router'
    && NautobotDataService::inferDeviceRole('switch0-7.bocsig', 'aos8') === 'Switch'
    && NautobotDataService::inferDeviceRole('pdu-01.bocsig', 'apc') === 'PDU',
    'NautobotDataService::inferDeviceRole infers Firewall/Router/Switch/PDU from naming & OS');

// 3.3: Full 9-attribute read-only interface reconciliation.
$recRows = NautobotDataService::reconcilePort(
    [
        'description' => 'Uplink to firewall',
        'enabled' => true,
        'speed' => 10_000_000, // 10 Gbps in Kbps
        'mtu' => 9000,
        'lag' => ['name' => 'Port-channel 10'],
        'untagged_vlan' => ['vid' => 700],
        'tagged_vlans' => [['vid' => 100], ['vid' => 200]],
        'mac_address' => 'AA:BB:CC:DD:EE:FF',
        'connected_endpoint' => ['device' => ['name' => 'FW01'], 'name' => 'port1'],
    ],
    (object) [
        'ifAlias' => 'Uplink to firewall',
        'ifAdminStatus' => 'up',
        'ifSpeed' => 1_000_000_000, // 1 Gbps in bps (drift!)
        'ifMtu' => 1500, // drift!
        'ifVlan' => 750, // drift!
        'ifPhysAddress' => 'aabbccddeeff', // match!
    ],
    [
        'lag' => 'Port-channel 20', // drift!
        'tagged_vlans' => [100, 200, 300], // drift!
        'lldp_peer' => 'SW02 : Gi1/0/1', // drift!
    ]
);
$recMap = [];
foreach ($recRows as $r) { $recMap[$r['attribute']] = $r['status']; }
ok(count($recRows) === 9
    && $recMap['Description'] === 'match'
    && $recMap['Enabled'] === 'match'
    && $recMap['MAC Address'] === 'match'
    && $recMap['Speed'] === 'drift'
    && $recMap['MTU'] === 'drift'
    && $recMap['LAG Membership'] === 'drift'
    && $recMap['Native VLAN'] === 'drift'
    && $recMap['Tagged VLANs'] === 'drift'
    && $recMap['Cable Peer'] === 'drift',
    'NautobotDataService::reconcilePort verifies all 9 interface attributes accurately');

// 3.4: Hardware replacement detection (serial change & model change).
$rmaHit = NautobotDataService::detectHardwareReplacement(
    ['model' => 'OmniSwitch 6860', 'serial' => 'A1234567'],
    (object) ['hardware' => 'OmniSwitch 6860', 'serial' => 'B9876543']
);
$rmaNone = NautobotDataService::detectHardwareReplacement(
    ['model' => 'OmniSwitch 6860', 'serial' => 'A1234567'],
    (object) ['hardware' => 'OmniSwitch 6860N', 'serial' => 'A1234567']
);
ok($rmaHit !== null && $rmaHit['detected'] === true && $rmaHit['documented_serial'] === 'A1234567' && $rmaHit['detected_serial'] === 'B9876543' && $rmaNone === null,
    'NautobotDataService::detectHardwareReplacement detects serial/model changes without false positives');

// 3.6: Historical topology & neighbor changes (2-poll miss hysteresis prevents single-poll false disconnects).
require_once __DIR__.'/../src/Services/TopologyHistoryStore.php';
$t1 = \LibreNMS\Plugins\Nautobot\Services\TopologyHistoryStore::diffSnapshot([], [['local_port' => '1/1/24', 'remote_device' => 'core-sw01', 'remote_port' => '1/1/1']], [], '2026-12-01 10:00');
$t2 = \LibreNMS\Plugins\Nautobot\Services\TopologyHistoryStore::diffSnapshot($t1['state'], [['local_port' => '1/1/24', 'remote_device' => 'core-sw02', 'remote_port' => '1/1/1']], $t1['events'], '2026-12-03 10:00');
$t3 = \LibreNMS\Plugins\Nautobot\Services\TopologyHistoryStore::diffSnapshot($t2['state'], [], $t2['events'], '2026-12-04 10:00'); // 1st miss: should NOT mark disappeared!
$t4 = \LibreNMS\Plugins\Nautobot\Services\TopologyHistoryStore::diffSnapshot($t3['state'], [], $t3['events'], '2026-12-04 10:05'); // 2nd miss: marks disappeared!
$t5 = \LibreNMS\Plugins\Nautobot\Services\TopologyHistoryStore::diffSnapshot($t4['state'], [['local_port' => '1/1/24', 'remote_device' => 'core-sw02', 'remote_port' => '1/1/1']], $t4['events'], '2026-12-05 10:00');
ok(count($t3['events']) === 2
    && count($t4['events']) === 3 && $t4['events'][0]['event'] === 'Neighbor disappeared'
    && count($t5['events']) === 4 && $t5['events'][0]['event'] === 'Restored'
    && $t5['events'][2]['event'] === 'Peer changed'
    && $t5['events'][3]['event'] === 'Connected',
    'TopologyHistoryStore tracks Connected/Peer changed/Neighbor disappeared (2-poll hysteresis)/Restored');

// 3.7: Circuit health & CIR utilization / sizing classification.
$cUp = NautobotDataService::evaluateCircuitUtilization(1_000_000, 420_000_000.0, 100_000_000.0, true);
$cCong = NautobotDataService::evaluateCircuitUtilization(200_000, 188_000_000.0, 50_000_000.0, true);
$cOver = NautobotDataService::evaluateCircuitUtilization(1_000_000, 50_000_000.0, 10_000_000.0, true);
$cDown = NautobotDataService::evaluateCircuitUtilization(1_000_000, 0.0, 0.0, false);
ok($cUp['health'] === 'Up' && $cUp['utilization_pct'] === 42
    && $cCong['health'] === 'Congested' && $cCong['utilization_pct'] === 94
    && str_contains($cOver['sizing'], 'Oversized')
    && $cDown['health'] === 'Down',
    'NautobotDataService::evaluateCircuitUtilization classifies Up, Congested, Oversized, and Down circuits');

// 3.8: Device & Fleet Redundancy / SPOF detection.
$devSpof = NautobotDataService::evaluateDeviceResilience(
    [['remote' => 'core-sw01 : 1/1/1'], ['remote' => 'core-sw01 : 1/1/2']],
    [['peer' => 'pdu-01 : Outlet 1'], ['peer' => 'pdu-01 : Outlet 2']],
    (object) ['device_id' => 1, 'hostname' => 'access-sw01']
);
$fleetSpof = NautobotDataService::buildFleetResilienceAudit(
    [
        ['location' => 'Mexico', 'cid' => 'ISP-MX-1', 'provider' => 'Provider C', 'redundant' => false, 'site_circuit_count' => 1, 'url' => ''],
        ['location' => 'Romania', 'cid' => 'ISP-RO-1', 'provider' => 'Provider A', 'redundant' => true, 'site_circuit_count' => 2, 'url' => ''],
    ],
    []
);
ok(count($devSpof) === 2
    && count($fleetSpof['findings']) === 1
    && $fleetSpof['findings'][0]['target'] === 'Mexico',
    'NautobotDataService detects single-PDU, single-uplink, and single-WAN SPOFs');

// 3.9: Device 360° context-aware deep links (auto-detected plugins + ServiceNow/AI templates).
$GLOBALS['nb_cfg']['nautobot.servicenow_url'] = 'https://snow.example.com/ci?name={hostname}';
$GLOBALS['nb_cfg']['nautobot.ai_url'] = '/plugin/ai?device={device_id}';
SettingsStore::clearMemo();
$d360 = NautobotDataService::buildDevice360Links(
    (object) ['device_id' => 7, 'hostname' => 'switch0-7.bocsig', 'ip' => '10.0.0.7', 'serial' => 'SN7'],
    ['id' => 'uuid-7', 'ui_url' => 'https://nb.local/dcim/devices/uuid-7/'],
    ['overview', 'showconfig', 'graylog', 'akvorado', 'ssh', 'automation', 'latency']
);
$d360Labels = array_column($d360, 'label');
ok(in_array('LibreNMS', $d360Labels, true)
    && in_array('Nautobot', $d360Labels, true)
    && in_array('Oxidized', $d360Labels, true)
    && in_array('Graylog', $d360Labels, true)
    && in_array('Akvorado', $d360Labels, true)
    && in_array('WebSSH', $d360Labels, true)
    && in_array('Semaphore', $d360Labels, true)
    && in_array('MTR / Latency', $d360Labels, true)
    && in_array('ServiceNow', $d360Labels, true)
    && in_array('LibreNMS AI', $d360Labels, true),
    'NautobotDataService::buildDevice360Links builds context-aware links for all installed plugins & external tools');
$GLOBALS['nb_cfg']['nautobot.servicenow_url'] = '';
$GLOBALS['nb_cfg']['nautobot.ai_url'] = '';
SettingsStore::clearMemo();

// 4.1: Golden Config compliance categories & daily trend snapshots.
require_once __DIR__.'/../src/Services/ComplianceTrendStore.php';
ok(\LibreNMS\Plugins\Nautobot\Services\ComplianceTrendStore::classifyCategory('Alcatel AOS 8 - NTP Configuration') === 'NTP'
    && \LibreNMS\Plugins\Nautobot\Services\ComplianceTrendStore::classifyCategory('SNMPv3 Hardening') === 'SNMPv3'
    && \LibreNMS\Plugins\Nautobot\Services\ComplianceTrendStore::classifyCategory('RADIUS and TACACS+ Servers') === 'RADIUS / TACACS+'
    && \LibreNMS\Plugins\Nautobot\Services\ComplianceTrendStore::classifyCategory('802.1X Port Security') === '802.1X'
    && \LibreNMS\Plugins\Nautobot\Services\ComplianceTrendStore::classifyCategory('Spanning Tree BPDU Guard') === 'Spanning Tree',
    'ComplianceTrendStore::classifyCategory maps Golden Config rules into security/ops categories');

$catSum = \LibreNMS\Plugins\Nautobot\Services\ComplianceTrendStore::summarizeByCategory([
    ['rule' => ['feature' => ['name' => 'NTP Configuration']], 'compliance' => false],
    ['rule' => ['feature' => ['name' => 'NTP Servers']], 'compliance' => true],
    ['rule' => ['feature' => ['name' => 'SSH Hardening']], 'compliance' => true],
]);
$trend = \LibreNMS\Plugins\Nautobot\Services\ComplianceTrendStore::mergeSnapshot([['date' => '2026-12-01', 'pct' => 70]], 85, '2026-12-08');
ok(count($catSum) === 2 && $catSum[0]['category'] === 'NTP' && $catSum[0]['pct'] === 50 && count($trend) === 2 && $trend[1]['pct'] === 85,
    'ComplianceTrendStore computes per-category compliance % and merges daily trend snapshots');

// 4.2: Firmware upgrade campaign planner (unapproved detection, target preferred version, maintenance flag).
$fwCamp = NautobotDataService::buildFirmwareCampaign(
    [
        ['id' => 'd1', 'name' => 'sw-ro-1', 'status' => ['name' => 'Active'], 'location' => ['id' => 'l1', 'name' => 'Bocsig'], 'device_type' => ['id' => 'dt1', 'model' => 'OS6860N', 'manufacturer' => ['name' => 'ALE']], 'platform' => ['name' => 'AOS8'], 'software_version' => ['id' => 'sv-89', 'version' => '8.9.100.R01']],
        ['id' => 'd2', 'name' => 'sw-de-1', 'status' => ['name' => 'Maintenance'], 'location' => ['id' => 'l2', 'name' => 'Munich'], 'device_type' => ['id' => 'dt1', 'model' => 'OS6860N', 'manufacturer' => ['name' => 'ALE']], 'platform' => ['name' => 'AOS8'], 'software_version' => ['id' => 'sv-810', 'version' => '8.10.93.R03']],
    ],
    [
        ['preferred' => true, 'software' => ['id' => 'sv-810', 'version' => '8.10.93.R03', 'platform' => ['name' => 'AOS8']], 'device_types' => [['id' => 'dt1']]],
    ],
    [['name' => 'CVE-2026-0001', 'affected_softwares' => [['id' => 'sv-89', 'version' => '8.9.100.R01']]]],
    ['l1' => ['country' => 'Romania'], 'l2' => ['country' => 'Germany']],
    'https://nb.local'
);
ok(count($fwCamp) === 2
    && $fwCamp[0]['name'] === 'sw-ro-1' && $fwCamp[0]['approved'] === false && $fwCamp[0]['target_fw'] === '8.10.93.R03' && $fwCamp[0]['cve_count'] === 1 && $fwCamp[0]['in_maintenance'] === false
    && $fwCamp[1]['name'] === 'sw-de-1' && $fwCamp[1]['approved'] === true && $fwCamp[1]['in_maintenance'] === true,
    'NautobotDataService::buildFirmwareCampaign identifies unapproved devices, preferred target FW, CVEs, and maintenance sites');

// 4.3: Risk-based CVE exposure prioritization (internet-facing Production Firewall >> isolated Lab Switch).
$fwRisk = NautobotDataService::scoreCveRisk(8.5, true, 'Firewall', 'OT', 'Production', true);
$labRisk = NautobotDataService::scoreCveRisk(8.5, false, 'Switch', 'IT', 'Laboratory', false);
ok($fwRisk['priority'] === 'P0 Critical' && $fwRisk['score'] >= 90 && $labRisk['score'] < $fwRisk['score'] && $labRisk['priority'] === 'P3 Low',
    'NautobotDataService::scoreCveRisk prioritizes internet-facing OT/Prod Firewalls over isolated Lab devices');

// 5: Alert integration with Nautobot (rich context payload + Markdown/text formatting).
$alertCtx = NautobotDataService::formatAlertContext([
    'found' => true,
    'device' => [
        'name' => 'core-sw01',
        'location' => 'Arad – Production',
        'rack' => 'Rack 03',
        'position' => 22,
        'role' => 'Core switch',
        'status' => 'Active',
        'url' => 'https://nb.local/dcim/devices/u1/',
    ],
    'golden_config' => ['available' => true, 'compliance' => [['compliance' => true]]],
    'lifecycle' => ['contracts' => [['expired' => false, 'days_left' => 200]]],
    'contacts' => [['name' => 'NetOps Romania', 'email' => 'netops@example.com']],
], 24);
ok($alertCtx['found'] === true
    && $alertCtx['location'] === 'Arad – Production'
    && $alertCtx['rack'] === 'Rack 03 / U22'
    && $alertCtx['role'] === 'Core switch'
    && $alertCtx['maintenance'] === 'None'
    && $alertCtx['golden_config'] === 'Compliant'
    && $alertCtx['support_contract'] === 'Valid'
    && $alertCtx['dependent_devices'] === 24
    && str_contains($alertCtx['markdown'], 'Rack 03 / U22')
    && str_contains($alertCtx['text'], 'Dependent devices: 24'),
    'NautobotDataService::formatAlertContext builds enriched alert context for templates, Teams, Email, ServiceNow & AI');

// 6: Security — separate Read/Write API tokens, custom CA bundle, granular Spatie RBAC, WriteAuditStore.
$tmpCa = sys_get_temp_dir().'/nb-test-ca-'.getmypid().'.pem';
file_put_contents($tmpCa, "-----BEGIN CERTIFICATE-----\nTEST\n-----END CERTIFICATE-----\n");
$cSplit = new NautobotClient('https://nb.local', 'read-tok', true, 8, 4, 'write-tok', $tmpCa);
$cFallback = new NautobotClient('https://nb.local', 'read-tok', false, 8, 4, '', $tmpCa);
ok($cSplit->hasDedicatedWriteToken() === true
    && $cSplit->writeToken() === 'write-tok'
    && $cSplit->effectiveVerifyOption() === $tmpCa
    && $cFallback->hasDedicatedWriteToken() === false
    && $cFallback->writeToken() === 'read-tok'
    && $cFallback->effectiveVerifyOption() === false,
    'NautobotClient supports separate Read/Write tokens and custom internal CA bundle');
@unlink($tmpCa);

$GLOBALS['nb_cfg']['nautobot.enable_write_actions'] = true;
$GLOBALS['nb_cfg']['nautobot.write_cables'] = true;
$GLOBALS['nb_cfg']['nautobot.write_device_rack'] = true;
SettingsStore::clearMemo();
$viewer = new class {
    public int $level = 1;
    public function can(string $p): bool { return false; }
};
$cableEng = new class {
    public int $level = 1;
    public function can(string $p): bool { return in_array($p, ['nautobot.write.cables', 'nautobot.jobs'], true); }
};
$globalAdmin = new class {
    public int $level = 10;
    public function can(string $p): bool { return $p === 'admin'; }
};
ok(! SettingsStore::canWrite($viewer, 'cables')
    && ! SettingsStore::canRunJobs($viewer)
    && SettingsStore::canWrite($cableEng, 'cables')
    && ! SettingsStore::canWrite($cableEng, 'device_rack')
    && SettingsStore::canRunJobs($cableEng)
    && SettingsStore::canWrite($globalAdmin, 'device_rack')
    && SettingsStore::canRunJobs($globalAdmin),
    'SettingsStore enforces granular Spatie write/job permissions while keeping viewers read-only');
$GLOBALS['nb_cfg']['nautobot.enable_write_actions'] = false;
SettingsStore::clearMemo();

require_once __DIR__.'/../src/Services/WriteAuditStore.php';
$tmpAudit = sys_get_temp_dir().'/nb-test-audit-'.getmypid().'.jsonl';
@unlink($tmpAudit);
$audUser = (object) ['user_id' => 9, 'username' => 'alice'];
\LibreNMS\Plugins\Nautobot\Services\WriteAuditStore::record($audUser, 42, 'core-sw01', 'rma_update', 'uuid-42', ['serial' => 'OLD'], ['serial' => 'NEW', 'api_token' => 'SECRET'], true, 'Updated', $tmpAudit);
$audRows = \LibreNMS\Plugins\Nautobot\Services\WriteAuditStore::recentForDevice(42, 10, $tmpAudit);
ok(count($audRows) === 1
    && $audRows[0]['username'] === 'alice'
    && $audRows[0]['action'] === 'rma_update'
    && ($audRows[0]['after']['serial'] ?? '') === 'NEW'
    && ($audRows[0]['after']['api_token'] ?? '') === '[hidden]'
    && ! str_contains((string) json_encode($audRows[0]), 'SECRET'),
    'WriteAuditStore records user identity, before/after values, masks secrets as [hidden], and retrieves per-device history');
@unlink($tmpAudit);

// 7: Safe maintenance & status suppression ownership + concurrency lock.
require_once __DIR__.'/../src/Services/SuppressionStateStore.php';
$tmpSup = sys_get_temp_dir().'/nb-test-sup-'.getmypid().'.json';
@unlink($tmpSup);
// 7a: Manually muted device (never tracked) must NEVER be unmuted.
$manualEval = \LibreNMS\Plugins\Nautobot\Services\SuppressionStateStore::clearReason(101, \LibreNMS\Plugins\Nautobot\Services\SuppressionStateStore::REASON_STATUS, $tmpSup);
ok($manualEval['was_owned'] === false && $manualEval['should_unmute'] === false,
    'SuppressionStateStore never unmutes a manually muted device not owned by the plugin');
// 7b: Pre-existing manual mute stays protected even if plugin later observes Maintenance status.
\LibreNMS\Plugins\Nautobot\Services\SuppressionStateStore::recordMute(102, \LibreNMS\Plugins\Nautobot\Services\SuppressionStateStore::REASON_STATUS, true, ['status' => 'Maintenance'], $tmpSup);
$preManualClear = \LibreNMS\Plugins\Nautobot\Services\SuppressionStateStore::clearReason(102, \LibreNMS\Plugins\Nautobot\Services\SuppressionStateStore::REASON_STATUS, $tmpSup);
ok($preManualClear['manual_preexisting'] === true && $preManualClear['should_unmute'] === false,
    'SuppressionStateStore preserves pre-existing manual mutes even after Nautobot status clears');
// 7c: Multi-reason suppression — clearing maintenance does NOT unmute while status reason remains; clearing last reason DOES unmute.
\LibreNMS\Plugins\Nautobot\Services\SuppressionStateStore::recordMute(103, \LibreNMS\Plugins\Nautobot\Services\SuppressionStateStore::REASON_STATUS, false, ['status' => 'Decommissioning'], $tmpSup);
\LibreNMS\Plugins\Nautobot\Services\SuppressionStateStore::recordMute(103, \LibreNMS\Plugins\Nautobot\Services\SuppressionStateStore::REASON_MAINTENANCE, true, [], $tmpSup);
$c1 = \LibreNMS\Plugins\Nautobot\Services\SuppressionStateStore::clearReason(103, \LibreNMS\Plugins\Nautobot\Services\SuppressionStateStore::REASON_MAINTENANCE, $tmpSup);
$c2 = \LibreNMS\Plugins\Nautobot\Services\SuppressionStateStore::clearReason(103, \LibreNMS\Plugins\Nautobot\Services\SuppressionStateStore::REASON_STATUS, $tmpSup);
ok($c1['should_unmute'] === false && $c1['remaining_reasons'] === ['nautobot_status']
    && $c2['should_unmute'] === true && $c2['remaining_reasons'] === [],
    'SuppressionStateStore keeps alerts muted until all owned suppression reasons clear');
// 7d: Concurrency lock prevents overlapping sync runs.
$lockDir = sys_get_temp_dir().'/nb-test-lock-'.getmypid();
$l1 = \LibreNMS\Plugins\Nautobot\Services\SuppressionStateStore::acquireLock('sync-test', $lockDir);
$l1Ok = is_resource($l1);
$l2 = \LibreNMS\Plugins\Nautobot\Services\SuppressionStateStore::acquireLock('sync-test', $lockDir);
\LibreNMS\Plugins\Nautobot\Services\SuppressionStateStore::releaseLock($l1);
$l3 = \LibreNMS\Plugins\Nautobot\Services\SuppressionStateStore::acquireLock('sync-test', $lockDir);
$l3Ok = is_resource($l3);
\LibreNMS\Plugins\Nautobot\Services\SuppressionStateStore::releaseLock($l3);
ok($l1Ok && $l2 === null && $l3Ok,
    'SuppressionStateStore concurrency lock blocks overlapping sync jobs and releases cleanly');
@unlink($tmpSup);
@unlink($lockDir.'/sync-test.lock');
@rmdir($lockDir);

// 8: Performance & Scalability — ApiMetricsStore, NautobotWebhookController HMAC-SHA512, and Optical Power matching.
require_once __DIR__.'/../src/Services/ApiMetricsStore.php';
$tmpMet = sys_get_temp_dir().'/nb-test-metrics-'.getmypid().'.json';
@unlink($tmpMet);
\LibreNMS\Plugins\Nautobot\Services\ApiMetricsStore::recordRequest(120, true, 200, $tmpMet);
\LibreNMS\Plugins\Nautobot\Services\ApiMetricsStore::recordRequest(380, false, 502, $tmpMet);
\LibreNMS\Plugins\Nautobot\Services\ApiMetricsStore::recordCache(true, $tmpMet);
\LibreNMS\Plugins\Nautobot\Services\ApiMetricsStore::recordCache(true, $tmpMet);
\LibreNMS\Plugins\Nautobot\Services\ApiMetricsStore::recordCache(false, $tmpMet);
\LibreNMS\Plugins\Nautobot\Services\ApiMetricsStore::recordSync('fleet_cache', 150, true, $tmpMet);
$mSum = \LibreNMS\Plugins\Nautobot\Services\ApiMetricsStore::summary($tmpMet);
ok($mSum['avg_latency_ms'] === 250
    && $mSum['rpm'] === 2
    && $mSum['error_count'] === 1
    && $mSum['cache_hits'] === 2
    && $mSum['cache_misses'] === 1
    && $mSum['cache_hit_rate_pct'] === 66.7
    && $mSum['last_sync_processed'] === 150,
    'ApiMetricsStore tracks latency, RPM, error count, cache hit rate, and last sync');
@unlink($tmpMet);

require_once __DIR__.'/../src/Http/Controllers/NautobotWebhookController.php';
$whBody = '{"event":"updated","model":"cable","data":{"termination_a":{"device":{"name":"core-sw01"}},"termination_b":{"device":{"name":"edge-fw01"}}}}';
$whSig = hash_hmac('sha512', $whBody, 'top-secret');
$whNames = \LibreNMS\Plugins\Nautobot\Http\Controllers\NautobotWebhookController::extractDeviceNames(json_decode($whBody, true));
ok(\LibreNMS\Plugins\Nautobot\Http\Controllers\NautobotWebhookController::verifySignature($whBody, $whSig, 'top-secret') === true
    && \LibreNMS\Plugins\Nautobot\Http\Controllers\NautobotWebhookController::verifySignature($whBody, 'bad-sig', 'top-secret') === false
    && $whNames === ['core-sw01', 'edge-fw01'],
    'NautobotWebhookController verifies HMAC-SHA512 signatures and extracts affected device names');

$opt = NautobotDataService::matchOpticalSensorsToPort('TenGigabitEthernet1/1/1', [
    ['descr' => 'Te1/1/1 Transceiver Tx Power', 'current' => -2.14, 'low_limit' => -15.0, 'low_warn' => -10.0],
    ['descr' => 'Te1/1/1 Transceiver Rx Power', 'current' => -19.5, 'low_limit' => -25.0, 'low_warn' => -18.0],
]);
ok($opt !== null && $opt['tx'] === -2.1 && $opt['rx'] === -19.5 && $opt['status'] === 'warn' && str_contains($opt['label'], 'TX -2.1 / RX -19.5 dBm'),
    'NautobotDataService::matchOpticalSensorsToPort maps LibreNMS TX/RX dBm sensors to fiber cables with health status');

// 9b: End-to-end Fiber Link Optical Diagnostics & Attenuation (dB).
$fiberDiag = NautobotDataService::computeFiberDiagnostics(
    ['tx' => -2.1, 'rx' => -3.8, 'status' => 'ok', 'label' => 'TX -2.1 / RX -3.8 dBm'],
    ['tx' => -1.9, 'rx' => -4.2, 'status' => 'ok', 'label' => 'TX -1.9 / RX -4.2 dBm'],
    ['device' => 'Core-SW01', 'port' => '1/1/49', 'temp_c' => 38.5, 'crc_errors' => 0],
    ['device' => 'Access-SW02', 'port' => '1/1/51', 'temp_c' => 41.2, 'crc_errors' => 2]
);
ok($fiberDiag !== null
    && $fiberDiag['status'] === 'operational'
    && $fiberDiag['loss_a_to_b_db'] === 2.1
    && $fiberDiag['loss_b_to_a_db'] === 1.9
    && $fiberDiag['far']['crc_errors'] === 2,
    'NautobotDataService::computeFiberDiagnostics computes A->B and B->A fiber attenuation in dB');

// 10: Read-only AI & MCP tool manifest (all 12 tools read-only).
require_once __DIR__.'/../src/Http/Controllers/NautobotMcpController.php';
$mcpTools = \LibreNMS\Plugins\Nautobot\Http\Controllers\NautobotMcpController::toolManifest();
$mcpNames = array_column($mcpTools, 'name');
$allReadOnly = count(array_filter($mcpTools, static fn (array $t): bool => ! empty($t['read_only']))) === count($mcpTools);
ok(count($mcpTools) === 12
    && $allReadOnly
    && in_array('get_device_context', $mcpNames, true)
    && in_array('get_cable_trace', $mcpNames, true)
    && in_array('get_site_documentation_score', $mcpNames, true),
    'NautobotMcpController exposes all 12 strictly read-only MCP tools');

// 11a: Nautobot v2 / v3 version-specific adapters.
require_once __DIR__.'/../src/Adapters/NautobotAdapterInterface.php';
require_once __DIR__.'/../src/Adapters/NautobotV2Adapter.php';
require_once __DIR__.'/../src/Adapters/NautobotV3Adapter.php';
$v2 = \LibreNMS\Plugins\Nautobot\Adapters\NautobotV3Adapter::forVersion('2.4.7');
$v3 = \LibreNMS\Plugins\Nautobot\Adapters\NautobotV3Adapter::forVersion('3.2.11');
ok($v2->majorVersion() === 2 && ! $v2->supportsStructuredBreakout() && $v2->ipLookupSpec('10.0.0.1')['endpoint'] === '/api/dcim/devices/'
    && $v3->majorVersion() === 3 && $v3->supportsStructuredBreakout() && $v3->ipLookupSpec('10.0.0.1')['endpoint'] === '/api/ipam/ip-addresses/'
    && $v3->cableTerminationPatch('b', 2, 'dcim.interface', 'uuid-2') === ['terminations' => ['b2' => ['object_type' => 'dcim.interface', 'id' => 'uuid-2']]]
    && $v3->cableTerminationPatch('b', 2, 'dcim.interface', null) === ['terminations' => ['b2' => null]],
    'NautobotV2Adapter & NautobotV3Adapter encapsulate version-specific REST API differences cleanly');

// 11b: Scale & Performance benchmark with 10,000 simulated devices (< 3.0s).
$nb10k = [];
$lnms10k = [];
for ($i = 1; $i <= 10000; $i++) {
    $h = 'sw-site'.($i % 50).'-'.$i;
    $nb10k[] = [
        'id' => 'nb-'.$i,
        'name' => $h,
        'status' => ['name' => 'Active'],
        'serial' => 'SN'.$i,
        'primary_ip4' => ['address' => '10.'.(($i >> 8) & 255).'.'.($i & 255).'.1/24'],
        'location' => ['name' => 'Site-'.($i % 50)],
        'role' => ['name' => 'Switch'],
        'rack' => ['name' => 'R1'],
        'device_type' => ['model' => 'OS6860', 'manufacturer' => ['name' => 'ALE']],
    ];
    $lnms10k[] = (object) [
        'device_id' => $i,
        'hostname' => $h,
        'sysName' => $h,
        'ip' => '10.'.(($i >> 8) & 255).'.'.($i & 255).'.1',
        'serial' => 'SN'.$i,
        'status' => 1,
        'os' => 'aos8',
        'version' => '8.10',
        'hardware' => 'OS6860',
        'last_polled' => gmdate('Y-m-d H:i:s'),
    ];
}
$tPerf = microtime(true);
$audit10k = NautobotDataService::buildFleetAudit($nb10k, $lnms10k, 'https://nb.local');
$perfSec = microtime(true) - $tPerf;
ok($audit10k['matchedCount'] === 10000
    && count($audit10k['siteScores']) === 50
    && $perfSec < 3.0,
    sprintf('NautobotDataService::buildFleetAudit reconciles 10,000 simulated devices in %.2fs', $perfSec));

// 7. Blade UI structural checks.
$devBlade = (string) file_get_contents(__DIR__.'/../resources/views/device/tabs/nautobot.blade.php');
$ovBlade = (string) file_get_contents(__DIR__.'/../resources/views/overview/index.blade.php');
$portBlade = (string) file_get_contents(__DIR__.'/../resources/views/hooks/port-cable.blade.php');
$settingsBlade = (string) file_get_contents(__DIR__.'/../resources/views/settings/index.blade.php');
ok(str_contains($devBlade, 'Golden Config Compliance') && str_contains($devBlade, 'Device Lifecycle')
    && str_contains($devBlade, 'WAN / ISP Circuits') && str_contains($devBlade, 'Cables &amp; Patch Panel Traces')
    && str_contains($devBlade, 'Responsible &amp; Contacts') && str_contains($devBlade, 'Rack Elevation &amp; Photos')
    && str_contains($devBlade, 'POWER / PDU:') && str_contains($devBlade, 'data-nb-run-job')
    && str_contains($devBlade, 'data-nb-trace') && str_contains($devBlade, 'nb-export-csv')
    && str_contains($devBlade, 'nb-export-png') && str_contains($devBlade, 'nb-export-pdf')
    && str_contains($ovBlade, 'Nautobot fleet overview')
    && str_contains($ovBlade, 'Sync &amp; Drift Audit') && str_contains($ovBlade, 'Export CSV')
    && str_contains($ovBlade, 'data-nb-add-device')
    && str_contains($portBlade, 'data-nautobot-port-cable') && str_contains($portBlade, 'Lane Mapping')
    && str_contains($portBlade, 'Port Intent vs. Live Drift') && str_contains($portBlade, '<svg')
    && str_contains($settingsBlade, 'data-nautobot-settings') && str_contains($settingsBlade, 'Test Connection'),
    'Device tab, Port Cable tab, Fleet Overview, and Settings Blade templates contain all v0.4.0 sections');

$devScripts = (string) file_get_contents(__DIR__.'/../resources/views/device/tabs/partials/_scripts.blade.php');
ok(str_contains($devScripts, 'data.optical_diagnostics') && ! str_contains($devScripts, 'json.optical_diagnostics'),
    'Device tab trace handler references data.optical_diagnostics (not undefined json)');

// 12a: Regression test — Deleted pinned Nautobot object must NEVER fall back to another device with the same hostname.
$deletedUuid = '11111111-2222-3333-4444-555555555555';
$replacementUuid = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';
$mockBrokenClient = new class($deletedUuid, $replacementUuid) extends NautobotClient {
    public function __construct(private string $delId, private string $repId) {
        parent::__construct('https://nb.local', 'tok', true, 8);
    }
    public function get(string $path, array $query = []): array {
        if (str_contains($path, $this->delId)) {
            return ['ok' => false, 'status' => 404, 'data' => ['detail' => 'Not found.'], 'error' => 'Nautobot HTTP 404'];
        }
        if ($path === '/api/dcim/devices/' && ($query['name'] ?? '') === 'core-sw01') {
            return [
                'ok' => true,
                'status' => 200,
                'data' => [
                    'count' => 1,
                    'results' => [[
                        'id' => $this->repId,
                        'name' => 'core-sw01',
                        'serial' => 'NEW-SERIAL-B',
                        'status' => ['name' => 'Active'],
                        'role' => ['name' => 'Switch'],
                        'location' => ['name' => 'Bocsig'],
                    ]],
                ],
                'error' => null,
            ];
        }

        return ['ok' => true, 'status' => 200, 'data' => ['count' => 0, 'results' => []], 'error' => null];
    }
};
$brokenMatcher = new DeviceMatcher($mockBrokenClient);
$brokenRes = $brokenMatcher->find((object) ['device_id' => 77, 'hostname' => 'core-sw01', 'sysName' => 'core-sw01', 'serial' => 'NEW-SERIAL-B'], $deletedUuid);
ok($brokenRes['device'] === null
    && $brokenRes['write_safe'] === false
    && $brokenRes['broken_binding'] === true
    && $brokenRes['binding_state'] === 'broken_binding'
    && $brokenRes['broken_uuid'] === $deletedUuid
    && count($brokenRes['candidates']) === 1
    && $brokenRes['candidates'][0]['id'] === $replacementUuid,
    'DeviceMatcher::find blocks fallback on deleted pinned UUID (HTTP 404) and surfaces unconfirmed replacement candidate');

// 12b: Virtual Chassis member-level serial reconciliation & hardware replacement integration.
$vcRec = NautobotDataService::reconcileVirtualChassisSerials(
    [
        ['vc_position' => 1, 'name' => 'sw-stack-1', 'serial' => 'ABC123', 'ui_url' => ''],
        ['vc_position' => 2, 'name' => 'sw-stack-2', 'serial' => 'DEF456', 'ui_url' => ''],
        ['vc_position' => 3, 'name' => 'sw-stack-3', 'serial' => 'GHI789', 'ui_url' => ''],
        ['vc_position' => 4, 'name' => 'sw-stack-4', 'serial' => 'JKL120', 'ui_url' => ''],
    ],
    [1 => 'ABC123', 2 => 'DEF456', 3 => 'XYZ987']
);
$vcRma = NautobotDataService::detectHardwareReplacement(
    ['model' => 'OmniSwitch 6860', 'serial' => 'ABC123'],
    (object) ['hardware' => 'OmniSwitch 6860', 'serial' => 'ABC123'],
    [],
    $vcRec
);
ok($vcRec['has_drift'] === true
    && $vcRec['replacement_count'] === 1
    && $vcRec['unavailable_count'] === 1
    && $vcRec['members'][0]['status_label'] === 'Matched'
    && $vcRec['members'][1]['status_label'] === 'Matched'
    && $vcRec['members'][2]['status_label'] === 'Replacement suspected'
    && $vcRec['members'][3]['status_label'] === 'Member unavailable'
    && $vcRma !== null
    && count($vcRma['reasons']) === 2,
    'NautobotDataService::reconcileVirtualChassisSerials reconciles per-member stack serials and feeds RMA detection');

// 12c: Cable documentation confidence (distinguishes discovered LLDP/CDP adjacency vs physically verified cabling).
$cLldp = NautobotDataService::classifyCableConfidence(['cable_label' => '[LLDP Observed] sw1 1/1/1 <-> sw2 1/1/1', 'cable_status' => 'Planned']);
$cPlan = NautobotDataService::classifyCableConfidence(['cable_label' => 'PATCH-A-12', 'cable_status' => 'Planned']);
$cVer = NautobotDataService::classifyCableConfidence(['cable_label' => 'SW 1/1/5 -> PP-01 FP-1', 'cable_status' => 'Connected']);
ok($cLldp['level'] === 'discovered_adjacency' && $cLldp['label'] === 'Logical Adjacency'
    && $cPlan['level'] === 'planned_unverified'
    && $cVer['level'] === 'physically_verified' && $cVer['label'] === 'Physically Verified',
    'NautobotDataService::classifyCableConfidence distinguishes discovered LLDP/CDP adjacency from physically verified cabling');

// 12d: Guided Hardware Replacement workflow note preserves all 9 audit fields.
$rmaNote = NautobotDataService::buildHardwareReplacementNote([
    'action' => 'approve',
    'old_serial' => 'OLD123',
    'new_serial' => 'NEW456',
    'old_model' => 'OS6860-P24',
    'new_model' => 'OS6860N-P24M',
    'replacement_date' => '2026-12-12',
    'rma_number' => 'RMA-2026-0412',
    'change_ref' => 'CHG0012345',
    'rack_position' => 'R01 / U20 (Front)',
    'cable_count' => 8,
    'interface_changes' => 'Uplink 1/1/49 -> 1/1/50',
]);
ok(str_contains($rmaNote, 'Old serial: OLD123')
    && str_contains($rmaNote, 'New serial: NEW456')
    && str_contains($rmaNote, 'Replacement date: 2026-12-12')
    && str_contains($rmaNote, 'RMA number: RMA-2026-0412')
    && str_contains($rmaNote, 'Change reference: CHG0012345')
    && str_contains($rmaNote, 'Previous hardware: OS6860-P24')
    && str_contains($rmaNote, 'Preserved rack position: R01 / U20 (Front)')
    && str_contains($rmaNote, 'Existing cable relationships preserved: 8')
    && str_contains($rmaNote, 'Interface mapping changes: Uplink 1/1/49 -> 1/1/50'),
    'NautobotDataService::buildHardwareReplacementNote preserves all 9 RMA/replacement history fields');

// 13a: Configurable Configuration Ownership Matrix (default + custom override).
$GLOBALS['nb_cfg']['nautobot.ownership_matrix'] = '{"operational_status":"LibreNMS (Polled)","execution_status":"AWX"}';
SettingsStore::clearMemo();
$ownMat = SettingsStore::ownershipMatrix();
$ownMap = [];
foreach ($ownMat as $row) { $ownMap[$row['key']] = $row['owner']; }
ok(count($ownMat) === 10
    && $ownMap['device_role'] === 'Nautobot'
    && $ownMap['configuration_history'] === 'Oxidized'
    && $ownMap['operational_status'] === 'LibreNMS (Polled)'
    && $ownMap['execution_status'] === 'AWX',
    'SettingsStore::ownershipMatrix provides 10-attribute default ownership matrix with configurable overrides');
$GLOBALS['nb_cfg']['nautobot.ownership_matrix'] = '';
SettingsStore::clearMemo();

// 13b: Weighted 7-category Documentation Completeness Score, monthly progress & expiring exceptions.
require_once __DIR__.'/../src/Services/DocumentationScoreStore.php';
$wScore = \LibreNMS\Plugins\Nautobot\Services\DocumentationScoreStore::computeWeightedScore([
    'device_identity' => 98,
    'rack_placement' => 86,
    'cable_documentation' => 61,
    'device_ownership' => 90,
    'lifecycle' => 78,
    'management_addressing' => 100,
    'compliance_information' => 82,
]);
// 98*.2 + 86*.15 + 61*.25 + 90*.1 + 78*.1 + 100*.1 + 82*.1 = 19.6+12.9+15.25+9+7.8+10+8.2 = 82.75 -> 83
$tmpDoc = sys_get_temp_dir().'/nb-test-docscore-'.getmypid().'.json';
@unlink($tmpDoc);
$mProg = \LibreNMS\Plugins\Nautobot\Services\DocumentationScoreStore::recordMonthlyProgress($wScore['overall'], '2026-12', $tmpDoc);
$ex1 = \LibreNMS\Plugins\Nautobot\Services\DocumentationScoreStore::addException(['target' => 'lab-sw01', 'category' => 'Rack placement', 'reason' => 'Bench test', 'owner' => 'alice', 'expires_at' => '2026-12-25'], $tmpDoc);
$ex2 = \LibreNMS\Plugins\Nautobot\Services\DocumentationScoreStore::addException(['target' => 'old-sw02', 'category' => 'Lifecycle', 'reason' => 'Decomm soon', 'owner' => 'bob', 'expires_at' => '2026-11-01'], $tmpDoc);
$exList = \LibreNMS\Plugins\Nautobot\Services\DocumentationScoreStore::listExceptions('2026-12-12', $tmpDoc);
ok($wScore['overall'] === 83
    && count($wScore['categories']) === 7
    && count($mProg) === 1 && $mProg[0]['score'] === 83
    && $exList['expiring_count'] === 1
    && $exList['expired_count'] === 1
    && \LibreNMS\Plugins\Nautobot\Services\DocumentationScoreStore::removeException($ex1['id'], $tmpDoc) === true,
    'DocumentationScoreStore computes weighted 7-category score, tracks monthly progress, and classifies expiring/expired exceptions');
@unlink($tmpDoc);

// 14: Centralized Bulk Reconciliation Work Queue (regional breakdown, confidence levels, expiring exceptions).
$qRes = NautobotDataService::buildReconciliationQueue([
    'driftDevices' => [
        [
            'hostname' => 'sw-ro-1',
            'nautobot_name' => 'sw-ro-1',
            'ui_url' => 'https://nb.local/dcim/devices/1/',
            'location' => 'Bocsig',
            'region' => 'EMEA',
            'responsible' => 'Alice',
            'issue_types' => ['serial_missing_in_nautobot', 'software_version_mismatch'],
            'drifts' => [
                ['field' => 'Serial Number', 'category' => 'serial_missing_in_nautobot', 'nautobot' => 'Missing in Nautobot', 'librenms' => 'SN-999', 'severity' => 'warning'],
                ['field' => 'Software Version', 'category' => 'software_version_mismatch', 'nautobot' => '8.10.90', 'librenms' => '8.10.93', 'severity' => 'info'],
            ],
            'device_id' => 1,
        ],
    ],
    'monitoringGaps' => [
        ['name' => 'sw-de-2', 'location' => 'Munich', 'region' => 'EMEA', 'responsible' => 'Bob', 'primary_ip' => '10.1.1.2', 'ui_url' => 'https://nb.local/d/2'],
    ],
    'shadowDevices' => [
        ['hostname' => 'unknown-01', 'os' => 'iosxe', 'device_id' => 9],
    ],
    'ambiguousDevices' => [
        ['hostname' => 'core-sw01', 'candidate_count' => 2, 'locations' => 'SiteA, SiteB', 'device_id' => 10],
    ],
    'missingRackDevices' => [
        ['id' => 'uuid-rack-1', 'name' => 'sw-ro-unracked', 'location' => 'Bocsig', 'region' => 'EMEA', 'responsible' => 'Alice', 'ui_url' => 'https://nb.local/d/r1'],
    ],
    'siteScores' => [
        ['site' => 'Bocsig', 'region' => 'EMEA', 'responsible' => 'Alice', 'device_count' => 10, 'rack_pct' => 80, 'ip_pct' => 100],
    ],
    'docAssessment' => [
        'exceptions' => ['all' => [['target' => 'lab-sw1', 'category' => 'Rack', 'owner' => 'Alice', 'status' => 'expiring', 'expires_at' => '2026-12-20']]],
    ],
]);
$qByKey = [];
foreach ($qRes['batches'] as $qb) {
    $qByKey[$qb['key']] = $qb;
}
$qKeys = array_keys($qByKey);
ok(in_array('serial_missing_in_nautobot', $qKeys, true)
    && in_array('software_version_mismatch', $qKeys, true)
    && in_array('monitoring_gap', $qKeys, true)
    && in_array('missing_in_nautobot', $qKeys, true)
    && in_array('ambiguous_match', $qKeys, true)
    && in_array('rack_missing', $qKeys, true)
    && in_array('expiring_exception', $qKeys, true)
    && in_array('EMEA', $qRes['regions'], true)
    && ($qByKey['software_version_mismatch']['items'][0]['device'] ?? '') === 'sw-ro-1'
    && ($qByKey['software_version_mismatch']['items'][0]['current'] ?? '') === 'Software Version: Nautobot 8.10.90 / LibreNMS 8.10.93'
    && ($qByKey['serial_missing_in_nautobot']['items'][0]['device'] ?? '') === 'sw-ro-1'
    && ($qByKey['serial_missing_in_nautobot']['items'][0]['current'] ?? '') === 'Serial Number: Nautobot Missing in Nautobot / LibreNMS SN-999'
    && ($qByKey['monitoring_gap']['items'][0]['device'] ?? '') === 'sw-de-2'
    && ($qByKey['monitoring_gap']['items'][0]['proposed'] ?? '') === 'Add to LibreNMS (10.1.1.2)'
    && ($qByKey['monitoring_gap']['items'][0]['url'] ?? '') === 'https://nb.local/d/2',
    'NautobotDataService::buildReconciliationQueue groups fleet drift, gaps, ambiguity, rack issues & expiring exceptions by region');

// 14b: Real buildFleetAudit() output passed into buildReconciliationQueue() must produce populated device names,
// batch-filtered drift current state, and monitoring gap IP/URL.
$realAudit = NautobotDataService::buildFleetAudit(
    [
        [
            'id' => 'uuid-sw-1',
            'name' => 'sw-arad-01',
            'status' => ['name' => 'Active'],
            'role' => ['name' => 'Switch'],
            'location' => ['id' => 'loc-ro', 'name' => 'Arad'],
            'device_type' => ['id' => 'dt-1', 'model' => 'OS6860N', 'manufacturer' => ['name' => 'ALE']],
            'software_version' => ['version' => '8.10.90.R01'],
            'serial' => '',
            'primary_ip4' => ['address' => '10.20.0.1/24'],
        ],
        [
            'id' => 'uuid-gap-1',
            'name' => 'sw-gap-01',
            'status' => ['name' => 'Active'],
            'role' => ['name' => 'Switch'],
            'location' => ['id' => 'loc-ro', 'name' => 'Arad'],
            'device_type' => ['id' => 'dt-1', 'model' => 'OS6860N', 'manufacturer' => ['name' => 'ALE']],
            'serial' => 'SN-GAP-1',
            'primary_ip4' => ['address' => '10.20.0.99/24'],
        ],
        [
            'id' => 'uuid-dup-a',
            'name' => 'dup-sw',
            'status' => ['name' => 'Active'],
            'role' => ['name' => 'Switch'],
            'location' => ['id' => 'loc-ro', 'name' => 'Arad'],
            'serial' => 'SN-D1',
        ],
        [
            'id' => 'uuid-dup-b',
            'name' => 'dup-sw',
            'status' => ['name' => 'Active'],
            'role' => ['name' => 'Switch'],
            'location' => ['id' => 'loc-de', 'name' => 'Munich'],
            'serial' => 'SN-D2',
        ],
    ],
    [
        (object) ['device_id' => 101, 'hostname' => 'sw-arad-01.lab', 'sysName' => 'sw-arad-01', 'os' => 'aos', 'ip' => '10.20.0.1', 'serial' => 'SN-101', 'version' => '8.10.93.R03', 'status' => 1],
        (object) ['device_id' => 102, 'hostname' => 'shadow-01.lab', 'sysName' => 'shadow-01', 'os' => 'iosxe', 'ip' => '10.20.0.2', 'serial' => 'SN-102', 'version' => '17.9.4a', 'status' => 1],
        (object) ['device_id' => 103, 'hostname' => 'dup-sw', 'sysName' => 'dup-sw', 'os' => 'aos', 'ip' => '10.20.0.3', 'serial' => '', 'version' => '', 'status' => 1],
    ],
    'https://nb.example.com',
    ['locationHierarchy' => ['loc-ro' => ['region' => 'EMEA', 'country' => 'Romania']]]
);
$realQueue = NautobotDataService::buildReconciliationQueue($realAudit);
$emptyNames = [];
$realQByKey = [];
foreach ($realQueue['batches'] as $rb) {
    $realQByKey[$rb['key']] = $rb;
    foreach ($rb['items'] as $ri) {
        if (trim((string) ($ri['device'] ?? '')) === '') {
            $emptyNames[] = $rb['key'];
        }
    }
}
ok($emptyNames === []
    && isset($realQByKey['software_version_mismatch'], $realQByKey['serial_missing_in_nautobot'], $realQByKey['monitoring_gap'], $realQByKey['missing_in_nautobot'], $realQByKey['ambiguous_match'])
    && $realQByKey['software_version_mismatch']['items'][0]['device'] === 'sw-arad-01.lab'
    && $realQByKey['software_version_mismatch']['items'][0]['current'] === 'Software Version: Nautobot 8.10.90.R01 / LibreNMS 8.10.93.R03'
    && ! str_contains($realQByKey['software_version_mismatch']['items'][0]['current'], 'Serial Number')
    && $realQByKey['serial_missing_in_nautobot']['items'][0]['device'] === 'sw-arad-01.lab'
    && $realQByKey['serial_missing_in_nautobot']['items'][0]['current'] === 'Serial Number: Nautobot Missing in Nautobot / LibreNMS SN-101'
    && $realQByKey['monitoring_gap']['items'][0]['device'] === 'sw-gap-01'
    && $realQByKey['monitoring_gap']['items'][0]['proposed'] === 'Add to LibreNMS (10.20.0.99)'
    && $realQByKey['monitoring_gap']['items'][0]['url'] === 'https://nb.example.com/dcim/devices/uuid-gap-1/',
    'buildFleetAudit() -> buildReconciliationQueue() populates device names, category-scoped drift state, and monitoring gap IP/URL');

// 15: Spare Equipment Planning, Site Readiness Assessment & Pre-Change Impact Comparison.
$spPlan = NautobotDataService::buildSpareEquipmentPlan(
    [
        ['device_type' => ['id' => 'dt1', 'model' => 'OS6860N-P24M', 'manufacturer' => ['name' => 'ALE']], 'location' => ['id' => 'l1'], 'status' => ['name' => 'Active']],
        ['device_type' => ['id' => 'dt1', 'model' => 'OS6860N-P24M', 'manufacturer' => ['name' => 'ALE']], 'location' => ['id' => 'l1'], 'status' => ['name' => 'Active']],
        ['device_type' => ['id' => 'dt2', 'model' => 'C9300-48P', 'manufacturer' => ['name' => 'Cisco']], 'location' => ['id' => 'l1'], 'status' => ['name' => 'Active']],
        ['device_type' => ['id' => 'dt2', 'model' => 'C9300-48P', 'manufacturer' => ['name' => 'Cisco']], 'location' => ['id' => 'l1'], 'status' => ['name' => 'Staged']],
    ],
    ['l1' => ['region' => 'EMEA']],
    ['dt1' => true]
);
$readiness = NautobotDataService::buildFleetSiteReadiness([
    ['site' => 'Bocsig', 'region' => 'EMEA', 'responsible' => 'Alice', 'monitoring_pct' => 100, 'serial_pct' => 95, 'ip_pct' => 100, 'score' => 92],
    ['site' => 'NewPlant', 'region' => 'NA', 'responsible' => '', 'monitoring_pct' => 60, 'serial_pct' => 50, 'ip_pct' => 70, 'score' => 55],
], [
    'Bocsig' => ['has_backup' => true, 'has_spof' => false, 'has_unapproved_fw' => false],
]);
$impact = NautobotDataService::summarizeChangeImpact('core-sw01', 'rma_update', 12, 2, 18, 1);
ok(count($spPlan) === 2
    && $spPlan[0]['model'] === 'OS6860N-P24M' && $spPlan[0]['deficit'] === 1 && $spPlan[0]['status'] === 'Approaching EoL'
    && $spPlan[1]['model'] === 'C9300-48P' && $spPlan[1]['spares'] === 1 && $spPlan[1]['status'] === 'Adequate'
    && $readiness[0]['status'] === 'Ready' && $readiness[0]['passed'] === 7
    && $readiness[1]['status'] === 'Not Ready'
    && count($impact['warnings']) === 4,
    'NautobotDataService builds Spare Equipment Plans, 7-point Site Readiness Assessments, and Pre-Change Impact Summaries');

// 16: v1.26.0 review-fix regression tests (missing methods, keys, timezone, subpath, job safety, IDOR, fleet perms, CSV, XSS, audit).
ok(method_exists(NautobotDataService::class, 'buildDeviceContext')
    && method_exists(NautobotDataService::class, 'buildFleetOverview'),
    'NautobotDataService exposes buildDeviceContext() and buildFleetOverview() aliases');

$realShapeAlert = NautobotDataService::formatAlertContext([
    'found' => true,
    'device' => ['name' => 'core-01', 'location' => 'Arad', 'rack' => 'R1', 'position' => 10, 'role' => 'Core', 'status' => 'Active', 'url' => 'https://nb.local/d/1'],
    'goldenConfig' => ['installed' => true, 'compliant' => false, 'summary' => ['non_compliant' => 3]],
    'circuits' => ['maintenances' => [['name' => 'Fiber Cut', 'status' => 'in-process']]],
], 5);
ok($realShapeAlert['golden_config'] === 'Non-Compliant (3)'
    && $realShapeAlert['maintenance'] === 'Fiber Cut',
    'NautobotDataService::formatAlertContext reads live goldenConfig and circuits.maintenances shapes');

require_once __DIR__.'/../src/Console/SyncMaintenanceCommand.php';
$prevTz = date_default_timezone_get();
date_default_timezone_set('Europe/Bucharest');
$win = \LibreNMS\Plugins\Nautobot\Console\SyncMaintenanceCommand::buildUtcWindow(1766956800, 4);
date_default_timezone_set($prevTz);
ok($win['start_iso'] === '2025-12-28T21:20:00Z'
    && $win['end_iso'] === '2025-12-29T01:20:00Z'
    && $win['now_sql'] === '2025-12-28 21:20:00',
    'SyncMaintenanceCommand::buildUtcWindow produces timezone-safe UTC ISO-8601 Z timestamps');

$subClient = new NautobotClient('https://host.example/nautobot', 'tok', true, 8);
$subNext = $subClient->resolveSameOriginNext('https://host.example/nautobot/api/dcim/devices/?limit=250&offset=250');
ok($subNext !== null && $subNext['path'] === '/api/dcim/devices/' && ($subNext['query']['offset'] ?? '') === '250',
    'NautobotClient::resolveSameOriginNext strips base URL subpath prefix without doubling it');

// Job safety: blocked when write_actions disabled and blocked on unsafe (serial mismatch) match.
$GLOBALS['nb_cfg']['nautobot.enable_write_actions'] = false;
$GLOBALS['nb_cfg']['nautobot.allowed_jobs'] = 'backup-job';
SettingsStore::clearMemo();
$jobClient = new class extends NautobotClient {
    public function __construct() { parent::__construct('https://nb.local', 'tok', true, 8); }
    public function get(string $path, array $query = []): array {
        return ['ok' => true, 'status' => 200, 'data' => ['count' => 1, 'results' => [['id' => 'uuid-a', 'name' => 'sw-a', 'serial' => 'DOC-SER', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch']]]], 'error' => null];
    }
    public function post(string $path, array $payload = [], bool $useWriteToken = true): array {
        throw new \RuntimeException('POST must never run when write safety fails!');
    }
};
$jobSvc = new NautobotDataService($jobClient, new DeviceMatcher($jobClient));
$jOff = $jobSvc->runAllowedJob('backup-job', (object) ['device_id' => 1, 'hostname' => 'sw-a', 'serial' => 'DOC-SER']);
$GLOBALS['nb_cfg']['nautobot.enable_write_actions'] = true;
SettingsStore::clearMemo();
$jUnsafe = $jobSvc->runAllowedJob('backup-job', (object) ['device_id' => 1, 'hostname' => 'sw-a', 'serial' => 'DIFFERENT-SER']);
$GLOBALS['nb_cfg']['nautobot.enable_write_actions'] = false;
$GLOBALS['nb_cfg']['nautobot.allowed_jobs'] = '';
SettingsStore::clearMemo();
ok($jOff['ok'] === false && ! empty($jOff['forbidden'])
    && $jUnsafe['ok'] === false && ! empty($jUnsafe['conflict']),
    'NautobotDataService::runAllowedJob enforces enable_write_actions and blocks unsafe device matches');

// Object ownership: cable belonging to Device B is rejected when queried via Device A.
$idorClient = new class extends NautobotClient {
    public function __construct() { parent::__construct('https://nb.local', 'tok', true, 8); }
    public function get(string $path, array $query = []): array {
        if ($path === '/api/dcim/devices/') {
            return ['ok' => true, 'status' => 200, 'data' => ['count' => 1, 'results' => [['id' => 'uuid-dev-a', 'name' => 'sw-a', 'serial' => 'SA']]], 'error' => null];
        }
        if (str_starts_with($path, '/api/dcim/cables/cab-b/')) {
            return ['ok' => true, 'status' => 200, 'data' => ['id' => 'cab-b', 'label' => 'OTHER', 'terminations' => ['a' => ['1' => ['object_type' => 'dcim.interface', 'object' => ['id' => 'i1', 'name' => 'Gi1', 'device' => ['id' => 'uuid-dev-b', 'name' => 'sw-b']]]]]], 'error' => null];
        }
        if (str_starts_with($path, '/api/dcim/interfaces/if-b/')) {
            return ['ok' => true, 'status' => 200, 'data' => ['id' => 'if-b', 'name' => 'Gi1', 'device' => ['id' => 'uuid-dev-b', 'name' => 'sw-b']], 'error' => null];
        }

        return ['ok' => false, 'status' => 404, 'data' => null, 'error' => 'Not found'];
    }
    public function delete(string $path): array {
        throw new \RuntimeException('DELETE must never execute for foreign device object!');
    }
};
$idorSvc = new NautobotDataService($idorClient, new DeviceMatcher($idorClient));
$devAObj = (object) ['device_id' => 1, 'hostname' => 'sw-a', 'serial' => 'SA'];
$delOther = $idorSvc->deleteCable('cab-b', 1, $devAObj);
$traceOther = $idorSvc->traceInterface('if-b', $devAObj);
ok($delOther['ok'] === false && ! empty($delOther['forbidden'])
    && $traceOther['ok'] === false && ! empty($traceOther['forbidden']),
    'NautobotDataService blocks cross-device cable deletion and interface tracing (IDOR protection)');

// Fleet permissions: viewer blocked, global-read and admin permitted.
$globalReader = new class {
    public int $level = 5;
    public function can(string $p): bool { return $p === 'global-read'; }
};
ok(! SettingsStore::canViewFleet($viewer)
    && SettingsStore::canViewFleet($globalReader)
    && SettingsStore::canViewFleet($globalAdmin),
    'SettingsStore::canViewFleet restricts fleet views to admin or global-read users');

// CSV formula neutralization.
require_once __DIR__.'/../src/Http/Controllers/NautobotOverviewController.php';
ok(\LibreNMS\Plugins\Nautobot\Http\Controllers\NautobotOverviewController::csvCell('=cmd|"/C calc"!A0') === '"\'=cmd|""/C calc""!A0"'
    && \LibreNMS\Plugins\Nautobot\Http\Controllers\NautobotOverviewController::csvCell('+1+1') === '"\'+1+1"'
    && \LibreNMS\Plugins\Nautobot\Http\Controllers\NautobotOverviewController::csvCell('normal') === '"normal"',
    'NautobotOverviewController::csvCell neutralizes spreadsheet formula injection');

// Patch panel / PDU excluded from monitoring gaps.
$ppAudit = NautobotDataService::buildFleetAudit([
    ['id' => 'p1', 'name' => 'pp-01', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Patch Panel']],
    ['id' => 'p2', 'name' => 'pdu-01', 'status' => ['name' => 'Active'], 'role' => ['name' => 'PDU']],
    ['id' => 's1', 'name' => 'sw-gap-1', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch']],
], [], 'https://nb.local');
ok(count($ppAudit['monitoringGaps']) === 1 && $ppAudit['monitoringGaps'][0]['name'] === 'sw-gap-1',
    'NautobotDataService::buildFleetAudit excludes passive roles (Patch Panel, PDU) from monitoring gaps');

// Security static checks: webhook_secret never echoed in HTML, port-cable XSS fixed, all 9 write actions audited.
$devCtrlSrc = (string) file_get_contents(__DIR__.'/../src/Http/Controllers/NautobotDeviceController.php');
$settingsTpl = (string) file_get_contents(__DIR__.'/../resources/views/settings/index.blade.php');
$portTpl = (string) file_get_contents(__DIR__.'/../resources/views/hooks/port-cable.blade.php');
$missingAudits = [];
foreach (['update_cable_termination', 'upload_photo', 'delete_photo', 'assign_contact', 'remove_contact', 'update_circuit', 'update_fields', 'update_contract', 'update_vpn_tunnel'] as $act) {
    if (! str_contains($devCtrlSrc, "'{$act}'")) {
        $missingAudits[] = $act;
    }
}
ok($missingAudits === []
    && ! str_contains($settingsTpl, "value=\"{{ \$settings['webhook_secret']")
    && ! str_contains($portTpl, "innerHTML = '<span class=\"text-danger\">' + String(e.message"),
    'All 9 write actions audited, webhook_secret never echoed in HTML, and port-cable XSS removed');

// 17. v1.27.0 architectural follow-ups regression tests.
$migPath = __DIR__.'/../database/migrations/2026_12_28_000001_create_nautobot_state_tables.php';
$migSrc = (string) file_get_contents($migPath);
ok(is_file($migPath)
    && str_contains($migSrc, 'nautobot_api_metrics')
    && str_contains($migSrc, 'nautobot_api_samples')
    && str_contains($migSrc, 'nautobot_suppression_state')
    && str_contains($migSrc, 'nautobot_topology_state')
    && str_contains($migSrc, 'nautobot_topology_events'),
    'Database migration defines all 5 Nautobot state tables');

ok(\LibreNMS\Plugins\Nautobot\Services\StateTableHelper::hasTable('nautobot_api_metrics') === false,
    'StateTableHelper safely falls back when Laravel Schema is unavailable');

// Adapter runtime wiring on NautobotClient.
$v2Client = new NautobotClient('https://nb2.local', 'tok');
$v2Client->setAdapter(new \LibreNMS\Plugins\Nautobot\Adapters\NautobotV2Adapter());
$v3Client = new NautobotClient('https://nb3.local', 'tok');
$v3Client->setAdapter(new \LibreNMS\Plugins\Nautobot\Adapters\NautobotV3Adapter());
ok($v2Client->adapter()->majorVersion() === 2
    && ! $v2Client->adapter()->supportsStructuredBreakout()
    && $v2Client->adapter()->ipLookupSpec('10.0.0.1')['endpoint'] === '/api/dcim/devices/'
    && $v3Client->adapter()->majorVersion() === 3
    && $v3Client->adapter()->supportsStructuredBreakout()
    && $v3Client->adapter()->ipLookupSpec('10.0.0.1')['endpoint'] === '/api/ipam/ip-addresses/',
    'NautobotClient runtime adapter() switches v2 vs v3 lookup and breakout behavior');

// Bearer token validation (constant-time, fails closed).
ok(\LibreNMS\Plugins\Nautobot\Http\Middleware\NautobotApiAuth::validateBearer('secret-tok-123', 'secret-tok-123') === true
    && \LibreNMS\Plugins\Nautobot\Http\Middleware\NautobotApiAuth::validateBearer('wrong', 'secret-tok-123') === false
    && \LibreNMS\Plugins\Nautobot\Http\Middleware\NautobotApiAuth::validateBearer('', 'secret-tok-123') === false
    && \LibreNMS\Plugins\Nautobot\Http\Middleware\NautobotApiAuth::validateBearer('abc', '') === false,
    'NautobotApiAuth::validateBearer enforces constant-time Bearer validation and fails closed');

// Stateless MCP JSON-RPC 2.0 & API routes wired.
$routesSrc = (string) file_get_contents(__DIR__.'/../routes/web.php');
$mcpCtrlSrc = (string) file_get_contents(__DIR__.'/../src/Http/Controllers/NautobotMcpController.php');
ok(str_contains($routesSrc, "prefix('/api/nautobot/v1')")
    && str_contains($routesSrc, "Route::post('/mcp'")
    && str_contains($routesSrc, 'SubstituteBindings::class')
    && str_contains($mcpCtrlSrc, 'public function jsonRpc(')
    && str_contains($mcpCtrlSrc, 'NautobotServiceProvider::VERSION'),
    'Stateless Bearer-only /api/nautobot/v1/* with SubstituteBindings and JSON-RPC 2.0 MCP endpoint wired');

// Async overview widget summary & read-only topology history.
$ovSummary = NautobotDataService::summarizeForOverviewWidget([
    'found' => true,
    'device' => ['status' => 'Active', 'status_color' => '#16a34a', 'role' => 'Switch', 'location' => 'HQ', 'rack' => 'R1', 'position' => 'U12', 'ui_url' => 'https://nb/dev/1'],
    'goldenConfig' => ['installed' => true, 'compliant' => false, 'summary' => ['non_compliant' => 2]],
    'software' => ['status' => 'upgrade_available', 'preferred_version' => '8.10.1'],
    'contacts' => [['name' => 'NetOps', 'phone' => '+40', 'email' => 'ops@example.com']],
    'approvals' => [['name' => 'CR-1']],
]);
ok($ovSummary['found'] === true && $ovSummary['status_color'] === '16a34a' && $ovSummary['compliance_failed'] === 2
    && $ovSummary['pending_approvals'] === 1 && $ovSummary['primary_contact']['name'] === 'NetOps',
    'NautobotDataService::summarizeForOverviewWidget returns compact non-blocking payload');

$dsSrc = (string) file_get_contents(__DIR__.'/../src/Services/NautobotDataService.php');
ok(str_contains($dsSrc, 'TopologyHistoryStore::readOnly($deviceId)')
    && ! str_contains($dsSrc, 'TopologyHistoryStore::recordAndRead(')
    && is_file(__DIR__.'/../src/Console/RecordTopologyHistoryCommand.php'),
    'Topology history recording moved from web page loads to scheduled RecordTopologyHistoryCommand');

// Extracted domain services work standalone and match delegated helpers.
ok(\LibreNMS\Plugins\Nautobot\Services\ResilienceService::formatKbps(1_500_000) === '1.5 Gbps'
    && \LibreNMS\Plugins\Nautobot\Services\FiberDiagnosticsService::classifyCableConfidence(['label' => 'LLDP fiber sw1-sw2'])['level'] === 'discovered_adjacency'
    && \LibreNMS\Plugins\Nautobot\Services\SecurityCampaignService::scoreCveRisk(9.8, true, 'Firewall', 'OT', 'Production', true)['priority'] === 'P0 Critical',
    'Extracted domain services (ResilienceService, FiberDiagnosticsService, SecurityCampaignService) work standalone');

// Device tab partials, dedicated fleet pages, and readability cleanup checks.
$tabTpl = (string) file_get_contents(__DIR__.'/../resources/views/device/tabs/nautobot.blade.php');
$ovTpl = (string) file_get_contents(__DIR__.'/../resources/views/overview/index.blade.php');
ok(is_file(__DIR__.'/../resources/views/partials/_styles.blade.php')
    && is_file(__DIR__.'/../resources/views/device/tabs/partials/_scripts.blade.php')
    && is_file(__DIR__.'/../resources/views/overview/_subnav.blade.php')
    && is_file(__DIR__.'/../resources/views/overview/firmware.blade.php')
    && is_file(__DIR__.'/../resources/views/overview/security.blade.php')
    && is_file(__DIR__.'/../resources/views/overview/spares.blade.php')
    && str_contains($tabTpl, "@include('nautobot::partials._styles')")
    && str_contains($tabTpl, "@include('nautobot::device.tabs.partials._scripts')")
    && ! str_contains($tabTpl, '<style')
    && ! preg_match('/font-size:\s*(8|9|10)px/', $tabTpl)
    && ! preg_match('/font-size:\s*(8|9|10)px/', $ovTpl)
    && ! str_contains($settingsTpl, "value=\"{{ \$settings['api_token']"),
    'Blade partials, dedicated Firmware/CVE/Spares pages, readability bump, and api_token non-echo verified');

// Nautobot reports its apps under the hyphenated key "nautobot-apps" ("plugins" on older releases).
ok(\LibreNMS\Plugins\Nautobot\Services\NautobotClient::appsFromStatus(['nautobot-apps' => ['nautobot_golden_config' => '3.0.1']]) === ['nautobot_golden_config 3.0.1']
    && \LibreNMS\Plugins\Nautobot\Services\NautobotClient::appsFromStatus(['plugins' => ['nautobot_ssot' => null]]) === ['nautobot_ssot']
    && \LibreNMS\Plugins\Nautobot\Services\NautobotClient::appsFromStatus([]) === [],
    'Installed Nautobot Apps are read from /api/status/');

// Spare planning: the plan is a flat list under audit.sparePlan, one row per region.
$sparePlanRows = \LibreNMS\Plugins\Nautobot\Services\NautobotDataService::buildSpareEquipmentPlan([
    ['device_type' => ['id' => 't1', 'model' => 'OS6860', 'manufacturer' => ['name' => 'Nokia']], 'location' => ['id' => 'l1'], 'status' => ['name' => 'Active']],
    ['device_type' => ['id' => 't1', 'model' => 'OS6860', 'manufacturer' => ['name' => 'Nokia']], 'location' => ['id' => 'l2'], 'status' => ['name' => 'Staged']],
    ['device_type' => ['id' => 't2', 'model' => 'CCR2004', 'manufacturer' => ['name' => 'MikroTik']], 'location' => ['id' => 'l1'], 'status' => ['name' => 'Active']],
], ['l1' => ['region' => 'North'], 'l2' => ['region' => 'South']], ['t1' => true]);
$sparesTpl = (string) file_get_contents(__DIR__.'/../resources/views/overview/spares.blade.php');
ok(count($sparePlanRows) === 3
    && \LibreNMS\Plugins\Nautobot\Services\NautobotDataService::countSpareModels($sparePlanRows) === 2
    && str_contains($sparesTpl, "\$fleet['audit']['sparePlan']")
    && str_contains($sparesTpl, "'eol_flagged'")
    && ! str_contains($ovTpl, "['spares']['models']"),
    'Spare Planning page and counters read the real spare plan');

// 18. v1.27.2 pure behavioral regression tests.
// Item 6: TopologyHistoryStore::recordIfDiscovered skips unchanged last_discovered and counts only discovery cycles.
$tmpTopo = tempnam(sys_get_temp_dir(), 'nb-topo-1272-');
@unlink($tmpTopo);
$r1 = \LibreNMS\Plugins\Nautobot\Services\TopologyHistoryStore::recordIfDiscovered(
    999,
    [['local_port' => '1/1/1', 'remote_device' => 'peer1', 'remote_port' => '1/1/2']],
    '2026-12-28 06:00:00',
    $tmpTopo
);
$r2 = \LibreNMS\Plugins\Nautobot\Services\TopologyHistoryStore::recordIfDiscovered(999, [], '2026-12-28 06:00:00', $tmpTopo);
$r3 = \LibreNMS\Plugins\Nautobot\Services\TopologyHistoryStore::recordIfDiscovered(999, [], '2026-12-28 06:00:00', $tmpTopo);
$r4 = \LibreNMS\Plugins\Nautobot\Services\TopologyHistoryStore::recordIfDiscovered(999, [], '2026-12-28 12:00:00', $tmpTopo);
$r5 = \LibreNMS\Plugins\Nautobot\Services\TopologyHistoryStore::recordIfDiscovered(999, [], '2026-12-28 18:00:00', $tmpTopo);
@unlink($tmpTopo);
$cntDis = static fn (array $evs): int => count(array_filter($evs, static fn (array $e): bool => ($e['event'] ?? '') === 'Neighbor disappeared'));
ok($r1['skipped'] === false
    && $r2['skipped'] === true && $cntDis($r2['events']) === 0
    && $r3['skipped'] === true && $cntDis($r3['events']) === 0
    && $r4['skipped'] === false && $cntDis($r4['events']) === 0
    && $r5['skipped'] === false && $cntDis($r5['events']) === 1,
    'TopologyHistoryStore::recordIfDiscovered gates snapshots on last_discovered (zero false disappearances)');

// Item 7: Explicit JSON Schemas and argument validation on NautobotMcpController.
$mcpSchemas = \LibreNMS\Plugins\Nautobot\Http\Controllers\NautobotMcpController::toolSchemasByName();
$traceJson = json_encode($mcpSchemas['get_cable_trace']);
$gapsJson = json_encode($mcpSchemas['get_monitoring_gaps']);
ok(count($mcpSchemas) === 12
    && ($mcpSchemas['get_cable_trace']['properties']['interface_id']['type'] ?? '') === 'string'
    && ($mcpSchemas['get_cable_trace']['properties']['device_id']['type'] ?? '') === 'integer'
    && str_contains((string) $gapsJson, '"properties":{}')
    && str_contains((string) $traceJson, '"required":["interface_id"]')
    && \LibreNMS\Plugins\Nautobot\Http\Controllers\NautobotMcpController::validateArguments(['device_id' => 'bad'], $mcpSchemas['get_device_context']) !== null
    && \LibreNMS\Plugins\Nautobot\Http\Controllers\NautobotMcpController::validateArguments(['device_id' => 42], $mcpSchemas['get_device_context']) === null
    && \LibreNMS\Plugins\Nautobot\Http\Controllers\NautobotMcpController::validateArguments([], $mcpSchemas['get_cable_trace']) !== null,
    'NautobotMcpController enforces explicit JSON Schemas ({} for empty properties) and validates argument types');

// Item 8: Explicit Golden Config remediation job (must be configured AND allowlisted; no regex guessing).
ok(NautobotDataService::resolveGoldenConfigRemediationJob('', ['golden-config-backup', 'remediate-uuid']) === null
    && NautobotDataService::resolveGoldenConfigRemediationJob('unlisted-job', ['golden-config-backup']) === null
    && NautobotDataService::resolveGoldenConfigRemediationJob('remediate-uuid', ['backup-job', 'remediate-uuid']) === 'remediate-uuid',
    'NautobotDataService::resolveGoldenConfigRemediationJob requires explicit allowlisted job (no name guessing)');

// Item 3 & 4: Unit-level behavioral verification of foreign link_id and Side A device checks (zero write requests).
$writtenCalls = [];
$mockCabClient = new class($writtenCalls) extends NautobotClient {
    /** @var list<array{method:string,path:string}> */
    public array $writes = [];
    public function __construct(&$ref) { parent::__construct('https://nb.test', 'tok'); }
    public function detectVersion(): string { return '3.2.11'; }
    public function get(string $path, array $query = []): array {
        if ($path === '/api/dcim/devices/dev-a/') return ['ok' => true, 'status' => 200, 'data' => ['id' => 'dev-a', 'name' => 'sw-a', 'serial' => 'SN-A'], 'error' => null];
        if ($path === '/api/dcim/devices/') return ['ok' => true, 'status' => 200, 'data' => ['count' => 1, 'results' => [['id' => 'dev-a', 'name' => 'sw-a', 'serial' => 'SN-A']]], 'error' => null];
        if ($path === '/api/dcim/cables/cab-1/') return ['ok' => true, 'status' => 200, 'data' => [
            'id' => 'cab-1', 'label' => 'C1', 'status' => ['name' => 'Connected'],
            'termination_a_type' => 'dcim.interface', 'termination_a_id' => 'if-a',
            'termination_a' => ['id' => 'if-a', 'name' => '1/1/1', 'device' => ['id' => 'dev-a', 'name' => 'sw-a']],
            'termination_b_type' => 'dcim.interface', 'termination_b_id' => 'if-b',
            'termination_b' => ['id' => 'if-b', 'name' => '1/1/1', 'device' => ['id' => 'dev-b', 'name' => 'sw-b']],
        ], 'error' => null];
        if ($path === '/api/dcim/cables-to-cable-terminations/22222222-2222-4222-8222-222222222222/') {
            return ['ok' => true, 'status' => 200, 'data' => ['id' => '22222222-2222-4222-8222-222222222222', 'cable' => ['id' => 'cab-other']], 'error' => null];
        }
        if ($path === '/api/dcim/interfaces/if-b/') return ['ok' => true, 'status' => 200, 'data' => ['id' => 'if-b', 'name' => '1/1/1', 'device' => ['id' => 'dev-b', 'name' => 'sw-b']], 'error' => null];
        if ($path === '/api/dcim/interfaces/if-a/') return ['ok' => true, 'status' => 200, 'data' => ['id' => 'if-a', 'name' => '1/1/1', 'device' => ['id' => 'dev-a', 'name' => 'sw-a']], 'error' => null];
        return ['ok' => false, 'status' => 404, 'data' => null, 'error' => 'Not found'];
    }
    public function patch(string $path, array $payload = []): array { $this->writes[] = ['method' => 'PATCH', 'path' => $path]; return ['ok' => false, 'status' => 400, 'data' => null, 'error' => 'fail']; }
    public function delete(string $path): array { $this->writes[] = ['method' => 'DELETE', 'path' => $path]; return ['ok' => true, 'status' => 204, 'data' => null, 'error' => null]; }
    public function post(string $path, array $payload = [], bool $useWriteToken = true): array { $this->writes[] = ['method' => 'POST', 'path' => $path]; return ['ok' => true, 'status' => 201, 'data' => ['id' => 'new-cab'], 'error' => null]; }
};
$cabSvc = new NautobotDataService($mockCabClient, new DeviceMatcher($mockCabClient));
$devA = (object) ['device_id' => 1, 'hostname' => 'sw-a', 'sysName' => 'sw-a', 'serial' => 'SN-A', 'ip' => null];
$badLinkRes = $cabSvc->updateCableTermination('cab-1', 'b', 1, 'dcim.interface', '', '22222222-2222-4222-8222-222222222222', 1, $devA);
$badSlotRes = $cabSvc->updateCableTermination('cab-1', 'b', 5, 'dcim.interface', 'if-b', null, 1, $devA);
$badSideARes = $cabSvc->createCable(['termination_a_type' => 'dcim.interface', 'termination_a_id' => 'if-b', 'termination_b_type' => 'dcim.interface', 'termination_b_id' => 'if-a'], 1, $devA);
$badSideAType = $cabSvc->createCable(['termination_a_type' => 'circuits.circuittermination', 'termination_a_id' => 'if-a', 'termination_b_type' => 'dcim.interface', 'termination_b_id' => 'if-b'], 1, $devA);
$zeroWritesOnErrors = $mockCabClient->writes === [];
$goodCableRes = $cabSvc->createCable(['termination_a_type' => 'dcim.interface', 'termination_a_id' => 'if-a', 'termination_b_type' => 'dcim.interface', 'termination_b_id' => 'if-b'], 1, $devA);
ok($badLinkRes['ok'] === false && ! empty($badLinkRes['forbidden'])
    && $badSlotRes['ok'] === false && empty($badSlotRes['forbidden'])
    && $badSideARes['ok'] === false && ! empty($badSideARes['forbidden'])
    && $badSideAType['ok'] === false && ! empty($badSideAType['forbidden'])
    && $zeroWritesOnErrors
    && $goodCableRes['ok'] === true && count($mockCabClient->writes) === 1,
    'updateCableTermination (foreign link_id / invalid slot) and createCable (Side A ownership/type) block writes cleanly');

// Fleet overview cleanup: repeated Firmware, CVE, and Spares sections removed while cards & EoL stay.
$ovCleanTpl = (string) file_get_contents(__DIR__.'/../resources/views/overview/index.blade.php');
ok(! str_contains($ovCleanTpl, 'nb-fw-campaign')
    && ! str_contains($ovCleanTpl, 'applyFwCampaign')
    && ! str_contains($ovCleanTpl, 'Prioritized CVE Exposure')
    && str_contains($ovCleanTpl, 'nb-needs-action')
    && str_contains($ovCleanTpl, 'Hardware Lifecycle')
    && str_contains($sparesTpl, "\$m['deficit']"),
    'Fleet overview removes duplicate Firmware/CVE/Spares sections while keeping needs-action cards, Hardware Lifecycle, and spares deficit');

// Last 24 hours: pure issue extraction & snapshot reconciliation (first run, new, still there, missing once, missing twice, came back, 90d prune).
$ihAudit = NautobotDataService::buildFleetAudit(
    [
        [
            'id' => 'uuid-drift-1',
            'name' => 'sw-drift-1',
            'status' => ['name' => 'Offline'],
            'role' => ['name' => 'Switch'],
            'location' => ['id' => 'loc-1', 'name' => 'HQ'],
            'serial' => 'SN-DUP',
            'software_version' => ['version' => '8.10.90.R01'],
            'primary_ip4' => ['address' => '10.0.0.1/24'],
        ],
        [
            'id' => 'uuid-snmp-na',
            'name' => 'sw-snmp-na',
            'status' => ['name' => 'Active'],
            'role' => ['name' => 'Switch'],
            'location' => ['id' => 'loc-1', 'name' => 'HQ'],
            'serial' => 'SN-DUP',
            'primary_ip4' => ['address' => '10.0.0.2/24'],
        ],
        [
            'id' => 'uuid-gap-only',
            'name' => 'sw-gap-only',
            'status' => ['name' => 'Active'],
            'role' => ['name' => 'Switch'],
            'location' => ['id' => 'loc-1', 'name' => 'HQ'],
            'serial' => '',
        ],
    ],
    [
        (object) ['device_id' => 51, 'hostname' => 'sw-drift-1', 'sysName' => 'sw-drift-1', 'os' => 'aos', 'ip' => '10.0.0.99', 'serial' => 'SN-OTHER', 'version' => '8.10.93.R03', 'status' => 1],
        (object) ['device_id' => 52, 'hostname' => 'sw-snmp-na', 'sysName' => 'sw-snmp-na', 'os' => 'aos', 'ip' => '10.0.0.2', 'serial' => '', 'version' => '', 'status' => 1],
        (object) ['device_id' => 53, 'hostname' => 'sw-shadow', 'sysName' => 'sw-shadow', 'os' => 'iosxe', 'ip' => '10.0.0.3', 'serial' => 'SN-S3', 'version' => '', 'status' => 1],
    ],
    'https://nb.example.com'
);
$extractedIssues = IssueHistoryStore::extractIssuesFromFleet(['audit' => $ihAudit]);
ok(isset($extractedIssues['missing_in_nautobot:53'])
    && isset($extractedIssues['monitoring_gap:uuid-gap-only'])
    && isset($extractedIssues['hardware_replacement_suspected:51'])
    && isset($extractedIssues['duplicate_serial:51'])
    && isset($extractedIssues['primary_ip_mismatch:51'])
    && isset($extractedIssues['software_version_mismatch:51'])
    && isset($extractedIssues['status_reconciliation:51'])
    && isset($extractedIssues['duplicate_serial:52'])
    && isset($extractedIssues['serial_unavailable_snmp:52'])
    && ! isset($extractedIssues['serial_missing_in_nautobot:uuid-gap-only'])
    && isset($extractedIssues['ip_missing:uuid-gap-only'])
    && isset($extractedIssues['rack_missing:uuid-gap-only'])
    && ($ihAudit['monitoringGaps'][0]['id'] ?? '') === 'uuid-gap-only',
    'IssueHistoryStore::extractIssuesFromFleet tracks exact issue keys including serial_unavailable_snmp and per-device rack/ip missing');

$mkCur = static fn (string $k, string $t, string $s, ?int $did = null): array => [
    'issue_key' => $k, 'issue_type' => $t, 'subject' => $s, 'device_id' => $did, 'url' => $did !== null ? "/device/device={$did}/tab=nautobot/" : null,
];
$applyDiff = static function (array $state, array $diff): array {
    foreach ($diff['inserts'] as $row) {
        $state[$row['issue_key']] = $row;
    }
    foreach ($diff['updates'] as $row) {
        $state[$row['issue_key']] = $row;
    }
    foreach ($diff['delete_keys'] as $dk) {
        unset($state[$dk]);
    }

    return $state;
};

// 1. First run stores everything with baseline=true.
$dFirst = IssueHistoryStore::reconcileSnapshot([], [
    'missing_in_nautobot:1' => $mkCur('missing_in_nautobot:1', 'missing_in_nautobot', 'sw-1', 1),
], '2026-12-30 10:00:00', true);
$ihState = $applyDiff([], $dFirst);
ok($dFirst['stats']['first_run'] === true
    && $dFirst['stats']['baselined'] === 1
    && $dFirst['stats']['new'] === 0
    && $ihState['missing_in_nautobot:1']['baseline'] === true
    && $ihState['missing_in_nautobot:1']['first_seen_at'] === '2026-12-30 10:00:00'
    && $ihState['missing_in_nautobot:1']['gone_at'] === null,
    'IssueHistoryStore::reconcileSnapshot marks first-run issues as baseline=true');

// 2. Second run: existing stays open (preserves first_seen_at & baseline), new issue inserted with baseline=false.
$dNew = IssueHistoryStore::reconcileSnapshot($ihState, [
    'missing_in_nautobot:1' => $mkCur('missing_in_nautobot:1', 'missing_in_nautobot', 'sw-1', 1),
    'software_version_mismatch:2' => $mkCur('software_version_mismatch:2', 'software_version_mismatch', 'sw-2', 2),
], '2026-12-30 11:00:00', false);
$ihState = $applyDiff($ihState, $dNew);
ok($dNew['stats']['still_open'] === 1
    && $dNew['stats']['new'] === 1
    && $ihState['missing_in_nautobot:1']['baseline'] === true
    && $ihState['missing_in_nautobot:1']['first_seen_at'] === '2026-12-30 10:00:00'
    && $ihState['missing_in_nautobot:1']['last_seen_at'] === '2026-12-30 11:00:00'
    && $ihState['missing_in_nautobot:1']['miss_count'] === 0
    && $ihState['software_version_mismatch:2']['baseline'] === false
    && $ihState['software_version_mismatch:2']['first_seen_at'] === '2026-12-30 11:00:00',
    'IssueHistoryStore::reconcileSnapshot handles still-there and new non-baseline issues');

// 3. Missing once: miss_count increments to 1, gone_at stays null.
$dMiss1 = IssueHistoryStore::reconcileSnapshot($ihState, [
    'missing_in_nautobot:1' => $mkCur('missing_in_nautobot:1', 'missing_in_nautobot', 'sw-1', 1),
], '2026-12-30 12:00:00', false);
$ihState = $applyDiff($ihState, $dMiss1);
ok($dMiss1['stats']['pending_gone'] === 1
    && $dMiss1['stats']['gone'] === 0
    && $ihState['software_version_mismatch:2']['miss_count'] === 1
    && $ihState['software_version_mismatch:2']['gone_at'] === null,
    'IssueHistoryStore::reconcileSnapshot increments miss_count on first miss without setting gone_at');

// 4. Missing twice in a row: miss_count=2 and gone_at is set.
$dMiss2 = IssueHistoryStore::reconcileSnapshot($ihState, [
    'missing_in_nautobot:1' => $mkCur('missing_in_nautobot:1', 'missing_in_nautobot', 'sw-1', 1),
], '2026-12-30 13:00:00', false);
$ihState = $applyDiff($ihState, $dMiss2);
ok($dMiss2['stats']['gone'] === 1
    && $ihState['software_version_mismatch:2']['miss_count'] === 2
    && $ihState['software_version_mismatch:2']['gone_at'] === '2026-12-30 13:00:00',
    'IssueHistoryStore::reconcileSnapshot sets gone_at on second consecutive miss');

// 5. Came back after gone_at: first_seen_at=now, gone_at=null, baseline=false, miss_count=0.
$ihState['missing_in_nautobot:1']['gone_at'] = '2026-12-30 12:30:00'; // Even a previously baseline issue that went gone and came back becomes baseline=false.
$dBack = IssueHistoryStore::reconcileSnapshot($ihState, [
    'missing_in_nautobot:1' => $mkCur('missing_in_nautobot:1', 'missing_in_nautobot', 'sw-1', 1),
    'software_version_mismatch:2' => $mkCur('software_version_mismatch:2', 'software_version_mismatch', 'sw-2', 2),
], '2026-12-30 14:00:00', false);
$ihState = $applyDiff($ihState, $dBack);
ok($dBack['stats']['reopened'] === 2
    && $ihState['software_version_mismatch:2']['first_seen_at'] === '2026-12-30 14:00:00'
    && $ihState['software_version_mismatch:2']['gone_at'] === null
    && $ihState['software_version_mismatch:2']['baseline'] === false
    && $ihState['software_version_mismatch:2']['miss_count'] === 0
    && $ihState['missing_in_nautobot:1']['baseline'] === false
    && $ihState['missing_in_nautobot:1']['first_seen_at'] === '2026-12-30 14:00:00',
    'IssueHistoryStore::reconcileSnapshot reopens issues that come back after gone_at');

// 6. Prunes rows with gone_at older than 90 days while retaining newer closed rows.
$ihState['old_gone:9'] = [
    'issue_key' => 'old_gone:9', 'issue_type' => 'missing_in_nautobot', 'subject' => 'old-sw', 'device_id' => 9, 'url' => null,
    'baseline' => false, 'miss_count' => 2, 'first_seen_at' => '2026-09-01 00:00:00', 'last_seen_at' => '2026-09-01 00:00:00', 'gone_at' => '2026-09-15 00:00:00',
];
$ihState['recent_gone:10'] = [
    'issue_key' => 'recent_gone:10', 'issue_type' => 'missing_in_nautobot', 'subject' => 'recent-sw', 'device_id' => 10, 'url' => null,
    'baseline' => false, 'miss_count' => 2, 'first_seen_at' => '2026-12-10 00:00:00', 'last_seen_at' => '2026-12-10 00:00:00', 'gone_at' => '2026-12-15 00:00:00',
];
$dPrune = IssueHistoryStore::reconcileSnapshot($ihState, [
    'missing_in_nautobot:1' => $mkCur('missing_in_nautobot:1', 'missing_in_nautobot', 'sw-1', 1),
    'software_version_mismatch:2' => $mkCur('software_version_mismatch:2', 'software_version_mismatch', 'sw-2', 2),
], '2026-12-30 15:00:00', false);
ok($dPrune['delete_keys'] === ['old_gone:9'] && $dPrune['stats']['pruned'] === 1,
    'IssueHistoryStore::reconcileSnapshot prunes gone_at rows older than 90 days and keeps recent ones');

// Last 24 hours: UTF-8 clipping & invalid UTF-8 scrubbing.
$longRoName = str_repeat('ș', 300);
$longRoExtracted = IssueHistoryStore::extractIssuesFromFleet([
    'audit' => [
        'monitoringGaps' => [
            ['id' => 'uuid-utf8-long', 'name' => $longRoName, 'ui_url' => 'https://nb.example.com/d/1'],
            ['id' => 'uuid-utf8-bad', 'name' => "sw-\xC3\x28-bad-\xFF", 'ui_url' => 'https://nb.example.com/d/2'],
        ],
    ],
]);
$clippedRo = $longRoExtracted['monitoring_gap:uuid-utf8-long']['subject'] ?? '';
$scrubbedBad = $longRoExtracted['monitoring_gap:uuid-utf8-bad']['subject'] ?? '';
ok(mb_check_encoding($clippedRo, 'UTF-8') === true
    && mb_strlen($clippedRo, 'UTF-8') === 255
    && $clippedRo === str_repeat('ș', 255),
    'IssueHistoryStore clips 300 x "ș" to 255 valid UTF-8 characters without splitting a character');
ok(mb_check_encoding($scrubbedBad, 'UTF-8') === true
    && str_starts_with($scrubbedBad, 'sw-'),
    'IssueHistoryStore scrubs invalid UTF-8 input into valid UTF-8 output');

// Last 24 hours UI card & migration checks.
ok(str_contains($ovCleanTpl, 'nb-last-24h')
    && str_contains($ovCleanTpl, 'Last 24 hours')
    && str_contains($ovCleanTpl, 'No longer reported')
    && str_contains($ovCleanTpl, 'No changes in the last 24 hours')
    && str_contains($ovCleanTpl, 'Last checked:')
    && is_file(__DIR__.'/../database/migrations/2026_12_30_000003_create_nautobot_issues_table.php'),
    'Overview template includes Last 24 hours card and migration 2026_12_30_000003 exists');

// =========================================================================
// PR 1: Alerts and writes that go wrong (pure unit tests for 1.6, 1.7, 1.8, 1.9)
// =========================================================================

// PR 1.9: formatAlertContext with real DeviceMatcher::normalizeDevice() output
// (verifies ui_url -> nautobot_url and position 'U12' -> 'R1 / U12', never 'R1 / UU12').
$rawApiDev19 = [
    'id' => '99999999-1111-4111-8111-111111111111',
    'name' => 'core-sw09',
    'status' => ['name' => 'Active', 'color' => '22c55e'],
    'role' => ['name' => 'Core Switch'],
    'location' => ['id' => 'loc-9', 'name' => 'DC1'],
    'rack' => ['id' => 'rack-1', 'name' => 'R1', 'u_height' => 42],
    'position' => 12,
    'face' => ['label' => 'Front'],
    'device_type' => ['id' => 'dt-9', 'model' => 'OS6860N', 'manufacturer' => ['name' => 'Alcatel-Lucent']],
    'platform' => ['name' => 'AOS8'],
    'software_version' => ['id' => 'sv-9', 'version' => '8.10.93.R03'],
    'serial' => 'SN-09',
    'primary_ip4' => ['address' => '10.9.0.1/24'],
];
$normDev19 = DeviceMatcher::normalizeDevice($rawApiDev19, 'https://nb.example.com');
$alert19 = NautobotDataService::formatAlertContext([
    'found' => true,
    'device' => $normDev19,
    'goldenConfig' => ['installed' => true, 'compliant' => true],
    'lifecycle' => ['contracts' => []],
    'contacts' => [],
], 5);
ok($alert19['nautobot_url'] === 'https://nb.example.com/dcim/devices/99999999-1111-4111-8111-111111111111/'
    && $alert19['rack'] === 'R1 / U12'
    && ! str_contains($alert19['text'], 'UU12')
    && str_contains($alert19['text'], 'R1 / U12')
    && str_contains($alert19['text'], 'https://nb.example.com/dcim/devices/99999999-1111-4111-8111-111111111111/')
    && str_contains($alert19['markdown'], '[Open in Nautobot](https://nb.example.com/dcim/devices/99999999-1111-4111-8111-111111111111/)')
    && ! str_contains($alert19['markdown'], 'UU12'),
    'pr1-1.9: formatAlertContext with real normalizeDevice() sets nautobot_url from ui_url and formats R1 / U12 without double U');

// PR 1.8: WriteAuditStore UTF-8 safe truncation with 'ț' at 300-byte boundary, nested arrays, invalid UTF-8, and unwritable path.
$tmpAudit18 = sys_get_temp_dir().'/nb-pr1-18-'.getmypid().'.jsonl';
@unlink($tmpAudit18);
$utf8CutVal = str_repeat('a', 296).'ț'.str_repeat('b', 40); // 'ț' (2 bytes) straddles byte 297!
$audRes18 = \LibreNMS\Plugins\Nautobot\Services\WriteAuditStore::record(
    (object) ['user_id' => 5, 'username' => 'ops'],
    18,
    'sw-ro-18',
    'update_fields',
    'uuid-18',
    ['custom_fields' => ['owner' => 'old-owner']],
    [
        'notes' => $utf8CutVal,
        'custom_fields' => [
            'description' => str_repeat('ț', 200),
            'api_secret' => 'MUST-STRIP',
        ],
        'bad_utf8' => "prefix-\xFF\xFE-suffix",
    ],
    true,
    str_repeat('ț', 150),
    $tmpAudit18
);
$audRows18 = \LibreNMS\Plugins\Nautobot\Services\WriteAuditStore::recentForDevice(18, 10, $tmpAudit18);
$badAuditPath = sys_get_temp_dir(); // directory path cannot be written with file_put_contents
$audFail18 = \LibreNMS\Plugins\Nautobot\Services\WriteAuditStore::record(
    (object) ['user_id' => 5, 'username' => 'ops'],
    18,
    'sw-ro-18',
    'update_status',
    'uuid-18',
    ['status' => 'Active'],
    ['status' => 'Maintenance'],
    true,
    'Updated',
    $badAuditPath
);
ok(count($audRows18) === 1
    && ($audRes18['audit_saved'] ?? null) === true
    && mb_check_encoding((string) ($audRows18[0]['after']['notes'] ?? ''), 'UTF-8') === true
    && mb_check_encoding((string) ($audRows18[0]['message'] ?? ''), 'UTF-8') === true
    && is_array($audRows18[0]['after']['custom_fields'] ?? null)
    && mb_check_encoding((string) ($audRows18[0]['after']['custom_fields']['description'] ?? ''), 'UTF-8') === true
    && ($audRows18[0]['after']['custom_fields']['api_secret'] ?? '') === '[hidden]'
    && ! str_contains((string) json_encode($audRows18[0]), 'MUST-STRIP')
    && mb_check_encoding((string) ($audRows18[0]['after']['bad_utf8'] ?? ''), 'UTF-8') === true
    && ($audFail18['audit_saved'] ?? null) === false,
    'pr1-1.8: WriteAuditStore preserves multibyte UTF-8 across 300-char cuts, cleans nested arrays/secrets, substitutes invalid UTF-8, and flags audit_saved=false on failure');
@unlink($tmpAudit18);

// PR 1.6: Stack member replacement detection targets specific member UUID/serials and disables Approve when fallback numbering was used.
$vcRecCertain = NautobotDataService::reconcileVirtualChassisSerials(
    [
        ['id' => 'vc-u1', 'vc_position' => 1, 'name' => 'sw-stack-1', 'serial' => 'ABC123', 'ui_url' => ''],
        ['id' => 'vc-u2', 'vc_position' => 2, 'name' => 'sw-stack-2', 'serial' => 'DEF456', 'ui_url' => ''],
        ['id' => 'vc-u3', 'vc_position' => 3, 'name' => 'sw-stack-3', 'serial' => 'GHI789', 'ui_url' => ''],
    ],
    [1 => 'ABC123', 2 => 'DEF456', 3 => 'XYZ987']
);
$rmaCertain = NautobotDataService::detectHardwareReplacement(
    ['id' => 'vc-u1', 'name' => 'sw-stack-1', 'model' => 'OS6860N', 'serial' => 'ABC123'],
    (object) ['hardware' => 'OS6860N', 'serial' => 'ABC123'],
    [],
    $vcRecCertain
);
$vcRecUncertain = NautobotDataService::reconcileVirtualChassisSerials(
    [
        ['id' => 'vc-u1', 'vc_position' => null, 'name' => 'sw-stack-1', 'serial' => 'ABC123', 'ui_url' => ''],
        ['id' => 'vc-u2', 'vc_position' => null, 'name' => 'sw-stack-2', 'serial' => 'GHI789', 'ui_url' => ''],
    ],
    [1 => 'ABC123', 2 => 'XYZ987']
);
$rmaUncertain = NautobotDataService::detectHardwareReplacement(
    ['id' => 'vc-u1', 'name' => 'sw-stack-1', 'model' => 'OS6860N', 'serial' => 'ABC123'],
    (object) ['hardware' => 'OS6860N', 'serial' => 'ABC123'],
    [],
    $vcRecUncertain
);
ok($rmaCertain !== null
    && ($rmaCertain['can_approve'] ?? null) === true
    && is_array($rmaCertain['targets'] ?? null)
    && count($rmaCertain['targets']) === 1
    && ($rmaCertain['targets'][0]['member'] ?? null) === 3
    && ($rmaCertain['targets'][0]['device_uuid'] ?? '') === 'vc-u3'
    && ($rmaCertain['targets'][0]['documented_serial'] ?? '') === 'GHI789'
    && ($rmaCertain['targets'][0]['detected_serial'] ?? '') === 'XYZ987'
    && $rmaUncertain !== null
    && ($rmaUncertain['can_approve'] ?? true) === false
    && ($rmaUncertain['position_uncertain'] ?? false) === true,
    'pr1-1.6: detectHardwareReplacement exposes exact VC member target and disables Approve when fallback numbering is used');

// PR 1.7: createCableFromLldp requires write_safe for local & remote, complete interface lists, and exact interface match.
$mockLldpClient = new class('https://nb.example.com', 'tok') extends NautobotClient {
    public array $posts = [];
    public string $mode = 'unsafe_remote';
    public function listEndpoint(string $path, array $query = []): array {
        if ($path === '/api/dcim/devices/') {
            $name = (string) ($query['name'] ?? '');
            if ($name === 'sw-local.example.com' || $name === 'sw-local') {
                return ['available' => true, 'items' => [[
                    'id' => 'loc-uuid', 'name' => 'sw-local', 'serial' => 'SN-LOC',
                    'status' => ['name' => 'Active'], 'location' => ['id' => 'l1', 'name' => 'HQ'],
                ]], 'count' => 1, 'next' => null, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
            }
            if ($name === 'sw-far') {
                // Only matches via short hostname when caller passed 'sw-far.corp.local' -> write_safe=false!
                return ['available' => true, 'items' => [[
                    'id' => 'far-uuid', 'name' => 'sw-far', 'serial' => 'SN-FAR',
                    'status' => ['name' => 'Active'], 'location' => ['id' => 'l1', 'name' => 'HQ'],
                ]], 'count' => 1, 'next' => null, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
            }
            if ($name === 'sw-far-exact') {
                return ['available' => true, 'items' => [[
                    'id' => 'far-exact-uuid', 'name' => 'sw-far-exact', 'serial' => 'SN-FAR2',
                    'status' => ['name' => 'Active'], 'location' => ['id' => 'l1', 'name' => 'HQ'],
                ]], 'count' => 1, 'next' => null, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
            }
        }
        return ['available' => true, 'items' => [], 'count' => 0, 'next' => null, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
    }
    public function listAll(string $path, array $query = [], int $maxPages = 50, int $maxItems = 10000): array {
        if ($path === '/api/dcim/interfaces/') {
            $dev = (string) ($query['device'] ?? $query['device_id'] ?? '');
            if ($this->mode === 'truncated_ifs' && $dev === 'far-exact-uuid') {
                return ['available' => true, 'items' => [['id' => 'if-f1', 'name' => '1/1/2', 'cable' => null]], 'count' => 500, 'pages' => 2, 'truncated' => true, 'error' => null, 'error_type' => 'incomplete'];
            }
            if ($this->mode === 'failed_ifs' && $dev === 'far-exact-uuid') {
                return ['available' => false, 'items' => [], 'count' => 0, 'pages' => 0, 'truncated' => false, 'error' => 'Nautobot HTTP 500', 'error_type' => 'connection_failed'];
            }
            if ($this->mode === 'fuzzy_if' && $dev === 'far-exact-uuid') {
                return ['available' => true, 'items' => [['id' => 'if-f1', 'name' => 'GigabitEthernet1/1', 'cable' => null]], 'count' => 1, 'pages' => 1, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
            }
            if ($dev === 'loc-uuid') {
                return ['available' => true, 'items' => [['id' => 'if-l1', 'name' => '1/1/1', 'cable' => null]], 'count' => 1, 'pages' => 1, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
            }
            return ['available' => true, 'items' => [['id' => 'if-f1', 'name' => '1/1/2', 'cable' => null]], 'count' => 1, 'pages' => 1, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
        }
        return ['available' => true, 'items' => [], 'count' => 0, 'pages' => 1, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
    }
    public function post(string $path, array $payload = [], bool $useWriteToken = true): array {
        $this->posts[] = ['path' => $path, 'payload' => $payload];
        return ['ok' => true, 'status' => 201, 'data' => ['id' => 'cab-1'], 'error' => null];
    }
};
$lldpSvc = new NautobotDataService($mockLldpClient, new DeviceMatcher($mockLldpClient));
$lnmsLocSafe = (object) ['device_id' => 1, 'hostname' => 'sw-local.example.com', 'sysName' => 'sw-local', 'serial' => 'SN-LOC', 'ip' => ''];
$lnmsLocUnsafe = (object) ['device_id' => 2, 'hostname' => 'sw-local.example.com', 'sysName' => 'sw-local', 'serial' => 'WRONG-SERIAL', 'ip' => ''];
// 1.7a: local match not write_safe (serial conflict)
$r17Local = $lldpSvc->createCableFromLldp($lnmsLocUnsafe, '1/1/1', 'sw-far-exact', '1/1/2');
// 1.7b: remote match not write_safe (short hostname fallback)
$mockLldpClient->mode = 'unsafe_remote';
$r17Remote = $lldpSvc->createCableFromLldp($lnmsLocSafe, '1/1/1', 'sw-far.corp.local', '1/1/2');
// 1.7c: remote interface list truncated
$mockLldpClient->mode = 'truncated_ifs';
$r17Trunc = $lldpSvc->createCableFromLldp($lnmsLocSafe, '1/1/1', 'sw-far-exact', '1/1/2');
// 1.7d: remote interface list failed
$mockLldpClient->mode = 'failed_ifs';
$r17Fail = $lldpSvc->createCableFromLldp($lnmsLocSafe, '1/1/1', 'sw-far-exact', '1/1/2');
// 1.7e: remote interface only matched via non-exact normalized fallback (TenGigabitEthernet1/1 vs GigabitEthernet1/1)
$mockLldpClient->mode = 'fuzzy_if';
$r17Fuzzy = $lldpSvc->createCableFromLldp($lnmsLocSafe, '1/1/1', 'sw-far-exact', 'TenGigabitEthernet1/1');
ok($r17Local['ok'] === false && str_contains($r17Local['message'], 'sw-local')
    && $r17Remote['ok'] === false && str_contains($r17Remote['message'], 'sw-far')
    && $r17Trunc['ok'] === false
    && $r17Fail['ok'] === false
    && $r17Fuzzy['ok'] === false
    && count($mockLldpClient->posts) === 0,
    'pr1-1.7: createCableFromLldp refuses non-write_safe local/remote, truncated/failed interface lists, and non-exact interface matches');

// PR 1.1 & 1.3 pure helpers: LocalDeviceResolver::groupByDeviceId, escapeLike, likeEscapeClause, parseStackMemberSerialRows.
$dupRecs11 = [
    ['nb' => ['id' => 'dup-u1', 'name' => 'dup-sw', 'location' => ['name' => 'HQ']], 'device' => (object) ['device_id' => 10, 'hostname' => 'dup-sw'], 'device_id' => 10, 'matched_by' => 'hostname'],
    ['nb' => ['id' => 'dup-u2', 'name' => 'dup-sw', 'location' => ['name' => 'DC2']], 'device' => (object) ['device_id' => 10, 'hostname' => 'dup-sw'], 'device_id' => 10, 'matched_by' => 'hostname'],
];
$grpUnpinned = LocalDeviceResolver::groupByDeviceId($dupRecs11, []);
$grpPinned = LocalDeviceResolver::groupByDeviceId($dupRecs11, [10 => 'dup-u2']);
$dupSum = isset($grpUnpinned['ambiguous'][10]) ? LocalDeviceResolver::formatDuplicateRecordsSummary($grpUnpinned['ambiguous'][10]['records']) : '';
ok(isset($grpUnpinned['ambiguous'][10]) && empty($grpUnpinned['unique'])
    && str_contains($dupSum, 'dup-u1 [HQ]') && str_contains($dupSum, 'dup-u2 [DC2]')
    && isset($grpPinned['unique'][10]) && ($grpPinned['unique'][10]['nb']['id'] ?? '') === 'dup-u2' && empty($grpPinned['ambiguous']),
    'pr1-1.1: LocalDeviceResolver::groupByDeviceId marks unpinned duplicates ambiguous with IDs/locations and picks pinned UUID');

ok(LocalDeviceResolver::escapeLike('sw_a%b\\c') === 'sw\\_a\\%b\\\\c'
    && LocalDeviceResolver::likeEscapeClause('sqlite') === "ESCAPE '\\'"
    && LocalDeviceResolver::likeEscapeClause('mysql') === "ESCAPE '\\\\'",
    'pr1-1.3: LocalDeviceResolver escapes backslash, percent and underscore for LIKE on SQLite and MariaDB');

$parsedStack = NautobotDataService::parseStackMemberSerialRows([
    (object) ['entPhysicalName' => 'Chassis 1', 'entPhysicalDescr' => 'Switch 1', 'entPhysicalSerialNum' => 'S1', 'entPhysicalParentRelPos' => 1],
    (object) ['entPhysicalName' => 'GenericBox', 'entPhysicalDescr' => 'Chassis', 'entPhysicalSerialNum' => 'S2', 'entPhysicalParentRelPos' => 0],
]);
ok(($parsedStack['serials'][1] ?? '') === 'S1' && empty($parsedStack['uncertain'][1])
    && ($parsedStack['serials'][2] ?? '') === 'S2' && ! empty($parsedStack['uncertain'][2]),
    'pr1-1.6: parseStackMemberSerialRows marks fallback-numbered positions as uncertain');

// =========================================================================
// PR #6 review fixes (points 1–4)
// =========================================================================

// Review 1: parseStackMemberSerialRows reads clear positions first (Cisco C9300 iosxe_c9300.json + AOS7 aos7.json).
$c9300Rows = [
    (object) ['entPhysicalIndex' => 1, 'entPhysicalDescr' => 'c93xx Stack', 'entPhysicalClass' => 'stack', 'entPhysicalName' => 'c93xx Stack', 'entPhysicalSerialNum' => 'FCW2204L050', 'entPhysicalParentRelPos' => -1],
    (object) ['entPhysicalIndex' => 1000, 'entPhysicalDescr' => 'C9300-48P', 'entPhysicalClass' => 'chassis', 'entPhysicalName' => 'Switch 1', 'entPhysicalSerialNum' => 'FCW2204L050', 'entPhysicalParentRelPos' => 0],
];
$c9300Parsed = NautobotDataService::parseStackMemberSerialRows($c9300Rows);
$aos7Rows = [
    (object) ['entPhysicalIndex' => 209, 'entPhysicalDescr' => 'Chassis', 'entPhysicalClass' => 'chassis', 'entPhysicalName' => 'CHASSIS-1', 'entPhysicalSerialNum' => 'U22Q0242', 'entPhysicalParentRelPos' => -1],
    (object) ['entPhysicalIndex' => 210, 'entPhysicalDescr' => 'Chassis', 'entPhysicalClass' => 'chassis', 'entPhysicalName' => 'CHASSIS-2', 'entPhysicalSerialNum' => 'W4580821', 'entPhysicalParentRelPos' => -1],
    (object) ['entPhysicalIndex' => 211, 'entPhysicalDescr' => 'Chassis', 'entPhysicalClass' => 'chassis', 'entPhysicalName' => 'CHASSIS-3', 'entPhysicalSerialNum' => 'W3781723', 'entPhysicalParentRelPos' => -1],
    (object) ['entPhysicalIndex' => 212, 'entPhysicalDescr' => 'Chassis', 'entPhysicalClass' => 'chassis', 'entPhysicalName' => 'CHASSIS-4', 'entPhysicalSerialNum' => 'W3781206', 'entPhysicalParentRelPos' => -1],
];
$aos7Parsed = NautobotDataService::parseStackMemberSerialRows($aos7Rows);
ok($c9300Parsed['serials'] === [1 => 'FCW2204L050'] && $c9300Parsed['uncertain'] === []
    && $aos7Parsed['serials'] === [1 => 'U22Q0242', 2 => 'W4580821', 3 => 'W3781723', 4 => 'W3781206']
    && $aos7Parsed['uncertain'] === [],
    'pr1-rev-1-parse: parseStackMemberSerialRows reads clear positions first for Cisco iosxe_c9300.json and AOS7 aos7.json');

// Review 1: detectHardwareReplacement for VC ignores devices.serial when entPhysical members match; offers only Investigate when entPhysical is empty.
$vcPeersRev1 = [
    ['id' => 'vc-u1', 'vc_position' => 1, 'name' => 'sw-vc-1', 'serial' => 'SN-A1', 'ui_url' => ''],
    ['id' => 'vc-u2', 'vc_position' => 2, 'name' => 'sw-vc-2', 'serial' => 'DEF456', 'ui_url' => ''],
];
$vcRecAllMatch = NautobotDataService::reconcileVirtualChassisSerials($vcPeersRev1, [1 => 'SN-A1', 2 => 'DEF456']);
$rmaMasterMoved = NautobotDataService::detectHardwareReplacement(
    ['id' => 'vc-u1', 'name' => 'sw-vc-1', 'virtual_chassis_id' => 'vc-1', 'model' => 'OS6860N', 'serial' => 'SN-A1'],
    (object) ['hardware' => 'OS6860N', 'serial' => 'DEF456'],
    $vcPeersRev1,
    $vcRecAllMatch
);
$vcRecNoEnt = NautobotDataService::reconcileVirtualChassisSerials($vcPeersRev1, []);
$rmaVcNoEnt = NautobotDataService::detectHardwareReplacement(
    ['id' => 'vc-u1', 'name' => 'sw-vc-1', 'virtual_chassis_id' => 'vc-1', 'model' => 'OS6860N', 'serial' => 'SN-A1'],
    (object) ['hardware' => 'OS6860N', 'serial' => 'DEF456'],
    $vcPeersRev1,
    $vcRecNoEnt
);
$vcRecM2Swap = NautobotDataService::reconcileVirtualChassisSerials($vcPeersRev1, [1 => 'SN-A1', 2 => 'NEW222']);
$rmaMasterMovedAndM2Swap = NautobotDataService::detectHardwareReplacement(
    ['id' => 'vc-u1', 'name' => 'sw-vc-1', 'virtual_chassis_id' => 'vc-1', 'model' => 'OS6860N', 'serial' => 'SN-A1'],
    (object) ['hardware' => 'OS6860N', 'serial' => 'NEW222'],
    $vcPeersRev1,
    $vcRecM2Swap
);
ok($rmaMasterMoved === null
    && $rmaVcNoEnt !== null && ($rmaVcNoEnt['can_approve'] ?? true) === false && ($rmaVcNoEnt['targets'] ?? ['x']) === []
    && $rmaMasterMovedAndM2Swap !== null
    && count($rmaMasterMovedAndM2Swap['targets'] ?? []) === 1
    && ($rmaMasterMovedAndM2Swap['targets'][0]['scope'] ?? '') === 'member'
    && ($rmaMasterMovedAndM2Swap['targets'][0]['member'] ?? 0) === 2
    && ! str_contains(implode(' | ', $rmaMasterMovedAndM2Swap['reasons'] ?? []), 'Serial number changed'),
    'pr1-rev-1-vc-detect: VC compares serials per member only (ignores master failover devices.serial, offers only Investigate when entPhysical is empty)');

// Review 2: WriteAuditStore hides extended secret keys as "[hidden]" and stores only top-level diff keys for local_config_context_data.
$tmpAuditRev2 = sys_get_temp_dir().'/nb-pr1-rev2-'.getmypid().'.jsonl';
@unlink($tmpAuditRev2);
\LibreNMS\Plugins\Nautobot\Services\WriteAuditStore::record(
    (object) ['user_id' => 7, 'username' => 'netops'],
    22,
    'core-sw22',
    'update_fields',
    'uuid-22',
    [
        'custom_fields' => [
            'snmp_community' => 'OldCommVal',
            'ike_PSK' => 'OldPskVal',
            'wifi_Passphrase' => 'OldPassphraseVal',
            'ssl_private_key' => 'OldPrivKeyVal',
            'vendor_API_KEY' => 'OldApiKeyVal',
            'ldap_Credential' => 'OldCredVal',
            'auth_HASH' => 'OldHashVal',
            'owner' => 'TeamA',
        ],
        'local_config_context_data' => [
            'snmp' => ['community' => 'S3cretComm', 'psk' => 'K1'],
            'ntp' => ['10.0.0.1'],
            'legacy_block' => ['password' => 'OldBlockPass'],
        ],
    ],
    [
        'custom_fields' => [
            'snmp_community' => 'NewCommVal',
            'ike_PSK' => 'NewPskVal',
            'wifi_Passphrase' => 'NewPassphraseVal',
            'ssl_private_key' => 'NewPrivKeyVal',
            'vendor_API_KEY' => 'NewApiKeyVal',
            'ldap_Credential' => 'NewCredVal',
            'auth_HASH' => 'NewHashVal',
            'owner' => 'TeamB',
        ],
        'local_config_context_data' => '{"snmp":{"community":"NewS3cretComm","psk":"K2"},"ntp":["10.0.0.1"],"syslog":{"password":"RawJsonPassword"}}',
    ],
    true,
    'Updated',
    $tmpAuditRev2
);
$rawLineRev2 = is_file($tmpAuditRev2) ? (string) file_get_contents($tmpAuditRev2) : '';
$rowRev2 = json_decode(trim($rawLineRev2), true);
@unlink($tmpAuditRev2);
$secretNeedlesRev2 = [
    'S3cretComm', 'NewS3cretComm', 'K1', 'K2', 'OldBlockPass', 'RawJsonPassword', '10.0.0.1',
    'OldCommVal', 'NewCommVal', 'OldPskVal', 'NewPskVal', 'OldPassphraseVal', 'NewPassphraseVal',
    'OldPrivKeyVal', 'NewPrivKeyVal', 'OldApiKeyVal', 'NewApiKeyVal', 'OldCredVal', 'NewCredVal',
    'OldHashVal', 'NewHashVal',
];
$leakedRev2 = array_values(array_filter($secretNeedlesRev2, static fn (string $s): bool => str_contains($rawLineRev2, $s)));
$ctxAfterRev2 = is_array($rowRev2['after']['local_config_context_data'] ?? null) ? $rowRev2['after']['local_config_context_data'] : [];
ok($leakedRev2 === []
    && ($rowRev2['after']['custom_fields']['snmp_community'] ?? '') === '[hidden]'
    && ($rowRev2['after']['custom_fields']['ike_PSK'] ?? '') === '[hidden]'
    && ($rowRev2['after']['custom_fields']['wifi_Passphrase'] ?? '') === '[hidden]'
    && ($rowRev2['after']['custom_fields']['ssl_private_key'] ?? '') === '[hidden]'
    && ($rowRev2['after']['custom_fields']['vendor_API_KEY'] ?? '') === '[hidden]'
    && ($rowRev2['after']['custom_fields']['ldap_Credential'] ?? '') === '[hidden]'
    && ($rowRev2['after']['custom_fields']['auth_HASH'] ?? '') === '[hidden]'
    && ($rowRev2['after']['custom_fields']['owner'] ?? '') === 'TeamB'
    && ($ctxAfterRev2['added'] ?? null) === ['syslog']
    && ($ctxAfterRev2['removed'] ?? null) === ['legacy_block']
    && ($ctxAfterRev2['changed'] ?? null) === ['snmp'],
    'pr1-rev-2: WriteAuditStore masks extended secret keys with [hidden] and logs only top-level diff key names for local_config_context_data');

// Review 3: LocalDeviceResolver::groupByDeviceId lets a single device_map match win over name match; two mapped or two name-only remain ambiguous.
$devObjRev3 = (object) ['device_id' => 30, 'hostname' => 'map-sw.example.com'];
$grpMapWins = LocalDeviceResolver::groupByDeviceId([
    ['nb' => ['id' => 'u-map', 'name' => 'core-official', 'location' => ['name' => 'HQ']], 'device' => $devObjRev3, 'device_id' => 30, 'matched_by' => 'device_map'],
    ['nb' => ['id' => 'u-name', 'name' => 'map-sw.example.com', 'location' => ['name' => 'DC2']], 'device' => $devObjRev3, 'device_id' => 30, 'matched_by' => 'hostname'],
], []);
$grpTwoMapped = LocalDeviceResolver::groupByDeviceId([
    ['nb' => ['id' => 'u-map1', 'name' => 'core-a', 'location' => ['name' => 'HQ']], 'device' => $devObjRev3, 'device_id' => 30, 'matched_by' => 'device_map'],
    ['nb' => ['id' => 'u-map2', 'name' => 'core-b', 'location' => ['name' => 'DC2']], 'device' => $devObjRev3, 'device_id' => 30, 'matched_by' => 'device_map'],
], []);
$grpTwoName = LocalDeviceResolver::groupByDeviceId([
    ['nb' => ['id' => 'u-n1', 'name' => 'map-sw.example.com', 'location' => ['name' => 'HQ']], 'device' => $devObjRev3, 'device_id' => 30, 'matched_by' => 'hostname'],
    ['nb' => ['id' => 'u-n2', 'name' => 'map-sw.example.com', 'location' => ['name' => 'DC2']], 'device' => $devObjRev3, 'device_id' => 30, 'matched_by' => 'hostname'],
], []);
ok(isset($grpMapWins['unique'][30]) && ($grpMapWins['unique'][30]['nb']['id'] ?? '') === 'u-map' && empty($grpMapWins['ambiguous'])
    && isset($grpTwoMapped['ambiguous'][30]) && empty($grpTwoMapped['unique'])
    && isset($grpTwoName['ambiguous'][30]) && empty($grpTwoName['unique']),
    'pr1-rev-3: groupByDeviceId picks single device_map match over name match while keeping two mapped or two name-only records ambiguous');

// =========================================================================
// PR 2a: Wrong Nautobot requests and false results (items 2.2, 2.4, 2.5, 2.6)
// =========================================================================

// PR 2a-2.2: Adapters return exclude_m2m=false only on Nautobot 3.x (never on 2.x).
$v2m2m = (new \LibreNMS\Plugins\Nautobot\Adapters\NautobotV2Adapter())->m2mQueryParams();
$v3m2m = (new \LibreNMS\Plugins\Nautobot\Adapters\NautobotV3Adapter())->m2mQueryParams();
ok($v2m2m === [] && $v3m2m === ['exclude_m2m' => 'false'],
    'pr2a-2.2: NautobotV2Adapter sends no exclude_m2m while NautobotV3Adapter sends exclude_m2m=false');

// PR 2a-2.4: CVE matching by software version ID, no description guessing, null CVSS = "no score", unlinked separate, count before slice 50.
$swV1 = 'aaaa0001-0000-4000-8000-000000000001';
$swV2 = 'aaaa0002-0000-4000-8000-000000000002';
$cveDevs = [
    ['id' => 'd-plat-a', 'name' => 'sw-plat-a', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['id' => 'l1', 'name' => 'HQ'], 'device_type' => ['id' => 'dt-a', 'model' => 'M1', 'manufacturer' => ['name' => 'VendorA']], 'platform' => ['name' => 'PlatA'], 'software_version' => ['id' => $swV1, 'version' => '1.0.0']],
    ['id' => 'd-plat-b', 'name' => 'sw-plat-b', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['id' => 'l1', 'name' => 'HQ'], 'device_type' => ['id' => 'dt-b', 'model' => 'M2', 'manufacturer' => ['name' => 'VendorB']], 'platform' => ['name' => 'PlatB'], 'software_version' => ['id' => $swV2, 'version' => '1.0.0']],
];
$cveList24 = [
    // Low CVSS with "exploited" in description must NOT become Known Exploited.
    ['name' => 'CVE-2026-LOW', 'cvss' => 2.0, 'description' => 'Can be exploited by a local user.', 'affected_softwares' => [['id' => $swV1, 'version' => '1.0.0']], 'custom_fields' => []],
    // Missing CVSS score must stay null ("no score"), not 5.0.
    ['name' => 'CVE-2026-NOSCORE', 'cvss' => null, 'description' => 'No score yet', 'affected_softwares' => [['id' => $swV1, 'version' => '1.0.0']], 'custom_fields' => ['cisa_kev' => true]],
    // Unlinked CVE (no matching device) must NOT appear as "Fleet advisory" in findings.
    ['name' => 'CVE-2026-UNLINKED', 'cvss' => 9.8, 'description' => 'Unlinked', 'affected_softwares' => [['id' => 'other-sw-id', 'version' => '9.9.9']]],
    // Missing affected_softwares key (M2M excluded) must be counted as unknown, not empty fleet advisory.
    ['name' => 'CVE-2026-NOM2M', 'cvss' => 7.5, 'description' => 'Missing m2m'],
];
$cveMeta24 = \LibreNMS\Plugins\Nautobot\Services\SecurityCampaignService::prioritizeCveExposureWithMeta(
    $cveList24,
    $cveDevs,
    [],
    ['l1' => ['country' => 'Romania']],
    'https://nb.example.com',
    static fn (array $n, array $h, string $r): array => ['domain' => 'IT', 'environment' => 'Production'],
    'cisa_kev'
);
$fLow24 = null;
$fNoScore24 = null;
$matchedPlatB = false;
$hasFleetAdv = false;
foreach ($cveMeta24['findings'] ?? [] as $f) {
    if ($f['cve'] === 'CVE-2026-LOW') { $fLow24 = $f; }
    if ($f['cve'] === 'CVE-2026-NOSCORE') { $fNoScore24 = $f; }
    if ($f['device'] === 'sw-plat-b') { $matchedPlatB = true; }
    if ($f['device'] === 'Fleet advisory') { $hasFleetAdv = true; }
}
ok($fLow24 !== null
    && ! in_array('Known Exploited', $fLow24['factors'], true)
    && $fLow24['priority'] === 'P3 Low'
    && $fNoScore24 !== null
    && $fNoScore24['cvss'] === null
    && in_array('no score', $fNoScore24['factors'], true)
    && in_array('Known Exploited', $fNoScore24['factors'], true)
    && $matchedPlatB === false
    && $hasFleetAdv === false
    && ($cveMeta24['unlinked_cves'] ?? -1) === 0
    && ($cveMeta24['not_affecting_cves'] ?? -1) === 1
    && ($cveMeta24['unknown_m2m_cves'] ?? 0) === 1,
    'pr2a-2.4: CVE exposure matches by software ID only, uses custom field for KEV (no description guess), keeps null CVSS as no score, and separates unlinked/not_affecting/unknown CVEs');

// PR 2a-2.4b: CVE & resilience total_findings counted before slicing to 50.
$manyCveDevs = [];
for ($i = 1; $i <= 60; $i++) {
    $manyCveDevs[] = ['id' => "d-{$i}", 'name' => "sw-{$i}", 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['id' => 'l1', 'name' => 'HQ'], 'device_type' => ['id' => 'dt-a', 'model' => 'M1', 'manufacturer' => ['name' => 'V']], 'platform' => ['name' => 'P'], 'software_version' => ['id' => $swV1, 'version' => '1.0.0']];
}
$manyCveMeta = \LibreNMS\Plugins\Nautobot\Services\SecurityCampaignService::prioritizeCveExposureWithMeta(
    [['name' => 'CVE-MANY', 'cvss' => 7.0, 'affected_softwares' => [['id' => $swV1, 'version' => '1.0.0']]]],
    $manyCveDevs,
    [],
    [],
    'https://nb.example.com',
    static fn (array $n, array $h, string $r): array => ['domain' => 'IT', 'environment' => 'Production']
);
$manyCircuits = [];
for ($i = 1; $i <= 55; $i++) {
    $manyCircuits[] = ['location' => "Site-{$i}", 'cid' => "CID-{$i}", 'provider' => 'ISP', 'redundant' => false, 'site_circuit_count' => 1, 'url' => ''];
}
$manyRes = \LibreNMS\Plugins\Nautobot\Services\ResilienceService::buildFleetResilienceAudit($manyCircuits, []);
ok(count($manyCveMeta['findings'] ?? []) === 50 && ($manyCveMeta['total_findings'] ?? 0) === 60
    && count($manyRes['findings'] ?? []) === 50 && ($manyRes['total_findings'] ?? 0) === 55,
    'pr2a-2.4b: CVE exposure and resilience audit report real total_findings before slicing display list to 50');

// PR 2a-2.5: Virtual chassis stack member coverage in buildFleetAudit().
$vcCoveredId = 'vc-cov-1';
$vcUncoveredId = 'vc-unc-1';
$stackNb = [
    ['id' => 'm1', 'name' => 'stk-a-1', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['id' => 'l1', 'name' => 'HQ'], 'virtual_chassis' => ['id' => $vcCoveredId, 'name' => 'stk-a'], 'serial' => 'S-A1', 'rack' => ['id' => 'r1', 'name' => 'R1']],
    ['id' => 'm2', 'name' => 'stk-a-2', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['id' => 'l1', 'name' => 'HQ'], 'virtual_chassis' => ['id' => $vcCoveredId, 'name' => 'stk-a'], 'serial' => 'S-A2', 'rack' => ['id' => 'r1', 'name' => 'R1']],
    ['id' => 'm3', 'name' => 'stk-a-3', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['id' => 'l1', 'name' => 'HQ'], 'virtual_chassis' => ['id' => $vcCoveredId, 'name' => 'stk-a'], 'serial' => '', 'rack' => null],
    // Unmonitored 2-member stack -> must produce EXACTLY ONE monitoring gap.
    ['id' => 'u1', 'name' => 'stk-b-1', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['id' => 'l1', 'name' => 'HQ'], 'virtual_chassis' => ['id' => $vcUncoveredId, 'name' => 'stk-b'], 'serial' => 'S-B1'],
    ['id' => 'u2', 'name' => 'stk-b-2', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['id' => 'l1', 'name' => 'HQ'], 'virtual_chassis' => ['id' => $vcUncoveredId, 'name' => 'stk-b'], 'serial' => 'S-B2'],
];
// Only member 2 of stk-a is monitored in LibreNMS!
$stackLnms = [
    (object) ['device_id' => 10, 'hostname' => 'stk-a-2.example.com', 'sysName' => 'stk-a-2', 'serial' => 'S-A2', 'status' => 1],
];
$stackAudit = NautobotDataService::buildFleetAudit($stackNb, $stackLnms, 'https://nb.example.com');
ok(($stackAudit['coveredStackMembers'] ?? -1) === 2
    && count($stackAudit['monitoringGaps'] ?? []) === 1
    && ($stackAudit['quality']['serial_numbers'] ?? 0) === 80, // 4 of 5 members have serial (member 3 still counts for serial!)
    'pr2a-2.5: matching only member 2 covers whole stack (2 coveredStackMembers), unmatched stack is 1 gap, members still count for serial/rack');

// PR 2a-2.6: buildFleetAudit() uses LocalDeviceResolver order (pinned UUID, device_map, hostname, sysName, short) purely via $context,
// and groups two unpinned/unmapped Nautobot records pointing to the same LibreNMS device as "Two possible matches" (not gap or missing).
$pinUuid26 = 'bbbb0001-0000-4000-8000-000000000001';
$mapUuid26 = 'bbbb0002-0000-4000-8000-000000000002';
$dup1Uuid26 = 'bbbb0003-0000-4000-8000-000000000003';
$dup2Uuid26 = 'bbbb0004-0000-4000-8000-000000000004';
$nb26 = [
    ['id' => $pinUuid26, 'name' => 'nb-diff-pinned', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['id' => 'l1', 'name' => 'HQ'], 'serial' => 'SN-P'],
    ['id' => $mapUuid26, 'name' => 'nb-diff-mapped', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['id' => 'l1', 'name' => 'HQ'], 'serial' => 'SN-M'],
    ['id' => $dup1Uuid26, 'name' => 'dup-sw', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['id' => 'l1', 'name' => 'HQ'], 'serial' => 'SN-D1'],
    ['id' => $dup2Uuid26, 'name' => 'dup-sw', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['id' => 'l2', 'name' => 'DC2'], 'serial' => 'SN-D2'],
];
$lnms26 = [
    (object) ['device_id' => 101, 'hostname' => 'lnms-pinned-name', 'sysName' => '', 'serial' => 'SN-P', 'status' => 1],
    (object) ['device_id' => 102, 'hostname' => 'lnms-mapped-name', 'sysName' => '', 'serial' => 'SN-M', 'status' => 1],
    (object) ['device_id' => 103, 'hostname' => 'dup-sw.example.com', 'sysName' => 'dup-sw', 'serial' => '', 'status' => 1],
];
$audit26 = NautobotDataService::buildFleetAudit($nb26, $lnms26, 'https://nb.example.com', [
    'deviceBindings' => ['101' => $pinUuid26],
    'deviceMap' => ['102' => $mapUuid26],
]);
ok(($audit26['matchedCount'] ?? 0) === 2
    && count($audit26['shadowDevices'] ?? []) === 0
    && count($audit26['monitoringGaps'] ?? []) === 0
    && count($audit26['ambiguousDevices'] ?? []) === 1
    && ($audit26['ambiguousDevices'][0]['device_id'] ?? 0) === 103
    && ($audit26['ambiguousDevices'][0]['reason'] ?? '') === 'Two possible matches',
    'pr2a-2.6: buildFleetAudit resolves pinned UUID and device_map from context without duplicates and shows unpinned duplicate pair once as "Two possible matches"');

// ---------------------------------------------------------------------------
// PR #7 review fixes (items 1–5)
// ---------------------------------------------------------------------------

// Item 1: isCircuitMaintenanceActive() + formatAlertContext() with fixed $now (no real clock).
$fixedNow = strtotime('2027-01-01T12:00:00Z');
assert(is_int($fixedNow));
$mFuture = ['name' => 'Fiber work in June', 'status' => 'CONFIRMED', 'start_time' => '2027-06-10T00:00:00Z', 'end_time' => '2027-06-10T04:00:00Z', 'impact' => 'OUTAGE'];
$mActive = ['name' => 'Core cutover now', 'status' => 'CONFIRMED', 'start_time' => '2027-01-01T10:00:00Z', 'end_time' => '2027-01-01T14:00:00Z', 'impact' => 'DEGRADED'];
$mEnded = ['name' => 'Yesterday work', 'status' => 'CONFIRMED', 'start_time' => '2026-12-31T10:00:00Z', 'end_time' => '2026-12-31T12:00:00Z', 'impact' => 'OUTAGE'];
$mCancelled = ['name' => 'Cancelled work', 'status' => 'CANCELLED', 'start_time' => '2027-01-01T10:00:00Z', 'end_time' => '2027-01-01T14:00:00Z', 'impact' => 'OUTAGE'];
$mRescheduled = ['name' => 'Moved work', 'status' => 'RE-SCHEDULED', 'start_time' => '2027-01-01T10:00:00Z', 'end_time' => '2027-01-01T14:00:00Z', 'impact' => 'OUTAGE'];
$mInProcNoEnd = ['name' => 'Live work no end', 'status' => 'IN-PROCESS', 'start_time' => '2027-01-01T11:00:00Z', 'end_time' => '', 'impact' => 'OUTAGE'];
$mNoImpact = ['name' => 'Paperwork only', 'status' => 'CONFIRMED', 'start_time' => '2027-01-01T10:00:00Z', 'end_time' => '2027-01-01T14:00:00Z', 'impact' => 'NO-IMPACT'];

$hasActiveFn = method_exists(NautobotDataService::class, 'isCircuitMaintenanceActive');
ok($hasActiveFn
    && NautobotDataService::isCircuitMaintenanceActive($mFuture, $fixedNow) === false
    && NautobotDataService::isCircuitMaintenanceActive($mActive, $fixedNow) === true
    && NautobotDataService::isCircuitMaintenanceActive($mEnded, $fixedNow) === false
    && NautobotDataService::isCircuitMaintenanceActive($mCancelled, $fixedNow) === false
    && NautobotDataService::isCircuitMaintenanceActive($mRescheduled, $fixedNow) === false
    && NautobotDataService::isCircuitMaintenanceActive($mInProcNoEnd, $fixedNow) === true
    && NautobotDataService::isCurrentOrFutureCircuitMaintenance($mRescheduled, $fixedNow) === false,
    'pr7-rev-1a: isCircuitMaintenanceActive handles future/active/ended/cancelled/RE-SCHEDULED/IN-PROCESS-no-end with fixed timestamp');

$baseAlertCtx = static fn (array $maints): array => [
    'found' => true,
    'device' => ['name' => 'edge-rtr1', 'location' => 'HQ', 'status' => 'Active'],
    'circuits' => ['maintenances' => $maints],
];
$acFuture = $hasActiveFn ? NautobotDataService::formatAlertContext($baseAlertCtx([$mFuture]), 0, $fixedNow) : ['maintenance' => 'MISSING'];
$acActive = $hasActiveFn ? NautobotDataService::formatAlertContext($baseAlertCtx([$mActive]), 0, $fixedNow) : ['maintenance' => 'MISSING'];
$acEnded = $hasActiveFn ? NautobotDataService::formatAlertContext($baseAlertCtx([$mEnded]), 0, $fixedNow) : ['maintenance' => 'MISSING'];
$acCancelled = $hasActiveFn ? NautobotDataService::formatAlertContext($baseAlertCtx([$mCancelled]), 0, $fixedNow) : ['maintenance' => 'MISSING'];
$acInProc = $hasActiveFn ? NautobotDataService::formatAlertContext($baseAlertCtx([$mInProcNoEnd]), 0, $fixedNow) : ['maintenance' => 'MISSING'];
$acNoImpact = $hasActiveFn ? NautobotDataService::formatAlertContext($baseAlertCtx([$mNoImpact]), 0, $fixedNow) : ['maintenance' => 'MISSING'];
ok($acFuture['maintenance'] === 'None'
    && $acActive['maintenance'] === 'Core cutover now'
    && $acEnded['maintenance'] === 'None'
    && $acCancelled['maintenance'] === 'None'
    && $acInProc['maintenance'] === 'Live work no end'
    && $acNoImpact['maintenance'] === 'None',
    'pr7-rev-1b: formatAlertContext suppresses future, ended, cancelled, and NO-IMPACT maintenances while showing active and IN-PROCESS');

// Item 3: CVE pre-slice P0/P1/with_fix counts, separate unlinked / not_affecting / unknown, and devices_without_software.
$swUsed = 'sw-used-1';
$swOther = 'sw-other-1';
$p0Devs = [];
for ($i = 1; $i <= 80; $i++) {
    $p0Devs[] = [
        'id' => "p0d-{$i}",
        'name' => "fw-edge-{$i}",
        'status' => ['name' => 'Active'],
        'role' => ['name' => 'Firewall'],
        'location' => ['id' => 'l1', 'name' => 'HQ'],
        'device_type' => ['id' => 'dt-fw', 'model' => 'FG', 'manufacturer' => ['name' => 'Fortinet']],
        'platform' => ['name' => 'FortiOS'],
        'software_version' => ['id' => $swUsed, 'version' => '7.4.0'],
    ];
}
$p0Devs[] = [
    'id' => 'nosw-1',
    'name' => 'sw-nosw-1',
    'status' => ['name' => 'Active'],
    'role' => ['name' => 'Switch'],
    'location' => ['id' => 'l1', 'name' => 'HQ'],
    'device_type' => ['id' => 'dt-sw', 'model' => 'M1', 'manufacturer' => ['name' => 'Cisco']],
    'platform' => ['name' => 'IOS'],
    'software_version' => null,
];
$p0CveMeta = \LibreNMS\Plugins\Nautobot\Services\SecurityCampaignService::prioritizeCveExposureWithMeta(
    [
        ['name' => 'CVE-P0-80', 'cvss' => 9.8, 'fix' => '7.4.5', 'custom_fields' => ['is_exploited' => true], 'affected_softwares' => [['id' => $swUsed, 'version' => '7.4.0']]],
        ['name' => 'CVE-UNLINKED', 'cvss' => 7.0, 'affected_softwares' => []],
        ['name' => 'CVE-NOT-AFF', 'cvss' => 8.0, 'affected_softwares' => [['id' => $swOther, 'version' => '9.9.9']]],
        ['name' => 'CVE-UNKNOWN', 'cvss' => 9.0],
    ],
    $p0Devs,
    [],
    [],
    'https://nb.example.com',
    static fn (array $n, array $h, string $r): array => ['domain' => 'OT', 'environment' => 'Production'],
    'is_exploited'
);
ok(count($p0CveMeta['findings']) === 50
    && ($p0CveMeta['total_findings'] ?? 0) === 80
    && ($p0CveMeta['p0_count'] ?? -1) === 80
    && ($p0CveMeta['with_fix_count'] ?? -1) === 80
    && ($p0CveMeta['unlinked_cves'] ?? -1) === 1
    && ($p0CveMeta['not_affecting_cves'] ?? -1) === 1
    && ($p0CveMeta['unknown_m2m_cves'] ?? -1) === 1
    && ($p0CveMeta['devices_without_software'] ?? -1) === 1,
    'pr7-rev-3: prioritizeCveExposureWithMeta computes P0/with_fix before slicing and separates unlinked, not_affecting, unknown, and devices_without_software');

// Item 4: Same name at two sites disambiguated by unique serial, then IP (both directions); no serial & duplicate serial stay ambiguous.
$sameNameNb = [
    ['id' => 'sn-nb-1', 'name' => 'sw1', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['id' => 'l1', 'name' => 'Site A'], 'serial' => 'SN1'],
    ['id' => 'sn-nb-2', 'name' => 'sw1', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['id' => 'l2', 'name' => 'Site B'], 'serial' => 'SN2'],
];
$sameNameLnms = [
    (object) ['device_id' => 201, 'hostname' => 'sw1.a.com', 'sysName' => 'sw1', 'serial' => 'SN1', 'ip' => '10.1.0.1', 'status' => 1],
    (object) ['device_id' => 202, 'hostname' => 'sw1.b.com', 'sysName' => 'sw1', 'serial' => 'SN2', 'ip' => '10.2.0.1', 'status' => 1],
];
$sameNameAudit = NautobotDataService::buildFleetAudit($sameNameNb, $sameNameLnms, 'https://nb.example.com');
ok(($sameNameAudit['matchedCount'] ?? 0) === 2
    && count($sameNameAudit['ambiguousDevices'] ?? []) === 0,
    'pr7-rev-4a: buildFleetAudit disambiguates same-name devices across two sites using unique serial numbers (matched=2)');

$sameNameNoSnNb = [
    ['id' => 'ns-nb-1', 'name' => 'sw1', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['id' => 'l1', 'name' => 'Site A'], 'serial' => ''],
    ['id' => 'ns-nb-2', 'name' => 'sw1', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['id' => 'l2', 'name' => 'Site B'], 'serial' => ''],
];
$sameNameNoSnLnms = [
    (object) ['device_id' => 203, 'hostname' => 'sw1.a.com', 'sysName' => 'sw1', 'serial' => '', 'ip' => '', 'status' => 1],
    (object) ['device_id' => 204, 'hostname' => 'sw1.b.com', 'sysName' => 'sw1', 'serial' => '', 'ip' => '', 'status' => 1],
];
$sameNameNoSnAudit = NautobotDataService::buildFleetAudit($sameNameNoSnNb, $sameNameNoSnLnms, 'https://nb.example.com');
ok(($sameNameNoSnAudit['matchedCount'] ?? -1) === 0
    && count($sameNameNoSnAudit['ambiguousDevices'] ?? []) === 2,
    'pr7-rev-4b: same-name devices without serial or IP remain ambiguous');

$sameNameDupSnNb = [
    ['id' => 'ds-nb-1', 'name' => 'sw1', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['id' => 'l1', 'name' => 'Site A'], 'serial' => 'DUP-SN'],
    ['id' => 'ds-nb-2', 'name' => 'sw1', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['id' => 'l2', 'name' => 'Site B'], 'serial' => 'DUP-SN'],
];
$sameNameDupSnLnms = [
    (object) ['device_id' => 205, 'hostname' => 'sw1.a.com', 'sysName' => 'sw1', 'serial' => 'DUP-SN', 'ip' => '', 'status' => 1],
    (object) ['device_id' => 206, 'hostname' => 'sw1.b.com', 'sysName' => 'sw1', 'serial' => 'DUP-SN', 'ip' => '', 'status' => 1],
];
$sameNameDupSnAudit = NautobotDataService::buildFleetAudit($sameNameDupSnNb, $sameNameDupSnLnms, 'https://nb.example.com');
ok(($sameNameDupSnAudit['matchedCount'] ?? -1) === 0
    && count($sameNameDupSnAudit['ambiguousDevices'] ?? []) === 2,
    'pr7-rev-4c: same-name devices with duplicate serials remain ambiguous');

// Item 5: cve_exploited_custom_field exists in settings blade and docs/configuration.md.
$settingsBladeSrc = (string) file_get_contents(__DIR__.'/../resources/views/settings/index.blade.php');
$configDocSrc = (string) file_get_contents(__DIR__.'/../docs/configuration.md');
ok(str_contains($settingsBladeSrc, 'name="cve_exploited_custom_field"')
    && str_contains($configDocSrc, 'NAUTOBOT_CVE_EXPLOITED_CUSTOM_FIELD'),
    'pr7-rev-5-doc: cve_exploited_custom_field is present in settings UI and docs/configuration.md');

// ---------------------------------------------------------------------------
// PR 2b — Commit A: PR #7 leftovers
// ---------------------------------------------------------------------------

// A2: clear match removed before reporting remaining ambiguous candidates; disjoint partition; order-independent.
$a2NbFwd = [
    ['id' => 'a2-nb-1', 'name' => 'sw1', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['id' => 'l1', 'name' => 'Site A'], 'serial' => 'SN1'],
    ['id' => 'a2-nb-2', 'name' => 'sw1', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['id' => 'l2', 'name' => 'Site B'], 'serial' => ''],
];
$a2LnmsFwd = [
    (object) ['device_id' => 301, 'hostname' => 'sw1.a.com', 'sysName' => 'sw1', 'serial' => 'SN1', 'ip' => '', 'status' => 1],
    (object) ['device_id' => 302, 'hostname' => 'sw1.b.com', 'sysName' => 'sw1', 'serial' => '', 'ip' => '', 'status' => 1],
];
$a2ResFwd = NautobotDataService::buildFleetAudit($a2NbFwd, $a2LnmsFwd, 'https://nb.example.com');
$a2ResRev = NautobotDataService::buildFleetAudit(array_reverse($a2NbFwd), array_reverse($a2LnmsFwd), 'https://nb.example.com');
$a2AmbFwdIds = array_column($a2ResFwd['ambiguousDevices'] ?? [], 'device_id');
$a2AmbRevIds = array_column($a2ResRev['ambiguousDevices'] ?? [], 'device_id');
$a2SumFwd = ($a2ResFwd['matchedCount'] ?? -1) + count($a2ResFwd['shadowDevices'] ?? []) + count($a2ResFwd['ambiguousDevices'] ?? []);
$a2SumRev = ($a2ResRev['matchedCount'] ?? -1) + count($a2ResRev['shadowDevices'] ?? []) + count($a2ResRev['ambiguousDevices'] ?? []);
ok(($a2ResFwd['matchedCount'] ?? -1) === 1
    && $a2AmbFwdIds === [302]
    && $a2SumFwd === count($a2LnmsFwd)
    && ($a2ResRev['matchedCount'] ?? -1) === 1
    && $a2AmbRevIds === [302]
    && $a2SumRev === count($a2LnmsFwd),
    'pr2b-a2: buildFleetAudit removes clearly matched device before listing ambiguous (only sw1.b.com ambiguous), satisfies matched+missing+ambiguous=all, and is order-independent');

// A1 & A3: security.blade.php wording when 0 devices have software, when some lack software, and grey text for not_affecting.
$secSrcA = (string) file_get_contents(__DIR__.'/../resources/views/overview/security.blade.php');
$secWarnStart = strpos($secSrcA, 'class="alert alert-warning"');
$secNotAffPos = strpos($secSrcA, 'not running on your devices');
$secMutedPos = strpos($secSrcA, 'class="text-muted"', $secWarnStart !== false ? $secWarnStart : 0);
ok(str_contains($secSrcA, 'CVE exposure could not be checked')
    && str_contains($secSrcA, 'devices that could be checked')
    && $secWarnStart !== false && $secMutedPos !== false && $secNotAffPos !== false
    && $secMutedPos < $secNotAffPos,
    'pr2b-a1-a3: security.blade.php handles 0/partial devices with software and shows not_affecting as grey text outside alert-warning');

// A4: MCP get_circuit_context always recalculates `active` (never trusts cached value).
$mcpSrcA = (string) file_get_contents(__DIR__.'/../src/Http/Controllers/NautobotMcpController.php');
ok(! str_contains($mcpSrcA, "array_key_exists('active', \$m)")
    && str_contains($mcpSrcA, 'NautobotDataService::isCircuitMaintenanceActive($m)'),
    'pr2b-a4: MCP get_circuit_context always recalculates active instead of returning cached value');

// ---------------------------------------------------------------------------
// PR 2b — Commit B: Honest scores (2.7)
// ---------------------------------------------------------------------------

// B1: DocumentationScoreStore::computeWeightedScore keeps null as null (not measured), excludes its weight,
// keeps short reason, and returns overall=null when nothing is measured.
$wAllNull = \LibreNMS\Plugins\Nautobot\Services\DocumentationScoreStore::computeWeightedScore([
    'device_identity' => null,
    'rack_placement' => null,
    'cable_documentation' => null,
    'device_ownership' => null,
    'lifecycle' => null,
    'management_addressing' => null,
    'compliance_information' => null,
], null, ['compliance_information' => 'Golden Config is not installed.']);
$wCompNull = \LibreNMS\Plugins\Nautobot\Services\DocumentationScoreStore::computeWeightedScore([
    'device_identity' => 100,
    'rack_placement' => null,
    'cable_documentation' => null,
    'device_ownership' => null,
    'lifecycle' => null,
    'management_addressing' => null,
    'compliance_information' => null,
], null, ['compliance_information' => 'Golden Config is not installed.']);
$compCatRow = null;
foreach ($wCompNull['categories'] ?? [] as $row) {
    if (($row['key'] ?? '') === 'compliance_information') {
        $compCatRow = $row;
    }
}
ok($wAllNull['overall'] === null
    && $wCompNull['overall'] === 100
    && $compCatRow !== null
    && $compCatRow['completion'] === null
    && ($compCatRow['reason'] ?? '') === 'Golden Config is not installed.',
    'pr2b-b1: computeWeightedScore returns null overall when nothing is measured, excludes unmeasured weights, and keeps reason');

// B2: buildFleetAudit never falls back cable_documentation or compliance_information to platform_software,
// never reports 0% or 100% when denominator is 0, and counts covered stack members as monitored.
$b2EmptyAudit = NautobotDataService::buildFleetAudit([], [], 'https://nb.example.com');
ok(array_key_exists('device_inventory', $b2EmptyAudit['quality']) && $b2EmptyAudit['quality']['device_inventory'] === null
    && array_key_exists('serial_numbers', $b2EmptyAudit['quality']) && $b2EmptyAudit['quality']['serial_numbers'] === null
    && array_key_exists('overall', $b2EmptyAudit['docAssessment']) && $b2EmptyAudit['docAssessment']['overall'] === null,
    'pr2b-b2a: buildFleetAudit returns null (not 0 or 100) for all scores when there are no devices');

$b2Nb = [
    ['id' => 'b2-m1', 'name' => 'b2-stk-1', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['id' => 'l1', 'name' => 'HQ'], 'virtual_chassis' => ['id' => 'b2-vc', 'name' => 'b2-stk'], 'serial' => 'B2-1', 'platform' => ['name' => 'AOS8']],
    ['id' => 'b2-m2', 'name' => 'b2-stk-2', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['id' => 'l1', 'name' => 'HQ'], 'virtual_chassis' => ['id' => 'b2-vc', 'name' => 'b2-stk'], 'serial' => 'B2-2', 'platform' => ['name' => 'AOS8']],
];
$b2Lnms = [
    (object) ['device_id' => 401, 'hostname' => 'b2-stk-1.example.com', 'sysName' => 'b2-stk-1', 'serial' => 'B2-1', 'status' => 1],
];
$b2Audit = NautobotDataService::buildFleetAudit($b2Nb, $b2Lnms, 'https://nb.example.com', [
    'complianceAvailable' => false,
    'complianceReason' => 'Golden Config is not installed.',
]);
$b2Cats = [];
foreach ($b2Audit['docAssessment']['categories'] ?? [] as $c) {
    $b2Cats[$c['key']] = $c;
}
ok(array_key_exists('cable_documentation', $b2Cats) && $b2Cats['cable_documentation']['completion'] === null
    && array_key_exists('compliance_information', $b2Cats) && $b2Cats['compliance_information']['completion'] === null
    && ($b2Cats['compliance_information']['reason'] ?? '') === 'Golden Config is not installed.'
    && ($b2Audit['siteScores'][0]['monitoring_pct'] ?? 0) === 100,
    'pr2b-b2b: unmeasured cable/compliance categories stay null (never platform_software fallback) and covered stack member counts as monitored');

// ---------------------------------------------------------------------------
// PR 2b — Commit C: Unified work queue & stable keys (2.8)
// ---------------------------------------------------------------------------

// C1: One device with 2 problems counts total_items=2 and device_count=1; stable issue_key ignores text/site/serial changes;
// IssueHistoryStore::extractIssuesFromFleet uses the same list and keys.
$c1AuditA = [
    'driftDevices' => [[
        'device_id' => 501,
        'hostname' => 'c1-sw1.example.com',
        'location' => 'Site Old',
        'region' => 'EMEA',
        'responsible' => 'Alice',
        'issue_types' => ['serial_missing_in_nautobot', 'software_version_mismatch'],
        'drifts' => [
            ['category' => 'serial_missing_in_nautobot', 'field' => 'Serial', 'nautobot' => '', 'librenms' => 'OLD-SN'],
            ['category' => 'software_version_mismatch', 'field' => 'Software', 'nautobot' => '1.0', 'librenms' => '2.0'],
        ],
    ]],
    'monitoringGaps' => [],
    'shadowDevices' => [],
    'ambiguousDevices' => [],
    'siteScores' => [],
];
$c1AuditB = [
    'driftDevices' => [[
        'device_id' => 501,
        'hostname' => 'c1-sw1-renamed.example.com',
        'location' => 'Site New',
        'region' => 'AMER',
        'responsible' => 'Bob',
        'issue_types' => ['serial_missing_in_nautobot', 'software_version_mismatch'],
        'drifts' => [
            ['category' => 'serial_missing_in_nautobot', 'field' => 'Serial', 'nautobot' => '', 'librenms' => 'NEW-SN'],
            ['category' => 'software_version_mismatch', 'field' => 'Software', 'nautobot' => '9.9', 'librenms' => '10.0'],
        ],
    ]],
    'monitoringGaps' => [],
    'shadowDevices' => [],
    'ambiguousDevices' => [],
    'siteScores' => [],
];
$qA = NautobotDataService::buildReconciliationQueue($c1AuditA);
$qB = NautobotDataService::buildReconciliationQueue($c1AuditB);
$keysA = array_column($qA['items'] ?? [], 'issue_key');
$keysB = array_column($qB['items'] ?? [], 'issue_key');
sort($keysA);
sort($keysB);
$extractedC1 = \LibreNMS\Plugins\Nautobot\Services\IssueHistoryStore::extractIssuesFromFleet(['audit' => array_merge($c1AuditA, ['reconciliationQueue' => $qA])]);
ok(($qA['total_items'] ?? -1) === 2
    && ($qA['device_count'] ?? -1) === 1
    && count($keysA) === 2
    && $keysA === $keysB
    && count($extractedC1) === ($qA['total_items'] ?? -1),
    'pr2b-c1: buildReconciliationQueue counts problems (2) separately from devices (1), keeps stable keys across text/site/serial changes, and shares list with IssueHistoryStore');

// C2: Upgrade baseline — v1.29.0 stored rows + changed keys/new categories produce 0 new and 0 gone when isUpgradeBaseline=true.
$v129Existing = [
    'legacy_key_1' => [
        'issue_key' => 'legacy_key_1',
        'issue_type' => 'software_version_mismatch',
        'subject' => 'old-sw',
        'device_id' => 501,
        'url' => '/device/device=501/tab=nautobot/',
        'baseline' => true,
        'miss_count' => 0,
        'first_seen_at' => '2026-12-30 00:00:00',
        'last_seen_at' => '2026-12-31 23:00:00',
        'gone_at' => null,
    ],
];
$v130Current = [
    'software_version_mismatch:501' => [
        'issue_key' => 'software_version_mismatch:501',
        'issue_type' => 'software_version_mismatch',
        'subject' => 'old-sw',
        'device_id' => 501,
        'url' => '/device/device=501/tab=nautobot/',
    ],
    'rack_missing:hq' => [
        'issue_key' => 'rack_missing:hq',
        'issue_type' => 'rack_missing',
        'subject' => 'HQ',
        'device_id' => null,
        'url' => null,
    ],
];
$c2Rec = \LibreNMS\Plugins\Nautobot\Services\IssueHistoryStore::reconcileSnapshot($v129Existing, $v130Current, '2027-01-01 12:00:00', true);
ok(($c2Rec['stats']['new'] ?? -1) === 0
    && ($c2Rec['stats']['gone'] ?? -1) === 0
    && ($c2Rec['stats']['baselined'] ?? -1) === 2,
    'pr2b-c2: upgrade re-baseline marks new/changed keys as baseline=true with 0 new and 0 gone');

// ---------------------------------------------------------------------------
// PR 2b — Commit D: Scoped accepted exceptions (2.9)
// ---------------------------------------------------------------------------

// D1: Exception hides only the exact category + target it names (never other problems on same device) and counts hidden items.
$d1Audit = [
    'driftDevices' => [[
        'device_id' => 601,
        'hostname' => 'd1-sw1.example.com',
        'location' => 'HQ',
        'region' => 'EMEA',
        'responsible' => 'Alice',
        'issue_types' => ['serial_missing_in_nautobot', 'software_version_mismatch'],
        'drifts' => [
            ['category' => 'serial_missing_in_nautobot', 'field' => 'Serial', 'nautobot' => '', 'librenms' => 'SN-1'],
            ['category' => 'software_version_mismatch', 'field' => 'Software', 'nautobot' => '1.0', 'librenms' => '2.0'],
        ],
    ]],
    'monitoringGaps' => [],
    'shadowDevices' => [],
    'ambiguousDevices' => [],
    'siteScores' => [],
    'docAssessment' => [
        'exceptions' => [
            'all' => [[
                'id' => 'exc-d1',
                'target' => 'd1-sw1.example.com',
                'category' => 'serial_missing_in_nautobot',
                'reason' => 'Legacy chassis',
                'owner' => 'Alice',
                'expires_at' => '2099-12-31',
                'status' => 'active',
            ]],
        ],
    ],
];
$d1Queue = NautobotDataService::buildReconciliationQueue($d1Audit);
$d1Types = array_column($d1Queue['items'] ?? [], 'issue_type');
ok(($d1Queue['total_items'] ?? -1) === 1
    && ($d1Queue['suppressed_count'] ?? -1) === 1
    && $d1Types === ['software_version_mismatch'],
    'pr2b-d1: active exception hides only matching category+target, keeps other problems on same device, and reports suppressed_count');

// D2: Expiry uses LibreNMS timezone and is valid until end of that day (23:59:59 local).
$d2StillValid = \LibreNMS\Plugins\Nautobot\Services\DocumentationScoreStore::evaluateExpiry('2027-01-01', strtotime('2027-01-01T21:00:00Z'), 'Europe/Bucharest');
$d2Expired = \LibreNMS\Plugins\Nautobot\Services\DocumentationScoreStore::evaluateExpiry('2027-01-01', strtotime('2027-01-01T22:01:00Z'), 'Europe/Bucharest');
ok($d2StillValid['status'] !== 'expired' && $d2Expired['status'] === 'expired',
    'pr2b-d2: exception expiry uses configured timezone and stays valid through 23:59:59 of that local day');

// ---------------------------------------------------------------------------
// PR 2b — Commit E: Database tables & migrations (2.10)
// ---------------------------------------------------------------------------
$migE = (string) file_get_contents(__DIR__.'/../database/migrations/2027_01_01_000004_create_doc_and_compliance_tables.php');
$healthBladeE = (string) file_get_contents(__DIR__.'/../resources/views/health/index.blade.php');
$readmeE = (string) file_get_contents(__DIR__.'/../README.md');
$tmpBadJson = sys_get_temp_dir().'/nb-damaged-'.uniqid('', true).'.json';
file_put_contents($tmpBadJson, '{not-valid-json');
$badDetected = \LibreNMS\Plugins\Nautobot\Services\DocumentationScoreStore::hasDamagedLegacyFile($tmpBadJson);
$badStillExists = is_file($tmpBadJson) && file_get_contents($tmpBadJson) === '{not-valid-json';
@unlink($tmpBadJson);
ok(str_contains($migE, 'nautobot_doc_exceptions')
    && str_contains($migE, 'nautobot_doc_monthly')
    && str_contains($migE, 'nautobot_compliance_trends')
    && str_contains($healthBladeE, 'Run the plugin migrations')
    && str_contains($readmeE, './lnms migrate')
    && $badDetected === $tmpBadJson
    && $badStillExists,
    'pr2b-e: doc/compliance migration defines 3 idempotent tables, Health warns on missing tables, README documents ./lnms migrate, and damaged JSON is kept untouched');

// ---------------------------------------------------------------------------
// PR 2b — Commit F: Configuration text access control (2.11)
// ---------------------------------------------------------------------------
$fSecretCtx = [
    'found' => true,
    'device' => ['name' => 'fw-1', 'local_config_context_data' => ['snmp' => 'S3cretCommunity']],
    'contextInfo' => ['enabled' => true, 'config_context' => ['community' => 'S3cretCommunity'], 'dynamic_groups' => []],
    'goldenConfig' => [
        'enabled' => true,
        'installed' => true,
        'items' => [[
            'feature' => 'SNMP',
            'compliant' => false,
            'actual' => 'snmp-server community S3cretCommunity',
            'intended' => 'snmp-server community S3cretCommunity',
            'missing' => 'snmp-server community S3cretCommunity',
            'extra' => 'snmp-server community S3cretCommunity',
            'diff' => '-snmp-server community S3cretCommunity',
        ]],
    ],
    'gcNonCompliant' => [[
        'actual' => 'S3cretCommunity',
        'intended' => 'S3cretCommunity',
        'missing' => 'S3cretCommunity',
        'extra' => 'S3cretCommunity',
    ]],
];
$hasRedactFn = method_exists(NautobotDataService::class, 'redactConfigText');
$redactedF = $hasRedactFn ? NautobotDataService::redactConfigText($fSecretCtx) : $fSecretCtx;
$redactedJsonF = (string) json_encode($redactedF);
$origJsonF = (string) json_encode($fSecretCtx);
ok($hasRedactFn
    && ! str_contains($redactedJsonF, 'S3cretCommunity')
    && str_contains($origJsonF, 'S3cretCommunity')
    && ! empty($redactedF['contextInfo']['config_context_redacted'])
    && ! empty($redactedF['goldenConfig']['items'][0]['redacted']),
    'pr2b-f1: redactConfigText strips S3cretCommunity from config_context, local_config_context_data, actual, intended, missing, extra, diff, and gcNonCompliant without mutating cached copy');

$hasCanViewCfg = method_exists(\LibreNMS\Plugins\Nautobot\Services\SettingsStore::class, 'canViewConfigText');
ok($hasCanViewCfg
    && \LibreNMS\Plugins\Nautobot\Services\SettingsStore::canViewConfigText(null, true) === false
    && \LibreNMS\Plugins\Nautobot\Services\SettingsStore::canViewConfigText(null, false) === false
    && \LibreNMS\Plugins\Nautobot\Services\SettingsStore::get('config_text_access', 'missing') === 'admin'
    && \LibreNMS\Plugins\Nautobot\Services\SettingsStore::get('api_allow_config_text', true) === false,
    'pr2b-f2: config_text_access defaults to admin and API token without user gets no configuration text by default');

// ---------------------------------------------------------------------------
// PR #8 review fixes (points 1–8)
// ---------------------------------------------------------------------------

// Point 1: missing_lines and extra_lines computed before redaction; settings form sends hidden 0 before api_allow_config_text checkbox; global_read option exists.
$p1Ctx = [
    'goldenConfig' => [
        'enabled' => true,
        'installed' => true,
        'items' => [[
            'feature' => 'SNMP',
            'compliant' => false,
            'actual' => "line1\nline2\nline3",
            'intended' => "line1",
            'missing' => "m1\nm2",
            'extra' => "e1\ne2\ne3",
            'diff' => "-m1\n+e1",
        ]],
    ],
];
$p1Red = NautobotDataService::redactConfigText($p1Ctx);
$settingsSrcP1 = (string) file_get_contents(__DIR__.'/../resources/views/settings/index.blade.php');
ok(($p1Red['goldenConfig']['items'][0]['missing_lines'] ?? -1) === 2
    && ($p1Red['goldenConfig']['items'][0]['extra_lines'] ?? -1) === 3
    && str_contains($settingsSrcP1, 'type="hidden" name="api_allow_config_text" value="0"')
    && str_contains($settingsSrcP1, 'value="global_read"'),
    'pr8-rev-1: redactConfigText counts missing/extra lines before clearing, settings form sends hidden 0 for api_allow_config_text, and offers global_read');

// Point 2: legacy exception category translation.
$hasTransFn = method_exists(\LibreNMS\Plugins\Nautobot\Services\DocumentationScoreStore::class, 'translateLegacyCategory');
ok($hasTransFn
    && \LibreNMS\Plugins\Nautobot\Services\DocumentationScoreStore::translateLegacyCategory('Rack placement') === 'rack_missing'
    && \LibreNMS\Plugins\Nautobot\Services\DocumentationScoreStore::translateLegacyCategory('Serial') === 'serial_missing_in_nautobot'
    && \LibreNMS\Plugins\Nautobot\Services\DocumentationScoreStore::translateLegacyCategory('Management IP') === 'ip_missing'
    && \LibreNMS\Plugins\Nautobot\Services\DocumentationScoreStore::translateLegacyCategory('Totally Unknown') === null,
    'pr8-rev-2: translateLegacyCategory maps known old labels and returns null for unclear ones');

// Point 3: buildFleetSiteReadiness returns state=passed|failed|not_measured and Ready needs >=4 measured checks.
$p3Read = NautobotDataService::buildFleetSiteReadiness([
    ['site' => 'HQ', 'region' => 'EMEA', 'responsible' => 'Alice', 'monitoring_pct' => 100, 'serial_pct' => 100, 'ip_pct' => 100, 'rack_pct' => 100, 'lifecycle_pct' => 100, 'score' => 100],
]);
$p3Checks = $p3Read[0]['checks'] ?? [];
ok(($p3Checks['backup_coverage']['state'] ?? '') === 'not_measured'
    && ($p3Checks['redundant_uplinks']['state'] ?? '') === 'not_measured'
    && ($p3Checks['firmware_compliance']['state'] ?? '') === 'not_measured'
    && ($p3Checks['monitoring_coverage']['state'] ?? '') === 'passed',
    'pr8-rev-3: buildFleetSiteReadiness marks backup/uplinks/firmware as not_measured when no real source data is supplied');

// Point 4: serial_unavailable_snmp and unknown categories ("Other difference") are never dropped from queue.
$p4Q = NautobotDataService::buildReconciliationQueue([
    'driftDevices' => [[
        'device_id' => 701,
        'hostname' => 'p4-sw.example.com',
        'location' => 'HQ',
        'region' => 'EMEA',
        'responsible' => 'Alice',
        'issue_types' => ['serial_unavailable_snmp', 'brand_new_future_cat'],
        'drifts' => [],
    ]],
    'monitoringGaps' => [],
    'shadowDevices' => [],
    'ambiguousDevices' => [],
    'siteScores' => [],
]);
$p4Keys = array_column($p4Q['batches'] ?? [], 'key');
ok(in_array('serial_unavailable_snmp', $p4Keys, true)
    && in_array('other_difference', $p4Keys, true)
    && ($p4Q['total_items'] ?? 0) === 2,
    'pr8-rev-4: queue includes serial_unavailable_snmp and routes unknown categories into other_difference');

// Point 6: 3 Nautobot devices (SN1, SN2, no serial) vs 2 LibreNMS (SN1, SN2) -> matched=2, gaps=1, ambiguous=0.
$p6Nb = [
    ['id' => 'p6-1', 'name' => 'sw1', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['id' => 'l1', 'name' => 'A'], 'serial' => 'P6-SN1'],
    ['id' => 'p6-2', 'name' => 'sw1', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['id' => 'l2', 'name' => 'B'], 'serial' => 'P6-SN2'],
    ['id' => 'p6-3', 'name' => 'sw1', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['id' => 'l3', 'name' => 'C'], 'serial' => ''],
];
$p6Lnms = [
    (object) ['device_id' => 801, 'hostname' => 'sw1.a.com', 'sysName' => 'sw1', 'serial' => 'P6-SN1', 'ip' => '', 'status' => 1],
    (object) ['device_id' => 802, 'hostname' => 'sw1.b.com', 'sysName' => 'sw1', 'serial' => 'P6-SN2', 'ip' => '', 'status' => 1],
];
$p6Audit = NautobotDataService::buildFleetAudit($p6Nb, $p6Lnms, 'https://nb.example.com');
ok(($p6Audit['matchedCount'] ?? -1) === 2
    && count($p6Audit['monitoringGaps'] ?? []) === 1
    && count($p6Audit['ambiguousDevices'] ?? []) === 0,
    'pr8-rev-6: third Nautobot device with no remaining LibreNMS candidates becomes a monitoring gap (never disappears)');

// Point 8: pluralize helper for queue heading.
$ovSrcP8 = (string) file_get_contents(__DIR__.'/../resources/views/overview/index.blade.php');
ok(! str_contains($ovSrcP8, 'problem(s) on') && ! str_contains($ovSrcP8, 'device(s) across'),
    'pr8-rev-8-plural: overview queue heading uses proper singular/plural wording');

// PR 3 unit tests
// pr3-3: classifyFetchStatus distinguishes ok, not_installed, no_permission, failed.
ok(NautobotClient::classifyFetchStatus(200) === 'ok'
    && NautobotClient::classifyFetchStatus(404) === 'not_installed'
    && NautobotClient::classifyFetchStatus(200, 'nautobot_golden_config', ['nautobot_device_lifecycle_mgmt']) === 'not_installed'
    && NautobotClient::classifyFetchStatus(401) === 'no_permission'
    && NautobotClient::classifyFetchStatus(403) === 'no_permission'
    && NautobotClient::classifyFetchStatus(500) === 'failed'
    && NautobotClient::classifyFetchStatus(0) === 'failed',
    'pr3-3: classifyFetchStatus distinguishes ok, not_installed, no_permission, and failed');

// pr3-9: TopologyHistoryStore compares full deduplicated sorted neighbor sets (LLDP+CDP & multi-neighbor).
$t9Base = \LibreNMS\Plugins\Nautobot\Services\TopologyHistoryStore::diffSnapshot(
    [],
    [
        ['local_port' => 'Gi1/0/1', 'remote_device' => 'sw-b', 'remote_port' => 'Gi1/0/2'],
        ['local_port' => 'Gi1/0/1', 'remote_device' => 'sw-a', 'remote_port' => 'Gi1/0/1'],
        ['local_port' => 'Gi1/0/1', 'remote_device' => 'sw-a', 'remote_port' => 'Gi1/0/1'], // duplicate (LLDP+CDP)
    ],
    [],
    '2027-01-01 10:00'
);
$t9Reordered = \LibreNMS\Plugins\Nautobot\Services\TopologyHistoryStore::diffSnapshot(
    $t9Base['state'],
    [
        ['local_port' => 'Gi1/0/1', 'remote_device' => 'sw-a', 'remote_port' => 'Gi1/0/1'],
        ['local_port' => 'Gi1/0/1', 'remote_device' => 'sw-b', 'remote_port' => 'Gi1/0/2'],
    ],
    $t9Base['events'],
    '2027-01-01 11:00'
);
ok(count($t9Reordered['events']) === count($t9Base['events']),
    'pr3-9: TopologyHistoryStore ignores duplicate LLDP+CDP and neighbor ordering without false Peer changed');

// PR 4 unit tests
ok(defined(NautobotDataService::class.'::DYNAMIC_GROUPS_COMPLETE_TTL')
    && NautobotDataService::DYNAMIC_GROUPS_COMPLETE_TTL === 86400
    && defined(NautobotDataService::class.'::DYNAMIC_GROUPS_INCOMPLETE_TTL')
    && NautobotDataService::DYNAMIC_GROUPS_INCOMPLETE_TTL === 300,
    'pr4-2: dynamic-group cache TTL constants are 86400s (24h) complete and 300s (5m) incomplete');

$pr4CommandsDoc = (string) file_get_contents(__DIR__.'/../docs/commands.md');
$pr4CommandsPlain = str_replace('**', '', $pr4CommandsDoc);
ok(preg_match('/--fleet-only[^\n]*(?:does not|do not)\s+rebuild\s+the\s+dynamic-group\s+map/i', $pr4CommandsPlain) === 1
    && preg_match('/--device[^\n]*(?:does not|do not)\s+rebuild\s+the\s+dynamic-group\s+map/i', $pr4CommandsPlain) === 1
    && str_contains($pr4CommandsDoc, 'php artisan nautobot:sync-cache'),
    'pr4-3: docs/commands.md explicitly documents that --fleet-only and --device do not rebuild the dynamic-group map');

// PR 5 unit tests: overview blade distinguishes pagination caps, time limits, dataset errors, and stale partial refresh.
$pr5OverviewBlade = (string) file_get_contents(__DIR__.'/../resources/views/overview/index.blade.php');
ok(str_contains($pr5OverviewBlade, "\$fleet['truncatedDatasets']")
    && str_contains($pr5OverviewBlade, 'pagination cap reached')
    && str_contains($pr5OverviewBlade, "\$fleet['timedOut']")
    && str_contains($pr5OverviewBlade, 'time limit reached')
    && str_contains($pr5OverviewBlade, "\$fleet['partialReasons']")
    && str_contains($pr5OverviewBlade, 'dataset errors')
    && str_contains($pr5OverviewBlade, "\$fleet['stale_partial']")
    && str_contains($pr5OverviewBlade, 'live refresh incomplete'),
    'pr5-ui: overview/index.blade.php renders distinct notices for pagination caps, time limits, dataset errors, and stale partial refreshes');

// URL-change cache guard & settings UI guidance tests.
ok(NautobotDataService::cachedMatchesBaseUrl(['baseUrl' => 'https://10.0.0.1/'], 'https://10.0.0.1') === true
    && NautobotDataService::cachedMatchesBaseUrl(['baseUrl' => 'http://10.0.0.1'], 'http://10.0.0.2') === false
    && NautobotDataService::cachedMatchesBaseUrl(['baseUrl' => 'https://10.0.0.1/old'], 'https://10.0.0.1/new') === false
    && NautobotDataService::cachedMatchesBaseUrl(['found' => true], 'https://10.0.0.2') === true
    && NautobotDataService::cachedMatchesBaseUrl(['baseUrl' => ''], 'https://10.0.0.2') === true,
    'url-change: cachedMatchesBaseUrl rejects mismatched IP/path and allows matching or legacy entries without baseUrl');

ok(str_contains($settingsBlade, "session('nb_err')")
    && str_contains($settingsBlade, "session('nb_ok')")
    && str_contains($settingsBlade, 'Changing host/scheme/port requires entering an API token')
    && str_contains($settingsBlade, 'override')
    && preg_match('/id="nb-url"[^>]*\brequired\b/', $settingsBlade) !== 1,
    'url-change: settings/index.blade.php renders flash alerts, documents URL-change token requirement & .env override, and allows blank URL for .env fallback');

// Mandatory Read-Only API Token / optional Write API Token copy & docs checks.
$configDoc = (string) file_get_contents(__DIR__.'/../docs/configuration.md');
ok(str_contains($settingsBlade, 'Read-Only API Token <small class="text-muted">(required, encrypted at rest)</small>')
    && str_contains($settingsBlade, 'Required for all reads and Test Connection')
    && str_contains($settingsBlade, 'writes fall back to this token when Write API Token is blank')
    && str_contains($settingsBlade, 'does not replace Read-Only API Token')
    && preg_match('/id="nb-token"[^>]*\brequired\b/', $settingsBlade) !== 1
    && preg_match('/name="token"[^>]*\brequired\b/', $settingsBlade) !== 1,
    'token-docs-ui: settings/index.blade.php marks Read-Only API Token required in copy, Write API Token optional, and avoids HTML required attribute on #nb-token');

ok(str_contains($configDoc, '`NAUTOBOT_TOKEN`')
    && str_contains($configDoc, '**Required.**')
    && str_contains($configDoc, 'Leaving this empty leaves the plugin unconfigured even if `NAUTOBOT_WRITE_TOKEN` is set')
    && str_contains($configDoc, '**Optional.**')
    && str_contains($configDoc, 'Does not replace `NAUTOBOT_TOKEN`')
    && str_contains($configDoc, '`admin` (default), `global_read`, or `all_viewers`'),
    'token-docs: docs/configuration.md documents NAUTOBOT_TOKEN required, NAUTOBOT_WRITE_TOKEN optional, and NAUTOBOT_CONFIG_TEXT_ACCESS global_read option');

// LLDP "+ Document in Nautobot" & "Document Selected" inline feedback + XSS safety tests.
$nbStylesSrc = (string) file_get_contents(__DIR__.'/../resources/views/partials/_styles.blade.php');
$lldpDocStart = strpos($devScripts, "const docBtn = e.target.closest ? e.target.closest('[data-nb-lldp-doc]')");
$lldpDocBlock = $lldpDocStart !== false ? substr($devScripts, $lldpDocStart, 1800) : '';
$lldpBulkStart = strpos($devScripts, "document.getElementById('nb-lldp-bulk-btn')?.addEventListener('click'");
$lldpBulkBlock = $lldpBulkStart !== false ? substr($devScripts, $lldpBulkStart, 2400) : '';
ok(str_contains($devBlade, 'id="nb-lldp-bulk-msg"')
    && str_contains($devBlade, 'aria-live="polite"')
    && str_contains($nbStylesSrc, '.nb-lldp-feedback-row')
    && str_contains($nbStylesSrc, '.nb-lldp-inline-msg')
    && $lldpDocBlock !== ''
    && str_contains($lldpDocBlock, 'clearLldpFeedback')
    && str_contains($lldpDocBlock, 'Creating…')
    && str_contains($lldpDocBlock, 'showLldpRowFeedback')
    && str_contains($lldpDocBlock, 'parseJsonSafe')
    && ! str_contains($lldpDocBlock, 'innerHTML')
    && $lldpBulkBlock !== ''
    && str_contains($lldpBulkBlock, 'clearLldpFeedback')
    && str_contains($lldpBulkBlock, 'Documenting…')
    && str_contains($lldpBulkBlock, 'data.errors')
    && str_contains($lldpBulkBlock, 'data.failed')
    && str_contains($lldpBulkBlock, 'parseJsonSafe')
    && ! str_contains($lldpBulkBlock, 'innerHTML'),
    'lldp-feedback: single-row and bulk LLDP document handlers show safe inline feedback (no innerHTML), busy states, stale-error cleanup, and partial bulk failures');

// IP-based LLDP remote neighbor resolution in createCableFromLldp (unambiguous match, ambiguous fail-closed, API error, not found).
$mockIpLldpClient = new class('https://nb.example.com', 'tok') extends NautobotClient {
    public array $posts = [];
    public string $ipMode = 'unique';
    public function listEndpoint(string $path, array $query = []): array {
        if ($path === '/api/dcim/devices/') {
            $name = (string) ($query['name'] ?? '');
            if ($name === 'sw-local.example.com' || $name === 'sw-local') {
                return ['available' => true, 'items' => [[
                    'id' => 'loc-ip-uuid', 'name' => 'sw-local', 'serial' => 'SN-LOC-IP',
                    'status' => ['name' => 'Active'], 'location' => ['id' => 'l1', 'name' => 'HQ'],
                ]], 'count' => 1, 'next' => null, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
            }
            $ipId = (string) ($query['ip_addresses'] ?? '');
            if ($ipId === 'ip-obj-43') {
                if ($this->ipMode === 'unique') {
                    return ['available' => true, 'items' => [[
                        'id' => 'rem-ip-uuid', 'name' => 'sw-ip-peer', 'serial' => 'SN-REM-IP',
                        'primary_ip4' => ['address' => '192.168.4.3/24'],
                        'status' => ['name' => 'Active'], 'location' => ['id' => 'l1', 'name' => 'HQ'],
                    ]], 'count' => 1, 'next' => null, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
                }
                if ($this->ipMode === 'ambiguous') {
                    return ['available' => true, 'items' => [
                        ['id' => 'rem-dup-1', 'name' => 'sw-dup-1', 'primary_ip4' => ['address' => '192.168.4.3/24'], 'status' => ['name' => 'Active']],
                        ['id' => 'rem-dup-2', 'name' => 'sw-dup-2', 'primary_ip4' => ['address' => '192.168.4.3/24'], 'status' => ['name' => 'Active']],
                    ], 'count' => 2, 'next' => null, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
                }
            }
        }
        if ($path === '/api/ipam/ip-addresses/') {
            if ($this->ipMode === 'api_error') {
                return ['available' => false, 'items' => [], 'count' => 0, 'next' => null, 'truncated' => false, 'error' => 'Nautobot HTTP 500', 'error_type' => 'connection_failed'];
            }
            if ($this->ipMode === 'not_found') {
                return ['available' => true, 'items' => [], 'count' => 0, 'next' => null, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
            }
            if ((string) ($query['address'] ?? '') === '192.168.4.3') {
                return ['available' => true, 'items' => [['id' => 'ip-obj-43', 'address' => '192.168.4.3/24']], 'count' => 1, 'next' => null, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
            }
        }
        return ['available' => true, 'items' => [], 'count' => 0, 'next' => null, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
    }
    public function listAll(string $path, array $query = [], int $maxPages = 50, int $maxItems = 10000): array {
        if ($path === '/api/dcim/interfaces/') {
            $dev = (string) ($query['device'] ?? $query['device_id'] ?? '');
            if ($dev === 'loc-ip-uuid') {
                return ['available' => true, 'items' => [['id' => 'if-loc-211', 'name' => '2/1/11', 'cable' => null]], 'count' => 1, 'pages' => 1, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
            }
            if ($dev === 'rem-ip-uuid') {
                return ['available' => true, 'items' => [['id' => 'if-rem-119', 'name' => '1/1/9', 'cable' => null]], 'count' => 1, 'pages' => 1, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
            }
        }
        return ['available' => true, 'items' => [], 'count' => 0, 'pages' => 1, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
    }
    public function post(string $path, array $payload = [], bool $useWriteToken = true): array {
        $this->posts[] = ['path' => $path, 'payload' => $payload];
        return ['ok' => true, 'status' => 201, 'data' => ['id' => 'cab-ip-1'], 'error' => null];
    }
};
$ipLldpSvc = new NautobotDataService($mockIpLldpClient, new DeviceMatcher($mockIpLldpClient));
$lnmsLocalIp = (object) ['device_id' => 10, 'hostname' => 'sw-local.example.com', 'sysName' => 'sw-local', 'serial' => 'SN-LOC-IP', 'ip' => ''];

$mockIpLldpClient->ipMode = 'unique';
$rIpOk = $ipLldpSvc->createCableFromLldp($lnmsLocalIp, '2/1/11', '192.168.4.3', '1/1/9', 'LLDP', 'Planned');

$mockIpLldpClient->ipMode = 'ambiguous';
$rIpAmb = $ipLldpSvc->createCableFromLldp($lnmsLocalIp, '2/1/11', '192.168.4.3', '1/1/9', 'LLDP', 'Planned');

$mockIpLldpClient->ipMode = 'api_error';
$rIpErr = $ipLldpSvc->createCableFromLldp($lnmsLocalIp, '2/1/11', '192.168.4.3', '1/1/9', 'LLDP', 'Planned');

$mockIpLldpClient->ipMode = 'not_found';
$rIpMiss = $ipLldpSvc->createCableFromLldp($lnmsLocalIp, '2/1/11', '192.168.4.3', '1/1/9', 'LLDP', 'Planned');

ok($rIpOk['ok'] === true && count($mockIpLldpClient->posts) === 1
    && $rIpAmb['ok'] === false && str_contains(strtolower($rIpAmb['message']), 'ambiguous')
    && $rIpErr['ok'] === false && str_contains($rIpErr['message'], 'HTTP 500')
    && $rIpMiss['ok'] === false && str_contains($rIpMiss['message'], "Remote device '192.168.4.3' not found in Nautobot."),
    'lldp-ip-lookup: createCableFromLldp resolves unambiguous primary IP, fails closed with clear errors for ambiguous/API-error/not-found IP neighbors');

// Guided "Resolve Device" MVP: structured remote_not_found metadata on createCableFromLldp.
$makeResolveClient = static function (string $baseUrl = 'https://nb.example.com') {
    return new class($baseUrl, 'tok') extends NautobotClient {
        public string $remoteMode = 'not_found';
        public function listEndpoint(string $path, array $query = []): array {
            if ($path === '/api/dcim/devices/') {
                $name = (string) ($query['name'] ?? '');
                if ($name === 'sw-local.example.com' || $name === 'sw-local') {
                    return ['available' => true, 'items' => [[
                        'id' => 'loc-res-uuid', 'name' => 'sw-local', 'serial' => 'SN-LOC-RES',
                        'status' => ['name' => 'Active'], 'location' => ['id' => 'l1', 'name' => 'HQ'],
                    ]], 'count' => 1, 'next' => null, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
                }
                if ($name === 'peer-ambig') {
                    return ['available' => true, 'items' => [
                        ['id' => 'amb-1', 'name' => 'peer-ambig', 'location' => ['name' => 'A']],
                        ['id' => 'amb-2', 'name' => 'peer-ambig', 'location' => ['name' => 'B']],
                    ], 'count' => 2, 'next' => null, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
                }
                if ($name === 'peer-err' && $this->remoteMode === 'api_error') {
                    return ['available' => false, 'items' => [], 'count' => 0, 'next' => null, 'truncated' => false, 'error' => 'Nautobot HTTP 502', 'error_type' => 'connection_failed'];
                }
            }
            return ['available' => true, 'items' => [], 'count' => 0, 'next' => null, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
        }
        public function listAll(string $path, array $query = [], int $maxPages = 50, int $maxItems = 10000): array {
            if ($path === '/api/dcim/interfaces/') {
                return ['available' => true, 'items' => [['id' => 'if-loc-1', 'name' => '1/1/1', 'cable' => null]], 'count' => 1, 'pages' => 1, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
            }
            return ['available' => true, 'items' => [], 'count' => 0, 'pages' => 1, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
        }
    };
};
$resClient = $makeResolveClient('https://nb.example.com');
$resSvc = new NautobotDataService($resClient, new DeviceMatcher($resClient));
$lnmsResLocal = (object) ['device_id' => 10, 'hostname' => 'sw-local.example.com', 'sysName' => 'sw-local', 'serial' => 'SN-LOC-RES', 'ip' => ''];
// 1a: Peer IS in LibreNMS -> remote_not_found + remote_device_id + remote_device_url
$rNotFoundLnms = NautobotDataService::buildRemoteNotFoundResult("Remote device 'peer-in-lnms' not found in Nautobot.", 77, 'peer-in-lnms', 'https://nb.example.com');
// 1b: Peer NOT in LibreNMS -> remote_not_found + nautobot_search_url + nautobot_add_url
$rNotFoundNoLnms = $resSvc->createCableFromLldp($lnmsResLocal, '1/1/1', 'ghost-sw', '1/1/2');
// 1c: API error & ambiguous must NOT return code remote_not_found
$rNotFoundAmbig = $resSvc->createCableFromLldp($lnmsResLocal, '1/1/1', 'peer-ambig', '1/1/2');
$resClient->remoteMode = 'api_error';
$rNotFoundApiErr = $resSvc->createCableFromLldp($lnmsResLocal, '1/1/1', 'peer-err', '1/1/2');
// 1d: Unsafe baseUrl scheme must NOT emit Nautobot action URLs
$unsafeClient = $makeResolveClient('javascript:alert(1)');
$unsafeSvc = new NautobotDataService($unsafeClient, new DeviceMatcher($unsafeClient));
$rNotFoundUnsafeUrl = $unsafeSvc->createCableFromLldp($lnmsResLocal, '1/1/1', 'ghost-sw', '1/1/2');
ok($rNotFoundLnms['ok'] === false
    && ($rNotFoundLnms['code'] ?? '') === 'remote_not_found'
    && ($rNotFoundLnms['remote_device_id'] ?? null) === 77
    && ($rNotFoundLnms['remote_device_url'] ?? '') === '/device/device=77/tab=nautobot/'
    && ($rNotFoundLnms['nautobot_search_url'] ?? null) === null
    && ($rNotFoundLnms['nautobot_add_url'] ?? null) === null
    && ($rNotFoundNoLnms['code'] ?? '') === 'remote_not_found'
    && array_key_exists('remote_device_id', $rNotFoundNoLnms) && $rNotFoundNoLnms['remote_device_id'] === null
    && ($rNotFoundNoLnms['nautobot_search_url'] ?? '') === 'https://nb.example.com/dcim/devices/?q=ghost-sw'
    && ($rNotFoundNoLnms['nautobot_add_url'] ?? '') === 'https://nb.example.com/dcim/devices/add/'
    && ! isset($rNotFoundAmbig['code'])
    && ! isset($rNotFoundApiErr['code'])
    && ($rNotFoundUnsafeUrl['code'] ?? '') === 'remote_not_found'
    && ($rNotFoundUnsafeUrl['nautobot_search_url'] ?? null) === null
    && ($rNotFoundUnsafeUrl['nautobot_add_url'] ?? null) === null,
    'lldp-resolve-device: createCableFromLldp returns structured remote_not_found links safely and omits code on API errors/ambiguity');

// Guided "Resolve Device" MVP: _scripts.blade.php safe inline action links (zero innerHTML, scheme check).
$fbFnStart = strpos($devScripts, 'function showLldpRowFeedback(');
$fbFnBlock = $fbFnStart !== false ? substr($devScripts, $fbFnStart, 2200) : '';
$appendLinkStart = strpos($devScripts, 'function appendSafeLink(');
$appendLinkBlock = $appendLinkStart !== false ? substr($devScripts, $appendLinkStart, 500) : '';
$safeUrlStart = strpos($devScripts, 'function safeActionUrl(');
$safeUrlBlock = $safeUrlStart !== false ? substr($devScripts, $safeUrlStart, 900) : '';
$lldpDocStart2 = strpos($devScripts, "const docBtn = e.target.closest ? e.target.closest('[data-nb-lldp-doc]')");
$lldpDocBlock2 = $lldpDocStart2 !== false ? substr($devScripts, $lldpDocStart2, 1800) : '';
ok($safeUrlBlock !== ''
    && str_contains($safeUrlBlock, "protocol !== 'http:'")
    && str_contains($safeUrlBlock, "protocol !== 'https:'")
    && $appendLinkBlock !== ''
    && str_contains($appendLinkBlock, "createElement('a')")
    && str_contains($appendLinkBlock, 'noopener noreferrer')
    && ! str_contains($appendLinkBlock, 'innerHTML')
    && $fbFnBlock !== ''
    && str_contains($fbFnBlock, 'appendSafeLink')
    && str_contains($fbFnBlock, 'safeActionUrl')
    && str_contains($fbFnBlock, "data.code === 'remote_not_found'")
    && str_contains($fbFnBlock, 'Resolve device…')
    && str_contains($fbFnBlock, 'Search in Nautobot')
    && str_contains($fbFnBlock, 'Open Nautobot add form')
    && ! str_contains($fbFnBlock, 'innerHTML')
    && str_contains($lldpDocBlock2, "showLldpRowFeedback(docBtn, 'err', errText, data)")
    && ! str_contains($lldpDocBlock2, 'innerHTML'),
    'lldp-resolve-device-ui: _scripts.blade.php renders safe DOM-based action links with scheme validation and zero innerHTML');

// Guided "Resolve Device" MVP: buildDeviceProposal hardening (sysName over IP, blank unknown role, guess flags, stack warning).
ok(NautobotDataService::inferDeviceRole('mystery-box-01', 'customos', 'XYZ-99') === '',
    'create-device-hardening: inferDeviceRole leaves unknown devices blank instead of defaulting to Switch');

$stackDet1 = NautobotDataService::detectSuspectedStack(
    (object) ['hostname' => 'sw-acc-01', 'sysName' => 'sw-acc-01', 'hardware' => 'OS6860N', 'os' => 'aos'],
    [
        ['entPhysicalName' => 'Chassis 1', 'entPhysicalDescr' => 'OS6860N', 'entPhysicalSerialNum' => 'SN-1', 'entPhysicalParentRelPos' => 1],
        ['entPhysicalName' => 'Chassis 2', 'entPhysicalDescr' => 'OS6860N', 'entPhysicalSerialNum' => 'SN-2', 'entPhysicalParentRelPos' => 2],
    ]
);
$stackDet2 = NautobotDataService::detectSuspectedStack(
    (object) ['hostname' => 'core-01', 'sysName' => 'core-01', 'hardware' => 'Aruba 6300M VSF Stack', 'os' => 'arubaos-cx'],
    []
);
$stackDetClean = NautobotDataService::detectSuspectedStack(
    (object) ['hostname' => 'svc-01.example.com', 'sysName' => 'svc-01', 'hardware' => 'ProLiant DL380', 'os' => 'linux'],
    [
        ['entPhysicalName' => 'Chassis 1', 'entPhysicalDescr' => 'DL380', 'entPhysicalSerialNum' => 'SN-ONLY', 'entPhysicalParentRelPos' => 1],
    ]
);
ok($stackDet1['suspected'] === true
    && $stackDet2['suspected'] === true
    && $stackDetClean['suspected'] === false,
    'create-device-hardening: detectSuspectedStack catches multi-serial entPhysical and stack/VSF hardware without false-positiving on svc-01');

$propClient = new class('https://nb.example.com', 'tok') extends NautobotClient {
    public function listAll(string $path, array $query = [], int $maxPages = 50, int $maxItems = 10000): array {
        return match ($path) {
            '/api/dcim/device-types/' => ['available' => true, 'items' => [['id' => 'dt-1', 'model' => 'WS-C2960X', 'manufacturer' => ['name' => 'Cisco']]], 'count' => 1, 'pages' => 1, 'truncated' => false, 'error' => null, 'error_type' => 'none'],
            '/api/dcim/platforms/' => ['available' => true, 'items' => [['id' => 'pl-1', 'name' => 'customos']], 'count' => 1, 'pages' => 1, 'truncated' => false, 'error' => null, 'error_type' => 'none'],
            '/api/extras/roles/' => ['available' => true, 'items' => [['id' => 'r-sw', 'name' => 'Switch'], ['id' => 'r-rt', 'name' => 'Router']], 'count' => 2, 'pages' => 1, 'truncated' => false, 'error' => null, 'error_type' => 'none'],
            '/api/dcim/locations/' => ['available' => true, 'items' => [['id' => 'loc-1', 'name' => 'HQ']], 'count' => 1, 'pages' => 1, 'truncated' => false, 'error' => null, 'error_type' => 'none'],
            default => ['available' => true, 'items' => [], 'count' => 0, 'pages' => 1, 'truncated' => false, 'error' => null, 'error_type' => 'none'],
        };
    }
};
$propSvc = new NautobotDataService($propClient, new DeviceMatcher($propClient));
$propRes = $propSvc->buildDeviceProposal((object) [
    'device_id' => 0,
    'hostname' => '10.20.30.40',
    'sysName' => 'mystery-box-01',
    'hardware' => 'WS-C2960X-48LPS-L Stack',
    'os' => 'customos',
    'serial' => 'SN-PROP',
    'location' => 'HQ Building B',
]);
$propIpOnly = $propSvc->buildDeviceProposal((object) [
    'device_id' => 0,
    'hostname' => '10.20.30.41',
    'sysName' => '10.20.30.41',
    'hardware' => 'UnknownBox',
    'os' => 'unknown',
    'serial' => '',
]);
ok(($propRes['proposal']['name'] ?? '') === 'mystery-box-01'
    && ($propRes['proposal']['name_is_ip'] ?? true) === false
    && ($propRes['proposal']['inferred_role'] ?? 'bad') === ''
    && ($propRes['proposal']['role_id'] ?? 'bad') === ''
    && ($propRes['proposal']['suspected_stack'] ?? false) === true
    && ($propRes['prereqs']['device_type_match'] ?? '') === 'guess'
    && ($propRes['prereqs']['platform_match'] ?? '') === 'exact'
    && ($propRes['prereqs']['location_match'] ?? '') === 'guess'
    && ($propIpOnly['proposal']['name'] ?? '') === '10.20.30.41'
    && ($propIpOnly['proposal']['name_is_ip'] ?? false) === true,
    'create-device-hardening: buildDeviceProposal prefers sysName over IP hostname, leaves unknown role blank, labels guesses, and flags IP names & stacks');

// Guided "Resolve Device" MVP: createNautobotDeviceFromProposal IP guard & expanded duplicate checks (name/case/pagination/truncation, serial, IP, V2 adapter, fail-closed).
$dupClient = new class('https://nb.example.com', 'tok') extends NautobotClient {
    public string $mode = 'none';
    public array $posts = [];
    public array $queries = [];
    public function listPage(string $path, array $query = []): array {
        $this->queries[] = ['path' => $path, 'query' => $query];
        if ($path === '/api/dcim/devices/') {
            if ($this->mode === 'name_any_loc' && isset($query['name']) && ! isset($query['location']) && ! isset($query['status'])) {
                return ['available' => true, 'items' => [['id' => 'dup-name-1', 'name' => 'sw-new', 'status' => ['name' => 'Offline'], 'location' => ['name' => 'DC2']]], 'count' => 1, 'next' => null, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
            }
            if ($this->mode === 'name_ci' && isset($query['q']) && strcasecmp((string) $query['q'], 'sw-upper') === 0) {
                return ['available' => true, 'items' => [['id' => 'dup-ci-1', 'name' => 'SW-UPPER', 'status' => ['name' => 'Planned'], 'location' => ['name' => 'BR1']]], 'count' => 1, 'next' => null, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
            }
            if ($this->mode === 'name_ci_page2' && ($query['q'] ?? '') === 'sw1') {
                $offset = (int) ($query['offset'] ?? 0);
                if ($offset === 0) {
                    $p1 = [];
                    for ($i = 1; $i <= 30; $i++) {
                        $p1[] = ['id' => 'sub-'.$i, 'name' => 'asw1-'.$i];
                    }
                    return ['available' => true, 'items' => $p1, 'count' => 31, 'next' => 'https://nb.example.com/api/dcim/devices/?q=sw1&limit=100&offset=100', 'truncated' => false, 'error' => null, 'error_type' => 'none'];
                }
                return ['available' => true, 'items' => [['id' => 'dup-ci-p2', 'name' => 'SW1', 'status' => ['name' => 'Staged']]], 'count' => 31, 'next' => null, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
            }
            if ($this->mode === 'name_ci_truncated' && ($query['q'] ?? '') === 'sw1') {
                $offset = (int) ($query['offset'] ?? 0);
                $nextOffset = $offset + 100;
                return ['available' => true, 'items' => [['id' => 'sub-'.$offset, 'name' => 'asw1-'.$offset]], 'count' => 5000, 'next' => 'https://nb.example.com/api/dcim/devices/?q=sw1&limit=100&offset='.$nextOffset, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
            }
            if ($this->mode === 'v2_text_q_only' && isset($query['q'])) {
                return ['available' => true, 'items' => [['id' => 'false-hit-1', 'name' => '10.0.0.10', 'comments' => 'mentions 10.0.0.1']], 'count' => 1, 'next' => null, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
            }
            if ($this->mode === 'serial_dup' && ($query['serial'] ?? '') === 'SN-DUP-1') {
                return ['available' => true, 'items' => [['id' => 'dup-ser-1', 'name' => 'existing-by-sn', 'serial' => 'SN-DUP-1', 'status' => ['name' => 'Decommissioning']]], 'count' => 1, 'next' => null, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
            }
            if ($this->mode === 'serial_err' && isset($query['serial'])) {
                return ['available' => false, 'items' => [], 'count' => 0, 'next' => null, 'truncated' => false, 'error' => 'HTTP 500', 'error_type' => 'connection_failed'];
            }
        }
        if ($path === '/api/ipam/ip-addresses/') {
            if ($this->mode === 'ip_err') {
                return ['available' => false, 'items' => [], 'count' => 0, 'next' => null, 'truncated' => false, 'error' => 'HTTP 503', 'error_type' => 'connection_failed'];
            }
            if ($this->mode === 'ip_dup' && ($query['address'] ?? '') === '10.99.88.77') {
                return ['available' => true, 'items' => [['id' => 'ip-dup-id', 'address' => '10.99.88.77/24']], 'count' => 1, 'next' => null, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
            }
            if ($this->mode === 'v2_ip_dup' && ($query['address'] ?? '') === '10.0.0.1') {
                return ['available' => true, 'items' => [
                    ['id' => 'ip-wrong', 'address' => '10.0.0.10/24', 'device' => ['id' => 'wrong-dev', 'name' => 'wrong-10']],
                    ['id' => 'ip-real', 'address' => '10.0.0.1/24', 'device' => ['id' => 'v2-dup-dev', 'name' => 'v2-sw-real']],
                ], 'count' => 2, 'next' => null, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
            }
        }
        if ($path === '/api/dcim/interfaces/' && $this->mode === 'ip_dup' && ($query['ip_addresses'] ?? '') === 'ip-dup-id') {
            return ['available' => true, 'items' => [['id' => 'if-dup-1', 'name' => 'Vlan10', 'device' => ['id' => 'dup-ip-dev', 'name' => 'sw-has-ip']]], 'count' => 1, 'next' => null, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
        }
        return ['available' => true, 'items' => [], 'count' => 0, 'next' => null, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
    }
    public function post(string $path, array $payload = [], bool $useWriteToken = true): array {
        $this->posts[] = $payload;
        return ['ok' => true, 'status' => 201, 'data' => ['id' => 'created-ok'], 'error' => null];
    }
};
$dupSvc = new NautobotDataService($dupClient, new DeviceMatcher($dupClient));
$lnmsNoIp = (object) ['device_id' => 0, 'hostname' => 'sw-new', 'ip' => ''];
$lnmsWithIp = (object) ['device_id' => 0, 'hostname' => 'sw-ip-new', 'ip' => '10.99.88.77'];
$lnmsV2Ip = (object) ['device_id' => 0, 'hostname' => 'sw-v2-new', 'ip' => '10.0.0.1'];

$rIpNameRefused = $dupSvc->createNautobotDeviceFromProposal($lnmsNoIp, ['name' => '10.1.2.3', 'device_type' => 'dt-1', 'role' => 'r-1', 'location' => 'l-1']);
$dupClient->mode = 'name_any_loc';
$rDupNameAny = $dupSvc->createNautobotDeviceFromProposal($lnmsNoIp, ['name' => 'sw-new', 'device_type' => 'dt-1', 'role' => 'r-1', 'location' => 'HQ']);
$dupClient->mode = 'name_ci';
$rDupNameCi = $dupSvc->createNautobotDeviceFromProposal($lnmsNoIp, ['name' => 'sw-upper', 'device_type' => 'dt-1', 'role' => 'r-1', 'location' => 'HQ']);
$dupClient->mode = 'name_ci_page2';
$rDupNameCiP2 = $dupSvc->createNautobotDeviceFromProposal($lnmsNoIp, ['name' => 'sw1', 'device_type' => 'dt-1', 'role' => 'r-1', 'location' => 'HQ']);
$dupClient->mode = 'name_ci_truncated';
$rDupNameCiTrunc = $dupSvc->createNautobotDeviceFromProposal($lnmsNoIp, ['name' => 'sw1', 'device_type' => 'dt-1', 'role' => 'r-1', 'location' => 'HQ']);
$dupClient->mode = 'serial_dup';
$rDupSerial = $dupSvc->createNautobotDeviceFromProposal($lnmsNoIp, ['name' => 'sw-clean', 'device_type' => 'dt-1', 'role' => 'r-1', 'location' => 'HQ', 'serial' => 'SN-DUP-1']);
$dupClient->mode = 'serial_err';
$rDupSerialErr = $dupSvc->createNautobotDeviceFromProposal($lnmsNoIp, ['name' => 'sw-clean', 'device_type' => 'dt-1', 'role' => 'r-1', 'location' => 'HQ', 'serial' => 'SN-DUP-1']);
$dupClient->mode = 'ip_dup';
$rDupIp = $dupSvc->createNautobotDeviceFromProposal($lnmsWithIp, ['name' => 'sw-ip-new', 'device_type' => 'dt-1', 'role' => 'r-1', 'location' => 'HQ']);
$dupClient->mode = 'ip_err';
$rDupIpErr = $dupSvc->createNautobotDeviceFromProposal($lnmsWithIp, ['name' => 'sw-ip-new', 'device_type' => 'dt-1', 'role' => 'r-1', 'location' => 'HQ']);
ok($rIpNameRefused['ok'] === false && str_contains(strtolower($rIpNameRefused['message']), 'ip address')
    && $rDupNameAny['ok'] === false && ! empty($rDupNameAny['conflict'])
    && $rDupNameCi['ok'] === false && ! empty($rDupNameCi['conflict'])
    && $rDupNameCiP2['ok'] === false && ! empty($rDupNameCiP2['conflict']) && str_contains($rDupNameCiP2['message'], 'SW1')
    && $rDupNameCiTrunc['ok'] === false && str_contains(strtolower($rDupNameCiTrunc['message']), 'truncated') && str_contains(strtolower($rDupNameCiTrunc['message']), 'duplicate')
    && $rDupSerial['ok'] === false && ! empty($rDupSerial['conflict']) && str_contains($rDupSerial['message'], 'existing-by-sn')
    && $rDupSerialErr['ok'] === false && str_contains(strtolower($rDupSerialErr['message']), 'duplicate')
    && $rDupIp['ok'] === false && ! empty($rDupIp['conflict']) && str_contains($rDupIp['message'], 'sw-has-ip')
    && ($rDupIp['existing_device']['url'] ?? '') === 'https://nb.example.com/dcim/devices/dup-ip-dev/'
    && $rDupIpErr['ok'] === false && str_contains(strtolower($rDupIpErr['message']), 'duplicate')
    && count($dupClient->posts) === 0,
    'create-device-hardening: createNautobotDeviceFromProposal refuses IP names, catches name/case/page2/truncated/serial/non-primary-IP duplicates, and fails closed on API errors');

// Nautobot 2.x adapter IP lookup tests (uses /api/ipam/ip-addresses/?address=<ip>, ignores /api/dcim/devices/?q=<ip> text hits, fails closed on error).
$dupClient->setAdapter(new \LibreNMS\Plugins\Nautobot\Adapters\NautobotV2Adapter());
$dupClient->queries = [];
$dupClient->mode = 'v2_ip_dup';
$rV2IpDup = $dupSvc->createNautobotDeviceFromProposal($lnmsV2Ip, ['name' => 'sw-v2-new', 'device_type' => 'dt-1', 'role' => 'r-1', 'location' => 'HQ']);
$dupClient->mode = 'ip_err';
$rV2IpErr = $dupSvc->createNautobotDeviceFromProposal($lnmsV2Ip, ['name' => 'sw-v2-new', 'device_type' => 'dt-1', 'role' => 'r-1', 'location' => 'HQ']);
$dupClient->mode = 'v2_text_q_only';
$dupClient->queries = [];
$dupClient->posts = [];
$rV2TextNoFalseBlock = $dupSvc->createNautobotDeviceFromProposal($lnmsV2Ip, ['name' => 'sw-v2-new', 'device_type' => 'dt-1', 'role' => 'r-1', 'location' => 'HQ']);
$v2TextCands = $dupSvc->findUnmatchedCandidates((object) ['device_id' => 0, 'hostname' => '10.0.0.1', 'sysName' => '', 'serial' => '', 'ip' => '10.0.0.1']);
$v2UsedDevicesQForIp = false;
foreach ($dupClient->queries as $qq) {
    if ($qq['path'] === '/api/dcim/devices/' && ($qq['query']['q'] ?? '') === '10.0.0.1') {
        $v2UsedDevicesQForIp = true;
    }
}
ok($rV2IpDup['ok'] === false && ! empty($rV2IpDup['conflict']) && str_contains($rV2IpDup['message'], 'v2-sw-real') && ! str_contains($rV2IpDup['message'], 'wrong-10')
    && $rV2IpErr['ok'] === false && str_contains(strtolower($rV2IpErr['message']), 'duplicate')
    && $rV2TextNoFalseBlock['ok'] === true && count($dupClient->posts) === 1
    && count($v2TextCands) === 0
    && ! $v2UsedDevicesQForIp,
    'nautobot-v2-ip-lookup: uses IPAM address lookup with exact canonical match, ignores /api/dcim/devices/?q=<ip> false hits, and fails closed on API error');

// Guided "Resolve Device" MVP: unmatched device candidate matches (serial + non-primary IP, deduped, zero bloat on matched).
$candClient = new class('https://nb.example.com', 'tok') extends NautobotClient {
    public int $candQueries = 0;
    public function listEndpoint(string $path, array $query = []): array {
        if ($path === '/api/dcim/devices/' && isset($query['serial']) && $query['serial'] === 'SN-CAND-1') {
            $this->candQueries++;
            return ['available' => true, 'items' => [
                ['id' => 'cand-sn-1', 'name' => 'nb-renamed-by-serial', 'serial' => 'SN-CAND-1', 'status' => ['name' => 'Active'], 'location' => ['name' => 'HQ']],
            ], 'count' => 1, 'next' => null, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
        }
        if ($path === '/api/ipam/ip-addresses/' && ($query['address'] ?? '') === '10.77.66.55') {
            $this->candQueries++;
            return ['available' => true, 'items' => [['id' => 'ip-cand-55', 'address' => '10.77.66.55/24']], 'count' => 1, 'next' => null, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
        }
        if ($path === '/api/dcim/interfaces/' && ($query['ip_addresses'] ?? '') === 'ip-cand-55') {
            return ['available' => true, 'items' => [
                ['id' => 'if-c1', 'name' => 'Loopback0', 'device' => ['id' => 'cand-sn-1', 'name' => 'nb-renamed-by-serial']],
                ['id' => 'if-c2', 'name' => 'Vlan100', 'device' => ['id' => 'cand-ip-2', 'name' => 'nb-by-nonprimary-ip', 'location' => ['name' => 'DC1']]],
            ], 'count' => 2, 'next' => null, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
        }
        return ['available' => true, 'items' => [], 'count' => 0, 'next' => null, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
    }
};
$candSvc = new NautobotDataService($candClient, new DeviceMatcher($candClient));
$candsFound = $candSvc->findUnmatchedCandidates((object) [
    'device_id' => 0, 'hostname' => 'totally-different-name', 'sysName' => 'other-sys', 'serial' => 'SN-CAND-1', 'ip' => '10.77.66.55',
]);
$candIds = array_column($candsFound, 'id');
ok(count($candsFound) === 2
    && in_array('cand-sn-1', $candIds, true)
    && in_array('cand-ip-2', $candIds, true)
    && ($candsFound[0]['url'] ?? '') === 'https://nb.example.com/dcim/devices/cand-sn-1/',
    'unmatched-candidates: findUnmatchedCandidates returns deduped serial and non-primary IP matches with safe URLs');

// Shadow Devices link fix & Blade UI guards for candidate matches + Create Device hardening.
$overviewBladeSrc = (string) file_get_contents(__DIR__.'/../resources/views/overview/index.blade.php');
ok(str_contains($overviewBladeSrc, "url('/device/device='.\$sd['device_id'].'/tab=nautobot/')")
    && str_contains($devBlade, 'Possible existing matches in Nautobot')
    && strpos($devBlade, 'Possible existing matches in Nautobot') < strpos($devBlade, 'id="nb-propose-panel"')
    && str_contains($devBlade, 'not automatically created or assigned as primary')
    && str_contains($devBlade, 'id="nb-pr-stack-warn"')
    && str_contains($devBlade, 'id="nb-pr-confirm-ip"'),
    'resolve-device-ui: Shadow Devices links to tab=nautobot and unmatched tab shows candidates above Create panel with safety notes');

// =====================================================================
// LLDP false mismatch fix (IP peer resolved via pinned UUID / device_map)
// + safe "Update in Nautobot" reconciliation tests.
// =====================================================================
$lldpAliasCmp = NautobotDataService::compareLldpToCables(
    [
        // 1. Pinned UUID binding matches documented peer UUID + same port -> Matched!
        [
            'local_port' => '2/1/11',
            'remote_device' => '192.168.4.3',
            'remote_port' => '1/1/9',
            'protocol' => 'LLDP',
            'remote_nautobot_uuid' => 'uuid-sw8',
            'remote_explicit_binding' => '1',
            'remote_resolved_via' => 'pinned binding',
        ],
        // 2. Same bound device, DIFFERENT port -> STILL Mismatched!
        [
            'local_port' => '2/1/13',
            'remote_device' => '192.168.4.3',
            'remote_port' => '1/1/12',
            'protocol' => 'LLDP',
            'remote_nautobot_uuid' => 'uuid-sw8',
            'remote_explicit_binding' => '1',
            'remote_resolved_via' => 'pinned binding',
        ],
        // 3. Explicit device_map name matches documented peer name + same port -> Matched!
        [
            'local_port' => '2/1/14',
            'remote_device' => '192.168.4.3',
            'remote_port' => '1/1/14',
            'protocol' => 'LLDP',
            'remote_nautobot_name' => 'switch0-8',
            'remote_explicit_binding' => '1',
            'remote_resolved_via' => 'device map',
        ],
        // 4. Explicit UUID binding points to DIFFERENT device than cable -> Mismatched (must NOT fall back to name)!
        [
            'local_port' => '2/1/15',
            'remote_device' => '192.168.4.3',
            'remote_port' => '1/1/15',
            'protocol' => 'LLDP',
            'remote_nautobot_uuid' => 'uuid-sw8',
            'remote_nautobot_name' => 'switch0-9',
            'remote_explicit_binding' => '1',
            'remote_resolved_via' => 'pinned binding',
        ],
        // 5. Ambiguous / unresolved IP -> Mismatched!
        [
            'local_port' => '2/1/16',
            'remote_device' => '192.168.4.3',
            'remote_port' => '1/1/16',
            'protocol' => 'LLDP',
        ],
        // 6. IPv4 first-octet false-positive guard: 192.168.4.3 must NOT match sw-192!
        [
            'local_port' => '2/1/17',
            'remote_device' => '192.168.4.3',
            'remote_port' => '1/1/17',
            'protocol' => 'LLDP',
        ],
    ],
    [
        ['name' => '2/1/11', 'remote' => 'switch0-8 : 1/1/9', 'remote_device_id' => 'uuid-sw8', 'cable_id' => 'cab-211'],
        ['name' => '2/1/13', 'remote' => 'switch0-8 : 1/1/10', 'remote_device_id' => 'uuid-sw8', 'cable_id' => 'cab-213'],
        ['name' => '2/1/14', 'remote' => 'switch0-8 : 1/1/14', 'remote_device_id' => 'uuid-sw8', 'cable_id' => 'cab-214'],
        ['name' => '2/1/15', 'remote' => 'switch0-9 : 1/1/15', 'remote_device_id' => 'uuid-sw9', 'cable_id' => 'cab-215'],
        ['name' => '2/1/16', 'remote' => 'switch0-8 : 1/1/16', 'remote_device_id' => 'uuid-sw8', 'cable_id' => 'cab-216'],
        ['name' => '2/1/17', 'remote' => 'sw-192 : 1/1/17', 'remote_device_id' => 'uuid-sw192', 'cable_id' => 'cab-217'],
    ]
);
$misByPort = [];
foreach ($lldpAliasCmp['mismatches'] as $mRow) {
    $misByPort[$mRow['local_port']] = $mRow;
}
ok($lldpAliasCmp['matched'] === 2
    && ($lldpAliasCmp['matched_via_alias'] ?? 0) === 2
    && count($lldpAliasCmp['mismatches']) === 4
    && isset($misByPort['2/1/13']) && ($misByPort['2/1/13']['cable_id'] ?? '') === 'cab-213'
    && isset($misByPort['2/1/15']) && ($misByPort['2/1/15']['nautobot_remote_device_id'] ?? '') === 'uuid-sw9'
    && isset($misByPort['2/1/16'])
    && isset($misByPort['2/1/17']),
    'lldp-alias-match: resolves bound IP/device_map peers to Matched, keeps port/UUID mismatches and ambiguous/IP-octet cases Mismatched');

// GraphQL bundle normalization includes remote_device_id for alias-aware LLDP audit.
$gqlAlias = NautobotDataService::normalizeGraphQlDeviceBundle([
    'interfaces' => [
        [
            'id' => 'if-gql-a1',
            'name' => '2/1/11',
            'cable' => ['id' => 'cab-a1', 'label' => 'C-A1'],
            'connected_endpoint' => ['name' => '1/1/9', 'device' => ['id' => 'uuid-sw8', 'name' => 'switch0-8']],
        ],
    ],
], 'https://nautobot.example.com');
ok(($gqlAlias['cables'][0]['remote_device_id'] ?? '') === 'uuid-sw8'
    && ($gqlAlias['cables'][0]['cable_id'] ?? '') === 'cab-a1',
    'lldp-alias-gql: normalizeGraphQlDeviceBundle preserves remote_device_id and cable_id');

// reconcileCableFromLldp: strict Nautobot 3.2.11 flat terminations mock, version gate (<3.2), breakout A1/B1/null-slot/cable_type, timeout safety.
$makeReconcileClient = static function (string $version = '3.2.11') {
    return new class('https://nb.example.com', 'tok', $version) extends NautobotClient {
        public array $patches = [];
        public array $posts = [];
        public array $deletes = [];
        public string $cableMode = 'normal';
        public string $remoteIfMode = 'free';
        public string $remoteDevMode = 'safe';
        public string $remoteListMode = 'complete';
        public string $patchFailMode = 'none'; // 'none' | '400' | 'timeout'
        public bool $allowDelete = false;
        private string $serverVer;
        public function __construct(string $baseUrl, string $readToken, string $serverVer)
        {
            parent::__construct($baseUrl, $readToken, true);
            $this->serverVer = $serverVer;
        }
        public function detectVersion(): string
        {
            return $this->serverVer;
        }
        public function adapter(): \LibreNMS\Plugins\Nautobot\Adapters\NautobotAdapterInterface
        {
            return \LibreNMS\Plugins\Nautobot\Adapters\NautobotV3Adapter::forVersion($this->serverVer);
        }
        public function get(string $path, array $query = []): array
        {
            // Follow-up endpoint GETs (Nautobot 3.2.11 depth=1 returns brief device {id, object_type, url} without name).
            $ifEndpoints = [
                '/api/dcim/interfaces/if-loc-211/' => ['id' => 'if-loc-211', 'name' => '2/1/11', 'device' => ['id' => 'loc-rec-uuid', 'name' => 'sw-local']],
                '/api/dcim/interfaces/if-old-1/' => ['id' => 'if-old-1', 'name' => '1/1/9', 'device' => ['id' => 'old-rem-uuid', 'name' => 'switch0-8']],
                '/api/dcim/interfaces/if-old-2/' => ['id' => 'if-old-2', 'name' => '1/1/10', 'device' => ['id' => 'old-rem-uuid', 'name' => 'switch0-8']],
                '/api/dcim/interfaces/if-other-a/' => ['id' => 'if-other-a', 'name' => '1/1/1', 'device' => ['id' => 'other-uuid', 'name' => 'other-a']],
                '/api/dcim/interfaces/if-other-b/' => ['id' => 'if-other-b', 'name' => '1/1/2', 'device' => ['id' => 'old-rem-uuid', 'name' => 'switch0-8']],
                '/api/circuits/circuit-terminations/ct-1/' => ['id' => 'ct-1', 'term_side' => 'A', 'circuit' => ['cid' => 'ISP-01']],
                '/api/dcim/front-ports/fp-1/' => ['id' => 'fp-1', 'name' => 'FP1', 'device' => ['id' => 'pp-uuid', 'name' => 'patch-01']],
            ];
            if (isset($ifEndpoints[$path])) {
                return ['ok' => true, 'status' => 200, 'error' => null, 'data' => $ifEndpoints[$path]];
            }
            $cabId = '11111111-1111-4111-8111-111111111111';
            $mkIf = static fn (string $id, string $name, string $devId): array => [
                'id' => $id,
                'object_type' => 'dcim.interface',
                'name' => $name,
                'display' => $name,
                'device' => ['id' => $devId, 'object_type' => 'dcim.device', 'url' => 'https://nb.example.com/api/dcim/devices/'.$devId.'/'],
                'cable' => ['id' => $cabId, 'object_type' => 'dcim.cable', 'url' => 'https://nb.example.com/api/dcim/cables/'.$cabId.'/'],
                'generic_foreign_key' => true,
            ];
            if ($path === "/api/dcim/cables/{$cabId}/") {
                // Real Nautobot 3.2.11 depth=1 flat breakout shape: local on A1, unlabelled custom cable_type.
                if ($this->cableMode === 'breakout_a1') {
                    return ['ok' => true, 'status' => 200, 'error' => null, 'data' => [
                        'id' => $cabId,
                        'label' => 'CAB-CUSTOM',
                        'cable_type' => ['id' => 'ct-custom', 'name' => 'Custom-MP', 'a_connectors' => 1, 'b_connectors' => 4, 'total_lanes' => 4],
                        'status' => ['name' => 'Connected'],
                        'termination_a_type' => 'dcim.interface',
                        'termination_a_id' => 'if-loc-211',
                        'termination_b_type' => 'dcim.interface',
                        'termination_b_id' => 'if-old-1',
                        'terminations' => [
                            'a1' => $mkIf('if-loc-211', '2/1/11', 'loc-rec-uuid'),
                            'b1' => $mkIf('if-old-1', '1/1/9', 'old-rem-uuid'),
                            'b2' => $mkIf('if-old-2', '1/1/10', 'old-rem-uuid'),
                            'b3' => null,
                            'b4' => null,
                        ],
                    ]];
                }
                // Real Nautobot 3.2.11 depth=1 flat breakout shape: local on B1 (must NOT rewrite shared A1 trunk!).
                if ($this->cableMode === 'breakout_b1') {
                    return ['ok' => true, 'status' => 200, 'error' => null, 'data' => [
                        'id' => $cabId,
                        'label' => '',
                        'cable_type' => ['id' => 'ct-custom', 'name' => 'Unlabelled', 'a_connectors' => 1, 'b_connectors' => 2, 'total_lanes' => 2],
                        'status' => ['name' => 'Connected'],
                        'termination_a_type' => 'dcim.interface',
                        'termination_a_id' => 'if-old-1',
                        'termination_b_type' => 'dcim.interface',
                        'termination_b_id' => 'if-loc-211',
                        'terminations' => [
                            'a1' => $mkIf('if-old-1', '1/1/9', 'old-rem-uuid'),
                            'b1' => $mkIf('if-loc-211', '2/1/11', 'loc-rec-uuid'),
                            'b2' => null,
                        ],
                    ]];
                }
                // Multi-connector on Side A (`a_connectors: 2`, `a2: null`).
                if ($this->cableMode === 'breakout_side_a') {
                    return ['ok' => true, 'status' => 200, 'error' => null, 'data' => [
                        'id' => $cabId,
                        'label' => '',
                        'cable_type' => ['id' => 'ct-rev', 'name' => 'Custom-Rev', 'a_connectors' => 2, 'b_connectors' => 1, 'total_lanes' => 2],
                        'status' => ['name' => 'Connected'],
                        'terminations' => [
                            'a1' => $mkIf('if-loc-211', '2/1/11', 'loc-rec-uuid'),
                            'a2' => null,
                            'b1' => $mkIf('if-old-1', '1/1/9', 'old-rem-uuid'),
                        ],
                    ]];
                }
                if ($this->cableMode === 'circuit') {
                    return ['ok' => true, 'status' => 200, 'error' => null, 'data' => [
                        'id' => $cabId,
                        'label' => 'CIR-CAB-1',
                        'status' => ['name' => 'Connected'],
                        'terminations' => [
                            'a1' => $mkIf('if-loc-211', '2/1/11', 'loc-rec-uuid'),
                            'b1' => ['id' => 'ct-1', 'object_type' => 'circuits.circuittermination', 'display' => 'ISP-01: Side A', 'circuit' => ['id' => 'circ-1', 'object_type' => 'circuits.circuit', 'url' => 'https://nb.example.com/api/circuits/circuits/circ-1/'], 'cable' => ['id' => $cabId, 'object_type' => 'dcim.cable', 'url' => 'https://nb.example.com/api/dcim/cables/'.$cabId.'/'], 'generic_foreign_key' => true],
                        ],
                    ]];
                }
                if ($this->cableMode === 'frontport') {
                    return ['ok' => true, 'status' => 200, 'error' => null, 'data' => [
                        'id' => $cabId,
                        'label' => 'PP-CAB-1',
                        'status' => ['name' => 'Connected'],
                        'terminations' => [
                            'a1' => $mkIf('if-loc-211', '2/1/11', 'loc-rec-uuid'),
                            'b1' => ['id' => 'fp-1', 'object_type' => 'dcim.frontport', 'name' => 'FP1', 'display' => 'FP1', 'device' => ['id' => 'pp-uuid', 'object_type' => 'dcim.device', 'url' => 'https://nb.example.com/api/dcim/devices/pp-uuid/'], 'cable' => ['id' => $cabId, 'object_type' => 'dcim.cable', 'url' => 'https://nb.example.com/api/dcim/cables/'.$cabId.'/'], 'generic_foreign_key' => true],
                        ],
                    ]];
                }
                if ($this->cableMode === 'foreign') {
                    return ['ok' => true, 'status' => 200, 'error' => null, 'data' => [
                        'id' => $cabId,
                        'label' => 'FOR-1',
                        'status' => ['name' => 'Connected'],
                        'terminations' => [
                            'a1' => $mkIf('if-other-a', '1/1/1', 'other-uuid'),
                            'b1' => $mkIf('if-other-b', '1/1/2', 'old-rem-uuid'),
                        ],
                    ]];
                }
                if ($this->cableMode === 'side_b_local') {
                    return ['ok' => true, 'status' => 200, 'error' => null, 'data' => [
                        'id' => $cabId,
                        'label' => 'CAB-SIDE-B',
                        'type' => 'cat6a',
                        'color' => '2196f3',
                        'length' => 3,
                        'length_unit' => 'm',
                        'status' => ['name' => 'Connected'],
                        'cable_type' => ['id' => 'ct-1to1', 'name' => 'Cat6A', 'a_connectors' => 1, 'b_connectors' => 1, 'total_lanes' => 4],
                        'terminations' => [
                            'a1' => $mkIf('if-old-1', '1/1/9', 'old-rem-uuid'),
                            'b1' => $mkIf('if-loc-211', '2/1/11', 'loc-rec-uuid'),
                        ],
                    ]];
                }
                return ['ok' => true, 'status' => 200, 'error' => null, 'data' => [
                    'id' => $cabId,
                    'label' => 'CAB-211',
                    'type' => 'smf-os2',
                    'color' => 'ffff00',
                    'length' => 10,
                    'length_unit' => 'm',
                    'status' => ['name' => 'Connected'],
                    'cable_type' => ['id' => 'ct-1to1', 'name' => 'SMF OS2 1:1', 'a_connectors' => 1, 'b_connectors' => 1, 'total_lanes' => 4],
                    'terminations' => [
                        'a1' => $mkIf('if-loc-211', '2/1/11', 'loc-rec-uuid'),
                        'b1' => $mkIf('if-old-1', '1/1/9', 'old-rem-uuid'),
                    ],
                ]];
            }
            return ['ok' => false, 'status' => 404, 'error' => 'Not found', 'data' => null];
        }
        public function listEndpoint(string $path, array $query = []): array
        {
            if ($path === '/api/dcim/devices/') {
                $name = (string) ($query['name'] ?? '');
                if ($name === 'sw-local.example.com' || $name === 'sw-local') {
                    return ['available' => true, 'items' => [[
                        'id' => 'loc-rec-uuid', 'name' => 'sw-local', 'serial' => 'SN-LOC-REC',
                        'status' => ['name' => 'Active'],
                    ]], 'count' => 1, 'next' => null, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
                }
                if ($name === 'switch0-9' && $this->remoteDevMode === 'safe') {
                    return ['available' => true, 'items' => [[
                        'id' => 'new-rem-uuid', 'name' => 'switch0-9', 'serial' => 'SN-REM-9',
                        'status' => ['name' => 'Active'],
                    ]], 'count' => 1, 'next' => null, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
                }
                if ($name === 'switch0-9' && $this->remoteDevMode === 'ambiguous') {
                    return ['available' => true, 'items' => [
                        ['id' => 'amb-r1', 'name' => 'switch0-9', 'location' => ['name' => 'A']],
                        ['id' => 'amb-r2', 'name' => 'switch0-9', 'location' => ['name' => 'B']],
                    ], 'count' => 2, 'next' => null, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
                }
                if ($name === 'switch0-9' && $this->remoteDevMode === 'api_error') {
                    return ['available' => false, 'items' => [], 'count' => 0, 'next' => null, 'truncated' => false, 'error' => 'Nautobot HTTP 500', 'error_type' => 'connection_failed'];
                }
                if ($name === 'sw-weak' && $this->remoteDevMode === 'weak') {
                    return ['available' => true, 'items' => [[
                        'id' => 'weak-rem-uuid', 'name' => 'sw-weak',
                    ]], 'count' => 1, 'next' => null, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
                }
            }
            return ['available' => true, 'items' => [], 'count' => 0, 'next' => null, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
        }
        public function listAll(string $path, array $query = [], int $maxPages = 50, int $maxItems = 10000): array
        {
            if ($path === '/api/dcim/interfaces/') {
                $dev = (string) ($query['device'] ?? $query['device_id'] ?? '');
                if ($dev === 'loc-rec-uuid') {
                    return ['available' => true, 'items' => [[
                        'id' => 'if-loc-211', 'name' => '2/1/11',
                        'cable' => ['id' => '11111111-1111-4111-8111-111111111111', 'label' => 'CAB-211'],
                    ]], 'count' => 1, 'pages' => 1, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
                }
                if ($dev === 'new-rem-uuid') {
                    if ($this->remoteListMode === 'truncated') {
                        return ['available' => true, 'items' => [['id' => 'if-new-112', 'name' => '1/1/12', 'cable' => null]], 'count' => 999, 'pages' => 20, 'truncated' => true, 'error' => null, 'error_type' => 'none'];
                    }
                    $cable = $this->remoteIfMode === 'occupied'
                        ? ['id' => 'cab-occ-99', 'label' => 'OCC-99']
                        : null;
                    $ep = $this->remoteIfMode === 'occupied'
                        ? ['name' => 'Gi1/0/5', 'device' => ['name' => 'sw-other']]
                        : null;
                    return ['available' => true, 'items' => [[
                        'id' => 'if-new-112', 'name' => '1/1/12', 'cable' => $cable, 'connected_endpoint' => $ep,
                    ]], 'count' => 1, 'pages' => 1, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
                }
            }
            return ['available' => true, 'items' => [], 'count' => 0, 'pages' => 1, 'truncated' => false, 'error' => null, 'error_type' => 'none'];
        }
        public function patch(string $path, array $payload = []): array
        {
            $this->patches[] = ['path' => $path, 'payload' => $payload];
            if ($this->patchFailMode === 'timeout') {
                return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'cURL error 28: Operation timed out'];
            }
            if ($this->patchFailMode === '400') {
                return ['ok' => false, 'status' => 400, 'data' => null, 'error' => 'Simulated PATCH rejection'];
            }
            // Strict Nautobot 3.2.11 payload validator: reject wrong endpoint, nested keys, object_id, or flat termination_* fields!
            if ($path !== '/api/dcim/cables/11111111-1111-4111-8111-111111111111/') {
                return ['ok' => false, 'status' => 400, 'data' => null, 'error' => 'Invalid termination PATCH endpoint'];
            }
            $terms = $payload['terminations'] ?? null;
            if (! is_array($terms) || count($terms) !== 1 || count($payload) !== 1) {
                return ['ok' => false, 'status' => 400, 'data' => null, 'error' => 'Expected only terminations with a single flat key'];
            }
            $slotKey = array_key_first($terms);
            $val = $terms[$slotKey] ?? null;
            if (! is_string($slotKey) || preg_match('/^[ab]\d+$/', $slotKey) !== 1 || ! is_array($val)
                || ($val['object_type'] ?? '') !== 'dcim.interface' || empty($val['id']) || isset($val['object_id'])) {
                return ['ok' => false, 'status' => 400, 'data' => null, 'error' => 'Invalid Nautobot 3.2.11 termination payload'];
            }
            return ['ok' => true, 'status' => 200, 'data' => ['id' => '11111111-1111-4111-8111-111111111111'], 'error' => null];
        }
        public function post(string $path, array $payload = [], bool $useWriteToken = true): array
        {
            $this->posts[] = ['path' => $path, 'payload' => $payload];
            return ['ok' => false, 'status' => 400, 'data' => null, 'error' => 'Unexpected POST in reconcile test'];
        }
        public function delete(string $path): array
        {
            $this->deletes[] = ['path' => $path];
            if ($this->allowDelete && $path === '/api/dcim/cables/11111111-1111-4111-8111-111111111111/') {
                return ['ok' => true, 'status' => 204, 'data' => null, 'error' => null];
            }
            return ['ok' => false, 'status' => 400, 'data' => null, 'error' => 'Unexpected DELETE in reconcile test'];
        }
    };
};

$lnmsRecLocal = (object) ['device_id' => 10, 'hostname' => 'sw-local.example.com', 'sysName' => 'sw-local', 'serial' => 'SN-LOC-REC', 'ip' => ''];
$cabRecUuid = '11111111-1111-4111-8111-111111111111';

// Happy path: Nautobot 3.2.11 real flat termination PATCH on b1, preserves metadata, zero DELETE/POST.
$recV3 = $makeReconcileClient('3.2.11');
$recV3Svc = new NautobotDataService($recV3, new DeviceMatcher($recV3));
$rRecV3 = $recV3Svc->reconcileCableFromLldp($lnmsRecLocal, '2/1/11', 'switch0-9', '1/1/12', 'LLDP', $cabRecUuid);
ok($rRecV3['ok'] === true
    && ($rRecV3['cable_id'] ?? '') === $cabRecUuid
    && count($recV3->patches) === 1
    && count($recV3->deletes) === 0
    && count($recV3->posts) === 0
    && ($recV3->patches[0]['path'] ?? '') === "/api/dcim/cables/{$cabRecUuid}/"
    && ($recV3->patches[0]['payload'] ?? null) === ['terminations' => ['b1' => ['object_type' => 'dcim.interface', 'id' => 'if-new-112']]]
    && ($rRecV3['before']['label'] ?? '') === 'CAB-211'
    && ($rRecV3['before']['remote_device'] ?? '') === 'switch0-8'
    && ($rRecV3['after']['label'] ?? '') === 'CAB-211'
    && ($rRecV3['after']['remote_device'] ?? '') === 'switch0-9'
    && ($rRecV3['after']['remote_port'] ?? '') === '1/1/12',
    'lldp-reconcile-v3: updates b1 with exact Nautobot 3.2.11 depth=1 flat payload (also ignores total_lanes>1 when connectors=1), preserves metadata, zero DELETE/POST');

// fetchCableDetail & deleteCable ownership work on real Nautobot 3.2.11 depth=1 1:1 cables (with non-null cable on interface).
$recDetail = $recV3Svc->fetchCableDetail($cabRecUuid, $lnmsRecLocal);
$recV3->allowDelete = true;
$recDelOk = $recV3Svc->deleteCable($cabRecUuid, 10, $lnmsRecLocal);
$recV3->cableMode = 'foreign';
$recV3->deletes = [];
$recDelFor = $recV3Svc->deleteCable($cabRecUuid, 10, $lnmsRecLocal);
$recV3->cableMode = 'normal';
ok(($recDetail['ok'] ?? false) === true
    && ($recDetail['cable']['is_breakout'] ?? true) === false
    && ($recDetail['cable']['side_a']['device'] ?? '') === 'sw-local'
    && ($recDetail['cable']['side_a']['device_id'] ?? '') === 'loc-rec-uuid'
    && ($recDetail['cable']['side_a']['termination_id'] ?? '') === 'if-loc-211'
    && ($recDetail['cable']['side_b'][0]['device'] ?? '') === 'switch0-8'
    && ($recDetail['cable']['side_b'][0]['termination_id'] ?? '') === 'if-old-1'
    && ($recDelOk['ok'] ?? false) === true
    && ($recDelFor['ok'] ?? true) === false && ! empty($recDelFor['forbidden']) && count($recV3->deletes) === 0,
    'lldp-3211-depth1-cable-ops: fetchCableDetail and deleteCable ownership succeed on 3.2.11 depth=1 1:1 cables and still refuse foreign cables');

// Happy path: local on Side B1 updates a1 with exact Nautobot 3.2.11 flat payload.
$recV3B = $makeReconcileClient('3.3.2');
$recV3B->cableMode = 'side_b_local';
$recV3BSvc = new NautobotDataService($recV3B, new DeviceMatcher($recV3B));
$rRecV3B = $recV3BSvc->reconcileCableFromLldp($lnmsRecLocal, '2/1/11', 'switch0-9', '1/1/12', 'LLDP', $cabRecUuid);
ok($rRecV3B['ok'] === true
    && count($recV3B->patches) === 1
    && ($recV3B->patches[0]['payload'] ?? null) === ['terminations' => ['a1' => ['object_type' => 'dcim.interface', 'id' => 'if-new-112']]],
    'lldp-reconcile-v3-side-b: updates a1 with exact Nautobot 3.2+ flat payload when local device is on B1');

// Versions < 3.2 (2.4.49, 3.0.0, 3.1.8, unknown 3.x) refuse cleanly BEFORE any write.
$recV2 = $makeReconcileClient('2.4.49');
$rVer24 = (new NautobotDataService($recV2, new DeviceMatcher($recV2)))->reconcileCableFromLldp($lnmsRecLocal, '2/1/11', 'switch0-9', '1/1/12', 'LLDP', $cabRecUuid);
$recV30 = $makeReconcileClient('3.0.0');
$rVer30 = (new NautobotDataService($recV30, new DeviceMatcher($recV30)))->reconcileCableFromLldp($lnmsRecLocal, '2/1/11', 'switch0-9', '1/1/12', 'LLDP', $cabRecUuid);
$recV31 = $makeReconcileClient('3.1.8');
$rVer31 = (new NautobotDataService($recV31, new DeviceMatcher($recV31)))->reconcileCableFromLldp($lnmsRecLocal, '2/1/11', 'switch0-9', '1/1/12', 'LLDP', $cabRecUuid);
$recV3x = $makeReconcileClient('3.x');
$rVer3x = (new NautobotDataService($recV3x, new DeviceMatcher($recV3x)))->reconcileCableFromLldp($lnmsRecLocal, '2/1/11', 'switch0-9', '1/1/12', 'LLDP', $cabRecUuid);
ok($rVer24['ok'] === false && ! empty($rVer24['unsupported_version']) && count($recV2->patches) === 0
    && $rVer30['ok'] === false && ! empty($rVer30['unsupported_version']) && count($recV30->patches) === 0
    && $rVer31['ok'] === false && ! empty($rVer31['unsupported_version']) && count($recV31->patches) === 0
    && $rVer3x['ok'] === false && ! empty($rVer3x['unsupported_version']) && count($recV3x->patches) === 0
    && NautobotDataService::versionSupportsCableTerminationUpdate('3.2.0') === true
    && NautobotDataService::versionSupportsCableTerminationUpdate('3.2.11') === true
    && NautobotDataService::versionSupportsCableTerminationUpdate('3.3.2') === true
    && NautobotDataService::versionSupportsCableTerminationUpdate('2.4.49') === false
    && NautobotDataService::versionSupportsCableTerminationUpdate('3.1.8') === false,
    'lldp-reconcile-version-gate: refuses Nautobot < 3.2 and unknown version before writing');

// Safety refusals (all ZERO writes!), including real 3.2.11 flat breakout shapes for A1, B1, and Side A.
$recRef = $makeReconcileClient('3.2.11');
$recRefSvc = new NautobotDataService($recRef, new DeviceMatcher($recRef));

$recRef->remoteIfMode = 'occupied';
$rOcc = $recRefSvc->reconcileCableFromLldp($lnmsRecLocal, '2/1/11', 'switch0-9', '1/1/12', 'LLDP', $cabRecUuid);
$recRef->remoteIfMode = 'free';

$recRef->cableMode = 'breakout_a1';
$rBoA = $recRefSvc->reconcileCableFromLldp($lnmsRecLocal, '2/1/11', 'switch0-9', '1/1/12', 'LLDP', $cabRecUuid);

$recRef->cableMode = 'breakout_b1';
$rBoB = $recRefSvc->reconcileCableFromLldp($lnmsRecLocal, '2/1/11', 'switch0-9', '1/1/12', 'LLDP', $cabRecUuid);

$recRef->cableMode = 'breakout_side_a';
$rBoSideA = $recRefSvc->reconcileCableFromLldp($lnmsRecLocal, '2/1/11', 'switch0-9', '1/1/12', 'LLDP', $cabRecUuid);

$recRef->cableMode = 'circuit';
$rCir = $recRefSvc->reconcileCableFromLldp($lnmsRecLocal, '2/1/11', 'switch0-9', '1/1/12', 'LLDP', $cabRecUuid);

$recRef->cableMode = 'frontport';
$rFp = $recRefSvc->reconcileCableFromLldp($lnmsRecLocal, '2/1/11', 'switch0-9', '1/1/12', 'LLDP', $cabRecUuid);

$recRef->cableMode = 'foreign';
$rFor = $recRefSvc->reconcileCableFromLldp($lnmsRecLocal, '2/1/11', 'switch0-9', '1/1/12', 'LLDP', $cabRecUuid);
$recRef->cableMode = 'normal';

$rStale = $recRefSvc->reconcileCableFromLldp($lnmsRecLocal, '2/1/11', 'switch0-9', '1/1/12', 'LLDP', '22222222-2222-4222-8222-222222222222');
$rMiss = $recRefSvc->reconcileCableFromLldp($lnmsRecLocal, '2/1/11', 'ghost-sw', '1/1/12', 'LLDP', $cabRecUuid);

$recRef->remoteDevMode = 'ambiguous';
$rAmb = $recRefSvc->reconcileCableFromLldp($lnmsRecLocal, '2/1/11', 'switch0-9', '1/1/12', 'LLDP', $cabRecUuid);

$recRef->remoteDevMode = 'api_error';
$rApiErr = $recRefSvc->reconcileCableFromLldp($lnmsRecLocal, '2/1/11', 'switch0-9', '1/1/12', 'LLDP', $cabRecUuid);

$recRef->remoteDevMode = 'weak';
$rWeak = $recRefSvc->reconcileCableFromLldp($lnmsRecLocal, '2/1/11', 'sw-weak.corp.local', '1/1/12', 'LLDP', $cabRecUuid);

$recRef->remoteDevMode = 'safe';
$recRef->remoteListMode = 'truncated';
$rTrunc = $recRefSvc->reconcileCableFromLldp($lnmsRecLocal, '2/1/11', 'switch0-9', '1/1/12', 'LLDP', $cabRecUuid);

ok($rOcc['ok'] === false && ! empty($rOcc['conflict']) && str_contains($rOcc['message'], 'OCC-99') && str_contains($rOcc['message'], 'sw-other')
    && $rBoA['ok'] === false && str_contains(strtolower($rBoA['message']), 'breakout')
    && $rBoB['ok'] === false && str_contains(strtolower($rBoB['message']), 'breakout')
    && $rBoSideA['ok'] === false && str_contains(strtolower($rBoSideA['message']), 'breakout')
    && $rCir['ok'] === false && str_contains(strtolower($rCir['message']), 'interface')
    && $rFp['ok'] === false && str_contains(strtolower($rFp['message']), 'interface')
    && $rFor['ok'] === false && ! empty($rFor['forbidden'])
    && $rStale['ok'] === false && ! empty($rStale['conflict'])
    && $rMiss['ok'] === false && ($rMiss['code'] ?? '') === 'remote_not_found'
    && $rAmb['ok'] === false && ! isset($rAmb['code'])
    && $rApiErr['ok'] === false && ! isset($rApiErr['code'])
    && $rWeak['ok'] === false && str_contains(strtolower($rWeak['message']), 'write-safe')
    && $rTrunc['ok'] === false && str_contains(strtolower($rTrunc['message']), 'truncated')
    && count($recRef->patches) === 0
    && count($recRef->deletes) === 0
    && count($recRef->posts) === 0,
    'lldp-reconcile-safety: refuses occupied (409), 3.2.11 flat breakout (A1, B1, Side A), circuit, frontport, foreign, stale cable, remote_not_found, ambiguous, API error, weak match, and truncated list with zero writes');

// PATCH 400 vs timeout (status=0): 400 may say unchanged; timeout must say outcome is unknown.
$recFail = $makeReconcileClient('3.2.11');
$recFail->patchFailMode = '400';
$rPatch400 = (new NautobotDataService($recFail, new DeviceMatcher($recFail)))->reconcileCableFromLldp($lnmsRecLocal, '2/1/11', 'switch0-9', '1/1/12', 'LLDP', $cabRecUuid);
$recTimeout = $makeReconcileClient('3.2.11');
$recTimeout->patchFailMode = 'timeout';
$rPatchTimeout = (new NautobotDataService($recTimeout, new DeviceMatcher($recTimeout)))->reconcileCableFromLldp($lnmsRecLocal, '2/1/11', 'switch0-9', '1/1/12', 'LLDP', $cabRecUuid);
ok($rPatch400['ok'] === false
    && str_contains(strtolower($rPatch400['message']), 'unchanged')
    && count($recFail->patches) === 1
    && count($recFail->deletes) === 0
    && $rPatchTimeout['ok'] === false
    && ! str_contains(strtolower($rPatchTimeout['message']), 'unchanged')
    && str_contains(strtolower($rPatchTimeout['message']), 'unknown')
    && count($recTimeout->patches) === 1
    && count($recTimeout->deletes) === 0,
    'lldp-reconcile-patch-fail: single PATCH attempt; 400 reports unchanged while timeout reports unknown outcome');

// Frontend UI checks for Mismatched Links "Update in Nautobot" button & safe DOM feedback.
$lldpUpdStart = strpos($devScripts, "const updBtn = e.target.closest ? e.target.closest('[data-nb-lldp-update]')");
$lldpUpdBlock = $lldpUpdStart !== false ? substr($devScripts, $lldpUpdStart, 2200) : '';
ok(str_contains($devBlade, 'data-nb-lldp-update')
    && str_contains($devBlade, '$wLldpUpdate')
    && str_contains($devBlade, 'supportsCableReconcile')
    && str_contains($devBlade, 'Update in Nautobot')
    && str_contains($devBlade, 'data-nb-cable-id=')
    && str_contains($devScripts, 'const lldpUpdateEndpoint =')
    && $lldpUpdBlock !== ''
    && str_contains($lldpUpdBlock, 'confirm(')
    && str_contains($lldpUpdBlock, 'clearLldpFeedback')
    && str_contains($lldpUpdBlock, 'Updating…')
    && str_contains($lldpUpdBlock, "showLldpRowFeedback(updBtn, 'err', errText, data)")
    && str_contains($lldpUpdBlock, 'parseJsonSafe')
    && ! str_contains($lldpUpdBlock, 'innerHTML'),
    'lldp-update-ui: Mismatched Links button is version-gated, shows Before->After confirm, and uses safe inline DOM feedback (zero innerHTML)');

// === PR 4 Part A: Comparison fixes ===
// 1. matchInterface: never cross-type, numeric-only exact, fail closed on ambiguity.
$p4Ifs = [
    ['id' => 'gi-11', 'name' => 'GigabitEthernet1/1'],
    ['id' => 'te-11', 'name' => 'TenGigabitEthernet1/1'],
    ['id' => 'num-111', 'name' => '1/1/1'],
    ['id' => 'num-1110', 'name' => '1/1/10'],
    ['id' => 'eth-111', 'name' => 'Ethernet1/1/1'],
    ['id' => 'dup-a', 'name' => 'GigabitEthernet2/1'],
    ['id' => 'dup-b', 'name' => 'Gi2/1'],
];
ok((NautobotDataService::matchInterface($p4Ifs, 'TenGigabitEthernet1/1')['id'] ?? '') === 'te-11'
    && (NautobotDataService::matchInterface($p4Ifs, 'Te1/1')['id'] ?? '') === 'te-11'
    && (NautobotDataService::matchInterface($p4Ifs, 'Gi1/1')['id'] ?? '') === 'gi-11'
    && NautobotDataService::matchInterface([['id' => 'gi-only', 'name' => 'GigabitEthernet1/1']], 'TenGigabitEthernet1/1') === null
    && (NautobotDataService::matchInterface($p4Ifs, '1/1/1')['id'] ?? '') === 'num-111'
    && NautobotDataService::matchInterface([['id' => 'eth-only', 'name' => 'Ethernet1/1/1']], '1/1/1') === null
    && NautobotDataService::matchInterface($p4Ifs, 'GigabitEthernet2/1') !== null
    && NautobotDataService::matchInterface([['id' => 'd1', 'name' => 'GigabitEthernet3/1'], ['id' => 'd2', 'name' => 'Gi3/1']], 'Giga3/1') === null
    && NautobotDataService::matchInterface([['id' => 'd1', 'name' => 'Gi3/1'], ['id' => 'd2', 'name' => 'Gi3/1']], 'Gi3/1') === null
    && NautobotDataService::matchInterface([['id' => 'd1', 'name' => 'GigabitEthernet4/1'], ['id' => 'd2', 'name' => 'gigabitethernet4/1']], 'Gi4/1') === null,
    'pr4a-names: matchInterface is same-type only, numeric-only exact, and fails closed on ambiguity');

// 2. matchOpticalSensorsToPort: strict whole-port boundaries, no guessing RX, fallback limits for RX only.
$p4OptNeg = NautobotDataService::matchOpticalSensorsToPort('1/1/1', [
    ['descr' => 'Port 1/1/10 Rx Power', 'current' => -30.0, 'low_limit' => null, 'low_warn' => null],
    ['descr' => 'Port 1/1/11 Rx Power', 'current' => -29.0, 'low_limit' => null, 'low_warn' => null],
    ['descr' => 'Port 11/1/1 Rx Power', 'current' => -28.0, 'low_limit' => null, 'low_warn' => null],
    ['descr' => 'Port 1/1/1.5 Rx Power', 'current' => -27.0, 'low_limit' => null, 'low_warn' => null],
    ['descr' => 'Port 1/1/1 Optical Power', 'current' => -26.0, 'low_limit' => null, 'low_warn' => null],
]);
$p4OptTxLow = NautobotDataService::matchOpticalSensorsToPort('1/1/1', [
    ['descr' => 'Port 1/1/1 Tx Power', 'current' => -26.0, 'low_limit' => null, 'low_warn' => null],
]);
$p4OptRxCustom = NautobotDataService::matchOpticalSensorsToPort('1/1/1', [
    ['descr' => 'Port 1/1/1 Rx Power', 'current' => -20.0, 'low_limit' => -30.0, 'low_warn' => -25.0],
]);
$p4OptRxFallback = NautobotDataService::matchOpticalSensorsToPort('1/1/1', [
    ['descr' => 'Port 1/1/1 Rx Power', 'current' => -19.5, 'low_limit' => null, 'low_warn' => null],
]);
$p4OptRxFallbackCrit = NautobotDataService::matchOpticalSensorsToPort('1/1/1', [
    ['descr' => 'Port 1/1/1 Rx Power', 'current' => -25.5, 'low_limit' => null, 'low_warn' => null],
]);
ok($p4OptNeg === null
    && $p4OptTxLow !== null && $p4OptTxLow['tx'] === -26.0 && $p4OptTxLow['rx'] === null && $p4OptTxLow['status'] === 'ok'
    && $p4OptRxCustom !== null && $p4OptRxCustom['rx'] === -20.0 && $p4OptRxCustom['status'] === 'ok'
    && $p4OptRxFallback !== null && $p4OptRxFallback['status'] === 'warn'
    && $p4OptRxFallbackCrit !== null && $p4OptRxFallbackCrit['status'] === 'crit',
    'pr4a-optics: matchOpticalSensorsToPort enforces port boundaries, ignores unclear direction, and applies -18/-25 only to RX without limits');

// 3. peerNamesMatch: sw10 !== sw1; full name and first label exact match only.
$p4PeerCmp = NautobotDataService::compareLldpToCables(
    [
        ['local_port' => '1/1/1', 'remote_device' => 'sw10.example.com', 'remote_port' => '1/1/1', 'protocol' => 'LLDP'],
        ['local_port' => '1/1/2', 'remote_device' => 'sw1.example.com', 'remote_port' => '1/1/2', 'protocol' => 'LLDP'],
    ],
    [
        ['name' => '1/1/1', 'remote' => 'sw1 : 1/1/1'],
        ['name' => '1/1/2', 'remote' => 'sw1.corp.local : 1/1/2'],
        ['name' => '1/1/3', 'remote' => 'printer-01 : eth0'],
        ['name' => '1/1/4', 'remote' => 'down-host : eth0'],
    ],
    ['1/1/1', '1/1/2', '1/1/3']
);
ok(NautobotDataService::peerNamesMatch('sw10', 'sw1') === false
    && NautobotDataService::peerNamesMatch('sw1.a.com', 'sw1') === true
    && NautobotDataService::peerNamesMatch('192.168.4.3', '192.168.4.30') === false
    && $p4PeerCmp['matched'] === 1
    && count($p4PeerCmp['mismatches']) === 1
    && $p4PeerCmp['mismatches'][0]['local_port'] === '1/1/1'
    && count($p4PeerCmp['not_seen']) === 1
    && $p4PeerCmp['not_seen'][0]['local_port'] === '1/1/3'
    && $p4PeerCmp['not_seen'][0]['status'] === 'Not seen',
    'pr4a-peers-notseen: peerNamesMatch rejects sw10/sw1 substring match and compareLldpToCables reports up ports with no LLDP as Not seen');

// 4. reconcilePort mode + untagged VLAN fallback.
$p4Rec = NautobotDataService::reconcilePort(
    ['mode' => ['value' => 'access', 'label' => 'Access'], 'untagged_vlan' => ['vid' => 10]],
    (object) ['ifVlan' => 0],
    ['untagged_vlans' => [20], 'tagged_vlans' => [], 'mode' => 'access']
);
$p4RecMap = array_column($p4Rec, null, 'attribute');
ok(($p4RecMap['Mode']['status'] ?? '') === 'match'
    && ($p4RecMap['Native VLAN']['status'] ?? '') === 'drift'
    && ($p4RecMap['Native VLAN']['librenms'] ?? '') === '20',
    'pr4a-vlans-mode: reconcilePort compares mode and uses untagged_vlans when ifVlan is 0');

// === PR 4 Part B: PortCheckService pure tests ===
require_once __DIR__.'/../src/Services/PortCheckService.php';
$pcClass = \LibreNMS\Plugins\Nautobot\Services\PortCheckService::class;
$pcPorts = [
    (object) ['port_id' => 1, 'ifName' => '1/1/1', 'ifDescr' => '1/1/1', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'up', 'ifAdminStatus' => 'up', 'ifVlan' => 10, 'ifMtu' => 1500, 'ifSpeed' => 1_000_000_000],
    (object) ['port_id' => 2, 'ifName' => '1/1/2', 'ifDescr' => '1/1/2', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'up', 'ifAdminStatus' => 'up', 'ifVlan' => 10, 'ifMtu' => 1500, 'ifSpeed' => 1_000_000_000],
    (object) ['port_id' => 3, 'ifName' => '1/1/3', 'ifDescr' => '1/1/3', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'down', 'ifAdminStatus' => 'up', 'ifVlan' => 0, 'ifMtu' => 1500, 'ifSpeed' => 1_000_000_000],
    (object) ['port_id' => 4, 'ifName' => '1/1/4', 'ifDescr' => '1/1/4', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'up', 'ifAdminStatus' => 'up', 'ifVlan' => 0, 'ifMtu' => 1500, 'ifSpeed' => 1_000_000_000],
    (object) ['port_id' => 5, 'ifName' => 'Vlan10', 'ifDescr' => 'Vlan10', 'ifType' => 'l2vlan', 'ifOperStatus' => 'up'],
    (object) ['port_id' => 6, 'ifName' => 'Loopback0', 'ifDescr' => 'Loopback0', 'ifType' => 'softwareLoopback', 'ifOperStatus' => 'up'],
    (object) ['port_id' => 7, 'ifName' => 'Tunnel0', 'ifDescr' => 'Tunnel0', 'ifType' => 'tunnel', 'ifOperStatus' => 'up'],
];
$pcNbIfs = [
    ['id' => 'nb-1', 'name' => '1/1/1', 'enabled' => true, 'mtu' => 1500, 'speed' => 1_000_000, 'untagged_vlan' => ['vid' => 10], 'tagged_vlans' => [['vid' => 10], ['vid' => 40]]],
    ['id' => 'nb-2', 'name' => '1/1/2', 'enabled' => true, 'mtu' => 1500, 'speed' => 1_000_000, 'untagged_vlan' => ['vid' => 10], 'connected_endpoint' => ['device' => ['name' => 'printer-1'], 'name' => 'eth0']],
    ['id' => 'nb-4a', 'name' => '1/1/4', 'enabled' => true],
    ['id' => 'nb-4b', 'name' => '1/1/4', 'enabled' => true],
];
$pcOut = $pcClass::comparePorts(
    $pcPorts,
    $pcNbIfs,
    [1 => ['tagged' => [10], 'untagged' => []]],
    [],
    [],
    true,
    '2027-01-02 12:00:00 UTC',
    '2027-01-02 12:00:05 UTC',
    ['device_id' => 42]
);
$pcDiffRows = array_values(array_filter($pcOut['rows'], static fn (array $r): bool => $r['status'] === 'different'));
$pcNotSeen = array_values(array_filter($pcOut['rows'], static fn (array $r): bool => $r['status'] === 'not_seen'));
ok($pcOut['title'] === '1 port is different from Nautobot'
    && $pcOut['summary']['different'] === 1
    && $pcOut['summary']['matched'] === 1
    && $pcOut['summary']['not_in_nautobot'] === 1
    && $pcOut['summary']['could_not_check'] === 1
    && $pcOut['summary']['skipped_virtual'] === 3
    && count($pcDiffRows) === 1
    && str_contains($pcDiffRows[0]['meaning'], 'VLAN 40 is missing on the switch')
    && count($pcNotSeen) === 1
    && $pcNotSeen[0]['port'] === '1/1/2'
    && count($pcOut['faceplate']) === 1
    && array_column($pcOut['faceplate'][0]['top'], 'num') === [1, 3]
    && array_column($pcOut['faceplate'][0]['bottom'], 'num') === [2, 4]
    && $pcOut['faceplate'][0]['top'][1]['down'] === true,
    'pr4b-portcheck-pure: skips virtuals, flags VLAN 40 missing, Not seen informational, ambiguous unchecked, odd-top/even-bottom faceplate');

$pcAllMatch = $pcClass::comparePorts(
    [(object) ['port_id' => 1, 'ifName' => '1/1/1', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'up', 'ifMtu' => 1500]],
    [['id' => 'nb-1', 'name' => '1/1/1', 'mtu' => 1500]],
    [],
    [],
    [],
    true,
    '2027-01-02 12:00:00 UTC',
    '2027-01-02 12:00:05 UTC'
);
$pcCsvDiffOnly = $pcClass::toCsv(['rows' => [['port' => '1/1/1', 'checked' => 'Description', 'nautobot' => '=CMD()', 'librenms' => '+evil', 'meaning' => '@formula', 'status' => 'different'], ['port' => '1/1/2', 'checked' => 'MTU', 'nautobot' => '1500', 'librenms' => '1500', 'meaning' => 'Same', 'status' => 'same']], 'could_not_check' => []], false);
$pcCsvAll = $pcClass::toCsv(['rows' => [['port' => '1/1/1', 'checked' => 'Description', 'nautobot' => '=CMD()', 'librenms' => '+evil', 'meaning' => '@formula', 'status' => 'different'], ['port' => '1/1/2', 'checked' => 'MTU', 'nautobot' => '1500', 'librenms' => '1500', 'meaning' => 'Same', 'status' => 'same']], 'could_not_check' => []], true);
$pcAmbFp = $pcClass::buildFaceplateGroups([
    ['name' => '1/1/1', 'url' => '', 'status' => 'same', 'down' => false, 'summary' => ''],
    ['name' => '1/1/1', 'url' => '', 'status' => 'same', 'down' => false, 'summary' => ''],
    ['name' => '1/1/2', 'url' => '', 'status' => 'same', 'down' => false, 'summary' => ''],
    ['name' => '1/1/3', 'url' => '', 'status' => 'same', 'down' => false, 'summary' => ''],
]);
ok($pcAllMatch['title'] === 'All 1 port matches Nautobot'
    && $pcAmbFp === []
    && str_contains($pcCsvDiffOnly, "\"'=CMD()\"")
    && str_contains($pcCsvDiffOnly, "\"'+evil\"")
    && str_contains($pcCsvDiffOnly, "\"'@formula\"")
    && ! str_contains($pcCsvDiffOnly, '1/1/2')
    && str_contains($pcCsvAll, '1/1/2'),
    'pr4b-csv-faceplate: escapes spreadsheet formulas, respects include_matching, and hides unclear faceplate');

// === PR 4 Round 2: B2, B3, B4 pure tests (updated for R2: other port has VLAN/LAG data) ===
$pcB3 = $pcClass::comparePorts(
    [
        (object) ['port_id' => 10, 'ifName' => '1/1/1', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'up', 'ifMtu' => 1500, 'ifVlan' => 0],
        (object) ['port_id' => 11, 'ifName' => '1/1/2', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'up', 'ifMtu' => 1500, 'ifVlan' => 0],
        (object) ['port_id' => 12, 'ifName' => '1/1/3', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'up', 'ifMtu' => 1500, 'ifVlan' => 0],
        (object) ['port_id' => 13, 'ifName' => '1/1/4', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'up', 'ifMtu' => 1500, 'ifVlan' => 0],
    ],
    [
        ['id' => 'nb-10', 'name' => '1/1/1', 'mtu' => 1500, 'tagged_vlans' => [['vid' => 40]]],
        ['id' => 'nb-11', 'name' => '1/1/2', 'mtu' => 1500, 'lag' => ['name' => 'Po10']],
        ['id' => 'nb-12', 'name' => '1/1/3', 'mtu' => 1500, 'connected_endpoint' => ['device' => ['id' => 'peer-uuid-no-name'], 'name' => 'Gi1/0/1']],
        ['id' => 'nb-13', 'name' => '1/1/4', 'mtu' => 1500, 'tagged_vlans' => [['vid' => 20]], 'lag' => ['name' => 'Po10']],
    ],
    [13 => ['tagged' => [20], 'untagged' => []]],
    [13 => 'Po10'],
    [12 => 'sw-peer : Gi1/0/1'],
    true,
    '2027-01-02 12:00:00 UTC',
    '2027-01-02 12:00:05 UTC',
    ['vlans_ok' => true, 'lag_ok' => true, 'links_ok' => true]
);
$pcB3Diffs = array_values(array_filter($pcB3['rows'], static fn (array $r): bool => $r['status'] === 'different'));
$pcB3DiffMeanings = implode(' | ', array_column($pcB3Diffs, 'meaning'));
ok($pcB3['summary']['different'] === 2
    && $pcB3['summary']['matched'] === 1
    && $pcB3['summary']['could_not_check'] === 1
    && str_contains($pcB3DiffMeanings, 'VLAN 40 is missing on the switch')
    && str_contains($pcB3DiffMeanings, 'LAG Po10 is documented in Nautobot but not found on the switch')
    && ! str_contains($pcB3['title'], 'All '),
    'pr4c-b3-b2: one-sided VLAN/LAG differences are reported when device has VLAN/LAG data, unknown depth=1 peer is unchecked');

// === PR 4 Round 3: R2 (no VLAN/LAG data collected) & R3 (failed queries with empty Nautobot attributes) ===
$pcR2NoData = $pcClass::comparePorts(
    [
        (object) ['port_id' => 20, 'ifName' => '1/1/1', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'up', 'ifMtu' => 1500, 'ifVlan' => 0],
        (object) ['port_id' => 21, 'ifName' => '1/1/2', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'up', 'ifMtu' => 1500, 'ifVlan' => 0],
    ],
    [
        ['id' => 'nb-20', 'name' => '1/1/1', 'mtu' => 1500, 'tagged_vlans' => [['vid' => 40]], 'untagged_vlan' => ['vid' => 10]],
        ['id' => 'nb-21', 'name' => '1/1/2', 'mtu' => 1500, 'lag' => ['name' => 'Po10']],
    ],
    [],
    [],
    [],
    true,
    '',
    '',
    ['vlans_ok' => true, 'lag_ok' => true, 'links_ok' => true]
);
ok($pcR2NoData['summary']['different'] === 0
    && $pcR2NoData['summary']['matched'] === 0
    && $pcR2NoData['summary']['could_not_check'] === 2
    && ! str_contains($pcR2NoData['title'], 'All '),
    'pr4d-r2-nodata: device with no VLAN or LAG data collected in LibreNMS marks one-sided ports unchecked, not different');

$pcR3FailVlans = $pcClass::comparePorts(
    [(object) ['port_id' => 30, 'ifName' => '1/1/1', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'up', 'ifMtu' => 1500, 'ifVlan' => 10]],
    [['id' => 'nb-30', 'name' => '1/1/1', 'mtu' => 1500, 'mode' => ['value' => 'tagged']]],
    [],
    [],
    [],
    true,
    '',
    '',
    ['vlans_ok' => false, 'lag_ok' => true, 'links_ok' => true]
);
$pcR3FailLag = $pcClass::comparePorts(
    [(object) ['port_id' => 31, 'ifName' => '1/1/1', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'up', 'ifMtu' => 1500]],
    [['id' => 'nb-31', 'name' => '1/1/1', 'mtu' => 1500]],
    [],
    [],
    [],
    true,
    '',
    '',
    ['vlans_ok' => true, 'lag_ok' => false, 'links_ok' => true]
);
$pcR3FailLinks = $pcClass::comparePorts(
    [(object) ['port_id' => 32, 'ifName' => '1/1/1', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'up', 'ifMtu' => 1500]],
    [['id' => 'nb-32', 'name' => '1/1/1', 'mtu' => 1500]],
    [],
    [],
    [],
    true,
    '',
    '',
    ['vlans_ok' => true, 'lag_ok' => true, 'links_ok' => false]
);
ok($pcR3FailVlans['summary']['different'] === 0 && $pcR3FailVlans['summary']['matched'] === 0 && $pcR3FailVlans['summary']['could_not_check'] === 1 && ! str_contains($pcR3FailVlans['title'], 'All ')
    && $pcR3FailLag['summary']['different'] === 0 && $pcR3FailLag['summary']['matched'] === 0 && $pcR3FailLag['summary']['could_not_check'] === 1 && ! str_contains($pcR3FailLag['title'], 'All ')
    && $pcR3FailLinks['summary']['different'] === 0 && $pcR3FailLinks['summary']['matched'] === 0 && $pcR3FailLinks['summary']['could_not_check'] === 1 && ! str_contains($pcR3FailLinks['title'], 'All '),
    'pr4d-r3-failed-queries: failed vlans/lag/links queries mark ports unchecked and skip Mode guess even when Nautobot is empty');

// === PR 4 Round 4: R2b (no ports_vlans rows + ifVlan > 0 must not falsely flag tagged/tagged-all Mode as access) ===
$pcR2bTaggedWithVlan = $pcClass::comparePorts(
    [(object) ['port_id' => 40, 'ifName' => '1/1/1', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'up', 'ifMtu' => 1500, 'ifVlan' => 10]],
    [['id' => 'nb-40', 'name' => '1/1/1', 'mtu' => 1500, 'mode' => ['value' => 'tagged'], 'untagged_vlan' => ['vid' => 10], 'tagged_vlans' => [['vid' => 40]]]],
    [],
    [],
    [],
    true,
    '',
    '',
    ['vlans_ok' => true, 'lag_ok' => true, 'links_ok' => true]
);
$pcR2bTaggedEmpty = $pcClass::comparePorts(
    [(object) ['port_id' => 41, 'ifName' => '1/1/1', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'up', 'ifMtu' => 1500, 'ifVlan' => 10]],
    [['id' => 'nb-41', 'name' => '1/1/1', 'mtu' => 1500, 'mode' => ['value' => 'tagged'], 'tagged_vlans' => []]],
    [],
    [],
    [],
    true,
    '',
    '',
    ['vlans_ok' => true, 'lag_ok' => true, 'links_ok' => true]
);
$pcR2bAccessOk = $pcClass::comparePorts(
    [(object) ['port_id' => 42, 'ifName' => '1/1/1', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'up', 'ifMtu' => 1500, 'ifVlan' => 10]],
    [['id' => 'nb-42', 'name' => '1/1/1', 'mtu' => 1500, 'mode' => ['value' => 'access'], 'untagged_vlan' => ['vid' => 10]]],
    [],
    [],
    [],
    true,
    '',
    '',
    ['vlans_ok' => true, 'lag_ok' => true, 'links_ok' => true]
);
ok($pcR2bTaggedWithVlan['summary']['different'] === 0 && $pcR2bTaggedWithVlan['summary']['matched'] === 0 && $pcR2bTaggedWithVlan['summary']['could_not_check'] === 1
    && $pcR2bTaggedEmpty['summary']['different'] === 0 && $pcR2bTaggedEmpty['summary']['matched'] === 0 && $pcR2bTaggedEmpty['summary']['could_not_check'] === 1
    && $pcR2bAccessOk['summary']['different'] === 0 && $pcR2bAccessOk['summary']['matched'] === 1 && $pcR2bAccessOk['summary']['could_not_check'] === 0,
    'pr4e-r2b-mode-nodata: skips tagged Mode guess when ports_vlans is empty (even with ifVlan=10) while keeping access match');

$pcB4Missing = $pcClass::comparePorts(
    [
        (object) ['port_id' => 1, 'ifName' => '1/1/1', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'up', 'ifMtu' => 1500],
        (object) ['port_id' => 2, 'ifName' => '1/1/2', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'up', 'ifMtu' => 1500],
    ],
    [['id' => 'nb-1', 'name' => '1/1/1', 'mtu' => 1500]],
    [],
    [],
    [],
    true
);
$pcB4Unchecked = $pcClass::comparePorts(
    [(object) ['port_id' => 1, 'ifName' => '1/1/1', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'up', 'ifMtu' => 1500]],
    [['id' => 'nb-1', 'name' => '1/1/1', 'mtu' => 1500, 'tagged_vlans' => [['vid' => 40]]]],
    [],
    [],
    [],
    true,
    '',
    '',
    ['vlans_ok' => false, 'lag_ok' => true, 'links_ok' => true]
);
ok($pcB4Missing['title'] === '1 port is not in Nautobot'
    && $pcB4Unchecked['summary']['matched'] === 0
    && $pcB4Unchecked['summary']['could_not_check'] === 1
    && $pcB4Unchecked['title'] === '1 port could not be checked',
    'pr4c-b4: title never claims All match when ports are missing or LibreNMS query failed');

echo "All librenms-nautobot PHP unit tests passed.\n";
