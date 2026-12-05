<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Services/NautobotClient.php';
require_once __DIR__.'/../src/Services/DeviceMatcher.php';
require_once __DIR__.'/../src/Services/NautobotDataService.php';

use LibreNMS\Plugins\Nautobot\Services\DeviceMatcher;
use LibreNMS\Plugins\Nautobot\Services\NautobotClient;
use LibreNMS\Plugins\Nautobot\Services\NautobotDataService;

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
$drifts = DeviceMatcher::detectDrift($norm, $lnmsDev);
ok(count($drifts) === 4, 'DeviceMatcher::detectDrift flags status, serial, primary IP, and software drift');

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

// 5. Blade UI structural checks.
$devBlade = (string) file_get_contents(__DIR__.'/../resources/views/device/tabs/nautobot.blade.php');
$ovBlade = (string) file_get_contents(__DIR__.'/../resources/views/overview/index.blade.php');
ok(str_contains($devBlade, 'Golden Config Compliance') && str_contains($devBlade, 'Device Lifecycle')
    && str_contains($devBlade, 'WAN / ISP Circuits') && str_contains($devBlade, 'Cables &amp; Patch Panel Traces')
    && str_contains($devBlade, 'data-nb-trace') && str_contains($ovBlade, 'Nautobot — Source of Truth Overview'),
    'Device tab and Fleet Overview Blade templates contain all required sections');

echo "All librenms-nautobot PHP unit tests passed.\n";
