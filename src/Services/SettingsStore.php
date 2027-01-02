<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Services;

use App\Models\Plugin;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * Persists Nautobot plugin settings inside LibreNMS's `plugins.settings` JSON column
 * (zero custom migrations required), encrypting the API token at rest with Laravel Crypt,
 * and falling back to `.env` / `config('nautobot.*')` values when unset in the UI.
 */
final class SettingsStore
{
    public const PLUGIN_NAME = 'nautobot';

    /** @var array<string, mixed>|null */
    private static ?array $memo = null;

    /**
     * Return merged effective settings (UI DB settings override .env config).
     *
     * @return array<string, mixed>
     */
    public static function all(bool $fresh = false): array
    {
        if (! $fresh && self::$memo !== null) {
            return self::$memo;
        }

        $defaults = [
            'url' => rtrim((string) config('nautobot.url', ''), '/'),
            'token' => trim((string) config('nautobot.token', '')),
            'write_token' => trim((string) config('nautobot.write_token', '')),
            'verify_ssl' => (bool) config('nautobot.verify_ssl', true),
            'ca_bundle' => trim((string) config('nautobot.ca_bundle', '')),
            'webhook_secret' => trim((string) config('nautobot.webhook_secret', '')),
            'api_token' => trim((string) config('nautobot.api_token', '')),
            'ownership_matrix' => (string) config('nautobot.ownership_matrix', ''),
            'status_matrix' => (string) config('nautobot.status_matrix', ''),
            'doc_weights' => (string) config('nautobot.doc_weights', ''),
            'timeout' => (int) config('nautobot.timeout', 8),
            'cache_ttl' => (int) config('nautobot.cache_ttl', 60),
            'use_graphql' => (bool) config('nautobot.use_graphql', false),
            'device_map' => (string) config('nautobot.device_map', '{}'),
            'enable_circuits' => (bool) config('nautobot.enable_circuits', true),
            'enable_cables' => (bool) config('nautobot.enable_cables', true),
            'enable_golden_config' => (bool) config('nautobot.enable_golden_config', true),
            'enable_lifecycle' => (bool) config('nautobot.enable_lifecycle', true),
            'enable_rack_photos' => (bool) config('nautobot.enable_rack_photos', true),
            'enable_contacts' => (bool) config('nautobot.enable_contacts', true),
            'enable_power_console' => (bool) config('nautobot.enable_power_console', true),
            'enable_notes_changes' => (bool) config('nautobot.enable_notes_changes', true),
            'enable_vpn' => (bool) config('nautobot.enable_vpn', false),
            'enable_jobs' => (bool) config('nautobot.enable_jobs', true),
            'enable_software_images' => (bool) config('nautobot.enable_software_images', true),
            'enable_approvals' => (bool) config('nautobot.enable_approvals', true),
            'enable_overview_widget' => (bool) config('nautobot.enable_overview_widget', true),
            'enable_config_context' => (bool) config('nautobot.enable_config_context', true),
            'enable_port_tab' => (bool) config('nautobot.enable_port_tab', true),
            'enable_write_actions' => (bool) config('nautobot.enable_write_actions', false),
            'write_cables' => (bool) config('nautobot.write_cables', true),
            'write_device_rack' => (bool) config('nautobot.write_device_rack', true),
            'write_contacts' => (bool) config('nautobot.write_contacts', true),
            'write_circuits' => (bool) config('nautobot.write_circuits', true),
            'write_notes_fields' => (bool) config('nautobot.write_notes_fields', true),
            'write_contracts_vpn' => (bool) config('nautobot.write_contracts_vpn', true),
            'allowed_jobs' => (string) config('nautobot.allowed_jobs', ''),
            'golden_config_remediation_job' => (string) config('nautobot.golden_config_remediation_job', ''),
            'cve_exploited_custom_field' => (string) config('nautobot.cve_exploited_custom_field', ''),
            'config_text_access' => (string) config('nautobot.config_text_access', 'admin'),
            'api_allow_config_text' => (bool) config('nautobot.api_allow_config_text', false),
            'servicenow_url' => (string) config('nautobot.servicenow_url', ''),
            'ai_url' => (string) config('nautobot.ai_url', ''),
            'custom_links' => (string) config('nautobot.custom_links', '[]'),
            'has_db_token' => false,
            'has_db_write_token' => false,
            'has_db_webhook_secret' => false,
            'has_db_api_token' => false,
        ];

        $stored = self::readRawDbSettings();
        if ($stored === []) {
            return self::$memo = $defaults;
        }

        if (! empty($stored['url']) && is_string($stored['url'])) {
            $defaults['url'] = rtrim(trim($stored['url']), '/');
        }
        if (! empty($stored['token_encrypted']) && is_string($stored['token_encrypted'])) {
            $decrypted = self::decryptToken($stored['token_encrypted']);
            if ($decrypted !== '') {
                $defaults['token'] = $decrypted;
                $defaults['has_db_token'] = true;
            }
        }
        if (! empty($stored['write_token_encrypted']) && is_string($stored['write_token_encrypted'])) {
            $decryptedWrite = self::decryptToken($stored['write_token_encrypted']);
            if ($decryptedWrite !== '') {
                $defaults['write_token'] = $decryptedWrite;
                $defaults['has_db_write_token'] = true;
            }
        }
        if (! empty($stored['webhook_secret_encrypted']) && is_string($stored['webhook_secret_encrypted'])) {
            $decryptedHook = self::decryptToken($stored['webhook_secret_encrypted']);
            if ($decryptedHook !== '') {
                $defaults['webhook_secret'] = $decryptedHook;
                $defaults['has_db_webhook_secret'] = true;
            }
        }
        if (! empty($stored['api_token_encrypted']) && is_string($stored['api_token_encrypted'])) {
            $decryptedApi = self::decryptToken($stored['api_token_encrypted']);
            if ($decryptedApi !== '') {
                $defaults['api_token'] = $decryptedApi;
                $defaults['has_db_api_token'] = true;
            }
        }

        foreach ([
            'verify_ssl',
            'use_graphql',
            'enable_circuits',
            'enable_cables',
            'enable_golden_config',
            'enable_lifecycle',
            'enable_rack_photos',
            'enable_contacts',
            'enable_power_console',
            'enable_notes_changes',
            'enable_vpn',
            'enable_jobs',
            'enable_software_images',
            'enable_approvals',
            'enable_overview_widget',
            'enable_config_context',
            'enable_port_tab',
            'enable_write_actions',
            'write_cables',
            'write_device_rack',
            'write_contacts',
            'write_circuits',
            'write_notes_fields',
            'write_contracts_vpn',
            'api_allow_config_text',
        ] as $boolKey) {
            if (array_key_exists($boolKey, $stored)) {
                $defaults[$boolKey] = (bool) $stored[$boolKey];
            }
        }
        if (isset($stored['timeout']) && is_numeric($stored['timeout'])) {
            $defaults['timeout'] = max(2, min(30, (int) $stored['timeout']));
        }
        if (isset($stored['cache_ttl']) && is_numeric($stored['cache_ttl'])) {
            $defaults['cache_ttl'] = max(0, min(3600, (int) $stored['cache_ttl']));
        }
        if (isset($stored['device_map']) && is_string($stored['device_map'])) {
            $defaults['device_map'] = $stored['device_map'];
        }
        if (isset($stored['allowed_jobs']) && is_string($stored['allowed_jobs'])) {
            $defaults['allowed_jobs'] = $stored['allowed_jobs'];
        }
        foreach (['servicenow_url', 'ai_url', 'custom_links', 'ca_bundle', 'ownership_matrix', 'doc_weights', 'golden_config_remediation_job', 'cve_exploited_custom_field', 'config_text_access'] as $strKey) {
            if (isset($stored[$strKey]) && is_string($stored[$strKey])) {
                $defaults[$strKey] = $stored[$strKey];
            }
        }

        return self::$memo = $defaults;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $all = self::all();

        return $all[$key] ?? $default;
    }

    /**
     * Save settings from the admin Settings UI into `plugins.settings`.
     *
     * @param array<string, mixed> $input
     */
    public static function save(array $input): bool
    {
        if (! class_exists(Plugin::class)) {
            return false;
        }

        try {
            $plugin = Plugin::query()->where('plugin_name', self::PLUGIN_NAME)->first();
            if ($plugin === null) {
                return false;
            }

            $existing = is_array($plugin->settings) ? $plugin->settings : [];
            $next = $existing;

            $next['url'] = rtrim(trim((string) ($input['url'] ?? '')), '/');
            $next['verify_ssl'] = ! empty($input['verify_ssl']);
            $next['use_graphql'] = ! empty($input['use_graphql']);
            $next['timeout'] = max(2, min(30, (int) ($input['timeout'] ?? 8)));
            $next['cache_ttl'] = max(0, min(3600, (int) ($input['cache_ttl'] ?? 60)));
            $next['enable_circuits'] = ! empty($input['enable_circuits']);
            $next['enable_cables'] = ! empty($input['enable_cables']);
            $next['enable_golden_config'] = ! empty($input['enable_golden_config']);
            $next['enable_lifecycle'] = ! empty($input['enable_lifecycle']);
            $next['enable_rack_photos'] = ! empty($input['enable_rack_photos']);
            $next['enable_contacts'] = ! empty($input['enable_contacts']);
            $next['enable_power_console'] = ! empty($input['enable_power_console']);
            $next['enable_notes_changes'] = ! empty($input['enable_notes_changes']);
            $next['enable_vpn'] = ! empty($input['enable_vpn']);
            $next['enable_jobs'] = ! empty($input['enable_jobs']);
            $next['enable_software_images'] = ! empty($input['enable_software_images']);
            $next['enable_approvals'] = ! empty($input['enable_approvals']);
            $next['enable_overview_widget'] = ! empty($input['enable_overview_widget']);
            $next['enable_config_context'] = ! empty($input['enable_config_context']);
            $next['enable_port_tab'] = ! empty($input['enable_port_tab']);
            $next['enable_write_actions'] = ! empty($input['enable_write_actions']);
            $next['write_cables'] = ! empty($input['write_cables']);
            $next['write_device_rack'] = ! empty($input['write_device_rack']);
            $next['write_contacts'] = ! empty($input['write_contacts']);
            $next['write_circuits'] = ! empty($input['write_circuits']);
            $next['write_notes_fields'] = ! empty($input['write_notes_fields']);
            $next['write_contracts_vpn'] = ! empty($input['write_contracts_vpn']);
            $next['device_map'] = trim((string) ($input['device_map'] ?? '{}')) ?: '{}';
            $next['allowed_jobs'] = trim((string) ($input['allowed_jobs'] ?? ''));
            if (array_key_exists('golden_config_remediation_job', $input)) {
                $next['golden_config_remediation_job'] = trim((string) $input['golden_config_remediation_job']);
            }
            if (array_key_exists('cve_exploited_custom_field', $input)) {
                $next['cve_exploited_custom_field'] = trim((string) $input['cve_exploited_custom_field']);
            }
            if (array_key_exists('config_text_access', $input)) {
                $cta = strtolower(trim((string) $input['config_text_access']));
                $next['config_text_access'] = in_array($cta, ['admin', 'global_read', 'all_viewers'], true) ? $cta : 'admin';
            }
            if (array_key_exists('api_allow_config_text', $input)) {
                $next['api_allow_config_text'] = ! empty($input['api_allow_config_text']);
            }
            if (array_key_exists('servicenow_url', $input)) {
                $next['servicenow_url'] = trim((string) $input['servicenow_url']);
            }
            if (array_key_exists('ai_url', $input)) {
                $next['ai_url'] = trim((string) $input['ai_url']);
            }
            if (array_key_exists('custom_links', $input)) {
                $next['custom_links'] = trim((string) $input['custom_links']) ?: '[]';
            }
            if (array_key_exists('ca_bundle', $input)) {
                $next['ca_bundle'] = trim((string) $input['ca_bundle']);
            }
            if (array_key_exists('ownership_matrix', $input)) {
                $next['ownership_matrix'] = trim((string) $input['ownership_matrix']);
            }
            if (array_key_exists('doc_weights', $input)) {
                $next['doc_weights'] = trim((string) $input['doc_weights']);
            }

            if (! empty($input['clear_webhook_secret'])) {
                unset($next['webhook_secret_encrypted'], $next['webhook_secret']);
            } elseif (isset($input['webhook_secret']) && trim((string) $input['webhook_secret']) !== '') {
                $next['webhook_secret_encrypted'] = self::encryptToken(trim((string) $input['webhook_secret']));
                unset($next['webhook_secret']);
            }

            if (! empty($input['clear_api_token'])) {
                unset($next['api_token_encrypted'], $next['api_token']);
            } elseif (isset($input['api_token']) && trim((string) $input['api_token']) !== '') {
                $next['api_token_encrypted'] = self::encryptToken(trim((string) $input['api_token']));
                unset($next['api_token']);
            }

            if (isset($input['token']) && trim((string) $input['token']) !== '') {
                $next['token_encrypted'] = self::encryptToken(trim((string) $input['token']));
            } elseif (! empty($input['clear_token'])) {
                unset($next['token_encrypted']);
            }

            if (isset($input['write_token']) && trim((string) $input['write_token']) !== '') {
                $next['write_token_encrypted'] = self::encryptToken(trim((string) $input['write_token']));
            } elseif (! empty($input['clear_write_token'])) {
                unset($next['write_token_encrypted']);
            }

            $plugin->settings = $next;
            $plugin->save();
            self::$memo = null;

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public static function clearMemo(): void
    {
        self::$memo = null;
    }

    /** Default Configuration Ownership Matrix defining the authoritative system per attribute. */
    public const DEFAULT_OWNERSHIP_MATRIX = [
        'device_role' => ['label' => 'Device role', 'owner' => 'Nautobot'],
        'physical_rack' => ['label' => 'Physical rack', 'owner' => 'Nautobot'],
        'operational_status' => ['label' => 'Operational status', 'owner' => 'LibreNMS'],
        'observed_firmware' => ['label' => 'Observed firmware', 'owner' => 'LibreNMS'],
        'approved_firmware' => ['label' => 'Approved firmware', 'owner' => 'Nautobot'],
        'physical_cable_documentation' => ['label' => 'Physical cable documentation', 'owner' => 'Nautobot'],
        'discovered_neighbor' => ['label' => 'Discovered neighbor', 'owner' => 'LibreNMS'],
        'configuration_history' => ['label' => 'Configuration history', 'owner' => 'Oxidized'],
        'intended_configuration' => ['label' => 'Intended configuration', 'owner' => 'Nautobot / Git'],
        'execution_status' => ['label' => 'Execution status', 'owner' => 'Semaphore'],
    ];

    /**
     * Return the effective Configuration Ownership Matrix (merging optional JSON overrides).
     *
     * @return list<array{key:string,label:string,owner:string}>
     */
    public static function ownershipMatrix(): array
    {
        $raw = trim((string) self::get('ownership_matrix', ''));
        $overrides = $raw !== '' ? json_decode($raw, true) : null;
        if (! is_array($overrides)) {
            $overrides = [];
        }

        $out = [];
        foreach (self::DEFAULT_OWNERSHIP_MATRIX as $key => $meta) {
            $owner = isset($overrides[$key]) && is_string($overrides[$key]) && trim($overrides[$key]) !== ''
                ? trim($overrides[$key])
                : $meta['owner'];
            $out[] = ['key' => $key, 'label' => $meta['label'], 'owner' => $owner];
        }

        return $out;
    }

    /** Parse custom Documentation Completeness category weights (returns null when using defaults). @return array<string,int>|null */
    public static function docWeights(): ?array
    {
        $raw = trim((string) self::get('doc_weights', ''));
        if ($raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return null;
        }
        $out = [];
        foreach ($decoded as $k => $v) {
            if (is_string($k) && is_numeric($v)) {
                $out[$k] = max(0, (int) $v);
            }
        }

        return $out !== [] ? $out : null;
    }

    /**
     * Load all persisted LibreNMS device_id -> Nautobot UUID bindings in one read.
     *
     * @return array<string, string>
     */
    public static function allDeviceBindings(): array
    {
        $stored = self::readRawDbSettings();
        $raw = is_array($stored['device_bindings'] ?? null) ? $stored['device_bindings'] : [];
        $out = [];
        foreach ($raw as $devId => $uuid) {
            $k = trim((string) $devId);
            $v = trim((string) $uuid);
            if ($k !== '' && $k !== '0' && $v !== '' && DeviceMatcher::isUuid($v)) {
                $out[$k] = $v;
            }
        }

        return $out;
    }

    /**
     * Get the persisted Nautobot UUID binding for a LibreNMS device_id (if pinned).
     */
    public static function getDeviceBinding(int|string $deviceId): ?string
    {
        $key = trim((string) $deviceId);
        if ($key === '' || $key === '0') {
            return null;
        }
        $stored = self::readRawDbSettings();
        $bindings = is_array($stored['device_bindings'] ?? null) ? $stored['device_bindings'] : [];
        $uuid = trim((string) ($bindings[$key] ?? ''));

        return $uuid !== '' ? $uuid : null;
    }

    /**
     * Persist an explicit LibreNMS device_id -> Nautobot device UUID mapping in `plugins.settings`.
     */
    public static function setDeviceBinding(int|string $deviceId, string $nautobotUuid): bool
    {
        $key = trim((string) $deviceId);
        $uuid = trim($nautobotUuid);
        if ($key === '' || $key === '0' || ! DeviceMatcher::isUuid($uuid) || ! class_exists(Plugin::class)) {
            return false;
        }
        try {
            $plugin = Plugin::query()->where('plugin_name', self::PLUGIN_NAME)->first();
            if ($plugin === null) {
                return false;
            }
            $settings = is_array($plugin->settings) ? $plugin->settings : [];
            $bindings = is_array($settings['device_bindings'] ?? null) ? $settings['device_bindings'] : [];
            $bindings[$key] = $uuid;
            $settings['device_bindings'] = $bindings;
            $plugin->settings = $settings;
            $plugin->save();
            self::$memo = null;

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Remove a persisted LibreNMS device_id -> Nautobot UUID binding.
     */
    public static function clearDeviceBinding(int|string $deviceId): bool
    {
        $key = trim((string) $deviceId);
        if ($key === '' || $key === '0' || ! class_exists(Plugin::class)) {
            return false;
        }
        try {
            $plugin = Plugin::query()->where('plugin_name', self::PLUGIN_NAME)->first();
            if ($plugin === null) {
                return false;
            }
            $settings = is_array($plugin->settings) ? $plugin->settings : [];
            $bindings = is_array($settings['device_bindings'] ?? null) ? $settings['device_bindings'] : [];
            unset($bindings[$key]);
            $settings['device_bindings'] = $bindings;
            $plugin->settings = $settings;
            $plugin->save();
            self::$memo = null;

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Check whether a LibreNMS User is an administrator across LibreNMS 24.x–26.x
     * (Spatie roles/permissions + legacy level/isAdmin fallback).
     */
    public static function isAdmin(?object $user): bool
    {
        if ($user === null) {
            return false;
        }
        if (method_exists($user, 'hasRole') && $user->hasRole('admin')) {
            return true;
        }
        if (method_exists($user, 'can') && ($user->can('plugin.admin') || $user->can('admin'))) {
            return true;
        }
        if (method_exists($user, 'isAdmin') && $user->isAdmin()) {
            return true;
        }

        return isset($user->level) && is_numeric($user->level) && (int) $user->level >= 10;
    }

    /**
     * Check whether the caller may see raw configuration text (config_context, local_config_context_data,
     * and Golden Config actual/intended/missing/extra/diff text).
     * Choices: `admin` (default), `global_read` (admins + global-read), `all_viewers`.
     * Bearer API tokens without a user get no config text unless api_allow_config_text is true.
     */
    public static function canViewConfigText(?object $user, bool $isBearer = false): bool
    {
        if ($isBearer && $user === null) {
            return (bool) self::get('api_allow_config_text', false);
        }
        if ($user === null) {
            return false;
        }
        if (self::isAdmin($user)) {
            return true;
        }
        $mode = strtolower(trim((string) self::get('config_text_access', 'admin')));
        if ($mode === 'global_read') {
            return self::canViewFleet($user);
        }

        return $mode === 'all_viewers';
    }

    /**
     * Check whether a LibreNMS User may view fleet-wide Nautobot data (Overview, Site Packages, CSV exports, fleet MCP tools).
     * Requires administrator or LibreNMS `global-read` (matching DevicePolicy semantics).
     */
    public static function canViewFleet(?object $user): bool
    {
        if ($user === null) {
            return false;
        }
        if (self::isAdmin($user)) {
            return true;
        }
        if (method_exists($user, 'can') && $user->can('global-read')) {
            return true;
        }
        if (method_exists($user, 'hasRole') && $user->hasRole('global-read')) {
            return true;
        }

        return isset($user->level) && is_numeric($user->level) && (int) $user->level >= 5;
    }

    /**
     * Check whether the given user can perform a specific write scope.
     * Always false when master `enable_write_actions` or the specific scope toggle is off.
     * Supports both LibreNMS global admins and granular Spatie permissions
     * (`nautobot.write.<scope>` or `nautobot.write.*`) while keeping viewers read-only.
     */
    public static function canWrite(?object $user, string $scope): bool
    {
        if ($user === null || ! (bool) self::get('enable_write_actions', false)) {
            return false;
        }
        if ($scope !== '' && ! (bool) self::get('write_'.$scope, true)) {
            return false;
        }
        if (self::isAdmin($user)) {
            return true;
        }
        if (method_exists($user, 'can')) {
            if ($user->can('nautobot.write.*')) {
                return true;
            }
            if ($scope !== '' && $user->can('nautobot.write.'.$scope)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check whether the given user may trigger allowlisted Nautobot Jobs.
     * Global admins are always permitted; non-admin engineers require `nautobot.jobs` or `nautobot.write.*`.
     */
    public static function canRunJobs(?object $user): bool
    {
        if ($user === null) {
            return false;
        }
        if (self::isAdmin($user)) {
            return true;
        }
        if (method_exists($user, 'can')) {
            return $user->can('nautobot.jobs') || $user->can('nautobot.write.*');
        }

        return false;
    }

    /** @return array<string, mixed> */
    private static function readRawDbSettings(): array
    {
        if (! class_exists(Plugin::class)) {
            return [];
        }
        try {
            $plugin = Plugin::query()->where('plugin_name', self::PLUGIN_NAME)->first(['settings']);
            if ($plugin !== null && is_array($plugin->settings)) {
                return $plugin->settings;
            }
        } catch (Throwable) {
            // Fall back to .env config when running outside Laravel/DB (e.g. unit tests).
        }

        return [];
    }

    private static function encryptToken(string $plain): string
    {
        if (class_exists(Crypt::class)) {
            try {
                return Crypt::encryptString($plain);
            } catch (Throwable) {
                return '';
            }
        }

        return '';
    }

    private static function decryptToken(string $cipher): string
    {
        if (class_exists(Crypt::class)) {
            try {
                return Crypt::decryptString($cipher);
            } catch (Throwable) {
                return '';
            }
        }

        return '';
    }
}
