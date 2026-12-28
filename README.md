# LibreNMS Nautobot

**A network Source-of-Truth reconciliation, infrastructure compliance, and operational context plugin for LibreNMS (24.x–26.x) and Nautobot (2.x & 3.x).**

> *LibreNMS knows what is actually happening. Nautobot knows what should be happening.*  
> `librenms-nautobot` continuously identifies the differences between live network state and intended documentation, helps engineers safely resolve drift (cables, hardware/RMA, interfaces, lifecycle, compliance, resilience), enriches alerts and AI/MCP workflows, and measures infrastructure documentation quality across hundreds of sites — without duplicating IPAM, VRFs, VLANs, or BGP already managed elsewhere.

## Screenshots

### Overview & Rack (Physical, Contacts, Rack Elevation & Photos)
![LibreNMS Nautobot Overview & Rack](docs/screenshots/device-tab.jpg)

### Cables, WAN Circuits & LLDP / CDP Cable Audit
![LibreNMS Nautobot Cables & Circuits](docs/screenshots/cables-circuits.jpg)

### Interactive Colored Cable & Patch Panel Trace
![LibreNMS Nautobot Cable Trace](docs/screenshots/cable-trace.png)

### Golden Config Compliance & Device Lifecycle (EoL / Contracts / CVEs)
![LibreNMS Nautobot Compliance & Lifecycle](docs/screenshots/compliance-lifecycle.jpg)

### Nautobot Jobs, Dynamic Groups, Config Context & Activity
![LibreNMS Nautobot Automation & Activity](docs/screenshots/automation-activity.jpg)

### Fleet Overview (Sync & Drift Audit, EoL Countdown & Circuits)
![LibreNMS Nautobot Fleet Overview](docs/screenshots/fleet-overview.jpg)

---

## Feature List (`v1.27.4`)

### 1. Native LibreNMS UI Integration
- **Device `Nautobot` Tab** with instant sub-tabs (**Overview & Rack**, **Cables & Circuits**, **Compliance & Lifecycle**, **Automation & Activity**, plus a **Show All / Hide All** toggle), URL hash persistence, LibreNMS light & dark theme support, configurable caching (`NAUTOBOT_CACHE_TTL`), **Refresh**, **Open in Nautobot ↗**, and **Settings** deep links.
- **Device Overview Summary Widget** (`DeviceOverviewHook`) showing Status, Rack/U-position, Compliance, EoL, and Contact highlights right on the main LibreNMS **Device → Overview** page.
- **Per-Port `Nautobot Cable` Tab** (`PortTabHook`) on every LibreNMS port page with 3-card layout (**Cable + Tags**, **Connections** with clickable LibreNMS peer links, and an inline SVG **Lane Mapping** diagram supporting both **1:1 Direct** and **1x4 / 1xN Breakout** cables), **Vertical Cable Trace**, **WAN/ISP Circuit** context, **Port Intent vs. Live Drift**, and inline cable editing.
- **Fleet Overview (`Overview → Plugins → Nautobot — Overview`)** with Location, Role, and Tag filters.
- **In-Browser Admin Settings UI (`/plugin/nautobot/settings`)** with encrypted API token storage, live **Test Connection**, **Load Jobs from Nautobot** picker, GraphQL toggle, and per-module read & write switches (zero DB migrations required).

### 2. Physical Infrastructure, Rack Elevation, Photos & Contacts
- **Device KPI Summary:** Status, Role, Location, Rack, U-Position & Face, Hardware Model, Serial Number, Asset Tag, Platform & Software Version, and Tenant.
- **Rack Elevation SVG & Photos:** Inline SVG rack elevation highlighting the current device, plus securely proxied Device / Rack / Location photos from Nautobot Image Attachments (with direct Nautobot links for session-protected Nautobot 3 media).
- **Responsible & Contacts:** Escalation contacts from Device, Location, and Tenant scopes with clickable `mailto:` and `tel:` links.
- **Power / PDU, OOB Console & Virtual Chassis:** Displays connected PDU outlets (with draw), OOB console server ports, and Virtual Chassis stack members.

### 3. Cables, Breakout Fan-Out, Patch Panel Traces & LLDP/CDP Audit
- **Cables & Patch Panel Traces:** Live search/filter across cabled interfaces, separate clickable LibreNMS **Device** and **Port** links on both local and remote ends, and filtered patch-list exports (**CSV**, client-side **PNG**, and **PDF / Print**) for on-site hands.
- **Interactive Colored Cable Trace:** Vertical hop-by-hop trace diagram from `/api/dcim/interfaces/{id}/trace/` with clickable source, intermediate, and destination devices/ports, cable color/type/length/status badges, and clean incomplete-path indicators.
- **Nautobot 3.2 Breakout Cable Fan-Out:** Full support for `1x4` / `1xN` breakout cables via Nautobot 3.2's `terminations` / `/api/dcim/cables-to-cable-terminations/` model, rendering every branch (`B1`–`B4`, including `Unconnected` lanes) in both the Device Cable Trace SVG and Per-Port Lane Mapping SVG.
- **Per-Side Cable Labels (Side A & Side B):** Supports identical or distinct labels on each end of a cable. Documenting only one side automatically mirrors it to both sides via native `Cable.label`; entering distinct Side A and Side B labels automatically provisions `label_a` and `label_b` Custom Fields on `dcim.cable` in Nautobot (zero manual setup).
- **LLDP / CDP vs. Nautobot Cable Audit:** Compares LibreNMS's live SNMP LLDP/CDP neighbor table (`links`) against documented Nautobot cables, flagging **Matched**, **Undocumented**, and **Mismatched** links. Collapsed by default (with **Show Ports / Hide Ports** toggle and search filter) for large multi-unit switch stacks, with **1-click `+ Document in Nautobot`** so connections stay documented even if a port later goes down and LLDP ages out.

### 4. WAN / ISP Circuits, Compliance, Lifecycle & Automation
- **WAN / ISP Circuits & Maintenances:** Displays terminated circuits with Circuit ID, Provider, Portal link, CIR / port speed, ISP Account #, NOC contact, and upcoming **Circuit Maintenance** notices (`nautobot-circuit-maintenance`).
- **Golden Config Compliance (`nautobot-golden-config`):** Overall and per-feature Compliant / Non-Compliant status with expandable Missing / Extra diff details and optional remediation job trigger.
- **Device Lifecycle Management (`nautobot-device-lifecycle-mgmt`):** Hardware End-of-Sale / End-of-Support (EoL) notices, Support Contracts, Software CVE Advisories, and Validated Software / Firmware Image Files (with Preferred Upgrade detection, size, and checksums).
- **Pending Approvals Banner (Nautobot 3.x):** Surfaces open Approval Workflows referencing the device.
- **Dynamic Groups & Config Context JSON:** Displays device Dynamic Groups and rendered/local Config Context JSON.
- **Nautobot Jobs, Notes & Change Log:** Shows active & recent Nautobot Jobs / Playbook history with log links, allowlisted Job triggers, Device Notes, and Change Log entries.
- **VPN Tunnels (Opt-in, Nautobot 3.x):** Displays IPsec / GRE / WireGuard VPN tunnel endpoints terminated on the device (disabled by default).

### 5. Fleet Sync / Drift Audit & Source-of-Truth Reconciliation
- **Fleet Audit:** Identifies **Monitoring Gaps** (Active in Nautobot, missing in LibreNMS — with **1-click `+ Add`** to LibreNMS), **Shadow Devices** (in LibreNMS, missing in Nautobot), **Live Drift** (Status, Serial, Primary IP, Software Version), **EoL Countdown** (`≤90d / 180d / 365d` + CSV export), **Compliance %**, and upcoming **Circuit Maintenances**.
- **1-Click Drift Push (`Push Live → Nautobot`):** Admins can push live LibreNMS **Serial** numbers and **Port Descriptions** directly into Nautobot from drift banners.

### 6. Opt-In Admin Write Mode (Strictly Read-Only for Non-Admins)
Disabled by default (`NAUTOBOT_ENABLE_WRITE_ACTIONS=false`) and enforced via LibreNMS Spatie admin roles (`admin` / `plugin.admin`), with granular per-module write toggles in Settings:
- **Cables & Terminations:** `+ Connect Cable` (Side A ↔ Side B Device/Patch Panel + Interface/Front Port/Rear Port), full inline **Edit Cable** (metadata, Side A/B labels, Side B reassignment, and per-branch **Connect / Change / Disconnect** on Nautobot 3.2 breakout lanes `B1`–`B4`), disconnect/delete cable, and 1-click LLDP cable documentation.
- **Device, Rack & Photos:** Inline Device Status switcher, Edit Rack / U-Position / Face / Serial / Asset Tag / Comments, and Upload / Delete Device, Rack, or Location photos.
- **Contacts:** Assign and unassign Contacts + Roles on the device.
- **WAN / ISP Circuits:** Edit circuit Status, CIR, and Description.
- **Notes, Custom Fields & Config Context:** Add Device Notes, inline-edit Custom Fields, and edit Local Config Context JSON.
- **Contracts & VPN Tunnels:** Edit Support Contracts (number, dates, comments) and VPN Tunnels (status, description).

### 7. Modular Toggles & Zero-Overhead Opt-Out
Every module can be enabled or disabled independently in the Settings UI or `.env` — disabled modules make **zero API calls**.

---

## Installation

Run as the `librenms` user from `/opt/librenms`:

```bash
composer config --global repositories.librenms-nautobot '{"type":"vcs","url":"https://github.com/paulierco/librenms-nautobot.git","no-api":true}'
./lnms plugin:add community/librenms-nautobot 1.27.4
```

Enable **nautobot** in LibreNMS **Plugins → Plugin Admin**, run plugin database migrations (because `./lnms plugin:add` does not run migrations automatically), then clear Laravel caches:

```bash
./lnms migrate
php artisan config:clear && php artisan view:clear && php artisan route:clear
```

> **Note on `./lnms validate`:** After running `./lnms migrate`, LibreNMS's `./lnms validate` reports `"extra migrations"` for this plugin's state tables (`nautobot_api_metrics`, `nautobot_api_samples`, `nautobot_suppression_state`, `nautobot_topology_state`, `nautobot_topology_events`, `nautobot_topology_meta`). This is expected, and as a result LibreNMS skips its schema structure check. If you previously ran `1.26.x` or `1.27.0`/`1.27.1`, the second migration (`2026_12_28_000002_import_legacy_json_state`) automatically imports and repairs legacy `owned.json` and `device-*.json` files and renames them to `.migrated`.

## Nautobot 2.x & 3.x Compatibility

Both REST mode and GraphQL Query Mode support **Nautobot 2.x and 3.x** (live-tested against Nautobot 3.2.x):
- Automatically adapts Nautobot 3 REST filter names, choice formats, IPAM primary-IP device lookup (`/api/ipam/ip-addresses/` → `/api/dcim/devices/?ip_addresses=`), and 3.2 breakout cable `terminations` / `cables-to-cable-terminations` (with Nautobot 2.x fallbacks).
- Automatically selects the matching GraphQL query version and falls back to REST seamlessly on error.

## Configuration (`/opt/librenms/.env` or Settings UI)

Configure via **Settings (`/plugin/nautobot/settings`)** or add to `/opt/librenms/.env` (a read-only Nautobot API token is sufficient unless Write Mode is enabled):

```dotenv
NAUTOBOT_URL=https://nautobot.example.com
NAUTOBOT_TOKEN=<your-read-only-nautobot-api-token>
# NAUTOBOT_WRITE_TOKEN=<optional-dedicated-write-token>  # Used only for POST/PATCH/DELETE when Write Mode is enabled

# Connection, TLS & Performance
# NAUTOBOT_VERIFY_SSL=false              # Set false for lab self-signed certificates
# NAUTOBOT_CA_BUNDLE=/etc/ssl/certs/internal-ca.pem      # Custom internal CA PEM bundle
# NAUTOBOT_TIMEOUT=8                     # HTTP timeout in seconds (2-30)
# NAUTOBOT_CONNECT_TIMEOUT=4             # TCP/TLS connect timeout in seconds (1-15)
# NAUTOBOT_CACHE_TTL=60                  # Cache TTL in seconds (0 to disable)
# NAUTOBOT_WEBHOOK_SECRET=               # Optional HMAC-SHA512 secret for POST /plugin/nautobot/webhook
# NAUTOBOT_PLUGIN_API_TOKEN=             # Optional Bearer-only read-only API token for /api/nautobot/v1/* (bypasses per-device permissions!)
# NAUTOBOT_USE_GRAPHQL=false             # Single-request GraphQL mode (auto-fallback to REST)
# NAUTOBOT_DEVICE_MAP='{"42":"core-sw01"}'

# Module Toggles (disabled modules make zero API calls)
# NAUTOBOT_ENABLE_CIRCUITS=true
# NAUTOBOT_ENABLE_CABLES=true
# NAUTOBOT_ENABLE_PORT_TAB=true
# NAUTOBOT_ENABLE_GOLDEN_CONFIG=true
# NAUTOBOT_ENABLE_LIFECYCLE=true
# NAUTOBOT_ENABLE_RACK_PHOTOS=true
# NAUTOBOT_ENABLE_CONTACTS=true
# NAUTOBOT_ENABLE_POWER_CONSOLE=true
# NAUTOBOT_ENABLE_NOTES_CHANGES=true
# NAUTOBOT_ENABLE_JOBS=true
# NAUTOBOT_ENABLE_SOFTWARE_IMAGES=true
# NAUTOBOT_ENABLE_APPROVALS=true
# NAUTOBOT_ENABLE_OVERVIEW_WIDGET=true
# NAUTOBOT_ENABLE_CONFIG_CONTEXT=true
# NAUTOBOT_ENABLE_VPN=false              # Opt-in Nautobot 3.x VPN Tunnels

# Opt-In Admin Write Mode (always read-only for non-admin users; requires RW token)
# NAUTOBOT_ENABLE_WRITE_ACTIONS=false
# NAUTOBOT_WRITE_CABLES=true
# NAUTOBOT_WRITE_DEVICE_RACK=true
# NAUTOBOT_WRITE_CONTACTS=true
# NAUTOBOT_WRITE_CIRCUITS=true
# NAUTOBOT_WRITE_NOTES_FIELDS=true
# NAUTOBOT_WRITE_CONTRACTS_VPN=true
# NAUTOBOT_ALLOWED_JOBS=                 # Comma-separated Nautobot Job UUIDs/names
# NAUTOBOT_GOLDEN_CONFIG_REMEDIATION_JOB= # Explicit job name/UUID for non-compliant Golden Config (must also be in NAUTOBOT_ALLOWED_JOBS)
```

## Device Matching Order

1. Explicit `NAUTOBOT_DEVICE_MAP` override (by LibreNMS `device_id` or `hostname` → Nautobot device name or UUID)
2. Exact LibreNMS `hostname`
3. Short `hostname` (stripping domain suffix, e.g. `switch0-7.bocsig` → `switch0-7`)
4. SNMP `sysName` (and short `sysName`)
5. Primary management IP address (Nautobot 3 IPAM lookup with Nautobot 2 `q` fallback)

## Alert Integration with Nautobot (Templates, Teams, Email, ServiceNow & AI)

Enrich any LibreNMS Alert Template with live (cache-backed) Nautobot Location, Rack/U-Position, Role, Maintenance status, Golden Config compliance, Support Contract, Responsible Contact, and Dependent Devices count:

```blade
@php
    $nb = \LibreNMS\Plugins\Nautobot\Services\NautobotDataService::alertContextForDeviceId((int) $alert->device_id);
@endphp
@if(!empty($nb['found']))
{{ $nb['text'] }}
@endif
```

For webhooks, ServiceNow, Microsoft Teams, or AI troubleshooting workflows:
- **Browser / session clients:** `GET /device/{device_id}/nautobot/alert-context` (LibreNMS session auth + `Gate::authorize('view', $device)`)
- **External headless clients (Bearer-only):** `GET /api/nautobot/v1/devices/{device_id}/alert-context` with `Authorization: Bearer <NAUTOBOT_PLUGIN_API_TOKEN>` (no session/CSRF; see API section below).

## Optional Artisan Automation Commands

```bash
# Pre-warm shared Fleet & Device caches in the background (ideal for cron on distributed installs):
php artisan nautobot:sync-cache --limit=250

# Sync Nautobot Maintenance-status devices into LibreNMS alert maintenance windows
# (concurrency-locked, aborts on truncated inventory or >max-changes, tracks ownership):
php artisan nautobot:sync-maintenance --hours=4 --expire-finished --max-changes=50 --dry-run

# Sync Nautobot Locations & GPS coordinates into LibreNMS devices (for Geographic Map).
# Turns on `override_sysLocation=1` via Device::setLocation() and records `nautobot_synced_location`
# in LibreNMS `devices_attribs` so subsequent Nautobot moves/renames update automatically without --force.
# To undo for a device: open Device -> Edit -> turn off "Override sysLocation" (override_sysLocation=0).
# The plugin sees the stored attribute with override=0 and leaves it off unless --force is given.
# (To have sync-locations manage the override again without --force, also delete the
# `nautobot_synced_location` attribute.) Conflicting engineer overrides are skipped unless --force is given.
php artisan nautobot:sync-locations --max-changes=50 --dry-run

# Sync Nautobot Device operational statuses (Planned / Staged / Maintenance / Decommissioning / Offline)
# into LibreNMS alert muting (disable_notify) — never unmutes manually muted devices.
# Shares the `sync-alerts` lock with `nautobot:sync-maintenance` (waits up to 60s, exits non-zero on timeout).
# Note: if a device is manually unmuted while still in a mute status, the next run mutes it again
# and records a new plugin-owned mute. Limitation: if an engineer unmutes and mutes again between
# two sync runs, the plugin cannot detect that transition.
php artisan nautobot:sync-status --unmute-active --max-changes=50 --dry-run

# Re-run legacy JSON state import (e.g. after repairing a corrupt owned.json or device-*.json file):
php artisan nautobot:import-legacy-state

# Record LLDP/CDP neighbor topology snapshots for drift history.
# LibreNMS discovers links every 6 hours by default; running hourly (0 * * * *) is safe
# because devices whose `last_discovered` timestamp has not changed are skipped automatically:
php artisan nautobot:record-topology --dry-run
# Example cron: 0 * * * * php /opt/librenms/artisan nautobot:record-topology
```

## Compatibility Matrix

| Component | Supported Versions | Notes |
|-----------|--------------------|-------|
| **LibreNMS** | `24.x` – `26.x` | CI integration tests run against **LibreNMS `26.9.0` (PHP `8.3`)** and **LibreNMS `master` (PHP `8.4`)** |
| **PHP** | `8.2`, `8.3`, `8.4` | Unit tests, lint & Blade checks run across all three in CI |
| **Nautobot** | `2.x` & `3.x` (live-tested on `3.2.x`) | Auto-adapts IPAM lookup, choice formats, GraphQL, and 3.2 breakout cable terminations |
| **Optional Nautobot Apps** | `nautobot-golden-config`, `nautobot-device-lifecycle-mgmt`, `nautobot-circuit-maintenance` | Auto-detected; zero errors if absent |

## Stateless Read-Only API & MCP Server (`/api/nautobot/v1/*`)

> **Security Warning:** `NAUTOBOT_PLUGIN_API_TOKEN` is **Bearer-only** (sessions are rejected with `401`). It **bypasses per-device LibreNMS permissions and grants read-only access to the entire fleet**. Treat it like a global-read credential and rotate it if exposed.

Browser session users continue to use `/device/{device}/nautobot/*` and `/plugin/nautobot/*` (enforcing `Gate::authorize('view', $device)` and `global-read`). Headless integrations use `/api/nautobot/v1/*` with `Authorization: Bearer <token>`:

- `POST /api/nautobot/v1/mcp` — standard **MCP JSON-RPC 2.0** (`initialize`, `ping`, notifications returning `202` empty body, `tools/list`, `tools/call`)
- `GET /api/nautobot/v1/mcp/tools` — lists all 12 read-only tool definitions
- `GET /api/nautobot/v1/devices/{device}` — normalized Nautobot device context (`404` for unknown device ID)
- `GET /api/nautobot/v1/devices/{device}/alert-context` — compact alert enrichment payload (`markdown`, `text`, structured fields)
- `GET /api/nautobot/v1/health` — API health metrics, circuit breaker state, adapter major version, and storage backend

### `curl` examples

```bash
export LNMS="https://librenms.example.com"
export NB_API_TOKEN="<your-NAUTOBOT_PLUGIN_API_TOKEN>"

# Alert enrichment payload for ServiceNow / Teams / webhooks
curl -fsS -H "Authorization: Bearer ${NB_API_TOKEN}" \
  "${LNMS}/api/nautobot/v1/devices/42/alert-context"

# MCP initialize & tools/list
curl -fsS -X POST "${LNMS}/api/nautobot/v1/mcp" \
  -H "Authorization: Bearer ${NB_API_TOKEN}" \
  -H "Content-Type: application/json" \
  -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{}}'

curl -fsS -X POST "${LNMS}/api/nautobot/v1/mcp" \
  -H "Authorization: Bearer ${NB_API_TOKEN}" \
  -H "Content-Type: application/json" \
  -d '{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"get_device_context","arguments":{"device_id":42}}}'
```

### MCP client configuration (HTTP / streamable JSON-RPC)

```json
{
  "mcpServers": {
    "librenms-nautobot": {
      "url": "https://librenms.example.com/api/nautobot/v1/mcp",
      "headers": {
        "Authorization": "Bearer <your-NAUTOBOT_PLUGIN_API_TOKEN>"
      }
    }
  }
}
```

(The legacy session-authenticated helper endpoints `GET /plugin/nautobot/mcp/tools` and `POST /plugin/nautobot/mcp/call` remain available for logged-in browser clients with CSRF protection.)

## Running Tests

```bash
find src config routes tests -name '*.php' -exec php -l {} +
php -d zend.assertions=1 -d assert.exception=1 tests/unit.php
php -d zend.assertions=1 -d assert.exception=1 tests/blade-compile.php
```
