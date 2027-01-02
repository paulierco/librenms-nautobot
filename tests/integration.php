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

// Safety guard: refuse to touch /opt/librenms or any non-CI database.
if (str_starts_with((string) realpath($lnmsRoot), '/opt/librenms')) {
    fwrite(STDERR, "Refusing to run destructive migrations against /opt/librenms.\n");
    exit(1);
}
$dbConn = (string) config('database.default');
$dbName = (string) config("database.connections.{$dbConn}.database");
if ($dbConn === 'sqlite') {
    // Allowed isolated SQLite database.
} elseif (in_array($dbConn, ['mysql', 'mariadb'], true)) {
    if (getenv('NAUTOBOT_CI_ALLOW_MYSQL') !== '1' || $dbName !== 'librenms_nautobot_ci') {
        fwrite(STDERR, "Refusing to run destructive migrations on {$dbConn} database '{$dbName}'. Requires NAUTOBOT_CI_ALLOW_MYSQL=1 and DB_DATABASE=librenms_nautobot_ci.\n");
        exit(1);
    }
} else {
    fwrite(STDERR, "Integration test requires DB_CONNECTION=sqlite, or mysql/mariadb on librenms_nautobot_ci (got {$dbConn}).\n");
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
use LibreNMS\Plugins\Nautobot\Hooks\NautobotDeviceOverview;
use LibreNMS\Plugins\Nautobot\Hooks\NautobotMenu;
use LibreNMS\Plugins\Nautobot\Hooks\NautobotPortTab;
use LibreNMS\Plugins\Nautobot\Hooks\NautobotSettingsMenu;
use LibreNMS\Plugins\Nautobot\NautobotServiceProvider;
use LibreNMS\Plugins\Nautobot\Services\IssueHistoryStore;
use LibreNMS\Plugins\Nautobot\Services\SettingsStore;
use LibreNMS\Plugins\Nautobot\Services\StateTableHelper;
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

// 1. Fresh database schema (LibreNMS + plugin migrations).
echo "=== Migrating {$dbConn} database ===\n";
if (! in_array('--no-fresh', $argv, true)) {
    $migExit = Artisan::call('migrate:fresh', ['--force' => true]);
    if ($migExit !== 0) {
        fwrite(STDERR, "migrate:fresh failed (exit {$migExit}):\n".Artisan::output()."\n");
        exit(1);
    }
} else {
    foreach (['devices_perms', 'links', 'ports', 'devices', 'users', 'model_has_roles', 'model_has_permissions', 'nautobot_api_metrics', 'nautobot_api_samples', 'nautobot_suppression_state', 'nautobot_topology_state', 'nautobot_topology_events', 'nautobot_topology_meta', 'nautobot_issues'] as $tbl) {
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
$m3 = $pluginRoot.'/database/migrations/2026_12_30_000003_create_nautobot_issues_table.php';
$m4 = $pluginRoot.'/database/migrations/2027_01_01_000004_create_doc_and_compliance_tables.php';
$m5 = $pluginRoot.'/database/migrations/2027_01_01_000005_add_history_version_and_accepted_columns.php';
$m6 = $pluginRoot.'/database/migrations/2027_01_01_000006_add_exception_target_columns.php';
$m7 = $pluginRoot.'/database/migrations/2027_01_01_000007_create_nautobot_task_runs_table.php';
$m8 = $pluginRoot.'/database/migrations/2027_01_01_000008_widen_topology_peer_columns.php';
if (is_file($m1) && ! Schema::hasTable('nautobot_api_metrics')) {
    (require $m1)->up();
}
if (is_file($m3) && ! Schema::hasTable('nautobot_issues')) {
    (require $m3)->up();
}
if (is_file($m4)) {
    (require $m4)->up();
}
if (is_file($m5)) {
    (require $m5)->up();
}
if (is_file($m6)) {
    (require $m6)->up();
}
if (is_file($m7)) {
    (require $m7)->up();
}
if (is_file($m8)) {
    (require $m8)->up();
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
// Seed fake Nautobot responses: configurable device statuses & locations for v1.27.3 tests.
$nbStatusOverrides = [];
$nbLocationOverrides = [];
$nbOmitDevices = [];
$nbForceTruncated = false;
$nbStatus500 = false;
$nbZeroDevices = false;
$nbInterfacesOverride = null;
$nbGraphql500 = false;
$nbCircuitTermOverrides = [];
$nbCircuitOverrides = [];
$nbFleetCircuitsOverride = null;
$nbLocationsList = [
    ['id' => $d1LocUuid, 'name' => 'HQ', 'display' => 'HQ', 'latitude' => 46.1866, 'longitude' => 21.3123],
    ['id' => 'loc-2', 'name' => 'DC2', 'display' => 'DC2', 'latitude' => null, 'longitude' => null],
];
$nbExtraDevices = [];
$nbDeviceByIdOverrides = [];
$nbVcPeersOverride = null;
$nbRedirectTarget = null;
$nbRedirectHits = [];
$nbNotesFail500 = false;
$nbInterfacesByDevice = [];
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
    &$writes, &$gcNonCompliant, &$nbStatusOverrides, &$nbLocationOverrides, &$nbOmitDevices, &$nbForceTruncated,
    &$nbStatus500, &$nbZeroDevices,
    &$nbInterfacesOverride, &$nbGraphql500, &$nbCircuitTermOverrides, &$nbCircuitOverrides, &$nbFleetCircuitsOverride,
    &$nbLocationsList, &$nbExtraDevices, &$nbDeviceByIdOverrides, &$nbVcPeersOverride,
    &$nbRedirectTarget, &$nbRedirectHits, &$nbNotesFail500, &$nbInterfacesByDevice,
    $nbUrl, $tinyPng,
    $nbDeviceA, $nbDeviceB, $d1Uuid, $d2Uuid, $d1IfUuid, $d2IfUuid,
    $ownCableUuid, $foreignCableUuid, $foreignLinkUuid,
    $d1RackUuid, $d1LocUuid, $d1AttUuid, $d1RackAttUuid, $d1LocAttUuid, $otherAttUuid
) {
    $method = strtoupper($req->method());
    $url = $req->url();
    $host = (string) (parse_url($url, PHP_URL_HOST) ?? '');
    $path = (string) (parse_url($url, PHP_URL_PATH) ?? '');
    parse_str((string) (parse_url($url, PHP_URL_QUERY) ?? ''), $qs);

    if ($nbRedirectTarget !== null) {
        $targetHost = (string) (parse_url($nbRedirectTarget, PHP_URL_HOST) ?? '');
        $targetScheme = (string) (parse_url($nbRedirectTarget, PHP_URL_SCHEME) ?? '');
        $reqScheme = (string) (parse_url($url, PHP_URL_SCHEME) ?? '');
        if ($host === $targetHost && $reqScheme === $targetScheme) {
            $nbRedirectHits[] = ['method' => $method, 'url' => $url, 'auth' => $req->header('Authorization')];

            return Http::response(['id' => 'redirected-ok', 'nautobot-version' => '3.2.11'], 200);
        }

        return Http::response('', 301, ['Location' => rtrim($nbRedirectTarget, '/').$path]);
    }

    if (in_array($method, ['POST', 'PATCH', 'PUT', 'DELETE'], true)) {
        $writes[] = ['method' => $method, 'path' => $path, 'data' => $req->data()];
    }

    if ($path === '/api/graphql/') {
        if ($nbGraphql500) {
            return Http::response(['detail' => 'simulated GraphQL 500'], 500);
        }

        return Http::response(['data' => ['__typename' => 'Query']], 200);
    }
    if ($path === '/api/extras/notes/' && $method === 'POST') {
        if ($nbNotesFail500) {
            return Http::response(['detail' => 'simulated notes 500'], 500);
        }

        return Http::response(['id' => 'note-1'], 201);
    }
    if ($path === '/api/dcim/interfaces/') {
        $devFilter = (string) ($qs['device'] ?? $qs['device_id'] ?? '');
        if ($devFilter !== '' && isset($nbInterfacesByDevice[$devFilter])) {
            [$st, $body] = $nbInterfacesByDevice[$devFilter];

            return Http::response($body, $st);
        }
    }
    if ($path === '/api/dcim/interfaces/' && $nbInterfacesOverride !== null) {
        if ($nbInterfacesOverride === '500') {
            return Http::response(['detail' => 'simulated interfaces 500'], 500);
        }
        if (is_array($nbInterfacesOverride)) {
            return Http::response(['count' => count($nbInterfacesOverride), 'next' => null, 'results' => $nbInterfacesOverride], 200);
        }
    }
    if (preg_match('#^/api/circuits/circuit-terminations/([^/]+)/$#', $path, $tm) === 1 && isset($nbCircuitTermOverrides[$tm[1]])) {
        [$st, $body] = $nbCircuitTermOverrides[$tm[1]];

        return Http::response($body, $st);
    }
    if (preg_match('#^/api/circuits/circuits/([^/]+)/$#', $path, $cm) === 1 && isset($nbCircuitOverrides[$cm[1]])) {
        [$st, $body] = $nbCircuitOverrides[$cm[1]];

        return Http::response($body, $st);
    }
    if ($path === '/api/status/') {
        if ($nbStatus500) {
            return Http::response(['detail' => 'simulated status 500'], 500);
        }

        return Http::response(['nautobot-version' => '3.2.11', 'nautobot-apps' => ['nautobot_golden_config' => '2.0.0']], 200);
    }
    if ($path === '/api/dcim/locations/') {
        return Http::response(['count' => count($nbLocationsList), 'next' => null, 'results' => $nbLocationsList], 200);
    }
    if ($path === '/api/dcim/devices/') {
        if ($nbVcPeersOverride !== null && (! empty($qs['virtual_chassis']) || ! empty($qs['virtual_chassis_id']))) {
            return Http::response(['count' => count($nbVcPeersOverride), 'next' => null, 'results' => $nbVcPeersOverride], 200);
        }
        if ($nbZeroDevices) {
            return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
        }
        $devA = $nbDeviceA;
        if (isset($nbStatusOverrides['sw-alpha'])) {
            $devA['status'] = ['name' => $nbStatusOverrides['sw-alpha'], 'color' => 'f59e0b'];
        }
        if (isset($nbLocationOverrides['sw-alpha'])) {
            $devA['location'] = $nbLocationOverrides['sw-alpha'];
        }
        $devB = $nbDeviceB;
        if (isset($nbStatusOverrides['sw-beta'])) {
            $devB['status'] = ['name' => $nbStatusOverrides['sw-beta'], 'color' => 'f59e0b'];
        }
        if (isset($nbLocationOverrides['sw-beta'])) {
            $devB['location'] = $nbLocationOverrides['sw-beta'];
        }
        $allDevs = array_values(array_filter(
            array_merge([$devA, $devB], $nbExtraDevices),
            static fn (array $d): bool => ! in_array((string) ($d['name'] ?? ''), $nbOmitDevices, true)
        ));
        if (! empty($qs['status'])) {
            $want = strtolower((string) $qs['status']);
            $allDevs = array_values(array_filter($allDevs, static fn (array $d): bool => strtolower((string) ($d['status']['name'] ?? '')) === $want));
        }
        $name = (string) ($qs['name'] ?? '');
        if ($name !== '') {
            $matched = array_values(array_filter($allDevs, static fn (array $d): bool => $d['name'] === $name || $d['name'].'.example.com' === $name));

            return Http::response(['count' => count($matched), 'next' => null, 'results' => $matched], 200);
        }

        if ($nbForceTruncated) {
            return Http::response(['count' => count($allDevs) + 100, 'next' => "{$nbUrl}/api/dcim/devices/?offset=9999", 'results' => array_slice($allDevs, 0, 1)], 200);
        }

        return Http::response(['count' => count($allDevs), 'next' => null, 'results' => $allDevs], 200);
    }
    if (preg_match('#^/api/dcim/devices/([^/]+)/$#', $path, $dm) === 1 && isset($nbDeviceByIdOverrides[$dm[1]])) {
        if ($method === 'PATCH') {
            return Http::response(array_merge($nbDeviceByIdOverrides[$dm[1]], $req->data()), 200);
        }

        return Http::response($nbDeviceByIdOverrides[$dm[1]], 200);
    }
    if ($path === "/api/dcim/devices/{$d1Uuid}/") {
        if ($method === 'PATCH') {
            return Http::response(array_merge($nbDeviceA, $req->data()), 200);
        }

        return Http::response($nbDeviceA, 200);
    }
    if ($path === '/api/circuits/circuits/' && is_array($nbFleetCircuitsOverride)) {
        return Http::response([
            'count' => count($nbFleetCircuitsOverride),
            'next' => null,
            'results' => $nbFleetCircuitsOverride,
        ], 200);
    }
    if ($path === '/api/circuits/circuit-terminations/' && is_array($nbFleetCircuitsOverride)) {
        $terms = [];
        foreach ($nbFleetCircuitsOverride as $ck) {
            if (is_array($ck['termination_a'] ?? null)) {
                $terms[] = [
                    'id' => 'term-'.$ck['id'],
                    'term_side' => 'A',
                    'circuit' => ['id' => $ck['id'], 'cid' => $ck['cid']],
                    'location' => $ck['termination_a']['location'] ?? null,
                ];
            }
        }

        return Http::response(['count' => count($terms), 'next' => null, 'results' => $terms], 200);
    }
    if ($path === "/api/dcim/devices/{$d2Uuid}/") {
        if ($method === 'PATCH') {
            return Http::response(array_merge($nbDeviceB, $req->data()), 200);
        }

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

echo "\n=== ITEM 9: Hook authorization via PluginManager::call() (DI user resolution) ===\n";
$pm = new \App\Plugins\PluginManager();
$pubMenu = $pm->publishHook('nautobot', \LibreNMS\Interfaces\Plugins\Hooks\MenuEntryHook::class, NautobotMenu::class);
$pubSettings = $pm->publishHook('nautobot', \LibreNMS\Interfaces\Plugins\Hooks\MenuEntryHook::class, NautobotSettingsMenu::class);
$pubPort = $pm->publishHook('nautobot', \LibreNMS\Interfaces\Plugins\Hooks\PortTabHook::class, NautobotPortTab::class);
$pubOverview = $pm->publishHook('nautobot', \LibreNMS\Interfaces\Plugins\Hooks\DeviceOverviewHook::class, NautobotDeviceOverview::class);
$check($pubMenu && $pubSettings && $pubPort && $pubOverview,
    'item9: PluginManager::publishHook registers all 4 Nautobot hooks');

$renderMenuViews = static function (array $entries): array {
    $out = [];
    foreach ($entries as [$viewName, $data]) {
        $out[$viewName] = view($viewName, $data)->render();
    }

    return $out;
};

// Regression proof: old authorize(User $user) signature fails under app()->call() even for admin.
$oldStyleHook = new class extends \App\Plugins\Hooks\MenuEntryHook {
    public function authorize(User $user): bool
    {
        return NautobotServiceProvider::isEnabled() && SettingsStore::canViewFleet($user);
    }
};
$app->make('auth')->guard('web')->setUser($admin);
$oldStyleRes = (bool) $app->call([$oldStyleHook, 'authorize'], ['pluginName' => 'nautobot', 'settings' => []]);
$check($oldStyleRes === false,
    'item9: old authorize(User $user) signature fails under app()->call() (DI injects empty User)',
    'got='.var_export($oldStyleRes, true));

// Direct call sanity check (kept alongside PluginManager::call tests below).
$menu = new NautobotMenu();
$settingsMenu = new NautobotSettingsMenu();
$check($menu->authorize($admin) === true && $menu->authorize($globalRead) === true && $menu->authorize($restricted) === false && $menu->authorize(null) === false,
    'item9: NautobotMenu::authorize allows admin & global-read, hides from restricted & null');
$check($settingsMenu->authorize($admin) === true && $settingsMenu->authorize($globalRead) === false && $settingsMenu->authorize($restricted) === false && $settingsMenu->authorize(null) === false,
    'item9: NautobotSettingsMenu::authorize allows admin only');

// Admin via PluginManager::call(): sees both Nautobot — Overview and Nautobot — Settings.
$app->make('auth')->guard('web')->setUser($admin);
$menuAdmin = $pm->call(\LibreNMS\Interfaces\Plugins\Hooks\MenuEntryHook::class, [], 'nautobot');
$menuAdminHtml = $renderMenuViews($menuAdmin);
$check(
    array_keys($menuAdminHtml) === ['nautobot::hooks.menu-nautobot', 'nautobot::hooks.menu-nautobot-settings']
    && str_contains($menuAdminHtml['nautobot::hooks.menu-nautobot'], 'Nautobot — Overview')
    && str_contains($menuAdminHtml['nautobot::hooks.menu-nautobot-settings'], 'Nautobot — Settings')
    && str_contains($menuAdminHtml['nautobot::hooks.menu-nautobot'], route('nautobot.overview'))
    && str_contains($menuAdminHtml['nautobot::hooks.menu-nautobot-settings'], route('nautobot.settings')),
    'item9: PluginManager::call(MenuEntryHook) shows Overview and Settings for admin',
    'views='.json_encode(array_keys($menuAdminHtml))
);

// Global-read via PluginManager::call(): sees Overview only, not Settings.
$app->make('auth')->guard('web')->setUser($globalRead);
$menuGlobal = $pm->call(\LibreNMS\Interfaces\Plugins\Hooks\MenuEntryHook::class, [], 'nautobot');
$menuGlobalHtml = $renderMenuViews($menuGlobal);
$check(
    array_keys($menuGlobalHtml) === ['nautobot::hooks.menu-nautobot']
    && str_contains($menuGlobalHtml['nautobot::hooks.menu-nautobot'], 'Nautobot — Overview'),
    'item9: PluginManager::call(MenuEntryHook) shows Overview only for global-read',
    'views='.json_encode(array_keys($menuGlobalHtml))
);

// Restricted user via PluginManager::call(): sees neither.
$app->make('auth')->guard('web')->setUser($restricted);
$menuRestricted = $pm->call(\LibreNMS\Interfaces\Plugins\Hooks\MenuEntryHook::class, [], 'nautobot');
$check($menuRestricted === [],
    'item9: PluginManager::call(MenuEntryHook) hides both entries from restricted user',
    'count='.count($menuRestricted));

// Unauthenticated / logged out via PluginManager::call(): sees neither (no TypeError/exception).
$app->make('auth')->guard('web')->logout();
$menuGuest = $pm->call(\LibreNMS\Interfaces\Plugins\Hooks\MenuEntryHook::class, [], 'nautobot');
$check(auth()->user() === null && $menuGuest === [],
    'item9: PluginManager::call(MenuEntryHook) hides both entries when logged out',
    'count='.count($menuGuest));

// PortTabHook & DeviceOverviewHook resolve ?Authenticatable $user cleanly via PluginManager::hasHooks() & call().
foreach (['admin' => $admin, 'global' => $globalRead, 'restricted' => $restricted, 'guest' => null] as $label => $u) {
    if ($u !== null) {
        $app->make('auth')->guard('web')->setUser($u);
    } else {
        $app->make('auth')->guard('web')->logout();
    }
    $hasPort = $pm->hasHooks(\LibreNMS\Interfaces\Plugins\Hooks\PortTabHook::class, ['port' => $p1], 'nautobot');
    $hasOverview = $pm->hasHooks(\LibreNMS\Interfaces\Plugins\Hooks\DeviceOverviewHook::class, ['device' => $d1], 'nautobot');
    $portViews = $pm->call(\LibreNMS\Interfaces\Plugins\Hooks\PortTabHook::class, ['port' => $p1], 'nautobot');
    $overviewViews = $pm->call(\LibreNMS\Interfaces\Plugins\Hooks\DeviceOverviewHook::class, ['device' => $d1], 'nautobot');
    $check($hasPort === true && $hasOverview === true && count($portViews) === 1 && count($overviewViews) === 1,
        "item9: PortTabHook & DeviceOverviewHook resolve cleanly via PluginManager for {$label}",
        'hasPort='.var_export($hasPort, true).' hasOv='.var_export($hasOverview, true).' portCount='.count($portViews).' ovCount='.count($overviewViews));
}

// Verify NautobotServiceProvider::boot() publishes both MenuEntryHook entries alongside PortTab and DeviceOverview.
$bootPm = new class extends \App\Plugins\PluginManager {
    /** @var array<string, list<string>> */
    public array $published = [];

    public function publishHook(string $pluginName, string $hookType, string $implementationClass): bool
    {
        $this->published[$hookType][] = $implementationClass;

        return true;
    }

    public function pluginEnabled(string $pluginName): bool
    {
        return true;
    }
};
(new NautobotServiceProvider($app))->boot($bootPm);
$check(
    ($bootPm->published[\LibreNMS\Interfaces\Plugins\Hooks\MenuEntryHook::class] ?? []) === [NautobotMenu::class, NautobotSettingsMenu::class]
    && ($bootPm->published[\LibreNMS\Interfaces\Plugins\Hooks\PortTabHook::class] ?? []) === [NautobotPortTab::class]
    && ($bootPm->published[\LibreNMS\Interfaces\Plugins\Hooks\DeviceOverviewHook::class] ?? []) === [NautobotDeviceOverview::class],
    'item9: NautobotServiceProvider::boot() publishes Menu, SettingsMenu, PortTab, and DeviceOverview hooks',
    json_encode($bootPm->published)
);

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

echo "\n=== v1.27.3 ITEM 1: Mute ownership semantics (a, b, c, dry-run, legacy both-reasons, expired maint) ===\n";
$resetMute = static function () use ($d1, $d2): void {
    DB::table('nautobot_suppression_state')->delete();
    DB::table('alert_schedulables')->delete();
    DB::table('alert_schedule')->delete();
    DB::table('devices')->whereIn('device_id', [$d1->device_id, $d2->device_id])->update(['disable_notify' => 0]);
};

// 1(a): Planned -> plugin mutes -> engineer sets 0 -> Active (drops reason) -> engineer sets 1 -> sync-status --unmute-active leaves 1!
$resetMute();
$nbStatusOverrides = ['sw-alpha' => 'Planned', 'sw-beta' => 'Active'];
Artisan::call('nautobot:sync-status');
$d1M = (int) Device::query()->find($d1->device_id)->disable_notify;
DB::table('devices')->where('device_id', $d1->device_id)->update(['disable_notify' => 0]);
$nbStatusOverrides = ['sw-alpha' => 'Custom-NoMute', 'sw-beta' => 'Active'];
Artisan::call('nautobot:sync-status'); // status in neither list -> must still drop nautobot_status!
$rowAfterCustom = DB::table('nautobot_suppression_state')->where('device_id', $d1->device_id)->first();
DB::table('devices')->where('device_id', $d1->device_id)->update(['disable_notify' => 1]);
$nbStatusOverrides = ['sw-alpha' => 'Active', 'sw-beta' => 'Active'];
Artisan::call('nautobot:sync-status', ['--unmute-active' => true]);
$d1AfterA = (int) Device::query()->find($d1->device_id)->disable_notify;
$check($d1M === 1 && $rowAfterCustom === null && $d1AfterA === 1,
    'v1273-item1a: unmuted device drops nautobot_status even on custom status; later manual mute stays muted',
    "initialMute={$d1M} rowLeft=".($rowAfterCustom ? 'yes' : 'no')." final={$d1AfterA}");

// 1(b): sync-maintenance on unmuted device -> engineer sets 1 -> sync-status Maintenance -> Active must leave 1 (with manual_preexisting=1, NOT just blocked by maintenance)!
$resetMute();
$nbStatusOverrides = ['sw-alpha' => 'Maintenance', 'sw-beta' => 'Active'];
Artisan::call('nautobot:sync-maintenance', ['--hours' => 4]);
DB::table('devices')->where('device_id', $d1->device_id)->update(['disable_notify' => 1]);
Artisan::call('nautobot:sync-status');
$row1b = DB::table('nautobot_suppression_state')->where('device_id', $d1->device_id)->first();
$nbStatusOverrides = ['sw-alpha' => 'Active', 'sw-beta' => 'Active'];
Artisan::call('nautobot:sync-status', ['--unmute-active' => true]);
$d1AfterB = (int) Device::query()->find($d1->device_id)->disable_notify;
$check($row1b !== null && ! empty($row1b->manual_preexisting) && $d1AfterB === 1,
    'v1273-item1b: maintenance-only row does not decide mute ownership; engineer mute preserved',
    'manual_preexisting='.($row1b ? (string) $row1b->manual_preexisting : 'null')." d1.disable_notify={$d1AfterB}");

// 1(c): sync-status mutes Maintenance -> sync-maintenance creates window -> Active unmutes WITHOUT --expire-finished!
$resetMute();
$nbStatusOverrides = ['sw-alpha' => 'Maintenance', 'sw-beta' => 'Active'];
Artisan::call('nautobot:sync-status');
Artisan::call('nautobot:sync-maintenance', ['--hours' => 4]);
$nbStatusOverrides = ['sw-alpha' => 'Active', 'sw-beta' => 'Active'];
Artisan::call('nautobot:sync-status', ['--unmute-active' => true]);
$d1AfterC = (int) Device::query()->find($d1->device_id)->disable_notify;
$check($d1AfterC === 0,
    'v1273-item1c: nautobot_maintenance does not block unmute without --expire-finished',
    "d1.disable_notify={$d1AfterC}");

// 1(d): --dry-run must NOT write anything to nautobot_suppression_state (even with an expired row or unmuted status row!).
$resetMute();
$nbStatusOverrides = ['sw-alpha' => 'Planned', 'sw-beta' => 'Active'];
Artisan::call('nautobot:sync-status', ['--dry-run' => true]);
$nbStatusOverrides = ['sw-alpha' => 'Maintenance', 'sw-beta' => 'Active'];
Artisan::call('nautobot:sync-maintenance', ['--dry-run' => true]);
$dryRows = DB::table('nautobot_suppression_state')->count();
$check($dryRows === 0,
    'v1273-item1d: --dry-run writes nothing to nautobot_suppression_state',
    "rows={$dryRows}");

// 1(g): normal plugin mute -> Active is still unmuted; pre-existing manual mute is never removed.
$resetMute();
DB::table('devices')->where('device_id', $d2->device_id)->update(['disable_notify' => 1]); // manual pre-existing
$nbStatusOverrides = ['sw-alpha' => 'Planned', 'sw-beta' => 'Planned'];
Artisan::call('nautobot:sync-status');
$nbStatusOverrides = ['sw-alpha' => 'Active', 'sw-beta' => 'Active'];
Artisan::call('nautobot:sync-status', ['--unmute-active' => true]);
$check((int) Device::query()->find($d1->device_id)->disable_notify === 0 && (int) Device::query()->find($d2->device_id)->disable_notify === 1,
    'v1273-item1g: normal plugin mute unmutes on Active while pre-existing manual mute stays muted');

// 1(e): legacy 1.27.x row with BOTH reasons & no owned_by_status must NOT unmute.
$resetMute();
DB::table('devices')->where('device_id', $d1->device_id)->update(['disable_notify' => 1]);
DB::table('nautobot_suppression_state')->insert([
    'device_id' => $d1->device_id,
    'manual_preexisting' => 0,
    'reasons_json' => json_encode([
        'nautobot_status' => ['since' => '2026-12-20T00:00:00Z', 'status' => 'Maintenance'],
        'nautobot_maintenance' => ['since' => '2026-12-20T00:00:00Z', 'end' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600)],
    ]),
    'updated_at' => gmdate('Y-m-d H:i:s'),
]);
$nbStatusOverrides = ['sw-alpha' => 'Active', 'sw-beta' => 'Active'];
Artisan::call('nautobot:sync-status', ['--unmute-active' => true]);
$d1Legacy = (int) Device::query()->find($d1->device_id)->disable_notify;
$check($d1Legacy === 1,
    'v1273-item1e: legacy 1.27.x row with both reasons and unknown ownership is not unmuted',
    "d1.disable_notify={$d1Legacy}");

// 1(f): expired maintenance reason (end in the past) is cleaned up automatically.
$resetMute();
DB::table('nautobot_suppression_state')->insert([
    'device_id' => $d1->device_id,
    'manual_preexisting' => 1,
    'reasons_json' => json_encode([
        'nautobot_maintenance' => ['since' => '2026-12-01T00:00:00Z', 'end' => '2026-12-01T04:00:00Z'],
    ]),
    'updated_at' => gmdate('Y-m-d H:i:s'),
]);
Artisan::call('nautobot:sync-status');
$leftMaint = DB::table('nautobot_suppression_state')->where('device_id', $d1->device_id)->first();
$check($leftMaint === null,
    'v1273-item1f: expired maintenance reason (end in past) is cleaned up',
    'row='.($leftMaint ? $leftMaint->reasons_json : 'deleted'));
$nbStatusOverrides = [];

echo "\n=== v1.27.3 ITEM 2: Non-blocking migration & nautobot:import-legacy-state ===\n";
$resetMute();
@unlink($supFile.'.migrated');
file_put_contents($supFile, ''); // empty invalid JSON
$migExitCode = -1;
$migErr = '';
$dummyMigPath = base_path('database/migrations/2099_01_01_000001_nb_dummy_core_check.php');
$migRan = false;
try {
    // Ensure 000002 is treated as not-yet-run so `php artisan migrate --force` actually executes it.
    DB::table('migrations')->where('migration', '2026_12_28_000002_import_legacy_json_state')->delete();
    file_put_contents($dummyMigPath, '<?php return new class extends Illuminate\Database\Migrations\Migration { public function up(): void { Illuminate\Support\Facades\Schema::create("nb_dummy_core_check", function ($t) { $t->id(); }); } public function down(): void { Illuminate\Support\Facades\Schema::dropIfExists("nb_dummy_core_check"); } };');
    Schema::dropIfExists('nb_dummy_core_check');
    $migExitCode = Artisan::call('migrate', ['--force' => true]);
    $migRan = Schema::hasTable('nb_dummy_core_check');
} catch (Throwable $e) {
    $migErr = $e->getMessage();
} finally {
    @unlink($dummyMigPath);
    Schema::dropIfExists('nb_dummy_core_check');
    DB::table('migrations')->where('migration', '2099_01_01_000001_nb_dummy_core_check')->delete();
}
$check($migExitCode === 0 && $migRan && is_file($supFile),
    'v1273-item2a: migrate exits 0 on empty owned.json, leaves original in place, and applies later core migration',
    "exit={$migExitCode} dummyApplied=".var_export($migRan, true)." err={$migErr}");

// Command returns non-zero while owned.json is invalid, then 0 after repairing.
$badCmdCode = -1;
try {
    $badCmdCode = Artisan::call('nautobot:import-legacy-state');
} catch (Throwable) {
    $badCmdCode = -99;
}
file_put_contents($supFile, json_encode([
    'devices' => [
        (string) $d1->device_id => [
            'manual_preexisting' => false,
            'reasons' => ['nautobot_status' => ['since' => '2026-12-01T00:00:00Z', 'status' => 'Offline']],
        ],
    ],
]));
$goodCmdCode = -1;
try {
    $goodCmdCode = Artisan::call('nautobot:import-legacy-state');
} catch (Throwable) {
    $goodCmdCode = -99;
}
$importedRow = DB::table('nautobot_suppression_state')->where('device_id', $d1->device_id)->first();
$secondCmdCode = -1;
try {
    $secondCmdCode = Artisan::call('nautobot:import-legacy-state');
} catch (Throwable) {
    $secondCmdCode = -99;
}
$check($badCmdCode > 0 && $goodCmdCode === 0 && $secondCmdCode === 0 && $importedRow !== null && is_file($supFile.'.migrated'),
    'v1273-item2b: nautobot:import-legacy-state fails on bad JSON, succeeds after repair, idempotent on 2nd run',
    "bad={$badCmdCode} good={$goodCmdCode} second={$secondCmdCode} row=".($importedRow ? 'yes' : 'no'));

echo "\n=== v1.27.3 ITEM 3: sync-locations persistence, override guard, ambiguity, counts ===\n";
DB::table('devices')->whereIn('device_id', [$d1->device_id, $d2->device_id])->update(['override_sysLocation' => 0, 'location_id' => null]);
DB::table('locations')->delete();
$dup1 = new Device();
$dup1->hostname = 'dup-a.example.com';
$dup1->sysName = 'dup-switch';
$dup1->os = 'aos';
$dup1->ip = '10.10.0.51';
$dup1->status = 1;
$dup1->status_reason = '';
$dup1->disabled = 0;
$dup1->override_sysLocation = 0;
$dup1->save();
$dup2 = new Device();
$dup2->hostname = 'dup-b.example.com';
$dup2->sysName = 'dup-switch';
$dup2->os = 'aos';
$dup2->ip = '10.10.0.52';
$dup2->status = 1;
$dup2->status_reason = '';
$dup2->disabled = 0;
$dup2->override_sysLocation = 0;
$dup2->save();
$nbExtraDevices = [[
    'id' => 'dup-uuid-1', 'name' => 'dup-switch',
    'status' => ['name' => 'Active'],
    'location' => ['id' => $d1LocUuid, 'name' => 'HQ'],
]];

Artisan::call('nautobot:sync-locations');
$d1LocAfter = Device::query()->with('location')->find($d1->device_id);
$d2LocAfter = Device::query()->with('location')->find($d2->device_id);
$dup1After = Device::query()->find($dup1->device_id);
$dup2After = Device::query()->find($dup2->device_id);
$outLoc1 = Artisan::output();
// Simulate LibreNMS discovery calling setLocation with SNMP value!
$d1LocAfter->setLocation(new \App\Models\Location(['location' => 'SNMP old value']), true);
$d1LocAfter->save();
$d1LocReload = Device::query()->with('location')->find($d1->device_id);
$hqLoc = \App\Models\Location::query()->where('location', 'HQ')->first();
$dc2Loc = \App\Models\Location::query()->where('location', 'DC2')->first();

// Second run must report 0 changes.
Artisan::call('nautobot:sync-locations');
$outLoc2 = Artisan::output();
$check(
    (int) $d1LocReload->override_sysLocation === 1
    && ($d1LocReload->location->location ?? '') === 'HQ'
    && (bool) ($hqLoc->fixed_coordinates ?? false) === true
    && (bool) ($dc2Loc->fixed_coordinates ?? false) === false
    && $dup1After->location_id === null
    && $dup2After->location_id === null
    && str_contains(strtolower($outLoc1), 'ambiguous')
    && str_contains($outLoc2, 'Changed: 0'),
    'v1273-item3a: sync-locations persists override_sysLocation against SNMP discovery, skips ambiguous sysName, reports 0 on 2nd run',
    "override={$d1LocReload->override_sysLocation} loc=".($d1LocReload->location->location ?? 'null')." hqFixed=".var_export((bool) ($hqLoc->fixed_coordinates ?? false), true)." dc2Fixed=".var_export((bool) ($dc2Loc->fixed_coordinates ?? false), true)." dup1={$dup1After->location_id} out2=".trim($outLoc2)
);

// Override already set to a different location -> skip without --force, update with --force.
$manualLoc = \App\Models\Location::query()->firstOrCreate(['location' => 'Manual-Room']);
$d1Override = Device::query()->find($d1->device_id);
$d1Override->setLocation($manualLoc, false, true);
$d1Override->override_sysLocation = 1;
$d1Override->save();
Artisan::call('nautobot:sync-locations');
$d1NoForce = Device::query()->with('location')->find($d1->device_id);
$forcedErr = '';
try {
    Artisan::call('nautobot:sync-locations', ['--force' => true]);
    $d1Forced = Device::query()->with('location')->find($d1->device_id);
    $forcedLoc = (string) ($d1Forced->location->location ?? 'null');
} catch (Throwable $e) {
    $forcedLoc = 'EXCEPTION';
    $forcedErr = $e->getMessage();
}
$check(($d1NoForce->location->location ?? '') === 'Manual-Room' && $forcedLoc === 'HQ',
    'v1273-item3b: sync-locations skips conflicting override_sysLocation without --force and updates with --force',
    'noForce='.($d1NoForce->location->location ?? 'null')." forced={$forcedLoc} {$forcedErr}");

$dup1->delete();
$dup2->delete();
$nbExtraDevices = [];

echo "\n=== v1.27.3 ITEM 4: RecordTopologyHistoryCommand --limit counts only recorded devices ===\n";
DB::table('nautobot_topology_state')->delete();
DB::table('nautobot_topology_events')->delete();
DB::table('nautobot_topology_meta')->delete();
DB::table('devices')->where('device_id', $d1->device_id)->update(['last_discovered' => '2026-12-28 06:00:00']);
DB::table('devices')->where('device_id', $d2->device_id)->update(['last_discovered' => '2026-12-28 06:00:00']);
Artisan::call('nautobot:record-topology', ['--limit' => 1]); // records d1
Artisan::call('nautobot:record-topology', ['--limit' => 1]); // d1 unchanged -> must skip d1 and record d2!
$d2Meta = DB::table('nautobot_topology_meta')->where('device_id', $d2->device_id)->first();
$check($d2Meta !== null,
    'v1273-item4: --limit=1 skips unchanged device and records the next device',
    'd2Meta='.($d2Meta ? $d2Meta->last_discovered : 'null'));

echo "\n=== v1.27.4 ITEM 1: sync-locations ownership attribute (nautobot_synced_location) ===\n";
DB::table('devices_attribs')->whereIn('device_id', [$d1->device_id, $d2->device_id])->delete();
DB::table('devices')->whereIn('device_id', [$d1->device_id, $d2->device_id])->update(['override_sysLocation' => 0, 'location_id' => null]);
DB::table('locations')->delete();
$nbLocationOverrides = [];
$nbOmitDevices = [];
$nbForceTruncated = false;

// 1a: --dry-run must NOT write nautobot_synced_location; real sync stores it; moving to DC2 updates WITHOUT --force; repeat reports 0 changes.
Artisan::call('nautobot:sync-locations', ['--dry-run' => true]);
$d1DryAttr = Device::query()->find($d1->device_id)->getAttrib('nautobot_synced_location');
Artisan::call('nautobot:sync-locations');
$d1AfterHq = Device::query()->with(['location', 'attribs'])->find($d1->device_id);
$attrHq = $d1AfterHq->getAttrib('nautobot_synced_location');
$nbLocationOverrides['sw-alpha'] = ['id' => 'loc-2', 'name' => 'DC2'];
Artisan::call('nautobot:sync-locations'); // NO --force!
$d1AfterMove = Device::query()->with(['location', 'attribs'])->find($d1->device_id);
$attrMove = $d1AfterMove->getAttrib('nautobot_synced_location');
Artisan::call('nautobot:sync-locations');
$outMoveRepeat = Artisan::output();
$check(
    $d1DryAttr === null
    && $attrHq === 'HQ'
    && ($d1AfterMove->location->location ?? '') === 'DC2'
    && (int) $d1AfterMove->override_sysLocation === 1
    && $attrMove === 'DC2'
    && str_contains($outMoveRepeat, 'Changed: 0'),
    'v1274-item1a: sync-locations tracks nautobot_synced_location, moves plugin-owned device without --force, dry-run writes nothing, repeat reports 0',
    'dryAttr='.var_export($d1DryAttr, true).' attrHq='.var_export($attrHq, true).' movedLoc='.($d1AfterMove->location->location ?? 'null').' attrMove='.var_export($attrMove, true).' repeat='.trim($outMoveRepeat)
);

// 1b: Engineer override (override=1, different loc, no attrib) skipped; override turned OFF after plugin set it (attrib present, override=0) NOT changed; 1.27.3 adopt (override=1, no attrib, same loc) stores attrib without counting as change.
$nbLocationOverrides = [];
$manualLoc2 = \App\Models\Location::query()->firstOrCreate(['location' => 'Engineer-Closet']);
$d1Eng = Device::query()->find($d1->device_id);
DB::table('devices_attribs')->where('device_id', $d1->device_id)->delete();
$d1Eng->setLocation($manualLoc2, false, true);
$d1Eng->override_sysLocation = 1;
$d1Eng->save();
// Turn override=0 on d2 while keeping nautobot_synced_location='DC2' and moving Nautobot target to 'HQ'.
$d2Off = Device::query()->with('attribs')->find($d2->device_id);
$d2Off->override_sysLocation = 0;
$d2Off->save();
$d2Off->setAttrib('nautobot_synced_location', 'DC2');
$nbLocationOverrides['sw-beta'] = ['id' => $d1LocUuid, 'name' => 'HQ'];
Artisan::call('nautobot:sync-locations');
$d1EngAfter = Device::query()->with(['location', 'attribs'])->find($d1->device_id);
$d2OffAfter = Device::query()->with(['location', 'attribs'])->find($d2->device_id);
// Now adopt 1.27.3-style device: d1 has override=1, location='HQ', NO attrib, Nautobot='HQ'.
$hqLocAdopt = \App\Models\Location::query()->firstOrCreate(['location' => 'HQ']);
DB::table('devices_attribs')->where('device_id', $d1->device_id)->delete();
$d1Adopt = Device::query()->find($d1->device_id);
$d1Adopt->setLocation($hqLocAdopt, false, true);
$d1Adopt->override_sysLocation = 1;
$d1Adopt->save();
Artisan::call('nautobot:sync-locations');
$outAdopt = Artisan::output();
$d1Adopted = Device::query()->with('attribs')->find($d1->device_id);
$check(
    ($d1EngAfter->location->location ?? '') === 'Engineer-Closet'
    && (int) $d2OffAfter->override_sysLocation === 0
    && $d1Adopted->getAttrib('nautobot_synced_location') === 'HQ'
    && str_contains($outAdopt, 'Changed: 0'),
    'v1274-item1b: engineer override skipped, override=0 not fought, and matching 1.27.3 override adopted with 0 changes',
    'engLoc='.($d1EngAfter->location->location ?? 'null').' d2Ovr='.$d2OffAfter->override_sysLocation.' adoptedAttr='.var_export($d1Adopted->getAttrib('nautobot_synced_location'), true).' outAdopt='.trim($outAdopt)
);
$nbLocationOverrides = [];

echo "\n=== v1.27.4 ITEM 2: Legacy protection survives maintenance window expiry ===\n";
$resetMute();
DB::table('devices')->where('device_id', $d1->device_id)->update(['disable_notify' => 1]);
DB::table('devices')->where('device_id', $d2->device_id)->update(['disable_notify' => 1]);
// d1: legacy row with both reasons, NO owned_by_status, maintenance end in the past!
DB::table('nautobot_suppression_state')->insert([
    'device_id' => $d1->device_id,
    'manual_preexisting' => 0,
    'reasons_json' => json_encode([
        'nautobot_status' => ['since' => '2026-12-01T00:00:00Z', 'status' => 'Maintenance'],
        'nautobot_maintenance' => ['since' => '2026-12-01T00:00:00Z', 'end' => '2026-12-01T04:00:00Z'],
    ]),
    'updated_at' => gmdate('Y-m-d H:i:s'),
]);
// d2: legacy row with ONLY nautobot_status (manual_preexisting=0) — must still unmute normally!
DB::table('nautobot_suppression_state')->insert([
    'device_id' => $d2->device_id,
    'manual_preexisting' => 0,
    'reasons_json' => json_encode([
        'nautobot_status' => ['since' => '2026-12-01T00:00:00Z', 'status' => 'Planned'],
    ]),
    'updated_at' => gmdate('Y-m-d H:i:s'),
]);
$nbStatusOverrides = ['sw-alpha' => 'Active', 'sw-beta' => 'Active'];
Artisan::call('nautobot:sync-status', ['--unmute-active' => true]);
$out2a = Artisan::output();
Artisan::call('nautobot:sync-maintenance', ['--expire-finished' => true]);
Artisan::call('nautobot:sync-status', ['--unmute-active' => true]);
$d1After2a = (int) Device::query()->find($d1->device_id)->disable_notify;
$d2After2a = (int) Device::query()->find($d2->device_id)->disable_notify;
$d1Row2a = DB::table('nautobot_suppression_state')->where('device_id', $d1->device_id)->first();
$d1Reasons2a = $d1Row2a ? json_decode((string) $d1Row2a->reasons_json, true) : [];
$check(
    $d1After2a === 1
    && $d2After2a === 0
    && ! empty($d1Reasons2a['nautobot_status']['ownership_unknown'])
    && ! isset($d1Reasons2a['nautobot_maintenance'])
    && str_contains(strtolower($out2a), 'manual'),
    'v1274-item2a: legacy both-reasons row stays muted after window expires (ownership_unknown persisted); status-only legacy row still unmutes',
    "d1={$d1After2a} d2={$d2After2a} reasons=".json_encode($d1Reasons2a)
);

// After engineer unmutes d1, uncertainty clears and a new plugin mute works normally.
DB::table('devices')->where('device_id', $d1->device_id)->update(['disable_notify' => 0]);
$nbStatusOverrides = ['sw-alpha' => 'Active', 'sw-beta' => 'Active'];
Artisan::call('nautobot:sync-status');
$nbStatusOverrides = ['sw-alpha' => 'Planned', 'sw-beta' => 'Active'];
Artisan::call('nautobot:sync-status');
$nbStatusOverrides = ['sw-alpha' => 'Active', 'sw-beta' => 'Active'];
Artisan::call('nautobot:sync-status', ['--unmute-active' => true]);
$d1After2b = (int) Device::query()->find($d1->device_id)->disable_notify;
// Also test JSON fallback path for clearReason(nautobot_maintenance) & pruneExpiredMaintenance().
$tmpJson2 = sys_get_temp_dir().'/nb-leg-'.getmypid().'.json';
@unlink($tmpJson2);
file_put_contents($tmpJson2, json_encode(['devices' => [
    '99' => [
        'manual_preexisting' => false,
        'reasons' => [
            'nautobot_status' => ['since' => '2026-12-01T00:00:00Z', 'status' => 'Maintenance'],
            'nautobot_maintenance' => ['since' => '2026-12-01T00:00:00Z', 'end' => '2026-12-01T04:00:00Z'],
        ],
    ],
    '98' => [
        'manual_preexisting' => false,
        'reasons' => [
            'nautobot_status' => ['since' => '2026-12-01T00:00:00Z', 'status' => 'Maintenance'],
            'nautobot_maintenance' => ['since' => '2026-12-01T00:00:00Z', 'end' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600)],
        ],
    ],
]]));
SuppressionStateStore::pruneExpiredMaintenance(null, $tmpJson2);
SuppressionStateStore::clearReason(98, SuppressionStateStore::REASON_MAINTENANCE, $tmpJson2);
$evalJson2 = SuppressionStateStore::evaluateClear(99, SuppressionStateStore::REASON_STATUS, $tmpJson2);
$evalJson2b = SuppressionStateStore::evaluateClear(98, SuppressionStateStore::REASON_STATUS, $tmpJson2);
@unlink($tmpJson2);
$check(
    $d1After2b === 0 && $evalJson2['should_unmute'] === false && $evalJson2b['should_unmute'] === false,
    'v1274-item2b: engineer unmute clears ownership_unknown so new plugin mute works; JSON fallback also preserves uncertainty',
    "d1After2b={$d1After2b} jsonPrune=".var_export($evalJson2['should_unmute'], true).' jsonClear='.var_export($evalJson2b['should_unmute'], true)
);

echo "\n=== v1.27.4 ITEM 3: Shared lock & both-order sync-status / sync-maintenance ===\n";
$resetMute();
// Hold the shared alert lock and verify sync-status waits then fails cleanly on timeout.
$sharedLockName = defined(SuppressionStateStore::class.'::SHARED_ALERT_LOCK')
    ? SuppressionStateStore::SHARED_ALERT_LOCK
    : 'sync-alerts';
$heldLock = SuppressionStateStore::acquireLock($sharedLockName);
$prevWait = property_exists(SuppressionStateStore::class, 'sharedLockWaitSeconds')
    ? SuppressionStateStore::$sharedLockWaitSeconds
    : null;
if ($prevWait !== null) {
    SuppressionStateStore::$sharedLockWaitSeconds = 1;
}
$t0 = microtime(true);
$lockExit = Artisan::call('nautobot:sync-status');
$elapsedLock = microtime(true) - $t0;
$lockOut = Artisan::output();
if ($prevWait !== null) {
    SuppressionStateStore::$sharedLockWaitSeconds = $prevWait;
}
SuppressionStateStore::releaseLock($heldLock);
$check(
    $prevWait !== null && $lockExit !== 0 && $elapsedLock >= 0.8 && str_contains(strtolower($lockOut), 'lock'),
    'v1274-item3a: sync-status waits on shared alert lock and fails cleanly on timeout',
    'hasProp='.var_export($prevWait !== null, true)." exit={$lockExit} elapsed=".round($elapsedLock, 2).'s out='.trim($lockOut)
);

// Order A: sync-status then sync-maintenance; Order B: sync-maintenance then sync-status.
$resetMute();
$nbStatusOverrides = ['sw-alpha' => 'Maintenance', 'sw-beta' => 'Maintenance'];
Artisan::call('nautobot:sync-status');
Artisan::call('nautobot:sync-maintenance', ['--hours' => 4]);
$rowOrderA = DB::table('nautobot_suppression_state')->where('device_id', $d1->device_id)->first();
$reasonsOrderA = $rowOrderA ? json_decode((string) $rowOrderA->reasons_json, true) : [];
$nbStatusOverrides = ['sw-alpha' => 'Active', 'sw-beta' => 'Active'];
Artisan::call('nautobot:sync-status', ['--unmute-active' => true]);
$d1OrderA = (int) Device::query()->find($d1->device_id)->disable_notify;

$resetMute();
$nbStatusOverrides = ['sw-alpha' => 'Maintenance', 'sw-beta' => 'Maintenance'];
Artisan::call('nautobot:sync-maintenance', ['--hours' => 4]);
Artisan::call('nautobot:sync-status');
$rowOrderB = DB::table('nautobot_suppression_state')->where('device_id', $d1->device_id)->first();
$reasonsOrderB = $rowOrderB ? json_decode((string) $rowOrderB->reasons_json, true) : [];
$nbStatusOverrides = ['sw-alpha' => 'Active', 'sw-beta' => 'Active'];
Artisan::call('nautobot:sync-status', ['--unmute-active' => true]);
$d1OrderB = (int) Device::query()->find($d1->device_id)->disable_notify;
$check(
    isset($reasonsOrderA['nautobot_status'], $reasonsOrderA['nautobot_maintenance'])
    && ($reasonsOrderA['nautobot_status']['owned_by_status'] ?? false) === true
    && $d1OrderA === 0
    && isset($reasonsOrderB['nautobot_status'], $reasonsOrderB['nautobot_maintenance'])
    && ($reasonsOrderB['nautobot_status']['owned_by_status'] ?? false) === true
    && $d1OrderB === 0,
    'v1274-item3b: sync-status and sync-maintenance in either order keep both reasons with owned_by_status=true and unmute on Active',
    "d1A={$d1OrderA} d1B={$d1OrderB} rA=".json_encode($reasonsOrderA).' rB='.json_encode($reasonsOrderB)
);

echo "\n=== v1.27.4 ITEM 4: Muted devices missing from Nautobot, other status, and orphaned rows ===\n";
$resetMute();
$nbStatusOverrides = ['sw-alpha' => 'Planned', 'sw-beta' => 'Active'];
Artisan::call('nautobot:sync-status');
DB::table('nautobot_suppression_state')->insert([
    'device_id' => 999999,
    'manual_preexisting' => 0,
    'reasons_json' => json_encode(['nautobot_status' => ['since' => '2026-12-01T00:00:00Z', 'status' => 'Planned', 'owned_by_status' => true]]),
    'updated_at' => gmdate('Y-m-d H:i:s'),
]);
// Remove sw-alpha from Nautobot inventory.
$nbOmitDevices = ['sw-alpha'];
Artisan::call('nautobot:sync-status', ['--unmute-active' => true]);
$out4Missing = Artisan::output();
$d1StillMuted = (int) Device::query()->find($d1->device_id)->disable_notify;
$orphanLeft = DB::table('nautobot_suppression_state')->where('device_id', 999999)->first();
$check(
    $d1StillMuted === 1
    && str_contains($out4Missing, 'sw-alpha')
    && str_contains($out4Missing, 'Missing from Nautobot: 1')
    && $orphanLeft === null,
    'v1274-item4a: plugin-muted device removed from Nautobot is warned & counted without unmuting; orphan row deleted',
    "d1Muted={$d1StillMuted} orphan=".($orphanLeft ? 'yes' : 'deleted').' out='.trim($out4Missing)
);

// Truncated inventory (--force) must NOT warn about missing devices even when sw-alpha is absent; non-Active/non-mute status MUST warn & count.
$nbOmitDevices = ['sw-alpha'];
$nbForceTruncated = true;
Artisan::call('nautobot:sync-status', ['--force' => true]);
$out4Trunc = Artisan::output();
$nbOmitDevices = [];
$nbForceTruncated = false;
$nbStatusOverrides = ['sw-alpha' => 'Review-Hold', 'sw-beta' => 'Active'];
Artisan::call('nautobot:sync-status', ['--unmute-active' => true]);
$out4Other = Artisan::output();
$d1OtherMuted = (int) Device::query()->find($d1->device_id)->disable_notify;
$check(
    str_contains($out4Trunc, 'Missing from Nautobot: 0')
    && ! str_contains($out4Trunc, 'not matched in Nautobot')
    && str_contains($out4Other, 'sw-alpha')
    && str_contains($out4Other, 'Other status: 1')
    && $d1OtherMuted === 1,
    'v1274-item4b: truncated inventory (--force) skips missing warning; non-Active/non-mute status warns & counts without unmuting',
    "d1Muted={$d1OtherMuted} truncOut=".trim($out4Trunc).' otherOut='.trim($out4Other)
);
$nbStatusOverrides = [];
$nbOmitDevices = [];
$nbForceTruncated = false;

echo "\n=== NEXT RELEASE ITEM 1: Distinguish unopenable lock vs busy lock timeout ===\n";
$lockDirPath = storage_path('app/nautobot-suppression');
$lockFilePath = $lockDirPath.'/sync-alerts.lock';
@mkdir($lockDirPath, 0750, true);
@unlink($lockFilePath);
@mkdir($lockFilePath, 0750, true); // Directory at lock-file path makes fopen('c+') fail immediately (even as root).
$tLockStart = microtime(true);
$prevWaitUnopen = SuppressionStateStore::$sharedLockWaitSeconds;
SuppressionStateStore::$sharedLockWaitSeconds = 5;
try {
    $ioExit = Artisan::call('nautobot:sync-status');
    $ioOut = Artisan::output();
    $ioElapsed = microtime(true) - $tLockStart;
    $jsonIoErr = '';
    try {
        SuppressionStateStore::recordMute(1, SuppressionStateStore::REASON_STATUS, false, ['status' => 'Planned'], $lockDirPath.'/owned-io-test.json');
    } catch (Throwable $e) {
        $jsonIoErr = $e->getMessage();
    }
} finally {
    SuppressionStateStore::$sharedLockWaitSeconds = $prevWaitUnopen;
    @rmdir($lockFilePath);
}
$check(
    $ioExit !== 0
    && $ioElapsed < 1.0
    && str_contains($ioOut, $lockFilePath)
    && str_contains(strtolower($ioOut), 'cannot open')
    && str_contains(strtolower($ioOut), 'permission')
    && ! str_contains(strtolower($ioOut), 'timed out')
    && str_contains(strtolower($jsonIoErr), 'cannot open'),
    'next-item1: unopenable lock fails immediately with path and permissions message (including withJsonLock)',
    "exit={$ioExit} elapsed=".round($ioElapsed, 2).'s out='.trim($ioOut)." jsonErr={$jsonIoErr}"
);

echo "\n=== NEXT RELEASE ITEM 2: Ambiguous devices with plugin mute not reported as missing ===\n";
$resetMute();
$amb1 = new Device();
$amb1->hostname = 'amb-a.example.com';
$amb1->sysName = 'amb-switch';
$amb1->os = 'aos';
$amb1->ip = '10.10.0.61';
$amb1->status = 1;
$amb1->status_reason = '';
$amb1->disabled = 0;
$amb1->disable_notify = 0;
$amb1->save();
$amb2 = new Device();
$amb2->hostname = 'amb-b.example.com';
$amb2->sysName = 'amb-switch';
$amb2->os = 'aos';
$amb2->ip = '10.10.0.62';
$amb2->status = 1;
$amb2->status_reason = '';
$amb2->disabled = 0;
$amb2->disable_notify = 0;
$amb2->save();
$amb3 = new Device();
$amb3->hostname = 'amb-c.example.com';
$amb3->sysName = 'amb-switch';
$amb3->os = 'aos';
$amb3->ip = '10.10.0.63';
$amb3->status = 1;
$amb3->status_reason = '';
$amb3->disabled = 0;
$amb3->disable_notify = 1;
$amb3->save();
// Put plugin mute on the 3rd matching device so any limit(2) misses it!
DB::table('nautobot_suppression_state')->insert([
    'device_id' => $amb3->device_id,
    'manual_preexisting' => 0,
    'reasons_json' => json_encode(['nautobot_status' => ['since' => '2026-12-01T00:00:00Z', 'status' => 'Planned', 'owned_by_status' => true]]),
    'updated_at' => gmdate('Y-m-d H:i:s'),
]);
$nbExtraDevices = [[
    'id' => 'amb-uuid-1', 'name' => 'amb-switch',
    'status' => ['name' => 'Planned'],
    'location' => ['id' => $d1LocUuid, 'name' => 'HQ'],
]];
Artisan::call('nautobot:sync-status', ['--unmute-active' => true]);
$ambOut = Artisan::output();
$amb3After = (int) Device::query()->find($amb3->device_id)->disable_notify;
$amb1->delete();
$amb2->delete();
$amb3->delete();
$nbExtraDevices = [];
DB::table('nautobot_suppression_state')->delete();
$check(
    $amb3After === 1
    && str_contains($ambOut, 'amb-switch')
    && str_contains($ambOut, 'amb-c.example.com')
    && str_contains(strtolower($ambOut), 'plugin-muted')
    && ! str_contains($ambOut, 'not matched in Nautobot')
    && str_contains($ambOut, 'Missing from Nautobot: 0'),
    'next-item2: ambiguous 3rd muted device warned only in ambiguous warning, Missing from Nautobot=0, disable_notify unchanged',
    "amb3Mute={$amb3After} out=".trim($ambOut)
);

// === v1.27.6: NAUTOBOT_STATUS_MATRIX is loaded from config and validated ===
echo "\n=== v1.27.6: Status matrix ===\n";
config(['nautobot.status_matrix' => '{"Planned":"warning","offline":"INFO","staged":"purple","active":5}']);
SettingsStore::clearMemo();
$matrix = LibreNMS\Plugins\Nautobot\Services\DeviceMatcher::loadStatusMatrix();
$plannedDrift = LibreNMS\Plugins\Nautobot\Services\DeviceMatcher::reconcileStatus('Planned', true);
$check(
    $matrix['planned'] === 'warning' && $matrix['offline'] === 'info' && ($plannedDrift['severity'] ?? '') === 'warning',
    'v1276-status-matrix: configured levels override the defaults',
    (string) json_encode($matrix)
);
$check(
    $matrix['staged'] === 'ok' && $matrix['active'] === 'ok' && $matrix['failed'] === 'danger',
    'v1276-status-matrix: unknown levels are ignored and other defaults are kept',
    (string) json_encode($matrix)
);
config(['nautobot.status_matrix' => '']);
SettingsStore::clearMemo();

echo "\n=== IMPACT BOX & FLEET PAGES ===\n";
$nbrAllowed = new Device();
$nbrAllowed->hostname = 'nbr-allowed.example.com';
$nbrAllowed->sysName = 'nbr-allowed';
$nbrAllowed->os = 'aos';
$nbrAllowed->ip = '10.10.0.71';
$nbrAllowed->status = 1;
$nbrAllowed->status_reason = '';
$nbrAllowed->disabled = 0;
$nbrAllowed->save();

$nbrSecret = new Device();
$nbrSecret->hostname = 'nbr-secret.example.com';
$nbrSecret->sysName = 'nbr-secret';
$nbrSecret->os = 'aos';
$nbrSecret->ip = '10.10.0.72';
$nbrSecret->status = 1;
$nbrSecret->status_reason = '';
$nbrSecret->disabled = 0;
$nbrSecret->save();

$nbrInactive = new Device();
$nbrInactive->hostname = 'nbr-inactive.example.com';
$nbrInactive->sysName = 'nbr-inactive';
$nbrInactive->os = 'aos';
$nbrInactive->ip = '10.10.0.73';
$nbrInactive->status = 1;
$nbrInactive->status_reason = '';
$nbrInactive->disabled = 0;
$nbrInactive->save();

$origActiveLink = $l1->active;
$l1->active = 0;
$l1->save();

$impLinks = [];
foreach ([
    [$nbrAllowed->device_id, 'peer-a-1', 1],
    [$nbrAllowed->device_id, 'peer-a-2', 1], // duplicate neighbour -> must count once!
    [$nbrSecret->device_id, 'peer-b-1', 1],
    [$nbrInactive->device_id, 'peer-c-1', 0], // inactive -> must NOT be listed!
    [$d1->device_id, 'self-loop', 1],         // self -> must NOT be listed!
] as [$remId, $remPort, $act]) {
    $lk = new Link();
    $lk->local_device_id = $d1->device_id;
    $lk->local_port_id = $p1->port_id;
    $lk->remote_device_id = $remId;
    $lk->remote_hostname = 'peer-'.$remId;
    $lk->remote_port = $remPort;
    $lk->remote_version = '1.0';
    $lk->protocol = 'lldp';
    $lk->active = $act;
    $lk->save();
    $impLinks[] = $lk;
}

if (Schema::hasTable('devices_perms')) {
    DB::table('devices_perms')->insert([
        'user_id' => $restricted->user_id,
        'device_id' => $nbrAllowed->device_id,
    ]);
    if (class_exists(\Permissions::class)) {
        \Permissions::invalidateCache();
    }
}

$extractByXPath = static function (string $html, string $expr): ?string {
    $dom = new \DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $loaded = $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    if (! $loaded) {
        return null;
    }
    $xpath = new \DOMXPath($dom);
    $nodes = $xpath->query($expr);
    if ($nodes === false || $nodes->length !== 1) {
        return null;
    }

    return (string) $dom->saveHTML($nodes->item(0));
};

try {
    // Enable cache_ttl=60 and clear cache first so admin populates the shared cache
    // and the restricted user request (without refresh=1) reads from that shared cache.
    $setPluginSettings(['enable_circuits' => false, 'enable_cables' => true, 'cache_ttl' => 60]);
    try {
        Cache::flush();
    } catch (Throwable) {
    }

    $rImpAdmin = $send('GET', "/device/{$d1->device_id}/nautobot", ['Accept' => 'text/html'], null, $admin);
    $htmlImpAdmin = (string) $rImpAdmin->getContent();
    $boxAdmin = $extractByXPath($htmlImpAdmin, '//*[@id="nb-impact-box"]');
    $nbrAdmin = $extractByXPath($htmlImpAdmin, '//*[@id="nb-impact-box"]//*[@data-nb-impact-group="neighbours"]');
    $circAdmin = $extractByXPath($htmlImpAdmin, '//*[@id="nb-impact-box"]//*[@data-nb-impact-group="circuits"]');
    $check(
        $rImpAdmin->getStatusCode() === 200
        && $boxAdmin !== null
        && $nbrAdmin !== null
        && $circAdmin === null
        && str_contains($boxAdmin, 'Impact if this device goes offline')
        && str_contains($nbrAdmin, '<div class="nb-kpi-num">2</div>')
        && str_contains($nbrAdmin, 'nbr-allowed.example.com')
        && str_contains($nbrAdmin, 'nbr-secret.example.com')
        && ! str_contains($nbrAdmin, 'nbr-inactive.example.com')
        && ! str_contains($nbrAdmin, $d1->hostname)
        && str_contains($nbrAdmin, 'Only devices you can access are listed.'),
        'impact-box: admin sees 2 deduplicated active neighbours, excludes inactive/self, hides disabled circuits group',
        "status={$rImpAdmin->getStatusCode()} boxFound=".var_export($boxAdmin !== null, true).' nbrFound='.var_export($nbrAdmin !== null, true).' circFound='.var_export($circAdmin !== null, true).' nbr='.(string) $nbrAdmin
    );

    // Load as restricted user WITHOUT refresh=1 (shared cache populated by admin above).
    $rImpUser = $send('GET', "/device/{$d1->device_id}/nautobot", ['Accept' => 'text/html'], null, $restricted);
    $htmlImpUser = (string) $rImpUser->getContent();
    $boxUser = $extractByXPath($htmlImpUser, '//*[@id="nb-impact-box"]');
    $nbrUser = $extractByXPath($htmlImpUser, '//*[@id="nb-impact-box"]//*[@data-nb-impact-group="neighbours"]');
    $check(
        $rImpUser->getStatusCode() === 200
        && $boxUser !== null
        && $nbrUser !== null
        && str_contains($nbrUser, '<div class="nb-kpi-num">1</div>')
        && str_contains($nbrUser, 'nbr-allowed.example.com')
        && ! str_contains($boxUser, 'nbr-secret.example.com')
        && ! str_contains($boxUser, 'nbr-inactive.example.com'),
        'impact-box: restricted user (with shared cache warm from admin) sees only allowed neighbour (count 1) in #nb-impact-box',
        "status={$rImpUser->getStatusCode()} boxFound=".var_export($boxUser !== null, true).' nbrFound='.var_export($nbrUser !== null, true).' nbr='.(string) $nbrUser
    );

    foreach (['/plugin/nautobot', '/plugin/nautobot/firmware', '/plugin/nautobot/security', '/plugin/nautobot/spares'] as $fleetUri) {
        $rf = $send('GET', $fleetUri, ['Accept' => 'text/html'], null, $admin);
        $check($rf->getStatusCode() === 200, "fleet-pages: {$fleetUri} returns 200", "status={$rf->getStatusCode()}");
    }

    // Impact box error / empty / partial-circuit / no-accessible-neighbour tests (refresh=1).
    $resetNbFailState = static function (): void {
        try {
            Cache::forget('nautobot.circuit_breaker');
            Cache::flush();
        } catch (Throwable) {
        }
    };

    // 1. /api/dcim/interfaces/ and /api/graphql/ return 500: page 200, both groups show "Could not load from Nautobot", no "None documented in Nautobot".
    $resetNbFailState();
    $setPluginSettings(['enable_circuits' => true, 'enable_cables' => true, 'use_graphql' => true, 'cache_ttl' => 0]);
    $nbGraphql500 = true;
    $nbInterfacesOverride = '500';
    $r500 = $send('GET', "/device/{$d1->device_id}/nautobot?refresh=1", ['Accept' => 'text/html'], null, $admin);
    $html500 = (string) $r500->getContent();
    $box500 = $extractByXPath($html500, '//*[@id="nb-impact-box"]');
    $circ500 = $extractByXPath($html500, '//*[@id="nb-impact-box"]//*[@data-nb-impact-group="circuits"]');
    $cab500 = $extractByXPath($html500, '//*[@id="nb-impact-box"]//*[@data-nb-impact-group="cables"]');
    $check(
        $r500->getStatusCode() === 200
        && $box500 !== null
        && $circ500 !== null
        && $cab500 !== null
        && str_contains($circ500, '<div class="nb-kpi-num">—</div>')
        && str_contains($circ500, 'Could not load from Nautobot')
        && str_contains($cab500, '<div class="nb-kpi-num">—</div>')
        && str_contains($cab500, 'Could not load from Nautobot')
        && ! str_contains($box500, 'None documented in Nautobot'),
        'impact-box: HTTP 500 on interfaces & GraphQL shows "Could not load from Nautobot" (no "None documented in Nautobot")',
        "status={$r500->getStatusCode()} circ=".(string) $circ500.' cab='.(string) $cab500
    );

    // 2. Interfaces return empty list with 200: both groups show "None documented in Nautobot".
    $nbGraphql500 = false;
    $nbInterfacesOverride = [];
    $resetNbFailState();
    $setPluginSettings(['enable_circuits' => true, 'enable_cables' => true, 'use_graphql' => false, 'cache_ttl' => 0]);
    $rEmpty = $send('GET', "/device/{$d1->device_id}/nautobot?refresh=1", ['Accept' => 'text/html'], null, $admin);
    $htmlEmpty = (string) $rEmpty->getContent();
    $boxEmpty = $extractByXPath($htmlEmpty, '//*[@id="nb-impact-box"]');
    $circEmpty = $extractByXPath($htmlEmpty, '//*[@id="nb-impact-box"]//*[@data-nb-impact-group="circuits"]');
    $cabEmpty = $extractByXPath($htmlEmpty, '//*[@id="nb-impact-box"]//*[@data-nb-impact-group="cables"]');
    $check(
        $rEmpty->getStatusCode() === 200
        && $boxEmpty !== null
        && $circEmpty !== null
        && $cabEmpty !== null
        && str_contains($circEmpty, '<div class="nb-kpi-num">0</div>')
        && str_contains($circEmpty, 'None documented in Nautobot')
        && str_contains($cabEmpty, '<div class="nb-kpi-num">0</div>')
        && str_contains($cabEmpty, 'None documented in Nautobot')
        && ! str_contains($boxEmpty, 'Could not load from Nautobot')
        && ! str_contains($boxEmpty, 'List may be incomplete'),
        'impact-box: empty 200 interfaces list shows "None documented in Nautobot" for both circuits and cables',
        "status={$rEmpty->getStatusCode()} circ=".(string) $circEmpty.' cab='.(string) $cabEmpty
    );

    // 3. Two circuits, one termination returns 500: working circuit listed + "List may be incomplete".
    $resetNbFailState();
    $nbInterfacesOverride = [
        [
            'id' => 'if-cir-1',
            'name' => '1/1/1',
            'cable' => [
                'id' => 'cab-cir-1',
                'label' => 'ISP-A',
                'termination_a_type' => 'dcim.interface',
                'termination_a_id' => 'if-cir-1',
                'termination_b_type' => 'circuits.circuittermination',
                'termination_b_id' => 'term-ok-1',
            ],
        ],
        [
            'id' => 'if-cir-2',
            'name' => '1/1/2',
            'cable' => [
                'id' => 'cab-cir-2',
                'label' => 'ISP-B',
                'termination_a_type' => 'dcim.interface',
                'termination_a_id' => 'if-cir-2',
                'termination_b_type' => 'circuits.circuittermination',
                'termination_b_id' => 'term-fail-2',
            ],
        ],
    ];
    $nbCircuitTermOverrides = [
        'term-ok-1' => [200, [
            'id' => 'term-ok-1',
            'term_side' => 'A',
            'port_speed' => 1000000,
            'circuit' => ['id' => 'cir-ok-1', 'cid' => 'CID-OK-100', 'provider' => ['name' => 'Provider Alpha']],
        ]],
        'term-fail-2' => [500, ['detail' => 'simulated termination 500']],
    ];
    $nbCircuitOverrides = [
        'cir-ok-1' => [200, [
            'id' => 'cir-ok-1',
            'cid' => 'CID-OK-100',
            'commit_rate' => 500000,
            'provider' => ['name' => 'Provider Alpha'],
            'circuit_type' => ['name' => 'DIA'],
            'status' => ['name' => 'Active'],
        ]],
    ];
    $rPartial = $send('GET', "/device/{$d1->device_id}/nautobot?refresh=1", ['Accept' => 'text/html'], null, $admin);
    $htmlPartial = (string) $rPartial->getContent();
    $circPartial = $extractByXPath($htmlPartial, '//*[@id="nb-impact-box"]//*[@data-nb-impact-group="circuits"]');
    $check(
        $rPartial->getStatusCode() === 200
        && $circPartial !== null
        && str_contains($circPartial, '<div class="nb-kpi-num">1</div>')
        && str_contains($circPartial, 'CID-OK-100')
        && str_contains($circPartial, 'Provider Alpha')
        && str_contains($circPartial, 'List may be incomplete'),
        'impact-box: partial circuit failure lists working circuit and shows "List may be incomplete"',
        "status={$rPartial->getStatusCode()} circ=".(string) $circPartial
    );

    // 4. Restricted user with access to device but NONE of its neighbours sees "No monitored neighbours to show" and no neighbour hostname.
    $nbInterfacesOverride = [];
    $nbCircuitTermOverrides = [];
    $nbCircuitOverrides = [];
    $resetNbFailState();
    $restrictedNone = $makeUser('nb_restricted_none', 'user');
    if (Schema::hasTable('devices_perms')) {
        DB::table('devices_perms')->insert([
            'user_id' => $restrictedNone->user_id,
            'device_id' => $d1->device_id,
        ]);
        if (class_exists(\Permissions::class)) {
            \Permissions::invalidateCache();
        }
    }
    try {
        $rNoNbr = $send('GET', "/device/{$d1->device_id}/nautobot?refresh=1", ['Accept' => 'text/html'], null, $restrictedNone);
        $htmlNoNbr = (string) $rNoNbr->getContent();
        $boxNoNbr = $extractByXPath($htmlNoNbr, '//*[@id="nb-impact-box"]');
        $nbrNoNbr = $extractByXPath($htmlNoNbr, '//*[@id="nb-impact-box"]//*[@data-nb-impact-group="neighbours"]');
        $check(
            $rNoNbr->getStatusCode() === 200
            && $boxNoNbr !== null
            && $nbrNoNbr !== null
            && str_contains($nbrNoNbr, '<div class="nb-kpi-num">0</div>')
            && str_contains($nbrNoNbr, 'No monitored neighbours to show')
            && ! str_contains($nbrNoNbr, 'None discovered')
            && ! str_contains($boxNoNbr, 'nbr-allowed.example.com')
            && ! str_contains($boxNoNbr, 'nbr-secret.example.com'),
            'impact-box: restricted user with no accessible neighbours sees "No monitored neighbours to show" and no neighbour hostnames',
            "status={$rNoNbr->getStatusCode()} nbr=".(string) $nbrNoNbr
        );
    } finally {
        if (Schema::hasTable('devices_perms')) {
            DB::table('devices_perms')->where('user_id', $restrictedNone->user_id)->delete();
            if (class_exists(\Permissions::class)) {
                \Permissions::invalidateCache();
            }
        }
        $restrictedNone->delete();
    }
} finally {
    $nbGraphql500 = false;
    $nbInterfacesOverride = null;
    $nbCircuitTermOverrides = [];
    $nbCircuitOverrides = [];
    try {
        Cache::forget('nautobot.circuit_breaker');
        Cache::flush();
    } catch (Throwable) {
    }
    foreach ($impLinks as $lk) {
        $lk->delete();
    }
    $l1->active = $origActiveLink;
    $l1->save();
    if (Schema::hasTable('devices_perms')) {
        DB::table('devices_perms')
            ->where('user_id', $restricted->user_id)
            ->where('device_id', $nbrAllowed->device_id)
            ->delete();
        if (class_exists(\Permissions::class)) {
            \Permissions::invalidateCache();
        }
    }
    $nbrAllowed->delete();
    $nbrSecret->delete();
    $nbrInactive->delete();
    $setPluginSettings();
}

echo "\n=== LAST 24 HOURS: nautobot:record-changes & FLEET OVERVIEW CARD ===\n";
$l24GapBase = [
    'id' => '77770001-1111-4111-8111-111111111111',
    'name' => 'sw-gap-base',
    'status' => ['name' => 'Active', 'color' => '22c55e'],
    'role' => ['name' => 'Switch'],
    'location' => ['id' => $d1LocUuid, 'name' => 'HQ'],
    'serial' => 'SN-GAP-B',
    'rack' => ['id' => 'r-gap-1', 'name' => 'R1'],
    'primary_ip' => ['address' => '10.99.0.1/24'],
    'primary_ip4' => ['address' => '10.99.0.1/24'],
];
$l24GapNew = [
    'id' => '77770002-2222-4222-8222-222222222222',
    'name' => 'sw-gap-new',
    'status' => ['name' => 'Active', 'color' => '22c55e'],
    'role' => ['name' => 'Switch'],
    'location' => ['id' => $d1LocUuid, 'name' => 'HQ'],
    'serial' => 'SN-GAP-N',
    'rack' => ['id' => 'r-gap-1', 'name' => 'R1'],
    'primary_ip' => ['address' => '10.99.0.2/24'],
    'primary_ip4' => ['address' => '10.99.0.2/24'],
];
$snapshotIssuesDb = static function (): array {
    $rows = [];
    foreach (DB::table('nautobot_issues')->orderBy('issue_key')->get() as $r) {
        $rows[$r->issue_key] = [
            'issue_type' => (string) $r->issue_type,
            'subject' => (string) $r->subject,
            'device_id' => $r->device_id !== null ? (int) $r->device_id : null,
            'url' => $r->url !== null ? (string) $r->url : null,
            'baseline' => (int) $r->baseline,
            'miss_count' => (int) $r->miss_count,
            'first_seen_at' => (string) $r->first_seen_at,
            'last_seen_at' => (string) $r->last_seen_at,
            'gone_at' => $r->gone_at !== null ? (string) $r->gone_at : null,
        ];
    }
    $mk = DB::table('nautobot_api_metrics')->where('metric_key', IssueHistoryStore::MARKER_KEY)->first();

    return [
        'rows' => $rows,
        'marker' => $mk !== null ? ['int_val' => (int) $mk->int_val, 'text_val' => (string) $mk->text_val] : null,
    ];
};

try {
    DB::table('nautobot_issues')->delete();
    DB::table('nautobot_api_metrics')->where('metric_key', IssueHistoryStore::MARKER_KEY)->delete();
    $setPluginSettings(['cache_ttl' => 60]);
    try {
        Cache::forget('nautobot.circuit_breaker');
        Cache::flush();
    } catch (Throwable) {
    }
    StateTableHelper::resetCache();
    $nbExtraDevices = [$l24GapBase];

    // Never recorded: admin sees schedule hint, non-admin global-read does not see the card.
    $rL24NeverAdmin = $send('GET', '/plugin/nautobot', ['Accept' => 'text/html'], null, $admin);
    $rL24NeverGlobal = $send('GET', '/plugin/nautobot', ['Accept' => 'text/html'], null, $globalRead);
    $boxNeverAdmin = $extractByXPath((string) $rL24NeverAdmin->getContent(), '//*[@id="nb-last-24h"]');
    $boxNeverGlobal = $extractByXPath((string) $rL24NeverGlobal->getContent(), '//*[@id="nb-last-24h"]');
    $check(
        $rL24NeverAdmin->getStatusCode() === 200
        && $rL24NeverGlobal->getStatusCode() === 200
        && $boxNeverAdmin !== null
        && str_contains($boxNeverAdmin, 'nautobot:record-changes')
        && $boxNeverGlobal === null,
        'last-24h: before first run, admin sees scheduling hint and non-admin global-read does not see the card',
        'adminStatus='.$rL24NeverAdmin->getStatusCode().' globalStatus='.$rL24NeverGlobal->getStatusCode().' boxAdmin='.var_export($boxNeverAdmin !== null, true).' boxGlobal='.var_export($boxNeverGlobal !== null, true)
    );

    // --dry-run on first run must change nothing (neither nautobot_issues nor first-run marker).
    $dryFirstExit = Artisan::call('nautobot:record-changes', ['--dry-run' => true]);
    $dryFirstSnap = $snapshotIssuesDb();
    $check(
        $dryFirstExit === 0
        && $dryFirstSnap['rows'] === []
        && $dryFirstSnap['marker'] === null,
        'last-24h: --dry-run before first run writes nothing (including first-run marker)',
        "exit={$dryFirstExit} snap=".json_encode($dryFirstSnap)
    );

    // First run with zero Nautobot devices (real run and --dry-run): non-zero exit, no rows, no marker.
    $nbZeroDevices = true;
    $zeroFirstDryExit = Artisan::call('nautobot:record-changes', ['--dry-run' => true]);
    $zeroFirstDryOut = Artisan::output();
    $zeroFirstExit = Artisan::call('nautobot:record-changes');
    $zeroFirstOut = Artisan::output();
    $zeroFirstSnap = $snapshotIssuesDb();
    $nbZeroDevices = false;
    $check(
        $zeroFirstDryExit !== 0
        && $zeroFirstExit !== 0
        && str_contains($zeroFirstDryOut, 'Nautobot returned zero devices')
        && str_contains($zeroFirstOut, 'Nautobot returned zero devices')
        && str_contains($zeroFirstOut, 'API token permissions')
        && $zeroFirstSnap['rows'] === []
        && $zeroFirstSnap['marker'] === null,
        'last-24h: first run with zero Nautobot devices exits non-zero (real & --dry-run) with no rows and no marker',
        "dryExit={$zeroFirstDryExit} exit={$zeroFirstExit} out=".trim($zeroFirstOut).' snap='.json_encode($zeroFirstSnap)
    );

    // First run with zero LibreNMS devices (tested via RecordChangesCommand::recordFleet with a zero-LibreNMS fleet result): non-zero exit, no rows, no marker.
    $zeroLnmsFleet = [
        'configured' => true,
        'connected' => true,
        'error' => null,
        'stale' => false,
        'truncatedDatasets' => [],
        'devices' => [['id' => $l24GapBase['id'], 'name' => $l24GapBase['name']]],
        'counts' => ['devices' => 1, 'matched_devices' => 0, 'shadow_devices' => 0, 'ambiguous_devices' => 0],
        'audit' => [
            'matchedCount' => 0,
            'shadowDevices' => [],
            'ambiguousDevices' => [],
            'monitoringGaps' => [['id' => $l24GapBase['id'], 'name' => $l24GapBase['name'], 'ui_url' => $nbUrl.'/dcim/devices/'.$l24GapBase['id'].'/']],
            'driftDevices' => [],
        ],
    ];
    $rcCmd = new \LibreNMS\Plugins\Nautobot\Console\RecordChangesCommand();
    $rcBuf = new \Symfony\Component\Console\Output\BufferedOutput();
    $rcCmd->setOutput(new \Illuminate\Console\OutputStyle(new \Symfony\Component\Console\Input\ArrayInput([]), $rcBuf));
    $zeroLnmsDryExit = $rcCmd->recordFleet($zeroLnmsFleet, true);
    $zeroLnmsExit = $rcCmd->recordFleet($zeroLnmsFleet, false);
    $zeroLnmsOut = $rcBuf->fetch();
    $zeroLnmsSnap = $snapshotIssuesDb();
    $check(
        $zeroLnmsDryExit !== 0
        && $zeroLnmsExit !== 0
        && str_contains($zeroLnmsOut, 'LibreNMS returned zero devices')
        && ! str_contains($zeroLnmsOut, 'API token permissions')
        && $zeroLnmsSnap['rows'] === []
        && $zeroLnmsSnap['marker'] === null,
        'last-24h: first run with zero LibreNMS devices exits non-zero (real & --dry-run) with no rows and no marker',
        "dryExit={$zeroLnmsDryExit} exit={$zeroLnmsExit} out=".trim($zeroLnmsOut).' snap='.json_encode($zeroLnmsSnap)
    );

    // Next normal run after zero-device aborts is STILL the baseline, and overview shows nothing as new.
    $firstExit = Artisan::call('nautobot:record-changes');
    $firstSnap = $snapshotIssuesDb();
    $baseKey = 'monitoring_gap:'.$l24GapBase['id'];
    $rL24First = $send('GET', '/plugin/nautobot', ['Accept' => 'text/html'], null, $admin);
    $boxFirst = $extractByXPath((string) $rL24First->getContent(), '//*[@id="nb-last-24h"]');
    $check(
        $firstExit === 0
        && isset($firstSnap['rows'][$baseKey])
        && $firstSnap['rows'][$baseKey]['baseline'] === 1
        && $firstSnap['rows'][$baseKey]['gone_at'] === null
        && $firstSnap['marker'] !== null
        && $rL24First->getStatusCode() === 200
        && $boxFirst !== null
        && str_contains($boxFirst, 'No changes in the last 24 hours')
        && str_contains($boxFirst, 'Last checked:')
        && ! str_contains($boxFirst, 'sw-gap-base'),
        'last-24h: first run stores baseline=1 with marker and shows nothing as new',
        "exit={$firstExit} snap=".json_encode($firstSnap).' box='.(string) $boxFirst
    );

    // Second run with a new issue: appears under New (baseline=0); --dry-run afterwards changes nothing.
    $nbExtraDevices = [$l24GapBase, $l24GapNew];
    $newExit = Artisan::call('nautobot:record-changes');
    $newSnap = $snapshotIssuesDb();
    $newKey = 'monitoring_gap:'.$l24GapNew['id'];
    $rL24New = $send('GET', '/plugin/nautobot', ['Accept' => 'text/html'], null, $admin);
    $boxNew = $extractByXPath((string) $rL24New->getContent(), '//*[@id="nb-last-24h"]');
    $newGrp = $extractByXPath((string) $rL24New->getContent(), '//*[@id="nb-last-24h"]//*[@data-nb-l24-group="new"]');
    $check(
        $newExit === 0
        && isset($newSnap['rows'][$newKey])
        && $newSnap['rows'][$newKey]['baseline'] === 0
        && $newSnap['rows'][$newKey]['gone_at'] === null
        && $rL24New->getStatusCode() === 200
        && $boxNew !== null
        && $newGrp !== null
        && str_contains($newGrp, '<div class="nb-kpi-num">1</div>')
        && str_contains($newGrp, 'sw-gap-new')
        && str_contains($newGrp, 'Monitoring gap')
        && ! str_contains($newGrp, 'sw-gap-base')
        && ! str_contains($boxNew, 'Fixed'),
        'last-24h: new issue appears under New with readable type while baseline stays hidden',
        "exit={$newExit} newGrp=".(string) $newGrp
    );

    // Remove the new issue: --dry-run leaves DB untouched; 1st real run sets miss_count=1 (not gone); 2nd sets gone_at and shows under No longer reported.
    $nbExtraDevices = [$l24GapBase];
    $dryMidExit = Artisan::call('nautobot:record-changes', ['--dry-run' => true]);
    $dryMidSnap = $snapshotIssuesDb();
    $miss1Exit = Artisan::call('nautobot:record-changes');
    $miss1Snap = $snapshotIssuesDb();
    $miss2Exit = Artisan::call('nautobot:record-changes');
    $miss2Snap = $snapshotIssuesDb();
    $rL24Gone = $send('GET', '/plugin/nautobot', ['Accept' => 'text/html'], null, $admin);
    $boxGone = $extractByXPath((string) $rL24Gone->getContent(), '//*[@id="nb-last-24h"]');
    $goneNewGrp = $extractByXPath((string) $rL24Gone->getContent(), '//*[@id="nb-last-24h"]//*[@data-nb-l24-group="new"]');
    $goneGrp = $extractByXPath((string) $rL24Gone->getContent(), '//*[@id="nb-last-24h"]//*[@data-nb-l24-group="gone"]');
    $check(
        $dryMidExit === 0
        && $dryMidSnap === $newSnap
        && $miss1Exit === 0
        && ($miss1Snap['rows'][$newKey]['miss_count'] ?? -1) === 1
        && array_key_exists($newKey, $miss1Snap['rows'])
        && $miss1Snap['rows'][$newKey]['gone_at'] === null
        && $miss2Exit === 0
        && ($miss2Snap['rows'][$newKey]['miss_count'] ?? -1) === 2
        && ($miss2Snap['rows'][$newKey]['gone_at'] ?? null) !== null
        && $rL24Gone->getStatusCode() === 200
        && $boxGone !== null
        && $goneGrp !== null
        && $goneNewGrp !== null
        && str_contains($goneNewGrp, '<div class="nb-kpi-num">0</div>')
        && str_contains($goneGrp, '<div class="nb-kpi-num">1</div>')
        && str_contains($goneGrp, 'sw-gap-new')
        && str_contains($goneGrp, 'Monitoring gap')
        && str_contains($boxGone, 'No longer reported')
        && ! str_contains($boxGone, 'Fixed'),
        'last-24h: --dry-run changes nothing; 1st miss leaves gone_at null; 2nd miss moves issue to No longer reported',
        "dryExit={$dryMidExit} m1Exit={$miss1Exit} m2Exit={$miss2Exit} m1=".json_encode($miss1Snap['rows'][$newKey] ?? null).' m2='.json_encode($miss2Snap['rows'][$newKey] ?? null).' goneGrp='.(string) $goneGrp
    );

    // Stale >3h warning check when marker is older than 3 hours.
    $oldTs = time() - (4 * 3600);
    $oldIso = gmdate('Y-m-d H:i:s', $oldTs);
    DB::table('nautobot_api_metrics')->where('metric_key', IssueHistoryStore::MARKER_KEY)->update(['int_val' => $oldTs, 'text_val' => $oldIso]);
    $rL24Stale = $send('GET', '/plugin/nautobot', ['Accept' => 'text/html'], null, $admin);
    $boxStale = $extractByXPath((string) $rL24Stale->getContent(), '//*[@id="nb-last-24h"]');
    $check(
        $rL24Stale->getStatusCode() === 200
        && $boxStale !== null
        && str_contains($boxStale, 'more than 3 hours ago'),
        'last-24h: overview shows stale warning when Last checked is older than 3 hours',
        'boxStale='.(string) $boxStale
    );
    // Restore marker via a good run so stale cache is definitely populated before 500 test.
    $nbExtraDevices = [$l24GapBase];
    $prepExit = Artisan::call('nautobot:record-changes');
    $staleFilled = Cache::has('nautobot.fleet.overview.stale');
    $snapBeforeErrors = $snapshotIssuesDb();

    // After a good run with stale cache filled, Nautobot 500 must exit non-zero and change no rows.
    $nbStatus500 = true;
    $err500Exit = Artisan::call('nautobot:record-changes');
    $err500Out = Artisan::output();
    $snapAfter500 = $snapshotIssuesDb();
    $nbStatus500 = false;
    try {
        Cache::forget('nautobot.circuit_breaker');
    } catch (Throwable) {
    }
    $check(
        $prepExit === 0
        && $staleFilled === true
        && $err500Exit !== 0
        && str_contains(strtolower($err500Out), 'stale')
        && $snapAfter500 === $snapBeforeErrors,
        'last-24h: Nautobot 500 with stale cache filled exits non-zero and changes no database rows',
        "prepExit={$prepExit} staleFilled=".var_export($staleFilled, true)." err500Exit={$err500Exit} out=".trim($err500Out)
    );

    // Truncated Devices dataset must exit non-zero and change no rows.
    $nbForceTruncated = true;
    $truncExit = Artisan::call('nautobot:record-changes');
    $truncOut = Artisan::output();
    $snapAfterTrunc = $snapshotIssuesDb();
    $nbForceTruncated = false;
    $check(
        $truncExit !== 0
        && str_contains(strtolower($truncOut), 'truncated')
        && $snapAfterTrunc === $snapBeforeErrors,
        'last-24h: truncated Devices dataset exits non-zero and changes no database rows',
        "truncExit={$truncExit} out=".trim($truncOut)
    );

    // Zero Nautobot devices while open issues are stored must exit non-zero and change no rows.
    $nbZeroDevices = true;
    $zeroExit = Artisan::call('nautobot:record-changes');
    $zeroOut = Artisan::output();
    $snapAfterZero = $snapshotIssuesDb();
    $nbZeroDevices = false;
    $check(
        $zeroExit !== 0
        && str_contains(strtolower($zeroOut), 'zero devices')
        && $snapAfterZero === $snapBeforeErrors,
        'last-24h: zero Nautobot devices while open issues exist exits non-zero and changes no database rows',
        "zeroExit={$zeroExit} out=".trim($zeroOut)
    );

    // UTF-8 device name (200 x "ș", 400 bytes) is recorded without error and stored identically.
    $utf8LongName = str_repeat('ș', 200);
    $utf8GapId = '77770099-1111-4111-8111-111111111111';
    $nbExtraDevices = [
        $l24GapBase,
        [
            'id' => $utf8GapId,
            'name' => $utf8LongName,
            'status' => ['name' => 'Active', 'color' => '22c55e'],
            'role' => ['name' => 'Switch'],
            'location' => ['id' => $d1LocUuid, 'name' => 'HQ'],
            'serial' => 'SN-UTF8',
            'primary_ip4' => ['address' => '10.99.0.99/24'],
        ],
    ];
    $utf8Exit = Artisan::call('nautobot:record-changes');
    $utf8Row = DB::table('nautobot_issues')->where('issue_key', 'monitoring_gap:'.$utf8GapId)->first();
    $utf8Stored = $utf8Row !== null ? (string) $utf8Row->subject : '';
    $check(
        $utf8Exit === 0
        && $utf8Row !== null
        && $utf8Stored === $utf8LongName
        && mb_check_encoding($utf8Stored, 'UTF-8') === true
        && mb_strlen($utf8Stored, 'UTF-8') === 200,
        'last-24h: device name of 200 x "ș" is recorded without error and stored identically',
        "exit={$utf8Exit} len=".mb_strlen($utf8Stored, 'UTF-8').' validUtf8='.var_export(mb_check_encoding($utf8Stored, 'UTF-8'), true)
    );

    // 12 new issues: New group shows 12, lists 10 items, and says "and 2 more".
    DB::table('nautobot_issues')->whereIn('issue_key', [
        'monitoring_gap:'.$utf8GapId,
        'rack_missing:'.$utf8GapId,
        'ip_missing:'.$utf8GapId,
    ])->delete();
    $twelveGaps = [$l24GapBase];
    for ($i = 1; $i <= 12; $i++) {
        $num = str_pad((string) $i, 2, '0', STR_PAD_LEFT);
        $twelveGaps[] = [
            'id' => "777701{$num}-1111-4111-8111-111111111111",
            'name' => "sw-many-{$num}",
            'status' => ['name' => 'Active', 'color' => '22c55e'],
            'role' => ['name' => 'Switch'],
            'location' => ['id' => $d1LocUuid, 'name' => 'HQ'],
            'serial' => "SN-M{$num}",
            'rack' => ['id' => 'r-gap-1', 'name' => 'R1'],
            'primary_ip' => ['address' => "10.99.1.{$i}/24"],
            'primary_ip4' => ['address' => "10.99.1.{$i}/24"],
        ];
    }
    $nbExtraDevices = $twelveGaps;
    $twelveExit = Artisan::call('nautobot:record-changes');
    $rL24Twelve = $send('GET', '/plugin/nautobot', ['Accept' => 'text/html'], null, $admin);
    $newTwelveGrp = $extractByXPath((string) $rL24Twelve->getContent(), '//*[@id="nb-last-24h"]//*[@data-nb-l24-group="new"]');
    $twelveLiCount = 0;
    if ($newTwelveGrp !== null) {
        $dom12 = new \DOMDocument();
        $prev12 = libxml_use_internal_errors(true);
        $dom12->loadHTML('<?xml encoding="utf-8" ?>'.$newTwelveGrp);
        libxml_clear_errors();
        libxml_use_internal_errors($prev12);
        $xp12 = new \DOMXPath($dom12);
        $liNodes = $xp12->query('//li');
        $twelveLiCount = $liNodes !== false ? $liNodes->length : 0;
    }
    $check(
        $twelveExit === 0
        && $rL24Twelve->getStatusCode() === 200
        && $newTwelveGrp !== null
        && str_contains($newTwelveGrp, '<div class="nb-kpi-num">12</div>')
        && $twelveLiCount === 10
        && str_contains($newTwelveGrp, 'and 2 more'),
        'last-24h: 12 new issues show count 12, list 10 items, and display "and 2 more"',
        "exit={$twelveExit} liCount={$twelveLiCount} grp=".(string) $newTwelveGrp
    );
    $nbExtraDevices = [$l24GapBase];

    // Restricted user without fleet access still gets 403 on overview.
    $rL24Forbidden = $send('GET', '/plugin/nautobot', ['Accept' => 'text/html'], null, $restricted);
    $check(
        $rL24Forbidden->getStatusCode() === 403,
        'last-24h: user without fleet access still gets 403 on fleet overview',
        "status={$rL24Forbidden->getStatusCode()}"
    );

    // With nautobot_issues table missing: command exits non-zero mentioning migrate, overview returns 200.
    Schema::dropIfExists('nautobot_issues');
    StateTableHelper::resetCache();
    $missingTblExit = Artisan::call('nautobot:record-changes');
    $missingTblOut = Artisan::output();
    $rL24NoTbl = $send('GET', '/plugin/nautobot', ['Accept' => 'text/html'], null, $admin);
    $boxNoTbl = $extractByXPath((string) $rL24NoTbl->getContent(), '//*[@id="nb-last-24h"]');
    $check(
        $missingTblExit !== 0
        && str_contains($missingTblOut, 'migrate')
        && $rL24NoTbl->getStatusCode() === 200
        && $boxNoTbl === null,
        'last-24h: missing nautobot_issues table causes non-zero command exit (with migrate hint) and overview still returns 200',
        "exit={$missingTblExit} out=".trim($missingTblOut)." status={$rL24NoTbl->getStatusCode()}"
    );
} finally {
    $nbStatus500 = false;
    $nbZeroDevices = false;
    $nbForceTruncated = false;
    $nbExtraDevices = [];
    if (! Schema::hasTable('nautobot_issues') && is_file($m3)) {
        (require $m3)->up();
        if (is_file($m5)) {
            (require $m5)->up();
        }
    }
    StateTableHelper::resetCache();
    DB::table('nautobot_issues')->delete();
    DB::table('nautobot_api_metrics')->where('metric_key', IssueHistoryStore::MARKER_KEY)->delete();
    try {
        Cache::forget('nautobot.circuit_breaker');
        Cache::flush();
    } catch (Throwable) {
    }
    $setPluginSettings();
}

echo "\n=== PR 1: Alerts and writes that go wrong (1.1 through 1.8) ===\n";
$pr1CreatedDeviceIds = [];
try {
    // Helper to create disposable test devices cleaned up in finally.
    $makePr1Dev = static function (string $hostname, string $sysName = '', string $serial = '', int $disableNotify = 0) use (&$pr1CreatedDeviceIds): Device {
        $d = new Device();
        $d->hostname = $hostname;
        $d->sysName = $sysName;
        $d->os = 'aos';
        $d->serial = $serial;
        $d->hardware = 'OS6860N';
        $d->version = '8.10.93.R03';
        $d->ip = '10.88.0.1';
        $d->status = 1;
        $d->status_reason = '';
        $d->disabled = 0;
        $d->disable_notify = $disableNotify;
        $d->last_discovered = '2026-12-28 06:00:00';
        $d->save();
        $pr1CreatedDeviceIds[] = (int) $d->device_id;

        return $d;
    };

    // -----------------------------------------------------------------
    // 1.1: Duplicate Nautobot names switch a mute on and off
    // -----------------------------------------------------------------
    $dupDev = $makePr1Dev('dup-sw.example.com', 'dup-sw.example.com', 'SN-DUP1', 0);
    $dupUuidMaint = '11110001-1111-4111-8111-111111111111';
    $dupUuidActive = '11110002-1111-4111-8111-111111111111';
    $dupNbMaint = [
        'id' => $dupUuidMaint,
        'name' => 'dup-sw.example.com',
        'status' => ['name' => 'Maintenance', 'color' => 'f59e0b'],
        'location' => ['id' => $d1LocUuid, 'name' => 'HQ', 'display' => 'HQ'],
        'serial' => 'SN-DUP1',
    ];
    $dupNbActive = [
        'id' => $dupUuidActive,
        'name' => 'dup-sw.example.com',
        'status' => ['name' => 'Active', 'color' => '22c55e'],
        'location' => ['id' => 'loc-2', 'name' => 'DC2', 'display' => 'DC2'],
        'serial' => 'SN-DUP2',
    ];
    $nbStatusOverrides = ['sw-alpha' => 'Active', 'sw-beta' => 'Active'];
    $nbExtraDevices = [$dupNbMaint, $dupNbActive];
    DB::table('nautobot_suppression_state')->delete();
    DB::table('alert_schedulables')->delete();
    DB::table('alert_schedule')->delete();

    // 1.1a: 3 consecutive sync-status --unmute-active runs must NEVER change disable_notify and must print both IDs and locations.
    $states11a = [];
    $out11a = '';
    for ($r = 0; $r < 3; $r++) {
        Artisan::call('nautobot:sync-status', ['--unmute-active' => true]);
        $out11a = Artisan::output();
        $states11a[] = (int) Device::query()->find($dupDev->device_id)->disable_notify;
    }
    $check(
        $states11a === [0, 0, 0]
        && str_contains($out11a, $dupUuidMaint)
        && str_contains($out11a, $dupUuidActive)
        && str_contains($out11a, 'HQ')
        && str_contains($out11a, 'DC2')
        && str_contains($out11a, 'Skipped ambiguous: 1'),
        'pr1-1.1a: duplicate Nautobot names never flip mute across 3 sync-status runs and print both Nautobot IDs and locations',
        'states='.json_encode($states11a).' out='.trim($out11a)
    );

    // 1.1b: Pinning UUID picks the right duplicate record (Maintenance mutes, Active unmutes).
    SettingsStore::setDeviceBinding($dupDev->device_id, $dupUuidMaint);
    Artisan::call('nautobot:sync-status', ['--unmute-active' => true]);
    $mutedWhenPinnedMaint = (int) Device::query()->find($dupDev->device_id)->disable_notify;
    SettingsStore::setDeviceBinding($dupDev->device_id, $dupUuidActive);
    Artisan::call('nautobot:sync-status', ['--unmute-active' => true]);
    $unmutedWhenPinnedActive = (int) Device::query()->find($dupDev->device_id)->disable_notify;
    SettingsStore::clearDeviceBinding($dupDev->device_id);
    $check(
        $mutedWhenPinnedMaint === 1 && $unmutedWhenPinnedActive === 0,
        'pr1-1.1b: pinned UUID disambiguates duplicate Nautobot names in sync-status',
        "mutedMaint={$mutedWhenPinnedMaint} unmutedActive={$unmutedWhenPinnedActive}"
    );

    // 1.1c: Existing [Nautobot Auto] window on an ambiguous device must NOT be ended (nor renewed) by sync-maintenance --expire-finished.
    $futureEndTs = time() + 7200;
    $futureEnd = gmdate('Y-m-d\TH:i:s\Z', $futureEndTs);
    $sched11c = new \App\Models\AlertSchedule();
    $sched11c->title = '[Nautobot Auto] '.$dupDev->hostname;
    $sched11c->notes = 'Test existing window';
    $sched11c->recurring = 0;
    $sched11c->start = gmdate('Y-m-d\TH:i:s\Z', time() - 300);
    $sched11c->end = $futureEnd;
    $sched11c->save();
    SuppressionStateStore::recordMute($dupDev->device_id, SuppressionStateStore::REASON_MAINTENANCE, false, [
        'schedule_title' => $sched11c->title,
        'end' => $futureEnd,
    ]);
    // Both records are Active (neither Maintenance), so a buggy implementation expires the window!
    $nbExtraDevices = [
        array_merge($dupNbMaint, ['status' => ['name' => 'Active', 'color' => '22c55e']]),
        $dupNbActive,
    ];
    Artisan::call('nautobot:sync-maintenance', ['--expire-finished' => true]);
    $out11c = Artisan::output();
    $schedAfter11c = \App\Models\AlertSchedule::query()->where('title', $sched11c->title)->first();
    $endAfter11c = $schedAfter11c !== null ? strtotime((string) $schedAfter11c->getRawOriginal('end').' UTC') : 0;
    $check(
        abs($endAfter11c - $futureEndTs) <= 5
        && str_contains($out11c, $dupUuidMaint)
        && str_contains($out11c, $dupUuidActive)
        && str_contains($out11c, 'HQ')
        && str_contains($out11c, 'DC2'),
        'pr1-1.1c: sync-maintenance --expire-finished does not expire existing window of ambiguous duplicate-name device',
        'endDelta='.($endAfter11c - $futureEndTs).'s endRemaining='.($endAfter11c - time()).'s out='.trim($out11c)
    );
    DB::table('alert_schedule')->where('schedule_id', $sched11c->schedule_id)->delete();
    DB::table('nautobot_suppression_state')->delete();

    // -----------------------------------------------------------------
    // 1.2: Shared resolver — pinned UUID, device_map, exact beats prefix
    //      across sync-status, sync-maintenance, sync-locations & webhook
    // -----------------------------------------------------------------
    $pinnedDiffDev = $makePr1Dev('lnms-pinned-only.example.com', '', 'SN-PIN', 0);
    $mappedDiffDev = $makePr1Dev('lnms-mapped-only.example.com', '', 'SN-MAP', 0);
    $exactHostDev = $makePr1Dev('exact-sw', '', 'SN-EX1', 0);
    $prefixHostDev = $makePr1Dev('exact-sw.example.com', '', 'SN-EX2', 0);

    $pinnedDiffUuid = '22220001-1111-4111-8111-111111111111';
    $mappedDiffUuid = '22220002-1111-4111-8111-111111111111';
    $exactNbUuid = '22220003-1111-4111-8111-111111111111';

    $setPluginSettings([
        'device_map' => json_encode(['lnms-mapped-only.example.com' => 'nb-mapped-alias']),
        'webhook_secret_encrypted' => Crypt::encryptString('wh-secret-pr1'),
    ]);
    SettingsStore::setDeviceBinding($pinnedDiffDev->device_id, $pinnedDiffUuid);

    $nbExtraDevices = [
        ['id' => $pinnedDiffUuid, 'name' => 'nb-totally-different-pinned', 'status' => ['name' => 'Maintenance'], 'location' => ['id' => 'loc-2', 'name' => 'DC2', 'display' => 'DC2']],
        ['id' => $mappedDiffUuid, 'name' => 'nb-mapped-alias', 'status' => ['name' => 'Planned'], 'location' => ['id' => $d1LocUuid, 'name' => 'HQ', 'display' => 'HQ']],
        ['id' => $exactNbUuid, 'name' => 'exact-sw', 'status' => ['name' => 'Planned'], 'location' => ['id' => $d1LocUuid, 'name' => 'HQ', 'display' => 'HQ']],
    ];
    Artisan::call('nautobot:sync-status');
    Artisan::call('nautobot:sync-maintenance', ['--hours' => 4]);
    Artisan::call('nautobot:sync-locations');

    $pinnedMuted12 = (int) Device::query()->find($pinnedDiffDev->device_id)->disable_notify;
    $mappedMuted12 = (int) Device::query()->find($mappedDiffDev->device_id)->disable_notify;
    $exactMuted12 = (int) Device::query()->find($exactHostDev->device_id)->disable_notify;
    $prefixMuted12 = (int) Device::query()->find($prefixHostDev->device_id)->disable_notify;
    $pinnedSched12 = \App\Models\AlertSchedule::query()->where('title', '[Nautobot Auto] '.$pinnedDiffDev->hostname)->exists();
    $pinnedLoc12 = (string) (Device::query()->find($pinnedDiffDev->device_id)->location->location ?? '');
    $mappedLoc12 = (string) (Device::query()->find($mappedDiffDev->device_id)->location->location ?? '');

    // Webhook invalidates pinned device by UUID and mapped device by device_map.
    $whBodyPin = json_encode(['event' => 'updated', 'model' => 'device', 'data' => ['id' => $pinnedDiffUuid, 'name' => 'nb-totally-different-pinned']]);
    $whSigPin = hash_hmac('sha512', (string) $whBodyPin, 'wh-secret-pr1');
    $rWhPin = $send('POST', '/plugin/nautobot/webhook', ['Content-Type' => 'application/json', 'X-Hook-Signature' => $whSigPin], (string) $whBodyPin);
    $whPinIds = (array) (json_decode((string) $rWhPin->getContent(), true)['invalidated_device_ids'] ?? []);

    $whBodyMap = json_encode(['event' => 'updated', 'model' => 'device', 'data' => ['id' => $mappedDiffUuid, 'name' => 'nb-mapped-alias']]);
    $whSigMap = hash_hmac('sha512', (string) $whBodyMap, 'wh-secret-pr1');
    $rWhMap = $send('POST', '/plugin/nautobot/webhook', ['Content-Type' => 'application/json', 'X-Hook-Signature' => $whSigMap], (string) $whBodyMap);
    $whMapIds = (array) (json_decode((string) $rWhMap->getContent(), true)['invalidated_device_ids'] ?? []);

    $check(
        $pinnedMuted12 === 1 && $mappedMuted12 === 1
        && $exactMuted12 === 1 && $prefixMuted12 === 0
        && $pinnedSched12 === true
        && $pinnedLoc12 === 'DC2' && $mappedLoc12 === 'HQ'
        && $rWhPin->getStatusCode() === 200
        && $rWhMap->getStatusCode() === 200
        && in_array((int) $pinnedDiffDev->device_id, $whPinIds, true)
        && in_array((int) $mappedDiffDev->device_id, $whMapIds, true),
        'pr1-1.2: sync-status, sync-maintenance, sync-locations and webhook resolve pinned UUIDs, device_map, and prefer exact over prefix',
        "pinMute={$pinnedMuted12} mapMute={$mappedMuted12} exact={$exactMuted12} prefix={$prefixMuted12} sched=".var_export($pinnedSched12, true)." pinLoc={$pinnedLoc12} mapLoc={$mappedLoc12} whPinStatus={$rWhPin->getStatusCode()} whPin=".json_encode($whPinIds)." whMapStatus={$rWhMap->getStatusCode()} whMap=".json_encode($whMapIds)
    );
    SettingsStore::clearDeviceBinding($pinnedDiffDev->device_id);
    $setPluginSettings(['webhook_secret_encrypted' => Crypt::encryptString('wh-secret-pr1')]);

    // -----------------------------------------------------------------
    // 1.3: '_' and '%' LIKE escaping + multi-match returns nothing / MCP "ambiguous"
    // -----------------------------------------------------------------
    $swXaDev = $makePr1Dev('swXa.example.com', 'swXa', 'SN-XA', 0);
    $multiP1 = $makePr1Dev('multi-pfx.site1.local', '', 'SN-MP1', 0);
    $multiP2 = $makePr1Dev('multi-pfx.site2.local', '', 'SN-MP2', 0);

    $nbExtraDevices = [
        ['id' => '33330001-1111-4111-8111-111111111111', 'name' => 'sw_a', 'status' => ['name' => 'Planned'], 'location' => ['id' => $d1LocUuid, 'name' => 'HQ']],
        ['id' => '33330002-1111-4111-8111-111111111111', 'name' => 'sw%a', 'status' => ['name' => 'Planned'], 'location' => ['id' => $d1LocUuid, 'name' => 'HQ']],
    ];
    Artisan::call('nautobot:sync-status');
    $swXaMuted = (int) Device::query()->find($swXaDev->device_id)->disable_notify;

    // Webhook with sw_a must NOT invalidate swXa.example.com; multi-pfx must NOT pick first device.
    $whBodyWild = json_encode(['event' => 'updated', 'model' => 'device', 'data' => ['id' => '33330001-1111-4111-8111-111111111111', 'name' => 'sw_a']]);
    $rWhWild = $send('POST', '/plugin/nautobot/webhook', ['Content-Type' => 'application/json', 'X-Hook-Signature' => hash_hmac('sha512', (string) $whBodyWild, 'wh-secret-pr1')], (string) $whBodyWild);
    $whWildIds = (array) (json_decode((string) $rWhWild->getContent(), true)['invalidated_device_ids'] ?? []);

    $whBodyMulti = json_encode(['event' => 'updated', 'model' => 'device', 'data' => ['id' => '33330003-1111-4111-8111-111111111111', 'name' => 'multi-pfx']]);
    $rWhMulti = $send('POST', '/plugin/nautobot/webhook', ['Content-Type' => 'application/json', 'X-Hook-Signature' => hash_hmac('sha512', (string) $whBodyMulti, 'wh-secret-pr1')], (string) $whBodyMulti);
    $whMultiIds = (array) (json_decode((string) $rWhMulti->getContent(), true)['invalidated_device_ids'] ?? []);

    // lookupLocalDeviceId & loadEndpointOpticalDetails via reflection: sw_a must return null, multi-pfx must return null.
    $rmLookup = new ReflectionMethod(\LibreNMS\Plugins\Nautobot\Services\NautobotDataService::class, 'lookupLocalDeviceId');
    $rmLookup->setAccessible(true);
    $lookupWild = $rmLookup->invoke(null, 'sw_a');
    $lookupMulti = $rmLookup->invoke(null, 'multi-pfx');
    $rmOpt = new ReflectionMethod(\LibreNMS\Plugins\Nautobot\Services\NautobotDataService::class, 'loadEndpointOpticalDetails');
    $rmOpt->setAccessible(true);
    $optWild = $rmOpt->invoke(null, 'sw_a', '1/1/1');

    // MCP resolveDevice: sw_a must NOT return swXa.example.com; multi-pfx must report ambiguous!
    $mcpWildBody = json_encode(['jsonrpc' => '2.0', 'id' => 91, 'method' => 'tools/call', 'params' => ['name' => 'get_device_context', 'arguments' => ['hostname' => 'sw_a']]]);
    $rMcpWild = $send('POST', '/api/nautobot/v1/mcp', ['Authorization' => 'Bearer '.$bearerToken, 'Content-Type' => 'application/json', 'Accept' => 'application/json'], (string) $mcpWildBody);
    $mcpWildJson = json_decode((string) $rMcpWild->getContent(), true);

    $mcpMultiBody = json_encode(['jsonrpc' => '2.0', 'id' => 92, 'method' => 'tools/call', 'params' => ['name' => 'get_device_context', 'arguments' => ['hostname' => 'multi-pfx']]]);
    $rMcpMulti = $send('POST', '/api/nautobot/v1/mcp', ['Authorization' => 'Bearer '.$bearerToken, 'Content-Type' => 'application/json', 'Accept' => 'application/json'], (string) $mcpMultiBody);
    $mcpMultiJson = json_decode((string) $rMcpMulti->getContent(), true);
    $mcpMultiText = strtolower((string) ($mcpMultiJson['result']['content'][0]['text'] ?? ''));

    // Also confirm sw_a DOES match literal sw_a.example.com once created.
    $swUnderDev = $makePr1Dev('sw_a.example.com', '', 'SN-UNDER', 0);
    $lookupUnder = $rmLookup->invoke(null, 'sw_a');

    $check(
        $swXaMuted === 0
        && $rWhWild->getStatusCode() === 200 && $whWildIds === []
        && $rWhMulti->getStatusCode() === 200
        && in_array((int) $multiP1->device_id, $whMultiIds, true)
        && in_array((int) $multiP2->device_id, $whMultiIds, true)
        && $lookupWild === null
        && $lookupMulti === null
        && array_key_exists('optical', $optWild) && $optWild['optical'] === null
        && $lookupUnder === (int) $swUnderDev->device_id
        && ! empty($mcpWildJson['result']['isError'])
        && ! empty($mcpMultiJson['result']['isError'])
        && str_contains($mcpMultiText, 'ambiguous'),
        'pr1-1.3: LIKE escapes _ and % across sync/webhook/lookupLocalDeviceId/MCP and multi-match returns nothing or MCP ambiguous',
        "swXaMuted={$swXaMuted} whWildStatus={$rWhWild->getStatusCode()} whWild=".json_encode($whWildIds)." whMultiStatus={$rWhMulti->getStatusCode()} whMulti=".json_encode($whMultiIds).' lookupWild='.var_export($lookupWild, true).' lookupMulti='.var_export($lookupMulti, true).' lookupUnder='.var_export($lookupUnder, true).' mcpWildErr='.var_export($mcpWildJson['result']['isError'] ?? null, true).' mcpMultiText='.$mcpMultiText
    );

    // -----------------------------------------------------------------
    // 1.4: 51 devices in maintenance — renewals allowed without --force,
    //      51 new still stop, 51 ended still stop, printed separately
    // -----------------------------------------------------------------
    DB::table('nautobot_suppression_state')->delete();
    DB::table('alert_schedulables')->delete();
    DB::table('alert_schedule')->delete();
    $maint51Nb = [];
    $maint51ActiveNb = [];
    for ($m = 1; $m <= 51; $m++) {
        $num = str_pad((string) $m, 2, '0', STR_PAD_LEFT);
        $makePr1Dev("maint-{$num}.example.com", "maint-{$num}", "SN-M{$num}", 0);
        $u = "444400{$num}-1111-4111-8111-111111111111";
        $maint51Nb[] = ['id' => $u, 'name' => "maint-{$num}.example.com", 'status' => ['name' => 'Maintenance'], 'location' => ['id' => $d1LocUuid, 'name' => 'HQ']];
        $maint51ActiveNb[] = ['id' => $u, 'name' => "maint-{$num}.example.com", 'status' => ['name' => 'Active'], 'location' => ['id' => $d1LocUuid, 'name' => 'HQ']];
    }
    $nbExtraDevices = $maint51Nb;
    $exitNewAbort = Artisan::call('nautobot:sync-maintenance', ['--hours' => 4]);
    $outNewAbort = Artisan::output();

    $exitNewForce = Artisan::call('nautobot:sync-maintenance', ['--hours' => 4, '--force' => true]);
    $outNewForce = Artisan::output();

    $exitRenewNoForce = Artisan::call('nautobot:sync-maintenance', ['--hours' => 4]);
    $outRenewNoForce = Artisan::output();

    $nbExtraDevices = $maint51ActiveNb;
    $exitEndAbort = Artisan::call('nautobot:sync-maintenance', ['--expire-finished' => true]);
    $outEndAbort = Artisan::output();

    $check(
        $exitNewAbort !== 0 && str_contains($outNewAbort, 'Safety abort')
        && $exitNewForce === 0 && str_contains($outNewForce, 'New: 51')
        && $exitRenewNoForce === 0 && str_contains($outRenewNoForce, 'Renewed: 51') && str_contains($outRenewNoForce, 'New: 0')
        && $exitEndAbort !== 0 && str_contains($outEndAbort, 'Safety abort'),
        'pr1-1.4: 51 existing maintenance windows renew without --force while 51 new and 51 ended windows still stop',
        "newAbort={$exitNewAbort} newForce={$exitNewForce} renew={$exitRenewNoForce} endAbort={$exitEndAbort} outForce=".trim($outNewForce).' outRenew='.trim($outRenewNoForce)
    );
    DB::table('nautobot_suppression_state')->delete();
    DB::table('alert_schedulables')->delete();
    DB::table('alert_schedule')->delete();
    $nbExtraDevices = [];

    // -----------------------------------------------------------------
    // 1.5: Redirect on writes returns error & never follows/leaks token;
    //      Test Connection warns on cross-scheme/host redirect; GraphQL POST works
    // -----------------------------------------------------------------
    $expectedRedirMsg = 'Nautobot redirected the request, so nothing was saved. Check the Nautobot URL in Settings (for example http instead of https).';
    $httpClient15 = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient('http://nautobot.test', 'secret-read-tok', true, 8, 4, 'secret-write-tok');
    $nbRedirectTarget = 'https://redirected-host.test';
    $nbRedirectHits = [];

    $rPatch15 = $httpClient15->patch('/api/dcim/devices/1/', ['serial' => 'X']);
    $rPost15 = $httpClient15->post('/api/extras/notes/', ['note' => 'hi']);
    $rMulti15 = $httpClient15->postMultipart('/api/extras/image-attachments/', 'image', 'PNG', 'a.png', ['name' => 'a']);
    $rDel15 = $httpClient15->delete('/api/dcim/cables/1/');
    $rTest15 = $httpClient15->testConnection();

    $nbRedirectTarget = null;
    $gqlClient15 = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient($nbUrl, 'tok', true, 8, 4);
    $rGql15 = $gqlClient15->graphql('{ __typename }');

    $check(
        $rPatch15['ok'] === false && ($rPatch15['error'] ?? '') === $expectedRedirMsg
        && $rPost15['ok'] === false && ($rPost15['error'] ?? '') === $expectedRedirMsg
        && $rMulti15['ok'] === false && ($rMulti15['error'] ?? '') === $expectedRedirMsg
        && $rDel15['ok'] === false && ($rDel15['error'] ?? '') === $expectedRedirMsg
        && $rTest15['ok'] === false && ($rTest15['error'] ?? '') === $expectedRedirMsg
        && count($nbRedirectHits) === 0
        && $rGql15['ok'] === true && ($rGql15['data']['__typename'] ?? '') === 'Query',
        'pr1-1.5: writes and Test Connection refuse 3xx redirects without following or leaking token; GraphQL POST still works',
        'patch='.json_encode($rPatch15).' test='.json_encode($rTest15).' redirHits='.count($nbRedirectHits).' gql='.json_encode($rGql15)
    );

    // -----------------------------------------------------------------
    // 1.6: Stack member 3 replacement updates member 3 UUID with entPhysical serial,
    //      returns 409 on stale serial/VC mismatch, blocks Approve on fallback numbering,
    //      and reports clearly when serial saves but note fails
    // -----------------------------------------------------------------
    $vcId16 = '66660000-1111-4111-8111-111111111111';
    $vcM2Uuid = '66660002-1111-4111-8111-111111111111';
    $vcM3Uuid = '66660003-1111-4111-8111-111111111111';
    $nbDevAStack = array_merge($nbDeviceA, [
        'virtual_chassis' => ['id' => $vcId16, 'name' => 'stack-alpha'],
        'vc_position' => 1,
    ]);
    $nbDevM2 = [
        'id' => $vcM2Uuid, 'name' => 'sw-alpha-2', 'serial' => 'DEF456',
        'virtual_chassis' => ['id' => $vcId16, 'name' => 'stack-alpha'], 'vc_position' => 2,
        'status' => ['name' => 'Active'], 'location' => ['id' => $d1LocUuid, 'name' => 'HQ'],
    ];
    $nbDevM3 = [
        'id' => $vcM3Uuid, 'name' => 'sw-alpha-3', 'serial' => 'GHI789',
        'virtual_chassis' => ['id' => $vcId16, 'name' => 'stack-alpha'], 'vc_position' => 3,
        'status' => ['name' => 'Active'], 'location' => ['id' => $d1LocUuid, 'name' => 'HQ'],
    ];
    $nbDeviceByIdOverrides = [$d1Uuid => $nbDevAStack, $vcM2Uuid => $nbDevM2, $vcM3Uuid => $nbDevM3];
    $nbVcPeersOverride = [$nbDevAStack, $nbDevM2, $nbDevM3];
    SettingsStore::setDeviceBinding($d1->device_id, $d1Uuid);

    DB::table('entPhysical')->where('device_id', $d1->device_id)->delete();
    DB::table('entPhysical')->insert([
        ['device_id' => $d1->device_id, 'entPhysicalIndex' => 1, 'entPhysicalContainedIn' => 0, 'entPhysicalDescr' => 'Switch 1', 'entPhysicalClass' => 'chassis', 'entPhysicalName' => 'Chassis 1', 'entPhysicalSerialNum' => 'SN-A1', 'entPhysicalParentRelPos' => 1],
        ['device_id' => $d1->device_id, 'entPhysicalIndex' => 2, 'entPhysicalContainedIn' => 0, 'entPhysicalDescr' => 'Switch 2', 'entPhysicalClass' => 'chassis', 'entPhysicalName' => 'Chassis 2', 'entPhysicalSerialNum' => 'DEF456', 'entPhysicalParentRelPos' => 2],
        ['device_id' => $d1->device_id, 'entPhysicalIndex' => 3, 'entPhysicalContainedIn' => 0, 'entPhysicalDescr' => 'Switch 3', 'entPhysicalClass' => 'chassis', 'entPhysicalName' => 'Chassis 3', 'entPhysicalSerialNum' => 'XYZ987', 'entPhysicalParentRelPos' => 3],
    ]);

    // 1.6a: Approve member 3 -> PATCHes member 3 UUID with XYZ987 (NOT d1Uuid with SN-A1).
    $writes = [];
    $rRmaOk = $send('POST', "/device/{$d1->device_id}/nautobot/rma-update", ['Content-Type' => 'application/json', 'Accept' => 'application/json'], json_encode([
        'action' => 'approve',
        'member' => 3,
        'expected_old_serial' => 'GHI789',
        'expected_new_serial' => 'XYZ987',
        'rma_number' => 'RMA-300',
    ]), $admin);
    $rmaOkJson = json_decode((string) $rRmaOk->getContent(), true);
    $m3Patches = array_values(array_filter($writes, static fn (array $w): bool => $w['method'] === 'PATCH' && $w['path'] === "/api/dcim/devices/{$vcM3Uuid}/"));
    $d1Patches = array_values(array_filter($writes, static fn (array $w): bool => $w['method'] === 'PATCH' && $w['path'] === "/api/dcim/devices/{$d1Uuid}/"));
    $m3Notes = array_values(array_filter($writes, static fn (array $w): bool => $w['method'] === 'POST' && $w['path'] === '/api/extras/notes/' && ($w['data']['assigned_object_id'] ?? '') === $vcM3Uuid));
    $check(
        $rRmaOk->getStatusCode() === 200
        && ! empty($rmaOkJson['ok'])
        && count($m3Patches) === 1 && ($m3Patches[0]['data']['serial'] ?? '') === 'XYZ987'
        && count($d1Patches) === 0
        && count($m3Notes) === 1,
        'pr1-1.6a: Approve stack member 3 updates member 3 Nautobot UUID with entPhysical serial XYZ987 and attaches note to member 3',
        "status={$rRmaOk->getStatusCode()} m3Patches=".json_encode($m3Patches).' d1Patches='.json_encode($d1Patches).' m3Notes='.json_encode($m3Notes)
    );

    // 1.6b: Stale serial or VC mismatch returns HTTP 409 asking to refresh, with zero PATCHes.
    $writes = [];
    $rRmaStale = $send('POST', "/device/{$d1->device_id}/nautobot/rma-update", ['Content-Type' => 'application/json', 'Accept' => 'application/json'], json_encode([
        'action' => 'approve', 'member' => 3, 'expected_old_serial' => 'STALE-OLD', 'expected_new_serial' => 'XYZ987',
    ]), $admin);
    $nbDeviceByIdOverrides[$vcM3Uuid]['virtual_chassis'] = ['id' => '99990000-1111-4111-8111-111111111111', 'name' => 'other-vc'];
    $rRmaWrongVc = $send('POST', "/device/{$d1->device_id}/nautobot/rma-update", ['Content-Type' => 'application/json', 'Accept' => 'application/json'], json_encode([
        'action' => 'approve', 'member' => 3, 'expected_old_serial' => 'GHI789', 'expected_new_serial' => 'XYZ987',
    ]), $admin);
    $nbDeviceByIdOverrides[$vcM3Uuid]['virtual_chassis'] = ['id' => $vcId16, 'name' => 'stack-alpha'];
    $check(
        $rRmaStale->getStatusCode() === 409
        && str_contains(strtolower((string) $rRmaStale->getContent()), 'refresh')
        && $rRmaWrongVc->getStatusCode() === 409
        && count($writes) === 0,
        'pr1-1.6b: server re-check returns 409 asking to refresh on changed serial or mismatched virtual chassis',
        "stale={$rRmaStale->getStatusCode()} wrongVc={$rRmaWrongVc->getStatusCode()} writes=".count($writes)
    );

    // 1.6c: Serial saved but note fails -> response explicitly says serial was saved and note failed.
    $writes = [];
    $nbNotesFail500 = true;
    $rRmaNoteFail = $send('POST', "/device/{$d1->device_id}/nautobot/rma-update", ['Content-Type' => 'application/json', 'Accept' => 'application/json'], json_encode([
        'action' => 'approve', 'member' => 3, 'expected_old_serial' => 'GHI789', 'expected_new_serial' => 'XYZ987',
    ]), $admin);
    $nbNotesFail500 = false;
    $rmaNoteFailJson = json_decode((string) $rRmaNoteFail->getContent(), true);
    $rmaNoteMsg = strtolower((string) ($rmaNoteFailJson['message'] ?? ''));
    $check(
        $rRmaNoteFail->getStatusCode() === 200
        && ($rmaNoteFailJson['serial_updated'] ?? null) === true
        && ($rmaNoteFailJson['note_saved'] ?? null) === false
        && str_contains($rmaNoteMsg, 'saved')
        && str_contains($rmaNoteMsg, 'note')
        && str_contains($rmaNoteMsg, 'fail'),
        'pr1-1.6c: when serial saves but RMA note fails, response reports exact partial result',
        "status={$rRmaNoteFail->getStatusCode()} body=".json_encode($rmaNoteFailJson)
    );

    // 1.6d: Fallback numbering in entPhysical -> UI does NOT offer Approve (only Investigate) and server refuses Approve.
    DB::table('entPhysical')->where('device_id', $d1->device_id)->delete();
    DB::table('entPhysical')->insert([
        ['device_id' => $d1->device_id, 'entPhysicalIndex' => 10, 'entPhysicalContainedIn' => 0, 'entPhysicalDescr' => 'Hardware Box', 'entPhysicalClass' => 'chassis', 'entPhysicalName' => 'BoxA', 'entPhysicalSerialNum' => 'SN-A1', 'entPhysicalParentRelPos' => 0],
        ['device_id' => $d1->device_id, 'entPhysicalIndex' => 20, 'entPhysicalContainedIn' => 0, 'entPhysicalDescr' => 'Hardware Box', 'entPhysicalClass' => 'chassis', 'entPhysicalName' => 'BoxB', 'entPhysicalSerialNum' => 'DEF456', 'entPhysicalParentRelPos' => 0],
        ['device_id' => $d1->device_id, 'entPhysicalIndex' => 30, 'entPhysicalContainedIn' => 0, 'entPhysicalDescr' => 'Hardware Box', 'entPhysicalClass' => 'chassis', 'entPhysicalName' => 'BoxC', 'entPhysicalSerialNum' => 'XYZ987', 'entPhysicalParentRelPos' => 0],
    ]);
    $rTabFallback = $send('GET', "/device/{$d1->device_id}/nautobot?refresh=1", ['Accept' => 'text/html'], null, $admin);
    $tabFallbackHtml = (string) $rTabFallback->getContent();
    $writes = [];
    $rFallbackApprove = $send('POST', "/device/{$d1->device_id}/nautobot/rma-update", ['Content-Type' => 'application/json', 'Accept' => 'application/json'], json_encode([
        'action' => 'approve', 'member' => 3, 'expected_old_serial' => 'GHI789', 'expected_new_serial' => 'XYZ987',
    ]), $admin);
    $check(
        $rTabFallback->getStatusCode() === 200
        && ! str_contains($tabFallbackHtml, 'id="nb-rma-update-btn"')
        && str_contains($tabFallbackHtml, 'id="nb-rma-no-btn"')
        && $rFallbackApprove->getStatusCode() >= 400
        && count($writes) === 0,
        'pr1-1.6d: fallback entPhysical numbering hides Approve (offers only Investigate) and blocks Approve on server',
        "tabStatus={$rTabFallback->getStatusCode()} hasApproveBtn=".var_export(str_contains($tabFallbackHtml, 'id="nb-rma-update-btn"'), true)." hasInvBtn=".var_export(str_contains($tabFallbackHtml, 'id="nb-rma-no-btn"'), true)." srvStatus={$rFallbackApprove->getStatusCode()} writes=".count($writes)
    );
    DB::table('entPhysical')->where('device_id', $d1->device_id)->delete();
    $nbVcPeersOverride = null;
    $nbDeviceByIdOverrides = [];
    SettingsStore::clearDeviceBinding($d1->device_id);

    // -----------------------------------------------------------------
    // 1.7: LLDP cable creation checks remote write_safe, interface errors/truncation, exact match
    // -----------------------------------------------------------------
    $nbInterfacesByDevice = [
        $d1Uuid => [200, ['count' => 1, 'next' => null, 'results' => [['id' => $d1IfUuid, 'name' => '1/1/1', 'cable' => null]]]],
        $d2Uuid => [200, ['count' => 1, 'next' => null, 'results' => [['id' => $d2IfUuid, 'name' => 'GigabitEthernet1/0/1', 'cable' => null]]]],
    ];
    $writes = [];
    // Remote matched only via short hostname (sw-beta.corp.local -> sw-beta): write_safe=false!
    $rLldpUnsafe = $send('POST', "/device/{$d1->device_id}/nautobot/lldp-cable", ['Content-Type' => 'application/json', 'Accept' => 'application/json'], json_encode([
        'local_interface' => '1/1/1', 'remote_device' => 'sw-beta.corp.local', 'remote_port' => 'GigabitEthernet1/0/1',
    ]), $admin);
    // Remote exact name, but non-exact interface match (TenGigabitEthernet1/0/1 vs GigabitEthernet1/0/1)!
    $rLldpFuzzy = $send('POST', "/device/{$d1->device_id}/nautobot/lldp-cable", ['Content-Type' => 'application/json', 'Accept' => 'application/json'], json_encode([
        'local_interface' => '1/1/1', 'remote_device' => 'sw-beta', 'remote_port' => 'TenGigabitEthernet1/0/1',
    ]), $admin);
    // Remote exact name & port, but interface list truncated!
    $nbInterfacesByDevice[$d2Uuid] = [200, ['count' => 999, 'next' => "{$nbUrl}/api/dcim/interfaces/?offset=9999", 'results' => [['id' => $d2IfUuid, 'name' => 'GigabitEthernet1/0/1', 'cable' => null]]]];
    $rLldpTrunc = $send('POST', "/device/{$d1->device_id}/nautobot/lldp-cable", ['Content-Type' => 'application/json', 'Accept' => 'application/json'], json_encode([
        'local_interface' => '1/1/1', 'remote_device' => 'sw-beta', 'remote_port' => 'GigabitEthernet1/0/1',
    ]), $admin);
    $cablePosts17 = array_values(array_filter($writes, static fn (array $w): bool => $w['method'] === 'POST' && $w['path'] === '/api/dcim/cables/'));
    $check(
        $rLldpUnsafe->getStatusCode() >= 400 && str_contains((string) $rLldpUnsafe->getContent(), 'sw-beta')
        && $rLldpFuzzy->getStatusCode() >= 400
        && $rLldpTrunc->getStatusCode() >= 400
        && count($cablePosts17) === 0,
        'pr1-1.7: lldp-cable endpoint refuses non-write_safe remote, non-exact interface match, and truncated interface list',
        "unsafe={$rLldpUnsafe->getStatusCode()} fuzzy={$rLldpFuzzy->getStatusCode()} trunc={$rLldpTrunc->getStatusCode()} cablePosts=".count($cablePosts17)
    );
    $nbInterfacesByDevice = [];

    // -----------------------------------------------------------------
    // IP-based LLDP remote neighbor resolves pinned LibreNMS device and fails closed when ambiguous
    // -----------------------------------------------------------------
    $dIpPeer = new Device();
    $dIpPeer->hostname = '192.168.4.3';
    $dIpPeer->sysName = 'sw-ip-peer';
    $dIpPeer->os = 'aos';
    $dIpPeer->serial = 'SN-B1';
    $dIpPeer->hardware = 'OS6860N';
    $dIpPeer->version = '8.10.93.R03';
    $dIpPeer->ip = '192.168.4.3';
    $dIpPeer->status = 1;
    $dIpPeer->status_reason = '';
    $dIpPeer->disabled = 0;
    $dIpPeer->disable_notify = 1;
    $dIpPeer->last_discovered = '2026-12-28 06:00:00';
    $dIpPeer->save();

    // Pin dIpPeer to d2Uuid (whose primary_ip4 is NOT 192.168.4.3 — proves LibreNMS device record is resolved!)
    SettingsStore::setDeviceBinding($dIpPeer->device_id, $d2Uuid);
    $nbInterfacesByDevice = [
        $d1Uuid => [200, ['count' => 1, 'next' => null, 'results' => [['id' => $d1IfUuid, 'name' => '1/1/1', 'cable' => null]]]],
        $d2Uuid => [200, ['count' => 1, 'next' => null, 'results' => [['id' => $d2IfUuid, 'name' => 'GigabitEthernet1/0/1', 'cable' => null]]]],
    ];
    $writes = [];
    $rLldpIpPinned = $send('POST', "/device/{$d1->device_id}/nautobot/lldp-cable", ['Content-Type' => 'application/json', 'Accept' => 'application/json'], json_encode([
        'local_interface' => '1/1/1', 'remote_device' => '192.168.4.3', 'remote_port' => 'GigabitEthernet1/0/1',
    ]), $admin);
    $ipCablePosts = array_values(array_filter($writes, static fn (array $w): bool => $w['method'] === 'POST' && $w['path'] === '/api/dcim/cables/'));

    // Second LibreNMS device with the same hostname IP must fail closed as ambiguous!
    $dIpPeer2 = new Device();
    $dIpPeer2->hostname = 'sw-ip-peer-dup.example.com';
    $dIpPeer2->sysName = 'sw-ip-peer-dup';
    $dIpPeer2->os = 'aos';
    $dIpPeer2->serial = 'SN-DUP';
    $dIpPeer2->hardware = 'OS6860N';
    $dIpPeer2->version = '8.10.93.R03';
    $dIpPeer2->ip = '192.168.4.3';
    $dIpPeer2->status = 1;
    $dIpPeer2->status_reason = '';
    $dIpPeer2->disabled = 0;
    $dIpPeer2->disable_notify = 1;
    $dIpPeer2->last_discovered = '2026-12-28 06:00:00';
    $dIpPeer2->save();
    DB::table('devices')->where('device_id', $dIpPeer->device_id)->update(['hostname' => 'sw-ip-peer-1.example.com']);
    SettingsStore::clearDeviceBinding($dIpPeer->device_id);
    $writes = [];
    $rLldpIpAmb = $send('POST', "/device/{$d1->device_id}/nautobot/lldp-cable", ['Content-Type' => 'application/json', 'Accept' => 'application/json'], json_encode([
        'local_interface' => '1/1/1', 'remote_device' => '192.168.4.3', 'remote_port' => 'GigabitEthernet1/0/1',
    ]), $admin);
    $ipAmbPosts = array_values(array_filter($writes, static fn (array $w): bool => $w['method'] === 'POST' && $w['path'] === '/api/dcim/cables/'));

    $check(
        $rLldpIpPinned->getStatusCode() === 200 && count($ipCablePosts) === 1
        && $rLldpIpAmb->getStatusCode() === 422 && str_contains(strtolower((string) $rLldpIpAmb->getContent()), 'multiple librenms devices')
        && count($ipAmbPosts) === 0,
        'lldp-ip-lookup: resolves pinned LibreNMS device for IP neighbor and fails closed when multiple LibreNMS devices share the IP',
        "pinned={$rLldpIpPinned->getStatusCode()} posts=".count($ipCablePosts)." amb={$rLldpIpAmb->getStatusCode()} ambPosts=".count($ipAmbPosts)." body=".$rLldpIpAmb->getContent()
    );
    SettingsStore::clearDeviceBinding($dIpPeer->device_id);
    DB::table('devices')->whereIn('device_id', [$dIpPeer->device_id, $dIpPeer2->device_id])->delete();
    $nbInterfacesByDevice = [];

    // -----------------------------------------------------------------
    // 1.8: Status, custom fields and context writes record old `before` values;
    //      multibyte 'ț' audit entry is persisted; failed audit adds audit_saved=false
    // -----------------------------------------------------------------
    $nbDeviceByIdOverrides[$d1Uuid] = array_merge($nbDeviceA, [
        'custom_fields' => ['owner_team' => 'Old NetOps Team'],
        'local_config_context_data' => ['ntp' => ['10.0.0.1']],
    ]);
    SettingsStore::setDeviceBinding($d1->device_id, $d1Uuid);
    $auditFile18 = storage_path('app/nautobot-audit/writes.jsonl');
    @unlink($auditFile18);

    $rStatus18 = $send('PATCH', "/device/{$d1->device_id}/nautobot/status", ['Content-Type' => 'application/json', 'Accept' => 'application/json'], json_encode([
        'status' => 'Maintenance',
    ]), $admin);
    $rFields18 = $send('PATCH', "/device/{$d1->device_id}/nautobot/fields", ['Content-Type' => 'application/json', 'Accept' => 'application/json'], json_encode([
        'custom_fields' => ['owner_team' => str_repeat('a', 296).'ț'.str_repeat('b', 20)],
        'local_config_context_data' => json_encode(['ntp' => ['10.0.0.2']]),
    ]), $admin);
    $audEntries18 = \LibreNMS\Plugins\Nautobot\Services\WriteAuditStore::recentForDevice((int) $d1->device_id, 10);
    $audStatusRow = null;
    $audFieldsRow = null;
    foreach ($audEntries18 as $ae) {
        if (($ae['action'] ?? '') === 'update_status' && $audStatusRow === null) {
            $audStatusRow = $ae;
        }
        if (($ae['action'] ?? '') === 'update_fields' && $audFieldsRow === null) {
            $audFieldsRow = $ae;
        }
    }

    // Force an unwritable audit path (directory instead of file) and verify audit_saved: false in HTTP JSON response.
    @unlink($auditFile18);
    @mkdir($auditFile18, 0750, true);
    $rAudFail18 = $send('PATCH', "/device/{$d1->device_id}/nautobot/status", ['Content-Type' => 'application/json', 'Accept' => 'application/json'], json_encode([
        'status' => 'Active',
    ]), $admin);
    @rmdir($auditFile18);
    $audFailJson18 = json_decode((string) $rAudFail18->getContent(), true);

    $check(
        $rStatus18->getStatusCode() === 200
        && $rFields18->getStatusCode() === 200
        && $audStatusRow !== null && ($audStatusRow['before']['status'] ?? '') === 'Active'
        && $audFieldsRow !== null
        && ($audFieldsRow['before']['custom_fields']['owner_team'] ?? '') === 'Old NetOps Team'
        && ($audFieldsRow['after']['local_config_context_data']['changed'] ?? null) === ['ntp']
        && $rAudFail18->getStatusCode() === 200
        && ($audFailJson18['audit_saved'] ?? null) === false,
        'pr1-1.8: status/custom-fields/context writes record before values, preserve multibyte UTF-8, and set audit_saved=false when audit write fails',
        'statusBefore='.json_encode($audStatusRow['before'] ?? null).' fieldsBefore='.json_encode($audFieldsRow['before'] ?? null).' audFailJson='.json_encode($audFailJson18)
    );

    // =================================================================
    // PR #6 REVIEW FIXES (points 1–4 + webhook candidate_ids cache clear)
    // =================================================================

    // Review 1a: VC master moved (devices.serial=DEF456), entPhysical members match -> no replacement card, approve without member => 422 & 0 writes.
    $vcRevId = '77770000-1111-4111-8111-111111111111';
    $vcRevM2 = '77770002-1111-4111-8111-111111111111';
    $nbRevM1 = array_merge($nbDeviceA, ['serial' => 'SN-A1', 'virtual_chassis' => ['id' => $vcRevId, 'name' => 'vc-rev'], 'vc_position' => 1]);
    $nbRevM2 = [
        'id' => $vcRevM2, 'name' => 'sw-alpha-2', 'serial' => 'DEF456',
        'virtual_chassis' => ['id' => $vcRevId, 'name' => 'vc-rev'], 'vc_position' => 2,
        'status' => ['name' => 'Active'], 'location' => ['id' => $d1LocUuid, 'name' => 'HQ'],
    ];
    $nbDeviceByIdOverrides = [$d1Uuid => $nbRevM1, $vcRevM2 => $nbRevM2];
    $nbVcPeersOverride = [$nbRevM1, $nbRevM2];
    SettingsStore::setDeviceBinding($d1->device_id, $d1Uuid);
    DB::table('devices')->where('device_id', $d1->device_id)->update(['serial' => 'DEF456']);
    DB::table('entPhysical')->where('device_id', $d1->device_id)->delete();
    DB::table('entPhysical')->insert([
        ['device_id' => $d1->device_id, 'entPhysicalIndex' => 1, 'entPhysicalContainedIn' => 0, 'entPhysicalDescr' => 'Switch 1', 'entPhysicalClass' => 'chassis', 'entPhysicalName' => 'Switch 1', 'entPhysicalSerialNum' => 'SN-A1', 'entPhysicalParentRelPos' => 1],
        ['device_id' => $d1->device_id, 'entPhysicalIndex' => 2, 'entPhysicalContainedIn' => 0, 'entPhysicalDescr' => 'Switch 2', 'entPhysicalClass' => 'chassis', 'entPhysicalName' => 'Switch 2', 'entPhysicalSerialNum' => 'DEF456', 'entPhysicalParentRelPos' => 2],
    ]);
    $rTabMasterMoved = $send('GET', "/device/{$d1->device_id}/nautobot?refresh=1", ['Accept' => 'text/html'], null, $admin);
    $htmlMasterMoved = (string) $rTabMasterMoved->getContent();
    $writes = [];
    $rNoMember = $send('POST', "/device/{$d1->device_id}/nautobot/rma-update", ['Content-Type' => 'application/json', 'Accept' => 'application/json'], json_encode([
        'action' => 'approve',
        'expected_old_serial' => 'SN-A1',
        'expected_new_serial' => 'DEF456',
    ]), $admin);
    $check(
        $rTabMasterMoved->getStatusCode() === 200
        && ! str_contains($htmlMasterMoved, 'Hardware Replacement Detected')
        && $rNoMember->getStatusCode() === 422
        && count($writes) === 0,
        'pr1-rev-1a: VC master failover with matching member serials hides replacement card and rejects approve without member (422, 0 writes)',
        "tab={$rTabMasterMoved->getStatusCode()} hasCard=".var_export(str_contains($htmlMasterMoved, 'Hardware Replacement Detected'), true)." noMemberStatus={$rNoMember->getStatusCode()} writes=".count($writes)
    );

    // Review 1b: VC master moved AND member 2 swapped -> only member 2 target, only member 2 PATCHed; also refuse duplicate VC serial.
    DB::table('devices')->where('device_id', $d1->device_id)->update(['serial' => 'NEW222']);
    DB::table('entPhysical')->where('device_id', $d1->device_id)->where('entPhysicalIndex', 2)->update(['entPhysicalSerialNum' => 'NEW222']);
    $rTabM2Swap = $send('GET', "/device/{$d1->device_id}/nautobot?refresh=1", ['Accept' => 'text/html'], null, $admin);
    $htmlM2Swap = (string) $rTabM2Swap->getContent();
    $writes = [];
    $rApproveM2 = $send('POST', "/device/{$d1->device_id}/nautobot/rma-update", ['Content-Type' => 'application/json', 'Accept' => 'application/json'], json_encode([
        'action' => 'approve',
        'member' => 2,
        'expected_old_serial' => 'DEF456',
        'expected_new_serial' => 'NEW222',
    ]), $admin);
    $m2PatchesRev = array_values(array_filter($writes, static fn (array $w): bool => $w['method'] === 'PATCH' && $w['path'] === "/api/dcim/devices/{$vcRevM2}/"));
    $m1PatchesRev = array_values(array_filter($writes, static fn (array $w): bool => $w['method'] === 'PATCH' && $w['path'] === "/api/dcim/devices/{$d1Uuid}/"));

    // Duplicate serial already belonging to another VC member (member 3 has GHI789 in Nautobot while absent from entPhysical) must be refused with 0 writes.
    $vcRevM3 = '77770003-1111-4111-8111-111111111111';
    $nbRevM3 = [
        'id' => $vcRevM3, 'name' => 'sw-alpha-3', 'serial' => 'GHI789',
        'virtual_chassis' => ['id' => $vcRevId, 'name' => 'vc-rev'], 'vc_position' => 3,
        'status' => ['name' => 'Active'], 'location' => ['id' => $d1LocUuid, 'name' => 'HQ'],
    ];
    $nbDeviceByIdOverrides[$vcRevM3] = $nbRevM3;
    $nbVcPeersOverride = [$nbRevM1, $nbRevM2, $nbRevM3];
    DB::table('entPhysical')->where('device_id', $d1->device_id)->where('entPhysicalIndex', 2)->update(['entPhysicalSerialNum' => 'GHI789']);
    $writes = [];
    $rDupVcSerial = $send('POST', "/device/{$d1->device_id}/nautobot/rma-update", ['Content-Type' => 'application/json', 'Accept' => 'application/json'], json_encode([
        'action' => 'approve',
        'member' => 2,
        'expected_old_serial' => 'DEF456',
        'expected_new_serial' => 'GHI789',
    ]), $admin);
    $dupBody = strtolower((string) $rDupVcSerial->getContent());
    $check(
        $rTabM2Swap->getStatusCode() === 200
        && str_contains($htmlM2Swap, 'id="nb-rma-member"')
        && ! str_contains($htmlM2Swap, 'Serial number changed (SN-A1')
        && $rApproveM2->getStatusCode() === 200
        && count($m2PatchesRev) === 1 && ($m2PatchesRev[0]['data']['serial'] ?? '') === 'NEW222'
        && count($m1PatchesRev) === 0
        && $rDupVcSerial->getStatusCode() >= 400
        && str_contains($dupBody, 'already belongs')
        && count($writes) === 0,
        'pr1-rev-1b: VC master moved + member 2 swapped targets and PATCHes only member 2, and refuses serial already owned by another VC member',
        "approveM2={$rApproveM2->getStatusCode()} m2P=".count($m2PatchesRev)." m1P=".count($m1PatchesRev)." dupStatus={$rDupVcSerial->getStatusCode()} dupBody={$dupBody} dupWrites=".count($writes)
    );

    // Review 1c: Missing expected_old_serial or expected_new_serial returns 422 and 0 writes (stack AND single device).
    DB::table('entPhysical')->where('device_id', $d1->device_id)->where('entPhysicalIndex', 2)->update(['entPhysicalSerialNum' => 'NEW222']);
    $writes = [];
    $rMissExpVc = $send('POST', "/device/{$d1->device_id}/nautobot/rma-update", ['Content-Type' => 'application/json', 'Accept' => 'application/json'], json_encode([
        'action' => 'approve',
        'member' => 2,
    ]), $admin);
    // Single device (not in VC).
    $nbDeviceByIdOverrides = [$d1Uuid => array_merge($nbDeviceA, ['serial' => 'SN-A1'])];
    $nbVcPeersOverride = null;
    DB::table('entPhysical')->where('device_id', $d1->device_id)->delete();
    DB::table('devices')->where('device_id', $d1->device_id)->update(['serial' => 'SN-SINGLE-NEW']);
    $rMissExpSingle = $send('POST', "/device/{$d1->device_id}/nautobot/rma-update", ['Content-Type' => 'application/json', 'Accept' => 'application/json'], json_encode([
        'action' => 'approve',
        'expected_old_serial' => 'SN-A1',
    ]), $admin);
    $check(
        $rMissExpVc->getStatusCode() === 422
        && $rMissExpSingle->getStatusCode() === 422
        && count($writes) === 0,
        'pr1-rev-1c: approve without expected_old_serial/expected_new_serial returns 422 and 0 writes for stack and single device',
        "vc={$rMissExpVc->getStatusCode()} single={$rMissExpSingle->getStatusCode()} writes=".count($writes)
    );

    // Review 1d: Single device replacement with expected serials still works cleanly.
    $writes = [];
    $rSingleOk = $send('POST', "/device/{$d1->device_id}/nautobot/rma-update", ['Content-Type' => 'application/json', 'Accept' => 'application/json'], json_encode([
        'action' => 'approve',
        'expected_old_serial' => 'SN-A1',
        'expected_new_serial' => 'SN-SINGLE-NEW',
        'rma_number' => 'RMA-SINGLE-1',
    ]), $admin);
    $singlePatches = array_values(array_filter($writes, static fn (array $w): bool => $w['method'] === 'PATCH' && $w['path'] === "/api/dcim/devices/{$d1Uuid}/"));
    $check(
        $rSingleOk->getStatusCode() === 200
        && count($singlePatches) === 1
        && ($singlePatches[0]['data']['serial'] ?? '') === 'SN-SINGLE-NEW',
        'pr1-rev-1d: single non-VC device replacement with expected serials still updates serial cleanly',
        "status={$rSingleOk->getStatusCode()} patches=".json_encode($singlePatches)
    );
    DB::table('devices')->where('device_id', $d1->device_id)->update(['serial' => 'SN-A1']);

    // Review 2: Audit log must not store local_config_context_data values or extended secret custom fields.
    $nbDeviceByIdOverrides[$d1Uuid] = array_merge($nbDeviceA, [
        'custom_fields' => ['snmp_community' => 'BeforeComm1', 'ike_psk' => 'BeforePsk1'],
        'local_config_context_data' => ['snmp' => ['community' => 'S3cretComm', 'psk' => 'K1'], 'ntp' => ['10.0.0.1'], 'old_only' => 'v1'],
    ]);
    @unlink($auditFile18);
    $rRev2Fields = $send('PATCH', "/device/{$d1->device_id}/nautobot/fields", ['Content-Type' => 'application/json', 'Accept' => 'application/json'], json_encode([
        'custom_fields' => ['snmp_community' => 'AfterComm2', 'ike_psk' => 'AfterPsk2'],
        'local_config_context_data' => '{"snmp":{"community":"S3cretNew","psk":"K2"},"ntp":["10.0.0.1"],"added_sec":{"passphrase":"DontLogMe"}}',
    ]), $admin);
    $rawAuditRev2 = is_file($auditFile18) ? (string) file_get_contents($auditFile18) : '';
    $rev2Secrets = ['S3cretComm', 'K1', 'S3cretNew', 'K2', 'DontLogMe', 'BeforeComm1', 'AfterComm2', 'BeforePsk1', 'AfterPsk2', '10.0.0.1'];
    $rev2Leaked = array_values(array_filter($rev2Secrets, static fn (string $s): bool => str_contains($rawAuditRev2, $s)));
    $rev2Entry = json_decode(trim($rawAuditRev2), true);
    $check(
        $rRev2Fields->getStatusCode() === 200
        && $rawAuditRev2 !== ''
        && $rev2Leaked === []
        && ($rev2Entry['before']['custom_fields']['snmp_community'] ?? '') === '[hidden]'
        && ($rev2Entry['after']['custom_fields']['ike_psk'] ?? '') === '[hidden]'
        && ($rev2Entry['after']['local_config_context_data']['added'] ?? null) === ['added_sec']
        && ($rev2Entry['after']['local_config_context_data']['removed'] ?? null) === ['old_only']
        && ($rev2Entry['after']['local_config_context_data']['changed'] ?? null) === ['snmp'],
        'pr1-rev-2: updateFields audit line leaks zero secrets for before/after and logs only top-level diff keys for local_config_context_data',
        'status='.$rRev2Fields->getStatusCode().' leaked='.json_encode($rev2Leaked).' line='.trim($rawAuditRev2)
    );
    SettingsStore::clearDeviceBinding($d1->device_id);
    $nbDeviceByIdOverrides = [];

    // Review 3: device_map wins over a name match through sync-status and sync-maintenance.
    $mapWinDev = $makePr1Dev('map-sw.example.com', 'map-sw.example.com', 'SN-MW', 0);
    $setPluginSettings([
        'device_map' => json_encode(['map-sw.example.com' => 'core-official']),
        'webhook_secret_encrypted' => Crypt::encryptString('wh-secret-pr1'),
    ]);
    $nbExtraDevices = [
        ['id' => '88880001-1111-4111-8111-111111111111', 'name' => 'core-official', 'status' => ['name' => 'Maintenance'], 'location' => ['id' => $d1LocUuid, 'name' => 'HQ']],
        ['id' => '88880002-1111-4111-8111-111111111111', 'name' => 'map-sw.example.com', 'status' => ['name' => 'Active'], 'location' => ['id' => 'loc-2', 'name' => 'DC2']],
    ];
    DB::table('nautobot_suppression_state')->delete();
    DB::table('alert_schedulables')->delete();
    DB::table('alert_schedule')->delete();
    Artisan::call('nautobot:sync-status');
    Artisan::call('nautobot:sync-maintenance', ['--hours' => 4]);
    $mapWinMuted = (int) Device::query()->find($mapWinDev->device_id)->disable_notify;
    $mapWinSched = \App\Models\AlertSchedule::query()->where('title', '[Nautobot Auto] '.$mapWinDev->hostname)->exists();
    $check(
        $mapWinMuted === 1 && $mapWinSched === true,
        'pr1-rev-3: device_map record wins over same-device hostname match in sync-status and sync-maintenance',
        "muted={$mapWinMuted} sched=".var_export($mapWinSched, true)
    );

    // Review 4: Zero devices from Nautobot aborts sync-maintenance (even with --force) and keeps 5 active windows;
    // with 1 non-maintenance device returned, finished windows end as normal.
    DB::table('nautobot_suppression_state')->delete();
    DB::table('alert_schedulables')->delete();
    DB::table('alert_schedule')->delete();
    $zeroWinDevs = [];
    $zeroFutureEnd = gmdate('Y-m-d\TH:i:s\Z', time() + 7200);
    for ($z = 1; $z <= 5; $z++) {
        $zd = $makePr1Dev("zero-win-{$z}.example.com", "zero-win-{$z}", "SN-Z{$z}", 0);
        $zeroWinDevs[] = $zd;
        $zs = new \App\Models\AlertSchedule();
        $zs->title = '[Nautobot Auto] '.$zd->hostname;
        $zs->notes = 'Active window';
        $zs->recurring = 0;
        $zs->start = gmdate('Y-m-d\TH:i:s\Z', time() - 300);
        $zs->end = $zeroFutureEnd;
        $zs->save();
        SuppressionStateStore::recordMute($zd->device_id, SuppressionStateStore::REASON_MAINTENANCE, false, [
            'schedule_title' => $zs->title,
            'end' => $zeroFutureEnd,
        ]);
    }
    $nbZeroDevices = true;
    $exitZeroNoForce = Artisan::call('nautobot:sync-maintenance', ['--expire-finished' => true]);
    $outZeroNoForce = Artisan::output();
    $exitZeroForce = Artisan::call('nautobot:sync-maintenance', ['--expire-finished' => true, '--force' => true]);
    $outZeroForce = Artisan::output();
    $nowCheckSql = gmdate('Y-m-d H:i:s');
    $stillActiveAfterZero = \App\Models\AlertSchedule::query()
        ->where('title', 'LIKE', '[Nautobot Auto] zero-win-%')
        ->where('end', '>', $nowCheckSql)
        ->count();
    $stillTrackedAfterZero = count(SuppressionStateStore::deviceIdsWithReason(SuppressionStateStore::REASON_MAINTENANCE));

    // Now return 1 non-maintenance device -> finished windows must end normally.
    $nbZeroDevices = false;
    $nbExtraDevices = [];
    $nbOmitDevices = ['sw-beta'];
    $nbStatusOverrides = ['sw-alpha' => 'Active'];
    $exitOneNonMaint = Artisan::call('nautobot:sync-maintenance', ['--expire-finished' => true]);
    $activeAfterNormal = \App\Models\AlertSchedule::query()
        ->where('title', 'LIKE', '[Nautobot Auto] zero-win-%')
        ->where('end', '>', gmdate('Y-m-d H:i:s'))
        ->count();
    $nbOmitDevices = [];
    $check(
        $exitZeroNoForce !== 0
        && str_contains($outZeroNoForce, 'Nautobot returned no devices. Check the token permissions. Nothing was changed.')
        && $exitZeroForce !== 0
        && str_contains($outZeroForce, 'Nautobot returned no devices. Check the token permissions. Nothing was changed.')
        && $stillActiveAfterZero === 5
        && $stillTrackedAfterZero === 5
        && $exitOneNonMaint === 0
        && $activeAfterNormal === 0,
        'pr1-rev-4: sync-maintenance aborts on 0 Nautobot devices (even with --force) preserving 5 active windows, and ends them when non-maintenance devices exist',
        "exit0={$exitZeroNoForce} exitForce={$exitZeroForce} activeAfter0={$stillActiveAfterZero} trackedAfter0={$stillTrackedAfterZero} exit1={$exitOneNonMaint} activeAfter1={$activeAfterNormal} out0=".trim($outZeroNoForce)
    );

    // Review webhook note: ambiguous webhook name clears cache for EVERY id in candidate_ids.
    Cache::put('nautobot.device.'.$multiP1->device_id, ['cached' => 1], 120);
    Cache::put('nautobot.device.'.$multiP2->device_id, ['cached' => 2], 120);
    $whBodyAmbClear = json_encode(['event' => 'updated', 'model' => 'device', 'data' => ['id' => '33330009-1111-4111-8111-111111111111', 'name' => 'multi-pfx']]);
    $rWhAmbClear = $send('POST', '/plugin/nautobot/webhook', ['Content-Type' => 'application/json', 'X-Hook-Signature' => hash_hmac('sha512', (string) $whBodyAmbClear, 'wh-secret-pr1')], (string) $whBodyAmbClear);
    $whAmbClearIds = (array) (json_decode((string) $rWhAmbClear->getContent(), true)['invalidated_device_ids'] ?? []);
    $check(
        $rWhAmbClear->getStatusCode() === 200
        && in_array((int) $multiP1->device_id, $whAmbClearIds, true)
        && in_array((int) $multiP2->device_id, $whAmbClearIds, true)
        && Cache::get('nautobot.device.'.$multiP1->device_id) === null
        && Cache::get('nautobot.device.'.$multiP2->device_id) === null,
        'pr1-rev-wh: webhook clears device cache for every candidate_id on ambiguous name match',
        'status='.$rWhAmbClear->getStatusCode().' ids='.json_encode($whAmbClearIds)
    );

    // =================================================================
    // PR 2a: Wrong Nautobot requests and false results (2.1, 2.2, 2.3, zero-device guard)
    // =================================================================
    echo "\n=== PR 2a: Wrong Nautobot requests and false results ===\n";

    // Zero-device guard on sync-status and sync-locations (before any cleanup, even with --force).
    DB::table('nautobot_suppression_state')->delete();
    DB::table('nautobot_suppression_state')->insert([
        'device_id' => 987654,
        'manual_preexisting' => 0,
        'reasons_json' => json_encode(['nautobot_status' => ['since' => '2026-12-01T00:00:00Z', 'status' => 'Planned', 'owned_by_status' => true]]),
        'updated_at' => gmdate('Y-m-d H:i:s'),
    ]);
    $nbZeroDevices = true;
    $exitStatZero = Artisan::call('nautobot:sync-status');
    $outStatZero = Artisan::output();
    $exitStatZeroForce = Artisan::call('nautobot:sync-status', ['--force' => true]);
    $outStatZeroForce = Artisan::output();
    $orphanStillThere = DB::table('nautobot_suppression_state')->where('device_id', 987654)->exists();
    $exitLocZero = Artisan::call('nautobot:sync-locations');
    $outLocZero = Artisan::output();
    $exitLocZeroForce = Artisan::call('nautobot:sync-locations', ['--force' => true]);
    $outLocZeroForce = Artisan::output();
    $nbZeroDevices = false;
    DB::table('nautobot_suppression_state')->delete();
    $zeroMsg = 'Nautobot returned no devices. Check the token permissions. Nothing was changed.';
    $check(
        $exitStatZero !== 0 && str_contains($outStatZero, $zeroMsg)
        && $exitStatZeroForce !== 0 && str_contains($outStatZeroForce, $zeroMsg)
        && $orphanStillThere === true
        && $exitLocZero !== 0 && str_contains($outLocZero, $zeroMsg)
        && $exitLocZeroForce !== 0 && str_contains($outLocZeroForce, $zeroMsg),
        'pr2a-zero-guard: sync-status and sync-locations abort on 0 Nautobot devices before any cleanup (even with --force)',
        "stat={$exitStatZero}/{$exitStatZeroForce} orphan=".var_export($orphanStillThere, true)." loc={$exitLocZero}/{$exitLocZeroForce} outStat=".trim($outStatZero).' outLoc='.trim($outLocZero)
    );

    // 2.1 + 2.2 + 2.3: Strict Nautobot 3 mock (404 on old circuit-maintenance URL, 400 on unknown filters,
    // M2M fields omitted unless exclude_m2m=false, dcim.rack photos, resilient multi-scope fetch).
    $pr2aRequests = [];
    $pr2aOldMaintHits = 0;
    $pr2aBadFilterHits = 0;
    $pr2aClient = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient('https://nb3-strict.test', 'tok-pr2a', true, 5, 3);
    $pr2aClient->setAdapter(new \LibreNMS\Plugins\Nautobot\Adapters\NautobotV3Adapter());

    $cmM1Id = 'cm-0001';
    $cmM2Id = 'cm-0002';
    $cmPastId = 'cm-0003';
    $cmCancelId = 'cm-0004';
    $cmDoneId = 'cm-0005';
    $circ1Id = 'circ-0001';
    $futureStart = gmdate('Y-m-d\TH:i:s\Z', time() + 3600);
    $futureEnd1 = gmdate('Y-m-d\TH:i:s\Z', time() + 7200);
    $futureStart2 = gmdate('Y-m-d\TH:i:s\Z', time() + 86400);
    $futureEnd2 = gmdate('Y-m-d\TH:i:s\Z', time() + 90000);
    $pastStart = gmdate('Y-m-d\TH:i:s\Z', time() - 86400);
    $pastEnd = gmdate('Y-m-d\TH:i:s\Z', time() - 3600);
    $allMaintRows = [
        ['id' => $cmM1Id, 'name' => 'MAINT-ACTIVE-1', 'status' => 'CONFIRMED', 'start_time' => $futureStart, 'end_time' => $futureEnd1, 'description' => 'Active 1'],
        ['id' => $cmM2Id, 'name' => 'MAINT-UPCOMING-2', 'status' => 'IN-PROCESS', 'start_time' => $futureStart2, 'end_time' => $futureEnd2, 'description' => 'Active 2'],
        ['id' => $cmPastId, 'name' => 'MAINT-PAST', 'status' => 'CONFIRMED', 'start_time' => $pastStart, 'end_time' => $pastEnd, 'description' => 'Past'],
        ['id' => $cmCancelId, 'name' => 'MAINT-CANCELLED', 'status' => 'CANCELLED', 'start_time' => $futureStart, 'end_time' => $futureEnd1, 'description' => 'Cancelled'],
        ['id' => $cmDoneId, 'name' => 'MAINT-COMPLETED', 'status' => 'COMPLETED', 'start_time' => $futureStart, 'end_time' => $futureEnd1, 'description' => 'Completed'],
    ];
    $allImpactRows = array_map(static fn (array $m): array => [
        'id' => 'imp-'.$m['id'],
        'maintenance' => $m,
        'circuit' => ['id' => $circ1Id, 'cid' => 'ISP-CIRC-1'],
        'impact' => 'OUTAGE',
    ], $allMaintRows);

    $pr2aMock = static function (ClientRequest $req) use (&$pr2aRequests, &$pr2aOldMaintHits, &$pr2aBadFilterHits, $allMaintRows, $allImpactRows, $circ1Id, $d1Uuid, $d1RackUuid, $d1LocUuid, $nbDeviceA): mixed {
        $url = $req->url();
        $host = (string) (parse_url($url, PHP_URL_HOST) ?? '');
        if ($host !== 'nb3-strict.test' && $host !== 'nb2-strict.test') {
            return null;
        }
        $path = (string) (parse_url($url, PHP_URL_PATH) ?? '');
        parse_str((string) (parse_url($url, PHP_URL_QUERY) ?? ''), $qs);
        $isV3 = $host === 'nb3-strict.test';
        $hasExcludeM2mFalse = ($qs['exclude_m2m'] ?? '') === 'false';
        $pr2aRequests[] = ['host' => $host, 'path' => $path, 'qs' => $qs];

        if ($path === '/api/status/') {
            return Http::response(['nautobot-version' => $isV3 ? '3.2.11' : '2.4.5', 'nautobot-apps' => []], 200);
        }
        if ($path === '/api/plugins/circuit-maintenance/circuit-maintenance/') {
            $pr2aOldMaintHits++;

            return Http::response(['detail' => 'Not found.'], 404);
        }
        if ($path === '/api/plugins/circuit-maintenance/maintenance/') {
            return Http::response(['count' => count($allMaintRows), 'next' => null, 'results' => $allMaintRows], 200);
        }
        if ($path === '/api/plugins/circuit-maintenance/circuitimpact/') {
            return Http::response(['count' => count($allImpactRows), 'next' => null, 'results' => $allImpactRows], 200);
        }
        if ($path === '/api/extras/contact-associations/') {
            if (array_key_exists('content_type', $qs)) {
                $pr2aBadFilterHits++;

                return Http::response(['content_type' => ['Unknown filter field.']], 400);
            }
            if (($qs['associated_object_type'] ?? '') === 'dcim.device') {
                return Http::response(['detail' => 'simulated device contact error'], 500);
            }

            return Http::response(['count' => 1, 'next' => null, 'results' => [[
                'id' => 'ca-loc-1',
                'associated_object_id' => $d1LocUuid,
                'contact' => ['name' => 'Site Owner RO', 'email' => 'owner@example.com', 'phone' => '123'],
                'role' => ['name' => 'Site Responsible'],
            ]]], 200);
        }
        if ($path === '/api/extras/image-attachments/') {
            $ct = (string) ($qs['content_type'] ?? '');
            if ($ct === 'dcim.device') {
                return Http::response(['detail' => 'simulated device photo error'], 500);
            }
            if ($ct === 'dcim.rack') {
                return Http::response(['count' => 1, 'next' => null, 'results' => [[
                    'id' => 'img-rack-1', 'name' => 'Rack Front', 'image' => "https://{$host}/media/image-attachments/rack.png",
                ]]], 200);
            }
            if ($ct === 'dcim.location') {
                return Http::response(['count' => 1, 'next' => null, 'results' => [[
                    'id' => 'img-loc-1', 'name' => 'Site Room', 'image' => "https://{$host}/media/image-attachments/loc.png",
                ]]], 200);
            }

            return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
        }
        if ($path === '/api/dcim/devices/') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [$nbDeviceA]], 200);
        }
        if ($path === '/api/dcim/locations/') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => $d1LocUuid, 'name' => 'HQ', 'display' => 'HQ']]], 200);
        }
        if ($path === '/api/dcim/interfaces/') {
            $iface = [
                'id' => 'if-circ-1',
                'name' => '1/1/1',
                'cable' => [
                    'id' => 'cab-c1',
                    'termination_a_type' => 'dcim.interface',
                    'termination_a_id' => 'if-circ-1',
                    'termination_b_type' => 'circuits.circuittermination',
                    'termination_b_id' => 'ct-1',
                ],
            ];
            if (! $isV3 || $hasExcludeM2mFalse) {
                $iface['tagged_vlans'] = [['vid' => 100]];
            }

            return Http::response(['count' => 1, 'next' => null, 'results' => [$iface]], 200);
        }
        if ($path === '/api/circuits/circuits/') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => $circ1Id, 'cid' => 'ISP-CIRC-1', 'status' => ['name' => 'Active'], 'provider' => ['name' => 'ISP1'], 'circuit_type' => ['name' => 'DIA'], 'commit_rate' => 1000000]]], 200);
        }
        if ($path === "/api/circuits/circuits/{$circ1Id}/") {
            return Http::response(['id' => $circ1Id, 'cid' => 'ISP-CIRC-1', 'status' => ['name' => 'Active'], 'provider' => ['name' => 'ISP1'], 'circuit_type' => ['name' => 'DIA'], 'commit_rate' => 1000000], 200);
        }
        if ($path === '/api/circuits/circuit-terminations/') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => 'ct-1', 'term_side' => 'A', 'circuit' => ['id' => $circ1Id], 'location' => ['id' => $d1LocUuid, 'name' => 'HQ']]]], 200);
        }
        if ($path === '/api/circuits/circuit-terminations/ct-1/') {
            return Http::response(['id' => 'ct-1', 'term_side' => 'A', 'circuit' => ['id' => $circ1Id, 'cid' => 'ISP-CIRC-1']], 200);
        }
        if ($path === '/api/plugins/nautobot-device-lifecycle-mgmt/cve/') {
            $row = ['id' => 'cve-1', 'name' => 'CVE-2026-9999', 'cvss' => 7.5];
            if (! $isV3 || $hasExcludeM2mFalse) {
                $row['affected_softwares'] = [['id' => 'sv-1', 'version' => '8.10.93.R03']];
            }

            return Http::response(['count' => 1, 'next' => null, 'results' => [$row]], 200);
        }
        if ($path === '/api/plugins/nautobot-device-lifecycle-mgmt/validated-software/') {
            $row = ['id' => 'vs-1', 'preferred' => true, 'software' => ['id' => 'sv-1', 'version' => '8.10.93.R03', 'platform' => ['name' => 'AOS8']]];
            if (! $isV3 || $hasExcludeM2mFalse) {
                $row['device_types'] = [['id' => 'dt-1']];
            }

            return Http::response(['count' => 1, 'next' => null, 'results' => [$row]], 200);
        }
        if ($path === '/api/plugins/nautobot-device-lifecycle-mgmt/contract/') {
            $row = ['id' => 'ctr-1', 'name' => 'Contract 1'];
            if (! $isV3 || $hasExcludeM2mFalse) {
                $row['devices'] = [['id' => $d1Uuid]];
            }

            return Http::response(['count' => 1, 'next' => null, 'results' => [$row]], 200);
        }

        return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
    };

    // Temporarily prepend strict PR 2a handler via global Http::fake fallback? In Laravel Http::fake(),
    // invoke service methods using a custom client subclass so existing Http::fake stub stays clean!
    $strictSvcFactory = static function (string $host, \LibreNMS\Plugins\Nautobot\Adapters\NautobotAdapterInterface $adapter) use ($pr2aMock): \LibreNMS\Plugins\Nautobot\Services\NautobotDataService {
        $c = new class("https://{$host}", 'tok-pr2a', $pr2aMock) extends \LibreNMS\Plugins\Nautobot\Services\NautobotClient {
            /** @var \Closure */
            private \Closure $handler;
            public function __construct(string $baseUrl, string $token, \Closure $handler) {
                parent::__construct($baseUrl, $token, true, 5, 3);
                $this->handler = $handler;
            }
            public function get(string $path, array $query = []): array {
                $qs = $query !== [] ? '?'.http_build_query($query) : '';
                $psr = new \GuzzleHttp\Psr7\Request('GET', $this->baseUrl().'/'.ltrim($path, '/').$qs);
                $resp = ($this->handler)(new ClientRequest($psr));
                if ($resp === null) {
                    return ['ok' => false, 'status' => 404, 'data' => null, 'error' => 'unmocked'];
                }
                if ($resp instanceof \GuzzleHttp\Promise\PromiseInterface) {
                    $psrResp = $resp->wait();
                    $resp = new \Illuminate\Http\Client\Response($psrResp);
                }
                return ['ok' => $resp->ok(), 'status' => $resp->status(), 'data' => $resp->json(), 'error' => $resp->ok() ? null : 'HTTP '.$resp->status()];
            }
        };
        $c->setAdapter($adapter);

        return new \LibreNMS\Plugins\Nautobot\Services\NautobotDataService($c, new \LibreNMS\Plugins\Nautobot\Services\DeviceMatcher($c));
    };

    $svcV3 = $strictSvcFactory('nb3-strict.test', new \LibreNMS\Plugins\Nautobot\Adapters\NautobotV3Adapter());
    $rmFetchCirc = new ReflectionMethod(\LibreNMS\Plugins\Nautobot\Services\NautobotDataService::class, 'fetchCircuits');
    $rmFetchCirc->setAccessible(true);
    $rmFetchImg = new ReflectionMethod(\LibreNMS\Plugins\Nautobot\Services\NautobotDataService::class, 'fetchImages');
    $rmFetchImg->setAccessible(true);
    $rmFetchCon = new ReflectionMethod(\LibreNMS\Plugins\Nautobot\Services\NautobotDataService::class, 'fetchContacts');
    $rmFetchCon->setAccessible(true);
    $rmFleet = new ReflectionMethod(\LibreNMS\Plugins\Nautobot\Services\NautobotDataService::class, 'loadFleetUncached');
    $rmFleet->setAccessible(true);
    $rmLife = new ReflectionMethod(\LibreNMS\Plugins\Nautobot\Services\NautobotDataService::class, 'fetchLifecycle');
    $rmLife->setAccessible(true);

    $circV3 = $rmFetchCirc->invoke($svcV3, $d1Uuid, 'https://nb3-strict.test');
    $maintNamesV3 = array_map(static fn (array $m): string => (string) ($m['name'] ?? ''), $circV3['maintenances'] ?? []);
    $imgV3 = $rmFetchImg->invoke($svcV3, ['id' => $d1Uuid, 'rack_id' => $d1RackUuid, 'location_id' => $d1LocUuid]);
    $imgScopesV3 = array_map(static fn (array $i): string => (string) ($i['scope'] ?? ''), $imgV3);
    $conV3 = $rmFetchCon->invoke($svcV3, ['id' => $d1Uuid, 'location_id' => $d1LocUuid, 'tenant_id' => '']);
    $lifeV3 = $rmLife->invoke($svcV3, ['id' => $d1Uuid, 'device_type_id' => 'dt-1', 'software_version_id' => 'sv-1'], 'https://nb3-strict.test');
    $fleetV3 = $rmFleet->invoke($svcV3);

    $v3DevicesHadM2m = false;
    $v3CveHadM2m = false;
    $v3VsHadM2m = false;
    $v3ContractHadM2m = false;
    $v3IfHadM2m = false;
    foreach ($pr2aRequests as $r) {
        if ($r['host'] !== 'nb3-strict.test') { continue; }
        if ($r['path'] === '/api/dcim/devices/' && array_key_exists('exclude_m2m', $r['qs'])) { $v3DevicesHadM2m = true; }
        if ($r['path'] === '/api/plugins/nautobot-device-lifecycle-mgmt/cve/' && ($r['qs']['exclude_m2m'] ?? '') === 'false') { $v3CveHadM2m = true; }
        if ($r['path'] === '/api/plugins/nautobot-device-lifecycle-mgmt/validated-software/' && ($r['qs']['exclude_m2m'] ?? '') === 'false') { $v3VsHadM2m = true; }
        if ($r['path'] === '/api/plugins/nautobot-device-lifecycle-mgmt/contract/' && ($r['qs']['exclude_m2m'] ?? '') === 'false') { $v3ContractHadM2m = true; }
        if ($r['path'] === '/api/dcim/interfaces/' && ($r['qs']['exclude_m2m'] ?? '') === 'false') { $v3IfHadM2m = true; }
    }

    $fleetMaintStr = (string) ($fleetV3['circuitHealth'][0]['maintenance'] ?? '');
    $fleetSiteResp = (string) ($fleetV3['audit']['siteScores'][0]['responsible'] ?? '');

    $check(
        $pr2aOldMaintHits === 0
        && in_array('MAINT-ACTIVE-1', $maintNamesV3, true)
        && in_array('MAINT-UPCOMING-2', $maintNamesV3, true)
        && ! in_array('MAINT-PAST', $maintNamesV3, true)
        && ! in_array('MAINT-CANCELLED', $maintNamesV3, true)
        && ! in_array('MAINT-COMPLETED', $maintNamesV3, true)
        && str_contains($fleetMaintStr, 'MAINT-ACTIVE-1')
        && str_contains($fleetMaintStr, 'MAINT-UPCOMING-2'),
        'pr2a-2.1: circuit maintenance uses /maintenance/ + /circuitimpact/, never old URL (404), keeps all current/future and drops past/cancelled/completed',
        "oldHits={$pr2aOldMaintHits} maintNames=".json_encode($maintNamesV3)." fleetMaint={$fleetMaintStr}"
    );
    $check(
        $v3DevicesHadM2m === false
        && $v3CveHadM2m === true
        && $v3VsHadM2m === true
        && $v3ContractHadM2m === true
        && $v3IfHadM2m === true,
        'pr2a-2.2-v3: Nautobot 3 requests add exclude_m2m=false only on cve, validated-software, contract, and interfaces (never dcim/devices)',
        "dev={$v3DevicesHadM2m} cve={$v3CveHadM2m} vs={$v3VsHadM2m} ctr={$v3ContractHadM2m} if={$v3IfHadM2m}"
    );
    $check(
        $pr2aBadFilterHits === 0
        && $fleetSiteResp === 'Site Owner RO'
        && in_array('Rack', $imgScopesV3, true)
        && in_array('Location', $imgScopesV3, true)
        && count($conV3) === 1,
        'pr2a-2.3: site contacts use associated_object_type (no HTTP 400), fetchImages requests dcim.rack, and failed device scope does not stop remaining scopes',
        "badFilters={$pr2aBadFilterHits} siteResp={$fleetSiteResp} imgScopes=".json_encode($imgScopesV3).' contacts='.count($conV3)
    );

    // Nautobot 2.x must NEVER send exclude_m2m on any request.
    $pr2aRequests = [];
    $svcV2 = $strictSvcFactory('nb2-strict.test', new \LibreNMS\Plugins\Nautobot\Adapters\NautobotV2Adapter());
    $rmFetchCirc->invoke($svcV2, $d1Uuid, 'https://nb2-strict.test');
    $rmLife->invoke($svcV2, ['id' => $d1Uuid, 'device_type_id' => 'dt-1', 'software_version_id' => 'sv-1'], 'https://nb2-strict.test');
    $rmFleet->invoke($svcV2);
    $v2ExcludeHits = array_values(array_filter($pr2aRequests, static fn (array $r): bool => $r['host'] === 'nb2-strict.test' && array_key_exists('exclude_m2m', $r['qs'])));
    $check(
        $v2ExcludeHits === [],
        'pr2a-2.2-v2: Nautobot 2.x requests never contain exclude_m2m',
        'hits='.json_encode($v2ExcludeHits)
    );

    // ------------------------------------------------------------------
    // PR #7 review fixes integration tests
    // ------------------------------------------------------------------
    // Helper factory matching $strictSvcFactory so Laravel's earlier Http::fake() wildcard cannot shadow these routes.
    $makeMockSvc = static function (string $host, \Closure $handler): \LibreNMS\Plugins\Nautobot\Services\NautobotDataService {
        $c = new class("https://{$host}", 'tok-pr7rev', $handler) extends \LibreNMS\Plugins\Nautobot\Services\NautobotClient {
            /** @var \Closure */
            private \Closure $handler;

            public function __construct(string $url, string $tok, \Closure $handler)
            {
                parent::__construct($url, $tok, true, 5, 3);
                $this->handler = $handler;
            }

            public function get(string $path, array $query = []): array
            {
                $qs = $query !== [] ? '?'.http_build_query($query) : '';
                $psr = new \GuzzleHttp\Psr7\Request('GET', $this->baseUrl().'/'.ltrim($path, '/').$qs);
                $resp = ($this->handler)(new ClientRequest($psr));
                if ($resp instanceof \GuzzleHttp\Promise\PromiseInterface) {
                    $resp = new \Illuminate\Http\Client\Response($resp->wait());
                }

                return [
                    'ok' => $resp->ok(),
                    'status' => $resp->status(),
                    'data' => $resp->json(),
                    'error' => $resp->ok() ? null : 'Nautobot HTTP '.$resp->status(),
                ];
            }
        };
        $c->setAdapter(new \LibreNMS\Plugins\Nautobot\Adapters\NautobotV3Adapter());

        return new \LibreNMS\Plugins\Nautobot\Services\NautobotDataService($c, new \LibreNMS\Plugins\Nautobot\Services\DeviceMatcher($c));
    };

    // Item 5a: circuitimpact 404 stops after the first request (not once per circuit).
    $ci404Hits = 0;
    $svcCi404 = $makeMockSvc('nb-ci404.test', static function (\Illuminate\Http\Client\Request $req) use (&$ci404Hits) {
        $path = parse_url($req->url(), PHP_URL_PATH) ?: '';
        if ($path === '/api/dcim/interfaces/') {
            return Http::response(['count' => 2, 'next' => null, 'results' => [
                ['id' => 'i1', 'name' => 'Gi0/1', 'cable' => ['id' => 'c1', 'termination_a_type' => 'dcim.interface', 'termination_a_id' => 'i1', 'termination_b_type' => 'circuits.circuittermination', 'termination_b_id' => 'ct1']],
                ['id' => 'i2', 'name' => 'Gi0/2', 'cable' => ['id' => 'c2', 'termination_a_type' => 'dcim.interface', 'termination_a_id' => 'i2', 'termination_b_type' => 'circuits.circuittermination', 'termination_b_id' => 'ct2']],
            ]], 200);
        }
        if ($path === '/api/circuits/circuit-terminations/ct1/') {
            return Http::response(['id' => 'ct1', 'term_side' => 'A', 'circuit' => ['id' => 'cir1', 'cid' => 'C-1', 'provider' => ['name' => 'ISP']]], 200);
        }
        if ($path === '/api/circuits/circuit-terminations/ct2/') {
            return Http::response(['id' => 'ct2', 'term_side' => 'A', 'circuit' => ['id' => 'cir2', 'cid' => 'C-2', 'provider' => ['name' => 'ISP']]], 200);
        }
        if ($path === '/api/circuits/circuits/cir1/') {
            return Http::response(['id' => 'cir1', 'cid' => 'C-1', 'provider' => ['name' => 'ISP']], 200);
        }
        if ($path === '/api/circuits/circuits/cir2/') {
            return Http::response(['id' => 'cir2', 'cid' => 'C-2', 'provider' => ['name' => 'ISP']], 200);
        }
        if ($path === '/api/plugins/circuit-maintenance/circuitimpact/') {
            $ci404Hits++;

            return Http::response(['detail' => 'Not found.'], 404);
        }

        return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
    });
    $ci404Res = $rmFetchCirc->invoke($svcCi404, $d1Uuid, 'https://nb-ci404.test');
    $check(
        $ci404Hits === 1 && ($ci404Res['maintenances_complete'] ?? true) === true,
        'pr7-rev-5a: fetchCircuits stops querying circuitimpact after first 404 (app not installed)',
        "hits={$ci404Hits} maintComplete=".json_encode($ci404Res['maintenances_complete'] ?? null)
    );

    // Item 5b: circuitimpact 500 marks maintenances_complete = false.
    $ci500Hits = 0;
    $svcCi500 = $makeMockSvc('nb-ci500.test', static function (\Illuminate\Http\Client\Request $req) use (&$ci500Hits) {
        $path = parse_url($req->url(), PHP_URL_PATH) ?: '';
        if ($path === '/api/dcim/interfaces/') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [
                ['id' => 'i1', 'name' => 'Gi0/1', 'cable' => ['id' => 'c1', 'termination_a_type' => 'dcim.interface', 'termination_a_id' => 'i1', 'termination_b_type' => 'circuits.circuittermination', 'termination_b_id' => 'ct1']],
            ]], 200);
        }
        if ($path === '/api/circuits/circuit-terminations/ct1/') {
            return Http::response(['id' => 'ct1', 'term_side' => 'A', 'circuit' => ['id' => 'cir1', 'cid' => 'C-1', 'provider' => ['name' => 'ISP']]], 200);
        }
        if ($path === '/api/circuits/circuits/cir1/') {
            return Http::response(['id' => 'cir1', 'cid' => 'C-1', 'provider' => ['name' => 'ISP']], 200);
        }
        if ($path === '/api/plugins/circuit-maintenance/circuitimpact/') {
            $ci500Hits++;

            return Http::response(['detail' => 'Server error'], 500);
        }

        return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
    });
    $ci500Res = $rmFetchCirc->invoke($svcCi500, $d1Uuid, 'https://nb-ci500.test');
    $check(
        $ci500Hits >= 1 && array_key_exists('maintenances_complete', $ci500Res) && $ci500Res['maintenances_complete'] === false,
        'pr7-rev-5b: fetchCircuits marks maintenances_complete=false when circuitimpact returns 500',
        "hits={$ci500Hits} maintComplete=".json_encode($ci500Res['maintenances_complete'] ?? null)
    );

    // Item 3 (view): security.blade.php must NOT say "No open CVE findings" when unknown > 0 or request failed/truncated,
    // must show "N CVEs could not be checked" and "N devices have no software version...", and "not linked" only once.
    $secHtmlUnknown = view('nautobot::overview.security', [
        'isAdmin' => true,
        'fleet' => [
            'connected' => true,
            'cvesAvailable' => true,
            'cvesTruncated' => false,
            'cveExposure' => [],
            'cveExposureTotal' => 0,
            'cveP0Count' => 0,
            'cveP1Count' => 0,
            'cveWithFixCount' => 0,
            'cveUnlinkedCount' => 2,
            'cveNotAffectingCount' => 3,
            'cveUnknownM2mCount' => 7,
            'cveDevicesWithoutSoftware' => 4,
            'firmwareCampaign' => [],
            'audit' => ['sparePlan' => []],
        ],
    ])->render();
    $unlinkedOccurrences = substr_count($secHtmlUnknown, 'not linked to a software version');
    $check(
        ! str_contains($secHtmlUnknown, 'No open CVE findings')
        && str_contains($secHtmlUnknown, '7 CVEs could not be checked')
        && str_contains($secHtmlUnknown, '4 devices have no software version in Nautobot, so their CVEs cannot be checked')
        && $unlinkedOccurrences === 1,
        'pr7-rev-3-view: security.blade.php suppresses green empty message when unknown>0, shows unknown/no-sw warnings, and prints unlinked once',
        "unlinkedCount={$unlinkedOccurrences} hasGreen=".(str_contains($secHtmlUnknown, 'No open CVE findings') ? 'yes' : 'no')
    );

    // Item 2 (view): overview calendar shows "Showing 25 of N" and "Could not load which circuits are affected".
    $manyMaints = [];
    for ($i = 1; $i <= 28; $i++) {
        $manyMaints[] = ['id' => "m-{$i}", 'name' => "MAINT-{$i}", 'status' => 'CONFIRMED', 'start_time' => '2027-06-'.sprintf('%02d', min(28, $i)).'T00:00:00Z', 'end_time' => '2027-06-'.sprintf('%02d', min(28, $i)).'T02:00:00Z', 'description' => 'test'];
    }
    $ovHtmlMaint = view('nautobot::overview.index', [
        'isAdmin' => true,
        'last24Hours' => ['available' => false, 'recorded' => false],
        'eolWindow' => 0,
        'filterLocation' => '',
        'filterRole' => '',
        'filterTag' => '',
        'fleet' => [
            'configured' => true,
            'connected' => true,
            'version' => '3.0.0',
            'baseUrl' => 'https://nb.test',
            'counts' => ['devices' => 1, 'circuits' => 1, 'gc_compliance_pct' => null, 'drift_devices' => 0, 'hw_notices' => 0, 'maintenances' => 28],
            'maintenances' => $manyMaints,
            'circuitImpactsAvailable' => false,
            'audit' => ['shadowDevices' => [], 'monitoringGaps' => [], 'driftDevices' => [], 'ambiguousDevices' => [], 'quality' => [], 'siteScores' => [], 'facets' => []],
            'firmwareCampaign' => [],
            'cveExposure' => [],
            'filterOptions' => ['locations' => [], 'roles' => [], 'tags' => []],
        ],
    ])->render();
    $check(
        str_contains($ovHtmlMaint, 'Showing 25 of 28')
        && str_contains($ovHtmlMaint, 'Could not load which circuits are affected'),
        'pr7-rev-2-view: overview maintenance calendar shows "Showing 25 of 28" and warns when circuit impacts failed',
        'hasShowing='.(str_contains($ovHtmlMaint, 'Showing 25 of 28') ? 'yes' : 'no').' hasImpWarn='.(str_contains($ovHtmlMaint, 'Could not load which circuits are affected') ? 'yes' : 'no')
    );

    // Item 4: sync-status still skips same-name devices even when they have unique serial numbers.
    $syncA = Device::create(['hostname' => 's7rev.a.example.com', 'sysName' => 's7rev', 'serial' => 'S7-SN1', 'os' => 'ios', 'status' => 1, 'status_reason' => '', 'disable_notify' => 0]);
    $syncB = Device::create(['hostname' => 's7rev.b.example.com', 'sysName' => 's7rev', 'serial' => 'S7-SN2', 'os' => 'ios', 'status' => 1, 'status_reason' => '', 'disable_notify' => 0]);
    $pr1CreatedDeviceIds[] = $syncA->device_id;
    $pr1CreatedDeviceIds[] = $syncB->device_id;
    $nbExtraDevices = [
        ['id' => '99990001-0000-4000-8000-000000000001', 'name' => 's7rev', 'serial' => 'S7-SN1', 'status' => ['name' => 'Maintenance'], 'location' => ['id' => $d1LocUuid, 'name' => 'Site A']],
        ['id' => '99990002-0000-4000-8000-000000000002', 'name' => 's7rev', 'serial' => 'S7-SN2', 'status' => ['name' => 'Maintenance'], 'location' => ['id' => $d1LocUuid, 'name' => 'Site B']],
    ];
    Artisan::call('nautobot:sync-status');
    $nbExtraDevices = [];
    $syncA->refresh();
    $syncB->refresh();
    $check(
        (int) $syncA->disable_notify === 0 && (int) $syncB->disable_notify === 0,
        'pr7-rev-4d: sync-status still skips same-name devices even when serials are unique',
        "a={$syncA->disable_notify} b={$syncB->disable_notify}"
    );

    // ------------------------------------------------------------------
    // PR #8 review fixes integration tests (real DB & real routes)
    // ------------------------------------------------------------------
    // 1. Toggle api_allow_config_text ON then OFF via settings route (hidden 0 sent on unticked checkbox).
    $setSaveReq = static function (array $extra) use ($send, $admin): \Symfony\Component\HttpFoundation\Response {
        $payload = array_merge([
            'url' => 'https://nautobot.test',
            'timeout' => 8,
            'cache_ttl' => 60,
            'verify_ssl' => '1',
        ], $extra);

        return $send('POST', '/plugin/nautobot/settings', ['Content-Type' => 'application/json'], (string) json_encode($payload), $admin);
    };
    $onResp = $setSaveReq(['api_allow_config_text' => '1', 'config_text_access' => 'admin']);
    $afterOn = \LibreNMS\Plugins\Nautobot\Services\SettingsStore::get('api_allow_config_text', false);
    // Simulate browser sending unticked checkbox (hidden input sends '0').
    $offResp = $setSaveReq(['api_allow_config_text' => '0', 'config_text_access' => 'admin']);
    $afterOff = \LibreNMS\Plugins\Nautobot\Services\SettingsStore::get('api_allow_config_text', true);
    $check(
        $afterOn === true && $afterOff === false,
        'pr8-rev-1-route: settings route toggles api_allow_config_text ON then OFF via hidden 0 field',
        'onStatus='.$onResp->getStatusCode().' onLoc='.$onResp->headers->get('Location', '').' on='.json_encode($afterOn).' off='.json_encode($afterOff)
    );

    // 2. Real exception route rejects unknown category with 422 and accepts valid category.
    $badExcResp = $send('POST', '/plugin/nautobot/exception', ['Content-Type' => 'application/json'], (string) json_encode([
        'target' => 'Site A',
        'category' => 'not_a_real_category_xyz',
        'reason' => 'Test bad cat',
    ]), $admin);
    $goodExcResp = $send('POST', '/plugin/nautobot/exception', ['Content-Type' => 'application/json'], (string) json_encode([
        'target' => 'sw-alpha',
        'category' => 'serial_missing_in_nautobot',
        'reason' => 'Legacy chassis without SN',
        'expires_at' => '2099-12-31',
    ]), $admin);
    $goodExcBody = json_decode((string) $goodExcResp->getContent(), true);
    $goodExcId = (string) ($goodExcBody['exception']['id'] ?? '');
    $check(
        $badExcResp->getStatusCode() === 422 && $goodExcResp->getStatusCode() === 200 && $goodExcId !== '',
        'pr8-rev-2-route: POST /plugin/nautobot/exception returns 422 for unknown category and 200 for valid category',
        "bad={$badExcResp->getStatusCode()} good={$goodExcResp->getStatusCode()}"
    );
    if ($goodExcId !== '') {
        $send('DELETE', '/plugin/nautobot/exception/'.$goodExcId, [], null, $admin);
    }

    // 3. Two exceptions saved back-to-back into nautobot_doc_exceptions are both kept.
    DB::table('nautobot_doc_exceptions')->delete();
    $e1 = \LibreNMS\Plugins\Nautobot\Services\DocumentationScoreStore::addException(['target' => 'sw-1', 'category' => 'serial_missing_in_nautobot', 'reason' => 'r1']);
    $e2 = \LibreNMS\Plugins\Nautobot\Services\DocumentationScoreStore::addException(['target' => 'sw-2', 'category' => 'rack_missing', 'reason' => 'r2']);
    $excRows = DB::table('nautobot_doc_exceptions')->whereIn('id', [$e1['id'], $e2['id']])->count();
    $check(
        $excRows === 2,
        'pr8-rev-8-exc-db: two exceptions saved into nautobot_doc_exceptions are both kept',
        "count={$excRows}"
    );
    DB::table('nautobot_doc_exceptions')->delete();

    // 4. Recording monthly score and daily compliance twice produces at most 1 row per month and 1 per day.
    DB::table('nautobot_doc_monthly')->delete();
    DB::table('nautobot_compliance_trends')->delete();
    \LibreNMS\Plugins\Nautobot\Services\DocumentationScoreStore::recordMonthlyProgress(70, '2027-01');
    \LibreNMS\Plugins\Nautobot\Services\DocumentationScoreStore::recordMonthlyProgress(75, '2027-01');
    \LibreNMS\Plugins\Nautobot\Services\ComplianceTrendStore::recordAndRead(80);
    \LibreNMS\Plugins\Nautobot\Services\ComplianceTrendStore::recordAndRead(85);
    $mCnt = DB::table('nautobot_doc_monthly')->where('month', '2027-01')->count();
    $tCnt = DB::table('nautobot_compliance_trends')->where('trend_date', gmdate('Y-m-d'))->count();
    $check(
        $mCnt === 1 && $tCnt === 1,
        'pr8-rev-8-dedup: double recording adds at most 1 row per month and 1 row per day',
        "monthly={$mCnt} daily={$tCnt}"
    );

    // 5. Config text redaction across admin, global_read, restricted, and Bearer token.
    $setSaveReq(['config_text_access' => 'admin', 'api_allow_config_text' => '0']);
    $check(
        \LibreNMS\Plugins\Nautobot\Services\SettingsStore::canViewConfigText($admin, false) === true
        && \LibreNMS\Plugins\Nautobot\Services\SettingsStore::canViewConfigText($globalRead, false) === false
        && \LibreNMS\Plugins\Nautobot\Services\SettingsStore::canViewConfigText($restricted, false) === false
        && \LibreNMS\Plugins\Nautobot\Services\SettingsStore::canViewConfigText(null, true) === false,
        'pr8-rev-1-roles: config_text_access=admin allows only admin (denies global-read, restricted, and Bearer token)',
        'checked 4 roles'
    );
    $setSaveReq(['config_text_access' => 'global_read', 'api_allow_config_text' => '0']);
    $check(
        \LibreNMS\Plugins\Nautobot\Services\SettingsStore::canViewConfigText($admin, false) === true
        && \LibreNMS\Plugins\Nautobot\Services\SettingsStore::canViewConfigText($globalRead, false) === true
        && \LibreNMS\Plugins\Nautobot\Services\SettingsStore::canViewConfigText($restricted, false) === false
        && \LibreNMS\Plugins\Nautobot\Services\SettingsStore::canViewConfigText(null, true) === false,
        'pr8-rev-1-global-read: config_text_access=global_read allows admin + global-read (denies restricted and Bearer token)',
        'checked 4 roles'
    );
    $setSaveReq(['config_text_access' => 'admin', 'api_allow_config_text' => '0']);

    // ------------------------------------------------------------------
    // PR #8 FINAL ROUND — Integration tests for points 1 to 9
    // ------------------------------------------------------------------
    // Point 1: Old legacy exception in DB ("Rack placement" / "Site A") hides rack_missing for Site A.
    DB::table('nautobot_doc_exceptions')->delete();
    DB::table('nautobot_doc_exceptions')->insert([
        'id' => 'exc-legacy-p1',
        'target' => 'Site A',
        'category' => 'Rack placement',
        'reason' => 'Old free-text exception',
        'owner' => 'admin',
        'expires_at' => '2099-12-31',
        'created_at' => '2026-12-01',
    ]);
    $p1Audit = \LibreNMS\Plugins\Nautobot\Services\NautobotDataService::buildFleetAudit(
        [
            ['id' => 'uuid-p1-a', 'name' => 'p1-sw1', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['id' => 'la', 'name' => 'Site A'], 'serial' => 'P1A', 'rack' => null],
            ['id' => 'uuid-p1-b', 'name' => 'p1-sw2', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['id' => 'la', 'name' => 'Site A'], 'serial' => 'P1B', 'rack' => ['id' => 'r1', 'name' => 'R1']],
        ],
        [],
        'https://nautobot.test'
    );
    $p1Sup = (int) ($p1Audit['reconciliationQueue']['suppressed_count'] ?? 0);
    $p1RackItems = array_values(array_filter(
        $p1Audit['reconciliationQueue']['items'] ?? [],
        static fn (array $it): bool => ($it['issue_type'] ?? '') === 'rack_missing'
    ));
    $p1RackScore = $p1Audit['quality']['rack_placement'] ?? null;
    $p1RackAcc = 0;
    foreach ($p1Audit['docAssessment']['categories'] ?? [] as $catRow) {
        if (($catRow['key'] ?? '') === 'rack_placement') {
            $p1RackAcc = (int) ($catRow['accepted_count'] ?? 0);
        }
    }
    $check(
        $p1Sup >= 1 && $p1RackItems === [],
        'pr8f-1: legacy DB exception ("Rack placement" / "Site A") hides rack_missing for Site A',
        "suppressed={$p1Sup} remainingRack=".count($p1RackItems)
    );
    // Point 8: 2 devices, one without rack and accepted -> rack_placement is 100%, "1 accepted".
    $check(
        $p1RackScore === 100 && $p1RackAcc === 1,
        'pr8f-8: accepted missing-rack device is excluded from rack_placement score (100%, 1 accepted)',
        "rackScore=".json_encode($p1RackScore)." accepted={$p1RackAcc}"
    );
    DB::table('nautobot_doc_exceptions')->delete();

    // Point 2: Accepted is NOT gone (3 snapshots -> accept -> 3 snapshots -> remove -> 2 snapshots).
    \LibreNMS\Plugins\Nautobot\Services\StateTableHelper::resetCache();
    DB::table('nautobot_issues')->delete();
    DB::table('nautobot_api_metrics')->whereIn('metric_key', ['issues_last_checked_at', 'issues_history_version'])->delete();
    $mkP2Fleet = static fn (bool $accepted): array => [
        'audit' => [
            'reconciliationQueue' => [
                'items' => $accepted ? [] : [['issue_key' => 'rack_missing:uuid-p2', 'issue_type' => 'rack_missing', 'device' => 'p2-sw', 'device_id' => null, 'url' => '']],
                'accepted_items' => $accepted ? [['issue_key' => 'rack_missing:uuid-p2', 'issue_type' => 'rack_missing', 'device' => 'p2-sw', 'device_id' => null, 'url' => '']] : [],
            ],
        ],
    ];
    $p2Ts = strtotime('2027-01-01 10:00:00 UTC');
    for ($i = 0; $i < 3; $i++) {
        \LibreNMS\Plugins\Nautobot\Services\IssueHistoryStore::recordFromFleet($mkP2Fleet(false), false, $p2Ts + ($i * 3600));
    }
    $p2Before = DB::table('nautobot_issues')->where('issue_key', 'rack_missing:uuid-p2')->first();
    $p2SumBefore = \LibreNMS\Plugins\Nautobot\Services\IssueHistoryStore::last24HoursSummary($p2Ts + 7200);
    for ($i = 3; $i < 6; $i++) {
        \LibreNMS\Plugins\Nautobot\Services\IssueHistoryStore::recordFromFleet($mkP2Fleet(true), false, $p2Ts + ($i * 3600));
    }
    $p2During = DB::table('nautobot_issues')->where('issue_key', 'rack_missing:uuid-p2')->first();
    $p2SumDuring = \LibreNMS\Plugins\Nautobot\Services\IssueHistoryStore::last24HoursSummary($p2Ts + 18000);
    for ($i = 6; $i < 8; $i++) {
        \LibreNMS\Plugins\Nautobot\Services\IssueHistoryStore::recordFromFleet($mkP2Fleet(false), false, $p2Ts + ($i * 3600));
    }
    $p2After = DB::table('nautobot_issues')->where('issue_key', 'rack_missing:uuid-p2')->first();
    $p2SumAfter = \LibreNMS\Plugins\Nautobot\Services\IssueHistoryStore::last24HoursSummary($p2Ts + 25200);
    $check(
        $p2Before !== null && $p2During !== null && $p2After !== null
        && (int) $p2During->accepted === 1 && $p2During->gone_at === null
        && (int) $p2After->accepted === 0 && $p2After->gone_at === null
        && $p2Before->first_seen_at === $p2After->first_seen_at
        && $p2SumBefore['new_count'] === $p2SumDuring['new_count'] && $p2SumDuring['new_count'] === $p2SumAfter['new_count']
        && $p2SumBefore['gone_count'] === $p2SumDuring['gone_count'] && $p2SumDuring['gone_count'] === $p2SumAfter['gone_count'],
        'pr8f-2: accepted issue sets accepted=1 (not gone), restores accepted=0 with original first_seen_at, 0 new/gone delta',
        "new={$p2SumBefore['new_count']}/{$p2SumDuring['new_count']}/{$p2SumAfter['new_count']} gone={$p2SumBefore['gone_count']}/{$p2SumDuring['gone_count']}/{$p2SumAfter['gone_count']}"
    );

    // Point 3: Upgrade with legacy key & missing issues_history_version -> 4 snapshots give 0 new and 0 gone.
    DB::table('nautobot_issues')->delete();
    DB::table('nautobot_api_metrics')->whereIn('metric_key', ['issues_last_checked_at', 'issues_history_version'])->delete();
    DB::table('nautobot_issues')->insert([
        ['issue_key' => 'legacy_removed_key', 'issue_type' => 'rack_missing', 'subject' => 'Old Site', 'device_id' => null, 'url' => null, 'baseline' => 1, 'accepted' => 0, 'miss_count' => 0, 'first_seen_at' => '2026-12-01 00:00:00', 'last_seen_at' => '2026-12-31 00:00:00', 'gone_at' => null],
        ['issue_key' => 'missing_in_nautobot:901', 'issue_type' => 'missing_in_nautobot', 'subject' => 'kept-sw', 'device_id' => 901, 'url' => null, 'baseline' => 1, 'accepted' => 0, 'miss_count' => 0, 'first_seen_at' => '2026-12-01 00:00:00', 'last_seen_at' => '2026-12-31 00:00:00', 'gone_at' => null],
    ]);
    DB::table('nautobot_api_metrics')->insert(['metric_key' => 'issues_last_checked_at', 'int_val' => $p2Ts, 'text_val' => '2026-12-31 00:00:00', 'updated_at' => '2026-12-31 00:00:00']);
    $p3Fleet = ['audit' => ['reconciliationQueue' => ['items' => [['issue_key' => 'missing_in_nautobot:901', 'issue_type' => 'missing_in_nautobot', 'device' => 'kept-sw', 'device_id' => 901, 'url' => '']], 'accepted_items' => []]]];
    for ($i = 0; $i < 4; $i++) {
        \LibreNMS\Plugins\Nautobot\Services\IssueHistoryStore::recordFromFleet($p3Fleet, false, $p2Ts + ($i * 3600));
    }
    $p3Sum = \LibreNMS\Plugins\Nautobot\Services\IssueHistoryStore::last24HoursSummary($p2Ts + 14400);
    $p3OldGone = DB::table('nautobot_issues')->where('issue_key', 'legacy_removed_key')->exists();
    $p3Kept = DB::table('nautobot_issues')->where('issue_key', 'missing_in_nautobot:901')->first();
    $check(
        $p3Sum['new_count'] === 0 && $p3Sum['gone_count'] === 0 && ! $p3OldGone && $p3Kept !== null && $p3Kept->first_seen_at === '2026-12-01 00:00:00',
        'pr8f-3: upgrade version change deletes stale keys without marking gone, keeps first_seen_at, 0 new & 0 gone across 4 runs',
        "new={$p3Sum['new_count']} gone={$p3Sum['gone_count']} oldExists=".json_encode($p3OldGone)
    );

    // Point 4: nautobot:import-legacy-state imports doc-score.json without overwriting newer DB rows.
    DB::table('nautobot_doc_monthly')->delete();
    DB::table('nautobot_doc_monthly')->insert(['month' => '2026-11', 'score' => 99, 'updated_at' => '2026-11-30 00:00:00', 'calc_version' => 2, 'measured_categories' => '[]']);
    $docLegacyPath = storage_path('app/nautobot-metrics/doc-score.json');
    @mkdir(dirname($docLegacyPath), 0750, true);
    file_put_contents($docLegacyPath, (string) json_encode([
        'monthly' => ['2026-10' => 55, '2026-11' => 11],
        'exceptions' => [['id' => 'exc-leg-4', 'target' => 'Site A', 'category' => 'Rack placement', 'reason' => 'Imported', 'owner' => 'admin', 'expires_at' => '2099-01-01', 'created_at' => '2026-10-01']],
    ]));
    $p4Code = Artisan::call('nautobot:import-legacy-state');
    $p4M10 = DB::table('nautobot_doc_monthly')->where('month', '2026-10')->value('score');
    $p4M11 = DB::table('nautobot_doc_monthly')->where('month', '2026-11')->value('score');
    $p4Exc = DB::table('nautobot_doc_exceptions')->where('id', 'exc-leg-4')->exists();
    $p4Renamed = ! is_file($docLegacyPath) && is_file($docLegacyPath.'.migrated');
    @unlink($docLegacyPath.'.migrated');
    @unlink($docLegacyPath);
    DB::table('nautobot_doc_exceptions')->where('id', 'exc-leg-4')->delete();
    $check(
        $p4Code === 0 && (int) $p4M10 === 55 && (int) $p4M11 === 99 && $p4Exc && $p4Renamed,
        'pr8f-4: nautobot:import-legacy-state imports doc-score.json, renames to .migrated, and never overwrites newer monthly DB row',
        "code={$p4Code} m10=".json_encode($p4M10).' m11='.json_encode($p4M11).' exc='.json_encode($p4Exc).' renamed='.json_encode($p4Renamed)
    );

    // Point 6: POST /plugin/nautobot/exception rejects non-existent target "Site Aa" with 422 "No device or site with this name."
    $p6BadTarget = $send('POST', '/plugin/nautobot/exception', ['Content-Type' => 'application/json'], (string) json_encode([
        'target' => 'Site Aa',
        'category' => 'rack_missing',
        'reason' => 'Non-existent target test',
    ]), $admin);
    $p6Body = json_decode((string) $p6BadTarget->getContent(), true);
    $check(
        $p6BadTarget->getStatusCode() === 422 && str_contains((string) ($p6Body['message'] ?? ''), 'No device or site with this name'),
        'pr8f-6: POST /plugin/nautobot/exception returns 422 "No device or site with this name." for unknown target',
        "status={$p6BadTarget->getStatusCode()} msg=".json_encode($p6Body['message'] ?? '')
    );

    // Point 7c: Monthly score writes calc_version & measured_categories and flags calculated_differently when changed.
    DB::table('nautobot_doc_monthly')->delete();
    DB::table('nautobot_doc_monthly')->insert(['month' => '2026-12', 'score' => 65, 'updated_at' => '2026-12-31 00:00:00', 'calc_version' => 1, 'measured_categories' => null]);
    $p7Hist = \LibreNMS\Plugins\Nautobot\Services\DocumentationScoreStore::recordMonthlyProgress(48, '2027-01', null, 2, ['device_identity', 'rack_placement']);
    $p7Jan = $p7Hist[count($p7Hist) - 1] ?? [];
    $check(
        ($p7Jan['month'] ?? '') === '2027-01'
        && ($p7Jan['calc_version'] ?? 0) === 2
        && ($p7Jan['calculated_differently'] ?? false) === true
        && array_key_exists('delta', $p7Jan) && $p7Jan['delta'] === null,
        'pr8f-7c: monthly score writes calc_version & measured_categories and marks calculated_differently with null delta',
        json_encode($p7Jan)
    );

    echo "\n=== PR #8 FINAL ROUND 2: Points 1-5 ===\n";

    // Point 1: Stack members share management IP ($vcHasIp) and create ONE problem per stack when none has IP/rack.
    DB::table('nautobot_doc_exceptions')->delete();
    $p1VcDevices = [
        ['id' => 'vc-stk-1', 'name' => 'stk-1', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'StackSite'], 'rack' => ['name' => 'R1'], 'primary_ip4' => ['address' => '10.90.0.1/24'], 'serial' => 'STKSN1', 'virtual_chassis' => ['id' => 'vc-ip-1', 'name' => 'stack-ip-ok']],
        ['id' => 'vc-stk-2', 'name' => 'stk-2', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'StackSite'], 'rack' => ['name' => ''], 'primary_ip4' => null, 'serial' => 'STKSN2', 'virtual_chassis' => ['id' => 'vc-ip-1', 'name' => 'stack-ip-ok']],
    ];
    $p1Audit = \LibreNMS\Plugins\Nautobot\Services\NautobotDataService::buildFleetAudit($p1VcDevices, [], $nbUrl, ['exceptions' => ['all' => []]]);
    $check(
        ($p1Audit['missingIpDevices'] ?? null) === []
        && ($p1Audit['missingRackDevices'] ?? null) === []
        && ($p1Audit['quality']['management_ips'] ?? null) === 100
        && ($p1Audit['quality']['rack_placement'] ?? null) === 100,
        'pr8r2-1a: stack member without primary IP or rack inherits from sibling ($vcHasIp / $vcHasRack)',
        'missingIp='.json_encode($p1Audit['missingIpDevices'] ?? []).' ipPct='.json_encode($p1Audit['quality']['management_ips'] ?? null)
    );
    $p1NoIpVc = [
        ['id' => 'vc-noip-1', 'name' => 'noip-1', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'StackSite'], 'rack' => null, 'primary_ip4' => null, 'serial' => 'NOIP1', 'virtual_chassis' => ['id' => 'vc-empty-1', 'name' => 'stack-empty']],
        ['id' => 'vc-noip-2', 'name' => 'noip-2', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'StackSite'], 'rack' => null, 'primary_ip4' => null, 'serial' => 'NOIP2', 'virtual_chassis' => ['id' => 'vc-empty-1', 'name' => 'stack-empty']],
    ];
    $p1NoIpAudit = \LibreNMS\Plugins\Nautobot\Services\NautobotDataService::buildFleetAudit($p1NoIpVc, [], $nbUrl, ['exceptions' => ['all' => []]]);
    $check(
        count($p1NoIpAudit['missingIpDevices'] ?? []) === 1
        && count($p1NoIpAudit['missingRackDevices'] ?? []) === 1,
        'pr8r2-1b: stack with no IP and no rack reports ONE problem per stack, not one per member',
        'ipCnt='.count($p1NoIpAudit['missingIpDevices'] ?? []).' rackCnt='.count($p1NoIpAudit['missingRackDevices'] ?? [])
    );

    // Point 2: Redundant uplinks via loadFleetUncached() with 4 sites.
    $p2Sw1 = new Device();
    $p2Sw1->hostname = 'sw-site-a-01.example.com';
    $p2Sw1->sysName = 'sw-site-a-01';
    $p2Sw1->os = 'iosxe';
    $p2Sw1->serial = 'P2SN1';
    $p2Sw1->status_reason = '';
    $p2Sw1->save();
    $p2Sw2 = new Device();
    $p2Sw2->hostname = 'sw-site-a-peer.example.com';
    $p2Sw2->sysName = 'sw-site-a-peer';
    $p2Sw2->os = 'iosxe';
    $p2Sw2->serial = 'P2SN2';
    $p2Sw2->status_reason = '';
    $p2Sw2->save();
    $pr1CreatedDeviceIds[] = $p2Sw1->device_id;
    $pr1CreatedDeviceIds[] = $p2Sw2->device_id;
    $p2Port = new Port();
    $p2Port->device_id = $p2Sw1->device_id;
    $p2Port->ifName = 'Gi1/0/1';
    $p2Port->ifDescr = 'Uplink';
    $p2Port->ifIndex = 1;
    $p2Port->save();
    $p2Link = new Link();
    $p2Link->local_device_id = $p2Sw1->device_id;
    $p2Link->local_port_id = $p2Port->port_id;
    $p2Link->remote_device_id = $p2Sw2->device_id;
    $p2Link->remote_hostname = $p2Sw2->hostname;
    $p2Link->remote_port = 'Gi1/0/1';
    $p2Link->remote_version = '17.9.4a';
    $p2Link->protocol = 'lldp';
    $p2Link->active = 1;
    $p2Link->save();
    $nbExtraDevices = [
        ['id' => 'p2-dev-s1', 'name' => 'sw-one-ckt', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'SiteOneCkt'], 'rack' => ['name' => 'R1'], 'primary_ip4' => ['address' => '10.91.1.1/24'], 'serial' => 'S1SN'],
        ['id' => 'p2-dev-s2', 'name' => 'sw-two-ckt-ok', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'SiteTwoOk'], 'rack' => ['name' => 'R1'], 'primary_ip4' => ['address' => '10.91.2.1/24'], 'serial' => 'S2SN'],
        ['id' => 'p2-dev-s3', 'name' => 'sw-site-a-01.example.com', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'SiteTwoSpof'], 'rack' => ['name' => 'R1'], 'primary_ip4' => ['address' => '10.91.3.1/24'], 'serial' => 'P2SN1'],
        ['id' => 'p2-dev-s4', 'name' => 'sw-no-ckt', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'SiteNoCkt'], 'rack' => ['name' => 'R1'], 'primary_ip4' => ['address' => '10.91.4.1/24'], 'serial' => 'S4SN'],
    ];
    $nbFleetCircuitsOverride = [
        ['id' => 'ckt-1', 'cid' => 'CID-1', 'provider' => ['name' => 'ISP1'], 'status' => ['name' => 'Active'], 'termination_a' => ['location' => ['name' => 'SiteOneCkt']]],
        ['id' => 'ckt-2', 'cid' => 'CID-2', 'provider' => ['name' => 'ISP1'], 'status' => ['name' => 'Active'], 'termination_a' => ['location' => ['name' => 'SiteTwoOk']]],
        ['id' => 'ckt-3', 'cid' => 'CID-3', 'provider' => ['name' => 'ISP2'], 'status' => ['name' => 'Active'], 'termination_a' => ['location' => ['name' => 'SiteTwoOk']]],
        ['id' => 'ckt-4', 'cid' => 'CID-4', 'provider' => ['name' => 'ISP1'], 'status' => ['name' => 'Active'], 'termination_a' => ['location' => ['name' => 'SiteTwoSpof']]],
        ['id' => 'ckt-5', 'cid' => 'CID-5', 'provider' => ['name' => 'ISP2'], 'status' => ['name' => 'Active'], 'termination_a' => ['location' => ['name' => 'SiteTwoSpof']]],
    ];
    Cache::flush();
    $p2Fleet = app(\LibreNMS\Plugins\Nautobot\Services\NautobotDataService::class)->fleetOverview(true);
    $p2Ready = [];
    foreach ($p2Fleet['audit']['siteReadiness'] ?? [] as $sr) {
        $p2Ready[$sr['site']] = $sr['checks']['redundant_uplinks']['state'] ?? 'missing';
    }
    $check(
        ($p2Ready['SiteOneCkt'] ?? '') === 'failed'
        && ($p2Ready['SiteTwoOk'] ?? '') === 'passed'
        && ($p2Ready['SiteTwoSpof'] ?? '') === 'failed'
        && ($p2Ready['SiteNoCkt'] ?? '') === 'not_measured',
        'pr8r2-2: loadFleetUncached() redundant_uplinks matches all 4 sites (1ckt=failed, 2ckt-ok=passed, 2ckt+spof=failed, 0ckt=not_measured)',
        json_encode($p2Ready)
    );
    $nbFleetCircuitsOverride = null;
    $nbExtraDevices = [];
    DB::table('links')->where('local_device_id', $p2Sw1->device_id)->delete();

    // Point 3a: Short name exception hides the problem for full hostname device.
    DB::table('nautobot_doc_exceptions')->delete();
    $nbExtraDevices = [
        ['id' => 'p3a-uuid-1', 'name' => 'sw-core-01.example.com', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'HQ'], 'rack' => null, 'primary_ip4' => ['address' => '10.92.0.1/24'], 'serial' => 'P3ASN1'],
    ];
    Cache::flush();
    $p3aRes = $send('POST', '/plugin/nautobot/exception', ['Content-Type' => 'application/json'], (string) json_encode([
        'target' => 'sw-core-01',
        'category' => 'rack_missing',
        'reason' => 'Short name test',
    ]), $admin);
    $p3aAudit = \LibreNMS\Plugins\Nautobot\Services\NautobotDataService::buildFleetAudit($nbExtraDevices, [], $nbUrl);
    $check(
        $p3aRes->getStatusCode() === 200
        && (int) ($p3aAudit['reconciliationQueue']['suppressed_count'] ?? 0) === 1,
        'pr8r2-3a: short name exception "sw-core-01" hides problem for "sw-core-01.example.com"',
        "status={$p3aRes->getStatusCode()} suppressed=".($p3aAudit['reconciliationQueue']['suppressed_count'] ?? 0)
    );

    // Point 3d: Rename device after accepting exception — still hidden by stored target_id!
    $p3dRenamed = [
        ['id' => 'p3a-uuid-1', 'name' => 'sw-core-01-renamed.example.com', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'HQ'], 'rack' => null, 'primary_ip4' => ['address' => '10.92.0.1/24'], 'serial' => 'P3ASN1'],
    ];
    $p3dAudit = \LibreNMS\Plugins\Nautobot\Services\NautobotDataService::buildFleetAudit($p3dRenamed, [], $nbUrl);
    $check(
        (int) ($p3dAudit['reconciliationQueue']['suppressed_count'] ?? 0) === 1,
        'pr8r2-3d: accepted exception stays hidden after device rename via stored target_id',
        'suppressed='.($p3dAudit['reconciliationQueue']['suppressed_count'] ?? 0)
    );

    // Point 3b: Stack monitoring_gap exception accepted by stack name "stack-cluj".
    DB::table('nautobot_doc_exceptions')->delete();
    $nbExtraDevices = [
        ['id' => 'cluj-1', 'name' => 'cluj-sw-1', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'Cluj'], 'rack' => ['name' => 'R1'], 'primary_ip4' => ['address' => '10.93.0.1/24'], 'serial' => 'CLJ1', 'virtual_chassis' => ['id' => 'vc-cluj-1', 'name' => 'stack-cluj']],
        ['id' => 'cluj-2', 'name' => 'cluj-sw-2', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'Cluj'], 'rack' => ['name' => 'R1'], 'primary_ip4' => null, 'serial' => 'CLJ2', 'virtual_chassis' => ['id' => 'vc-cluj-1', 'name' => 'stack-cluj']],
    ];
    Cache::flush();
    $p3bRes = $send('POST', '/plugin/nautobot/exception', ['Content-Type' => 'application/json'], (string) json_encode([
        'target' => 'stack-cluj',
        'category' => 'monitoring_gap',
        'reason' => 'Lab stack',
    ]), $admin);
    $p3bAudit = \LibreNMS\Plugins\Nautobot\Services\NautobotDataService::buildFleetAudit($nbExtraDevices, [], $nbUrl);
    $check(
        $p3bRes->getStatusCode() === 200
        && (int) ($p3bAudit['reconciliationQueue']['suppressed_count'] ?? 0) === 1,
        'pr8r2-3b: stack monitoring_gap accepted by stack name "stack-cluj" returns 200 and hides 1',
        "status={$p3bRes->getStatusCode()} suppressed=".($p3bAudit['reconciliationQueue']['suppressed_count'] ?? 0)
    );

    // Point 3e: Ambiguous short name returns 422 "More than one device has this name. Use the full name."
    DB::table('nautobot_doc_exceptions')->delete();
    $nbExtraDevices = [
        ['id' => 'amb-1', 'name' => 'sw-dup.site-a.com', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'HQ'], 'rack' => null, 'primary_ip4' => ['address' => '10.94.0.1/24'], 'serial' => 'AMBSN1'],
        ['id' => 'amb-2', 'name' => 'sw-dup.site-b.com', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'DC2'], 'rack' => null, 'primary_ip4' => ['address' => '10.94.0.2/24'], 'serial' => 'AMBSN2'],
    ];
    Cache::flush();
    $p3eRes = $send('POST', '/plugin/nautobot/exception', ['Content-Type' => 'application/json'], (string) json_encode([
        'target' => 'sw-dup',
        'category' => 'rack_missing',
        'reason' => 'Ambiguous short name test',
    ]), $admin);
    $p3eBody = json_decode((string) $p3eRes->getContent(), true);
    $check(
        $p3eRes->getStatusCode() === 422 && str_contains((string) ($p3eBody['message'] ?? ''), 'More than one device has this name'),
        'pr8r2-3e: ambiguous short name returns 422 "More than one device has this name. Use the full name."',
        "status={$p3eRes->getStatusCode()} msg=".json_encode($p3eBody['message'] ?? '')
    );

    // Point 3f: Site exception hides rack and IP problems for all devices of that site.
    DB::table('nautobot_doc_exceptions')->delete();
    $nbExtraDevices = [
        ['id' => 'p3f-1', 'name' => 'p3f-sw-1', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'SiteF'], 'rack' => null, 'primary_ip4' => null, 'serial' => 'P3FSN1'],
        ['id' => 'p3f-2', 'name' => 'p3f-sw-2', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'SiteF'], 'rack' => null, 'primary_ip4' => null, 'serial' => 'P3FSN2'],
    ];
    Cache::flush();
    $p3fRack = $send('POST', '/plugin/nautobot/exception', ['Content-Type' => 'application/json'], (string) json_encode([
        'target' => 'SiteF',
        'category' => 'rack_missing',
        'reason' => 'Site-wide rack exception',
    ]), $admin);
    $p3fIp = $send('POST', '/plugin/nautobot/exception', ['Content-Type' => 'application/json'], (string) json_encode([
        'target' => 'SiteF',
        'category' => 'ip_missing',
        'reason' => 'Site-wide IP exception',
    ]), $admin);
    $p3fAudit = \LibreNMS\Plugins\Nautobot\Services\NautobotDataService::buildFleetAudit($nbExtraDevices, [], $nbUrl);
    $check(
        $p3fRack->getStatusCode() === 200
        && $p3fIp->getStatusCode() === 200
        && (int) ($p3fAudit['reconciliationQueue']['suppressed_count'] ?? 0) === 4,
        'pr8r2-3f: site exceptions hide rack and IP problems for all devices in that site',
        'suppressed='.($p3fAudit['reconciliationQueue']['suppressed_count'] ?? 0)
    );

    // Point 3g (replaced in round 3): keep hidden-button check for expiring_exception,
    // and test real load -> POST -> reload cycle for EVERY other queue category in pr8r3-g below.
    $ovTpl = (string) file_get_contents(__DIR__.'/../resources/views/overview/index.blade.php');
    $check(
        str_contains($ovTpl, "expiring_exception") && str_contains($ovTpl, "!== 'expiring_exception'"),
        'pr8r2-3g: Accept button is hidden for expiring_exception in overview template'
    );
    $nbExtraDevices = [];
    DB::table('nautobot_doc_exceptions')->delete();

    // Point 4 (fixed in round 3): LibreNMS has serial, Nautobot serial empty, and no rack -> BOTH problems exist, device_count = 1.
    $p4Lnms = new Device();
    $p4Lnms->hostname = 'p4-dev.example.com';
    $p4Lnms->sysName = 'p4-dev';
    $p4Lnms->os = 'iosxe';
    $p4Lnms->serial = 'P4SN1';
    $p4Lnms->status_reason = '';
    $p4Lnms->save();
    $pr1CreatedDeviceIds[] = $p4Lnms->device_id;
    $p4Nb = [
        ['id' => 'p4-nb-uuid', 'name' => 'p4-dev.example.com', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'HQ'], 'rack' => null, 'primary_ip4' => ['address' => '10.95.0.1/24'], 'serial' => ''],
    ];
    $p4Audit = \LibreNMS\Plugins\Nautobot\Services\NautobotDataService::buildFleetAudit($p4Nb, [$p4Lnms], $nbUrl, ['exceptions' => ['all' => []]]);
    $p4Types = array_values(array_unique(array_map(static fn (array $it): string => (string) ($it['issue_type'] ?? ''), $p4Audit['reconciliationQueue']['items'] ?? [])));
    $check(
        in_array('serial_missing_in_nautobot', $p4Types, true)
        && in_array('rack_missing', $p4Types, true)
        && (int) ($p4Audit['reconciliationQueue']['device_count'] ?? 0) === 1,
        'pr8r3-h: matched device with missing serial + missing rack emits both problems and counts as 1 distinct device',
        'types='.json_encode($p4Types).' device_count='.($p4Audit['reconciliationQueue']['device_count'] ?? -1)
    );

    // Point 5: Patch panel without IP excluded from IP & rack denominator -> 100% score when 0 open problems.
    $p5Nb = [
        ['id' => 'p5-sw', 'name' => 'p5-sw-1', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'P5Site'], 'rack' => ['name' => 'R1'], 'primary_ip4' => ['address' => '10.96.0.1/24'], 'serial' => 'P5SN1'],
        ['id' => 'p5-pp', 'name' => 'p5-pp-1', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Patch Panel'], 'location' => ['name' => 'P5Site'], 'rack' => null, 'primary_ip4' => null, 'serial' => ''],
    ];
    $p5Audit = \LibreNMS\Plugins\Nautobot\Services\NautobotDataService::buildFleetAudit($p5Nb, [], $nbUrl, ['exceptions' => ['all' => []]]);
    $p5Site = $p5Audit['siteScores'][0] ?? [];
    $check(
        ($p5Audit['missingIpDevices'] ?? null) === []
        && ($p5Audit['quality']['management_ips'] ?? null) === 100
        && ($p5Audit['quality']['rack_placement'] ?? null) === 100
        && ($p5Site['ip_pct'] ?? null) === 100
        && ($p5Site['rack_pct'] ?? null) === 100,
        'pr8r2-5: patch panel without IP/rack excluded from fleet and site denominators (score = 100%)',
        'ip='.$p5Audit['quality']['management_ips'].' rack='.$p5Audit['quality']['rack_placement'].' site='.json_encode($p5Site)
    );

    echo "\n=== PR #8 FINAL ROUND 3: Tests a-k ===\n";

    // Test a: Garbage target_id, single field, wrong type/category combo, and expiring_exception -> 422, no DB row.
    DB::table('nautobot_doc_exceptions')->delete();
    $nbExtraDevices = [
        ['id' => 'r3a-dev-1', 'name' => 'r3a-sw.example.com', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'R3ASite'], 'rack' => null, 'primary_ip4' => ['address' => '10.97.1.1/24'], 'serial' => 'R3ASN1'],
        ['id' => 'r3a-stk-1', 'name' => 'r3a-stk-sw1', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'R3ASite'], 'rack' => null, 'primary_ip4' => ['address' => '10.97.1.2/24'], 'serial' => 'R3ASN2', 'virtual_chassis' => ['id' => 'r3a-vc-1', 'name' => 'r3a-stack']],
    ];
    Cache::flush();
    $r3aCases = [
        'garbage_id' => ['target' => 'nope', 'target_type' => 'nautobot_device', 'target_id' => 'garbage', 'category' => 'rack_missing', 'reason' => 'bad id'],
        'only_type' => ['target' => 'r3a-sw.example.com', 'target_type' => 'nautobot_device', 'target_id' => '', 'category' => 'rack_missing', 'reason' => 'missing id'],
        'only_id' => ['target' => 'r3a-sw.example.com', 'target_type' => '', 'target_id' => 'r3a-dev-1', 'category' => 'rack_missing', 'reason' => 'missing type'],
        'site_on_drift' => ['target' => 'R3ASite', 'target_type' => 'site', 'target_id' => 'r3asite', 'category' => 'serial_missing_in_nautobot', 'reason' => 'wrong type'],
        'stack_on_drift' => ['target' => 'r3a-stack', 'target_type' => 'stack', 'target_id' => 'r3a-vc-1', 'category' => 'software_version_mismatch', 'reason' => 'wrong type'],
        'lnms_on_rack' => ['target' => $d1->hostname, 'target_type' => 'librenms_device', 'target_id' => (string) $d1->device_id, 'category' => 'rack_missing', 'reason' => 'wrong type'],
        'nb_on_missing' => ['target' => 'r3a-sw.example.com', 'target_type' => 'nautobot_device', 'target_id' => 'r3a-dev-1', 'category' => 'missing_in_nautobot', 'reason' => 'wrong type'],
        'typed_site_drift' => ['target' => 'R3ASite', 'category' => 'serial_missing_in_nautobot', 'reason' => 'wrong typed type'],
        'typed_stack_drift' => ['target' => 'r3a-stack', 'category' => 'software_version_mismatch', 'reason' => 'wrong typed type'],
        'expiring_exc' => ['target' => 'r3a-sw.example.com', 'target_type' => 'nautobot_device', 'target_id' => 'r3a-dev-1', 'category' => 'expiring_exception', 'reason' => 'cannot accept'],
    ];
    $r3aBad = [];
    foreach ($r3aCases as $cLabel => $cPayload) {
        $cRes = $send('POST', '/plugin/nautobot/exception', ['Content-Type' => 'application/json'], (string) json_encode($cPayload), $admin);
        if ($cRes->getStatusCode() !== 422) {
            $r3aBad[] = $cLabel.'='.$cRes->getStatusCode();
        }
    }
    $r3aRowCount = DB::table('nautobot_doc_exceptions')->count();
    $check(
        $r3aBad === [] && $r3aRowCount === 0,
        'pr8r3-a: garbage target_id, partial ID, wrong type/category combos, and expiring_exception all return 422 with 0 DB rows',
        'bad='.json_encode($r3aBad).' rows='.$r3aRowCount
    );

    // Test b: Monitored stack without rack, typed stack name -> 200, item gone.
    DB::table('nautobot_doc_exceptions')->delete();
    $r3bLnms = new Device();
    $r3bLnms->hostname = 'r3b-mstack-1.example.com';
    $r3bLnms->sysName = 'r3b-mstack-1';
    $r3bLnms->os = 'iosxe';
    $r3bLnms->serial = 'R3BSN1';
    $r3bLnms->status_reason = '';
    $r3bLnms->save();
    $pr1CreatedDeviceIds[] = $r3bLnms->device_id;
    $nbExtraDevices = [
        ['id' => 'r3b-nb-1', 'name' => 'r3b-mstack-1.example.com', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'R3BSite'], 'rack' => null, 'primary_ip4' => ['address' => '10.97.2.1/24'], 'serial' => 'R3BSN1', 'virtual_chassis' => ['id' => 'r3b-vc-1', 'name' => 'stack-monitored']],
        ['id' => 'r3b-nb-2', 'name' => 'r3b-mstack-2.example.com', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'R3BSite'], 'rack' => null, 'primary_ip4' => null, 'serial' => 'R3BSN2', 'virtual_chassis' => ['id' => 'r3b-vc-1', 'name' => 'stack-monitored']],
    ];
    Cache::flush();
    $r3bBefore = app(\LibreNMS\Plugins\Nautobot\Services\NautobotDataService::class)->fleetOverview(true);
    $r3bHasGapBefore = false;
    foreach ($r3bBefore['audit']['reconciliationQueue']['items'] ?? [] as $it) {
        if (($it['issue_type'] ?? '') === 'rack_missing' && ($it['device'] ?? '') === 'stack-monitored') {
            $r3bHasGapBefore = true;
        }
    }
    $r3bPost = $send('POST', '/plugin/nautobot/exception', ['Content-Type' => 'application/json'], (string) json_encode([
        'target' => 'stack-monitored',
        'category' => 'rack_missing',
        'reason' => 'Monitored stack without rack',
    ]), $admin);
    $r3bAfter = app(\LibreNMS\Plugins\Nautobot\Services\NautobotDataService::class)->fleetOverview(true);
    $r3bHasGapAfter = false;
    foreach ($r3bAfter['audit']['reconciliationQueue']['items'] ?? [] as $it) {
        if (($it['issue_type'] ?? '') === 'rack_missing' && ($it['device'] ?? '') === 'stack-monitored') {
            $r3bHasGapAfter = true;
        }
    }
    $check(
        $r3bHasGapBefore && $r3bPost->getStatusCode() === 200 && ! $r3bHasGapAfter,
        'pr8r3-b: monitored stack without rack accepted by typed stack name returns 200 and removes item',
        "before=".json_encode($r3bHasGapBefore)." status={$r3bPost->getStatusCode()} after=".json_encode($r3bHasGapAfter)
    );

    // Test c: Typed stack member name for rack_missing, ip_missing, monitoring_gap -> 200, item gone.
    DB::table('nautobot_doc_exceptions')->delete();
    $nbExtraDevices = [
        ['id' => 'r3c-nb-1', 'name' => 'r3c-mem-1', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'R3CSite'], 'rack' => null, 'primary_ip4' => null, 'serial' => 'R3CSN1', 'virtual_chassis' => ['id' => 'r3c-vc-1', 'name' => 'stack-r3c']],
        ['id' => 'r3c-nb-2', 'name' => 'r3c-mem-2', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'R3CSite'], 'rack' => null, 'primary_ip4' => null, 'serial' => 'R3CSN2', 'virtual_chassis' => ['id' => 'r3c-vc-1', 'name' => 'stack-r3c']],
    ];
    Cache::flush();
    $r3cBad = [];
    foreach (['rack_missing', 'ip_missing', 'monitoring_gap'] as $cCat) {
        $cRes = $send('POST', '/plugin/nautobot/exception', ['Content-Type' => 'application/json'], (string) json_encode([
            'target' => 'r3c-mem-2',
            'category' => $cCat,
            'reason' => 'Accept via stack member '.$cCat,
        ]), $admin);
        $cRow = DB::table('nautobot_doc_exceptions')->where('category', $cCat)->first();
        if ($cRes->getStatusCode() !== 200 || $cRow === null || ($cRow->target_type ?? '') !== 'stack' || ($cRow->target_id ?? '') !== 'r3c-vc-1') {
            $r3cBad[] = $cCat.':status='.$cRes->getStatusCode().':type='.($cRow->target_type ?? 'null').':id='.($cRow->target_id ?? 'null');
        }
    }
    $r3cAfter = app(\LibreNMS\Plugins\Nautobot\Services\NautobotDataService::class)->fleetOverview(true);
    $r3cLeft = array_values(array_filter(
        $r3cAfter['audit']['reconciliationQueue']['items'] ?? [],
        static fn (array $it): bool => ($it['target_id'] ?? '') === 'r3c-vc-1'
    ));
    $check(
        $r3cBad === [] && $r3cLeft === [],
        'pr8r3-c: typed stack member name resolves to stack for rack_missing, ip_missing, monitoring_gap and hides all 3',
        'bad='.json_encode($r3cBad).' left='.count($r3cLeft)
    );

    // Test d: Typed LibreNMS hostname differing from Nautobot name (drift) -> 200, item gone;
    // typed name for ambiguous_match (also in Nautobot) -> 200, item gone.
    DB::table('nautobot_doc_exceptions')->delete();
    $r3dLnms = new Device();
    $r3dLnms->hostname = 'r3d-lnms-only.example.com';
    $r3dLnms->sysName = 'r3d-lnms-only';
    $r3dLnms->os = 'iosxe';
    $r3dLnms->serial = 'R3DSN1';
    $r3dLnms->status_reason = '';
    $r3dLnms->save();
    $pr1CreatedDeviceIds[] = $r3dLnms->device_id;
    $r3dUuid = '3d010000-0000-4000-8000-000000003d01';
    SettingsStore::setDeviceBinding($r3dLnms->device_id, $r3dUuid);

    $r3dAmbLnms = new Device();
    $r3dAmbLnms->hostname = 'r3d-amb.example.com';
    $r3dAmbLnms->sysName = 'r3d-amb';
    $r3dAmbLnms->os = 'iosxe';
    $r3dAmbLnms->serial = '';
    $r3dAmbLnms->status_reason = '';
    $r3dAmbLnms->save();
    $pr1CreatedDeviceIds[] = $r3dAmbLnms->device_id;

    $nbExtraDevices = [
        ['id' => $r3dUuid, 'name' => 'r3d-nautobot-name', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'HQ'], 'rack' => ['name' => 'R1'], 'primary_ip4' => ['address' => '10.97.3.1/24'], 'serial' => ''],
        ['id' => 'r3d-amb-1', 'name' => 'r3d-amb.example.com', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'HQ'], 'rack' => ['name' => 'R1'], 'primary_ip4' => ['address' => '10.97.3.2/24'], 'serial' => ''],
        ['id' => 'r3d-amb-2', 'name' => 'r3d-amb.example.com', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'DC2'], 'rack' => ['name' => 'R1'], 'primary_ip4' => ['address' => '10.97.3.3/24'], 'serial' => ''],
    ];
    Cache::flush();
    $r3dDriftPost = $send('POST', '/plugin/nautobot/exception', ['Content-Type' => 'application/json'], (string) json_encode([
        'target' => 'r3d-lnms-only.example.com',
        'category' => 'serial_missing_in_nautobot',
        'reason' => 'Matched device with differing names',
    ]), $admin);
    $r3dAmbPost = $send('POST', '/plugin/nautobot/exception', ['Content-Type' => 'application/json'], (string) json_encode([
        'target' => 'r3d-amb.example.com',
        'category' => 'ambiguous_match',
        'reason' => 'Ambiguous match accepted by name',
    ]), $admin);
    $r3dAfter = app(\LibreNMS\Plugins\Nautobot\Services\NautobotDataService::class)->fleetOverview(true);
    $r3dRemaining = array_values(array_filter(
        $r3dAfter['audit']['reconciliationQueue']['items'] ?? [],
        static fn (array $it): bool => in_array((string) ($it['issue_key'] ?? ''), ['serial_missing_in_nautobot:'.$r3dLnms->device_id, 'ambiguous_match:'.$r3dAmbLnms->device_id], true)
    ));
    SettingsStore::clearDeviceBinding($r3dLnms->device_id);
    $check(
        $r3dDriftPost->getStatusCode() === 200
        && $r3dAmbPost->getStatusCode() === 200
        && $r3dRemaining === [],
        'pr8r3-d: typed differing LibreNMS hostname hides drift and typed ambiguous name hides ambiguous_match',
        "drift={$r3dDriftPost->getStatusCode()} amb={$r3dAmbPost->getStatusCode()} remaining=".json_encode($r3dRemaining)
    );

    // Test e: Edit reason after device rename with stored IDs -> 200, same target_id, still hidden;
    // Edit button renders stored target_type and target_id.
    DB::table('nautobot_doc_exceptions')->delete();
    $nbExtraDevices = [
        ['id' => 'r3e-uuid-1', 'name' => 'r3e-orig.example.com', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'HQ'], 'rack' => null, 'primary_ip4' => ['address' => '10.97.4.1/24'], 'serial' => 'R3ESN1'],
    ];
    Cache::flush();
    $r3eCreate = $send('POST', '/plugin/nautobot/exception', ['Content-Type' => 'application/json'], (string) json_encode([
        'target' => 'r3e-orig.example.com',
        'category' => 'rack_missing',
        'reason' => 'Initial reason',
    ]), $admin);
    $r3eCreated = json_decode((string) $r3eCreate->getContent(), true);
    $r3eExcId = (string) ($r3eCreated['exception']['id'] ?? '');

    // Rename device in Nautobot.
    $nbExtraDevices = [
        ['id' => 'r3e-uuid-1', 'name' => 'r3e-renamed.example.com', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'HQ'], 'rack' => null, 'primary_ip4' => ['address' => '10.97.4.1/24'], 'serial' => 'R3ESN1'],
    ];
    Cache::flush();
    $r3ePage = $send('GET', '/plugin/nautobot', [], '', $admin);
    $r3eHtml = (string) $r3ePage->getContent();
    $r3eHasEditAttrs = str_contains($r3eHtml, 'data-nb-exc-tt="nautobot_device"') && str_contains($r3eHtml, 'data-nb-exc-ti="r3e-uuid-1"');

    $r3eEdit = $send('POST', '/plugin/nautobot/exception', ['Content-Type' => 'application/json'], (string) json_encode([
        'id' => $r3eExcId,
        'target' => 'r3e-orig.example.com',
        'target_type' => 'nautobot_device',
        'target_id' => 'r3e-uuid-1',
        'category' => 'rack_missing',
        'reason' => 'Edited reason after rename',
    ]), $admin);
    $r3eBadCatEdit = $send('POST', '/plugin/nautobot/exception', ['Content-Type' => 'application/json'], (string) json_encode([
        'id' => $r3eExcId,
        'target' => 'r3e-orig.example.com',
        'target_type' => 'nautobot_device',
        'target_id' => 'r3e-uuid-1',
        'category' => 'missing_in_nautobot',
        'reason' => 'Incompatible category edit',
    ]), $admin);
    $r3eRow = DB::table('nautobot_doc_exceptions')->where('id', $r3eExcId)->first();
    $r3eAudit = \LibreNMS\Plugins\Nautobot\Services\NautobotDataService::buildFleetAudit($nbExtraDevices, [], $nbUrl);
    $check(
        $r3eCreate->getStatusCode() === 200
        && $r3eHasEditAttrs
        && $r3eEdit->getStatusCode() === 200
        && $r3eBadCatEdit->getStatusCode() === 422
        && $r3eRow !== null
        && ($r3eRow->target_id ?? '') === 'r3e-uuid-1'
        && ($r3eRow->reason ?? '') === 'Edited reason after rename'
        && (int) ($r3eAudit['reconciliationQueue']['suppressed_count'] ?? 0) === 1,
        'pr8r3-e: Edit button renders stored type/ID, editing after rename keeps target_id and stays hidden, incompatible category edit returns 422',
        "attrs=".json_encode($r3eHasEditAttrs)." edit={$r3eEdit->getStatusCode()} badCat={$r3eBadCatEdit->getStatusCode()} suppressed=".($r3eAudit['reconciliationQueue']['suppressed_count'] ?? 0)
    );

    // Test f: Legacy rows with NULL type/ID — member name hides stack rack problem;
    // LibreNMS hostname AND Nautobot name both hide serial problem and exclude from score.
    DB::table('nautobot_doc_exceptions')->delete();
    DB::table('nautobot_doc_exceptions')->insert([
        'id' => 'leg-r3f-stk',
        'target' => 'r3f-stk-2',
        'target_type' => null,
        'target_id' => null,
        'category' => 'rack_missing',
        'reason' => 'Legacy stack member row',
        'owner' => 'admin',
        'expires_at' => null,
        'created_at' => '2026-12-01',
    ]);
    $r3fStackNb = [
        ['id' => 'r3f-stk-id1', 'name' => 'r3f-stk-1', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'R3FSite'], 'rack' => null, 'primary_ip4' => ['address' => '10.97.5.1/24'], 'serial' => 'R3FSN1', 'virtual_chassis' => ['id' => 'r3f-vc-1', 'name' => 'stack-r3f']],
        ['id' => 'r3f-stk-id2', 'name' => 'r3f-stk-2', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'R3FSite'], 'rack' => null, 'primary_ip4' => null, 'serial' => 'R3FSN2', 'virtual_chassis' => ['id' => 'r3f-vc-1', 'name' => 'stack-r3f']],
    ];
    $r3fStkAudit = \LibreNMS\Plugins\Nautobot\Services\NautobotDataService::buildFleetAudit($r3fStackNb, [], $nbUrl);

    $r3fSerLnms = new Device();
    $r3fSerLnms->hostname = 'r3f-ser-host.example.com';
    $r3fSerLnms->sysName = 'r3f-ser-host';
    $r3fSerLnms->os = 'iosxe';
    $r3fSerLnms->serial = 'R3FSERSN1';
    $r3fSerLnms->status_reason = '';
    $r3fSerLnms->save();
    $pr1CreatedDeviceIds[] = $r3fSerLnms->device_id;
    $r3fSerUuid = '3f010000-0000-4000-8000-000000003f01';
    SettingsStore::setDeviceBinding($r3fSerLnms->device_id, $r3fSerUuid);
    $r3fCtx = ['deviceBindings' => [(string) $r3fSerLnms->device_id => $r3fSerUuid]];
    $r3fSerNb = [
        ['id' => $r3fSerUuid, 'name' => 'r3f-ser-nb-name', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'R3FSite'], 'rack' => ['name' => 'R1'], 'primary_ip4' => ['address' => '10.97.5.2/24'], 'serial' => ''],
    ];
    DB::table('nautobot_doc_exceptions')->delete();
    DB::table('nautobot_doc_exceptions')->insert([
        'id' => 'leg-r3f-host', 'target' => 'r3f-ser-host.example.com', 'target_type' => null, 'target_id' => null,
        'category' => 'serial_missing_in_nautobot', 'reason' => 'Legacy hostname row', 'owner' => 'admin', 'expires_at' => null, 'created_at' => '2026-12-01',
    ]);
    $r3fHostAudit = \LibreNMS\Plugins\Nautobot\Services\NautobotDataService::buildFleetAudit($r3fSerNb, [$r3fSerLnms], $nbUrl, $r3fCtx);
    DB::table('nautobot_doc_exceptions')->delete();
    DB::table('nautobot_doc_exceptions')->insert([
        'id' => 'leg-r3f-nb', 'target' => 'r3f-ser-nb-name', 'target_type' => null, 'target_id' => null,
        'category' => 'serial_missing_in_nautobot', 'reason' => 'Legacy NB name row', 'owner' => 'admin', 'expires_at' => null, 'created_at' => '2026-12-01',
    ]);
    $r3fNbAudit = \LibreNMS\Plugins\Nautobot\Services\NautobotDataService::buildFleetAudit($r3fSerNb, [$r3fSerLnms], $nbUrl, $r3fCtx);
    SettingsStore::clearDeviceBinding($r3fSerLnms->device_id);
    $r3fHostCatMap = array_column($r3fHostAudit['docAssessment']['categories'] ?? [], 'accepted_count', 'key');
    $r3fNbCatMap = array_column($r3fNbAudit['docAssessment']['categories'] ?? [], 'accepted_count', 'key');
    $check(
        (int) ($r3fStkAudit['reconciliationQueue']['suppressed_count'] ?? 0) === 1
        && ($r3fStkAudit['quality']['rack_placement'] ?? null) === 100
        && (int) ($r3fHostAudit['reconciliationQueue']['suppressed_count'] ?? 0) === 1
        && (int) ($r3fHostCatMap['device_identity'] ?? 0) === 1
        && (int) ($r3fNbAudit['reconciliationQueue']['suppressed_count'] ?? 0) === 1
        && (int) ($r3fNbCatMap['device_identity'] ?? 0) === 1,
        'pr8r3-f: legacy NULL type/ID rows match stack member names and both hostname/Nautobot name consistently in queue & score',
        'stkSup='.($r3fStkAudit['reconciliationQueue']['suppressed_count'] ?? 0).' stkRack='.json_encode($r3fStkAudit['quality']['rack_placement'] ?? null).' hostSup='.($r3fHostAudit['reconciliationQueue']['suppressed_count'] ?? 0).' nbSup='.($r3fNbAudit['reconciliationQueue']['suppressed_count'] ?? 0).' hostAcc='.json_encode($r3fHostCatMap['device_identity'] ?? null).' nbAcc='.json_encode($r3fNbCatMap['device_identity'] ?? null)
    );

    // Test g: Every queue category except expiring_exception — load real queue, POST item's device/target_type/target_id/category, reload: item gone & suppressed_count +1.
    DB::table('nautobot_doc_exceptions')->delete();
    $mkGDev = static function (string $host, string $serial, string $ip, string $ver = '17.9.4a') use (&$pr1CreatedDeviceIds): Device {
        $dev = new Device();
        $dev->hostname = $host;
        $dev->sysName = explode('.', $host)[0];
        $dev->os = 'iosxe';
        $dev->ip = $ip;
        $dev->serial = $serial;
        $dev->version = $ver;
        $dev->status = 1;
        $dev->status_reason = '';
        $dev->save();
        $pr1CreatedDeviceIds[] = $dev->device_id;

        return $dev;
    };
    $gSerMiss = $mkGDev('r3g-sermiss.example.com', 'R3G-SN-MISS', '10.98.0.1');
    $gSerUnavail = $mkGDev('r3g-serunav.example.com', '', '10.98.0.2');
    $gRma = $mkGDev('r3g-rma.example.com', 'R3G-SN-NEW', '10.98.0.3');
    $gDup = $mkGDev('r3g-dup1.example.com', 'R3G-DUP-SN', '10.98.0.4');
    $gIpDiff = $mkGDev('r3g-ipdiff.example.com', 'R3G-SN-IP', '10.98.0.5');
    $gSwDiff = $mkGDev('r3g-swdiff.example.com', 'R3G-SN-SW', '10.98.0.6', '17.9.5a');
    $gStatus = $mkGDev('r3g-status.example.com', 'R3G-SN-ST', '10.98.0.7');
    $gShadow = $mkGDev('r3g-shadow.example.com', 'R3G-SN-SH', '10.98.0.8');
    $gAmb = $mkGDev('r3g-amb.example.com', '', '10.98.0.9');
    $nbExtraDevices = [
        ['id' => 'r3g-nb-sermiss', 'name' => 'r3g-sermiss.example.com', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'HQ'], 'rack' => ['name' => 'R1'], 'primary_ip4' => ['address' => '10.98.0.1/24'], 'serial' => ''],
        ['id' => 'r3g-nb-serunav', 'name' => 'r3g-serunav.example.com', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'HQ'], 'rack' => ['name' => 'R1'], 'primary_ip4' => ['address' => '10.98.0.2/24'], 'serial' => 'R3G-SN-UNAV'],
        ['id' => 'r3g-nb-rma', 'name' => 'r3g-rma.example.com', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'HQ'], 'rack' => ['name' => 'R1'], 'primary_ip4' => ['address' => '10.98.0.3/24'], 'serial' => 'R3G-SN-OLD'],
        ['id' => 'r3g-nb-dup1', 'name' => 'r3g-dup1.example.com', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'HQ'], 'rack' => ['name' => 'R1'], 'primary_ip4' => ['address' => '10.98.0.4/24'], 'serial' => 'R3G-DUP-SN'],
        ['id' => 'r3g-nb-dup2', 'name' => 'r3g-dup2.example.com', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'HQ'], 'rack' => ['name' => 'R1'], 'primary_ip4' => ['address' => '10.98.0.14/24'], 'serial' => 'R3G-DUP-SN'],
        ['id' => 'r3g-nb-ipdiff', 'name' => 'r3g-ipdiff.example.com', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'HQ'], 'rack' => ['name' => 'R1'], 'primary_ip4' => ['address' => '10.98.99.5/24'], 'serial' => 'R3G-SN-IP'],
        ['id' => 'r3g-nb-swdiff', 'name' => 'r3g-swdiff.example.com', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'HQ'], 'rack' => ['name' => 'R1'], 'primary_ip4' => ['address' => '10.98.0.6/24'], 'serial' => 'R3G-SN-SW', 'software_version' => ['version' => '17.9.1a']],
        ['id' => 'r3g-nb-status', 'name' => 'r3g-status.example.com', 'status' => ['name' => 'Decommissioning'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'HQ'], 'rack' => ['name' => 'R1'], 'primary_ip4' => ['address' => '10.98.0.7/24'], 'serial' => 'R3G-SN-ST'],
        ['id' => 'r3g-nb-amb1', 'name' => 'r3g-amb.example.com', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'HQ'], 'rack' => ['name' => 'R1'], 'primary_ip4' => ['address' => '10.98.0.29/24'], 'serial' => ''],
        ['id' => 'r3g-nb-amb2', 'name' => 'r3g-amb.example.com', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'DC2'], 'rack' => ['name' => 'R1'], 'primary_ip4' => ['address' => '10.98.0.39/24'], 'serial' => ''],
        ['id' => 'r3g-nb-gap', 'name' => 'r3g-gap.example.com', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'HQ'], 'rack' => null, 'primary_ip4' => null, 'serial' => 'R3G-SN-GAP'],
    ];
    Cache::flush();
    $gFleetCats = [
        'serial_missing_in_nautobot',
        'serial_unavailable_snmp',
        'hardware_replacement_suspected',
        'duplicate_serial',
        'primary_ip_mismatch',
        'software_version_mismatch',
        'monitoring_gap',
        'missing_in_nautobot',
        'ambiguous_match',
        'rack_missing',
        'ip_missing',
        'status_reconciliation',
    ];
    $r3gErrors = [];
    foreach ($gFleetCats as $gCat) {
        $gBefore = app(\LibreNMS\Plugins\Nautobot\Services\NautobotDataService::class)->fleetOverview(true);
        $gBeforeQ = $gBefore['audit']['reconciliationQueue'] ?? [];
        $gSupBefore = (int) ($gBeforeQ['suppressed_count'] ?? 0);
        $gItem = null;
        foreach ($gBeforeQ['items'] ?? [] as $it) {
            if (($it['issue_type'] ?? '') === $gCat) {
                $gItem = $it;
                break;
            }
        }
        if ($gItem === null) {
            $r3gErrors[] = $gCat.':missing_in_queue';
            continue;
        }
        $gRes = $send('POST', '/plugin/nautobot/exception', ['Content-Type' => 'application/json'], (string) json_encode([
            'target' => (string) ($gItem['device'] ?? ''),
            'target_type' => (string) ($gItem['target_type'] ?? ''),
            'target_id' => (string) ($gItem['target_id'] ?? ''),
            'category' => $gCat,
            'reason' => 'pr8r3-g accept '.$gCat,
        ]), $admin);
        $gAfter = app(\LibreNMS\Plugins\Nautobot\Services\NautobotDataService::class)->fleetOverview(true);
        $gAfterQ = $gAfter['audit']['reconciliationQueue'] ?? [];
        $gSupAfter = (int) ($gAfterQ['suppressed_count'] ?? 0);
        $gStillKeys = array_column($gAfterQ['items'] ?? [], 'issue_key');
        if ($gRes->getStatusCode() !== 200 || in_array($gItem['issue_key'] ?? '', $gStillKeys, true) || $gSupAfter !== $gSupBefore + 1) {
            $r3gErrors[] = $gCat.':status='.$gRes->getStatusCode().':sup='.$gSupBefore.'->'.$gSupAfter;
        }
    }
    // Also verify other_difference round-trips cleanly via POST + buildReconciliationQueue().
    $gOtherQ = \LibreNMS\Plugins\Nautobot\Services\NautobotDataService::buildReconciliationQueue([
        'driftDevices' => [[
            'device_id' => $gSerMiss->device_id,
            'nautobot_id' => 'r3g-nb-sermiss',
            'hostname' => 'r3g-sermiss.example.com',
            'nautobot_name' => 'r3g-sermiss.example.com',
            'location' => 'HQ',
            'region' => 'Unassigned',
            'responsible' => '',
            'issue_types' => ['custom_unknown_drift'],
            'drifts' => [['field' => 'Custom', 'category' => 'custom_unknown_drift', 'nautobot' => 'a', 'librenms' => 'b']],
        ]],
    ]);
    $gOtherItem = $gOtherQ['items'][0] ?? null;
    if ($gOtherItem === null) {
        $r3gErrors[] = 'other_difference:missing_in_queue';
    } else {
        $gOtherRes = $send('POST', '/plugin/nautobot/exception', ['Content-Type' => 'application/json'], (string) json_encode([
            'target' => (string) ($gOtherItem['device'] ?? ''),
            'target_type' => (string) ($gOtherItem['target_type'] ?? ''),
            'target_id' => (string) ($gOtherItem['target_id'] ?? ''),
            'category' => 'other_difference',
            'reason' => 'pr8r3-g accept other_difference',
        ]), $admin);
        $gOtherAfter = \LibreNMS\Plugins\Nautobot\Services\NautobotDataService::buildReconciliationQueue([
            'driftDevices' => [[
                'device_id' => $gSerMiss->device_id,
                'nautobot_id' => 'r3g-nb-sermiss',
                'hostname' => 'r3g-sermiss.example.com',
                'nautobot_name' => 'r3g-sermiss.example.com',
                'location' => 'HQ',
                'region' => 'Unassigned',
                'responsible' => '',
                'issue_types' => ['custom_unknown_drift'],
                'drifts' => [['field' => 'Custom', 'category' => 'custom_unknown_drift', 'nautobot' => 'a', 'librenms' => 'b']],
            ]],
            'docAssessment' => ['exceptions' => \LibreNMS\Plugins\Nautobot\Services\DocumentationScoreStore::listExceptions()],
        ]);
        if ($gOtherRes->getStatusCode() !== 200 || count($gOtherAfter['items'] ?? []) !== 0 || (int) ($gOtherAfter['suppressed_count'] ?? 0) !== 1) {
            $r3gErrors[] = 'other_difference:status='.$gOtherRes->getStatusCode().':sup='.($gOtherAfter['suppressed_count'] ?? 0);
        }
    }
    $nbExtraDevices = [];
    DB::table('nautobot_doc_exceptions')->delete();
    $check(
        $r3gErrors === [],
        'pr8r3-g: every queue category except expiring_exception accepts its real item, removes it on reload, and increments suppressed_count by 1',
        'errors='.json_encode($r3gErrors)
    );

    // Test m4: Editing serial -> rack on a stack member converts stored target to stack;
    // pre-existing member-ID rows for rack_missing also hide the stack queue item and exclude score.
    DB::table('nautobot_doc_exceptions')->delete();
    $m4Lnms = new Device();
    $m4Lnms->hostname = 'r3m4-sw1.example.com';
    $m4Lnms->sysName = 'r3m4-sw1';
    $m4Lnms->os = 'iosxe';
    $m4Lnms->serial = 'R3M4SN1';
    $m4Lnms->status_reason = '';
    $m4Lnms->save();
    $pr1CreatedDeviceIds[] = $m4Lnms->device_id;
    $m4NbDevices = [
        ['id' => '34010000-0000-4000-8000-000000003401', 'name' => 'r3m4-sw1.example.com', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'M4Site'], 'rack' => null, 'primary_ip4' => ['address' => '10.97.9.1/24'], 'serial' => '', 'virtual_chassis' => ['id' => 'm4-vc-1', 'name' => 'stack-m4']],
        ['id' => '34020000-0000-4000-8000-000000003402', 'name' => 'r3m4-sw2.example.com', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'M4Site'], 'rack' => null, 'primary_ip4' => null, 'serial' => 'R3M4SN2', 'virtual_chassis' => ['id' => 'm4-vc-1', 'name' => 'stack-m4']],
    ];
    $nbExtraDevices = $m4NbDevices;
    Cache::flush();
    $m4SerPost = $send('POST', '/plugin/nautobot/exception', ['Content-Type' => 'application/json'], (string) json_encode([
        'target' => 'r3m4-sw1.example.com',
        'target_type' => 'nautobot_device',
        'target_id' => '34010000-0000-4000-8000-000000003401',
        'category' => 'serial_missing_in_nautobot',
        'reason' => 'Initial serial acceptance',
    ]), $admin);
    $m4SerBody = json_decode((string) $m4SerPost->getContent(), true);
    $m4ExcId = (string) ($m4SerBody['exception']['id'] ?? '');
    $m4EditPost = $send('POST', '/plugin/nautobot/exception', ['Content-Type' => 'application/json'], (string) json_encode([
        'id' => $m4ExcId,
        'target' => 'r3m4-sw1.example.com',
        'target_type' => 'nautobot_device',
        'target_id' => '34010000-0000-4000-8000-000000003401',
        'category' => 'rack_missing',
        'reason' => 'Converted to rack exception',
    ]), $admin);
    $m4Row = DB::table('nautobot_doc_exceptions')->where('id', $m4ExcId)->first();
    $m4After = \LibreNMS\Plugins\Nautobot\Services\NautobotDataService::buildFleetAudit($m4NbDevices, [$m4Lnms], $nbUrl);
    $m4StillRack = array_values(array_filter(
        $m4After['reconciliationQueue']['items'] ?? [],
        static fn (array $it): bool => ($it['issue_type'] ?? '') === 'rack_missing' && ($it['target_id'] ?? '') === 'm4-vc-1'
    ));

    // Also test a pre-existing round-2 row stored with member nautobot_device UUID for rack_missing.
    DB::table('nautobot_doc_exceptions')->delete();
    DB::table('nautobot_doc_exceptions')->insert([
        'id' => 'm4-legacy-member-id',
        'target' => 'r3m4-sw2.example.com',
        'target_type' => 'nautobot_device',
        'target_id' => '34020000-0000-4000-8000-000000003402',
        'category' => 'rack_missing',
        'reason' => 'Round-2 member ID row',
        'owner' => 'admin',
        'expires_at' => null,
        'created_at' => '2027-01-01',
    ]);
    $m4MemAudit = \LibreNMS\Plugins\Nautobot\Services\NautobotDataService::buildFleetAudit($m4NbDevices, [$m4Lnms], $nbUrl);
    $m4MemStillRack = array_values(array_filter(
        $m4MemAudit['reconciliationQueue']['items'] ?? [],
        static fn (array $it): bool => ($it['issue_type'] ?? '') === 'rack_missing' && ($it['target_id'] ?? '') === 'm4-vc-1'
    ));
    $nbExtraDevices = [];
    DB::table('nautobot_doc_exceptions')->delete();
    $check(
        $m4SerPost->getStatusCode() === 200
        && $m4EditPost->getStatusCode() === 200
        && $m4Row !== null
        && ($m4Row->target_type ?? '') === 'stack'
        && ($m4Row->target_id ?? '') === 'm4-vc-1'
        && $m4StillRack === []
        && ($m4After['quality']['rack_placement'] ?? null) === 100
        && $m4MemStillRack === []
        && (int) ($m4MemAudit['reconciliationQueue']['suppressed_count'] ?? 0) === 1
        && ($m4MemAudit['quality']['rack_placement'] ?? null) === 100,
        'pr8r3-m4: editing serial->rack on stack member converts row to stack, and round-2 member-ID rows hide the stack item consistently',
        'edit='.$m4EditPost->getStatusCode().' type='.($m4Row->target_type ?? 'null').' id='.($m4Row->target_id ?? 'null').' still='.count($m4StillRack).' rack='.json_encode($m4After['quality']['rack_placement'] ?? null).' memStill='.count($m4MemStillRack).' memSup='.($m4MemAudit['reconciliationQueue']['suppressed_count'] ?? 0).' memRack='.json_encode($m4MemAudit['quality']['rack_placement'] ?? null)
    );

    // Test i: Unmonitored stack with no rack/IP -> 3 problems, device_count = 1;
    // monitored stack with serial problem + no rack -> device_count = 1.
    $r3iUnmonNb = [
        ['id' => 'r3i-u1', 'name' => 'r3i-u-1', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'R3ISite'], 'rack' => null, 'primary_ip4' => null, 'serial' => 'R3IU1', 'virtual_chassis' => ['id' => 'r3i-vc-u', 'name' => 'stack-u']],
        ['id' => 'r3i-u2', 'name' => 'r3i-u-2', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'R3ISite'], 'rack' => null, 'primary_ip4' => null, 'serial' => 'R3IU2', 'virtual_chassis' => ['id' => 'r3i-vc-u', 'name' => 'stack-u']],
    ];
    $r3iUnmonAudit = \LibreNMS\Plugins\Nautobot\Services\NautobotDataService::buildFleetAudit($r3iUnmonNb, [], $nbUrl, ['exceptions' => ['all' => []]]);

    $r3iMonLnms = new Device();
    $r3iMonLnms->hostname = 'r3i-m-2.example.com';
    $r3iMonLnms->sysName = 'r3i-m-2';
    $r3iMonLnms->os = 'iosxe';
    $r3iMonLnms->serial = 'R3IM2SN';
    $r3iMonLnms->status_reason = '';
    $r3iMonLnms->save();
    $pr1CreatedDeviceIds[] = $r3iMonLnms->device_id;
    $r3iMonNb = [
        ['id' => 'r3i-m1', 'name' => 'r3i-m-1.example.com', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'R3ISite'], 'rack' => null, 'primary_ip4' => ['address' => '10.97.6.1/24'], 'serial' => 'R3IM1SN', 'virtual_chassis' => ['id' => 'r3i-vc-m', 'name' => 'stack-m']],
        ['id' => 'r3i-m2', 'name' => 'r3i-m-2.example.com', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'R3ISite'], 'rack' => null, 'primary_ip4' => null, 'serial' => '', 'virtual_chassis' => ['id' => 'r3i-vc-m', 'name' => 'stack-m']],
    ];
    $r3iMonAudit = \LibreNMS\Plugins\Nautobot\Services\NautobotDataService::buildFleetAudit($r3iMonNb, [$r3iMonLnms], $nbUrl, ['exceptions' => ['all' => []]]);
    $check(
        count($r3iUnmonAudit['reconciliationQueue']['items'] ?? []) === 3
        && (int) ($r3iUnmonAudit['reconciliationQueue']['device_count'] ?? 0) === 1
        && (int) ($r3iMonAudit['reconciliationQueue']['device_count'] ?? 0) === 1,
        'pr8r3-i: unmonitored stack (3 problems) and monitored stack (serial + rack) each count as device_count = 1',
        'unmonItems='.count($r3iUnmonAudit['reconciliationQueue']['items'] ?? []).' unmonDev='.($r3iUnmonAudit['reconciliationQueue']['device_count'] ?? -1).' monDev='.($r3iMonAudit['reconciliationQueue']['device_count'] ?? -1)
    );

    // Test j: All eligible accepted -> fleet & site rack score = 100; site with only a patch panel -> null.
    $r3jNb = [
        ['id' => 'r3j-sw-1', 'name' => 'r3j-sw-1', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => ['name' => 'R3JSite'], 'rack' => null, 'primary_ip4' => ['address' => '10.97.7.1/24'], 'serial' => 'R3JSN1'],
        ['id' => 'r3j-pp-1', 'name' => 'r3j-pp-1', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Patch Panel'], 'location' => ['name' => 'R3JPatchOnly'], 'rack' => null, 'primary_ip4' => null, 'serial' => ''],
    ];
    $r3jAudit = \LibreNMS\Plugins\Nautobot\Services\NautobotDataService::buildFleetAudit($r3jNb, [], $nbUrl, [
        'exceptions' => ['all' => [[
            'id' => 'r3j-exc-1', 'target' => 'r3j-sw-1', 'target_type' => 'nautobot_device', 'target_id' => 'r3j-sw-1',
            'category' => 'rack_missing', 'category_key' => 'rack_missing', 'status' => 'active',
        ]]],
    ]);
    $r3jSites = [];
    foreach ($r3jAudit['siteScores'] ?? [] as $ss) {
        $r3jSites[$ss['site']] = $ss;
    }
    $check(
        ($r3jAudit['quality']['rack_placement'] ?? null) === 100
        && ($r3jSites['R3JSite']['rack_pct'] ?? null) === 100
        && array_key_exists('rack_pct', $r3jSites['R3JPatchOnly'] ?? [])
        && $r3jSites['R3JPatchOnly']['rack_pct'] === null
        && $r3jSites['R3JPatchOnly']['ip_pct'] === null,
        'pr8r3-j: all eligible devices accepted gives 100% fleet & site score; patch-panel-only site stays null',
        'fleetRack='.json_encode($r3jAudit['quality']['rack_placement'] ?? null).' sites='.json_encode($r3jSites)
    );

    // Test k: Device without location + "Unassigned" rack exception -> hidden in queue and excluded from score.
    DB::table('nautobot_doc_exceptions')->delete();
    $nbExtraDevices = [
        ['id' => 'r3k-sw-1', 'name' => 'r3k-noloc-sw', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch'], 'location' => null, 'rack' => null, 'primary_ip4' => ['address' => '10.97.8.1/24'], 'serial' => 'R3KSN1'],
    ];
    Cache::flush();
    $r3kPost = $send('POST', '/plugin/nautobot/exception', ['Content-Type' => 'application/json'], (string) json_encode([
        'target' => 'Unassigned',
        'category' => 'rack_missing',
        'reason' => 'Unassigned site rack exception',
    ]), $admin);
    $r3kAudit = \LibreNMS\Plugins\Nautobot\Services\NautobotDataService::buildFleetAudit($nbExtraDevices, [], $nbUrl);
    $r3kSite = $r3kAudit['siteScores'][0] ?? [];
    $check(
        $r3kPost->getStatusCode() === 200
        && (int) ($r3kAudit['reconciliationQueue']['suppressed_count'] ?? 0) === 1
        && ($r3kAudit['quality']['rack_placement'] ?? null) === 100
        && ($r3kSite['rack_pct'] ?? null) === 100,
        'pr8r3-k: device without location hidden by "Unassigned" rack exception and excluded from score',
        "status={$r3kPost->getStatusCode()} sup=".($r3kAudit['reconciliationQueue']['suppressed_count'] ?? 0).' rack='.json_encode($r3kAudit['quality']['rack_placement'] ?? null).' site='.json_encode($r3kSite)
    );
    $nbExtraDevices = [];
    DB::table('nautobot_doc_exceptions')->delete();

    echo "\n=== PR 3: When Nautobot is slow or down ===\n";

    // pr3-1: ConnectionException opens circuit breaker immediately without retrying;
    // alertContext uses cache first and never blocks alerting.
    Cache::forget('nautobot.circuit_breaker');
    $pr3ConnHits = 0;
    $pr3BreakerClient = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient('https://pr3-down.invalid', 'pr3-tok', true, 2, 1);
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (ClientRequest $req) use (&$pr3ConnHits) {
        $pr3ConnHits++;
        throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: Connection timed out');
    });
    $pr3ConnRes = $pr3BreakerClient->get('/api/dcim/devices/');
    $pr3Circ = $pr3BreakerClient->circuitState();
    $check(
        $pr3ConnRes['ok'] === false && $pr3ConnHits === 1 && ! empty($pr3Circ['open']),
        'pr3-1a: ConnectionException opens circuit breaker on first failure without retrying',
        "hits={$pr3ConnHits} open=".json_encode($pr3Circ['open'] ?? false)
    );
    Cache::forget('nautobot.circuit_breaker');
    // Alert context reads cached device data with 0 HTTP calls.
    $pr3AlertHits = 0;
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function () use (&$pr3AlertHits) {
        $pr3AlertHits++;

        return Http::response([], 500);
    });
    Cache::put('nautobot.device.'.$d1->device_id, [
        'found' => true,
        'device' => ['name' => 'sw-alpha', 'location' => 'HQ', 'rack' => 'R1', 'role' => 'Switch', 'status' => 'Active', 'ui_url' => ''],
        'goldenConfig' => ['installed' => true, 'state' => 'ok', 'compliant' => true, 'summary' => ['total' => 1, 'compliant' => 1, 'non_compliant' => 0], 'items' => []],
    ], 120);
    $pr3AlertCtx = \LibreNMS\Plugins\Nautobot\Services\NautobotDataService::alertContextForDeviceId($d1->device_id);
    $check(
        $pr3AlertHits === 0 && ! empty($pr3AlertCtx['found']) && ($pr3AlertCtx['location'] ?? '') === 'HQ',
        'pr3-1b: alertContext uses cached device data first with 0 HTTP requests',
        "hits={$pr3AlertHits} found=".json_encode($pr3AlertCtx['found'] ?? false)
    );
    Cache::forget('nautobot.device.'.$d1->device_id);

    // pr3-2: Proxy next URL with different scheme/host requests configured baseUrl only (token never leaks).
    $pr3ProxyUrls = [];
    $pr3ProxyClient = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient('https://nb-configured.test', 'pr3-secret-tok', true, 5, 2);
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (ClientRequest $req) use (&$pr3ProxyUrls) {
        $pr3ProxyUrls[] = $req->url();
        if (str_contains($req->url(), 'offset=2')) {
            return Http::response(['count' => 3, 'next' => null, 'results' => [['id' => '3']]], 200);
        }

        return Http::response(['count' => 3, 'next' => 'http://internal-proxy.local/api/dcim/devices/?limit=2&offset=2', 'results' => [['id' => '1'], ['id' => '2']]], 200);
    });
    $pr3Paged = $pr3ProxyClient->listAll('/api/dcim/devices/', ['limit' => 2]);
    $check(
        count($pr3Paged['items']) === 3
        && ! $pr3Paged['truncated']
        && count($pr3ProxyUrls) === 2
        && str_starts_with($pr3ProxyUrls[1], 'https://nb-configured.test/api/dcim/devices/'),
        'pr3-2: pagination follows proxy next URL using configured base URL and same path only',
        'urls='.json_encode($pr3ProxyUrls).' count='.count($pr3Paged['items'])
    );

    // pr3-3: Golden Config distinguishes ok / not_installed / no_permission / failed, reads all pages,
    // and only reports compliant=true when complete.
    $pr3GcClient = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient('https://nb-gc.test', 'tok', true, 5, 2);
    $pr3GcMode = '403';
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (ClientRequest $req) use (&$pr3GcMode) {
        if ($pr3GcMode === '403') {
            return Http::response(['detail' => 'Forbidden'], 403);
        }
        if ($pr3GcMode === '500') {
            return Http::response(['detail' => 'Boom'], 500);
        }
        if ($pr3GcMode === 'partial') {
            if (str_contains($req->url(), 'offset=1')) {
                return Http::response(['detail' => 'Boom page 2'], 500);
            }

            return Http::response(['count' => 2, 'next' => 'https://nb-gc.test/api/plugins/golden-config/config-compliance/?offset=1', 'results' => [['compliance' => true, 'rule' => ['name' => 'r1', 'feature' => ['name' => 'NTP']]]]], 200);
        }

        return Http::response(['count' => 1, 'next' => null, 'results' => [['compliance' => true, 'rule' => ['name' => 'r1', 'feature' => ['name' => 'NTP']]]]], 200);
    });
    $pr3GcRef = new ReflectionMethod(\LibreNMS\Plugins\Nautobot\Services\NautobotDataService::class, 'fetchGoldenConfig');
    $pr3GcRef->setAccessible(true);
    $pr3GcSvc = new \LibreNMS\Plugins\Nautobot\Services\NautobotDataService($pr3GcClient, new \LibreNMS\Plugins\Nautobot\Services\DeviceMatcher($pr3GcClient));
    $gc403 = $pr3GcRef->invoke($pr3GcSvc, 'dev-uuid-1', 'https://nb-gc.test');
    $pr3GcMode = '500';
    Cache::forget('nautobot.circuit_breaker');
    $gc500 = $pr3GcRef->invoke($pr3GcSvc, 'dev-uuid-1', 'https://nb-gc.test');
    $pr3GcMode = 'partial';
    Cache::forget('nautobot.circuit_breaker');
    $gcPartial = $pr3GcRef->invoke($pr3GcSvc, 'dev-uuid-1', 'https://nb-gc.test');
    $pr3GcMode = 'ok';
    Cache::forget('nautobot.circuit_breaker');
    $gcOk = $pr3GcRef->invoke($pr3GcSvc, 'dev-uuid-1', 'https://nb-gc.test');
    $check(
        ($gc403['state'] ?? '') === 'no_permission'
        && ($gc500['state'] ?? '') === 'failed'
        && array_key_exists('compliant', $gcPartial) && $gcPartial['compliant'] === null
        && ($gcOk['state'] ?? '') === 'ok' && ($gcOk['compliant'] ?? false) === true,
        'pr3-3: Golden Config distinguishes no_permission/failed/incomplete/ok and is Compliant only when complete',
        json_encode(['403' => $gc403['state'] ?? null, '500' => $gc500['state'] ?? null, 'partial' => $gcPartial['compliant'] ?? null, 'ok' => $gcOk['compliant'] ?? null])
    );

    // pr3-4: Port cache versioned per device, cleared by forgetDeviceCache(), stores refresh=1, and surfaces interface-list failure.
    $pr3PortObj = Port::query()->where('device_id', $d1->device_id)->first();
    $pr3PortClient = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient('https://nb-port.test', 'tok', true, 5, 2);
    $pr3PortSvc = new \LibreNMS\Plugins\Nautobot\Services\NautobotDataService($pr3PortClient, new \LibreNMS\Plugins\Nautobot\Services\DeviceMatcher($pr3PortClient));
    $pr3PortFail = true;
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (ClientRequest $req) use (&$pr3PortFail, $d1Uuid, $pr3PortObj) {
        $p = (string) parse_url($req->url(), PHP_URL_PATH);
        if ($p === '/api/dcim/devices/') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => $d1Uuid, 'name' => 'sw-alpha', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch']]]], 200);
        }
        if ($p === '/api/dcim/interfaces/') {
            return $pr3PortFail
                ? Http::response(['detail' => 'Interface endpoint down'], 500)
                : Http::response(['count' => 1, 'next' => null, 'results' => [['id' => 'if-1', 'name' => (string) ($pr3PortObj->ifName ?? '1/1/1'), 'type' => ['value' => '1000base-t', 'label' => '1GE'], 'enabled' => true]]], 200);
        }

        return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
    });
    Cache::forget('nautobot.circuit_breaker');
    $pr3PortSvc->forgetDeviceCache($d1->device_id);
    $pResErr = $pr3PortSvc->forPort($d1, $pr3PortObj, false);
    $pr3PortFail = false;
    Cache::forget('nautobot.circuit_breaker');
    $pResFresh = $pr3PortSvc->forPort($d1, $pr3PortObj, true);
    $pr3PortSvc->forgetDeviceCache($d1->device_id);
    $check(
        ! empty($pResErr['interface_list_failed']) && ! empty($pResErr['error'])
        && empty($pResFresh['error']) && ! empty($pResFresh['found_interface']),
        'pr3-4: forPort surfaces interface list failure, stores refresh=1, and forgetDeviceCache bumps per-device port cache version',
        json_encode(['err' => $pResErr['error'] ?? null, 'failedFlag' => $pResErr['interface_list_failed'] ?? false, 'freshOk' => $pResFresh['found_interface'] ?? false])
    );

    // pr3-5: fetchContextAndGroups avoids 50 per-device HTTP calls.
    $pr3DgCalls = 0;
    $pr3DgClient = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient('https://nb-dg.test', 'tok', true, 5, 2);
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (ClientRequest $req) use (&$pr3DgCalls) {
        $pr3DgCalls++;
        $p = (string) parse_url($req->url(), PHP_URL_PATH);
        if (str_starts_with($p, '/api/dcim/devices/dev-dg-')) {
            return Http::response(['id' => 'dev-dg-1', 'config_context' => ['ntp' => ['10.0.0.1']]], 200);
        }
        if ($p === '/api/extras/dynamic-groups/') {
            $groups = [];
            for ($i = 1; $i <= 15; $i++) {
                $groups[] = ['id' => 'dg-'.$i, 'name' => 'Group '.$i];
            }

            return Http::response(['count' => 15, 'next' => null, 'results' => $groups], 200);
        }
        if ($p === '/api/dcim/devices/') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => 'dev-dg-1']]], 200);
        }

        return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
    });
    $pr3DgRef = new ReflectionMethod(\LibreNMS\Plugins\Nautobot\Services\NautobotDataService::class, 'fetchContextAndGroups');
    $pr3DgRef->setAccessible(true);
    $pr3DgSvc = new \LibreNMS\Plugins\Nautobot\Services\NautobotDataService($pr3DgClient, new \LibreNMS\Plugins\Nautobot\Services\DeviceMatcher($pr3DgClient));
    $pr3DgSvc->buildDynamicGroupsCache('https://nb-dg.test');
    $pr3DgCallsAfterBuild = $pr3DgCalls;
    $pr3DgOut1 = $pr3DgRef->invoke($pr3DgSvc, 'dev-dg-1', 'https://nb-dg.test');
    $pr3DgCallsFirst = $pr3DgCalls - $pr3DgCallsAfterBuild;
    $pr3DgOut2 = $pr3DgRef->invoke($pr3DgSvc, 'dev-dg-2', 'https://nb-dg.test');
    $pr3DgCallsSecond = $pr3DgCalls - $pr3DgCallsAfterBuild - $pr3DgCallsFirst;
    $check(
        $pr3DgCallsFirst === 1 && $pr3DgCallsSecond === 1 && count($pr3DgOut1['dynamic_groups'] ?? []) === 15,
        'pr3-5: fetchContextAndGroups reads pre-built dynamic group cache (1 call per device)',
        "build={$pr3DgCallsAfterBuild} first={$pr3DgCallsFirst} second={$pr3DgCallsSecond} groups=".count($pr3DgOut1['dynamic_groups'] ?? [])
    );

    // pr3-6: fetchDeviceJobResults scans up to 5 pages and reports "in the latest N jobs".
    $pr3JobPages = 0;
    $pr3JobClient = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient('https://nb-jobs.test', 'tok', true, 5, 2);
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (ClientRequest $req) use (&$pr3JobPages) {
        $pr3JobPages++;
        parse_str((string) parse_url($req->url(), PHP_URL_QUERY), $q);
        $off = (int) ($q['offset'] ?? 0);
        $items = [];
        for ($i = 0; $i < 40; $i++) {
            $idx = $off + $i;
            $items[] = ['id' => 'jr-'.$idx, 'name' => $idx === 190 ? 'Match job dev-job-uuid' : 'Other job '.$idx, 'status' => ['value' => 'SUCCESS'], 'user' => ['username' => 'admin']];
        }
        $next = $pr3JobPages < 6 ? 'https://nb-jobs.test/api/extras/job-results/?limit=40&offset='.($off + 40) : null;

        return Http::response(['count' => 240, 'next' => $next, 'results' => $items], 200);
    });
    $pr3JobRef = new ReflectionMethod(\LibreNMS\Plugins\Nautobot\Services\NautobotDataService::class, 'fetchDeviceJobResults');
    $pr3JobRef->setAccessible(true);
    $pr3JobSvc = new \LibreNMS\Plugins\Nautobot\Services\NautobotDataService($pr3JobClient, new \LibreNMS\Plugins\Nautobot\Services\DeviceMatcher($pr3JobClient));
    $pr3JobOut = $pr3JobRef->invoke($pr3JobSvc, ['id' => 'dev-job-uuid', 'name' => 'sw-job'], 'https://nb-jobs.test');
    $check(
        $pr3JobPages === 5 && ($pr3JobOut['scanned_count'] ?? 0) === 200 && str_contains((string) ($pr3JobOut['note'] ?? ''), 'in the latest 200 jobs'),
        'pr3-6: fetchDeviceJobResults scans up to 5 pages (200 jobs) and reports "in the latest N jobs"',
        "pages={$pr3JobPages} scanned=".($pr3JobOut['scanned_count'] ?? -1).' note='.json_encode($pr3JobOut['note'] ?? '')
    );

    // pr3-7: Saving a new Nautobot host without a new token is rejected (never reuses old token);
    // saving a new host WITH a new token clears old-host caches and bumps host_ver.
    $setPluginSettings();
    $pr3OldHash = sha1($nbUrl);
    Cache::put('nautobot.fleet.overview', ['old' => 1], 300);
    Cache::put('nautobot.version.'.$pr3OldHash, '2.4.0', 300);
    Cache::put('nautobot.host_ver', 1, 300);
    $pr3SaveRes = $send('POST', '/plugin/nautobot/settings', ['Content-Type' => 'application/json'], (string) json_encode([
        'url' => 'https://other-nautobot.example.com',
        'token' => '',
        'verify_ssl' => '1',
    ]), $admin);
    $pr3AfterUrl = (string) SettingsStore::all(true)['url'];
    $pr3SaveOkRes = $send('POST', '/plugin/nautobot/settings', ['Content-Type' => 'application/json'], (string) json_encode([
        'url' => 'https://other-nautobot.example.com',
        'token' => 'new-host-tok-12345',
        'verify_ssl' => '1',
    ]), $admin);
    $pr3NewUrl = (string) SettingsStore::all(true)['url'];
    $pr3OldFleetCleared = Cache::get('nautobot.fleet.overview') === null && Cache::get('nautobot.version.'.$pr3OldHash) === null;
    $pr3HostVerBumped = (int) Cache::get('nautobot.host_ver', 1) >= 2;
    $setPluginSettings();
    $check(
        $pr3SaveRes->getStatusCode() === 302 && $pr3AfterUrl === $nbUrl
        && $pr3SaveOkRes->getStatusCode() === 302 && $pr3NewUrl === 'https://other-nautobot.example.com'
        && $pr3OldFleetCleared && $pr3HostVerBumped,
        'pr3-7: changing Nautobot URL requires a new token and clears old-host caches when saved',
        "noTokStatus={$pr3SaveRes->getStatusCode()} url={$pr3AfterUrl} okUrl={$pr3NewUrl} cleared=".json_encode($pr3OldFleetCleared).' bumped='.json_encode($pr3HostVerBumped)
    );

    // pr3-8: Console command stops with a clear message when plugin is disabled.
    DB::table('plugins')->where('plugin_name', 'nautobot')->update(['plugin_active' => 0]);
    $pr3DisCode = Artisan::call('nautobot:import-legacy-state');
    $pr3DisOut = (string) Artisan::output();
    DB::table('plugins')->where('plugin_name', 'nautobot')->update(['plugin_active' => 1]);
    $check(
        $pr3DisCode !== 0 && stripos($pr3DisOut, 'disabled') !== false,
        'pr3-8: nautobot:* commands stop with a clear message when the plugin is disabled',
        "code={$pr3DisCode} out=".json_encode(trim($pr3DisOut))
    );

    // pr3-10: createNautobotDeviceFromProposal refuses duplicate active device with same name & location.
    $pr3ImpClient = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient('https://nb-imp.test', 'tok', true, 5, 2);
    $pr3PostHit = false;
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (ClientRequest $req) use (&$pr3PostHit) {
        if ($req->method() === 'POST' && str_contains($req->url(), '/api/dcim/devices/')) {
            $pr3PostHit = true;

            return Http::response(['id' => 'should-not-create'], 201);
        }

        return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => 'dup-active-1', 'name' => 'sw-dup-imp', 'status' => ['name' => 'Active']]]], 200);
    });
    $pr3ImpSvc = new \LibreNMS\Plugins\Nautobot\Services\NautobotDataService($pr3ImpClient, new \LibreNMS\Plugins\Nautobot\Services\DeviceMatcher($pr3ImpClient));
    $pr3ImpRes = $pr3ImpSvc->createNautobotDeviceFromProposal($d1, [
        'name' => 'sw-dup-imp',
        'device_type' => 'dt-1',
        'role' => 'Switch',
        'location' => 'HQ',
    ]);
    $check(
        $pr3ImpRes['ok'] === false && ! $pr3PostHit && stripos((string) ($pr3ImpRes['message'] ?? ''), 'already exists') !== false,
        'pr3-10: createNautobotDeviceFromProposal refuses to create duplicate active device at same name & location',
        json_encode($pr3ImpRes)
    );

    // pr3-11: Per-command task status records counts, sanitizes secrets, detects Stopped & Never run.
    DB::table('nautobot_task_runs')->delete();
    \LibreNMS\Plugins\Nautobot\Services\ApiMetricsStore::recordTaskRun('nautobot:sync-status', [
        'started_at' => '2027-01-01T00:00:00Z',
        'finished_at' => '2027-01-01T00:00:10Z',
        'ok' => false,
        'counts' => ['muted' => 3, 'errors' => 1],
        'error' => 'Auth failed with Token super-secret-xyz and Bearer abc123',
    ]);
    $pr3Tasks = \LibreNMS\Plugins\Nautobot\Services\ApiMetricsStore::taskStatuses(strtotime('2027-01-01T10:00:00Z'));
    $pr3TaskMap = array_column($pr3Tasks, null, 'task');
    $check(
        ($pr3TaskMap['nautobot:sync-status']['state'] ?? '') === 'stopped'
        && ! str_contains((string) ($pr3TaskMap['nautobot:sync-status']['error'] ?? ''), 'super-secret-xyz')
        && ! str_contains((string) ($pr3TaskMap['nautobot:sync-status']['error'] ?? ''), 'abc123')
        && ($pr3TaskMap['nautobot:record-changes']['state'] ?? '') === 'never_run',
        'pr3-11: ApiMetricsStore tracks per-command task status, sanitizes secrets, and flags Stopped & Never run',
        json_encode(['sync' => $pr3TaskMap['nautobot:sync-status'] ?? null, 'rec' => $pr3TaskMap['nautobot:record-changes'] ?? null])
    );

    // === PR 3 Round 2 regression tests (Claude review items 1-18) ===
    Cache::forget('nautobot.circuit_breaker');
    Cache::put('nautobot.host_ver', 1, 300);

    // pr3r2-1a: Alert context uses .stale copy with 0 HTTP requests when fresh cache is empty.
    $r2StaleHits = 0;
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function () use (&$r2StaleHits) {
        $r2StaleHits++;

        return Http::response([], 500);
    });
    $r2DevKey = \LibreNMS\Plugins\Nautobot\Services\NautobotDataService::deviceCacheKey($d1->device_id);
    Cache::forget($r2DevKey);
    Cache::put($r2DevKey.'.stale', [
        'found' => true,
        'device' => ['name' => 'sw-alpha', 'location' => 'STALE-SITE', 'rack' => 'R9', 'role' => 'Switch', 'status' => 'Active', 'ui_url' => ''],
        'goldenConfig' => ['installed' => false, 'state' => 'not_installed', 'compliant' => null, 'summary' => ['total' => 0, 'compliant' => 0, 'non_compliant' => 0], 'items' => []],
    ], 600);
    $r2AlertClient = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient('https://nb-r2.test', 'tok', true, 10, 2);
    $r2AlertSvc = new \LibreNMS\Plugins\Nautobot\Services\NautobotDataService($r2AlertClient, new \LibreNMS\Plugins\Nautobot\Services\DeviceMatcher($r2AlertClient));
    $r2StaleCtx = $r2AlertSvc->buildAlertContext($d1);
    Cache::forget($r2DevKey.'.stale');
    $check(
        $r2StaleHits === 0 && ! empty($r2StaleCtx['found']) && ($r2StaleCtx['location'] ?? '') === 'STALE-SITE',
        'pr3r2-1a: buildAlertContext uses .stale copy with 0 HTTP requests when fresh cache misses',
        "hits={$r2StaleHits} loc=".json_encode($r2StaleCtx['location'] ?? null)
    );

    // pr3r2-1b: Cold-cache alert keeps its 3s deadline (forDevice must not widen it to 15s),
    // and a shortened-budget ConnectionException does NOT open the shared circuit breaker.
    $r2ObservedDeadline = null;
    $r2AlertClient = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient('https://nb-r2-budget.test', 'tok', true, 10, 2);
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function () use ($r2AlertClient, &$r2ObservedDeadline) {
        $r2ObservedDeadline = $r2AlertClient->getDeadline();
        throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: Operation timed out after 3001 milliseconds');
    });
    Cache::forget('nautobot.circuit_breaker');
    Cache::forget($r2DevKey);
    $r2Start = microtime(true);
    $r2AlertSvc = new \LibreNMS\Plugins\Nautobot\Services\NautobotDataService($r2AlertClient, new \LibreNMS\Plugins\Nautobot\Services\DeviceMatcher($r2AlertClient));
    $r2AlertSvc->buildAlertContext($d1);
    $r2Delta = $r2ObservedDeadline !== null ? ($r2ObservedDeadline - $r2Start) : 999.0;
    $r2Circ = $r2AlertClient->circuitState();
    $check(
        $r2ObservedDeadline !== null && $r2Delta <= 4.0 && empty($r2Circ['open']),
        'pr3r2-1b: cold-cache alert preserves <=3s deadline and budget timeout does not open shared circuit breaker',
        json_encode(['delta' => round($r2Delta, 2), 'open' => $r2Circ['open'] ?? null])
    );
    Cache::forget('nautobot.circuit_breaker');

    // pr3r2-1c: Partial load (optional endpoint 500 or budget exhausted) marks partial=true and never overwrites .stale.
    $setPluginSettings(['enable_power_console' => true, 'cache_ttl' => 60]);
    $r2PartClient = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient('https://nb-r2-part.test', 'tok', true, 5, 2);
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (ClientRequest $req) use ($d1Uuid) {
        $p = (string) parse_url($req->url(), PHP_URL_PATH);
        if ($p === '/api/dcim/devices/') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => $d1Uuid, 'name' => 'sw-alpha', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch']]]], 200);
        }
        if ($p === '/api/dcim/console-ports/') {
            return Http::response(['detail' => 'boom'], 500);
        }

        return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
    });
    $r2OrigStale = ['found' => true, 'marker' => 'keep-me', 'device' => ['name' => 'sw-alpha', 'id' => $d1Uuid]];
    Cache::forget($r2DevKey);
    Cache::put($r2DevKey.'.stale', $r2OrigStale, 600);
    $r2PartSvc = new \LibreNMS\Plugins\Nautobot\Services\NautobotDataService($r2PartClient, new \LibreNMS\Plugins\Nautobot\Services\DeviceMatcher($r2PartClient));
    $r2PartOut = $r2PartSvc->forDevice($d1, true);
    $r2StaleAfter = Cache::get($r2DevKey.'.stale');
    $check(
        ! empty($r2PartOut['partial']) && ($r2PartOut['consolePorts_state'] ?? '') === 'failed'
        && is_array($r2StaleAfter) && ($r2StaleAfter['marker'] ?? '') === 'keep-me',
        'pr3r2-1c: partial device load sets partial=true and preserves existing .stale cache',
        json_encode(['partial' => $r2PartOut['partial'] ?? null, 'cpState' => $r2PartOut['consolePorts_state'] ?? null, 'staleMarker' => $r2StaleAfter['marker'] ?? null])
    );
    $setPluginSettings();
    Cache::forget('nautobot.circuit_breaker');

    // pr3r2-2: Rejected next URL sets truncated=true and state=failed.
    $r2NextClient = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient('https://nb-r2-next.test', 'tok', true, 5, 2);
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function () {
        return Http::response([
            'count' => 2,
            'next' => 'https://nb-r2-next.test/api/dcim/../users/?offset=1',
            'results' => [['id' => '1']],
        ], 200);
    });
    $r2NextRes = $r2NextClient->listAll('/api/dcim/devices/', ['limit' => 1]);
    $check(
        ! empty($r2NextRes['truncated']) && ($r2NextRes['state'] ?? '') === 'failed' && ! empty($r2NextRes['error']),
        'pr3r2-2: rejected pagination next URL marks truncated=true and state=failed',
        json_encode(['truncated' => $r2NextRes['truncated'] ?? null, 'state' => $r2NextRes['state'] ?? null, 'err' => $r2NextRes['error'] ?? null])
    );

    // pr3r2-3: 403/404/500 states for console, power, contacts, images, notes, changes, VC, VPN, jobs + UI text + no device_id retry on 403/500.
    $r2SecStatus = 403;
    $r2RetryCount = 0;
    $r2SecClient = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient('https://nb-r2-sec.test', 'tok', true, 5, 2);
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (ClientRequest $req) use (&$r2SecStatus, &$r2RetryCount, $d1Uuid) {
        $p = (string) parse_url($req->url(), PHP_URL_PATH);
        if ($p === '/api/dcim/console-ports/') {
            $r2RetryCount++;
        }
        if ($p === '/api/status/') {
            return Http::response(['nautobot-version' => '3.0.0', 'nautobot-apps' => ['nautobot_golden_config' => '1.0', 'nautobot_device_lifecycle_mgmt' => '1.0']], 200);
        }
        if ($p === '/api/dcim/devices/' && ! str_contains($req->url(), 'virtual_chassis')) {
            return Http::response(['count' => 1, 'next' => null, 'results' => [[
                'id' => $d1Uuid,
                'name' => 'sw-alpha',
                'status' => ['name' => 'Active'],
                'role' => ['name' => 'Switch'],
                'location' => ['id' => 'loc-1', 'name' => 'HQ'],
                'rack' => ['id' => 'rack-1', 'name' => 'R1'],
                'virtual_chassis' => ['id' => 'vc-1', 'name' => 'VC1'],
            ]]], 200);
        }
        if (str_starts_with($p, '/api/dcim/devices/'.$d1Uuid)) {
            return Http::response(['id' => $d1Uuid], 200);
        }

        return Http::response(['detail' => 'status '.$r2SecStatus], $r2SecStatus);
    });
    $r2SecSvc = new \LibreNMS\Plugins\Nautobot\Services\NautobotDataService($r2SecClient, new \LibreNMS\Plugins\Nautobot\Services\DeviceMatcher($r2SecClient));
    $r2SecResults = [];
    $r2ExpectedStates = [403 => 'no_permission', 404 => 'not_installed', 500 => 'failed'];
    $r2SecOk = true;
    $r2SecDiag = [];
    auth()->setUser($admin);
    $setPluginSettings([
        'enable_vpn' => true,
        'enable_jobs' => true,
        'enable_contacts' => true,
        'enable_rack_photos' => true,
        'enable_power_console' => true,
        'enable_notes_changes' => true,
        'cache_ttl' => 60,
    ]);
    foreach ($r2ExpectedStates as $code => $expState) {
        $r2SecStatus = $code;
        if ($code === 403) {
            $r2RetryCount = 0;
        }
        Cache::forget('nautobot.circuit_breaker');
        $bundle = $r2SecSvc->forDevice($d1, true);
        if ($code === 403 && $r2RetryCount !== 1) {
            $r2SecOk = false;
            $r2SecDiag['console_retries_403'] = $r2RetryCount;
        }
        foreach (['consolePorts_state', 'powerPorts_state', 'contacts_state', 'images_state', 'notes_state', 'changes_state', 'vcPeers_state'] as $sk) {
            if (($bundle[$sk] ?? '') !== $expState) {
                $r2SecOk = false;
                $r2SecDiag["{$code}:{$sk}"] = $bundle[$sk] ?? null;
            }
        }
        if (($bundle['vpnTunnels']['state'] ?? '') !== $expState || ($bundle['jobHistory']['state'] ?? '') !== $expState) {
            $r2SecOk = false;
            $r2SecDiag["{$code}:vpn/jobs"] = [$bundle['vpnTunnels']['state'] ?? null, $bundle['jobHistory']['state'] ?? null];
        }
        $html = view('nautobot::device.tabs.nautobot', ['device' => $d1, 'data' => $bundle])->render();
        $needles = match ($code) {
            403 => ['No permission to read OOB console ports', 'No permission to read power ports', 'No permission to read contacts', 'No permission to read photos', 'No permission to read notes', 'No permission to read change log', 'No permission to read virtual chassis peers', 'No permission to read VPN tunnels', 'No permission to read Nautobot job results'],
            404 => ['OOB console ports endpoint not installed', 'Power ports endpoint not installed', 'Contacts endpoint is not installed', 'Image attachments endpoint is not installed', 'Notes endpoint not installed', 'Change log endpoint not installed', 'Virtual chassis endpoint not installed', 'VPN tunnels endpoint is not installed', 'Nautobot job results endpoint is not installed'],
            500 => ['Could not load OOB console ports', 'Could not load power ports', 'Could not load contacts', 'Could not load photos', 'Could not load notes', 'Could not load change log', 'Could not load virtual chassis peers', 'Could not load VPN tunnels', 'Could not load Nautobot job results'],
        };
        foreach ($needles as $needle) {
            if (! str_contains($html, $needle)) {
                $r2SecOk = false;
                $r2SecDiag["{$code}:missing_ui"][] = $needle;
            }
        }
        if ($code === 403 && str_contains($html, 'requires Nautobot 3.x')) {
            $r2SecOk = false;
            $r2SecDiag['403:vpn_wrong_msg'] = true;
        }
    }
    $check(
        $r2SecOk,
        'pr3r2-3: 403/404/500 return distinct states and UI text for all sections (no device_id retry on 403)',
        json_encode($r2SecDiag)
    );
    $setPluginSettings();
    Cache::forget('nautobot.circuit_breaker');

    // pr3r2-4a: Port missing from a partial (truncated) interface list sets interface_list_failed and renders specific title.
    $r2PartIfClient = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient('https://nb-r2-pif.test', 'tok', true, 5, 2);
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (ClientRequest $req) use ($d1Uuid) {
        $p = (string) parse_url($req->url(), PHP_URL_PATH);
        if ($p === '/api/dcim/devices/') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => $d1Uuid, 'name' => 'sw-alpha', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch']]]], 200);
        }
        if ($p === '/api/dcim/interfaces/') {
            return Http::response(['count' => 2, 'next' => 'https://nb-r2-pif.test/api/dcim/../other/?offset=1', 'results' => [['id' => 'if-other', 'name' => 'Gi9/9/9', 'type' => ['value' => '1000base-t'], 'enabled' => true]]], 200);
        }

        return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
    });
    $r2PartIfSvc = new \LibreNMS\Plugins\Nautobot\Services\NautobotDataService($r2PartIfClient, new \LibreNMS\Plugins\Nautobot\Services\DeviceMatcher($r2PartIfClient));
    $r2PartIfSvc->forgetDeviceCache($d1->device_id);
    $r2PartIfRes = $r2PartIfSvc->forPort($d1, $pr3PortObj, true);
    $r2PartIfHtml = view('nautobot::hooks.port-cable', ['info' => $r2PartIfRes, 'port' => $pr3PortObj])->render();
    $check(
        ! empty($r2PartIfRes['interface_list_failed']) && str_contains($r2PartIfHtml, 'Could not load the interface list from Nautobot'),
        'pr3r2-4a: port missing from truncated interface list returns interface_list_failed and renders specific message',
        json_encode(['flag' => $r2PartIfRes['interface_list_failed'] ?? null, 'hasText' => str_contains($r2PartIfHtml, 'Could not load the interface list from Nautobot')])
    );

    // pr3r2-4b: Webhook invalidates device .stale cache and bumps port_ver.
    $setPluginSettings(['webhook_secret_encrypted' => Crypt::encryptString('wh-sec-r2')]);
    Cache::put('nautobot.device.'.$d1->device_id, ['old' => 1], 300);
    Cache::put('nautobot.device.'.$d1->device_id.'.stale', ['old_stale' => 1], 300);
    Cache::put('nautobot.port_ver.'.$d1->device_id, 5, 300);
    $r2WhBody = (string) json_encode(['event' => 'updated', 'model' => 'device', 'data' => ['id' => $d1Uuid, 'name' => 'sw-alpha']]);
    $r2WhSig = hash_hmac('sha512', $r2WhBody, 'wh-sec-r2');
    $r2WhRes = $send('POST', '/plugin/nautobot/webhook', ['Content-Type' => 'application/json', 'X-Hook-Signature' => $r2WhSig], $r2WhBody);
    $r2PvAfter = (int) Cache::get('nautobot.port_ver.'.$d1->device_id, 0);
    $check(
        $r2WhRes->getStatusCode() === 200 && Cache::get('nautobot.device.'.$d1->device_id.'.stale') === null && $r2PvAfter === 6,
        'pr3r2-4b: webhook clears device .stale cache and bumps port_ver',
        "status={$r2WhRes->getStatusCode()} pv={$r2PvAfter} staleNull=".json_encode(Cache::get('nautobot.device.'.$d1->device_id.'.stale') === null)
    );
    $setPluginSettings();

    // pr3r2-5: Device page does not query dynamic groups inline when cache is missing;
    // failed buildDynamicGroupsCache() caches incomplete briefly (does not overwrite a complete map).
    $r2DgCacheKey = 'nautobot.dynamic_groups.members.'.sha1('https://nb-r2-dg.test');
    Cache::forget($r2DgCacheKey);
    $r2DgDevCalls = 0;
    $r2DgClient = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient('https://nb-r2-dg.test', 'tok', true, 5, 2);
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (ClientRequest $req) use (&$r2DgDevCalls) {
        $p = (string) parse_url($req->url(), PHP_URL_PATH);
        if (str_starts_with($p, '/api/dcim/devices/dev-r2-dg')) {
            $r2DgDevCalls++;

            return Http::response(['id' => 'dev-r2-dg'], 200);
        }
        if ($p === '/api/extras/dynamic-groups/') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => 'dg-fail-1', 'name' => 'FailGrp']]], 200);
        }

        return Http::response(['detail' => 'member lookup failed'], 500);
    });
    $r2DgSvc = new \LibreNMS\Plugins\Nautobot\Services\NautobotDataService($r2DgClient, new \LibreNMS\Plugins\Nautobot\Services\DeviceMatcher($r2DgClient));
    $r2DgMiss = $pr3DgRef->invoke($r2DgSvc, 'dev-r2-dg', 'https://nb-r2-dg.test');
    $r2DgBuildFail = $r2DgSvc->buildDynamicGroupsCache('https://nb-r2-dg.test');
    $r2DgCachedIncomplete = Cache::get($r2DgCacheKey);
    $check(
        $r2DgDevCalls === 1
        && ($r2DgMiss['dynamic_groups_state'] ?? '') === 'not_loaded'
        && str_contains((string) ($r2DgMiss['dynamic_groups_note'] ?? ''), 'Dynamic groups not loaded yet')
        && $r2DgBuildFail['ok'] === false && $r2DgBuildFail['complete'] === false
        && is_array($r2DgCachedIncomplete) && ($r2DgCachedIncomplete['complete'] ?? true) === false,
        'pr3r2-5: missing dynamic group cache never triggers inline group calls and failed build is marked incomplete',
        json_encode(['calls' => $r2DgDevCalls, 'state' => $r2DgMiss['dynamic_groups_state'] ?? null, 'build' => $r2DgBuildFail, 'cachedComplete' => $r2DgCachedIncomplete['complete'] ?? null])
    );
    Cache::forget('nautobot.circuit_breaker');

    // pr3r2-6: Job history card renders note even when 0 matches.
    $r2JrHtml = view('nautobot::device.tabs.nautobot', [
        'device' => $d1,
        'data' => [
            'configured' => true,
            'found' => true,
            'device' => \LibreNMS\Plugins\Nautobot\Services\DeviceMatcher::normalizeDevice(['id' => $d1Uuid, 'name' => 'sw-alpha', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch']], 'https://nb.test'),
            'jobHistory' => ['enabled' => true, 'state' => 'ok', 'scanned_count' => 200, 'note' => 'Searched in the latest 200 jobs', 'items' => []],
        ],
    ])->render();
    $check(
        str_contains($r2JrHtml, 'No jobs for this device in the latest 200 jobs'),
        'pr3r2-6: job history card stays visible and shows scanned count when 0 jobs match',
        json_encode(['foundText' => str_contains($r2JrHtml, 'No jobs for this device in the latest 200 jobs')])
    );

    // pr3r2-7: URL change clears both .stale keys and clears old write_token.
    $setPluginSettings(['write_token_encrypted' => Crypt::encryptString('old-write-secret')]);
    Cache::put('nautobot.host_ver', 1, 300);
    Cache::put('nautobot.fleet.overview.stale', ['old' => 1], 300);
    Cache::put('nautobot.device.'.$d1->device_id.'.stale', ['old' => 1], 300);
    Cache::put('nautobot.cached_device_ids', [$d1->device_id], 300);
    $r2UrlRes = $send('POST', '/plugin/nautobot/settings', ['Content-Type' => 'application/json'], (string) json_encode([
        'url' => 'https://brand-new-nb.example.com',
        'token' => 'new-read-tok-99999',
        'write_token' => '',
        'verify_ssl' => '1',
    ]), $admin);
    $r2SettingsAfter = SettingsStore::all(true);
    $check(
        $r2UrlRes->getStatusCode() === 302
        && Cache::get('nautobot.fleet.overview.stale') === null
        && Cache::get('nautobot.device.'.$d1->device_id.'.stale') === null
        && ($r2SettingsAfter['has_db_write_token'] ?? true) === false,
        'pr3r2-7: URL change clears both .stale keys and clears the old write_token',
        json_encode(['fleetStale' => Cache::get('nautobot.fleet.overview.stale'), 'devStale' => Cache::get('nautobot.device.'.$d1->device_id.'.stale'), 'hasWrite' => $r2SettingsAfter['has_db_write_token'] ?? null])
    );
    Cache::put('nautobot.host_ver', 1, 300);
    $setPluginSettings();

    // pr3r2-8: All 7 nautobot:* commands stop with non-zero exit & "disabled" message when plugin is disabled.
    DB::table('plugins')->where('plugin_name', 'nautobot')->update(['plugin_active' => 0]);
    $r2AllCmds = ['nautobot:import-legacy-state', 'nautobot:record-changes', 'nautobot:record-topology', 'nautobot:sync-cache', 'nautobot:sync-locations', 'nautobot:sync-maintenance', 'nautobot:sync-status'];
    $r2DisFail = [];
    foreach ($r2AllCmds as $cmdName) {
        $cCode = Artisan::call($cmdName);
        $cOut = (string) Artisan::output();
        if ($cCode === 0 || stripos($cOut, 'disabled') === false) {
            $r2DisFail[$cmdName] = ['code' => $cCode, 'out' => trim($cOut)];
        }
    }
    DB::table('plugins')->where('plugin_name', 'nautobot')->update(['plugin_active' => 1]);
    $check(
        $r2DisFail === [],
        'pr3r2-8: all 7 nautobot:* commands exit non-zero with disabled message when plugin is disabled',
        json_encode($r2DisFail)
    );

    // pr3r2-9a: Neighbor set >255 chars recorded twice produces no second Peer changed event.
    DB::table('nautobot_topology_state')->where('device_id', $d1->device_id)->delete();
    DB::table('nautobot_topology_events')->where('device_id', $d1->device_id)->delete();
    $r2LongLinks = [];
    for ($i = 1; $i <= 12; $i++) {
        $r2LongLinks[] = ['local_port' => 'Po1', 'remote_device' => sprintf('very-long-neighbor-hostname-%02d.example.net', $i), 'remote_port' => 'Ethernet1/1/'.$i];
    }
    $r2Topo1 = \LibreNMS\Plugins\Nautobot\Services\TopologyHistoryStore::recordIfDiscovered($d1->device_id, $r2LongLinks, '2027-01-01 01:00:00');
    $r2Topo2 = \LibreNMS\Plugins\Nautobot\Services\TopologyHistoryStore::recordIfDiscovered($d1->device_id, $r2LongLinks, '2027-01-01 07:00:00');
    $r2PeerLen = (int) DB::table('nautobot_topology_state')->where('device_id', $d1->device_id)->where('local_port', 'Po1')->selectRaw('LENGTH(peer) as l')->value('l');
    $check(
        $r2PeerLen > 255 && count($r2Topo2['events']) === count($r2Topo1['events']),
        'pr3r2-9a: neighbor set >255 chars recorded twice produces no false Peer changed event',
        json_encode(['peerLen' => $r2PeerLen, 'ev1' => count($r2Topo1['events']), 'ev2' => count($r2Topo2['events'])])
    );

    // pr3r2-9b: One device's DB write failure in nautobot:record-topology does not stop the next device.
    $r2BadDev = new Device();
    $r2BadDev->hostname = 'sw-r2-topo-bad';
    $r2BadDev->sysName = 'sw-r2-topo-bad';
    $r2BadDev->status = 1;
    $r2BadDev->status_reason = '';
    $r2BadDev->disabled = 0;
    $r2BadDev->last_discovered = '2027-01-01 09:00:00';
    $r2BadDev->save();
    $r2GoodDev = new Device();
    $r2GoodDev->hostname = 'sw-r2-topo-good';
    $r2GoodDev->sysName = 'sw-r2-topo-good';
    $r2GoodDev->status = 1;
    $r2GoodDev->status_reason = '';
    $r2GoodDev->disabled = 0;
    $r2GoodDev->last_discovered = '2027-01-01 09:00:00';
    $r2GoodDev->save();
    $pr1CreatedDeviceIds[] = $r2BadDev->device_id;
    $pr1CreatedDeviceIds[] = $r2GoodDev->device_id;
    foreach ([$r2BadDev, $r2GoodDev] as $tDev) {
        $tp = new Port();
        $tp->device_id = $tDev->device_id;
        $tp->ifName = 'Gi1/0/1';
        $tp->ifDescr = 'Uplink';
        $tp->ifIndex = 1;
        $tp->save();
        $tl = new Link();
        $tl->local_device_id = $tDev->device_id;
        $tl->local_port_id = $tp->port_id;
        $tl->remote_device_id = $d1->device_id;
        $tl->remote_hostname = 'sw-alpha';
        $tl->remote_port = 'Gi1/0/9';
        $tl->remote_version = '1.0';
        $tl->protocol = 'lldp';
        $tl->active = 1;
        $tl->save();
    }
    $r2TripBadId = (int) $r2BadDev->device_id;
    $r2TripActive = true;
    DB::listen(function ($query) use (&$r2TripActive, $r2TripBadId): void {
        if (! $r2TripActive) {
            return;
        }
        $sql = strtolower($query->sql);
        if (str_contains($sql, 'nautobot_topology_state') && in_array($r2TripBadId, array_map('intval', $query->bindings), true)) {
            throw new \RuntimeException('Simulated DB write failure for device '.$r2TripBadId);
        }
    });
    DB::table('nautobot_task_runs')->delete();
    try {
        $r2TopoCode = Artisan::call('nautobot:record-topology');
    } finally {
        $r2TripActive = false;
    }
    $r2GoodRow = DB::table('nautobot_topology_state')->where('device_id', $r2GoodDev->device_id)->first();
    $r2TopoTask = DB::table('nautobot_task_runs')->where('task', 'nautobot:record-topology')->first();
    $check(
        $r2TopoCode !== 0 && $r2GoodRow !== null && $r2TopoTask !== null && (int) $r2TopoTask->ok === 0 && trim((string) $r2TopoTask->error) !== '',
        'pr3r2-9b: topology DB write failure on one device isolates error and records next device + task error',
        json_encode(['code' => $r2TopoCode, 'goodRecorded' => $r2GoodRow !== null, 'taskOk' => $r2TopoTask->ok ?? null, 'taskErr' => $r2TopoTask->error ?? null])
    );
    DB::table('nautobot_topology_state')->whereIn('device_id', [$r2BadDev->device_id, $r2GoodDev->device_id])->delete();
    DB::table('nautobot_topology_events')->whereIn('device_id', [$r2BadDev->device_id, $r2GoodDev->device_id])->delete();
    DB::table('links')->whereIn('local_device_id', [$r2BadDev->device_id, $r2GoodDev->device_id])->delete();
    DB::table('ports')->whereIn('device_id', [$r2BadDev->device_id, $r2GoodDev->device_id])->delete();

    // pr3r2-10a: Device import with >128 ports (135 ports) and mixed created/failed/skipped results.
    $r2ImpDevObj = new Device();
    $r2ImpDevObj->hostname = 'sw-r2-imp-135';
    $r2ImpDevObj->sysName = 'sw-r2-imp-135';
    $r2ImpDevObj->status = 1;
    $r2ImpDevObj->status_reason = '';
    $r2ImpDevObj->disabled = 0;
    $r2ImpDevObj->save();
    $r2ImpDevId = (int) $r2ImpDevObj->device_id;
    $pr1CreatedDeviceIds[] = $r2ImpDevId;
    $r2PortRows = [];
    for ($i = 1; $i <= 135; $i++) {
        $r2PortRows[] = [
            'device_id' => $r2ImpDevId,
            'ifIndex' => $i,
            'ifName' => $i <= 5 ? "Loopback{$i}" : "Gi1/0/{$i}",
            'ifDescr' => $i <= 5 ? "Loopback{$i}" : "Gi1/0/{$i}",
            'ifType' => $i <= 5 ? 'softwareLoopback' : 'ethernetCsmacd',
            'deleted' => 0,
        ];
    }
    DB::table('ports')->insert($r2PortRows);
    $r2IfCreated = 0;
    $r2IfFailed = 0;
    $r2ImpClient = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient('https://nb-r2-imp.test', 'tok', true, 5, 2);
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (ClientRequest $req) use (&$r2IfCreated, &$r2IfFailed) {
        $p = (string) parse_url($req->url(), PHP_URL_PATH);
        if ($req->method() === 'GET' && $p === '/api/dcim/devices/') {
            return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
        }
        if ($req->method() === 'POST' && $p === '/api/dcim/devices/') {
            return Http::response(['id' => '99991111-1111-4111-8111-111111111111'], 201);
        }
        if ($req->method() === 'POST' && $p === '/api/dcim/interfaces/') {
            $body = json_decode($req->body(), true);
            $n = (string) ($body['name'] ?? '');
            if ($n === 'Gi1/0/10' || $n === 'Gi1/0/130') {
                $r2IfFailed++;

                return Http::response(['detail' => 'bad iface'], 400);
            }
            $r2IfCreated++;

            return Http::response(['id' => 'if-'.$r2IfCreated], 201);
        }

        return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
    });
    $r2ImpSvc = new \LibreNMS\Plugins\Nautobot\Services\NautobotDataService($r2ImpClient, new \LibreNMS\Plugins\Nautobot\Services\DeviceMatcher($r2ImpClient));
    $r2ImpOut = $r2ImpSvc->createNautobotDeviceFromProposal($r2ImpDevObj, [
        'name' => 'sw-r2-imp-135',
        'device_type' => 'dt-1',
        'role' => 'Switch',
        'location' => 'HQ',
        'import_interfaces' => true,
    ]);
    DB::table('ports')->where('device_id', $r2ImpDevId)->delete();
    $check(
        ! empty($r2ImpOut['ok'])
        && ($r2ImpOut['interfaces_created'] ?? 0) === 128
        && ($r2ImpOut['interfaces_failed'] ?? 0) === 2
        && ($r2ImpOut['interfaces_skipped'] ?? 0) === 5,
        'pr3r2-10a: device import handles >128 ports (135) with accurate created/failed/skipped counts',
        json_encode($r2ImpOut)
    );

    // pr3r2-10b: Duplicate check returns 500 -> stop and create nothing.
    $r2DupPost = false;
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (ClientRequest $req) use (&$r2DupPost) {
        if ($req->method() === 'POST') {
            $r2DupPost = true;

            return Http::response(['id' => 'should-not-create'], 201);
        }

        return Http::response(['detail' => 'API error'], 500);
    });
    Cache::forget('nautobot.circuit_breaker');
    $r2DupRes = $r2ImpSvc->createNautobotDeviceFromProposal($d1, [
        'name' => 'sw-dup-500',
        'device_type' => 'dt-1',
        'role' => 'Switch',
        'location' => 'HQ',
    ]);
    $check(
        $r2DupRes['ok'] === false && ! $r2DupPost && stripos((string) ($r2DupRes['message'] ?? ''), 'duplicate') !== false,
        'pr3r2-10b: duplicate lookup 500 aborts device creation without POST',
        json_encode($r2DupRes)
    );

    // pr3r2-11: First run fails recently -> shows "Failed" (not "Stopped"); intervals match docs/commands.md;
    // failure paths in commands record task runs.
    DB::table('nautobot_task_runs')->delete();
    $r2Now = time();
    \LibreNMS\Plugins\Nautobot\Services\ApiMetricsStore::recordTaskRun('nautobot:sync-maintenance', [
        'started_at' => gmdate('Y-m-d\TH:i:s\Z', $r2Now - 60),
        'finished_at' => gmdate('Y-m-d\TH:i:s\Z', $r2Now - 55),
        'ok' => false,
        'error' => 'Simulated first failure',
    ]);
    $r2TaskRows = array_column(\LibreNMS\Plugins\Nautobot\Services\ApiMetricsStore::taskStatuses($r2Now), null, 'task');
    $r2MaintInt = \LibreNMS\Plugins\Nautobot\Services\ApiMetricsStore::SCHEDULED_TASKS['nautobot:sync-maintenance']['expected_seconds'] ?? -1;
    $r2StatInt = \LibreNMS\Plugins\Nautobot\Services\ApiMetricsStore::SCHEDULED_TASKS['nautobot:sync-status']['expected_seconds'] ?? -1;
    $r2CacheInt = array_key_exists('expected_seconds', \LibreNMS\Plugins\Nautobot\Services\ApiMetricsStore::SCHEDULED_TASKS['nautobot:sync-cache'])
        ? \LibreNMS\Plugins\Nautobot\Services\ApiMetricsStore::SCHEDULED_TASKS['nautobot:sync-cache']['expected_seconds']
        : 'unset';
    // Trigger record-changes failure with 0 Nautobot devices and verify it records ok=false.
    $r2RecCmd = new \LibreNMS\Plugins\Nautobot\Console\RecordChangesCommand();
    $r2RecCmd->setOutput(new \Illuminate\Console\OutputStyle(new \Symfony\Component\Console\Input\ArrayInput([]), new \Symfony\Component\Console\Output\NullOutput()));
    $r2RecCode = $r2RecCmd->recordFleet(['connected' => true, 'devices' => [], 'counts' => ['devices' => 0, 'lnms_devices' => 1]]);
    $r2RecRow = DB::table('nautobot_task_runs')->where('task', 'nautobot:record-changes')->first();
    $check(
        ($r2TaskRows['nautobot:sync-maintenance']['state'] ?? '') === 'failed'
        && $r2MaintInt === 900 && $r2StatInt === 900 && $r2CacheInt === null
        && $r2RecCode !== 0 && $r2RecRow !== null && (int) $r2RecRow->ok === 0 && trim((string) $r2RecRow->error) !== '',
        'pr3r2-11: first failed run shows Failed (not Stopped), intervals match docs/commands.md, and failure paths record task runs',
        json_encode(['state' => $r2TaskRows['nautobot:sync-maintenance']['state'] ?? null, 'intervals' => [$r2MaintInt, $r2StatInt, $r2CacheInt], 'recOk' => $r2RecRow->ok ?? null, 'recErr' => $r2RecRow->error ?? null])
    );

    // === PR 3 Round 3 regression tests (Claude blockers A, B, C) ===

    // pr3r3-a: >50 dynamic groups paged in buildDynamicGroupsCache(), complete map preserved on later failure,
    // and device loads never repeat group requests & still load cables when dynamic group cache is missing.
    $r3DgUrl = 'https://nb-r3-dg.test';
    $r3DgKey = 'nautobot.dynamic_groups.members.'.sha1($r3DgUrl);
    Cache::forget($r3DgKey);
    $r3DgMode = 'missing';
    $r3DgGroupHits = 0;
    $r3DgClient = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient($r3DgUrl, 'tok', true, 5, 2);
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (ClientRequest $req) use (&$r3DgMode, &$r3DgGroupHits, $r3DgUrl, $d1Uuid) {
        $p = (string) parse_url($req->url(), PHP_URL_PATH);
        if ($p === '/api/extras/dynamic-groups/') {
            $r3DgGroupHits++;
            if ($r3DgMode === 'fail_member') {
                return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => 'dg-x', 'name' => 'X']]], 200);
            }
            parse_str((string) parse_url($req->url(), PHP_URL_QUERY), $q);
            $off = (int) ($q['offset'] ?? 0);
            $items = [];
            $end = min(55, $off + 50);
            for ($i = $off + 1; $i <= $end; $i++) {
                $items[] = ['id' => 'dg-'.$i, 'name' => 'DG '.$i];
            }
            $next = $end < 55 ? $r3DgUrl.'/api/extras/dynamic-groups/?content_type=dcim.device&limit=50&offset='.$end : null;

            return Http::response(['count' => 55, 'next' => $next, 'results' => $items], 200);
        }
        if ($p === '/api/dcim/devices/' && str_contains($req->url(), 'dynamic_groups=')) {
            if ($r3DgMode === 'fail_member') {
                return Http::response(['detail' => 'boom'], 500);
            }

            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => $d1Uuid]]], 200);
        }
        if ($p === '/api/dcim/devices/') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => $d1Uuid, 'name' => 'sw-alpha', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch']]]], 200);
        }
        if ($p === '/api/dcim/devices/'.$d1Uuid.'/') {
            return Http::response(['id' => $d1Uuid], 200);
        }
        if ($p === '/api/dcim/interfaces/') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => 'if-r3-1', 'name' => '1/1/1', 'cable' => ['id' => 'cab-1', 'label' => 'CBL-1']]]], 200);
        }

        return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
    });
    $setPluginSettings(['enable_config_context' => true, 'enable_cables' => true]);
    $r3DgSvc = new \LibreNMS\Plugins\Nautobot\Services\NautobotDataService($r3DgClient, new \LibreNMS\Plugins\Nautobot\Services\DeviceMatcher($r3DgClient));
    $r3Dev1 = $r3DgSvc->forDevice($d1, true);
    $r3HitsOnMissing = $r3DgGroupHits;
    $r3MissingHtml = view('nautobot::device.tabs.nautobot', ['device' => $d1, 'data' => $r3Dev1])->render();
    $r3DgMode = 'ok';
    $r3BuildOk = $r3DgSvc->buildDynamicGroupsCache($r3DgUrl);
    $r3DgMode = 'fail_member';
    $r3BuildFail = $r3DgSvc->buildDynamicGroupsCache($r3DgUrl);
    $r3HitsAfterBuildFail = $r3DgGroupHits;
    $r3Dev2 = $r3DgSvc->forDevice($d1, true);
    $r3HitsOnSecondDev = $r3DgGroupHits - $r3HitsAfterBuildFail;
    $check(
        $r3HitsOnMissing === 0
        && count($r3Dev1['cables']['items'] ?? []) === 1
        && str_contains($r3MissingHtml, 'Dynamic groups not loaded yet')
        && $r3BuildOk['complete'] === true && $r3BuildOk['groups'] === 55
        && $r3BuildFail['complete'] === false
        && $r3HitsOnSecondDev === 0
        && count($r3Dev2['contextInfo']['dynamic_groups'] ?? []) === 55,
        'pr3r3-a: dynamic groups page past 50 in sync-cache, preserve complete map on failure, and device pages never call group APIs (cables still load)',
        json_encode(['missHits' => $r3HitsOnMissing, 'cables' => count($r3Dev1['cables']['items'] ?? []), 'ok' => $r3BuildOk, 'fail' => $r3BuildFail, 'hits2' => $r3HitsOnSecondDev, 'dg2' => count($r3Dev2['contextInfo']['dynamic_groups'] ?? [])])
    );
    $setPluginSettings();
    Cache::forget('nautobot.circuit_breaker');

    // pr3r3-b: Under a 3s budget (with 8s default timeout), a refused connection opens the breaker
    // while a shortened cURL error 28 timeout does NOT.
    $r3BrClient = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient('https://nb-r3-br.test', 'tok', true, 8, 2);
    Cache::forget('nautobot.circuit_breaker');
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function () {
        throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: Operation timed out after 3001 milliseconds');
    });
    $r3BrClient->setBudgetSeconds(3.0);
    $r3BrClient->get('/api/dcim/devices/');
    $r3OpenAfterTimeout = ! empty($r3BrClient->circuitState()['open']);
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function () {
        throw new \Illuminate\Http\Client\ConnectionException('cURL error 7: Failed to connect to nb-r3-br.test port 443: Connection refused');
    });
    $r3BrClient->setBudgetSeconds(3.0);
    $r3BrClient->get('/api/dcim/devices/');
    $r3OpenAfterRefused = ! empty($r3BrClient->circuitState()['open']);
    $r3BrClient->setDeadline(null);
    Cache::forget('nautobot.circuit_breaker');
    $check(
        ! $r3OpenAfterTimeout && $r3OpenAfterRefused,
        'pr3r3-b: 3s budget timeout does not open breaker, while refused connection opens it immediately',
        json_encode(['afterTimeout' => $r3OpenAfterTimeout, 'afterRefused' => $r3OpenAfterRefused])
    );

    // pr3r3-c: With host_ver=2, Health reads nautobot.fleet.overview.h2, and webhook, exception,
    // and settings save (without URL change) all clear the live h2 fleet key & .stale copy.
    $setPluginSettings(['webhook_secret_encrypted' => Crypt::encryptString('wh-sec-r3')]);
    Cache::put('nautobot.host_ver', 2, 300);
    $r3FleetKey = \LibreNMS\Plugins\Nautobot\Services\NautobotDataService::fleetCacheKey();
    $r3SeedFleet = ['connected' => true, 'audit' => ['shadowDevices' => [['n' => 'a'], ['n' => 'b']], 'ambiguousDevices' => [['n' => 'c']]]];
    Cache::put($r3FleetKey, $r3SeedFleet, 300);
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(fn () => Http::response(['nautobot-version' => '3.0.0'], 200));
    $r3HealthRes = $send('GET', '/plugin/nautobot/api/health', [], '', $admin);
    $r3HealthJson = json_decode((string) $r3HealthRes->getContent(), true);
    $r3HealthUnresolved = (int) ($r3HealthJson['unresolved_devices'] ?? -1);

    // Webhook clears h2 + stale
    Cache::put($r3FleetKey, $r3SeedFleet, 300);
    Cache::put($r3FleetKey.'.stale', $r3SeedFleet, 300);
    $r3WhBody = (string) json_encode(['event' => 'updated', 'model' => 'device', 'data' => ['id' => $d1Uuid, 'name' => 'sw-alpha']]);
    $send('POST', '/plugin/nautobot/webhook', ['Content-Type' => 'application/json', 'X-Hook-Signature' => hash_hmac('sha512', $r3WhBody, 'wh-sec-r3')], $r3WhBody);
    $r3WhCleared = Cache::get($r3FleetKey) === null && Cache::get($r3FleetKey.'.stale') === null;

    // Exception add clears h2 + stale
    Cache::put($r3FleetKey, $r3SeedFleet, 300);
    Cache::put($r3FleetKey.'.stale', $r3SeedFleet, 300);
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (ClientRequest $req) use ($d1Uuid) {
        $p = (string) parse_url($req->url(), PHP_URL_PATH);
        if ($p === '/api/dcim/devices/') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => $d1Uuid, 'name' => 'sw-alpha', 'location' => null, 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch']]]], 200);
        }

        return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
    });
    $r3ExcRes = $send('POST', '/plugin/nautobot/exception', ['Content-Type' => 'application/json'], (string) json_encode([
        'target' => 'Unassigned',
        'category' => 'rack_missing',
        'reason' => 'r3c test',
    ]), $admin);
    $r3ExcCleared = $r3ExcRes->getStatusCode() === 200 && Cache::get($r3FleetKey) === null && Cache::get($r3FleetKey.'.stale') === null;
    DB::table('nautobot_doc_exceptions')->delete();

    // Settings save without URL change clears h2 + stale
    Cache::put($r3FleetKey, $r3SeedFleet, 300);
    Cache::put($r3FleetKey.'.stale', $r3SeedFleet, 300);
    $send('POST', '/plugin/nautobot/settings', ['Content-Type' => 'application/json'], (string) json_encode([
        'url' => $nbUrl,
        'token' => '',
        'verify_ssl' => '1',
    ]), $admin);
    $r3SetCleared = Cache::get($r3FleetKey) === null && Cache::get($r3FleetKey.'.stale') === null;

    Cache::put('nautobot.host_ver', 1, 300);
    $setPluginSettings();
    $check(
        $r3FleetKey === 'nautobot.fleet.overview.h2'
        && $r3HealthUnresolved === 3
        && $r3WhCleared && $r3ExcCleared && $r3SetCleared,
        'pr3r3-c: with host_ver=2, Health reads h2 fleet key and webhook/exception/settings all clear h2 + stale',
        json_encode(['key' => $r3FleetKey, 'unresolved' => $r3HealthUnresolved, 'wh' => $r3WhCleared, 'exc' => $r3ExcCleared, 'set' => $r3SetCleared])
    );

    // === PR 4 regression tests (page time limits & PR #3 follow-ups) ===
    Cache::forget('nautobot.circuit_breaker');
    Cache::put('nautobot.host_ver', 1, 300);

    // Capture Cache::put TTLs via KeyWritten events for PR 4 assertions.
    $p4CaptureTtl = false;
    $p4WrittenTtls = [];
    \Illuminate\Support\Facades\Event::listen(\Illuminate\Cache\Events\KeyWritten::class, function (\Illuminate\Cache\Events\KeyWritten $event) use (&$p4CaptureTtl, &$p4WrittenTtls): void {
        if ($p4CaptureTtl) {
            $p4WrittenTtls[$event->key] = $event->seconds;
        }
    });

    // pr4-1a: fleetOverview() caps deadline at ~15s when unset, keeps earlier caller deadline, and restores previous deadline.
    $p4FleetObserved = null;
    $p4FleetClient = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient('https://nb-p4-fleet.test', 'tok', true, 10, 2);
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (ClientRequest $req) use ($p4FleetClient, &$p4FleetObserved) {
        $p = (string) parse_url($req->url(), PHP_URL_PATH);
        if ($p === '/api/status/' && $p4FleetObserved === null) {
            $p4FleetObserved = $p4FleetClient->getDeadline();

            return Http::response(['nautobot-version' => '3.0.0'], 200);
        }

        return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
    });
    $p4FleetSvc = new \LibreNMS\Plugins\Nautobot\Services\NautobotDataService($p4FleetClient, new \LibreNMS\Plugins\Nautobot\Services\DeviceMatcher($p4FleetClient));
    $p4FleetClient->setDeadline(null);
    $p4T0 = microtime(true);
    $p4FleetSvc->fleetOverview(true);
    $p4UnsetObs = $p4FleetObserved;
    $p4UnsetRestored = $p4FleetClient->getDeadline();
    $p4UnsetDelta = $p4UnsetObs !== null ? ($p4UnsetObs - $p4T0) : -1.0;

    $p4FleetObserved = null;
    $p4Early = microtime(true) + 3.0;
    $p4FleetClient->setDeadline($p4Early);
    $p4FleetSvc->fleetOverview(true);
    $p4EarlyObs = $p4FleetObserved;
    $p4EarlyRestored = $p4FleetClient->getDeadline();
    $p4FleetClient->setDeadline(null);
    $check(
        $p4UnsetObs !== null && $p4UnsetDelta >= 10.0 && $p4UnsetDelta <= 16.0 && $p4UnsetRestored === null
        && $p4EarlyObs !== null && abs($p4EarlyObs - $p4Early) < 0.05 && $p4EarlyRestored === $p4Early,
        'pr4-1a: fleetOverview() caps deadline at 15s when unset, preserves earlier caller deadline, and restores deadline in finally',
        json_encode(['unsetDelta' => round($p4UnsetDelta, 2), 'unsetRestored' => $p4UnsetRestored, 'earlyDiff' => $p4EarlyObs !== null ? round($p4EarlyObs - $p4Early, 4) : null, 'earlyRestoredMatch' => $p4EarlyRestored === $p4Early])
    );

    // pr4-1b: fleetOverview() partial / budget-hit result caches briefly (<=30s) and does not overwrite .stale.
    $setPluginSettings(['cache_ttl' => 120]);
    $p4FleetKey = \LibreNMS\Plugins\Nautobot\Services\NautobotDataService::fleetCacheKey();
    $p4OrigFleetStale = ['connected' => true, 'marker' => 'keep-fleet-stale'];
    Cache::forget($p4FleetKey);
    Cache::put($p4FleetKey.'.stale', $p4OrigFleetStale, 600);
    Cache::forget('nautobot.circuit_breaker');

    $p4PartClient = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient('https://nb-p4-part.test', 'tok', true, 5, 2);
    $p4ExpireMid = false;
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (ClientRequest $req) use ($p4PartClient, &$p4ExpireMid, $d1Uuid) {
        $p = (string) parse_url($req->url(), PHP_URL_PATH);
        if ($p === '/api/status/') {
            return Http::response(['nautobot-version' => '3.0.0'], 200);
        }
        if ($p === '/api/dcim/devices/') {
            if ($p4ExpireMid) {
                $p4PartClient->setDeadline(microtime(true) - 1.0);
            }

            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => $d1Uuid, 'name' => 'sw-alpha', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch']]]], 200);
        }
        if (! $p4ExpireMid && $p === '/api/circuits/circuits/') {
            return Http::response(['detail' => 'bad request'], 400);
        }

        return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
    });
    $p4PartSvc = new \LibreNMS\Plugins\Nautobot\Services\NautobotDataService($p4PartClient, new \LibreNMS\Plugins\Nautobot\Services\DeviceMatcher($p4PartClient));
    $p4WrittenTtls = [];
    $p4CaptureTtl = true;
    $p4PartOut1 = $p4PartSvc->fleetOverview(true);
    $p4CaptureTtl = false;
    $p4Ttl1 = $p4WrittenTtls[$p4FleetKey] ?? null;
    $p4StaleWrote1 = array_key_exists($p4FleetKey.'.stale', $p4WrittenTtls);
    $p4StaleAfter1 = Cache::get($p4FleetKey.'.stale');

    $p4ExpireMid = true;
    $p4WrittenTtls = [];
    $p4CaptureTtl = true;
    $p4PartOut2 = $p4PartSvc->fleetOverview(true);
    $p4CaptureTtl = false;
    $p4Ttl2 = $p4WrittenTtls[$p4FleetKey] ?? null;
    $p4StaleWrote2 = array_key_exists($p4FleetKey.'.stale', $p4WrittenTtls);
    $p4StaleAfter2 = Cache::get($p4FleetKey.'.stale');
    $setPluginSettings();
    $check(
        ! empty($p4PartOut1['partial']) && ! $p4StaleWrote1 && ($p4StaleAfter1['marker'] ?? '') === 'keep-fleet-stale' && is_int($p4Ttl1) && $p4Ttl1 <= 30
        && ! empty($p4PartOut2['partial']) && ! $p4StaleWrote2 && ($p4StaleAfter2['marker'] ?? '') === 'keep-fleet-stale' && is_int($p4Ttl2) && $p4Ttl2 <= 30,
        'pr4-1b: partial and budget-hit fleetOverview() loads cache briefly (<=30s) and never overwrite .stale',
        json_encode(['out1Partial' => $p4PartOut1['partial'] ?? null, 'ttl1' => $p4Ttl1, 'staleWrote1' => $p4StaleWrote1, 'out2Partial' => $p4PartOut2['partial'] ?? null, 'ttl2' => $p4Ttl2, 'staleWrote2' => $p4StaleWrote2])
    );

    // pr4-1c: nautobot:sync-cache --fleet-only remains uncapped (deadline stays null on HTTP calls).
    $p4CliDeadlines = [];
    $p4CliClient = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient('https://nb-p4-cli.test', 'tok', true, 10, 2);
    $p4CliSvc = new \LibreNMS\Plugins\Nautobot\Services\NautobotDataService($p4CliClient, new \LibreNMS\Plugins\Nautobot\Services\DeviceMatcher($p4CliClient));
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (ClientRequest $req) use ($p4CliClient, &$p4CliDeadlines, $d1Uuid) {
        $p4CliDeadlines[] = $p4CliClient->getDeadline();
        $p = (string) parse_url($req->url(), PHP_URL_PATH);
        if ($p === '/api/status/') {
            return Http::response(['nautobot-version' => '3.0.0'], 200);
        }
        if ($p === '/api/dcim/devices/') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => $d1Uuid, 'name' => 'sw-alpha', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch']]]], 200);
        }

        return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
    });
    Cache::forget('nautobot.circuit_breaker');
    app()->instance(\LibreNMS\Plugins\Nautobot\Services\NautobotClient::class, $p4CliClient);
    app()->instance(\LibreNMS\Plugins\Nautobot\Services\NautobotDataService::class, $p4CliSvc);
    try {
        $p4CliExit = Artisan::call('nautobot:sync-cache', ['--fleet-only' => true]);
    } finally {
        app()->forgetInstance(\LibreNMS\Plugins\Nautobot\Services\NautobotClient::class);
        app()->forgetInstance(\LibreNMS\Plugins\Nautobot\Services\NautobotDataService::class);
    }
    $p4CliNonNull = array_filter($p4CliDeadlines, static fn ($d): bool => $d !== null);
    $check(
        $p4CliExit === 0 && count($p4CliDeadlines) >= 2 && $p4CliNonNull === [],
        'pr4-1c: nautobot:sync-cache --fleet-only remains uncapped (no 15s deadline)',
        json_encode(['exit' => $p4CliExit, 'calls' => count($p4CliDeadlines), 'nonNull' => count($p4CliNonNull)])
    );

    // pr4-1d: overviewWidgetData() caps deadline at ~15s when unset, keeps earlier caller deadline, and restores deadline.
    $p4WidgetObserved = null;
    $p4WidgetClient = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient('https://nb-p4-widget.test', 'tok', true, 10, 2);
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function () use ($p4WidgetClient, &$p4WidgetObserved, $d1Uuid) {
        if ($p4WidgetObserved === null) {
            $p4WidgetObserved = $p4WidgetClient->getDeadline();
        }

        return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => $d1Uuid, 'name' => 'sw-alpha', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch']]]], 200);
    });
    Cache::forget(\LibreNMS\Plugins\Nautobot\Services\NautobotDataService::deviceCacheKey($d1->device_id));
    $p4WidgetSvc = new \LibreNMS\Plugins\Nautobot\Services\NautobotDataService($p4WidgetClient, new \LibreNMS\Plugins\Nautobot\Services\DeviceMatcher($p4WidgetClient));
    $p4WidgetClient->setDeadline(null);
    $p4WT0 = microtime(true);
    $p4WidgetSvc->overviewWidgetData($d1);
    $p4WUnsetObs = $p4WidgetObserved;
    $p4WUnsetRestored = $p4WidgetClient->getDeadline();
    $p4WUnsetDelta = $p4WUnsetObs !== null ? ($p4WUnsetObs - $p4WT0) : -1.0;

    $p4WidgetObserved = null;
    $p4WEarly = microtime(true) + 3.0;
    $p4WidgetClient->setDeadline($p4WEarly);
    $p4WidgetSvc->overviewWidgetData($d1);
    $p4WEarlyObs = $p4WidgetObserved;
    $p4WEarlyRestored = $p4WidgetClient->getDeadline();
    $p4WidgetClient->setDeadline(null);
    $check(
        $p4WUnsetObs !== null && $p4WUnsetDelta >= 10.0 && $p4WUnsetDelta <= 16.0 && $p4WUnsetRestored === null
        && $p4WEarlyObs !== null && abs($p4WEarlyObs - $p4WEarly) < 0.05 && $p4WEarlyRestored === $p4WEarly,
        'pr4-1d: overviewWidgetData() caps deadline at 15s when unset, preserves earlier caller deadline, and restores deadline in finally',
        json_encode(['unsetDelta' => round($p4WUnsetDelta, 2), 'unsetRestored' => $p4WUnsetRestored, 'earlyDiff' => $p4WEarlyObs !== null ? round($p4WEarlyObs - $p4WEarly, 4) : null, 'earlyRestoredMatch' => $p4WEarlyRestored === $p4WEarly])
    );

    // pr4-2: complete dynamic-group cache uses 24h (86400s) TTL, incomplete uses 300s, and complete map is preserved on failure.
    $setPluginSettings(['cache_ttl' => 60]);
    $p4DgUrl = 'https://nb-p4-dg.test';
    $p4DgKey = 'nautobot.dynamic_groups.members.'.sha1($p4DgUrl);
    Cache::forget($p4DgKey);
    Cache::forget('nautobot.circuit_breaker');
    $p4DgFailMember = true;
    $p4DgClient = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient($p4DgUrl, 'tok', true, 5, 2);
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (ClientRequest $req) use (&$p4DgFailMember, $d1Uuid) {
        $p = (string) parse_url($req->url(), PHP_URL_PATH);
        if ($p === '/api/extras/dynamic-groups/') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => 'dg-p4-1', 'name' => 'P4Grp']]], 200);
        }
        if ($p === '/api/dcim/devices/' && str_contains($req->url(), 'dynamic_groups=')) {
            if ($p4DgFailMember) {
                return Http::response(['detail' => 'bad request'], 400);
            }

            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => $d1Uuid]]], 200);
        }

        return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
    });
    $p4DgSvc = new \LibreNMS\Plugins\Nautobot\Services\NautobotDataService($p4DgClient, new \LibreNMS\Plugins\Nautobot\Services\DeviceMatcher($p4DgClient));

    $p4WrittenTtls = [];
    $p4CaptureTtl = true;
    $p4DgInc = $p4DgSvc->buildDynamicGroupsCache($p4DgUrl);
    $p4CaptureTtl = false;
    $p4DgIncTtl = $p4WrittenTtls[$p4DgKey] ?? null;

    $p4DgFailMember = false;
    $p4WrittenTtls = [];
    $p4CaptureTtl = true;
    $p4DgOk = $p4DgSvc->buildDynamicGroupsCache($p4DgUrl);
    $p4CaptureTtl = false;
    $p4DgOkTtl = $p4WrittenTtls[$p4DgKey] ?? null;

    $p4DgFailMember = true;
    $p4WrittenTtls = [];
    $p4CaptureTtl = true;
    $p4DgInc2 = $p4DgSvc->buildDynamicGroupsCache($p4DgUrl);
    $p4CaptureTtl = false;
    $p4DgOverwrote = array_key_exists($p4DgKey, $p4WrittenTtls);
    $p4DgCachedAfter = Cache::get($p4DgKey);
    $check(
        $p4DgInc['complete'] === false && $p4DgIncTtl === 300
        && $p4DgOk['complete'] === true && $p4DgOkTtl === 86400
        && $p4DgInc2['complete'] === false && ! $p4DgOverwrote && ! empty($p4DgCachedAfter['complete']),
        'pr4-2: buildDynamicGroupsCache() caches complete map for 86400s (24h), incomplete for 300s (5m), and preserves complete map on failure',
        json_encode(['incTtl' => $p4DgIncTtl, 'okTtl' => $p4DgOkTtl, 'overwrote' => $p4DgOverwrote, 'cachedComplete' => $p4DgCachedAfter['complete'] ?? null])
    );

    // pr4-4: nautobot:sync-cache with incomplete/failed dynamic-group build records ok=false with error in nautobot_task_runs.
    DB::table('nautobot_task_runs')->where('task', 'nautobot:sync-cache')->delete();
    $p4SyncUrl = 'https://nb-p4-sync.test';
    Cache::forget('nautobot.dynamic_groups.members.'.sha1($p4SyncUrl));
    Cache::forget('nautobot.circuit_breaker');
    $p4SyncClient = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient($p4SyncUrl, 'tok', true, 5, 2);
    $p4SyncSvc = new \LibreNMS\Plugins\Nautobot\Services\NautobotDataService($p4SyncClient, new \LibreNMS\Plugins\Nautobot\Services\DeviceMatcher($p4SyncClient));
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (ClientRequest $req) use ($d1Uuid) {
        $p = (string) parse_url($req->url(), PHP_URL_PATH);
        if ($p === '/api/status/') {
            return Http::response(['nautobot-version' => '3.0.0'], 200);
        }
        if ($p === '/api/extras/dynamic-groups/') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => 'dg-sync-fail', 'name' => 'SyncFail']]], 200);
        }
        if ($p === '/api/dcim/devices/' && str_contains($req->url(), 'dynamic_groups=')) {
            return Http::response(['detail' => 'bad request'], 400);
        }
        if ($p === '/api/dcim/devices/') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => $d1Uuid, 'name' => 'sw-alpha', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch']]]], 200);
        }

        return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
    });
    app()->instance(\LibreNMS\Plugins\Nautobot\Services\NautobotClient::class, $p4SyncClient);
    app()->instance(\LibreNMS\Plugins\Nautobot\Services\NautobotDataService::class, $p4SyncSvc);
    try {
        $p4SyncExit = Artisan::call('nautobot:sync-cache', ['--limit' => 1]);
    } finally {
        app()->forgetInstance(\LibreNMS\Plugins\Nautobot\Services\NautobotClient::class);
        app()->forgetInstance(\LibreNMS\Plugins\Nautobot\Services\NautobotDataService::class);
    }
    $p4SyncRow = DB::table('nautobot_task_runs')->where('task', 'nautobot:sync-cache')->first();
    $p4SyncCounts = $p4SyncRow !== null ? json_decode((string) ($p4SyncRow->counts_json ?? '{}'), true) : [];
    $p4SyncMetrics = \LibreNMS\Plugins\Nautobot\Services\ApiMetricsStore::summary();
    $check(
        $p4SyncExit === 0
        && $p4SyncRow !== null
        && (int) $p4SyncRow->ok === 0
        && (int) ($p4SyncCounts['errors'] ?? -1) === 0
        && str_contains((string) $p4SyncRow->error, 'Dynamic group cache incomplete')
        && $p4SyncMetrics['last_sync_type'] === 'full_cache'
        && $p4SyncMetrics['last_sync_ok'] === false,
        'pr4-4: nautobot:sync-cache records ok=false in nautobot_task_runs and recordSync() when dynamic-group build is incomplete',
        json_encode(['exit' => $p4SyncExit, 'ok' => $p4SyncRow->ok ?? null, 'counts' => $p4SyncCounts, 'error' => $p4SyncRow->error ?? null, 'syncType' => $p4SyncMetrics['last_sync_type'], 'syncOk' => $p4SyncMetrics['last_sync_ok']])
    );

    // pr4-4b: combined dynamic-group incomplete + device warm error both appear in recorded message and recordSync()=false.
    DB::table('nautobot_task_runs')->where('task', 'nautobot:sync-cache')->delete();
    $p4Sync2Url = 'https://nb-p4-sync2.test';
    Cache::forget('nautobot.dynamic_groups.members.'.sha1($p4Sync2Url));
    Cache::forget('nautobot.circuit_breaker');
    $p4FirstDevId = (int) DB::table('devices')->where('disabled', 0)->orderBy('device_id')->value('device_id');
    if ($p4FirstDevId > 0) {
        $p4FirstDevKey = \LibreNMS\Plugins\Nautobot\Services\NautobotDataService::deviceCacheKey($p4FirstDevId);
        Cache::forget($p4FirstDevKey);
        Cache::forget($p4FirstDevKey.'.stale');
    }
    $p4Sync2Client = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient($p4Sync2Url, 'tok', true, 5, 2);
    $p4Sync2Svc = new \LibreNMS\Plugins\Nautobot\Services\NautobotDataService($p4Sync2Client, new \LibreNMS\Plugins\Nautobot\Services\DeviceMatcher($p4Sync2Client));
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (ClientRequest $req) use ($d1Uuid) {
        $p = (string) parse_url($req->url(), PHP_URL_PATH);
        if ($p === '/api/status/') {
            return Http::response(['nautobot-version' => '3.0.0'], 200);
        }
        if ($p === '/api/extras/dynamic-groups/') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => 'dg-sync-comb', 'name' => 'SyncComb']]], 200);
        }
        if ($p === '/api/dcim/devices/' && str_contains($req->url(), 'dynamic_groups=')) {
            return Http::response(['detail' => 'dg bad request'], 400);
        }
        if ($p === '/api/dcim/devices/' && ! str_contains($req->url(), 'limit=250')) {
            return Http::response(['detail' => 'device lookup bad request'], 400);
        }
        if ($p === '/api/dcim/devices/') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => $d1Uuid, 'name' => 'sw-alpha', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch']]]], 200);
        }

        return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
    });
    app()->instance(\LibreNMS\Plugins\Nautobot\Services\NautobotClient::class, $p4Sync2Client);
    app()->instance(\LibreNMS\Plugins\Nautobot\Services\NautobotDataService::class, $p4Sync2Svc);
    try {
        $p4Sync2Exit = Artisan::call('nautobot:sync-cache', ['--limit' => 1]);
    } finally {
        app()->forgetInstance(\LibreNMS\Plugins\Nautobot\Services\NautobotClient::class);
        app()->forgetInstance(\LibreNMS\Plugins\Nautobot\Services\NautobotDataService::class);
    }
    $p4Sync2Row = DB::table('nautobot_task_runs')->where('task', 'nautobot:sync-cache')->first();
    $p4Sync2Counts = $p4Sync2Row !== null ? json_decode((string) ($p4Sync2Row->counts_json ?? '{}'), true) : [];
    $p4Sync2Metrics = \LibreNMS\Plugins\Nautobot\Services\ApiMetricsStore::summary();
    $check(
        $p4Sync2Exit === 0
        && $p4Sync2Row !== null
        && (int) $p4Sync2Row->ok === 0
        && (int) ($p4Sync2Counts['errors'] ?? 0) >= 1
        && str_contains((string) $p4Sync2Row->error, 'Dynamic group cache incomplete')
        && str_contains((string) $p4Sync2Row->error, 'device(s) failed to warm')
        && $p4Sync2Metrics['last_sync_type'] === 'full_cache'
        && $p4Sync2Metrics['last_sync_ok'] === false,
        'pr4-4b: nautobot:sync-cache combines dynamic-group and device warm errors in task run and marks recordSync() false',
        json_encode(['exit' => $p4Sync2Exit, 'ok' => $p4Sync2Row->ok ?? null, 'counts' => $p4Sync2Counts, 'error' => $p4Sync2Row->error ?? null, 'syncOk' => $p4Sync2Metrics['last_sync_ok']])
    );

    // pr4-b1a: Fixed pagination cap (truncated=true, error=null) keeps normal TTL, writes .stale, and keeps truncatedDatasets banner.
    $setPluginSettings(['cache_ttl' => 120]);
    $p4B1FleetKey = \LibreNMS\Plugins\Nautobot\Services\NautobotDataService::fleetCacheKey();
    Cache::forget($p4B1FleetKey);
    Cache::put($p4B1FleetKey.'.stale', ['connected' => true, 'marker' => 'old-stale'], 600);
    Cache::forget('nautobot.circuit_breaker');
    $p4B1aUrl = 'https://nb-p4-b1a.test';
    $p4B1aClient = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient($p4B1aUrl, 'tok', true, 5, 2);
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (ClientRequest $req) use ($d1Uuid) {
        $p = (string) parse_url($req->url(), PHP_URL_PATH);
        if ($p === '/api/status/') {
            return Http::response(['nautobot-version' => '3.0.0'], 200);
        }
        if ($p === '/api/dcim/devices/') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => $d1Uuid, 'name' => 'sw-alpha', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch']]]], 200);
        }
        if ($p === '/api/circuits/circuits/') {
            return Http::response(['count' => 6000, 'next' => null, 'results' => [['id' => 'ckt-b1a', 'cid' => 'CID-B1A', 'status' => ['name' => 'Active']]]], 200);
        }
        if ($p === '/api/circuits/circuit-terminations/') {
            return Http::response(['count' => 3000, 'next' => null, 'results' => [['id' => 'ct-b1a', 'circuit' => ['id' => 'ckt-b1a'], 'term_side' => 'A', 'location' => ['name' => 'HQ']]]], 200);
        }

        return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
    });
    $p4B1aSvc = new \LibreNMS\Plugins\Nautobot\Services\NautobotDataService($p4B1aClient, new \LibreNMS\Plugins\Nautobot\Services\DeviceMatcher($p4B1aClient));
    $p4WrittenTtls = [];
    $p4CaptureTtl = true;
    $p4B1aOut = $p4B1aSvc->fleetOverview(true);
    $p4CaptureTtl = false;
    $p4B1aTtl = $p4WrittenTtls[$p4B1FleetKey] ?? null;
    $p4B1aStaleWrote = array_key_exists($p4B1FleetKey.'.stale', $p4WrittenTtls);
    $p4B1aStaleAfter = Cache::get($p4B1FleetKey.'.stale');
    $check(
        empty($p4B1aOut['partial'])
        && ! empty($p4B1aOut['truncatedDatasets'])
        && $p4B1aTtl === 120
        && $p4B1aStaleWrote
        && is_array($p4B1aStaleAfter)
        && ($p4B1aStaleAfter['marker'] ?? '') !== 'old-stale',
        'pr4-b1a: fixed pagination cap (truncated=true, error=null) keeps normal TTL, writes .stale, and preserves truncatedDatasets',
        json_encode(['partial' => $p4B1aOut['partial'] ?? null, 'truncatedDatasets' => $p4B1aOut['truncatedDatasets'] ?? null, 'ttl' => $p4B1aTtl, 'staleWrote' => $p4B1aStaleWrote])
    );

    // pr4-b1b: Mid-pagination HTTP 500 and rejected next URL on circuit-terminations mark partial=true, cache <=30s, and preserve .stale.
    Cache::forget($p4B1FleetKey);
    Cache::put($p4B1FleetKey.'.stale', ['connected' => true, 'marker' => 'keep-b1b-stale'], 600);
    Cache::forget('nautobot.circuit_breaker');
    $p4B1bUrl = 'https://nb-p4-b1b.test';
    $p4B1bClient = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient($p4B1bUrl, 'tok', true, 5, 2);
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (ClientRequest $req) use ($p4B1bUrl, $d1Uuid) {
        $p = (string) parse_url($req->url(), PHP_URL_PATH);
        if ($p === '/api/status/') {
            return Http::response(['nautobot-version' => '3.0.0'], 200);
        }
        if ($p === '/api/dcim/devices/') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => $d1Uuid, 'name' => 'sw-alpha', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch']]]], 200);
        }
        if ($p === '/api/circuits/circuits/') {
            if (str_contains($req->url(), 'offset=1')) {
                return Http::response(['detail' => 'mid-page boom'], 500);
            }

            return Http::response(['count' => 2, 'next' => $p4B1bUrl.'/api/circuits/circuits/?offset=1', 'results' => [['id' => 'ckt-b1b-1', 'cid' => 'CID-B1B-1', 'status' => ['name' => 'Active']]]], 200);
        }

        return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
    });
    $p4B1bSvc = new \LibreNMS\Plugins\Nautobot\Services\NautobotDataService($p4B1bClient, new \LibreNMS\Plugins\Nautobot\Services\DeviceMatcher($p4B1bClient));
    $p4WrittenTtls = [];
    $p4CaptureTtl = true;
    $p4B1bOut1 = $p4B1bSvc->fleetOverview(true);
    $p4CaptureTtl = false;
    $p4B1bTtl1 = $p4WrittenTtls[$p4B1FleetKey] ?? null;
    $p4B1bStaleWrote1 = array_key_exists($p4B1FleetKey.'.stale', $p4WrittenTtls);
    $p4B1bStaleAfter1 = Cache::get($p4B1FleetKey.'.stale');

    Cache::forget('nautobot.circuit_breaker');
    $p4B1cUrl = 'https://nb-p4-b1c.test';
    $p4B1cClient = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient($p4B1cUrl, 'tok', true, 5, 2);
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (ClientRequest $req) use ($p4B1cUrl, $d1Uuid) {
        $p = (string) parse_url($req->url(), PHP_URL_PATH);
        if ($p === '/api/status/') {
            return Http::response(['nautobot-version' => '3.0.0'], 200);
        }
        if ($p === '/api/dcim/devices/') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => $d1Uuid, 'name' => 'sw-alpha', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch']]]], 200);
        }
        if ($p === '/api/circuits/circuits/') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => 'ckt-b1c-1', 'cid' => 'CID-B1C-1', 'status' => ['name' => 'Active']]]], 200);
        }
        if ($p === '/api/circuits/circuit-terminations/') {
            return Http::response(['count' => 2, 'next' => $p4B1cUrl.'/api/circuits/../other/?offset=1', 'results' => [['id' => 'ct-b1c-1', 'circuit' => ['id' => 'ckt-b1c-1'], 'term_side' => 'A', 'location' => ['name' => 'HQ']]]], 200);
        }

        return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
    });
    $p4B1cSvc = new \LibreNMS\Plugins\Nautobot\Services\NautobotDataService($p4B1cClient, new \LibreNMS\Plugins\Nautobot\Services\DeviceMatcher($p4B1cClient));
    $p4WrittenTtls = [];
    $p4CaptureTtl = true;
    $p4B1bOut2 = $p4B1cSvc->fleetOverview(true);
    $p4CaptureTtl = false;
    $p4B1bTtl2 = $p4WrittenTtls[$p4B1FleetKey] ?? null;
    $p4B1bStaleWrote2 = array_key_exists($p4B1FleetKey.'.stale', $p4WrittenTtls);
    $p4B1bStaleAfter2 = Cache::get($p4B1FleetKey.'.stale');
    $setPluginSettings();
    $check(
        ! empty($p4B1bOut1['partial']) && is_int($p4B1bTtl1) && $p4B1bTtl1 <= 30 && ! $p4B1bStaleWrote1 && ($p4B1bStaleAfter1['marker'] ?? '') === 'keep-b1b-stale'
        && ! empty($p4B1bOut2['partial']) && is_int($p4B1bTtl2) && $p4B1bTtl2 <= 30 && ! $p4B1bStaleWrote2 && ($p4B1bStaleAfter2['marker'] ?? '') === 'keep-b1b-stale',
        'pr4-b1b: mid-pagination HTTP 500 and rejected next URL on circuit-terminations mark partial=true, cache <=30s, and preserve .stale',
        json_encode(['out1Partial' => $p4B1bOut1['partial'] ?? null, 'ttl1' => $p4B1bTtl1, 'staleWrote1' => $p4B1bStaleWrote1, 'out2Partial' => $p4B1bOut2['partial'] ?? null, 'ttl2' => $p4B1bTtl2, 'staleWrote2' => $p4B1bStaleWrote2])
    );

    // pr5-1: Mid-list HTTP 404 (circuits and circuit-terminations) marks partial=true, caches <=30s, preserves .stale,
    // and is NOT placed in truncatedDatasets; first-page 404/401/403 remain non-partial with normal TTL.
    $setPluginSettings(['cache_ttl' => 120]);
    $p5FleetKey = \LibreNMS\Plugins\Nautobot\Services\NautobotDataService::fleetCacheKey();
    Cache::forget($p5FleetKey);
    Cache::put($p5FleetKey.'.stale', ['connected' => true, 'marker' => 'keep-p5-1-stale'], 600);
    Cache::forget('nautobot.circuit_breaker');
    $p5Mid404Url = 'https://nb-p5-mid404.test';
    $p5Mid404Client = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient($p5Mid404Url, 'tok', true, 5, 2);
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (ClientRequest $req) use ($p5Mid404Url, $d1Uuid) {
        $p = (string) parse_url($req->url(), PHP_URL_PATH);
        if ($p === '/api/status/') {
            return Http::response(['nautobot-version' => '3.0.0'], 200);
        }
        if ($p === '/api/dcim/devices/') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => $d1Uuid, 'name' => 'sw-alpha', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch']]]], 200);
        }
        if ($p === '/api/circuits/circuits/') {
            if (str_contains($req->url(), 'offset=1')) {
                return Http::response(['detail' => 'Not found'], 404);
            }

            return Http::response(['count' => 2, 'next' => $p5Mid404Url.'/api/circuits/circuits/?offset=1', 'results' => [['id' => 'ckt-p5-1', 'cid' => 'CID-P5-1', 'status' => ['name' => 'Active']]]], 200);
        }

        return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
    });
    $p5Mid404Svc = new \LibreNMS\Plugins\Nautobot\Services\NautobotDataService($p5Mid404Client, new \LibreNMS\Plugins\Nautobot\Services\DeviceMatcher($p5Mid404Client));
    $p4WrittenTtls = [];
    $p4CaptureTtl = true;
    $p5Out1 = $p5Mid404Svc->fleetOverview(true);
    $p4CaptureTtl = false;
    $p5Ttl1 = $p4WrittenTtls[$p5FleetKey] ?? null;
    $p5StaleWrote1 = array_key_exists($p5FleetKey.'.stale', $p4WrittenTtls);

    Cache::forget($p5FleetKey);
    Cache::forget('nautobot.circuit_breaker');
    $p5Term404Url = 'https://nb-p5-term404.test';
    $p5Term404Client = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient($p5Term404Url, 'tok', true, 5, 2);
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (ClientRequest $req) use ($p5Term404Url, $d1Uuid) {
        $p = (string) parse_url($req->url(), PHP_URL_PATH);
        if ($p === '/api/status/') {
            return Http::response(['nautobot-version' => '3.0.0'], 200);
        }
        if ($p === '/api/dcim/devices/') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => $d1Uuid, 'name' => 'sw-alpha', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch']]]], 200);
        }
        if ($p === '/api/circuits/circuits/') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => 'ckt-p5-2', 'cid' => 'CID-P5-2', 'status' => ['name' => 'Active']]]], 200);
        }
        if ($p === '/api/circuits/circuit-terminations/') {
            if (str_contains($req->url(), 'offset=1')) {
                return Http::response(['detail' => 'Not found'], 404);
            }

            return Http::response(['count' => 2, 'next' => $p5Term404Url.'/api/circuits/circuit-terminations/?offset=1', 'results' => [['id' => 'ct-p5-2', 'circuit' => ['id' => 'ckt-p5-2'], 'term_side' => 'A', 'location' => ['name' => 'HQ']]]], 200);
        }

        return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
    });
    $p5Term404Svc = new \LibreNMS\Plugins\Nautobot\Services\NautobotDataService($p5Term404Client, new \LibreNMS\Plugins\Nautobot\Services\DeviceMatcher($p5Term404Client));
    $p4WrittenTtls = [];
    $p4CaptureTtl = true;
    $p5Out2 = $p5Term404Svc->fleetOverview(true);
    $p4CaptureTtl = false;
    $p5Ttl2 = $p4WrittenTtls[$p5FleetKey] ?? null;
    $p5StaleWrote2 = array_key_exists($p5FleetKey.'.stale', $p4WrittenTtls);

    Cache::forget($p5FleetKey);
    Cache::forget('nautobot.circuit_breaker');
    $p5First404Url = 'https://nb-p5-first404.test';
    $p5First404Client = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient($p5First404Url, 'tok', true, 5, 2);
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (ClientRequest $req) use ($d1Uuid) {
        $p = (string) parse_url($req->url(), PHP_URL_PATH);
        if ($p === '/api/status/') {
            return Http::response(['nautobot-version' => '3.0.0'], 200);
        }
        if ($p === '/api/dcim/devices/') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => $d1Uuid, 'name' => 'sw-alpha', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch']]]], 200);
        }
        if ($p === '/api/plugins/golden-config/config-compliance/') {
            return Http::response(['detail' => 'Not found'], 404);
        }
        if ($p === '/api/plugins/nautobot-device-lifecycle-mgmt/hardware/') {
            return Http::response(['detail' => 'Forbidden'], 403);
        }
        if ($p === '/api/plugins/circuit-maintenance/maintenance/') {
            return Http::response(['detail' => 'Unauthorized'], 401);
        }

        return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
    });
    $p5First404Svc = new \LibreNMS\Plugins\Nautobot\Services\NautobotDataService($p5First404Client, new \LibreNMS\Plugins\Nautobot\Services\DeviceMatcher($p5First404Client));
    $p4WrittenTtls = [];
    $p4CaptureTtl = true;
    $p5Out3 = $p5First404Svc->fleetOverview(true);
    $p4CaptureTtl = false;
    $p5Ttl3 = $p4WrittenTtls[$p5FleetKey] ?? null;
    $p5StaleWrote3 = array_key_exists($p5FleetKey.'.stale', $p4WrittenTtls);

    $check(
        ! empty($p5Out1['partial']) && is_int($p5Ttl1) && $p5Ttl1 <= 30 && ! $p5StaleWrote1
        && in_array('Circuits', $p5Out1['partialDatasets'] ?? [], true) && empty($p5Out1['truncatedDatasets'])
        && ! empty($p5Out2['partial']) && is_int($p5Ttl2) && $p5Ttl2 <= 30 && ! $p5StaleWrote2
        && in_array('Circuit Terminations', $p5Out2['partialDatasets'] ?? [], true)
        && empty($p5Out3['partial']) && $p5Ttl3 === 120 && $p5StaleWrote3
        && empty($p5Out3['partialDatasets']),
        'pr5-1: mid-list 404 (circuits/terminations) marks partial=true and excludes truncatedDatasets; first-page 404/401/403 remain non-partial',
        json_encode([
            'out1' => ['partial' => $p5Out1['partial'] ?? null, 'ttl' => $p5Ttl1, 'staleWrote' => $p5StaleWrote1, 'pd' => $p5Out1['partialDatasets'] ?? null, 'td' => $p5Out1['truncatedDatasets'] ?? null],
            'out2' => ['partial' => $p5Out2['partial'] ?? null, 'ttl' => $p5Ttl2, 'staleWrote' => $p5StaleWrote2, 'pd' => $p5Out2['partialDatasets'] ?? null],
            'out3' => ['partial' => $p5Out3['partial'] ?? null, 'ttl' => $p5Ttl3, 'staleWrote' => $p5StaleWrote3, 'pd' => $p5Out3['partialDatasets'] ?? null],
        ])
    );

    // pr5-2: Uncapped CLI fleetOverview(true, false) does not pin cache at 30s on permanent first-page HTTP 400/500
    // from optional endpoints, while timeout, retryable 503, and mid-list 500 still stay partial and preserve .stale.
    $p5CliPermUrl = 'https://nb-p5-cli-perm.test';
    $p5CliPermMode = 'perm_400_500';
    $p5CliPermClient = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient($p5CliPermUrl, 'tok', true, 5, 2);
    $p5CliPermSvc = new \LibreNMS\Plugins\Nautobot\Services\NautobotDataService($p5CliPermClient, new \LibreNMS\Plugins\Nautobot\Services\DeviceMatcher($p5CliPermClient));
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (ClientRequest $req) use ($p5CliPermUrl, &$p5CliPermMode, $d1Uuid) {
        $p = (string) parse_url($req->url(), PHP_URL_PATH);
        if ($p === '/api/status/') {
            return Http::response(['nautobot-version' => '3.0.0'], 200);
        }
        if ($p === '/api/dcim/devices/') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => $d1Uuid, 'name' => 'sw-alpha', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch']]]], 200);
        }
        if ($p5CliPermMode === 'perm_400_500') {
            if ($p === '/api/circuits/circuits/') {
                return Http::response(['detail' => 'bad query'], 400);
            }
            if ($p === '/api/plugins/nautobot-device-lifecycle-mgmt/hardware/') {
                return Http::response(['detail' => 'server bug'], 500);
            }
        } elseif ($p5CliPermMode === 'perm_term_500') {
            if ($p === '/api/circuits/circuits/') {
                return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => 'ckt-p5-t', 'cid' => 'CID-P5-T', 'status' => ['name' => 'Active']]]], 200);
            }
            if ($p === '/api/circuits/circuit-terminations/') {
                return Http::response(['detail' => 'term bug'], 500);
            }
        } elseif ($p5CliPermMode === 'timeout') {
            if ($p === '/api/circuits/circuits/') {
                throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: Operation timed out after 5000 milliseconds');
            }
        } elseif ($p5CliPermMode === 'retry_503') {
            if ($p === '/api/circuits/circuits/') {
                return Http::response(['detail' => 'service unavailable'], 503);
            }
        } elseif ($p5CliPermMode === 'mid_500') {
            if ($p === '/api/circuits/circuits/') {
                if (str_contains($req->url(), 'offset=1')) {
                    return Http::response(['detail' => 'mid boom'], 500);
                }

                return Http::response(['count' => 2, 'next' => $p5CliPermUrl.'/api/circuits/circuits/?offset=1', 'results' => [['id' => 'ckt-p5-m', 'cid' => 'CID-P5-M', 'status' => ['name' => 'Active']]]], 200);
            }
        }

        return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
    });

    $p5CliPermMode = 'perm_400_500';
    Cache::forget($p5FleetKey);
    Cache::put($p5FleetKey.'.stale', ['connected' => true, 'marker' => 'old-p5-2'], 600);
    Cache::forget('nautobot.circuit_breaker');
    $p4WrittenTtls = [];
    $p4CaptureTtl = true;
    $p5C1 = $p5CliPermSvc->fleetOverview(true, false);
    $p4CaptureTtl = false;
    $p5C1Ttl = $p4WrittenTtls[$p5FleetKey] ?? null;
    $p5C1Stale = array_key_exists($p5FleetKey.'.stale', $p4WrittenTtls);

    $p5CliPermMode = 'perm_term_500';
    Cache::forget($p5FleetKey);
    Cache::put($p5FleetKey.'.stale', ['connected' => true, 'marker' => 'old-p5-2t'], 600);
    Cache::forget('nautobot.circuit_breaker');
    $p4WrittenTtls = [];
    $p4CaptureTtl = true;
    $p5C2 = $p5CliPermSvc->fleetOverview(true, false);
    $p4CaptureTtl = false;
    $p5C2Ttl = $p4WrittenTtls[$p5FleetKey] ?? null;
    $p5C2Stale = array_key_exists($p5FleetKey.'.stale', $p4WrittenTtls);

    $p5CliPermMode = 'timeout';
    Cache::forget($p5FleetKey);
    Cache::put($p5FleetKey.'.stale', ['connected' => true, 'marker' => 'keep-p5-2-timeout'], 600);
    Cache::forget('nautobot.circuit_breaker');
    $p4WrittenTtls = [];
    $p4CaptureTtl = true;
    $p5C3 = $p5CliPermSvc->fleetOverview(true, false);
    $p4CaptureTtl = false;
    $p5C3Ttl = $p4WrittenTtls[$p5FleetKey] ?? null;
    $p5C3Stale = array_key_exists($p5FleetKey.'.stale', $p4WrittenTtls);

    $p5CliPermMode = 'retry_503';
    Cache::forget($p5FleetKey);
    Cache::put($p5FleetKey.'.stale', ['connected' => true, 'marker' => 'keep-p5-2-503'], 600);
    Cache::forget('nautobot.circuit_breaker');
    $p4WrittenTtls = [];
    $p4CaptureTtl = true;
    $p5C4 = $p5CliPermSvc->fleetOverview(true, false);
    $p4CaptureTtl = false;
    $p5C4Ttl = $p4WrittenTtls[$p5FleetKey] ?? null;
    $p5C4Stale = array_key_exists($p5FleetKey.'.stale', $p4WrittenTtls);

    $p5CliPermMode = 'mid_500';
    Cache::forget($p5FleetKey);
    Cache::put($p5FleetKey.'.stale', ['connected' => true, 'marker' => 'keep-p5-2-mid500'], 600);
    Cache::forget('nautobot.circuit_breaker');
    $p4WrittenTtls = [];
    $p4CaptureTtl = true;
    $p5C5 = $p5CliPermSvc->fleetOverview(true, false);
    $p4CaptureTtl = false;
    $p5C5Ttl = $p4WrittenTtls[$p5FleetKey] ?? null;
    $p5C5Stale = array_key_exists($p5FleetKey.'.stale', $p4WrittenTtls);

    $check(
        empty($p5C1['partial']) && $p5C1Ttl === 120 && $p5C1Stale && in_array('Circuits', $p5C1['partialDatasets'] ?? [], true)
        && empty($p5C2['partial']) && $p5C2Ttl === 120 && $p5C2Stale && in_array('Circuit Terminations', $p5C2['partialDatasets'] ?? [], true)
        && ! empty($p5C3['partial']) && ! empty($p5C3['timedOut']) && is_int($p5C3Ttl) && $p5C3Ttl <= 30 && ! $p5C3Stale
        && ! empty($p5C4['partial']) && is_int($p5C4Ttl) && $p5C4Ttl <= 30 && ! $p5C4Stale
        && ! empty($p5C5['partial']) && is_int($p5C5Ttl) && $p5C5Ttl <= 30 && ! $p5C5Stale,
        'pr5-2: uncapped CLI fleetOverview(true, false) treats permanent optional 400/500 as cacheable while timeout, 503, and mid-list 500 stay partial and preserve .stale',
        json_encode([
            'c1' => [$p5C1['partial'] ?? null, $p5C1Ttl, $p5C1Stale],
            'c2' => [$p5C2['partial'] ?? null, $p5C2Ttl, $p5C2Stale],
            'c3' => [$p5C3['partial'] ?? null, $p5C3['timedOut'] ?? null, $p5C3Ttl, $p5C3Stale],
            'c4' => [$p5C4['partial'] ?? null, $p5C4Ttl, $p5C4Stale],
            'c5' => [$p5C5['partial'] ?? null, $p5C5Ttl, $p5C5Stale],
        ])
    );

    // pr5-3: Capped refresh returning partial does NOT overwrite an existing complete fleet cache entry;
    // it preserves the complete entry for normal reads and returns it with stale=true and stale_partial=true.
    $p5CompleteEntry = ['connected' => true, 'partial' => false, 'marker' => 'warmed-complete-entry', 'devices' => [['id' => $d1Uuid, 'name' => 'sw-alpha']], 'fetchedAt' => '2027-01-01 00:00:00 UTC'];
    Cache::put($p5FleetKey, $p5CompleteEntry, 600);
    Cache::put($p5FleetKey.'.stale', $p5CompleteEntry, 3600);
    Cache::forget('nautobot.circuit_breaker');
    $p5PresClient = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient('https://nb-p5-pres.test', 'tok', true, 5, 2);
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (ClientRequest $req) use ($d1Uuid) {
        $p = (string) parse_url($req->url(), PHP_URL_PATH);
        if ($p === '/api/status/') {
            return Http::response(['nautobot-version' => '3.0.0'], 200);
        }
        if ($p === '/api/dcim/devices/') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => $d1Uuid, 'name' => 'sw-alpha', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch']]]], 200);
        }
        if ($p === '/api/circuits/circuits/') {
            return Http::response(['detail' => 'bad request'], 400);
        }

        return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
    });
    $p5PresSvc = new \LibreNMS\Plugins\Nautobot\Services\NautobotDataService($p5PresClient, new \LibreNMS\Plugins\Nautobot\Services\DeviceMatcher($p5PresClient));
    $p4WrittenTtls = [];
    $p4CaptureTtl = true;
    $p5PresRefreshOut = $p5PresSvc->fleetOverview(true);
    $p4CaptureTtl = false;
    $p5PresWroteCache = array_key_exists($p5FleetKey, $p4WrittenTtls);
    $p5PresWroteStale = array_key_exists($p5FleetKey.'.stale', $p4WrittenTtls);
    $p5PresNextRead = $p5PresSvc->fleetOverview(false);
    $check(
        ! $p5PresWroteCache
        && ! $p5PresWroteStale
        && ! empty($p5PresRefreshOut['stale'])
        && ! empty($p5PresRefreshOut['stale_partial'])
        && ($p5PresRefreshOut['marker'] ?? '') === 'warmed-complete-entry'
        && ($p5PresNextRead['marker'] ?? '') === 'warmed-complete-entry'
        && empty($p5PresNextRead['stale']),
        'pr5-3: partial refresh preserves existing complete fleet cache entry and returns it marked stale_partial',
        json_encode(['wroteCache' => $p5PresWroteCache, 'wroteStale' => $p5PresWroteStale, 'refreshStale' => $p5PresRefreshOut['stale'] ?? null, 'refreshStalePartial' => $p5PresRefreshOut['stale_partial'] ?? null, 'refreshMarker' => $p5PresRefreshOut['marker'] ?? null, 'nextMarker' => $p5PresNextRead['marker'] ?? null])
    );

    // pr5-4a: Mid-list timeout + deadline-skipped datasets set timedOut=true, populate partialDatasets/partialReasons,
    // and never place timed-out datasets into truncatedDatasets.
    Cache::forget($p5FleetKey);
    Cache::forget('nautobot.circuit_breaker');
    $p5ToUrl = 'https://nb-p5-timeout.test';
    $p5ToClient = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient($p5ToUrl, 'tok', true, 5, 2);
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (ClientRequest $req) use ($p5ToClient, $p5ToUrl, $d1Uuid) {
        $p = (string) parse_url($req->url(), PHP_URL_PATH);
        if ($p === '/api/status/') {
            return Http::response(['nautobot-version' => '3.0.0'], 200);
        }
        if ($p === '/api/dcim/devices/') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => $d1Uuid, 'name' => 'sw-alpha', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch']]]], 200);
        }
        if ($p === '/api/circuits/circuits/') {
            if (str_contains($req->url(), 'offset=1')) {
                $p5ToClient->setDeadline(microtime(true) - 1.0);
                throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: Operation timed out after 1000 milliseconds');
            }

            return Http::response(['count' => 2, 'next' => $p5ToUrl.'/api/circuits/circuits/?offset=1', 'results' => [['id' => 'ckt-p5-to', 'cid' => 'CID-P5-TO', 'status' => ['name' => 'Active']]]], 200);
        }

        return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
    });
    $p5ToSvc = new \LibreNMS\Plugins\Nautobot\Services\NautobotDataService($p5ToClient, new \LibreNMS\Plugins\Nautobot\Services\DeviceMatcher($p5ToClient));
    $p5ToClient->setDeadline(microtime(true) + 1.0);
    $p5ToOut = $p5ToSvc->fleetOverview(true);
    $p5ToClient->setDeadline(null);
    $p5ToReasonsStr = implode('; ', $p5ToOut['partialReasons'] ?? []);
    $check(
        ! empty($p5ToOut['partial'])
        && ! empty($p5ToOut['timedOut'])
        && empty($p5ToOut['truncatedDatasets'])
        && in_array('Circuits', $p5ToOut['partialDatasets'] ?? [], true)
        && in_array('Golden Config', $p5ToOut['partialDatasets'] ?? [], true)
        && in_array('Locations', $p5ToOut['partialDatasets'] ?? [], true)
        && str_contains($p5ToReasonsStr, 'time limit reached'),
        'pr5-4a: mid-list timeout and deadline-skipped datasets set timedOut=true and partialReasons instead of truncatedDatasets',
        json_encode(['partial' => $p5ToOut['partial'] ?? null, 'timedOut' => $p5ToOut['timedOut'] ?? null, 'td' => $p5ToOut['truncatedDatasets'] ?? null, 'pd' => $p5ToOut['partialDatasets'] ?? null, 'reasons' => $p5ToOut['partialReasons'] ?? null])
    );

    // pr5-4b: buildDynamicGroupsCache() reports clear pagination cap error when dynamic-groups list itself hits cap.
    $p5DgCapUrl = 'https://nb-p5-dgcap.test';
    Cache::forget('nautobot.dynamic_groups.members.'.sha1($p5DgCapUrl));
    Cache::forget('nautobot.circuit_breaker');
    $p5DgCapClient = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient($p5DgCapUrl, 'tok', true, 5, 2);
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (ClientRequest $req) {
        $p = (string) parse_url($req->url(), PHP_URL_PATH);
        if ($p === '/api/extras/dynamic-groups/') {
            return Http::response(['count' => 9999, 'next' => null, 'results' => [['id' => 'dg-cap-1', 'name' => 'CapGrp']]], 200);
        }

        return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
    });
    $p5DgCapSvc = new \LibreNMS\Plugins\Nautobot\Services\NautobotDataService($p5DgCapClient, new \LibreNMS\Plugins\Nautobot\Services\DeviceMatcher($p5DgCapClient));
    $p5DgCapRes = $p5DgCapSvc->buildDynamicGroupsCache($p5DgCapUrl);
    $check(
        $p5DgCapRes['ok'] === false
        && $p5DgCapRes['complete'] === false
        && is_string($p5DgCapRes['error'])
        && stripos($p5DgCapRes['error'], 'pagination cap') !== false,
        'pr5-4b: buildDynamicGroupsCache() reports clear pagination cap error when dynamic-groups list hits cap',
        json_encode($p5DgCapRes)
    );

    // pr5-5: nautobot:sync-cache --fleet-only records ok=false in task run and recordSync() on stale fallback and partial load.
    DB::table('nautobot_task_runs')->where('task', 'nautobot:sync-cache')->delete();
    Cache::forget($p5FleetKey);
    Cache::put($p5FleetKey.'.stale', ['connected' => true, 'partial' => false, 'devices' => [['id' => $d1Uuid, 'name' => 'sw-alpha']], 'fetchedAt' => '2027-01-01 00:00:00 UTC'], 3600);
    Cache::forget('nautobot.circuit_breaker');
    $p5SyncStaleUrl = 'https://nb-p5-syncstale.test';
    $p5SyncStaleClient = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient($p5SyncStaleUrl, 'tok', true, 5, 2);
    $p5SyncStaleSvc = new \LibreNMS\Plugins\Nautobot\Services\NautobotDataService($p5SyncStaleClient, new \LibreNMS\Plugins\Nautobot\Services\DeviceMatcher($p5SyncStaleClient));
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function () {
        return Http::response(['detail' => 'outage'], 500);
    });
    app()->instance(\LibreNMS\Plugins\Nautobot\Services\NautobotClient::class, $p5SyncStaleClient);
    app()->instance(\LibreNMS\Plugins\Nautobot\Services\NautobotDataService::class, $p5SyncStaleSvc);
    try {
        $p5SyncStaleExit = Artisan::call('nautobot:sync-cache', ['--fleet-only' => true]);
    } finally {
        app()->forgetInstance(\LibreNMS\Plugins\Nautobot\Services\NautobotClient::class);
        app()->forgetInstance(\LibreNMS\Plugins\Nautobot\Services\NautobotDataService::class);
    }
    $p5SyncStaleRow = DB::table('nautobot_task_runs')->where('task', 'nautobot:sync-cache')->first();
    $p5SyncStaleMetrics = \LibreNMS\Plugins\Nautobot\Services\ApiMetricsStore::summary();

    DB::table('nautobot_task_runs')->where('task', 'nautobot:sync-cache')->delete();
    Cache::forget($p5FleetKey);
    Cache::forget($p5FleetKey.'.stale');
    Cache::forget('nautobot.circuit_breaker');
    $p5SyncPartUrl = 'https://nb-p5-syncpart.test';
    $p5SyncPartClient = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient($p5SyncPartUrl, 'tok', true, 5, 2);
    $p5SyncPartSvc = new \LibreNMS\Plugins\Nautobot\Services\NautobotDataService($p5SyncPartClient, new \LibreNMS\Plugins\Nautobot\Services\DeviceMatcher($p5SyncPartClient));
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (ClientRequest $req) use ($p5SyncPartUrl, $d1Uuid) {
        $p = (string) parse_url($req->url(), PHP_URL_PATH);
        if ($p === '/api/status/') {
            return Http::response(['nautobot-version' => '3.0.0'], 200);
        }
        if ($p === '/api/dcim/devices/') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => $d1Uuid, 'name' => 'sw-alpha', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch']]]], 200);
        }
        if ($p === '/api/circuits/circuits/') {
            if (str_contains($req->url(), 'offset=1')) {
                return Http::response(['detail' => 'mid boom'], 500);
            }

            return Http::response(['count' => 2, 'next' => $p5SyncPartUrl.'/api/circuits/circuits/?offset=1', 'results' => [['id' => 'ckt-p5-sp', 'cid' => 'CID-P5-SP', 'status' => ['name' => 'Active']]]], 200);
        }

        return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
    });
    app()->instance(\LibreNMS\Plugins\Nautobot\Services\NautobotClient::class, $p5SyncPartClient);
    app()->instance(\LibreNMS\Plugins\Nautobot\Services\NautobotDataService::class, $p5SyncPartSvc);
    try {
        $p5SyncPartExit = Artisan::call('nautobot:sync-cache', ['--fleet-only' => true]);
    } finally {
        app()->forgetInstance(\LibreNMS\Plugins\Nautobot\Services\NautobotClient::class);
        app()->forgetInstance(\LibreNMS\Plugins\Nautobot\Services\NautobotDataService::class);
    }
    $p5SyncPartRow = DB::table('nautobot_task_runs')->where('task', 'nautobot:sync-cache')->first();
    $p5SyncPartMetrics = \LibreNMS\Plugins\Nautobot\Services\ApiMetricsStore::summary();
    $setPluginSettings();
    $check(
        $p5SyncStaleExit !== 0
        && $p5SyncStaleRow !== null && (int) $p5SyncStaleRow->ok === 0 && stripos((string) $p5SyncStaleRow->error, 'stale') !== false
        && $p5SyncStaleMetrics['last_sync_type'] === 'fleet_cache' && $p5SyncStaleMetrics['last_sync_ok'] === false
        && $p5SyncPartExit !== 0
        && $p5SyncPartRow !== null && (int) $p5SyncPartRow->ok === 0 && stripos((string) $p5SyncPartRow->error, 'partial') !== false
        && $p5SyncPartMetrics['last_sync_type'] === 'fleet_cache' && $p5SyncPartMetrics['last_sync_ok'] === false,
        'pr5-5: nautobot:sync-cache --fleet-only records ok=false in task runs and recordSync() on stale fallback and partial fleet load',
        json_encode([
            'stale' => ['exit' => $p5SyncStaleExit, 'ok' => $p5SyncStaleRow->ok ?? null, 'err' => $p5SyncStaleRow->error ?? null, 'syncOk' => $p5SyncStaleMetrics['last_sync_ok']],
            'part' => ['exit' => $p5SyncPartExit, 'ok' => $p5SyncPartRow->ok ?? null, 'err' => $p5SyncPartRow->error ?? null, 'syncOk' => $p5SyncPartMetrics['last_sync_ok']],
        ])
    );

    // === URL-change regression tests ===
    // url-change-1: Origin change without token or clear_token is rejected with explicit "Settings were not saved." flash message
    // (both when a DB token exists and when no DB token exists).
    $setPluginSettings();
    $uc1DbRes = $send('POST', '/plugin/nautobot/settings', ['Content-Type' => 'application/json'], (string) json_encode([
        'url' => 'https://blocked-db-host.example.com',
        'token' => '',
        'verify_ssl' => '1',
    ]), $admin);
    $uc1DbErr = (string) $app->make('session')->driver()->get('nb_err', '');
    $uc1DbUrlAfter = (string) SettingsStore::all(true)['url'];

    $uc1Plugin = Plugin::query()->where('plugin_name', 'nautobot')->first();
    $uc1RawSettings = is_array($uc1Plugin?->settings) ? $uc1Plugin->settings : [];
    unset($uc1RawSettings['token_encrypted']);
    $uc1Plugin->settings = $uc1RawSettings;
    $uc1Plugin->save();
    SettingsStore::all(true);
    $uc1EnvRes = $send('POST', '/plugin/nautobot/settings', ['Content-Type' => 'application/json'], (string) json_encode([
        'url' => 'https://blocked-env-host.example.com',
        'token' => '',
        'verify_ssl' => '1',
    ]), $admin);
    $uc1EnvErr = (string) $app->make('session')->driver()->get('nb_err', '');
    $uc1EnvUrlAfter = (string) SettingsStore::all(true)['url'];
    $setPluginSettings();
    $check(
        $uc1DbRes->getStatusCode() === 302 && $uc1DbUrlAfter === $nbUrl
        && str_contains($uc1DbErr, 'Settings were not saved.') && str_contains($uc1DbErr, 'Clear saved DB token')
        && $uc1EnvRes->getStatusCode() === 302 && $uc1EnvUrlAfter === $nbUrl
        && str_contains($uc1EnvErr, 'Settings were not saved.') && str_contains($uc1EnvErr, '.env'),
        'url-change-1: origin change without token or clear_token is rejected with explicit not-saved guidance for DB and .env tokens',
        json_encode(['dbUrl' => $uc1DbUrlAfter, 'dbErr' => $uc1DbErr, 'envUrl' => $uc1EnvUrlAfter, 'envErr' => $uc1EnvErr])
    );

    // url-change-2: Origin change WITH clear_token=1 succeeds, clears DB read/write tokens, invalidates old caches, and bumps host_ver.
    $setPluginSettings(['write_token_encrypted' => Crypt::encryptString('old-write-uc2')]);
    $uc2OldHash = sha1($nbUrl);
    Cache::put('nautobot.host_ver', 1, 300);
    Cache::put('nautobot.fleet.overview', ['old' => 1, 'baseUrl' => $nbUrl], 300);
    Cache::put('nautobot.fleet.overview.stale', ['old' => 1, 'baseUrl' => $nbUrl], 300);
    Cache::put('nautobot.device.'.$d1->device_id, ['old' => 1, 'baseUrl' => $nbUrl], 300);
    Cache::put('nautobot.device.'.$d1->device_id.'.stale', ['old' => 1, 'baseUrl' => $nbUrl], 300);
    Cache::put('nautobot.cached_device_ids', [$d1->device_id], 300);
    Cache::put('nautobot.version.'.$uc2OldHash, '2.4.0', 300);
    Cache::put('nautobot.apps.'.$uc2OldHash, ['app1'], 300);
    Cache::put('nautobot.dynamic_groups.members.'.$uc2OldHash, ['groups' => []], 300);
    $uc2Res = $send('POST', '/plugin/nautobot/settings', ['Content-Type' => 'application/json'], (string) json_encode([
        'url' => 'https://cleared-new-host.example.com',
        'token' => '',
        'clear_token' => '1',
        'verify_ssl' => '1',
    ]), $admin);
    $uc2Settings = SettingsStore::all(true);
    $uc2HvAfter = (int) Cache::get('nautobot.host_ver', 1);
    $uc2Cleared = Cache::get('nautobot.fleet.overview') === null
        && Cache::get('nautobot.fleet.overview.stale') === null
        && Cache::get('nautobot.device.'.$d1->device_id) === null
        && Cache::get('nautobot.device.'.$d1->device_id.'.stale') === null
        && Cache::get('nautobot.version.'.$uc2OldHash) === null
        && Cache::get('nautobot.apps.'.$uc2OldHash) === null
        && Cache::get('nautobot.dynamic_groups.members.'.$uc2OldHash) === null;
    $setPluginSettings();
    Cache::put('nautobot.host_ver', 1, 300);
    $check(
        $uc2Res->getStatusCode() === 302
        && ($uc2Settings['url'] ?? '') === 'https://cleared-new-host.example.com'
        && ($uc2Settings['has_db_token'] ?? true) === false
        && ($uc2Settings['has_db_write_token'] ?? true) === false
        && $uc2HvAfter >= 2
        && $uc2Cleared,
        'url-change-2: origin change with clear_token=1 saves URL, clears DB read/write tokens, clears old caches, and bumps host_ver',
        json_encode(['url' => $uc2Settings['url'] ?? null, 'hasTok' => $uc2Settings['has_db_token'] ?? null, 'hasWrite' => $uc2Settings['has_db_write_token'] ?? null, 'hv' => $uc2HvAfter, 'cleared' => $uc2Cleared])
    );

    // url-change-3: Same-origin path change (/old -> /new) clears old caches and bumps host_ver.
    $uc3OldUrl = 'https://same-host.example.com/old';
    $uc3NewUrl = 'https://same-host.example.com/new';
    $uc3OldHash = sha1($uc3OldUrl);
    $setPluginSettings(['url' => $uc3OldUrl]);
    Cache::put('nautobot.host_ver', 1, 300);
    Cache::put('nautobot.fleet.overview', ['old' => 1, 'baseUrl' => $uc3OldUrl], 300);
    Cache::put('nautobot.device.'.$d1->device_id, ['old' => 1, 'baseUrl' => $uc3OldUrl], 300);
    Cache::put('nautobot.device.'.$d1->device_id.'.stale', ['old' => 1, 'baseUrl' => $uc3OldUrl], 300);
    Cache::put('nautobot.cached_device_ids', [$d1->device_id], 300);
    Cache::put('nautobot.version.'.$uc3OldHash, '3.0.0', 300);
    $uc3Res = $send('POST', '/plugin/nautobot/settings', ['Content-Type' => 'application/json'], (string) json_encode([
        'url' => $uc3NewUrl,
        'token' => '',
        'verify_ssl' => '1',
    ]), $admin);
    $uc3Settings = SettingsStore::all(true);
    $uc3HvAfter = (int) Cache::get('nautobot.host_ver', 1);
    $uc3Cleared = Cache::get('nautobot.fleet.overview') === null
        && Cache::get('nautobot.device.'.$d1->device_id) === null
        && Cache::get('nautobot.device.'.$d1->device_id.'.stale') === null
        && Cache::get('nautobot.version.'.$uc3OldHash) === null;
    $setPluginSettings();
    Cache::put('nautobot.host_ver', 1, 300);
    $check(
        $uc3Res->getStatusCode() === 302
        && ($uc3Settings['url'] ?? '') === $uc3NewUrl
        && $uc3HvAfter >= 2
        && $uc3Cleared,
        'url-change-3: same-origin path change invalidates device/fleet/version caches and bumps host_ver',
        json_encode(['url' => $uc3Settings['url'] ?? null, 'hv' => $uc3HvAfter, 'cleared' => $uc3Cleared])
    );

    // url-change-4: Direct URL change without bumping host_ver never serves old-server fresh or .stale caches.
    $uc4OldUrl = 'https://old-server.example.com';
    $uc4NewUrl = 'https://new-server.example.com';
    $setPluginSettings(['url' => $uc4NewUrl, 'cache_ttl' => 120]);
    Cache::put('nautobot.host_ver', 1, 300);
    Cache::forget('nautobot.circuit_breaker');
    $uc4DevKey = \LibreNMS\Plugins\Nautobot\Services\NautobotDataService::deviceCacheKey($d1->device_id);
    $uc4FleetKey = \LibreNMS\Plugins\Nautobot\Services\NautobotDataService::fleetCacheKey();
    $uc4PortKey = 'nautobot.port.'.$d1->device_id.'.h1.v'.max(1, (int) Cache::get('nautobot.port_ver.'.$d1->device_id, 1)).'.'.$pr3PortObj->port_id;
    $uc4OldDev = [
        'configured' => true,
        'found' => true,
        'baseUrl' => $uc4OldUrl,
        'device' => ['id' => $d1Uuid, 'name' => 'sw-old', 'location' => 'OLD-DC', 'rack' => 'R1', 'role' => 'Switch', 'status' => 'Active', 'ui_url' => $uc4OldUrl.'/dcim/devices/'.$d1Uuid.'/'],
    ];
    $uc4OldFleet = [
        'configured' => true,
        'connected' => true,
        'baseUrl' => $uc4OldUrl,
        'version' => '2.4.0',
        'devices' => [['id' => $d1Uuid, 'name' => 'sw-old', 'ui_url' => $uc4OldUrl.'/dcim/devices/'.$d1Uuid.'/']],
    ];
    $uc4OldPort = [
        'configured' => true,
        'found_device' => true,
        'found_interface' => true,
        'baseUrl' => $uc4OldUrl,
        'device' => ['id' => $d1Uuid, 'name' => 'sw-old', 'ui_url' => $uc4OldUrl.'/dcim/devices/'.$d1Uuid.'/'],
        'cable' => null,
        'error' => null,
    ];
    Cache::put($uc4DevKey, $uc4OldDev, 300);
    Cache::put($uc4DevKey.'.stale', $uc4OldDev, 300);
    Cache::put($uc4FleetKey, $uc4OldFleet, 300);
    Cache::put($uc4FleetKey.'.stale', $uc4OldFleet, 300);
    Cache::put($uc4PortKey, $uc4OldPort, 300);

    // 4a: Device overview hook ignores mismatched baseUrl cache.
    $uc4Hook = (new \LibreNMS\Plugins\Nautobot\Hooks\NautobotDeviceOverview())->data($d1);

    // 4b: New server fails 500 -> fleetOverview(true) and forDevice() MUST NOT fall back to old server .stale!
    $uc4Client = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient($uc4NewUrl, 'tok', true, 5, 2);
    $uc4Svc = new \LibreNMS\Plugins\Nautobot\Services\NautobotDataService($uc4Client, new \LibreNMS\Plugins\Nautobot\Services\DeviceMatcher($uc4Client));
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(fn () => Http::response(['detail' => 'new server error'], 500));
    $uc4FleetFail = $uc4Svc->fleetOverview(true);
    Cache::forget('nautobot.circuit_breaker');
    $uc4DevFail = $uc4Svc->forDevice($d1, false);
    Cache::forget('nautobot.circuit_breaker');
    $uc4AlertFail = $uc4Svc->buildAlertContext($d1);
    Cache::forget('nautobot.circuit_breaker');
    $uc4OvFail = $uc4Svc->overviewWidgetData($d1);
    Cache::forget('nautobot.circuit_breaker');

    // 4c: New server succeeds -> forDevice(), fleetOverview(), and forPort() bypass old cache & return new baseUrl!
    Cache::put($uc4DevKey, $uc4OldDev, 300);
    Cache::put($uc4FleetKey, $uc4OldFleet, 300);
    Cache::put($uc4PortKey, $uc4OldPort, 300);
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (ClientRequest $req) use ($d1Uuid, $pr3PortObj) {
        $p = (string) parse_url($req->url(), PHP_URL_PATH);
        if ($p === '/api/status/') {
            return Http::response(['nautobot-version' => '3.2.0'], 200);
        }
        if ($p === '/api/dcim/devices/') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => $d1Uuid, 'name' => 'sw-alpha', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch']]]], 200);
        }
        if ($p === '/api/dcim/interfaces/') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => 'if-uc4', 'name' => (string) ($pr3PortObj->ifName ?? '1/1/1'), 'type' => ['value' => '1000base-t', 'label' => '1GE'], 'enabled' => true]]], 200);
        }

        return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
    });
    $uc4FleetOk = $uc4Svc->fleetOverview(false);
    $uc4DevOk = $uc4Svc->forDevice($d1, false);
    $uc4PortOk = $uc4Svc->forPort($d1, $pr3PortObj, false);
    $setPluginSettings();
    $check(
        array_key_exists('summary', $uc4Hook) && $uc4Hook['summary'] === null
        && empty($uc4FleetFail['connected']) && ($uc4FleetFail['baseUrl'] ?? '') === $uc4NewUrl
        && empty($uc4DevFail['found']) && ($uc4DevFail['baseUrl'] ?? '') === $uc4NewUrl
        && empty($uc4AlertFail['found'])
        && empty($uc4OvFail['found'])
        && ($uc4FleetOk['baseUrl'] ?? '') === $uc4NewUrl
        && ($uc4DevOk['baseUrl'] ?? '') === $uc4NewUrl
        && ($uc4PortOk['baseUrl'] ?? '') === $uc4NewUrl
        && str_starts_with((string) ($uc4PortOk['device']['ui_url'] ?? ''), $uc4NewUrl.'/'),
        'url-change-4: direct URL change without bumping host_ver ignores old-server fresh & .stale caches across all views',
        json_encode([
            'hookNull' => array_key_exists('summary', $uc4Hook) && $uc4Hook['summary'] === null,
            'fleetFailUrl' => $uc4FleetFail['baseUrl'] ?? null,
            'fleetFailConn' => $uc4FleetFail['connected'] ?? null,
            'devFailUrl' => $uc4DevFail['baseUrl'] ?? null,
            'devFailFound' => $uc4DevFail['found'] ?? null,
            'alertFound' => $uc4AlertFail['found'] ?? null,
            'ovFound' => $uc4OvFail['found'] ?? null,
            'fleetOkUrl' => $uc4FleetOk['baseUrl'] ?? null,
            'devOkUrl' => $uc4DevOk['baseUrl'] ?? null,
            'portOkUrl' => $uc4PortOk['baseUrl'] ?? null,
            'portUiUrl' => $uc4PortOk['device']['ui_url'] ?? null,
        ])
    );

    // url-change-5: Blank url falling back to a different .env NAUTOBOT_URL origin guards saved DB read & write tokens.
    $uc5OrigEnvUrl = config('nautobot.url');
    $uc5OrigEnvTok = config('nautobot.token');
    try {
        config(['nautobot.url' => 'https://env-other-origin.example.com', 'nautobot.token' => 'env-other-tok']);
        $setPluginSettings(['write_token_encrypted' => Crypt::encryptString('old-write-uc5')]);
        $uc5OldHash = sha1($nbUrl);
        Cache::put('nautobot.host_ver', 1, 300);
        Cache::put('nautobot.fleet.overview', ['old' => 1, 'baseUrl' => $nbUrl], 300);
        Cache::put('nautobot.version.'.$uc5OldHash, '2.4.0', 300);

        // 5a: Rejected without clear_token — DB url, read token, and write token remain intact.
        $uc5BlockRes = $send('POST', '/plugin/nautobot/settings', ['Content-Type' => 'application/json'], (string) json_encode([
            'url' => '',
            'token' => '',
            'write_token' => '',
            'verify_ssl' => '1',
        ]), $admin);
        $uc5BlockErr = (string) $app->make('session')->driver()->get('nb_err', '');
        $uc5AfterBlock = SettingsStore::all(true);

        // 5b: Allowed with clear_token=1 — DB read & write tokens cleared, effective URL becomes .env origin, caches cleared.
        $uc5ClearRes = $send('POST', '/plugin/nautobot/settings', ['Content-Type' => 'application/json'], (string) json_encode([
            'url' => '',
            'token' => '',
            'write_token' => '',
            'clear_token' => '1',
            'verify_ssl' => '1',
        ]), $admin);
        $uc5ClearOk = (string) $app->make('session')->driver()->get('nb_ok', '');
        $uc5AfterClear = SettingsStore::all(true);
        $uc5HvAfter = (int) Cache::get('nautobot.host_ver', 1);
        $uc5CachesCleared = Cache::get('nautobot.fleet.overview') === null && Cache::get('nautobot.version.'.$uc5OldHash) === null;
    } finally {
        config(['nautobot.url' => $uc5OrigEnvUrl, 'nautobot.token' => $uc5OrigEnvTok]);
        Cache::put('nautobot.host_ver', 1, 300);
        $setPluginSettings();
    }
    $check(
        $uc5BlockRes->getStatusCode() === 302
        && str_contains($uc5BlockErr, 'Settings were not saved.')
        && ($uc5AfterBlock['url'] ?? '') === $nbUrl
        && ($uc5AfterBlock['has_db_token'] ?? false) === true
        && ($uc5AfterBlock['has_db_write_token'] ?? false) === true
        && $uc5ClearRes->getStatusCode() === 302
        && str_contains($uc5ClearOk, 'NAUTOBOT_TOKEN from .env will be sent to the new host')
        && ($uc5AfterClear['url'] ?? '') === 'https://env-other-origin.example.com'
        && ($uc5AfterClear['has_db_token'] ?? true) === false
        && ($uc5AfterClear['has_db_write_token'] ?? true) === false
        && $uc5HvAfter >= 2
        && $uc5CachesCleared,
        'url-change-5: blank url falling back to a different .env origin guards DB read & write tokens until clear_token=1',
        json_encode([
            'blockUrl' => $uc5AfterBlock['url'] ?? null,
            'blockHasTok' => $uc5AfterBlock['has_db_token'] ?? null,
            'blockHasWrite' => $uc5AfterBlock['has_db_write_token'] ?? null,
            'blockErr' => $uc5BlockErr,
            'clearUrl' => $uc5AfterClear['url'] ?? null,
            'clearHasTok' => $uc5AfterClear['has_db_token'] ?? null,
            'clearHasWrite' => $uc5AfterClear['has_db_write_token'] ?? null,
            'clearOk' => $uc5ClearOk,
            'hv' => $uc5HvAfter,
            'cleared' => $uc5CachesCleared,
        ])
    );

    // url-change-6: Non-empty token / write_token wins when clear_token / clear_write_token is also checked.
    $setPluginSettings();
    SettingsStore::save([
        'url' => $nbUrl,
        'token' => 'keep-new-read-uc6',
        'clear_token' => '1',
        'write_token' => 'keep-new-write-uc6',
        'clear_write_token' => '1',
        'verify_ssl' => '1',
    ]);
    $uc6After = SettingsStore::all(true);
    $setPluginSettings();
    $check(
        ($uc6After['has_db_token'] ?? false) === true
        && ($uc6After['token'] ?? '') === 'keep-new-read-uc6'
        && ($uc6After['has_db_write_token'] ?? false) === true
        && ($uc6After['write_token'] ?? '') === 'keep-new-write-uc6',
        'url-change-6: non-empty new token and write_token take precedence over clear_token and clear_write_token',
        json_encode(['hasTok' => $uc6After['has_db_token'] ?? null, 'hasWrite' => $uc6After['has_db_write_token'] ?? null])
    );

    // url-change-7: Non-success forPort() results stamp baseUrl and are bypassed on URL change without bumping host_ver.
    $uc7OldUrl = 'https://old-port-err.example.com';
    $uc7NewUrl = 'https://new-port-ok.example.com';
    $setPluginSettings(['url' => $uc7OldUrl, 'cache_ttl' => 120]);
    Cache::put('nautobot.host_ver', 1, 300);
    Cache::forget('nautobot.circuit_breaker');
    $uc7OldClient = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient($uc7OldUrl, 'tok', true, 5, 2);
    $uc7OldSvc = new \LibreNMS\Plugins\Nautobot\Services\NautobotDataService($uc7OldClient, new \LibreNMS\Plugins\Nautobot\Services\DeviceMatcher($uc7OldClient));
    // 7a: device not found
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(fn () => Http::response(['count' => 0, 'next' => null, 'results' => []], 200));
    $uc7NotFoundDev = $uc7OldSvc->forPort($d1, $pr3PortObj, true);
    $uc7PortKey = 'nautobot.port.'.$d1->device_id.'.h1.v'.max(1, (int) Cache::get('nautobot.port_ver.'.$d1->device_id, 1)).'.'.$pr3PortObj->port_id;
    $uc7CachedDev = Cache::get($uc7PortKey);
    // 7b: interface not found
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (ClientRequest $req) use ($d1Uuid) {
        $p = (string) parse_url($req->url(), PHP_URL_PATH);
        if ($p === '/api/dcim/devices/') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => $d1Uuid, 'name' => 'sw-alpha', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch']]]], 200);
        }

        return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
    });
    $uc7NotFoundIf = $uc7OldSvc->forPort($d1, $pr3PortObj, true);
    $uc7CachedIf = Cache::get($uc7PortKey);
    // 7c: new server client without bumping host_ver ignores cached interface-not-found result.
    $uc7NewClient = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient($uc7NewUrl, 'tok', true, 5, 2);
    $uc7NewSvc = new \LibreNMS\Plugins\Nautobot\Services\NautobotDataService($uc7NewClient, new \LibreNMS\Plugins\Nautobot\Services\DeviceMatcher($uc7NewClient));
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (ClientRequest $req) use ($d1Uuid, $pr3PortObj) {
        $p = (string) parse_url($req->url(), PHP_URL_PATH);
        if ($p === '/api/dcim/devices/') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => $d1Uuid, 'name' => 'sw-alpha', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch']]]], 200);
        }
        if ($p === '/api/dcim/interfaces/') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => 'if-uc7', 'name' => (string) ($pr3PortObj->ifName ?? '1/1/1'), 'type' => ['value' => '1000base-t', 'label' => '1GE'], 'enabled' => true]]], 200);
        }

        return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
    });
    $uc7NewOk = $uc7NewSvc->forPort($d1, $pr3PortObj, false);
    $setPluginSettings();
    $check(
        ($uc7NotFoundDev['baseUrl'] ?? '') === $uc7OldUrl
        && ($uc7CachedDev['baseUrl'] ?? '') === $uc7OldUrl
        && ($uc7NotFoundIf['baseUrl'] ?? '') === $uc7OldUrl
        && ($uc7CachedIf['baseUrl'] ?? '') === $uc7OldUrl
        && ($uc7NewOk['baseUrl'] ?? '') === $uc7NewUrl
        && ! empty($uc7NewOk['found_interface']),
        'url-change-7: non-success forPort results stamp baseUrl and are bypassed on URL change without bumping host_ver',
        json_encode([
            'devUrl' => $uc7NotFoundDev['baseUrl'] ?? null,
            'cachedDevUrl' => $uc7CachedDev['baseUrl'] ?? null,
            'ifUrl' => $uc7NotFoundIf['baseUrl'] ?? null,
            'cachedIfUrl' => $uc7CachedIf['baseUrl'] ?? null,
            'newUrl' => $uc7NewOk['baseUrl'] ?? null,
            'newFoundIf' => $uc7NewOk['found_interface'] ?? null,
        ])
    );

    // url-change-8: clear_token=1 on origin change reports accurate message when NAUTOBOT_TOKEN is unset in .env.
    $uc8OrigEnvTok = config('nautobot.token');
    try {
        config(['nautobot.token' => '']);
        $setPluginSettings();
        $uc8Res = $send('POST', '/plugin/nautobot/settings', ['Content-Type' => 'application/json'], (string) json_encode([
            'url' => 'https://no-env-tok-host.example.com',
            'token' => '',
            'clear_token' => '1',
            'verify_ssl' => '1',
        ]), $admin);
        $uc8Ok = (string) $app->make('session')->driver()->get('nb_ok', '');
    } finally {
        config(['nautobot.token' => $uc8OrigEnvTok]);
        Cache::put('nautobot.host_ver', 1, 300);
        $setPluginSettings();
    }
    $check(
        $uc8Res->getStatusCode() === 302
        && str_contains($uc8Ok, 'no NAUTOBOT_TOKEN is set in .env')
        && ! str_contains($uc8Ok, 'will be sent'),
        'url-change-8: clear_token=1 on origin change does not claim NAUTOBOT_TOKEN fallback when unset in .env',
        json_encode(['ok' => $uc8Ok])
    );

    // url-change-9: Two-save token bypass guard when .env NAUTOBOT_URL is empty.
    $uc9OrigEnvUrl = config('nautobot.url');
    $uc9OrigEnvTok = config('nautobot.token');
    try {
        config(['nautobot.url' => '', 'nautobot.token' => 'env-tok-uc9']);
        $setPluginSettings(['write_token_encrypted' => Crypt::encryptString('old-write-uc9')]);
        $uc9OldHash = sha1($nbUrl);
        Cache::put('nautobot.host_ver', 1, 300);
        Cache::put('nautobot.fleet.overview', ['old' => 1, 'baseUrl' => $nbUrl], 300);
        Cache::put('nautobot.version.'.$uc9OldHash, '2.4.0', 300);

        // Save 1a: Blanking configured URL with no .env URL and no token/clear_token is rejected.
        $uc9S1BlockRes = $send('POST', '/plugin/nautobot/settings', ['Content-Type' => 'application/json'], (string) json_encode([
            'url' => '',
            'token' => '',
            'write_token' => '',
            'verify_ssl' => '1',
        ]), $admin);
        $uc9S1BlockErr = (string) $app->make('session')->driver()->get('nb_err', '');
        $uc9S1BlockAfter = SettingsStore::all(true);

        // Save 1b: Blanking configured URL WITH clear_token=1 succeeds, clears DB read & write tokens, and clears caches.
        $uc9S1ClearRes = $send('POST', '/plugin/nautobot/settings', ['Content-Type' => 'application/json'], (string) json_encode([
            'url' => '',
            'token' => '',
            'write_token' => '',
            'clear_token' => '1',
            'verify_ssl' => '1',
        ]), $admin);
        $uc9S1ClearOk = (string) $app->make('session')->driver()->get('nb_ok', '');
        $uc9S1ClearAfter = SettingsStore::all(true);
        $uc9S1Hv = (int) Cache::get('nautobot.host_ver', 1);
        $uc9S1CachesCleared = Cache::get('nautobot.fleet.overview') === null && Cache::get('nautobot.version.'.$uc9OldHash) === null;

        // Save 2a: From already-blank URL with stale DB read & write tokens, entering https://other-host without token/clear_token is rejected.
        $setPluginSettings(['url' => '', 'write_token_encrypted' => Crypt::encryptString('stale-write-uc9')]);
        $uc9S2BlockRes = $send('POST', '/plugin/nautobot/settings', ['Content-Type' => 'application/json'], (string) json_encode([
            'url' => 'https://other-host.example.com',
            'token' => '',
            'write_token' => '',
            'verify_ssl' => '1',
        ]), $admin);
        $uc9S2BlockErr = (string) $app->make('session')->driver()->get('nb_err', '');
        $uc9S2BlockAfter = SettingsStore::all(true);

        // Save 2b: Same blank-URL state WITH clear_token=1 saves URL and clears both stale DB read & write tokens.
        $uc9S2ClearRes = $send('POST', '/plugin/nautobot/settings', ['Content-Type' => 'application/json'], (string) json_encode([
            'url' => 'https://other-host.example.com',
            'token' => '',
            'write_token' => '',
            'clear_token' => '1',
            'verify_ssl' => '1',
        ]), $admin);
        $uc9S2ClearAfter = SettingsStore::all(true);

        // Save 2c: Blank-URL state with ONLY stale DB write_token (no DB read token) saves URL and clears stale write_token.
        $uc9Plugin = Plugin::query()->where('plugin_name', 'nautobot')->first();
        $uc9Plugin->settings = [
            'url' => '',
            'write_token_encrypted' => Crypt::encryptString('stale-write-only-uc9'),
        ];
        $uc9Plugin->save();
        SettingsStore::all(true);
        $uc9S2WriteOnlyRes = $send('POST', '/plugin/nautobot/settings', ['Content-Type' => 'application/json'], (string) json_encode([
            'url' => 'https://other-host.example.com',
            'token' => '',
            'write_token' => '',
            'verify_ssl' => '1',
        ]), $admin);
        $uc9S2WriteOnlyAfter = SettingsStore::all(true);

        // Save 2d: True first-time setup (blank URL, no DB tokens, .env token only) succeeds cleanly.
        $uc9Plugin->settings = ['url' => ''];
        $uc9Plugin->save();
        SettingsStore::all(true);
        $uc9FirstRes = $send('POST', '/plugin/nautobot/settings', ['Content-Type' => 'application/json'], (string) json_encode([
            'url' => 'https://first-time-host.example.com',
            'token' => '',
            'write_token' => '',
            'verify_ssl' => '1',
        ]), $admin);
        $uc9FirstAfter = SettingsStore::all(true);
    } finally {
        config(['nautobot.url' => $uc9OrigEnvUrl, 'nautobot.token' => $uc9OrigEnvTok]);
        Cache::put('nautobot.host_ver', 1, 300);
        $setPluginSettings();
    }
    $check(
        $uc9S1BlockRes->getStatusCode() === 302
        && str_contains($uc9S1BlockErr, 'Settings were not saved.')
        && ! str_contains($uc9S1BlockErr, 'new host')
        && ($uc9S1BlockAfter['url'] ?? '') === $nbUrl
        && ($uc9S1BlockAfter['has_db_token'] ?? false) === true
        && ($uc9S1BlockAfter['has_db_write_token'] ?? false) === true
        && $uc9S1ClearRes->getStatusCode() === 302
        && ! str_contains($uc9S1ClearOk, 'new host')
        && ($uc9S1ClearAfter['url'] ?? 'x') === ''
        && ($uc9S1ClearAfter['has_db_token'] ?? true) === false
        && ($uc9S1ClearAfter['has_db_write_token'] ?? true) === false
        && $uc9S1Hv >= 2
        && $uc9S1CachesCleared
        && $uc9S2BlockRes->getStatusCode() === 302
        && str_contains($uc9S2BlockErr, 'Settings were not saved.')
        && ($uc9S2BlockAfter['url'] ?? 'x') === ''
        && ($uc9S2BlockAfter['has_db_token'] ?? false) === true
        && ($uc9S2BlockAfter['has_db_write_token'] ?? false) === true
        && $uc9S2ClearRes->getStatusCode() === 302
        && ($uc9S2ClearAfter['url'] ?? '') === 'https://other-host.example.com'
        && ($uc9S2ClearAfter['has_db_token'] ?? true) === false
        && ($uc9S2ClearAfter['has_db_write_token'] ?? true) === false
        && $uc9S2WriteOnlyRes->getStatusCode() === 302
        && ($uc9S2WriteOnlyAfter['url'] ?? '') === 'https://other-host.example.com'
        && ($uc9S2WriteOnlyAfter['has_db_write_token'] ?? true) === false
        && $uc9FirstRes->getStatusCode() === 302
        && ($uc9FirstAfter['url'] ?? '') === 'https://first-time-host.example.com',
        'url-change-9: empty .env URL blocks two-save token reuse, clears stale DB read/write tokens, avoids new-host copy when blank, and keeps .env-only first-time setup working',
        json_encode([
            's1Block' => ['url' => $uc9S1BlockAfter['url'] ?? null, 'tok' => $uc9S1BlockAfter['has_db_token'] ?? null, 'w' => $uc9S1BlockAfter['has_db_write_token'] ?? null, 'err' => $uc9S1BlockErr],
            's1Clear' => ['url' => $uc9S1ClearAfter['url'] ?? null, 'tok' => $uc9S1ClearAfter['has_db_token'] ?? null, 'w' => $uc9S1ClearAfter['has_db_write_token'] ?? null, 'ok' => $uc9S1ClearOk, 'hv' => $uc9S1Hv, 'clr' => $uc9S1CachesCleared],
            's2Block' => ['url' => $uc9S2BlockAfter['url'] ?? null, 'tok' => $uc9S2BlockAfter['has_db_token'] ?? null, 'w' => $uc9S2BlockAfter['has_db_write_token'] ?? null],
            's2Clear' => ['url' => $uc9S2ClearAfter['url'] ?? null, 'tok' => $uc9S2ClearAfter['has_db_token'] ?? null, 'w' => $uc9S2ClearAfter['has_db_write_token'] ?? null],
            's2WriteOnly' => ['url' => $uc9S2WriteOnlyAfter['url'] ?? null, 'w' => $uc9S2WriteOnlyAfter['has_db_write_token'] ?? null],
            'first' => ['url' => $uc9FirstAfter['url'] ?? null],
        ])
    );

    // === Guided "Resolve Device" MVP integration tests ===
    $rdPeerDev = new Device();
    $rdPeerDev->hostname = 'sw-rd-peer.example.com';
    $rdPeerDev->sysName = 'sw-rd-peer';
    $rdPeerDev->os = 'aos';
    $rdPeerDev->serial = 'SN-RD-PEER-1';
    $rdPeerDev->ip = '10.88.77.66';
    $rdPeerDev->status = 1;
    $rdPeerDev->status_reason = '';
    $rdPeerDev->disabled = 0;
    $rdPeerDev->disable_notify = 1;
    $rdPeerDev->save();
    $pr1CreatedDeviceIds[] = (int) $rdPeerDev->device_id;

    $rdPortLocal = new Port();
    $rdPortLocal->device_id = $d1->device_id;
    $rdPortLocal->ifName = '9/1/1';
    $rdPortLocal->ifDescr = '9/1/1';
    $rdPortLocal->ifIndex = 901;
    $rdPortLocal->save();

    $rdPortPeer = new Port();
    $rdPortPeer->device_id = $rdPeerDev->device_id;
    $rdPortPeer->ifName = '9/1/2';
    $rdPortPeer->ifDescr = '9/1/2';
    $rdPortPeer->ifIndex = 902;
    $rdPortPeer->save();

    $rdLink = new Link();
    $rdLink->local_device_id = $d1->device_id;
    $rdLink->local_port_id = $rdPortLocal->port_id;
    $rdLink->remote_device_id = $rdPeerDev->device_id;
    $rdLink->remote_port_id = $rdPortPeer->port_id;
    $rdLink->remote_hostname = 'sw-rd-peer.example.com';
    $rdLink->remote_port = '9/1/2';
    $rdLink->remote_version = '1.0';
    $rdLink->protocol = 'lldp';
    $rdLink->active = 1;
    $rdLink->save();

    $rdCandQueries = 0;
    $rdClient = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient($nbUrl, 'read-tok-123', true, 5, 2);
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (ClientRequest $req) use ($d1, &$rdCandQueries) {
        $url = $req->url();
        if (str_contains($url, '/api/dcim/devices/')) {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
            $name = (string) ($q['name'] ?? '');
            if (isset($q['serial']) || isset($q['q'])) {
                $rdCandQueries++;
            }
            if ($name === $d1->hostname || $name === $d1->sysName) {
                return Http::response(['count' => 1, 'next' => null, 'results' => [[
                    'id' => 'rd-local-uuid', 'name' => 'sw-alpha', 'serial' => 'SN-A1',
                    'status' => ['name' => 'Active'], 'location' => ['id' => 'l1', 'name' => 'HQ'],
                ]]], 200);
            }
            if (($q['serial'] ?? '') === 'SN-RD-PEER-1') {
                return Http::response(['count' => 1, 'next' => null, 'results' => [[
                    'id' => 'rd-cand-uuid-1', 'name' => 'renamed-peer-nb', 'serial' => 'SN-RD-PEER-1',
                    'status' => ['name' => 'Active'], 'location' => ['id' => 'l1', 'name' => 'HQ'],
                    'primary_ip4' => null,
                ]]], 200);
            }
            return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
        }
        if (str_contains($url, '/api/dcim/interfaces/')) {
            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => 'if-rd-local', 'name' => '9/1/1', 'cable' => null]]], 200);
        }
        if (str_contains($url, '/api/ipam/ip-addresses/')) {
            $rdCandQueries++;
            return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
        }
        return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
    });
    $rdSvc = new \LibreNMS\Plugins\Nautobot\Services\NautobotDataService($rdClient, new \LibreNMS\Plugins\Nautobot\Services\DeviceMatcher($rdClient));
    $rdMatchedCtx = $rdSvc->forDevice($d1, true);
    $check(
        ! empty($rdMatchedCtx['found']) && $rdCandQueries === 0,
        'resolve-device-0: matched device makes zero candidate lookup calls',
        json_encode(['found' => $rdMatchedCtx['found'] ?? null, 'candQueries' => $rdCandQueries])
    );
    $rdLldpRes = $rdSvc->createCableFromLldp($d1, '9/1/1', 'sw-rd-peer.example.com', '9/1/2');
    $check(
        $rdLldpRes['ok'] === false
        && ($rdLldpRes['code'] ?? '') === 'remote_not_found'
        && ($rdLldpRes['remote_device_id'] ?? null) === (int) $rdPeerDev->device_id
        && str_contains((string) ($rdLldpRes['remote_device_url'] ?? ''), '/device/device='.$rdPeerDev->device_id.'/tab=nautobot'),
        'resolve-device-1: createCableFromLldp returns remote_not_found with LibreNMS device Nautobot tab URL for real DB peer',
        json_encode($rdLldpRes)
    );

    // Unmatched device candidate search + Blade renders candidates with Bind button for admin, hidden from non-admin.
    $rdCtx = $rdSvc->forDevice($rdPeerDev, true);
    $check(
        empty($rdCtx['found'])
        && count($rdCtx['candidates'] ?? []) === 1
        && ($rdCtx['candidates'][0]['id'] ?? '') === 'rd-cand-uuid-1'
        && ($rdCtx['candidates'][0]['name'] ?? '') === 'renamed-peer-nb',
        'resolve-device-2a: forDevice returns serial candidate match for unmatched LibreNMS device',
        json_encode(['found' => $rdCtx['found'] ?? null, 'candidates' => $rdCtx['candidates'] ?? null])
    );

    $setPluginSettings();
    $rdAdminResp = $send('GET', "/device/{$rdPeerDev->device_id}/nautobot", ['Accept' => 'text/html'], null, $admin);
    $rdGlobalResp = $send('GET', "/device/{$rdPeerDev->device_id}/nautobot", ['Accept' => 'text/html'], null, $globalRead);
    $rdAdminBody = (string) $rdAdminResp->getContent();
    $rdGlobalBody = (string) $rdGlobalResp->getContent();
    $check(
        $rdAdminResp->getStatusCode() === 200
        && str_contains($rdAdminBody, 'Possible existing matches in Nautobot')
        && str_contains($rdAdminBody, 'renamed-peer-nb')
        && str_contains($rdAdminBody, 'data-nb-bind-uuid="rd-cand-uuid-1"')
        && $rdGlobalResp->getStatusCode() === 200
        && str_contains($rdGlobalBody, 'Possible existing matches in Nautobot')
        && ! str_contains($rdGlobalBody, 'data-nb-bind-uuid="rd-cand-uuid-1"'),
        'resolve-device-2b: unmatched Nautobot tab shows candidate matches with admin-only Bind button',
        json_encode(['adminStatus' => $rdAdminResp->getStatusCode(), 'globalStatus' => $rdGlobalResp->getStatusCode()])
    );

    // Clean up resolve-device temporary DB rows.
    DB::table('links')->where('local_device_id', $d1->device_id)->where('remote_device_id', $rdPeerDev->device_id)->delete();
    DB::table('ports')->whereIn('port_id', [$rdPortLocal->port_id, $rdPortPeer->port_id])->delete();

    // -----------------------------------------------------------------
    // LLDP false mismatch fix (buildLldpCableAudit) + updateLldpCable endpoint
    // -----------------------------------------------------------------
    $lmPeer1 = new Device();
    $lmPeer1->hostname = '192.168.4.3';
    $lmPeer1->sysName = '192.168.4.3';
    $lmPeer1->os = 'aos';
    $lmPeer1->serial = 'SN-B1';
    $lmPeer1->hardware = 'OS6860N';
    $lmPeer1->version = '8.10.93.R03';
    $lmPeer1->ip = '192.168.4.3';
    $lmPeer1->status = 1;
    $lmPeer1->status_reason = '';
    $lmPeer1->disabled = 0;
    $lmPeer1->disable_notify = 1;
    $lmPeer1->last_discovered = '2026-12-28 06:00:00';
    $lmPeer1->save();
    $pr1CreatedDeviceIds[] = $lmPeer1->device_id;
    SettingsStore::setDeviceBinding($lmPeer1->device_id, $d2Uuid);

    $lmPortLocal1 = new Port();
    $lmPortLocal1->device_id = $d1->device_id;
    $lmPortLocal1->ifName = '2/1/11';
    $lmPortLocal1->ifDescr = '2/1/11';
    $lmPortLocal1->ifIndex = 911;
    $lmPortLocal1->save();

    $lmPortLocal2 = new Port();
    $lmPortLocal2->device_id = $d1->device_id;
    $lmPortLocal2->ifName = '2/1/13';
    $lmPortLocal2->ifDescr = '2/1/13';
    $lmPortLocal2->ifIndex = 913;
    $lmPortLocal2->save();

    $lmPortPeer1 = new Port();
    $lmPortPeer1->device_id = $lmPeer1->device_id;
    $lmPortPeer1->ifName = '1/1/9';
    $lmPortPeer1->ifDescr = '1/1/9';
    $lmPortPeer1->ifIndex = 909;
    $lmPortPeer1->save();

    $lmPortPeer2 = new Port();
    $lmPortPeer2->device_id = $lmPeer1->device_id;
    $lmPortPeer2->ifName = '1/1/12';
    $lmPortPeer2->ifDescr = '1/1/12';
    $lmPortPeer2->ifIndex = 912;
    $lmPortPeer2->save();

    $lmLink1 = new Link();
    $lmLink1->local_device_id = $d1->device_id;
    $lmLink1->local_port_id = $lmPortLocal1->port_id;
    $lmLink1->remote_device_id = $lmPeer1->device_id;
    $lmLink1->remote_port_id = $lmPortPeer1->port_id;
    $lmLink1->remote_hostname = '192.168.4.3';
    $lmLink1->remote_port = '1/1/9';
    $lmLink1->remote_version = '1.0';
    $lmLink1->protocol = 'lldp';
    $lmLink1->active = 1;
    $lmLink1->save();

    $lmLink2 = new Link();
    $lmLink2->local_device_id = $d1->device_id;
    $lmLink2->local_port_id = $lmPortLocal2->port_id;
    $lmLink2->remote_device_id = $lmPeer1->device_id;
    $lmLink2->remote_port_id = $lmPortPeer2->port_id;
    $lmLink2->remote_hostname = '192.168.4.3';
    $lmLink2->remote_port = '1/1/12';
    $lmLink2->remote_version = '1.0';
    $lmLink2->protocol = 'lldp';
    $lmLink2->active = 1;
    $lmLink2->save();

    $lmHttpHits = 0;
    Http::swap(new \Illuminate\Http\Client\Factory());
    $lmCableUuid = '33333333-3333-4333-8333-333333333333';
    $lmCableMode = 'normal';
    $lmRemoteOcc = false;
    $lmNbVersion = '3.2.11';
    $lmDecoyDevice = null;
    $lmWrites = [];
    $lmPeer2 = $nbDeviceB;
    $lmPeer2IfUuid = '44444444-4444-4444-8444-444444444444';
    $lmLocalIfUuid = '55555555-5555-4555-8555-555555555555';
    Http::fake(function (ClientRequest $req) use (
        &$lmHttpHits, &$lmCableMode, &$lmRemoteOcc, &$lmNbVersion, &$lmDecoyDevice, &$lmWrites,
        $nbDeviceA, $lmPeer2, $d1Uuid, $d2Uuid, $lmCableUuid, $lmLocalIfUuid, $lmPeer2IfUuid, $d2IfUuid
    ) {
        $lmHttpHits++;
        $method = strtoupper($req->method());
        $path = (string) (parse_url($req->url(), PHP_URL_PATH) ?? '');
        parse_str((string) (parse_url($req->url(), PHP_URL_QUERY) ?? ''), $qs);
        if (in_array($method, ['POST', 'PATCH', 'PUT', 'DELETE'], true)) {
            $lmWrites[] = ['method' => $method, 'path' => $path, 'data' => $req->data()];
        }
        if ($path === '/api/status/') {
            return Http::response(['nautobot-version' => $lmNbVersion], 200);
        }
        if (str_contains($path, '/api/dcim/cables-to-cable-terminations/') && $method !== 'GET') {
            return Http::response(['detail' => 'Bogus through-model write rejected by strict mock'], 400);
        }
        if ($path === '/api/dcim/devices/') {
            $name = (string) ($qs['name'] ?? '');
            if ($name === 'sw-alpha' || $name === 'sw-alpha.example.com') {
                return Http::response(['count' => 1, 'next' => null, 'results' => [$nbDeviceA]], 200);
            }
            if ($name === 'sw-beta' || $name === 'sw-beta.example.com') {
                return Http::response(['count' => 1, 'next' => null, 'results' => [$lmPeer2]], 200);
            }
            if ($lmDecoyDevice !== null && $name === (string) ($lmDecoyDevice['name'] ?? '')) {
                return Http::response(['count' => 1, 'next' => null, 'results' => [$lmDecoyDevice]], 200);
            }

            return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
        }
        if ($path === "/api/dcim/devices/{$d1Uuid}/") {
            return Http::response($nbDeviceA, 200);
        }
        if ($path === "/api/dcim/devices/{$d2Uuid}/") {
            return Http::response($lmPeer2, 200);
        }
        if ($path === '/api/dcim/interfaces/') {
            $dev = (string) ($qs['device_id'] ?? $qs['device'] ?? '');
            if ($dev === $d1Uuid) {
                return Http::response(['count' => 1, 'next' => null, 'results' => [[
                    'id' => $lmLocalIfUuid,
                    'name' => '2/1/13',
                    'cable' => ['id' => $lmCableUuid, 'label' => 'CAB-LM-1'],
                    'connected_endpoint' => ['id' => $d2IfUuid, 'name' => '1/1/10', 'device' => ['id' => $d2Uuid, 'name' => 'sw-beta']],
                ]]], 200);
            }
            if ($dev === $d2Uuid) {
                return Http::response(['count' => 1, 'next' => null, 'results' => [[
                    'id' => $lmPeer2IfUuid,
                    'name' => '1/1/12',
                    'cable' => $lmRemoteOcc ? ['id' => 'cab-occ-lm', 'label' => 'OCC-LM'] : null,
                    'connected_endpoint' => $lmRemoteOcc ? ['name' => 'Gi1/0/9', 'device' => ['name' => 'sw-busy']] : null,
                ]]], 200);
            }

            return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
        }
        if ($path === "/api/dcim/interfaces/{$lmLocalIfUuid}/") {
            return Http::response(['id' => $lmLocalIfUuid, 'name' => '2/1/13', 'device' => ['id' => $d1Uuid, 'name' => 'sw-alpha']], 200);
        }
        if ($path === "/api/dcim/interfaces/{$d2IfUuid}/") {
            return Http::response(['id' => $d2IfUuid, 'name' => '1/1/10', 'device' => ['id' => $d2Uuid, 'name' => 'sw-beta']], 200);
        }
        if ($path === '/api/dcim/interfaces/if-bo-2/') {
            return Http::response(['id' => 'if-bo-2', 'name' => '1/1/11', 'device' => ['id' => $d2Uuid, 'name' => 'sw-beta']], 200);
        }
        if ($path === "/api/dcim/cables/{$lmCableUuid}/") {
            if ($method === 'DELETE') {
                return Http::response(null, 204);
            }
            if ($method === 'PATCH') {
                $body = $req->data();
                $terms = $body['terminations'] ?? null;
                if (! is_array($terms) || count($terms) !== 1 || count($body) !== 1) {
                    return Http::response(['detail' => 'Strict 3.2.11 mock rejected non-terminations PATCH payload'], 400);
                }
                $slotKey = array_key_first($terms);
                $val = $terms[$slotKey] ?? null;
                if (! is_string($slotKey) || preg_match('/^[ab]\d+$/', $slotKey) !== 1 || ! is_array($val)
                    || ($val['object_type'] ?? '') !== 'dcim.interface' || empty($val['id']) || isset($val['object_id'])) {
                    return Http::response(['detail' => 'Strict 3.2.11 mock rejected invalid termination key/object'], 400);
                }

                return Http::response(['id' => $lmCableUuid], 200);
            }
            $mkIntIf = static fn (string $id, string $name, string $devId): array => [
                'id' => $id,
                'object_type' => 'dcim.interface',
                'name' => $name,
                'display' => $name,
                'device' => ['id' => $devId, 'object_type' => 'dcim.device', 'url' => "https://nautobot.example.test/api/dcim/devices/{$devId}/"],
                'cable' => ['id' => $lmCableUuid, 'object_type' => 'dcim.cable', 'url' => "https://nautobot.example.test/api/dcim/cables/{$lmCableUuid}/"],
                'generic_foreign_key' => true,
            ];
            if ($lmCableMode === 'breakout' || $lmCableMode === 'breakout_b1') {
                $aIf = $lmCableMode === 'breakout_b1'
                    ? $mkIntIf($d2IfUuid, '1/1/10', $d2Uuid)
                    : $mkIntIf($lmLocalIfUuid, '2/1/13', $d1Uuid);
                $b1If = $lmCableMode === 'breakout_b1'
                    ? $mkIntIf($lmLocalIfUuid, '2/1/13', $d1Uuid)
                    : $mkIntIf($d2IfUuid, '1/1/10', $d2Uuid);

                return Http::response([
                    'id' => $lmCableUuid,
                    'label' => '',
                    'cable_type' => ['id' => 'ct-custom', 'name' => 'Custom-Unlabelled', 'a_connectors' => 1, 'b_connectors' => 4, 'total_lanes' => 4],
                    'status' => ['name' => 'Connected'],
                    'terminations' => [
                        'a1' => $aIf,
                        'b1' => $b1If,
                        'b2' => $mkIntIf('if-bo-2', '1/1/11', $d2Uuid),
                        'b3' => null,
                        'b4' => null,
                    ],
                ], 200);
            }
            if ($lmCableMode === 'side_b_local') {
                return Http::response([
                    'id' => $lmCableUuid,
                    'label' => 'CAB-LM-SIDEB',
                    'type' => 'smf-os2',
                    'color' => 'ffff00',
                    'length' => 10,
                    'length_unit' => 'm',
                    'status' => ['name' => 'Connected'],
                    'cable_type' => ['id' => 'ct-1to1', 'name' => 'SMF OS2', 'a_connectors' => 1, 'b_connectors' => 1, 'total_lanes' => 4],
                    'terminations' => [
                        'a1' => $mkIntIf($d2IfUuid, '1/1/10', $d2Uuid),
                        'b1' => $mkIntIf($lmLocalIfUuid, '2/1/13', $d1Uuid),
                    ],
                ], 200);
            }

            return Http::response([
                'id' => $lmCableUuid,
                'label' => 'CAB-LM-1',
                'type' => 'smf-os2',
                'color' => 'ffff00',
                'length' => 10,
                'length_unit' => 'm',
                'status' => ['name' => 'Connected'],
                'cable_type' => ['id' => 'ct-1to1', 'name' => 'SMF OS2', 'a_connectors' => 1, 'b_connectors' => 1, 'total_lanes' => 4],
                'terminations' => [
                    'a1' => $mkIntIf($lmLocalIfUuid, '2/1/13', $d1Uuid),
                    'b1' => $mkIntIf($d2IfUuid, '1/1/10', $d2Uuid),
                ],
            ], 200);
        }

        return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
    });

    $setPluginSettings(['enable_write_actions' => true, 'write_cables' => true, 'enable_cables' => true]);
    SettingsStore::setDeviceBinding($lmPeer1->device_id, $d2Uuid);
    $lmSvc = app(\LibreNMS\Plugins\Nautobot\Services\NautobotDataService::class);
    $lmHttpHits = 0;
    $lmAudit = $lmSvc->buildLldpCableAudit($d1, [
        ['name' => '2/1/11', 'remote' => 'sw-beta : 1/1/9', 'remote_device_id' => $d2Uuid, 'cable_id' => 'cab-ok-211'],
        ['name' => '2/1/13', 'remote' => 'sw-beta : 1/1/10', 'remote_device_id' => $d2Uuid, 'cable_id' => $lmCableUuid],
    ]);
    $check(
        $lmAudit['matched'] === 1
        && ($lmAudit['matched_via_alias'] ?? 0) === 1
        && count($lmAudit['mismatches']) === 1
        && ($lmAudit['mismatches'][0]['local_port'] ?? '') === '2/1/13'
        && ($lmAudit['mismatches'][0]['cable_id'] ?? '') === $lmCableUuid
        && $lmHttpHits === 0,
        'lldp-alias-audit: buildLldpCableAudit matches pinned IP peer with zero HTTP calls and flags port mismatch',
        json_encode(['audit' => $lmAudit, 'httpHits' => $lmHttpHits])
    );

    // 1. Happy path PATCH update via HTTP endpoint + WriteAuditStore entry.
    $lmWrites = [];
    $rUpdOk = $send('POST', "/device/{$d1->device_id}/nautobot/lldp-cable/update", ['Content-Type' => 'application/json', 'Accept' => 'application/json'], json_encode([
        'local_interface' => '2/1/13',
        'cable_id' => $lmCableUuid,
        'remote_device' => '192.168.4.3',
        'remote_port' => '1/1/12',
        'protocol' => 'LLDP',
    ]), $admin);
    $updOkBody = json_decode((string) $rUpdOk->getContent(), true) ?: [];
    $lmPatches = array_values(array_filter($lmWrites, static fn (array $w): bool => $w['method'] === 'PATCH' && $w['path'] === "/api/dcim/cables/{$lmCableUuid}/"));
    $lmDels = array_values(array_filter($lmWrites, static fn (array $w): bool => $w['method'] === 'DELETE'));
    $lmAuditEntries = \LibreNMS\Plugins\Nautobot\Services\WriteAuditStore::recentForDevice((int) $d1->device_id, 20);
    $lmAuditMatches = array_values(array_filter($lmAuditEntries, static fn (array $e): bool => ($e['action'] ?? '') === 'update_lldp_cable'));
    $lmAuditEntry = $lmAuditMatches[0] ?? null;
    $check(
        $rUpdOk->getStatusCode() === 200
        && ! empty($updOkBody['ok'])
        && count($lmPatches) === 1
        && count($lmDels) === 0
        && $lmAuditEntry !== null
        && ($lmAuditEntry['before']['remote_port'] ?? '') === '1/1/10'
        && ($lmAuditEntry['after']['remote_port'] ?? '') === '1/1/12'
        && ($lmAuditEntry['before']['label'] ?? '') === 'CAB-LM-1'
        && ($lmAuditEntry['after']['label'] ?? '') === 'CAB-LM-1',
        'lldp-update-endpoint: happy path PATCHes cable in place, zero DELETE, records before/after audit log',
        "status={$rUpdOk->getStatusCode()} patches=".count($lmPatches).' dels='.count($lmDels).' audit='.json_encode($lmAuditEntry).' body='.$rUpdOk->getContent()
    );

    // 2. Occupied target remote interface -> HTTP 409, zero writes!
    $lmRemoteOcc = true;
    $lmWrites = [];
    $rUpdOcc = $send('POST', "/device/{$d1->device_id}/nautobot/lldp-cable/update", ['Content-Type' => 'application/json', 'Accept' => 'application/json'], json_encode([
        'local_interface' => '2/1/13',
        'cable_id' => $lmCableUuid,
        'remote_device' => '192.168.4.3',
        'remote_port' => '1/1/12',
    ]), $admin);
    $lmRemoteOcc = false;
    $check(
        $rUpdOcc->getStatusCode() === 409
        && str_contains((string) $rUpdOcc->getContent(), 'OCC-LM')
        && count($lmWrites) === 0,
        'lldp-update-endpoint: occupied target interface returns 409 with zero writes',
        "status={$rUpdOcc->getStatusCode()} writes=".count($lmWrites).' body='.$rUpdOcc->getContent()
    );

    // 3. Real Nautobot 3.2.11 flat breakout cable (both A1-local and B1-local) -> HTTP 422, zero writes!
    $lmCableMode = 'breakout';
    $lmWrites = [];
    $rUpdBo = $send('POST', "/device/{$d1->device_id}/nautobot/lldp-cable/update", ['Content-Type' => 'application/json', 'Accept' => 'application/json'], json_encode([
        'local_interface' => '2/1/13',
        'cable_id' => $lmCableUuid,
        'remote_device' => '192.168.4.3',
        'remote_port' => '1/1/12',
    ]), $admin);
    $lmCableMode = 'breakout_b1';
    $rUpdBoB = $send('POST', "/device/{$d1->device_id}/nautobot/lldp-cable/update", ['Content-Type' => 'application/json', 'Accept' => 'application/json'], json_encode([
        'local_interface' => '2/1/13',
        'cable_id' => $lmCableUuid,
        'remote_device' => '192.168.4.3',
        'remote_port' => '1/1/12',
    ]), $admin);
    $lmCableMode = 'normal';
    $check(
        $rUpdBo->getStatusCode() === 422
        && str_contains(strtolower((string) $rUpdBo->getContent()), 'breakout')
        && $rUpdBoB->getStatusCode() === 422
        && str_contains(strtolower((string) $rUpdBoB->getContent()), 'breakout')
        && count($lmWrites) === 0,
        'lldp-update-endpoint: 3.2.11 flat breakout cable (A1 and B1) is refused with zero writes',
        "a1={$rUpdBo->getStatusCode()} b1={$rUpdBoB->getStatusCode()} writes=".count($lmWrites).' body='.$rUpdBo->getContent()
    );

    // 4. Non-writer -> 403; write_cables=false -> 403!
    $lmWrites = [];
    $rUpdRead = $send('POST', "/device/{$d1->device_id}/nautobot/lldp-cable/update", ['Content-Type' => 'application/json', 'Accept' => 'application/json'], json_encode([
        'local_interface' => '2/1/13',
        'cable_id' => $lmCableUuid,
        'remote_device' => '192.168.4.3',
        'remote_port' => '1/1/12',
    ]), $globalRead);
    $setPluginSettings(['enable_write_actions' => true, 'write_cables' => false, 'enable_cables' => true]);
    $rUpdOff = $send('POST', "/device/{$d1->device_id}/nautobot/lldp-cable/update", ['Content-Type' => 'application/json', 'Accept' => 'application/json'], json_encode([
        'local_interface' => '2/1/13',
        'cable_id' => $lmCableUuid,
        'remote_device' => '192.168.4.3',
        'remote_port' => '1/1/12',
    ]), $admin);
    $setPluginSettings(['enable_write_actions' => true, 'write_cables' => true, 'enable_cables' => true]);
    SettingsStore::setDeviceBinding($lmPeer1->device_id, $d2Uuid);
    $check(
        $rUpdRead->getStatusCode() === 403
        && $rUpdOff->getStatusCode() === 403
        && count($lmWrites) === 0,
        'lldp-update-endpoint: non-writer and write_cables=false both return 403 with zero writes',
        "read={$rUpdRead->getStatusCode()} off={$rUpdOff->getStatusCode()} writes=".count($lmWrites)
    );

    // 5. Unmatched peer in LibreNMS -> 422 with remote_not_found + remote_device_url!
    SettingsStore::clearDeviceBinding($lmPeer1->device_id);
    $lmWrites = [];
    $rUpdNf = $send('POST', "/device/{$d1->device_id}/nautobot/lldp-cable/update", ['Content-Type' => 'application/json', 'Accept' => 'application/json'], json_encode([
        'local_interface' => '2/1/13',
        'cable_id' => $lmCableUuid,
        'remote_device' => '192.168.4.3',
        'remote_port' => '1/1/12',
    ]), $admin);
    $updNfBody = json_decode((string) $rUpdNf->getContent(), true) ?: [];
    $check(
        $rUpdNf->getStatusCode() === 422
        && ($updNfBody['code'] ?? '') === 'remote_not_found'
        && ($updNfBody['remote_device_id'] ?? 0) === (int) $lmPeer1->device_id
        && str_contains((string) ($updNfBody['remote_device_url'] ?? ''), "/device/device={$lmPeer1->device_id}/tab=nautobot")
        && count($lmWrites) === 0,
        'lldp-update-endpoint: unmatched peer returns structured remote_not_found with Resolve device link',
        "status={$rUpdNf->getStatusCode()} body=".$rUpdNf->getContent()
    );

    // 6. Ambiguous IP (two LibreNMS devices share 192.168.4.3, remote_device_id=0) stays Mismatched!
    $lmPeerDup = new Device();
    $lmPeerDup->hostname = 'dup-192-168-4-3.example.com';
    $lmPeerDup->sysName = 'dup-peer';
    $lmPeerDup->os = 'aos';
    $lmPeerDup->serial = 'SN-DUP-LM';
    $lmPeerDup->hardware = 'OS6860N';
    $lmPeerDup->version = '8.10.93.R03';
    $lmPeerDup->ip = '192.168.4.3';
    $lmPeerDup->status = 1;
    $lmPeerDup->status_reason = '';
    $lmPeerDup->disabled = 0;
    $lmPeerDup->disable_notify = 1;
    $lmPeerDup->last_discovered = '2026-12-28 06:00:00';
    $lmPeerDup->save();
    $pr1CreatedDeviceIds[] = $lmPeerDup->device_id;
    SettingsStore::setDeviceBinding($lmPeer1->device_id, $d2Uuid);
    DB::table('links')->where('local_device_id', $d1->device_id)->where('local_port_id', $lmPortLocal1->port_id)->update(['remote_device_id' => 0]);
    $lmAuditAmb = $lmSvc->buildLldpCableAudit($d1, [
        ['name' => '2/1/11', 'remote' => 'sw-beta : 1/1/9', 'remote_device_id' => $d2Uuid, 'cable_id' => 'cab-ok-211'],
    ]);
    $check(
        $lmAuditAmb['matched'] === 0
        && count($lmAuditAmb['mismatches']) === 1
        && ($lmAuditAmb['mismatches'][0]['local_port'] ?? '') === '2/1/11',
        'lldp-alias-audit: ambiguous IP with remote_device_id=0 stays Mismatched (fails closed)',
        json_encode($lmAuditAmb)
    );

    // 7. HTML rendering: Update in Nautobot button shown to writer, hidden from non-writer.
    $lmSvc->forgetDeviceCache((int) $d1->device_id);
    $lmHtmlAdmin = $send('GET', "/device/{$d1->device_id}/nautobot", ['Accept' => 'text/html'], null, $admin);
    $lmHtmlRead = $send('GET', "/device/{$d1->device_id}/nautobot", ['Accept' => 'text/html'], null, $globalRead);
    $lmAdminBody = (string) $lmHtmlAdmin->getContent();
    $lmReadBody = (string) $lmHtmlRead->getContent();
    $lmBtnAdmin = (bool) preg_match('/<button\b[^>]*\bdata-nb-lldp-update\b[^>]*\bdata-nb-cable-id="'.preg_quote($lmCableUuid, '/').'"[^>]*>/is', $lmAdminBody);
    $lmBtnRead = (bool) preg_match('/<button\b[^>]*\bdata-nb-lldp-update\b[^>]*>/is', $lmReadBody);
    $check(
        $lmHtmlAdmin->getStatusCode() === 200
        && $lmBtnAdmin
        && $lmHtmlRead->getStatusCode() === 200
        && ! $lmBtnRead,
        'lldp-update-ui: mismatched links render Update in Nautobot button only for cable writers',
        json_encode([
            'adminStatus' => $lmHtmlAdmin->getStatusCode(),
            'readStatus' => $lmHtmlRead->getStatusCode(),
            'adminBtn' => $lmBtnAdmin,
            'readBtn' => $lmBtnRead,
        ])
    );

    // 8. Pinned HOSTNAME peer with a same-named decoy device in Nautobot MUST resolve to pinned UUID ($d2Uuid), never decoy!
    $lmDecoyUuid = '66666666-6666-4666-8666-666666666666';
    $lmDecoyDevice = [
        'id' => $lmDecoyUuid,
        'name' => 'sw-pinned-peer',
        'status' => ['name' => 'Active'],
        'serial' => 'SN-DECOY',
    ];
    DB::table('devices')->where('device_id', $lmPeer1->device_id)->update(['hostname' => 'sw-pinned-peer', 'sysName' => 'sw-pinned-peer']);
    DB::table('links')->where('local_device_id', $d1->device_id)->where('local_port_id', $lmPortLocal2->port_id)->update(['remote_hostname' => 'sw-pinned-peer']);
    SettingsStore::setDeviceBinding($lmPeer1->device_id, $d2Uuid);
    $lmWrites = [];
    $rUpdPinHost = $send('POST', "/device/{$d1->device_id}/nautobot/lldp-cable/update", ['Content-Type' => 'application/json', 'Accept' => 'application/json'], json_encode([
        'local_interface' => '2/1/13',
        'cable_id' => $lmCableUuid,
        'remote_device' => 'sw-pinned-peer',
        'remote_port' => '1/1/12',
    ]), $admin);
    $pinHostBody = json_decode((string) $rUpdPinHost->getContent(), true) ?: [];
    $check(
        $rUpdPinHost->getStatusCode() === 200
        && ($pinHostBody['after']['remote_device_id'] ?? '') === $d2Uuid
        && ($pinHostBody['after']['remote_device_id'] ?? '') !== $lmDecoyUuid
        && count($lmWrites) === 1
        && ($lmWrites[0]['data'] ?? null) === ['terminations' => ['b1' => ['object_type' => 'dcim.interface', 'id' => $lmPeer2IfUuid]]],
        'lldp-update-pinned-hostname: pinned hostname peer ignores same-named decoy and patches pinned UUID interface',
        "status={$rUpdPinHost->getStatusCode()} body=".$rUpdPinHost->getContent().' writes='.json_encode($lmWrites)
    );
    $lmDecoyDevice = null;

    // 9. Nautobot < 3.2 (3.1.8) refuses updates with unsupported_version and hides the button!
    $lmNbVersion = '3.1.8';
    Cache::forget('nautobot.version.'.sha1($nbUrl));
    $lmSvc->forgetDeviceCache((int) $d1->device_id);
    $lmWrites = [];
    $rUpdOld = $send('POST', "/device/{$d1->device_id}/nautobot/lldp-cable/update", ['Content-Type' => 'application/json', 'Accept' => 'application/json'], json_encode([
        'local_interface' => '2/1/13',
        'cable_id' => $lmCableUuid,
        'remote_device' => 'sw-pinned-peer',
        'remote_port' => '1/1/12',
    ]), $admin);
    $oldBody = json_decode((string) $rUpdOld->getContent(), true) ?: [];
    $lmHtmlOld = $send('GET', "/device/{$d1->device_id}/nautobot", ['Accept' => 'text/html'], null, $admin);
    $lmBtnOld = (bool) preg_match('/<button\b[^>]*\bdata-nb-lldp-update\b[^>]*>/is', (string) $lmHtmlOld->getContent());
    $check(
        $rUpdOld->getStatusCode() === 422
        && ! empty($oldBody['unsupported_version'])
        && count($lmWrites) === 0
        && $lmHtmlOld->getStatusCode() === 200
        && ! $lmBtnOld,
        'lldp-update-version-gate: Nautobot 3.1.8 refuses updates before writing and hides the button',
        "status={$rUpdOld->getStatusCode()} btnOld=".($lmBtnOld ? 'true' : 'false').' body='.$rUpdOld->getContent()
    );
    $lmNbVersion = '3.2.11';
    Cache::forget('nautobot.version.'.sha1($nbUrl));

    // 10. Real 3.2.11 depth=1 1:1 cable: local on B1 updates a1, fetchCableDetail succeeds, and DELETE ownership succeeds.
    $lmCableMode = 'side_b_local';
    $lmWrites = [];
    $rUpdB1 = $send('POST', "/device/{$d1->device_id}/nautobot/lldp-cable/update", ['Content-Type' => 'application/json', 'Accept' => 'application/json'], json_encode([
        'local_interface' => '2/1/13',
        'cable_id' => $lmCableUuid,
        'remote_device' => 'sw-pinned-peer',
        'remote_port' => '1/1/12',
    ]), $admin);
    $lmCableMode = 'normal';
    $rCabShow = $send('GET', "/device/{$d1->device_id}/nautobot/cable/{$lmCableUuid}", ['Accept' => 'application/json'], null, $admin);
    $cabShowBody = json_decode((string) $rCabShow->getContent(), true) ?: [];
    $rCabDel = $send('DELETE', "/device/{$d1->device_id}/nautobot/cable/{$lmCableUuid}", ['Accept' => 'application/json'], null, $admin);
    $lmDels10 = array_values(array_filter($lmWrites, static fn (array $w): bool => $w['method'] === 'DELETE' && $w['path'] === "/api/dcim/cables/{$lmCableUuid}/"));
    $check(
        $rUpdB1->getStatusCode() === 200
        && ($lmWrites[0]['data'] ?? null) === ['terminations' => ['a1' => ['object_type' => 'dcim.interface', 'id' => $lmPeer2IfUuid]]]
        && $rCabShow->getStatusCode() === 200
        && ! empty($cabShowBody['ok'])
        && ($cabShowBody['cable']['is_breakout'] ?? true) === false
        && ($cabShowBody['cable']['side_a']['device'] ?? '') === 'sw-alpha'
        && ($cabShowBody['cable']['side_b'][0]['device'] ?? '') === 'sw-beta'
        && $rCabDel->getStatusCode() === 200
        && count($lmDels10) === 1,
        'lldp-3211-depth1-cable-ops: B1-local update, fetchCableDetail, and DELETE ownership all work on real 3.2.11 depth=1 shape',
        json_encode(['updB1' => $rUpdB1->getStatusCode(), 'show' => $rCabShow->getStatusCode(), 'showBody' => $cabShowBody, 'del' => $rCabDel->getStatusCode(), 'writes' => $lmWrites])
    );

    // Clean up temporary LLDP mismatch rows.
    SettingsStore::clearDeviceBinding($lmPeer1->device_id);
    DB::table('links')->where('local_device_id', $d1->device_id)->whereIn('local_port_id', [$lmPortLocal1->port_id, $lmPortLocal2->port_id])->delete();
    DB::table('ports')->whereIn('port_id', [$lmPortLocal1->port_id, $lmPortLocal2->port_id, $lmPortPeer1->port_id, $lmPortPeer2->port_id])->delete();

    echo "\n=== PR 4: Port check (#nb-ports) ===\n";

    // pr4b-route-auth + stale fallback + CSV export.
    $setPluginSettings(['cache_ttl' => 60]);
    $pcMode = 'ok';
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (ClientRequest $req) use (&$pcMode, $d1Uuid) {
        if ($pcMode === 'down') {
            return Http::response(['detail' => 'boom'], 500);
        }
        $p = (string) parse_url($req->url(), PHP_URL_PATH);
        if ($p === '/api/dcim/devices/') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => $d1Uuid, 'name' => 'sw-alpha', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch']]]], 200);
        }
        if ($p === '/api/dcim/interfaces/') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => 'if-pc-1', 'name' => '1/1/1', 'description' => '=CMD()', 'mtu' => 1500, 'enabled' => true]]], 200);
        }

        return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
    });
    $pcPrevAlias = (string) (DB::table('ports')->where('port_id', $p1->port_id)->value('ifAlias') ?? '');
    DB::table('ports')->where('port_id', $p1->port_id)->update(['ifAlias' => 'live-desc']);
    $pcUnauthRes = $send('GET', "/device/{$d2->device_id}/nautobot/port-check", ['Accept' => 'application/json'], null, $restricted);
    $pcOkRes = $send('GET', "/device/{$d1->device_id}/nautobot/port-check?refresh=1", ['Accept' => 'application/json'], null, $admin);
    $pcOkJson = json_decode((string) $pcOkRes->getContent(), true) ?: [];
    $pcCsvRes = $send('GET', "/device/{$d1->device_id}/nautobot/port-check?format=csv&include_matching=1", [], null, $admin);
    $pcMode = 'down';
    Cache::forget('nautobot.circuit_breaker');
    $pcStaleRes = $send('GET', "/device/{$d1->device_id}/nautobot/port-check?refresh=1", ['Accept' => 'application/json'], null, $admin);
    $pcStaleJson = json_decode((string) $pcStaleRes->getContent(), true) ?: [];
    $pcTabHtml = $send('GET', "/device/{$d1->device_id}/nautobot", [], null, $admin);
    $pcTabBody = (string) $pcTabHtml->getContent();
    DB::table('ports')->where('port_id', $p1->port_id)->update(['ifAlias' => $pcPrevAlias]);
    $check(
        $pcUnauthRes->getStatusCode() === 403
        && $pcOkRes->getStatusCode() === 200
        && ! empty($pcOkJson['ok'])
        && str_contains((string) $pcCsvRes->headers->get('Content-Type', ''), 'text/csv')
        && str_contains((string) $pcCsvRes->getContent(), "\"'=CMD()\"")
        && ! empty($pcStaleJson['stale'])
        && ! empty($pcStaleJson['ok'])
        && str_contains($pcTabBody, 'id="nb-ports"')
        && str_contains($pcTabBody, 'data-nb-port-check-url=')
        && str_contains($pcTabBody, 'Port check'),
        'pr4b-route-auth-stale-csv: enforces 403 on restricted user, serves JSON/formula-safe CSV, falls back to stale on 500, and embeds lazy #nb-ports tab',
        json_encode(['unauth' => $pcUnauthRes->getStatusCode(), 'ok' => $pcOkRes->getStatusCode(), 'stale' => $pcStaleJson['stale'] ?? null, 'csvHas' => str_contains((string) $pcCsvRes->getContent(), "'=CMD()")])
    );
    Cache::forget('nautobot.circuit_breaker');

    // pr4b-500-ports: Fixed DB query count and timing with 500 physical ports, real VLANs, LAG stack, and LLDP links.
    $pc500Dev = new Device();
    $pc500Dev->hostname = 'sw-pc-500';
    $pc500Dev->sysName = 'sw-pc-500';
    $pc500Dev->status = 1;
    $pc500Dev->status_reason = '';
    $pc500Dev->disabled = 0;
    $pc500Dev->save();
    $pr1CreatedDeviceIds[] = $pc500Dev->device_id;
    $pc500PortRows = [];
    for ($i = 1; $i <= 500; $i++) {
        $slot = intdiv($i - 1, 48) + 1;
        $num = (($i - 1) % 48) + 1;
        $pc500PortRows[] = [
            'device_id' => $pc500Dev->device_id,
            'ifIndex' => $i,
            'ifName' => "1/{$slot}/{$num}",
            'ifDescr' => "1/{$slot}/{$num}",
            'ifType' => 'ethernetCsmacd',
            'ifAdminStatus' => 'up',
            'ifOperStatus' => $i % 10 === 0 ? 'down' : 'up',
            'ifSpeed' => 1_000_000_000,
            'ifMtu' => 1500,
            'ifVlan' => 10,
            'deleted' => 0,
        ];
    }
    // Add one LAG parent port (ifType = ieee8023adLag) for real ports_stack verification.
    $pc500PortRows[] = [
        'device_id' => $pc500Dev->device_id,
        'ifIndex' => 900,
        'ifName' => 'Po10',
        'ifDescr' => 'Po10',
        'ifType' => 'ieee8023adLag',
        'ifAdminStatus' => 'up',
        'ifOperStatus' => 'up',
        'ifSpeed' => 2_000_000_000,
        'ifMtu' => 1500,
        'ifVlan' => 10,
        'deleted' => 0,
    ];
    foreach (array_chunk($pc500PortRows, 100) as $chunk) {
        DB::table('ports')->insert($chunk);
    }
    $pc500First2 = DB::table('ports')->where('device_id', $pc500Dev->device_id)->whereIn('ifIndex', [1, 2])->orderBy('ifIndex')->get(['port_id', 'ifIndex'])->all();
    $pc500LagPort = DB::table('ports')->where('device_id', $pc500Dev->device_id)->where('ifIndex', 900)->first(['port_id', 'ifIndex']);
    $pc500P1Id = (int) $pc500First2[0]->port_id;
    $pc500P2Id = (int) $pc500First2[1]->port_id;
    $pc500LagId = (int) $pc500LagPort->port_id;
    // Real ports_vlans rows (untagged=0 tagged 40 on port 1, untagged=1 native 10 on port 2).
    DB::table('ports_vlans')->insert([
        ['device_id' => $pc500Dev->device_id, 'port_id' => $pc500P1Id, 'vlan' => 40, 'baseport' => 0, 'priority' => 0, 'state' => '', 'cost' => 0, 'untagged' => 0],
        ['device_id' => $pc500Dev->device_id, 'port_id' => $pc500P2Id, 'vlan' => 10, 'baseport' => 0, 'priority' => 0, 'state' => '', 'cost' => 0, 'untagged' => 1],
    ]);
    // Real ports_stack rows: standard (low=LAG, high=member) on port 1 + 26.9.0 fallback (high=LAG, low=member) on port 2.
    DB::table('ports_stack')->insert([
        ['device_id' => $pc500Dev->device_id, 'low_port_id' => $pc500LagId, 'low_ifIndex' => 900, 'high_port_id' => $pc500P1Id, 'high_ifIndex' => 1, 'ifStackStatus' => 'active'],
        ['device_id' => $pc500Dev->device_id, 'low_port_id' => $pc500P2Id, 'low_ifIndex' => 2, 'high_port_id' => $pc500LagId, 'high_ifIndex' => 900, 'ifStackStatus' => 'active'],
    ]);
    // Real LLDP link on port 1 pointing to d1 (sw-alpha) whose Nautobot peer device has depth=1 (id only, NO name).
    $pc500Lnk = new Link();
    $pc500Lnk->local_device_id = $pc500Dev->device_id;
    $pc500Lnk->local_port_id = $pc500P1Id;
    $pc500Lnk->remote_device_id = $d1->device_id;
    $pc500Lnk->remote_hostname = 'sw-alpha';
    $pc500Lnk->remote_port = '1/1/1';
    $pc500Lnk->remote_version = '1.0';
    $pc500Lnk->protocol = 'lldp';
    $pc500Lnk->active = 1;
    $pc500Lnk->save();

    $pc500NbIfs = [];
    for ($i = 1; $i <= 500; $i++) {
        $slot = intdiv($i - 1, 48) + 1;
        $num = (($i - 1) % 48) + 1;
        $row = [
            'id' => 'nb500-'.$i,
            'name' => "1/{$slot}/{$num}",
            'enabled' => true,
            'mtu' => $i <= 3 ? 9000 : 1500,
            'speed' => 1_000_000,
            'untagged_vlan' => ['vid' => 10],
        ];
        if ($i === 1) {
            $row['lag'] = ['name' => 'Po10'];
            $row['tagged_vlans'] = [['vid' => 40]];
            // depth=1 shape: peer device has ONLY id (no name!)
            $row['connected_endpoint'] = ['id' => 'ep-1', 'name' => '1/1/1', 'device' => ['id' => $d1Uuid, 'object_type' => 'dcim.device']];
        } elseif ($i === 2) {
            $row['lag'] = ['name' => 'Po10'];
        }
        $pc500NbIfs[] = $row;
    }
    $pc500NbIfs[] = ['id' => 'nb500-po10', 'name' => 'Po10', 'enabled' => true, 'mtu' => 1500, 'speed' => 2_000_000, 'untagged_vlan' => ['vid' => 10]];

    $pc500Urls = [];
    $pc500Client = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient('https://nb-pc500.test', 'tok', true, 10, 2);
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (ClientRequest $req) use ($pc500NbIfs, $d1Uuid, &$pc500Urls) {
        $pc500Urls[] = $req->url();
        $p = (string) parse_url($req->url(), PHP_URL_PATH);
        if ($p === '/api/dcim/devices/' && str_contains($req->url(), 'id=')) {
            if (str_contains($req->url(), 'id%5B') || str_contains($req->url(), 'id[')) {
                return Http::response(['detail' => 'Invalid PHP array query syntax'], 400);
            }

            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => $d1Uuid, 'name' => 'sw-alpha']]], 200);
        }
        if ($p === '/api/dcim/devices/') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => '55550000-0000-4000-8000-000000000500', 'name' => 'sw-pc-500', 'status' => ['name' => 'Active'], 'role' => ['name' => 'Switch']]]], 200);
        }
        if ($p === '/api/dcim/interfaces/') {
            parse_str((string) parse_url($req->url(), PHP_URL_QUERY), $q);
            $off = (int) ($q['offset'] ?? 0);
            $lim = (int) ($q['limit'] ?? 250);
            $slice = array_slice($pc500NbIfs, $off, $lim);
            $next = ($off + $lim) < count($pc500NbIfs) ? 'https://nb-pc500.test/api/dcim/interfaces/?limit='.$lim.'&offset='.($off + $lim) : null;

            return Http::response(['count' => count($pc500NbIfs), 'next' => $next, 'results' => $slice], 200);
        }

        return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
    });
    // Record DB query counts strictly for loadLibreNmsPortData() (bulk load) and full forDevice() (500 ports + LAG + VLANs + LLDP).
    $pc500Queries = 0;
    $pc500Counting = true;
    DB::listen(function () use (&$pc500Counting, &$pc500Queries): void {
        if ($pc500Counting) {
            $pc500Queries++;
        }
    });
    $pc500LoadT0 = microtime(true);
    $pc500Live = \LibreNMS\Plugins\Nautobot\Services\PortCheckService::loadLibreNmsPortData((int) $pc500Dev->device_id);
    $pc500LoadQueries = $pc500Queries;
    $pc500LoadMs = round((microtime(true) - $pc500LoadT0) * 1000, 1);

    $pc500Queries = 0;
    $pc500T0 = microtime(true);
    $pc500Res = (new \LibreNMS\Plugins\Nautobot\Services\PortCheckService())->forDevice($pc500Dev, $pc500Client, new \LibreNMS\Plugins\Nautobot\Services\DeviceMatcher($pc500Client), true);
    $pc500Ms = round((microtime(true) - $pc500T0) * 1000, 1);
    $pc500Counting = false;

    $pc500P1Diffs = array_values(array_filter($pc500Res['rows'] ?? [], static fn (array $r): bool => ($r['port'] ?? '') === '1/1/1' && ($r['status'] ?? '') === 'different'));
    $pc500P1DiffAttrs = array_column($pc500P1Diffs, 'checked');

    DB::table('links')->where('local_device_id', $pc500Dev->device_id)->delete();
    DB::table('ports_stack')->where('device_id', $pc500Dev->device_id)->delete();
    DB::table('ports_vlans')->where('device_id', $pc500Dev->device_id)->delete();
    DB::table('ports')->where('device_id', $pc500Dev->device_id)->delete();
    echo "INFO pr4b-500-ports: load_queries={$pc500LoadQueries} load_ms={$pc500LoadMs} total_queries={$pc500Queries} total_ms={$pc500Ms} diff=".($pc500Res['summary']['different'] ?? -1).' matched='.($pc500Res['summary']['matched'] ?? -1).' lag_ok='.json_encode($pc500Live['lag_ok']).' vlans_ok='.json_encode($pc500Live['vlans_ok'])."\n";
    $check(
        ! empty($pc500Res['ok'])
        && ! empty($pc500Live['lag_ok']) && ! empty($pc500Live['vlans_ok']) && ! empty($pc500Live['links_ok'])
        && ($pc500Live['lag_by_port'][$pc500P1Id] ?? '') === 'Po10'
        && ($pc500Live['lag_by_port'][$pc500P2Id] ?? '') === 'Po10'
        && ! in_array('Cable Peer', $pc500P1DiffAttrs, true)
        && ! in_array('LAG Membership', $pc500P1DiffAttrs, true)
        && ! in_array('Tagged VLANs', $pc500P1DiffAttrs, true)
        && ($pc500Res['summary']['could_not_check'] ?? -1) === 0
        && $pc500LoadQueries <= 7
        && $pc500Queries <= 35
        && ($pc500Res['summary']['different'] ?? -1) === 3
        && ($pc500Res['summary']['matched'] ?? -1) === 498
        && ($pc500Res['title'] ?? '') === '3 ports are different from Nautobot',
        'pr4b-500-ports: checks 500 ports + real ports_stack/ports_vlans/depth=1 LLDP peer in fixed queries',
        "load_queries={$pc500LoadQueries} total_queries={$pc500Queries} links_ok=".json_encode($pc500Live['links_ok']).' lag1='.json_encode($pc500Live['lag_by_port'][$pc500P1Id] ?? null).' lag2='.json_encode($pc500Live['lag_by_port'][$pc500P2Id] ?? null).' p1Diffs='.json_encode($pc500P1DiffAttrs).' cnc='.json_encode($pc500Res['could_not_check'] ?? []).' urls='.json_encode($pc500Urls).' summary='.json_encode($pc500Res['summary'] ?? null)
    );

    // pr4d-r1-alias: Shared LLDP alias resolver — unique vs duplicate sysName for IP-only peers + pinned binding on port page.
    $r1PinnedUuid = '66660000-0000-4000-8000-000000000601';
    $r1Local = new Device();
    $r1Local->hostname = 'sw-r1-local';
    $r1Local->sysName = 'sw-r1-local';
    $r1Local->status = 1;
    $r1Local->status_reason = '';
    $r1Local->disabled = 0;
    $r1Local->save();
    $pr1CreatedDeviceIds[] = $r1Local->device_id;

    $r1IpUniq = new Device();
    $r1IpUniq->hostname = '10.250.0.10';
    $r1IpUniq->sysName = 'sw-uniq-ip-peer';
    $r1IpUniq->status = 1;
    $r1IpUniq->status_reason = '';
    $r1IpUniq->disabled = 0;
    $r1IpUniq->save();
    $pr1CreatedDeviceIds[] = $r1IpUniq->device_id;

    $r1IpDupA = new Device();
    $r1IpDupA->hostname = '10.250.0.11';
    $r1IpDupA->sysName = 'dup-sysname-peer';
    $r1IpDupA->status = 1;
    $r1IpDupA->status_reason = '';
    $r1IpDupA->disabled = 0;
    $r1IpDupA->save();
    $pr1CreatedDeviceIds[] = $r1IpDupA->device_id;

    $r1IpDupB = new Device();
    $r1IpDupB->hostname = '10.250.0.12';
    $r1IpDupB->sysName = 'dup-sysname-peer';
    $r1IpDupB->status = 1;
    $r1IpDupB->status_reason = '';
    $r1IpDupB->disabled = 0;
    $r1IpDupB->save();
    $pr1CreatedDeviceIds[] = $r1IpDupB->device_id;

    $r1Pinned = new Device();
    $r1Pinned->hostname = 'sw-old-pinned-name';
    $r1Pinned->sysName = 'sw-old-pinned-name';
    $r1Pinned->status = 1;
    $r1Pinned->status_reason = '';
    $r1Pinned->disabled = 0;
    $r1Pinned->save();
    $pr1CreatedDeviceIds[] = $r1Pinned->device_id;
    SettingsStore::setDeviceBinding($r1Pinned->device_id, $r1PinnedUuid);

    $r1P1Id = (int) DB::table('ports')->insertGetId([
        'device_id' => $r1Local->device_id, 'ifIndex' => 1, 'ifName' => '1/1/1', 'ifDescr' => '1/1/1',
        'ifType' => 'ethernetCsmacd', 'ifAdminStatus' => 'up', 'ifOperStatus' => 'up', 'ifSpeed' => 1_000_000_000, 'ifMtu' => 1500, 'ifVlan' => 0, 'deleted' => 0,
    ]);
    $r1P2Id = (int) DB::table('ports')->insertGetId([
        'device_id' => $r1Local->device_id, 'ifIndex' => 2, 'ifName' => '1/1/2', 'ifDescr' => '1/1/2',
        'ifType' => 'ethernetCsmacd', 'ifAdminStatus' => 'up', 'ifOperStatus' => 'up', 'ifSpeed' => 1_000_000_000, 'ifMtu' => 1500, 'ifVlan' => 0, 'deleted' => 0,
    ]);
    $r1P3Id = (int) DB::table('ports')->insertGetId([
        'device_id' => $r1Local->device_id, 'ifIndex' => 3, 'ifName' => '1/1/3', 'ifDescr' => '1/1/3',
        'ifType' => 'ethernetCsmacd', 'ifAdminStatus' => 'up', 'ifOperStatus' => 'up', 'ifSpeed' => 1_000_000_000, 'ifMtu' => 1500, 'ifVlan' => 0, 'deleted' => 0,
    ]);

    foreach ([
        [$r1P1Id, $r1IpUniq->device_id, '10.250.0.10', 'Gi1/0/1'],
        [$r1P2Id, $r1IpDupA->device_id, '10.250.0.11', 'Gi1/0/1'],
        [$r1P3Id, $r1Pinned->device_id, 'sw-old-pinned-name', 'Gi1/0/1'],
    ] as [$lpId, $rdId, $rHost, $rPort]) {
        $lnk = new Link();
        $lnk->local_device_id = $r1Local->device_id;
        $lnk->local_port_id = $lpId;
        $lnk->remote_device_id = $rdId;
        $lnk->remote_hostname = $rHost;
        $lnk->remote_port = $rPort;
        $lnk->remote_version = '1.0';
        $lnk->protocol = 'lldp';
        $lnk->active = 1;
        $lnk->save();
    }

    $r1Live = \LibreNMS\Plugins\Nautobot\Services\PortCheckService::loadLibreNmsPortData((int) $r1Local->device_id);
    $r1Client = new \LibreNMS\Plugins\Nautobot\Services\NautobotClient('https://nb-r1.test', 'tok', true, 10, 2);
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (ClientRequest $req) use ($r1PinnedUuid) {
        $p = (string) parse_url($req->url(), PHP_URL_PATH);
        if ($p === '/api/dcim/devices/') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [['id' => '66660000-0000-4000-8000-000000000600', 'name' => 'sw-r1-local', 'status' => ['name' => 'Active']]]], 200);
        }
        if ($p === '/api/dcim/interfaces/') {
            return Http::response(['count' => 1, 'next' => null, 'results' => [[
                'id' => '66660000-0000-4000-8000-000000000613',
                'name' => '1/1/3',
                'enabled' => true,
                'mtu' => 1500,
                'connected_endpoint' => ['id' => 'ep-r1', 'name' => 'Gi1/0/1', 'device' => ['id' => $r1PinnedUuid, 'name' => 'nb-renamed-peer']],
            ]]], 200);
        }

        return Http::response(['count' => 0, 'next' => null, 'results' => []], 200);
    });
    $r1PortObj = (object) ['port_id' => $r1P3Id, 'device_id' => $r1Local->device_id, 'ifName' => '1/1/3', 'ifDescr' => '1/1/3', 'ifOperStatus' => 'up', 'ifMtu' => 1500];
    $r1PortRes = (new \LibreNMS\Plugins\Nautobot\Services\NautobotDataService($r1Client, new \LibreNMS\Plugins\Nautobot\Services\DeviceMatcher($r1Client)))->forPort($r1Local, $r1PortObj, true);
    $r1CablePeerRows = array_values(array_filter($r1PortRes['portReconciliation'] ?? [], static fn (array $r): bool => ($r['attribute'] ?? '') === 'Cable Peer'));

    SettingsStore::clearDeviceBinding($r1Pinned->device_id);
    DB::table('links')->where('local_device_id', $r1Local->device_id)->delete();
    DB::table('ports')->where('device_id', $r1Local->device_id)->delete();

    $check(
        ($r1Live['link_aliases_by_port'][$r1P1Id]['name'] ?? '') === 'sw-uniq-ip-peer'
        && empty($r1Live['link_aliases_by_port'][$r1P1Id]['explicit'])
        && ! isset($r1Live['link_aliases_by_port'][$r1P2Id])
        && ($r1Live['link_aliases_by_port'][$r1P3Id]['uuid'] ?? '') === strtolower($r1PinnedUuid)
        && ! empty($r1Live['link_aliases_by_port'][$r1P3Id]['explicit'])
        && count($r1CablePeerRows) === 1
        && ($r1CablePeerRows[0]['status'] ?? '') === 'match',
        'pr4d-r1-alias: unique sysName resolves IP peer, duplicate sysName fails closed, and port page honors pinned UUID binding',
        'aliases='.json_encode($r1Live['link_aliases_by_port'] ?? null).' cablePeer='.json_encode($r1CablePeerRows)
    );

    // Restore Http::fake for finally block.
    Http::swap(new \Illuminate\Http\Client\Factory());
    $setPluginSettings();
} finally {
    $nbExtraDevices = [];
    $nbDeviceByIdOverrides = [];
    $nbVcPeersOverride = null;
    $nbRedirectTarget = null;
    $nbRedirectHits = [];
    $nbNotesFail500 = false;
    $nbInterfacesByDevice = [];
    $nbStatusOverrides = [];
    $nbZeroDevices = false;
    $nbOmitDevices = [];
    DB::table('devices')->where('device_id', $d1->device_id)->update(['serial' => 'SN-A1']);
    SettingsStore::clearDeviceBinding($d1->device_id);
    DB::table('entPhysical')->where('device_id', $d1->device_id)->delete();
    if ($pr1CreatedDeviceIds !== []) {
        DB::table('devices_attribs')->whereIn('device_id', $pr1CreatedDeviceIds)->delete();
        DB::table('devices')->whereIn('device_id', $pr1CreatedDeviceIds)->delete();
    }
    DB::table('nautobot_suppression_state')->delete();
    DB::table('alert_schedulables')->delete();
    DB::table('alert_schedule')->delete();
    $auditClean = storage_path('app/nautobot-audit/writes.jsonl');
    if (is_dir($auditClean)) {
        @rmdir($auditClean);
    } elseif (is_file($auditClean)) {
        @unlink($auditClean);
    }
    try {
        Cache::forget('nautobot.circuit_breaker');
        Cache::flush();
    } catch (Throwable) {
    }
    $setPluginSettings();
}

echo "\nSUMMARY: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
