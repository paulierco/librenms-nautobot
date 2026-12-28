# Security Policy

## Supported Versions

| Version | Supported |
|---------|-----------|
| `1.26.x` | Yes |
| `< 1.27` | Upgrade to `1.27.0` (adds DB state migrations, stateless Bearer-token API/JSON-RPC 2.0 MCP, async overview widget, scheduled topology snapshots, and runtime v2/v3 adapter wiring) |

## Security Model & Hardening Controls

- **Read-Only by Default:** All Nautobot write actions and Job triggers are disabled by default (`NAUTOBOT_ENABLE_WRITE_ACTIONS=false`).
- **Separate Read & Write Tokens + Encrypted Secrets:** Supports a dedicated `NAUTOBOT_WRITE_TOKEN` and `NAUTOBOT_WEBHOOK_SECRET`, both encrypted at rest via Laravel `Crypt` in `plugins.settings` and never echoed back into Settings HTML. `GET`, GraphQL, and media proxy calls only ever use the read-only token. Test Connection never sends the saved token to a different origin URL.
- **Granular RBAC, Object-Level Ownership & Fleet Permissions:** Every device route enforces LibreNMS `Gate::authorize('view', $device)`. Every object-scoped route (interfaces, cables, cable terminations, image attachments, contact associations, circuits, support contracts, VPN tunnels, and traces) verifies the target Nautobot UUID belongs to that device before reading or mutating (HTTP 403 otherwise). Fleet Overview, Site Documentation Packages, EoL CSV export, and fleet-wide integration API tools require admin or LibreNMS `global-read`. Write routes and Jobs require `enable_write_actions` plus global admin or explicit Spatie permissions (`nautobot.write.<scope>`, `nautobot.write.*`, `nautobot.jobs`).
- **Safe Device Matching:** Ambiguous, broken-pinned, or low-confidence device matches block writes and Job executions with `HTTP 409` until an admin explicitly pins the `device_id -> nautobot_uuid` binding.
- **Media Proxy SSRF & XSS Protection:** Enforces strict scheme + host + port origin matching, blocks HTTPS-to-HTTP downgrade, disables redirects, restricts to `/media/` and `/api/extras/image-attachments/`, allows only raster image MIME types (no SVG/HTML), and streams in 64 KB chunks capped at 8 MB.
- **CSV Formula Injection & Output Escaping:** All CSV exports neutralize leading `=`, `+`, `-`, `@`, `\t`, `\r` characters, and dynamic JS error messages escape HTML or use `textContent`.
- **Webhook Verification:** `POST /plugin/nautobot/webhook` requires constant-time HMAC-SHA512 verification (`X-Hook-Signature`) with `NAUTOBOT_WEBHOOK_SECRET`.
- **Session-Authenticated API Endpoints:** The `/device/{device}/nautobot/alert-context`, `/device/{device}/nautobot/api`, and `/plugin/nautobot/mcp/*` endpoints currently use LibreNMS session authentication and CSRF protection (intended for browser/session clients or internal proxies; for unauthenticated webhooks/external agents, place them behind an API gateway or dedicated token auth layer).
- **Complete Write Audit Trail:** Every write action (including cable metadata/terminations, photo upload/delete, contact assign/remove, circuits, custom fields, contracts, VPN tunnels, RMA, drift sync, bindings, and Jobs) is logged in `storage/app/nautobot-audit/writes.jsonl` with user identity, timestamp, object UUID, sanitized before/after values, and result.

## Reporting a Vulnerability

Please report security issues privately via GitHub Security Advisories on `paulierco/librenms-nautobot` rather than opening a public issue. We aim to acknowledge reports within 48 hours and release fixes promptly.
