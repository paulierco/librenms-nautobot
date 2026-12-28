# API, alerts and MCP

## Alert templates

Add this to a LibreNMS alert template to include the device's location, rack, contact and contract:

```blade
@php
    $nb = \LibreNMS\Plugins\Nautobot\Services\NautobotDataService::alertContextForDeviceId((int) $alert->device_id);
@endphp
@if(!empty($nb['found']))
{{ $nb['text'] }}
@endif
```

Use `$nb['markdown']` instead of `$nb['text']` for Teams or similar tools.

## REST API

Use these endpoints from other systems, such as ServiceNow. Set the token in **Settings** or as `NAUTOBOT_PLUGIN_API_TOKEN`.

> **This token can read every device**, whatever the LibreNMS user permissions are. Store it like an admin password.

| Request | Returns |
|---|---|
| `GET /api/nautobot/v1/devices/{id}` | Everything the plugin knows about a device |
| `GET /api/nautobot/v1/devices/{id}/alert-context` | A short summary for alerts and tickets |
| `GET /api/nautobot/v1/health` | Connection status and response times |
| `GET /api/nautobot/v1/mcp/tools` | The list of MCP tools |
| `POST /api/nautobot/v1/mcp` | The MCP server, see below |

`{id}` is the LibreNMS device ID.

```bash
curl -H "Authorization: Bearer <token>" \
  https://librenms.example.com/api/nautobot/v1/devices/42/alert-context
```

A wrong or missing token returns `401`. An unknown device returns `404`.

## MCP server for AI agents

The plugin includes a read-only MCP server with 12 tools. It cannot change anything in LibreNMS or Nautobot.

```json
{
  "mcpServers": {
    "librenms-nautobot": {
      "url": "https://librenms.example.com/api/nautobot/v1/mcp",
      "headers": { "Authorization": "Bearer <token>" }
    }
  }
}
```

| Tool | Answers |
|---|---|
| `get_device_context` | What is this device, where is it, and who is responsible? |
| `get_device_documentation_drift` | How does the documentation differ from reality? |
| `get_interface_intent` | What should be connected to its ports? |
| `get_cable_trace` | Where does this cable go? |
| `get_circuit_context` | Which circuits end here? |
| `get_device_lifecycle` | Is it supported, and does it have known vulnerabilities? |
| `get_compliance_status` | Is its configuration compliant? |
| `get_redundancy_issues` | Where are the single points of failure? |
| `get_location_inventory` | What is at this site? |
| `get_monitoring_gaps` | What is in Nautobot but not monitored? |
| `get_undocumented_devices` | What is monitored but not in Nautobot? |
| `get_site_documentation_score` | How complete is the documentation for each site? |
