# Security Policy

## Supported Versions

| Version | Supported |
|---------|-----------|
| `1.27.2+` | Yes |
| `< 1.27.2` | Upgrade to `1.27.2` (fixes Bearer API route model binding, legacy mute ownership migration, `link_id` & Side A cable ownership checks, image proxy scoping, topology `last_discovered` gating, MCP JSON-RPC 2.0 compliance, explicit Golden Config remediation job, and fleet menu authorization) |

## Security Model & Hardening Controls

- **Read-Only by Default:** All Nautobot write actions and Job triggers are disabled by default (`NAUTOBOT_ENABLE_WRITE_ACTIONS=false`).
- **Separate Read & Write Tokens + Encrypted Secrets:** Supports a dedicated `NAUTOBOT_WRITE_TOKEN`, `NAUTOBOT_WEBHOOK_SECRET`, and `NAUTOBOT_PLUGIN_API_TOKEN`, all encrypted at rest via Laravel `Crypt` in `plugins.settings` and never echoed back into Settings HTML. `GET`, GraphQL, and media proxy calls only ever use the read-only token. Test Connection never sends the saved token to a different origin URL.
- **Granular RBAC, Object-Level Ownership & Fleet Permissions:** Every device route enforces LibreNMS `Gate::authorize('view', $device)`. Every object-scoped route (interfaces, cables, cable terminations, image attachments, contact associations, circuits, support contracts, VPN tunnels, and traces) verifies the target Nautobot UUID belongs to that device before reading or mutating (HTTP 403 otherwise). Fleet Overview, Site Documentation Packages, EoL CSV export, and fleet-wide integration API tools require admin or LibreNMS `global-read`. Write routes and Jobs require `enable_write_actions` plus global admin or explicit Spatie permissions (`nautobot.write.<scope>`, `nautobot.write.*`, `nautobot.jobs`).
- **Safe Device Matching:** Ambiguous, broken-pinned, or low-confidence device matches block writes and Job executions with `HTTP 409` until an admin explicitly pins the `device_id -> nautobot_uuid` binding.
- **Media Proxy SSRF & XSS Protection:** Enforces strict scheme + host + port origin matching, blocks HTTPS-to-HTTP downgrade, disables redirects, restricts to `/media/` and `/api/extras/image-attachments/`, allows only raster image MIME types (no SVG/HTML), and streams in 64 KB chunks capped at 8 MB.
- **CSV Formula Injection & Output Escaping:** All CSV exports neutralize leading `=`, `+`, `-`, `@`, `\t`, `\r` characters, and dynamic JS error messages escape HTML or use `textContent`.
- **Webhook Verification:** `POST /plugin/nautobot/webhook` requires constant-time HMAC-SHA512 verification (`X-Hook-Signature`) with `NAUTOBOT_WEBHOOK_SECRET`.
- **API Authentication (Session vs. Bearer-Only):** Web routes (`/device/{device}/nautobot/*`, `/plugin/nautobot/*`, `/plugin/nautobot/mcp/*`) use LibreNMS session authentication and CSRF protection with per-device `Gate::authorize('view', $device)` and `global-read` checks (including `/plugin/nautobot/image/{attachmentId}`, which verifies device/rack/location ownership for restricted users). Stateless `/api/nautobot/v1/*` routes (`mcp`, `mcp/tools`, `devices/{device}`, `devices/{device}/alert-context`, `health`) are **Bearer-only** using `NAUTOBOT_PLUGIN_API_TOKEN` (sessions are rejected with `HTTP 401`, and `SubstituteBindings` runs after auth so unauthenticated callers cannot probe device IDs). **Important:** the Bearer API token bypasses per-device LibreNMS permissions and grants read-only access to the entire fleet.
- **Complete Write Audit Trail:** Every write action (including cable metadata/terminations, photo upload/delete, contact assign/remove, circuits, custom fields, contracts, VPN tunnels, RMA, drift sync, bindings, and Jobs) is logged in `storage/app/nautobot-audit/writes.jsonl` with user identity, timestamp, object UUID, sanitized before/after values, and result.

## Reporting a Vulnerability

Please report security issues privately via GitHub Security Advisories on `paulierco/librenms-nautobot` rather than opening a public issue. We aim to acknowledge reports within 48 hours and release fixes promptly.
