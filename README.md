# LibreNMS Nautobot

A LibreNMS plugin that shows Nautobot data next to your live monitoring, and highlights where the two disagree.

**LibreNMS knows what is happening. Nautobot knows what should be happening.** This plugin puts both on the same page.

![Nautobot tab on a LibreNMS device](docs/screenshots/device-tab.jpg)

## What it does

| Where | What you get |
|---|---|
| **Device page** | A Nautobot tab with location, rack, contacts, cables, circuits, compliance and lifecycle |
| **Port page** | The documented cable, its far end, and differences from the live port |
| **Fleet overview** | Devices missing from either system, serial, IP and version mismatches, end-of-life dates |
| **Alerts** | Location, rack, contact and contract details in your alert templates |
| **Scheduled commands** | Copy maintenance windows, device status and locations from Nautobot, and record what changed |

It is **read-only by default**. Editing Nautobot from LibreNMS is optional and must be switched on.

## Requirements

- LibreNMS 26.9 or newer (tested on 26.9.0 and `master`)
- PHP 8.2 or newer
- Nautobot 2.x or 3.x (tested live on 3.2)
- A Nautobot API token with read access (if you only have one read-write token, use it as the Read-Only API Token / `NAUTOBOT_TOKEN`)

These Nautobot apps are optional. The plugin detects them and hides what is not installed:
Golden Config, Device Lifecycle Management, Circuit Maintenance.

## Install

Run as the `librenms` user in `/opt/librenms`:

```bash
composer config --global repositories.librenms-nautobot '{"type":"vcs","url":"https://github.com/paulierco/librenms-nautobot.git","no-api":true}'
./lnms plugin:add community/librenms-nautobot 1.31.0
./lnms migrate
php artisan config:clear && php artisan view:clear && php artisan route:clear
```

Then, in LibreNMS:

1. Enable **nautobot** in **Plugins → Plugin Admin**.
2. Open **Nautobot — Overview** from the plugins menu and click **Settings**.
3. Enter your Nautobot URL and **Read-Only API Token** (required for all reads and Test Connection; if you only have one read-write token, paste it here), then click **Test Connection**.
4. Open any device and select the **Nautobot** tab.

To upgrade, run the same commands with the new version number (including `./lnms migrate` to apply any new database tables):

> `./lnms validate` will report "extra migrations" for this plugin. This is expected. It also means LibreNMS skips its own database structure check.

## How devices are matched

The plugin looks for the Nautobot device in this order and stops at the first match:

1. A match you pinned on the device's Nautobot tab
2. The device map in Settings
3. Hostname
4. Hostname without the domain
5. SNMP sysName
6. Primary IP address

If a match is uncertain, the plugin still shows the data but blocks editing until an admin pins the right device.

## Who can see and change what

| User | Access |
|---|---|
| Normal user | The Nautobot tab, only on devices they can already see |
| Global read | All of the above, plus the fleet pages |
| Admin | Everything, including Settings and editing when enabled |

To allow editing:

1. Optionally add a separate least-privilege token with write access in **Write API Token** in **Settings** (it does not replace **Read-Only API Token**; if left blank, writes fall back to the primary token).
2. Turn on **Enable Write Actions**.
3. Choose which areas can be edited, such as cables, racks or contacts.

Changes are recorded in `storage/app/nautobot-audit/writes.jsonl`. The file keeps recent entries only, so back it up if you need a long history.

## Documentation

- [Configuration](docs/configuration.md): all settings, permissions, jobs and webhooks
- [Scheduled commands](docs/commands.md): syncing maintenance, status and locations
- [API, alerts and MCP](docs/api.md): alert templates, REST endpoints and AI agents
- [Changelog](CHANGELOG.md) · [Security](SECURITY.md) · [Contributing](CONTRIBUTING.md)

## Troubleshooting

| Problem | What to check |
|---|---|
| "Device not found" | Compare the names in both systems, or pin the device on its Nautobot tab |
| Editing is blocked | The match is uncertain. Pin the device first |
| Photos do not load | Some Nautobot 3 servers only show images to signed-in users. Use the direct link |
| Old data | Click **Refresh** on the page, or lower the cache time in Settings |
| Slow or failing requests | Open **API Health** from the fleet overview |

## License

[MIT](LICENSE)
