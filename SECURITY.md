# Security Policy

## Supported Versions

| Version | Supported |
|---------|-----------|
| `1.20.x` | Yes |
| `< 1.18` | Upgrade to latest `1.x` |

## Security Model & Hardening Controls

- **Read-Only by Default:** All Nautobot write actions are disabled by default (`NAUTOBOT_ENABLE_WRITE_ACTIONS=false`).
- **Separate Read & Write Tokens:** Supports a dedicated `NAUTOBOT_WRITE_TOKEN` (encrypted at rest via Laravel `Crypt` in `plugins.settings`), ensuring `GET`, GraphQL, and media proxy calls only ever use the read-only token.
- **Granular RBAC & Device Authorization:** Every device route enforces LibreNMS `Gate::authorize('view', $device)`. Write routes require global admin or explicit Spatie permissions (`nautobot.write.<scope>`, `nautobot.write.*`, `nautobot.jobs`). Global Settings and API Health are strictly global-admin-only.
- **Safe Device Matching:** Ambiguous or low-confidence device matches block writes with `HTTP 409` until an admin explicitly pins the `device_id -> nautobot_uuid` binding.
- **Media Proxy SSRF & XSS Protection:** Enforces strict scheme + host + port origin matching, blocks HTTPS-to-HTTP downgrade, disables redirects, restricts to `/media/` and `/api/extras/image-attachments/`, allows only raster image MIME types (no SVG/HTML), and streams in 64 KB chunks capped at 8 MB.
- **Webhook Verification:** `POST /plugin/nautobot/webhook` requires constant-time HMAC-SHA512 verification (`X-Hook-Signature`) with `NAUTOBOT_WEBHOOK_SECRET`.
- **Write Audit Trail:** Every write action is logged in `storage/app/nautobot-audit/writes.jsonl` with user identity, timestamp, object UUID, sanitized before/after values, and result.

## Reporting a Vulnerability

Please report security issues privately via GitHub Security Advisories on `paulierco/librenms-nautobot` rather than opening a public issue. We aim to acknowledge reports within 48 hours and release fixes promptly.
