<?php

declare(strict_types=1);

/**
 * Real LibreNMS end-to-end integration test suite (HTTP kernel + SQLite + Http::fake() + Artisan).
 *
 * Usage (from a LibreNMS root with community/librenms-nautobot installed via Composer path repo):
 *   php tests/integration.php [--continue]
 */

$continueOnFail = in_array('--continue', $argv, true);
$lnmsRoot = getcwd();
if (! is_file($lnmsRoot.'/vendor/autoload.php') || ! is_file($lnmsRoot.'/bootstrap/app.php')) {
    fwrite(STDERR, "Run tests/integration.php from a LibreNMS root directory.\n");
    exit(1);
}

putenv('SESSION_DRIVER=file');
$_ENV['SESSION_DRIVER'] = 'file';
$_SERVER['SESSION_DRIVER'] = 'file';

require_once $lnmsRoot.'/vendor/autoload.php';
$app = require $lnmsRoot.'/bootstrap/app.php';

/** @var Illuminate\Contracts\Console\Kernel $consoleKernel */
$consoleKernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$consoleKernel->bootstrap();

// Safety guard: refuse to touch anything other than an isolated SQLite DB outside /opt/librenms.
if (str_starts_with((string) realpath($lnmsRoot), '/opt/librenms')) {
    fwrite(STDERR, "Refusing to run destructive migrations against /opt/librenms.\n");
    exit(1);
}
if ((string) config('database.default') !== 'sqlite') {
    fwrite(STDERR, "Integration test requires DB_CONNECTION=sqlite (got ".config('database.default').").\n");
    exit(1);
}

use App\Models\Device;
use App\Models\Link;
use App\Models\Plugin;
use App\Models\Port;
use App\Models\User;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use LibreNMS\Plugins\Nautobot\Hooks\NautobotMenu;
use LibreNMS\Plugins\Nautobot\NautobotServiceProvider;
use LibreNMS\Plugins\Nautobot\Services\SettingsStore;
use LibreNMS\Plugins\Nautobot\Services\SuppressionStateStore;
use LibreNMS\Plugins\Nautobot\Services\TopologyHistoryStore;

$passed = 0;
$failed = 0;
$results = [];

$check = static function (bool $cond, string $name, string $detail = '') use (&$passed, &$failed, &$results, $continueOnFail): void {
    if ($cond) {
        $passed++;
        $results[] = ['ok' => true, 'name' => $name];
        echo "PASS {$name}\n";
    } else {
        $failed++;
        $msg = $detail !== '' ? "{$name} ({$detail})" : $name;
        $results[] = ['ok' => false, 'name' => $msg];
        echo "FAIL {$msg}\n";
        if (! $continueOnFail) {
            exit(1);
        }
    }
};

// 1. Fresh SQLite schema (LibreNMS + plugin migrations).
echo "=== Migrating SQLite database ===\n";
if (! in_array('--no-fresh', $argv, true)) {
    $migExit = Artisan::call('migrate:fresh', ['--force' => true]);
    if ($migExit !== 0) {
        fwrite(STDERR, "migrate:fresh failed (exit {$migExit}):\n".Artisan::output()."\n");
        exit(1);
    }
} else {
    foreach (['devices_perms', 'links', 'ports', 'devices', 'users', 'model_has_roles', 'model_has_permissions', 'nautobot_api_metrics', 'nautobot_api_samples', 'nautobot_suppression_state', 'nautobot_topology_state', 'nautobot_topology_events', 'nautobot_topology_meta'] as $tbl) {
        if (Schema::hasTable($tbl)) {
            DB::table($tbl)->delete();
        }
    }
}

set_exception_handler(static function (Throwable $e): void {
    fwrite(STDERR, "UNCAUGHT EXCEPTION: ".$e::class.': '.$e->getMessage()."\n".$e->getTraceAsString()."\n");
    exit(2);
});

// Clear Spatie permission cache if present.
try {
    app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
} catch (Throwable) {
}

// Ensure plugin state tables exist (in case LibreNMS 26.x doesn't run vendor migrations via migrate:fresh).
$pluginRoot = __DIR__.'/..';
$m1 = $pluginRoot.'/database/migrations/2026_12_28_000001_create_nautobot_state_tables.php';
$m2 = $pluginRoot.'/database/migrations/2026_12_28_000002_import_legacy_json_state.php';
if (is_file($m1) && ! Schema::hasTable('nautobot_api_metrics')) {
    (require $m1)->up();
}

// Seed plugin row and users.
$bearerToken = 'nb-int-bearer-secret-998877';
$nbUrl = 'https://nautobot.test';
$d1Uuid = '11111111-1111-4111-8111-111111111111';
$d2Uuid = '22222222-2222-4222-8222-222222222222';
$d1IfUuid = 'aaaa1111-1111-4111-8111-111111111111';
$d2IfUuid = 'bbbb2222-2222-4222-8222-222222222222';
$ownCableUuid = 'cccc1111-1111-4111-8111-111111111111';
$foreignCableUuid = 'cccc2222-2222-4222-8222-222222222222';
$foreignLinkUuid = 'dddd2222-2222-4222-8222-222222222222';
$d1RackUuid = 'eeee1111-1111-4111-8111-111111111111';
$d1LocUuid = 'ffff1111-1111-4111-8111-111111111111';
$d1AttUuid = '99991111-1111-4111-8111-111111111111';
$d1RackAttUuid = '99992222-2222-4222-8222-222222222222';
$d1LocAttUuid = '99993333-3333-4333-8333-333333333333';
$otherAttUuid = '99999999-9999-4999-8999-999999999999';

$baseSettings = [
    'url' => $nbUrl,
    'token_encrypted' => Crypt::encryptString('read-tok-123'),
    'write_token_encrypted' => Crypt::encryptString('write-tok-456'),
    'api_token_encrypted' => Crypt::encryptString($bearerToken),
    'verify_ssl' => true,
    'timeout' => 5,
    'cache_ttl' => 0,
    'use_graphql' => false,
    'enable_circuits' => false,
    'enable_cables' => true,
    'enable_golden_config' => true,
    'enable_lifecycle' => false,
    'enable_rack_photos' => true,
    'enable_contacts' => false,
    'enable_power_console' => false,
    'enable_notes_changes' => false,
    'enable_vpn' => false,
    'enable_jobs' => true,
    'enable_software_images' => false,
    'enable_approvals' => false,
    'enable_overview_widget' => true,
    'enable_config_context' => false,
    'enable_port_tab' => true,
    'enable_write_actions' => true,
    'write_cables' => true,
    'write_device_rack' => true,
    'allowed_jobs' => 'backup-job,golden-remediate-uuid-1234',
    'golden_config_remediation_job' => '',
];

$setPluginSettings = static function (array $overrides = []) use ($baseSettings): void {
    $plugin = Plugin::query()->firstOrNew(['plugin_name' => 'nautobot']);
    $plugin->plugin_active = 1;
    $plugin->version = 2;
    $plugin->settings = array_merge($baseSettings, $overrides);
    $plugin->save();
    SettingsStore::all(true);
    try {
        Cache::flush();
    } catch (Throwable) {
    }
};
$setPluginSettings();

// Seed 2 devices.
$d1 = new Device();
$d1->hostname = 'sw-alpha.example.com';
$d1->sysName = 'sw-alpha';
$d1->os = 'aos';
$d1->serial = 'SN-A1';
$d1->hardware = 'OS6860N';
$d1->version = '8.10.93.R03';
$d1->ip = '10.10.0.1';
$d1->status = 1;
$d1->status_reason = '';
$d1->disabled = 0;
$d1->disable_notify = 1;
$d1->last_discovered = '2026-12-28 06:00:00';
$d1->save();

$d2 = new Device();
$d2->hostname = 'sw-beta.example.com';
$d2->sysName = 'sw-beta';
$d2->os = 'iosxe';
$d2->serial = 'SN-B1';
$d2->hardware = 'C9300';
$d2->version = '17.9.4a';
$d2->ip = '10.10.0.2';
$d2->status = 1;
$d2->status_reason = '';
$d2->disabled = 0;
$d2->disable_notify = 1;
$d2->last_discovered = '2026-12-28 06:00:00';
$d2->save();

$p1 = new Port();
$p1->device_id = $d1->device_id;
$p1->ifName = '1/1/1';
$p1->ifDescr = 'Uplink';
$p1->ifIndex = 1;
$p1->save();

$l1 = new Link();
$l1->local_device_id = $d1->device_id;
$l1->local_port_id = $p1->port_id;
$l1->remote_device_id = $d2->device_id;
$l1->remote_hostname = 'sw-beta.example.com';
$l1->remote_port = 'Gi1/0/1';
$l1->remote_version = '17.9.4a';
$l1->protocol = 'lldp';
$l1->active = 1;
$l1->save();

// Seed 3 users: admin, global-read, restricted (only d1).
$makeUser = static function (string $name, string $roleOrPerm): User {
    $u = new User();
    $u->username = $name;
    $u->realname = $name;
    $u->email = $name.'@example.com';
    $u->descr = 'Integration test user';
    $u->password = password_hash('secret123!', PASSWORD_BCRYPT);
    $u->auth_type = 'mysql';
    $u->auth_id = $name;
    $u->save();
    if (class_exists(\Spatie\Permission\Models\Role::class) && method_exists($u, 'assignRole')) {
        try {
            $r = \Spatie\Permission\Models\Role::findOrCreate($roleOrPerm, 'web');
            $u->assignRole($r);
        } catch (Throwable) {
        }
    }

    return $u;
};

$admin = $makeUser('nb_admin', 'admin');
$globalRead = $makeUser('nb_global', 'global-read');
$restricted = $makeUser('nb_restricted', 'user');
if (class_exists(\Spatie\Permission\Models\Permission::class) && method_exists($globalRead, 'givePermissionTo')) {
    try {
        $gp = \Spatie\Permission\Models\Permission::findOrCreate('global-read', 'web');
        $globalRead->givePermissionTo($gp);
    } catch (Throwable) {
    }
}
if (Schema::hasTable('devices_perms')) {
    DB::table('devices_perms')->insert([
        'user_id' => $restricted->user_id,
        'device_id' => $d1->device_id,
    ]);
}

// Clear Spatie cache after role/perm assignment.
try {
    app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
} catch (Throwable) {
}

// Fake Nautobot 3.2 REST API & track all write requests.
$writes = [];
$gcNonCompliant = true;
$tinyPng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');

$nbDeviceA = [
    'id' => $d1Uuid,
    'name' => 'sw-alpha',
    'status' => ['name' => 'Active', 'color' => '22c55e'],
    'role' => ['name' => 'Switch'],
    'location' => ['id' => $d1LocUuid, 'name' => 'HQ'],
    'rack' => ['id' => $d1RackUuid, 'name' => 'R01'],
    'position' => 10,
    'face' => ['label' => 'Front'],
    'device_type' => ['id' => 'dt-1', 'model' => 'OS6860N', 'manufacturer' => ['name' => 'Alcatel-Lucent']],
    'platform' => ['name' => 'AOS8'],
    'software_version' => ['id' => 'sv-1', 'version' => '8.10.93.R03'],
    'serial' => 'SN-A1',
    'primary_ip4' => ['address' => '10.10.0.1/24'],
];
$nbDeviceB = [
    'id' => $d2Uuid,
    'name' => 'sw-beta',
    'status' => ['name' => 'Active', 'color' => '22c55e'],
    'role' => ['name' => 'Switch'],
    'location' => ['id' => 'loc-2', 'name' => 'DC2'],
    'rack' => ['id' => 'rack-2', 'name' => 'R02'],
    'position' => 12,
    'device_type' => ['id' => 'dt-2', 'model' => 'C9300', 'manufacturer' => ['name' => 'Cisco']],
    'platform' => ['name' => 'IOSXE'],
    'software_version' => ['id' => 'sv-2', 'version' => '17.9.4a'],
    'serial' => 'SN-B1',
    'primary_ip4' => ['address' => '10.10.0.2/24'],
];

Http::fake(function (ClientRequest $req) use (
    &$writes, &$gcNonCompliant, $nbUrl, $tinyPng,
    $nbDeviceA, $nbDeviceB, $d1Uuid, $d2Uuid, $d1IfUuid, $d2IfUuid,
    $ownCableUuid, $foreignCableUuid, $foreignLinkUuid,
    $d1RackUuid, $d1LocUuid, $d1AttUuid, $d1RackAttUuid, $d1LocAttUuid, $otherAttUuid
) {
    $method = strtoupper($req->method());
    $url = $req->url();
    $path = (string) (parse_url($url, PHP_URL_PATH) ?? '');
    parse_str((string) (parse_url($url, PHP_URL_QUERY) ?? ''), $qs);

    if (in_array($method, ['POST', 'PATCH', 'PUT', 'DELETE'], true)) {
        $writes[] = ['method' => $method, 'path' => $path, 'data' => $req->data()];
    }

    if ($path === '/api/status/') {
        return Http::response(['nautobot-version' => '3.2.11', 'installed_apps' => ['nautobot_golden_config' => '2.0.0']], 200);
    }
    if ($path === '/api/dcim/devices/') {
        $name = (string) ($qs['name'] ?? '');
        if ($name === 'sw-alpha' || $name === 'sw-alpha.example.com') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [$nbDeviceA]], 200);
        }
        if ($name === 'sw-beta' || $name === 'sw-beta.example.com') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [$nbDeviceB]], 200);
        }
        if ($name !== '') {
            return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
        }

        return Http::response(['count' => 2, 'next' => null, 'results' => [$nbDeviceA, $nbDeviceB]], 200);
    }
    if ($path === "/api/dcim/devices/{$d1Uuid}/") {
        return Http::response($nbDeviceA, 200);
    }
    if ($path === "/api/dcim/devices/{$d2Uuid}/") {
        return Http::response($nbDeviceB, 200);
    }
    if ($path === "/api/dcim/interfaces/{$d1IfUuid}/") {
        return Http::response(['id' => $d1IfUuid, 'name' => '1/1/1', 'device' => ['id' => $d1Uuid, 'name' => 'sw-alpha']], 200);
    }
    if ($path === "/api/dcim/interfaces/{$d2IfUuid}/") {
        return Http::response(['id' => $d2IfUuid, 'name' => 'Gi1/0/1', 'device' => ['id' => $d2Uuid, 'name' => 'sw-beta']], 200);
    }
    if ($path === "/api/dcim/cables/{$ownCableUuid}/") {
        if ($method === 'PATCH') {
            return Http::response(['detail' => 'simulated patch failure to exercise fallback'], 400);
        }

        return Http::response([
            'id' => $ownCableUuid,
            'label' => 'CAB-1',
            'status' => ['name' => 'Connected'],
            'termination_a_type' => 'dcim.interface',
            'termination_a_id' => $d1IfUuid,
            'termination_a' => ['id' => $d1IfUuid, 'name' => '1/1/1', 'device' => ['id' => $d1Uuid, 'name' => 'sw-alpha']],
            'termination_b_type' => 'dcim.interface',
            'termination_b_id' => $d2IfUuid,
            'termination_b' => ['id' => $d2IfUuid, 'name' => 'Gi1/0/1', 'device' => ['id' => $d2Uuid, 'name' => 'sw-beta']],
        ], 200);
    }
    if ($path === '/api/dcim/cables/' && $method === 'POST') {
        return Http::response(['id' => 'new-cab-1234', 'label' => 'NEW-CAB'], 201);
    }
    if ($path === "/api/dcim/cables-to-cable-terminations/{$foreignLinkUuid}/") {
        if ($method === 'GET') {
            return Http::response(['id' => $foreignLinkUuid, 'cable' => ['id' => $foreignCableUuid], 'side' => 'B', 'connector' => 1], 200);
        }

        return Http::response(['deleted' => true], 200);
    }
    if ($path === '/api/plugins/golden-config/config-compliance/') {
        return Http::response([
            'count' => 1,
            'next' => null,
            'results' => [[
                'id' => 'gc-1',
                'rule' => ['feature' => ['name' => 'ntp'], 'name' => 'ntp'],
                'compliance' => ! $gcNonCompliant,
                'compliance_int' => $gcNonCompliant ? 0 : 1,
                'missing' => $gcNonCompliant ? 'ntp server 10.0.0.1' : '',
                'extra' => '',
                'device' => ['id' => $d1Uuid, 'name' => 'sw-alpha'],
            ]],
        ], 200);
    }
    if ($path === "/api/extras/image-attachments/{$d1AttUuid}/") {
        return Http::response(['id' => $d1AttUuid, 'object_id' => $d1Uuid, 'image' => "{$nbUrl}/media/image-attachments/d1.png"], 200);
    }
    if ($path === "/api/extras/image-attachments/{$d1RackAttUuid}/") {
        return Http::response(['id' => $d1RackAttUuid, 'object_id' => $d1RackUuid, 'image' => "{$nbUrl}/media/image-attachments/r1.png"], 200);
    }
    if ($path === "/api/extras/image-attachments/{$d1LocAttUuid}/") {
        return Http::response(['id' => $d1LocAttUuid, 'object_id' => $d1LocUuid, 'image' => "{$nbUrl}/media/image-attachments/l1.png"], 200);
    }
    if ($path === "/api/extras/image-attachments/{$otherAttUuid}/") {
        return Http::response(['id' => $otherAttUuid, 'object_id' => $d2Uuid, 'image' => "{$nbUrl}/media/image-attachments/other.png"], 200);
    }
    if (str_starts_with($path, '/media/image-attachments/')) {
        return Http::response($tinyPng, 200, ['Content-Type' => 'image/png']);
    }

    return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
});

/** @var Illuminate\Contracts\Http\Kernel $httpKernel */
$httpKernel = $app->make(Illuminate\Contracts\Http\Kernel::class);

$send = static function (string $method, string $uri, array $headers = [], ?string $rawBody = null, ?User $asUser = null) use ($httpKernel, $app) {
    $app->make('auth')->forgetGuards();
    $session = $app->make('session')->driver();
    $session->flush();
    $session->regenerate(true);
    $session->regenerateToken();
    if ($asUser !== null) {
        $guard = $app->make('auth')->guard('web');
        $session->put($guard->getName(), $asUser->getAuthIdentifier());
        $session->put('password_hash_web', $asUser->getAuthPassword());
    }
    $session->save();
    $cookies = [];
    if ($asUser !== null) {
        $cookieName = (string) config('session.cookie');
        $enc = $app->make('encrypter');
        $val = \Illuminate\Cookie\CookieValuePrefix::create($cookieName, $enc->getKey()).$session->getId();
        $cookies[$cookieName] = $enc->encrypt($val, false);
    }
    $server = ['HTTP_ACCEPT' => $headers['Accept'] ?? 'application/json'];
    if ($asUser !== null && in_array(strtoupper($method), ['POST', 'PATCH', 'PUT', 'DELETE'], true)) {
        $server['HTTP_X_CSRF_TOKEN'] = $session->token();
    }
    foreach ($headers as $k => $v) {
        if (strcasecmp($k, 'Content-Type') === 0) {
            $server['CONTENT_TYPE'] = $v;
        } elseif (strcasecmp($k, 'Accept') === 0) {
            $server['HTTP_ACCEPT'] = $v;
        } else {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v;
        }
    }
    $req = Request::create($uri, $method, [], $cookies, [], $server, $rawBody);
    $resp = $httpKernel->handle($req);
    $httpKernel->terminate($req, $resp);

    return $resp;
};

echo "\n=== ITEM 1: Bearer API binding & Bearer-only auth ===\n";
$r = $send('GET', "/api/nautobot/v1/devices/{$d1->device_id}", ['Authorization' => "Bearer {$bearerToken}"]);
$j = json_decode((string) $r->getContent(), true);
$check($r->getStatusCode() === 200 && ! empty($j['found']) && ($j['device']['name'] ?? '') === 'sw-alpha',
    'item1: valid Bearer + existing device => 200 found=true name=sw-alpha',
    "status={$r->getStatusCode()} body=".substr((string) $r->getContent(), 0, 180));

$r = $send('GET', '/api/nautobot/v1/devices/99999', ['Authorization' => "Bearer {$bearerToken}"]);
$check($r->getStatusCode() === 404, 'item1: valid Bearer + unknown device => 404', "status={$r->getStatusCode()}");

$r1 = $send('GET', "/api/nautobot/v1/devices/{$d1->device_id}");
$r2 = $send('GET', '/api/nautobot/v1/devices/99999');
$check($r1->getStatusCode() === 401 && $r2->getStatusCode() === 401,
    'item1: missing Bearer => 401 for both existing and unknown device',
    "d1={$r1->getStatusCode()} unknown={$r2->getStatusCode()}");

$r1 = $send('GET', "/api/nautobot/v1/devices/{$d1->device_id}", ['Authorization' => 'Bearer wrong-token']);
$r2 = $send('GET', '/api/nautobot/v1/devices/99999', ['Authorization' => 'Bearer wrong-token']);
$check($r1->getStatusCode() === 401 && $r2->getStatusCode() === 401,
    'item1: wrong Bearer => 401 for both existing and unknown device',
    "d1={$r1->getStatusCode()} unknown={$r2->getStatusCode()}");

$r = $send('GET', "/api/nautobot/v1/devices/{$d1->device_id}", [], null, $admin);
$check($r->getStatusCode() === 401,
    'item1: session user WITHOUT Bearer header => 401 (Bearer-only)',
    "status={$r->getStatusCode()}");

echo "\n=== ITEM 2: Legacy JSON mute & topology migration ===\n";
$supDir = storage_path('app/nautobot-suppression');
$supFile = $supDir.'/owned.json';
@mkdir($supDir, 0750, true);
@unlink($supFile.'.migrated');
file_put_contents($supFile, json_encode([
    'devices' => [
        (string) $d1->device_id => [
            'manual_preexisting' => false,
            'reasons' => ['nautobot_status' => ['since' => '2026-12-01T00:00:00Z', 'status' => 'Maintenance']],
            'updated_at' => '2026-12-01T00:00:00Z',
        ],
        (string) $d2->device_id => [
            'manual_preexisting' => true,
            'reasons' => ['nautobot_status' => ['since' => '2026-12-01T00:00:00Z', 'status' => 'Maintenance']],
            'updated_at' => '2026-12-01T00:00:00Z',
        ],
    ],
]));
// Simulate corrupted 1.27.x row where d1 became manual_preexisting=1 after losing owned.json.
DB::table('nautobot_suppression_state')->updateOrInsert(
    ['device_id' => $d1->device_id],
    ['manual_preexisting' => 1, 'reasons_json' => json_encode(['nautobot_status' => ['status' => 'Maintenance']]), 'updated_at' => gmdate('Y-m-d H:i:s')]
);
$topoDir = storage_path('app/nautobot-topology');
$topoFile = $topoDir.'/device-'.$d1->device_id.'.json';
@mkdir($topoDir, 0750, true);
@unlink($topoFile.'.migrated');
file_put_contents($topoFile, json_encode([
    'state' => ['1/1/1' => ['peer' => 'sw-beta : Gi1/0/1', 'miss_count' => 0, 'disappeared' => false]],
    'events' => [['date' => '2026-12-01 00:00', 'local_port' => '1/1/1', 'remote' => 'sw-beta : Gi1/0/1', 'event' => 'Connected']],
]));
if (is_file($m2)) {
    (require $m2)->up();
    (require $m2)->up(); // idempotent second run
}
$migratedExists = is_file($supFile.'.migrated') && ! is_file($supFile);
$evalD1 = SuppressionStateStore::evaluateClear((int) $d1->device_id, SuppressionStateStore::REASON_STATUS);
$evalD2 = SuppressionStateStore::evaluateClear((int) $d2->device_id, SuppressionStateStore::REASON_STATUS);
$check($migratedExists && $evalD1['should_unmute'] === true && $evalD2['should_unmute'] === false,
    'item2: owned.json imported/repaired, renamed to .migrated, manual mute preserved',
    'migrated='.var_export($migratedExists, true).' d1='.json_encode($evalD1).' d2='.json_encode($evalD2));

Artisan::call('nautobot:sync-status', ['--unmute-active' => true]);
$d1After = Device::query()->find($d1->device_id);
$d2After = Device::query()->find($d2->device_id);
$check((int) $d1After->disable_notify === 0 && (int) $d2After->disable_notify === 1,
    'item2: sync-status unmutes migrated plugin-owned device and keeps manual mute muted',
    "d1.disable_notify={$d1After->disable_notify} d2.disable_notify={$d2After->disable_notify}");

$topoEvCount = Schema::hasTable('nautobot_topology_events')
    ? DB::table('nautobot_topology_events')->where('device_id', $d1->device_id)->count()
    : 0;
$check($topoEvCount === 1 && is_file($topoFile.'.migrated') && ! is_file($topoFile),
    'item2: legacy topology JSON imported once (idempotent) and renamed to .migrated',
    "events={$topoEvCount}");

// Verify DB error in recordMute/clearReason does NOT fall back to JSON when the table exists.
@unlink($supFile);
$origTableRenamed = false;
try {
    Schema::rename('nautobot_suppression_state', 'nautobot_suppression_state_tmp');
    $origTableRenamed = true;
    // StateTableHelper still caches hasTable('nautobot_suppression_state') === true!
    $recErr = SuppressionStateStore::recordMute((int) $d1->device_id, SuppressionStateStore::REASON_STATUS, false, ['status' => 'Offline']);
    $clrErr = SuppressionStateStore::clearReason((int) $d1->device_id, SuppressionStateStore::REASON_STATUS);
    $check(! empty($recErr['error']) && ! empty($clrErr['error']) && $clrErr['should_unmute'] === false && ! is_file($supFile),
        'item2: DB error in recordMute/clearReason fails safe without falling back to JSON',
        'rec='.json_encode($recErr).' clr='.json_encode($clrErr).' jsonExists='.var_export(is_file($supFile), true));
} finally {
    if ($origTableRenamed) {
        Schema::rename('nautobot_suppression_state_tmp', 'nautobot_suppression_state');
    }
}

echo "\n=== ITEM 3: Unchecked link_id & connector validation ===\n";
$writes = [];
$r = $send('PATCH', "/device/{$d1->device_id}/nautobot/cable/{$ownCableUuid}/termination", ['Content-Type' => 'application/json'],
    json_encode(['side' => 'b', 'connector' => 1, 'termination_type' => 'dcim.interface', 'termination_id' => '', 'link_id' => $foreignLinkUuid]), $admin);
$check($r->getStatusCode() === 403 && count($writes) === 0,
    'item3: foreign link_id => 403 and zero write requests sent',
    "status={$r->getStatusCode()} writes=".json_encode($writes));

$writes = [];
$r = $send('PATCH', "/device/{$d1->device_id}/nautobot/cable/{$ownCableUuid}/termination", ['Content-Type' => 'application/json'],
    json_encode(['side' => 'b', 'connector' => 99, 'termination_type' => 'dcim.interface', 'termination_id' => $d2IfUuid]), $admin);
$check($r->getStatusCode() === 422 && count($writes) === 0,
    'item3: invalid connector slot => 422 and zero write requests sent',
    "status={$r->getStatusCode()} writes=".json_encode($writes));

echo "\n=== ITEM 4: createCable Side A device ownership ===\n";
$writes = [];
$r = $send('POST', "/device/{$d1->device_id}/nautobot/cable", ['Content-Type' => 'application/json'],
    json_encode(['termination_a_type' => 'dcim.interface', 'termination_a_id' => $d2IfUuid, 'termination_b_type' => 'dcim.interface', 'termination_b_id' => $d1IfUuid]), $admin);
$check($r->getStatusCode() === 403 && count($writes) === 0,
    'item4: Side A on another device => 403 and zero POSTs',
    "status={$r->getStatusCode()} writes=".json_encode($writes));

$writes = [];
$r = $send('POST', "/device/{$d1->device_id}/nautobot/cable", ['Content-Type' => 'application/json'],
    json_encode(['termination_a_type' => 'circuits.circuittermination', 'termination_a_id' => $d1IfUuid, 'termination_b_type' => 'dcim.interface', 'termination_b_id' => $d2IfUuid]), $admin);
$check($r->getStatusCode() === 403 && count($writes) === 0,
    'item4: disallowed Side A type => 403 and zero POSTs',
    "status={$r->getStatusCode()} writes=".json_encode($writes));

$writes = [];
$r = $send('POST', "/device/{$d1->device_id}/nautobot/cable", ['Content-Type' => 'application/json'],
    json_encode(['termination_a_type' => 'dcim.interface', 'termination_a_id' => $d1IfUuid, 'termination_b_type' => 'dcim.interface', 'termination_b_id' => $d2IfUuid]), $admin);
$check($r->getStatusCode() === 200 && count($writes) === 1 && $writes[0]['method'] === 'POST',
    'item4: Side A on own device + Side B on remote device => 200 and 1 POST',
    "status={$r->getStatusCode()} writes=".count($writes));

echo "\n=== ITEM 5: Image proxy object check ===\n";
$check($send('GET', "/plugin/nautobot/image/{$otherAttUuid}", [], null, $restricted)->getStatusCode() === 403,
    'item5: restricted user gets 403 for unrelated attachment');
$check($send('GET', "/plugin/nautobot/image/{$d1AttUuid}", [], null, $restricted)->getStatusCode() === 403,
    'item5: restricted user gets 403 without device parameter');
$check($send('GET', "/plugin/nautobot/image/{$d1AttUuid}?device={$d1->device_id}", [], null, $restricted)->getStatusCode() === 200,
    'item5: restricted user gets 200 for own device attachment');
$check($send('GET', "/plugin/nautobot/image/{$d1RackAttUuid}?device={$d1->device_id}", [], null, $restricted)->getStatusCode() === 200,
    'item5: restricted user gets 200 for own device rack attachment');
$check($send('GET', "/plugin/nautobot/image/{$d1LocAttUuid}?device={$d1->device_id}", [], null, $restricted)->getStatusCode() === 200,
    'item5: restricted user gets 200 for own device location attachment');
$check($send('GET', "/plugin/nautobot/image/{$otherAttUuid}", [], null, $globalRead)->getStatusCode() === 200,
    'item5: global-read user gets 200 for fleet attachment');

echo "\n=== ITEM 6: Topology history last_discovered gating ===\n";
if (Schema::hasTable('nautobot_topology_state')) {
    DB::table('nautobot_topology_state')->truncate();
    DB::table('nautobot_topology_events')->truncate();
}
if (Schema::hasTable('nautobot_topology_meta')) {
    DB::table('nautobot_topology_meta')->truncate();
}
Artisan::call('nautobot:record-topology', ['--device' => $d1->device_id]);
// Simulate link absent, SAME last_discovered -> repeated runs must produce ZERO disappearance events.
DB::table('links')->where('local_device_id', $d1->device_id)->delete();
Artisan::call('nautobot:record-topology', ['--device' => $d1->device_id]);
Artisan::call('nautobot:record-topology', ['--device' => $d1->device_id]);
Artisan::call('nautobot:record-topology', ['--device' => $d1->device_id]);
$disappearedSameDisc = count(array_filter(TopologyHistoryStore::readOnly((int) $d1->device_id), static fn (array $e): bool => ($e['event'] ?? '') === 'Neighbor disappeared'));
$check($disappearedSameDisc === 0,
    'item6: repeated runs with unchanged last_discovered produce 0 disappearance events',
    "count={$disappearedSameDisc}");

// 1st missed discovery (new last_discovered) -> still 0 disappeared.
DB::table('devices')->where('device_id', $d1->device_id)->update(['last_discovered' => '2026-12-28 12:00:00']);
Artisan::call('nautobot:record-topology', ['--device' => $d1->device_id]);
$disappearedMiss1 = count(array_filter(TopologyHistoryStore::readOnly((int) $d1->device_id), static fn (array $e): bool => ($e['event'] ?? '') === 'Neighbor disappeared'));
$check($disappearedMiss1 === 0, 'item6: 1st missed discovery produces 0 disappearance events', "count={$disappearedMiss1}");

// 2nd missed discovery (new last_discovered) -> exactly 1 disappeared.
DB::table('devices')->where('device_id', $d1->device_id)->update(['last_discovered' => '2026-12-28 18:00:00']);
Artisan::call('nautobot:record-topology', ['--device' => $d1->device_id]);
$disappearedMiss2 = count(array_filter(TopologyHistoryStore::readOnly((int) $d1->device_id), static fn (array $e): bool => ($e['event'] ?? '') === 'Neighbor disappeared'));
$check($disappearedMiss2 === 1, 'item6: 2nd missed discovery produces exactly 1 disappearance event', "count={$disappearedMiss2}");

// Verify collectLinksForDevice throws on DB error and command skips device + reports failure.
$linksRenamed = false;
try {
    Schema::rename('links', 'links_tmp_ci');
    $linksRenamed = true;
    $threw = false;
    try {
        \LibreNMS\Plugins\Nautobot\Console\RecordTopologyHistoryCommand::collectLinksForDevice((int) $d1->device_id);
    } catch (Throwable) {
        $threw = true;
    }
    $cmdCode = Artisan::call('nautobot:record-topology', ['--device' => $d1->device_id]);
    $check($threw === true && $cmdCode !== 0,
        'item6: DB error throws from collectLinksForDevice and fails command without recording misses',
        'threw='.var_export($threw, true)." exit={$cmdCode}");
} finally {
    if ($linksRenamed) {
        Schema::rename('links_tmp_ci', 'links');
    }
}

echo "\n=== ITEM 7: MCP JSON-RPC 2.0 protocol conformance ===\n";
$mcpHeaders = ['Authorization' => "Bearer {$bearerToken}", 'Content-Type' => 'application/json'];
$r = $send('POST', '/api/nautobot/v1/mcp', $mcpHeaders, json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => []]));
$j = json_decode((string) $r->getContent(), true);
$expectedVer = defined(NautobotServiceProvider::class.'::VERSION') ? NautobotServiceProvider::VERSION : 'MISSING';
$check($r->getStatusCode() === 200 && ($j['result']['serverInfo']['version'] ?? '') === $expectedVer,
    'item7: initialize returns serverInfo.version from NautobotServiceProvider::VERSION',
    "status={$r->getStatusCode()} ver=".($j['result']['serverInfo']['version'] ?? 'none')." expected={$expectedVer}");

$r = $send('POST', '/api/nautobot/v1/mcp', $mcpHeaders, json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']));
$check($r->getStatusCode() === 202 && (string) $r->getContent() === '',
    'item7: notification (no id) returns HTTP 202 with empty body',
    "status={$r->getStatusCode()} body=".json_encode((string) $r->getContent()));

$r = $send('POST', '/api/nautobot/v1/mcp', $mcpHeaders, json_encode(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'ping']));
$rawObj = json_decode((string) $r->getContent(), false);
$check($r->getStatusCode() === 200 && isset($rawObj->result) && $rawObj->result instanceof stdClass,
    'item7: ping returns HTTP 200 with empty object {}',
    "status={$r->getStatusCode()} body=".(string) $r->getContent());

$r = $send('POST', '/api/nautobot/v1/mcp', $mcpHeaders, json_encode(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/list']));
$listObj = json_decode((string) $r->getContent(), false);
$toolsByName = [];
foreach ($listObj->result->tools ?? [] as $t) {
    $toolsByName[$t->name] = $t;
}
$traceSchemaOk = isset($toolsByName['get_cable_trace'])
    && ($toolsByName['get_cable_trace']->inputSchema->properties->interface_id->type ?? '') === 'string'
    && ($toolsByName['get_cable_trace']->inputSchema->properties->device_id->type ?? '') === 'integer'
    && in_array('interface_id', $toolsByName['get_cable_trace']->inputSchema->required ?? [], true);
$emptyPropsObj = isset($toolsByName['get_monitoring_gaps'])
    && ($toolsByName['get_monitoring_gaps']->inputSchema->properties instanceof stdClass)
    && isset($toolsByName['get_undocumented_devices'])
    && ($toolsByName['get_undocumented_devices']->inputSchema->properties instanceof stdClass);
$check($r->getStatusCode() === 200 && count($toolsByName) === 12 && $traceSchemaOk && $emptyPropsObj,
    'item7: tools/list returns 12 valid JSON Schemas (interface_id=string, empty props={})',
    'count='.count($toolsByName).' traceOk='.var_export($traceSchemaOk, true).' emptyObj='.var_export($emptyPropsObj, true));

$r = $send('POST', '/api/nautobot/v1/mcp', $mcpHeaders, '{bad-json');
$j = json_decode((string) $r->getContent(), true);
$check($r->getStatusCode() === 200 && ($j['error']['code'] ?? 0) === -32700,
    'item7: parse error => HTTP 200 code -32700', "status={$r->getStatusCode()} err=".json_encode($j['error'] ?? null));

$r = $send('POST', '/api/nautobot/v1/mcp', $mcpHeaders, json_encode(['foo' => 'bar']));
$j = json_decode((string) $r->getContent(), true);
$check($r->getStatusCode() === 200 && ($j['error']['code'] ?? 0) === -32600,
    'item7: invalid request => HTTP 200 code -32600', "status={$r->getStatusCode()} err=".json_encode($j['error'] ?? null));

$r = $send('POST', '/api/nautobot/v1/mcp', $mcpHeaders, json_encode(['jsonrpc' => '2.0', 'id' => 4, 'method' => 'unknown/method']));
$j = json_decode((string) $r->getContent(), true);
$check($r->getStatusCode() === 200 && ($j['error']['code'] ?? 0) === -32601,
    'item7: unknown method => HTTP 200 code -32601', "status={$r->getStatusCode()} err=".json_encode($j['error'] ?? null));

$r = $send('POST', '/api/nautobot/v1/mcp', $mcpHeaders, json_encode(['jsonrpc' => '2.0', 'id' => 5, 'method' => 'tools/call', 'params' => ['name' => 'no_such_tool', 'arguments' => []]]));
$j = json_decode((string) $r->getContent(), true);
$check($r->getStatusCode() === 200 && ($j['error']['code'] ?? 0) === -32602,
    'item7: unknown tool => HTTP 200 code -32602', "status={$r->getStatusCode()} err=".json_encode($j['error'] ?? null));

$r = $send('POST', '/api/nautobot/v1/mcp', $mcpHeaders, json_encode(['jsonrpc' => '2.0', 'id' => 6, 'method' => 'tools/call', 'params' => ['name' => 'get_device_context', 'arguments' => ['device_id' => 'not-an-int']]]));
$j = json_decode((string) $r->getContent(), true);
$check($r->getStatusCode() === 200 && ($j['error']['code'] ?? 0) === -32602,
    'item7: bad argument type => HTTP 200 code -32602', "status={$r->getStatusCode()} err=".json_encode($j['error'] ?? null));

$r = $send('POST', '/api/nautobot/v1/mcp', $mcpHeaders, json_encode(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call', 'params' => ['name' => 'get_device_context', 'arguments' => ['device_id' => (int) $d1->device_id]]]));
$j = json_decode((string) $r->getContent(), true);
$toolOut = json_decode((string) ($j['result']['content'][0]['text'] ?? '{}'), true);
$check($r->getStatusCode() === 200 && ($j['result']['isError'] ?? true) === false && ($toolOut['device']['name'] ?? '') === 'sw-alpha',
    'item7: valid tools/call => HTTP 200 isError=false name=sw-alpha', "status={$r->getStatusCode()} body=".substr((string) $r->getContent(), 0, 180));

$r = $send('POST', '/api/nautobot/v1/mcp', $mcpHeaders, json_encode(['jsonrpc' => '2.0', 'id' => 8, 'method' => 'tools/call', 'params' => ['name' => 'get_device_context', 'arguments' => ['device_id' => 99999]]]));
$j = json_decode((string) $r->getContent(), true);
$check($r->getStatusCode() === 200 && ($j['result']['isError'] ?? false) === true,
    'item7: tool execution failure => HTTP 200 isError=true', "status={$r->getStatusCode()} body=".substr((string) $r->getContent(), 0, 180));

echo "\n=== ITEM 8: Explicit Golden Config remediation job ===\n";
$setPluginSettings(['golden_config_remediation_job' => '']);
$rUnset = $send('GET', "/device/{$d1->device_id}/nautobot", ['Accept' => 'text/html'], null, $admin);
$htmlUnset = (string) $rUnset->getContent();
$check($rUnset->getStatusCode() === 200 && ! str_contains($htmlUnset, 'Run backup-job') && ! str_contains($htmlUnset, 'Run golden-remediate-uuid-1234'),
    'item8: no Golden Config remediation button when setting is empty',
    "status={$rUnset->getStatusCode()}");

$setPluginSettings(['golden_config_remediation_job' => 'golden-remediate-uuid-1234']);
$rSet = $send('GET', "/device/{$d1->device_id}/nautobot", ['Accept' => 'text/html'], null, $admin);
$htmlSet = (string) $rSet->getContent();
$check($rSet->getStatusCode() === 200 && str_contains($htmlSet, 'data-nb-run-job="golden-remediate-uuid-1234"') && str_contains($htmlSet, 'data-nb-confirm-job='),
    'item8: Golden Config remediation button shown with confirmation when explicitly set and allowlisted',
    "status={$rSet->getStatusCode()}");

$setPluginSettings(['golden_config_remediation_job' => 'unlisted-job-id']);
$rBad = $send('GET', "/device/{$d1->device_id}/nautobot", ['Accept' => 'text/html'], null, $admin);
$htmlBad = (string) $rBad->getContent();
$check($rBad->getStatusCode() === 200 && ! str_contains($htmlBad, 'data-nb-run-job="unlisted-job-id"'),
    'item8: Golden Config remediation button hidden when not in allowed_jobs',
    "status={$rBad->getStatusCode()}");
$setPluginSettings();

echo "\n=== ITEM 9: NautobotMenu authorization ===\n";
$menu = new NautobotMenu();
$app->make('auth')->guard('web')->setUser($admin);
$mAdmin = $menu->authorize($admin);
$app->make('auth')->guard('web')->setUser($globalRead);
$mGlobal = $menu->authorize($globalRead);
$app->make('auth')->guard('web')->setUser($restricted);
$mRestricted = $menu->authorize($restricted);
$check($mAdmin === true && $mGlobal === true && $mRestricted === false,
    'item9: NautobotMenu::authorize allows admin & global-read, hides from restricted user',
    'admin='.var_export($mAdmin, true).' global='.var_export($mGlobal, true).' restricted='.var_export($mRestricted, true));

echo "\n=== ITEM 11: Full page authorization matrix ===\n";
$matrix = [
    ['/plugin/nautobot', 200, 200, 403],
    ['/plugin/nautobot/firmware', 200, 200, 403],
    ['/plugin/nautobot/security', 200, 200, 403],
    ['/plugin/nautobot/spares', 200, 200, 403],
    ['/plugin/nautobot/site-package', 200, 200, 403],
    ['/plugin/nautobot/export-eol', 200, 200, 403],
    ['/plugin/nautobot/settings', 200, 403, 403],
    ['/plugin/nautobot/health', 200, 403, 403],
    ['/plugin/nautobot/api/health', 200, 403, 403],
    ["/device/{$d1->device_id}/nautobot", 200, 200, 200],
    ["/device/{$d2->device_id}/nautobot", 200, 200, 403],
];
foreach ($matrix as [$uri, $expAdmin, $expGlobal, $expRestricted]) {
    $sA = $send('GET', $uri, ['Accept' => 'text/html'], null, $admin)->getStatusCode();
    $sG = $send('GET', $uri, ['Accept' => 'text/html'], null, $globalRead)->getStatusCode();
    $sR = $send('GET', $uri, ['Accept' => 'text/html'], null, $restricted)->getStatusCode();
    $check($sA === $expAdmin && $sG === $expGlobal && $sR === $expRestricted,
        "matrix: {$uri} => admin={$sA} global={$sG} restricted={$sR}",
        "expected {$expAdmin}/{$expGlobal}/{$expRestricted}");
}

echo "\nSUMMARY: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
