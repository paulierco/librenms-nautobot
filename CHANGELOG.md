# Changelog

## v0.1.0

- Initial release of `community/librenms-nautobot`:
  - Native LibreNMS **Nautobot** device tab (`NautobotTab`) and **Overview → Plugins → Nautobot — Overview** fleet dashboard.
  - Physical & Operational context: Status (with non-Active warning banner), Role, Location, Rack / U-position / Face, Hardware Model, Serial, Asset Tag, Platform, Software Version, Tenant, Tags, Custom Fields, and OOB Console connections.
  - **WAN / ISP Circuits:** Circuit ID, Provider (ISP), local interface, CIR / port speed, provider account & NOC contact, ISP portal link, plus active/upcoming Circuit Maintenances (when `nautobot-circuit-maintenance` is installed).
  - **Cables & Patch Panel Traces:** Cabled interfaces list with cable color/label/type/length/endpoint and an on-demand interactive **Trace** button calling Nautobot's `/api/dcim/interfaces/{id}/trace/` endpoint.
  - **Golden Config Compliance:** Auto-detects `nautobot-golden-config`, displays overall & per-feature Compliant/Non-Compliant status, and expandable **Missing / Extra** config diff details.
  - **Device Lifecycle Management (DLM):** Auto-detects `nautobot-device-lifecycle-mgmt` and displays Hardware EoS/EoL notices, Support Contracts, and Software CVE advisories.
  - **Source-of-Truth Drift Check:** Highlights discrepancies between Nautobot and LibreNMS live polled status, serial number, primary management IP, and software version.
