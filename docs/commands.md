# Scheduled commands

These commands are optional. Nothing runs until you schedule it.

Run them as the `librenms` user in `/opt/librenms`. **Always try `--dry-run` first.** It shows what would change without changing anything.

| Command | What it does |
|---|---|
| `nautobot:sync-maintenance` | Creates LibreNMS maintenance windows for devices in Maintenance |
| `nautobot:sync-status` | Mutes alerts for devices that are not in service |
| `nautobot:sync-locations` | Copies locations and map coordinates to devices |
| `nautobot:record-topology` | Records when neighbours appear or disappear |
| `nautobot:record-changes` | Records newly detected and no longer reported fleet issues for the Last 24 hours card |
| `nautobot:sync-cache` | Loads Nautobot data in advance so pages open faster |
| `nautobot:import-legacy-state` | Retries importing legacy JSON state files (`owned.json`, topology history, `doc-score.json`, and `trends.json`) into SQL tables |

The first three commands share these safety rules:

- They stop if Nautobot returns an incomplete list.
- They stop if more than 50 changes are planned. Change this with `--max-changes`.
- They skip names that match more than one LibreNMS device.
- `--force` turns off the first two rules. For locations, it also replaces ones set by hand.

## Maintenance windows

```bash
php artisan nautobot:sync-maintenance --hours=4 --expire-finished --dry-run
```

Each run renews the window for the number of hours given. Schedule it more often than that.
`--expire-finished` ends the window as soon as the device leaves Maintenance.

## Alert muting

```bash
php artisan nautobot:sync-status --unmute-active --dry-run
```

By default it mutes devices that are Planned, Staged, Maintenance, Decommissioning or Offline. Change the list with `--mute-statuses`.

With `--unmute-active`, alerts come back when the device becomes Active. **Mutes that existed before the plugin's are never removed.**

Good to know:

- If you unmute a device that is still in one of these statuses, the next run mutes it again.
- If you unmute and mute a device again between two runs, the plugin cannot tell and treats the mute as its own.
- A muted device that is deleted or renamed in Nautobot stays muted. The command lists it so you can decide.

## Locations

```bash
php artisan nautobot:sync-locations --dry-run
```

This turns on **Override sysLocation** for each device, so LibreNMS discovery does not change the location back. Locations set by hand are left alone.

To stop managing a device, turn off **Override sysLocation** on its Edit page.

## Neighbour history

```bash
php artisan nautobot:record-topology --dry-run
```

LibreNMS finds neighbours during discovery, every 6 hours by default. Running this hourly is enough. A neighbour counts as gone after two missed discoveries.

## Fleet change history

```bash
php artisan nautobot:record-changes --dry-run
```

Tracks new and no longer reported fleet reconciliation issues for the **Last 24 hours** card on the Fleet Overview. Run it hourly.

- The first run records all current issues as a baseline so nothing is shown as new on day one.
- An issue is marked no longer reported only after two consecutive runs without it, avoiding false alarms from a single bad poll.
- Runs abort without writing if Nautobot is unreachable, stale cached data is returned, the Devices list is truncated, or either side reports zero devices.
- Closed entries older than 90 days are deleted automatically.

## Faster pages

```bash
php artisan nautobot:sync-cache
```

This only helps if the data stays cached until the next run. If you run it every 30 minutes, set the cache time to more than 1800 seconds.

It loads 250 devices by default. Raise this with `--limit`.

Options:

- `--fleet-only` only refreshes the Fleet Overview cache. It does **not** rebuild the dynamic-group map.
- `--device=<id>` only refreshes a single LibreNMS device cache. It does **not** rebuild the dynamic-group map.
- Run the full `php artisan nautobot:sync-cache` command (without `--fleet-only` or `--device`) to rebuild the shared dynamic-group map (cached for 24 hours when complete).

## Example schedule

Save as `/etc/cron.d/librenms-nautobot` and remove what you do not need:

```cron
*/15 * * * * librenms cd /opt/librenms && php artisan nautobot:sync-maintenance --hours=4 --expire-finished >> logs/nautobot.log 2>&1
5-59/15 * * * * librenms cd /opt/librenms && php artisan nautobot:sync-status --unmute-active >> logs/nautobot.log 2>&1
20 * * * * librenms cd /opt/librenms && php artisan nautobot:record-topology >> logs/nautobot.log 2>&1
40 * * * * librenms cd /opt/librenms && php artisan nautobot:record-changes >> logs/nautobot.log 2>&1
30 2 * * * librenms cd /opt/librenms && php artisan nautobot:sync-locations >> logs/nautobot.log 2>&1
```

Check `/opt/librenms/logs/nautobot.log` now and then. Skipped devices and mutes that need your attention are listed there.
