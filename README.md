# LibreNMS Nautobot

A native LibreNMS plugin that pulls **Nautobot 2.x Source-of-Truth context** directly into LibreNMS—focusing on operational, physical, compliance, and lifecycle data that SNMP polling cannot discover on its own (without duplicating VLANs, VRFs, IPAM, or BGP already in LibreNMS).

## Features

- **Native LibreNMS Device Tab (`Nautobot`) & Fleet Overview (`Overview → Plugins → Nautobot — Overview`):** Matches LibreNMS light & dark themes, with short configurable caching (`NAUTOBOT_CACHE_TTL`) and 1-click **Refresh** / **Open in Nautobot ↗** deep links.
- **Physical & OOB Context:** Site / Location, **Rack + U-position + Face**, Device Role, Status (with warning banner when `Maintenance` / `Staged` / `Decommissioning`), Manufacturer/Model, Serial, Asset Tag, Tenant, Tags, **Custom Fields**, and **OOB Console Server** connections.
- **Golden Config Compliance (`nautobot-golden-config`):** Overall and per-feature **Compliant / Non-Compliant** badges with expandable **Missing / Extra** config diff details (auto-detected; gracefully skipped if the app isn't installed).
- **Device Lifecycle Management (`nautobot-device-lifecycle-mgmt`):** Hardware **End-of-Sale / End-of-Support (EoL)** notices, active/expired **Support Contracts**, and **Software CVE Advisories** (auto-detected).
- **WAN / ISP Circuits & Maintenances:** Terminated circuits on the device with Circuit ID, ISP name, CIR / port speed, ISP account number, NOC contact, portal link, and upcoming **Circuit Maintenance** notices (when `nautobot-circuit-maintenance` is installed).
- **Per-Port `Nautobot Cable` Tab (with Breakout Lane Mapping):** Inside any LibreNMS Port page, view the port's Nautobot cable in a 3-card layout (**Cable + Tags**, **Connections** with `Side A` / `Side B`, and an inline SVG **Lane Mapping** diagram supporting both **1:1 Direct** and **1x4 / 1xN Breakout** fanout cables, plus multi-hop patch panel traces).
- **Cables & Interactive Patch Panel Traces:** Lists cabled interfaces with cable label, color, type, length, and remote endpoint, plus an on-demand **Trace** button that renders the full hop-by-hop patch-panel path from Nautobot's `/api/dcim/interfaces/{id}/trace/` API.
- **Intent vs. Live Drift Check:** Flags mismatches between Nautobot and LibreNMS for operational status, serial number, primary management IP, and software version.

## Installation

Run as the `librenms` user from `/opt/librenms`:

```bash
composer config --global repositories.librenms-nautobot '{"type":"vcs","url":"https://github.com/paulierco/librenms-nautobot.git","no-api":true}'
./lnms plugin:add community/librenms-nautobot 0.2.0
```

Enable **nautobot** in LibreNMS **Plugins → Plugin Admin**.

## Configuration (`/opt/librenms/.env`)

Create a read-only API token in Nautobot (**User Profile → API Tokens**) and add to `/opt/librenms/.env`:

```dotenv
NAUTOBOT_URL=https://nautobot.example.com
NAUTOBOT_TOKEN=<your-nautobot-api-token>

# Optional:
# NAUTOBOT_VERIFY_SSL=false              # Set false for lab self-signed certificates
# NAUTOBOT_TIMEOUT=8                     # HTTP timeout in seconds
# NAUTOBOT_CACHE_TTL=60                  # Cache TTL in seconds (0 to disable)
# NAUTOBOT_DEVICE_MAP='{"42":"core-sw01"}'
# NAUTOBOT_ENABLE_CIRCUITS=true
# NAUTOBOT_ENABLE_CABLES=true
# NAUTOBOT_ENABLE_GOLDEN_CONFIG=true
# NAUTOBOT_ENABLE_LIFECYCLE=true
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

## Running Tests

```bash
find src config routes tests -name '*.php' -exec php -l {} +
php -d zend.assertions=1 -d assert.exception=1 tests/unit.php
php -d zend.assertions=1 -d assert.exception=1 tests/blade-compile.php
```
