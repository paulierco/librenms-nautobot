# LibreNMS Nautobot

A native LibreNMS plugin that pulls **Nautobot 2.x / 3.x Source-of-Truth context** directly into LibreNMS—focusing on operational, physical, compliance, and lifecycle data that SNMP polling cannot discover on its own (without duplicating VLANs, VRFs, IPAM, or BGP already in LibreNMS).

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

## Features

- **Native LibreNMS Device Tab (`Nautobot`) & Fleet Overview (`Overview → Plugins → Nautobot — Overview`):** Matches LibreNMS light & dark themes, with short configurable caching (`NAUTOBOT_CACHE_TTL`) and 1-click **Refresh** / **Open in Nautobot ↗** deep links.
- **Physical, Rack Elevation, Photos & Contacts:** Site / Location, **Rack + U-position + Face**, inline SVG **Rack Elevation**, securely proxied **Device / Rack / Location Photos** (from Nautobot Image Attachments), **Responsible & Contacts** (`mailto:` / `tel:` from Device/Location/Tenant), **Power / PDU** mapping, **OOB Console**, **Virtual Chassis peers**, **Custom Fields**, and **Recent Notes & Change Log**.
- **Golden Config Compliance (`nautobot-golden-config`):** Overall and per-feature **Compliant / Non-Compliant** badges with expandable **Missing / Extra** config diff details (auto-detected; gracefully skipped if the app isn't installed).
- **Device Lifecycle Management (`nautobot-device-lifecycle-mgmt`):** Hardware **End-of-Sale / End-of-Support (EoL)** notices, active/expired **Support Contracts**, and **Software CVE Advisories** (auto-detected).
- **WAN / ISP Circuits & Maintenances:** Terminated circuits on the device with Circuit ID, ISP name, CIR / port speed, ISP account number, NOC contact, portal link, and upcoming **Circuit Maintenance** notices (when `nautobot-circuit-maintenance` is installed).
- **Per-Port `Nautobot Cable` Tab (with Breakout Lane Mapping, Circuits & Drift):** Inside any LibreNMS Port page, view the port's Nautobot cable in a 3-card layout (**Cable + Tags**, **Connections** with clickable local LibreNMS peer links, and an inline SVG **Lane Mapping** diagram supporting both **1:1 Direct** and **1x4 / 1xN Breakout** fanout cables), plus **Port Intent vs. Live Drift**, **WAN/ISP Circuit** context, and multi-hop patch panel traces.
- **Cables, Interactive Patch Panel Traces & LLDP/CDP Audit:** Lists cabled interfaces with clickable local & peer LibreNMS links, cable color/type/length, **per-side Cable Labels (Side A & Side B)** with automatic single-side mirroring, filtered patch-list exports (**CSV / PNG / PDF**), on-demand hop-by-hop **Trace** (including **Nautobot 3.2 Breakout Fan-Out** diagrams), and a collapsible **LLDP / CDP vs. Nautobot Cable Audit** comparing live neighbors against documented cables with 1-click **`+ Document in Nautobot`**.
- **Opt-In Admin Write Mode (Read-Only for Non-Admins):** Granular per-module admin write toggles in Settings for connecting/editing/disconnecting cables (including individual **Nautobot 3.2 breakout branches `B1`–`B4`**), uploading/deleting device/rack/location photos, editing rack/U-position/serial/asset/status, assigning/removing contacts, editing circuits, custom fields, local config context JSON, contracts, VPN tunnels, and **1-click Drift Push** (`Push Live → Nautobot`).
- **In-Browser Settings UI + Test Connection & GraphQL Mode:** Configure Nautobot URL, encrypted API token, module toggles, device map, allowed jobs, and optional single-request **GraphQL Query Mode** from `/plugin/nautobot/settings` (or via `.env`), with a live **Test Connection** button.
- **Fleet Sync/Drift Audit, 1-Click Add Device, EoL Countdown & Maintenance Calendar:** Identifies **Monitoring Gaps** (Active in Nautobot, missing in LibreNMS — with a 1-click admin **+ Add** button), **Shadow Devices** (in LibreNMS, missing in Nautobot), **Live Drift**, **EoL Countdown** (`≤90d/180d/365d` + CSV export), **Compliance %**, and upcoming **Circuit Maintenances**.
- **VPN Tunnels (Opt-in, Nautobot 3.x):** Optionally display IPsec/GRE/WireGuard VPN tunnels terminated on a device (disabled by default; enable via Settings UI or `NAUTOBOT_ENABLE_VPN=true`).
- **Modular Enable/Disable Toggles:** Every major feature (Circuits, Cables, Per-Port Cable Tab, Golden Config, Device Lifecycle, Rack/Photos, Contacts, Power/Console, Notes/Changes, VPN Tunnels) can be toggled on or off in the Settings UI or `.env` — disabled modules make zero API calls.

## Installation

Run as the `librenms` user from `/opt/librenms`:

```bash
composer config --global repositories.librenms-nautobot '{"type":"vcs","url":"https://github.com/paulierco/librenms-nautobot.git","no-api":true}'
./lnms plugin:add community/librenms-nautobot 1.9.3
```

Enable **nautobot** in LibreNMS **Plugins → Plugin Admin**.

## Nautobot 2.x & 3.x Compatibility

Both REST mode and GraphQL Query Mode support **Nautobot 2.x and 3.x**. The plugin automatically uses Nautobot 3 filter names and cable-termination peer resolution (with 2.x fallbacks) and selects the right GraphQL query version (falling back to REST automatically on error).

## Configuration (`/opt/librenms/.env`)

Create a read-only API token in Nautobot (**User Profile → API Tokens**) and add to `/opt/librenms/.env`:

```dotenv
NAUTOBOT_URL=https://nautobot.example.com
NAUTOBOT_TOKEN=<your-nautobot-api-token>

# Optional:
# NAUTOBOT_VERIFY_SSL=false              # Set false for lab self-signed certificates
# NAUTOBOT_TIMEOUT=8                     # HTTP timeout in seconds
# NAUTOBOT_CACHE_TTL=60                  # Cache TTL in seconds (0 to disable)
# NAUTOBOT_USE_GRAPHQL=false             # Enable single-request GraphQL device loading (auto-fallback to REST)
# NAUTOBOT_DEVICE_MAP='{"42":"core-sw01"}'
# NAUTOBOT_ENABLE_CIRCUITS=true
# NAUTOBOT_ENABLE_CABLES=true
# NAUTOBOT_ENABLE_PORT_TAB=true
# NAUTOBOT_ENABLE_GOLDEN_CONFIG=true
# NAUTOBOT_ENABLE_LIFECYCLE=true
# NAUTOBOT_ENABLE_RACK_PHOTOS=true
# NAUTOBOT_ENABLE_CONTACTS=true
# NAUTOBOT_ENABLE_POWER_CONSOLE=true
# NAUTOBOT_ENABLE_NOTES_CHANGES=true
# NAUTOBOT_ENABLE_JOBS=true              # Active & recent Nautobot Jobs / Playbook history
# NAUTOBOT_ENABLE_SOFTWARE_IMAGES=true   # Validated Software & Firmware Image Files
# NAUTOBOT_ENABLE_APPROVALS=true         # Pending Nautobot 3 Approval Workflows banner
# NAUTOBOT_ENABLE_OVERVIEW_WIDGET=true   # Summary widget on main Device -> Overview page
# NAUTOBOT_ENABLE_CONFIG_CONTEXT=true    # Dynamic Groups & Config Context JSON viewer
# NAUTOBOT_ENABLE_VPN=false              # Opt-in Nautobot 3.x VPN Tunnels module
# NAUTOBOT_ENABLE_WRITE_ACTIONS=false    # Opt-in admin write actions (edit cables, status, notes; requires RW token)
# NAUTOBOT_ALLOWED_JOBS=                 # Optional comma-separated Nautobot Job UUIDs/names to allow triggering from device tab
```

Clear Laravel caches:

```bash
php artisan config:clear && php artisan view:clear && php artisan route:clear
```

## Device Matching Order

1. Explicit `NAUTOBOT_DEVICE_MAP` override (by LibreNMS `device_id` or `hostname` → Nautobot device name or UUID)
2. Exact LibreNMS `hostname`
3. Short `hostname` (stripping domain suffix, e.g. `switch0-7.bocsig` → `switch0-7`)
4. SNMP `sysName` (and short `sysName`)
5. Primary management IP address

## Optional Artisan Automation Commands

```bash
# Sync Nautobot Maintenance-status devices into LibreNMS alert maintenance windows:
php artisan nautobot:sync-maintenance --hours=4 --dry-run

# Sync Nautobot Locations & GPS coordinates into LibreNMS devices (for Geographic Map):
php artisan nautobot:sync-locations --dry-run

# Sync Nautobot Device operational statuses (Planned / Maintenance / Decommissioning / Offline) into LibreNMS alert muting:
php artisan nautobot:sync-status --dry-run
```

## Running Tests

```bash
find src config routes tests -name '*.php' -exec php -l {} +
php -d zend.assertions=1 -d assert.exception=1 tests/unit.php
php -d zend.assertions=1 -d assert.exception=1 tests/blade-compile.php
```
