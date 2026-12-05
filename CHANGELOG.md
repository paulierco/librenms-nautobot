# Changelog

## v0.2.0

- Added native LibreNMS **Per-Port `Nautobot Cable` Tab** (`NautobotPortTab` via `PortTabHook`) on every device port page:
  - **Cable Details & Tags** card (Type, Status badge, Label, Cable Type, Connected Lanes count, Color swatch, Length, and Tags).
  - **Connections** card (`1A → NB` ratio badge, Side A with lane count badge, Side B listing `B1..Bn` endpoints with connected links or orange `Not connected` pills).
  - **Lane Mapping** visual SVG diagram supporting both standard **1:1 Direct** cables and **1x4 / 1xN Breakout (Fanout)** cables (green `A1` block → solid green connected / dashed gray unconnected numbered lanes → `B1..Bn` blocks + endpoint labels).
  - Automatic multi-hop **Full Patch Panel / Cable Trace** card when the port traverses patch panels or front/rear ports.
  - Smart interface matching (`Gi1/0/1` ↔ `GigabitEthernet1/0/1`, `Eth52` ↔ `Ethernet52`, etc.) and direct **Open Cable in Nautobot ↗** deep link.

## v0.1.0

- Initial release of `community/librenms-nautobot`:
  - Native LibreNMS **Nautobot** device tab (`NautobotTab`) and **Overview → Plugins → Nautobot — Overview** fleet dashboard.
  - Physical & Operational context: Status (with non-Active warning banner), Role, Location, Rack / U-position / Face, Hardware Model, Serial, Asset Tag, Platform, Software Version, Tenant, Tags, Custom Fields, and OOB Console connections.
  - **WAN / ISP Circuits:** Circuit ID, Provider (ISP), local interface, CIR / port speed, provider account & NOC contact, ISP portal link, plus active/upcoming Circuit Maintenances (when `nautobot-circuit-maintenance` is installed).
  - **Cables & Patch Panel Traces:** Cabled interfaces list with cable color/label/type/length/endpoint and an on-demand interactive **Trace** button calling Nautobot's `/api/dcim/interfaces/{id}/trace/` endpoint.
  - **Golden Config Compliance:** Auto-detects `nautobot-golden-config`, displays overall & per-feature Compliant/Non-Compliant status, and expandable **Missing / Extra** config diff details.
  - **Device Lifecycle Management (DLM):** Auto-detects `nautobot-device-lifecycle-mgmt` and displays Hardware EoS/EoL notices, Support Contracts, and Software CVE advisories.
  - **Source-of-Truth Drift Check:** Highlights discrepancies between Nautobot and LibreNMS live polled status, serial number, primary management IP, and software version.
