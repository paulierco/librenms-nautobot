<?php

declare(strict_types=1);

return [
    // Base URL of your Nautobot instance (e.g. https://nautobot.example.com).
    'url' => rtrim((string) env('NAUTOBOT_URL', ''), '/'),

    // Nautobot API token (read-only token is sufficient for viewing).
    'token' => (string) env('NAUTOBOT_TOKEN', ''),

    // Optional dedicated read-write Nautobot API token used exclusively for POST/PATCH/DELETE write operations.
    // When empty, falls back to NAUTOBOT_TOKEN.
    'write_token' => (string) env('NAUTOBOT_WRITE_TOKEN', ''),

    // Set to false in labs with self-signed TLS certificates.
    'verify_ssl' => filter_var(env('NAUTOBOT_VERIFY_SSL', true), FILTER_VALIDATE_BOOL),

    // Optional path to a custom internal CA certificate bundle (PEM) for verifying Nautobot TLS.
    'ca_bundle' => (string) env('NAUTOBOT_CA_BUNDLE', ''),

    // HTTP timeout in seconds per Nautobot API request.
    'timeout' => max(2, min(30, (int) env('NAUTOBOT_TIMEOUT', 8))),

    // TCP/TLS connection timeout in seconds (separate from response timeout).
    'connect_timeout' => max(1, min(15, (int) env('NAUTOBOT_CONNECT_TIMEOUT', 4))),

    // Optional JSON status reconciliation matrix mapping lowercase Nautobot status -> 'ok'|'info'|'warning'|'danger' when LibreNMS sees device UP.
    'status_matrix' => (string) env('NAUTOBOT_STATUS_MATRIX', ''),

    // Optional JSON Configuration Ownership Matrix defining which system is authoritative per attribute.
    'ownership_matrix' => (string) env('NAUTOBOT_OWNERSHIP_MATRIX', ''),

    // Optional JSON Documentation Completeness category weights (device_identity, rack_placement, cable_documentation, device_ownership, lifecycle, management_addressing, compliance_information).
    'doc_weights' => (string) env('NAUTOBOT_DOC_WEIGHTS', ''),

    // Optional external deep-link templates for Device 360° bar ({hostname}, {short_hostname}, {ip}, {serial}, {device_id}, {nautobot_id}).
    'servicenow_url' => (string) env('NAUTOBOT_SERVICENOW_URL', ''),
    'ai_url' => (string) env('NAUTOBOT_AI_URL', ''),
    'custom_links' => (string) env('NAUTOBOT_CUSTOM_LINKS', '[]'),

    // Cache TTL in seconds for Nautobot device/fleet responses (0 to disable).
    'cache_ttl' => max(0, min(3600, (int) env('NAUTOBOT_CACHE_TTL', 60))),

    // Optional HMAC-SHA512 shared secret for Nautobot Webhook cache invalidation (POST /plugin/nautobot/webhook).
    'webhook_secret' => (string) env('NAUTOBOT_WEBHOOK_SECRET', ''),

    // Optional read-only Bearer API token for stateless MCP JSON-RPC (/api/nautobot/v1/mcp)
    // and alert/device JSON API endpoints (/api/nautobot/v1/*). Leave empty to require session auth.
    'api_token' => (string) env('NAUTOBOT_PLUGIN_API_TOKEN', ''),

    // Use Nautobot GraphQL (/api/graphql/) for single-request device loading (falls back to REST on error).
    'use_graphql' => filter_var(env('NAUTOBOT_USE_GRAPHQL', false), FILTER_VALIDATE_BOOL),

    // Enable the native 'Nautobot' device tab.
    'device_tab' => filter_var(env('NAUTOBOT_DEVICE_TAB', true), FILTER_VALIDATE_BOOL),

    // Optional JSON map of LibreNMS device_id or hostname -> Nautobot device name or UUID:
    // '{"42":"core-sw01","192.168.1.1":"edge-rtr01"}'
    'device_map' => (string) env('NAUTOBOT_DEVICE_MAP', '{}'),

    // Feature toggles (all auto-detect Nautobot apps gracefully when enabled; disabled modules make zero API calls).
    'enable_circuits' => filter_var(env('NAUTOBOT_ENABLE_CIRCUITS', true), FILTER_VALIDATE_BOOL),
    'enable_cables' => filter_var(env('NAUTOBOT_ENABLE_CABLES', true), FILTER_VALIDATE_BOOL),
    'enable_golden_config' => filter_var(env('NAUTOBOT_ENABLE_GOLDEN_CONFIG', true), FILTER_VALIDATE_BOOL),
    'enable_lifecycle' => filter_var(env('NAUTOBOT_ENABLE_LIFECYCLE', true), FILTER_VALIDATE_BOOL),
    'enable_rack_photos' => filter_var(env('NAUTOBOT_ENABLE_RACK_PHOTOS', true), FILTER_VALIDATE_BOOL),
    'enable_contacts' => filter_var(env('NAUTOBOT_ENABLE_CONTACTS', true), FILTER_VALIDATE_BOOL),
    'enable_power_console' => filter_var(env('NAUTOBOT_ENABLE_POWER_CONSOLE', true), FILTER_VALIDATE_BOOL),
    'enable_notes_changes' => filter_var(env('NAUTOBOT_ENABLE_NOTES_CHANGES', true), FILTER_VALIDATE_BOOL),
    'enable_vpn' => filter_var(env('NAUTOBOT_ENABLE_VPN', false), FILTER_VALIDATE_BOOL),
    'enable_jobs' => filter_var(env('NAUTOBOT_ENABLE_JOBS', true), FILTER_VALIDATE_BOOL),
    'enable_software_images' => filter_var(env('NAUTOBOT_ENABLE_SOFTWARE_IMAGES', true), FILTER_VALIDATE_BOOL),
    'enable_approvals' => filter_var(env('NAUTOBOT_ENABLE_APPROVALS', true), FILTER_VALIDATE_BOOL),
    'enable_overview_widget' => filter_var(env('NAUTOBOT_ENABLE_OVERVIEW_WIDGET', true), FILTER_VALIDATE_BOOL),
    'enable_config_context' => filter_var(env('NAUTOBOT_ENABLE_CONFIG_CONTEXT', true), FILTER_VALIDATE_BOOL),
    'enable_port_tab' => filter_var(env('NAUTOBOT_ENABLE_PORT_TAB', true), FILTER_VALIDATE_BOOL),

    // Opt-in admin write actions (always read-only for non-admin users). Disabled by default.
    'enable_write_actions' => filter_var(env('NAUTOBOT_ENABLE_WRITE_ACTIONS', false), FILTER_VALIDATE_BOOL),
    'write_cables' => filter_var(env('NAUTOBOT_WRITE_CABLES', true), FILTER_VALIDATE_BOOL),
    'write_device_rack' => filter_var(env('NAUTOBOT_WRITE_DEVICE_RACK', true), FILTER_VALIDATE_BOOL),
    'write_contacts' => filter_var(env('NAUTOBOT_WRITE_CONTACTS', true), FILTER_VALIDATE_BOOL),
    'write_circuits' => filter_var(env('NAUTOBOT_WRITE_CIRCUITS', true), FILTER_VALIDATE_BOOL),
    'write_notes_fields' => filter_var(env('NAUTOBOT_WRITE_NOTES_FIELDS', true), FILTER_VALIDATE_BOOL),
    'write_contracts_vpn' => filter_var(env('NAUTOBOT_WRITE_CONTRACTS_VPN', true), FILTER_VALIDATE_BOOL),

    // Optional comma-separated allowlist of Nautobot Job UUIDs or names that users can trigger from the device tab.
    // Leave empty to disable job triggers (read-only mode).
    'allowed_jobs' => (string) env('NAUTOBOT_ALLOWED_JOBS', ''),

    // Explicit Nautobot Job UUID or name shown on non-compliant Golden Config banners.
    // Must also appear in `allowed_jobs`. Leave empty to hide the Golden Config remediation button.
    'golden_config_remediation_job' => (string) env('NAUTOBOT_GOLDEN_CONFIG_REMEDIATION_JOB', ''),

    // Optional Nautobot CVE custom field name indicating a known exploited vulnerability (KEV).
    // When empty, no CVE is marked as Known Exploited.
    'cve_exploited_custom_field' => (string) env('NAUTOBOT_CVE_EXPLOITED_CUSTOM_FIELD', ''),
    /*
     * Who can view raw configuration text (Golden Config actual/intended/missing/extra diffs & config_context).
     * Defaults to 'admin' for both new and existing installations. API tokens without a user get no config text
     * unless api_allow_config_text is explicitly enabled.
     */
    'config_text_access' => (string) env('NAUTOBOT_CONFIG_TEXT_ACCESS', 'admin'),
    'api_allow_config_text' => (bool) env('NAUTOBOT_API_ALLOW_CONFIG_TEXT', false),
];
