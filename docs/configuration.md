# Configuration

Most settings are at **Nautobot — Overview → Settings**. You can also set them in `/opt/librenms/.env`.

**A value saved in Settings overrides the same value in `.env`.** After editing `.env`, run `php artisan config:clear`.

## Connection

| Variable | Default | Purpose |
|---|---|---|
| `NAUTOBOT_URL` | | Address of your Nautobot server |
| `NAUTOBOT_TOKEN` | | **Required.** Primary/read-only API token for all reads and Test Connection. If you only have one read-write token, put it here (writes fall back to it when `NAUTOBOT_WRITE_TOKEN` is blank). Leaving this empty leaves the plugin unconfigured even if `NAUTOBOT_WRITE_TOKEN` is set |
| `NAUTOBOT_WRITE_TOKEN` | | **Optional.** Separate token used only for `POST`/`PATCH`/`DELETE` writes. Does not replace `NAUTOBOT_TOKEN`; if empty, writes fall back to `NAUTOBOT_TOKEN` |
| `NAUTOBOT_VERIFY_SSL` | `true` | Check the TLS certificate. Turn off only in a lab |
| `NAUTOBOT_CA_BUNDLE` | | Path to your internal CA certificate (PEM) |
| `NAUTOBOT_TIMEOUT` | `8` | Request timeout in seconds (2–30) |
| `NAUTOBOT_CONNECT_TIMEOUT` | `4` | Connection timeout in seconds (1–15). `.env` only |
| `NAUTOBOT_CACHE_TTL` | `60` | How long to keep Nautobot data, in seconds (0–3600) |
| `NAUTOBOT_USE_GRAPHQL` | `false` | Load device data with fewer requests. Falls back to REST on errors |

Tokens saved in Settings are encrypted and never shown again.

## Device matching

`NAUTOBOT_DEVICE_MAP` links devices whose names differ. Use the LibreNMS device ID or hostname, and the Nautobot name or UUID:

```dotenv
NAUTOBOT_DEVICE_MAP='{"42":"core-sw01","192.168.1.1":"edge-rtr01"}'
```

For a single device, pinning it on its Nautobot tab is easier.

## Modules

Turn off what you do not use. A disabled module makes no Nautobot requests.

| Variable | Default | Shows |
|---|---|---|
| `NAUTOBOT_DEVICE_TAB` | `true` | The Nautobot device tab. `.env` only |
| `NAUTOBOT_ENABLE_OVERVIEW_WIDGET` | `true` | Summary on the device overview page |
| `NAUTOBOT_ENABLE_PORT_TAB` | `true` | Cable tab on port pages |
| `NAUTOBOT_ENABLE_CABLES` | `true` | Cables and traces |
| `NAUTOBOT_ENABLE_CIRCUITS` | `true` | Circuits and provider maintenance |
| `NAUTOBOT_ENABLE_RACK_PHOTOS` | `true` | Rack view and photos |
| `NAUTOBOT_ENABLE_CONTACTS` | `true` | Responsible contacts |
| `NAUTOBOT_ENABLE_POWER_CONSOLE` | `true` | Power and console connections |
| `NAUTOBOT_ENABLE_GOLDEN_CONFIG` | `true` | Configuration compliance |
| `NAUTOBOT_ENABLE_LIFECYCLE` | `true` | End-of-life dates, contracts and CVEs |
| `NAUTOBOT_ENABLE_SOFTWARE_IMAGES` | `true` | Approved software and image files |
| `NAUTOBOT_ENABLE_JOBS` | `true` | Job history |
| `NAUTOBOT_ENABLE_NOTES_CHANGES` | `true` | Notes and change log |
| `NAUTOBOT_ENABLE_CONFIG_CONTEXT` | `true` | Dynamic groups and config context |
| `NAUTOBOT_ENABLE_APPROVALS` | `true` | Pending approvals (Nautobot 3) |
| `NAUTOBOT_ENABLE_VPN` | `false` | VPN tunnels (Nautobot 3) |

## Editing

`NAUTOBOT_ENABLE_WRITE_ACTIONS` is the main switch and is off by default. When it is on, each area can be turned off separately.

| Variable | Area | Permission for non-admins |
|---|---|---|
| `NAUTOBOT_WRITE_CABLES` | Cables and port descriptions | `nautobot.write.cables` |
| `NAUTOBOT_WRITE_DEVICE_RACK` | Status, rack, serial, asset tag, photos | `nautobot.write.device_rack` |
| `NAUTOBOT_WRITE_CONTACTS` | Contacts | `nautobot.write.contacts` |
| `NAUTOBOT_WRITE_CIRCUITS` | Circuits | `nautobot.write.circuits` |
| `NAUTOBOT_WRITE_NOTES_FIELDS` | Notes, custom fields, config context | `nautobot.write.notes_fields` |
| `NAUTOBOT_WRITE_CONTRACTS_VPN` | Contracts and VPN tunnels | `nautobot.write.contracts_vpn` |

Admins can edit every enabled area. Other users need the permission shown, or `nautobot.write.*` for all areas. They can only edit devices they can already see.

> If you give a cable different labels on each end, the plugin creates two custom fields in Nautobot, `label_a` and `label_b`. The write token needs permission to do that.

## Jobs

Users can only run jobs you list. Write actions must also be on.

| Variable | Purpose |
|---|---|
| `NAUTOBOT_ALLOWED_JOBS` | Job names or UUIDs, separated by commas |
| `NAUTOBOT_GOLDEN_CONFIG_REMEDIATION_JOB` | The job offered on a non-compliant device. It must also be in the list above |

Admins can run listed jobs. Other users need `nautobot.jobs` or `nautobot.write.*`.

## Webhook

A webhook makes changes in Nautobot appear without waiting for the cache to expire.

1. Set `NAUTOBOT_WEBHOOK_SECRET`, or enter the secret in Settings.
2. In Nautobot, create a webhook that sends `POST` requests to `https://<librenms>/plugin/nautobot/webhook`.
3. Use the same secret there.

Unsigned or wrongly signed requests are rejected.

## Links and scoring

These are optional.

| Variable | Purpose |
|---|---|
| `NAUTOBOT_SERVICENOW_URL` | ServiceNow link on each device |
| `NAUTOBOT_AI_URL` | Link to your AI or investigation tool |
| `NAUTOBOT_CVE_EXPLOITED_CUSTOM_FIELD` | Name of a boolean custom field on Nautobot CVE objects marking known exploited CVEs (optional) |
| `NAUTOBOT_CONFIG_TEXT_ACCESS` | Who can view raw config context and Golden Config diff text: `admin` (default), `global_read`, or `all_viewers` |
| `NAUTOBOT_API_ALLOW_CONFIG_TEXT` | Allow Bearer API tokens without a user to read raw config text (`false` by default) |
| `NAUTOBOT_CUSTOM_LINKS` | Your own links, as JSON |
| `NAUTOBOT_DOC_WEIGHTS` | How much each category counts in the documentation score, as JSON |
| `NAUTOBOT_OWNERSHIP_MATRIX` | Which system owns each type of data, as JSON |
| `NAUTOBOT_STATUS_MATRIX` | How serious it is when a device answers but has this Nautobot status, as JSON. `.env` only |

Links can use `{hostname}`, `{short_hostname}`, `{ip}`, `{serial}`, `{location}`, `{device_id}` and `{nautobot_id}`:

```dotenv
NAUTOBOT_CUSTOM_LINKS='[{"label":"Wiki","url":"https://wiki.example.com/{hostname}"}]'
```

Score categories and their default weights:

```dotenv
NAUTOBOT_DOC_WEIGHTS='{"device_identity":20,"rack_placement":15,"cable_documentation":25,"device_ownership":10,"lifecycle":10,"management_addressing":10,"compliance_information":10}'
```

Status levels can be `ok`, `info`, `warning` or `danger`. Statuses you leave out keep their default:

```dotenv
NAUTOBOT_STATUS_MATRIX='{"planned":"warning","offline":"info"}'
```
