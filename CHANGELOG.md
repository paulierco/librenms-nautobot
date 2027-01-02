# Changelog

## v1.31.0 (2027-01-02)

### Added
- **Lazy Read-Only Port Check Tab (`#nb-ports`):** Added `PortCheckService`, `GET /device/{device}/nautobot/port-check`, faceplate visualization, honest summary titles, formula-safe CSV export (returning HTTP `502` JSON when a check fails instead of a header-only CSV), and fixed-query bulk LibreNMS loading (`load_queries=7` / `total_queries=32` across 500 ports with VLANs, LAGs, and LLDP links) (PR #20).
- **Safe LLDP Cable Updates:** Added **Update in Nautobot** for mismatched LLDP cables with pinned-hostname peer resolution, Nautobot 3.2+ flat `depth=1` termination wrapping, and automatic `<3.2` version gating (PR #19).
- **Guided Resolve Device MVP:** Added guided next steps for LLDP not-found peers alongside Create Device hardening (Nautobot 2.x IPAM address lookup, paginated case-insensitive duplicate checks, numbered switch/AOS role inference, and hardened `safeActionUrl()`) (PR #18).
- **Settings Menu Entry:** Added a direct **Settings** entry to the plugin menu (PR #17).

### Fixed
- **Port Comparison Accuracy & Honest Checks:** Fixed interface matching (same-type only, numeric-only exact, fail closed on ambiguity), optical sensor boundary/direction matching and `-18`/`-25` RX-only defaults, strict non-substring peer matching, `ports_vlans` tagged/untagged split and `mode`, `"Not seen"` display for documented cables without LLDP on up ports, and empty `ifName` fallback to `ifDescr` (PR #20).
- **Real LAG Columns, `depth=1` Peers & Query Flags:** Queried LibreNMS `ports_stack` using real `low_port_id`/`high_port_id` columns in both directions (requiring parent `ifType = ieee8023adLag`), bulk-resolved `depth=1` peer names with repeated `id=` query params before `reconcilePort()`, shared `NautobotDataService::resolveLldpPeerAlias()` across LLDP audit, port page, and Port check (with bulk O(1) `remoteDevice`/`LOWER(sysName)` preloads), guarded one-sided VLAN/LAG/Mode comparisons when LibreNMS has no `ports_vlans` or LAG data for the device (including `tagged`/`tagged-all`), and marked matched ports unchecked whenever `vlans_ok`, `lag_ok`, or `links_ok` fails so titles never falsely claim `"All ... match"` (PR #20).
- **Embedded URL Query Strings:** Fixed `NautobotClient::get()` to omit the second argument when `$query === []` so Laravel/Guzzle preserves embedded query strings in `$url` (PR #20).
- **LLDP Feedback & IP Peers:** Added inline LLDP cable document feedback and safe IP neighbor alias resolution (PR #16, PR #19).
- **Hook Authorization:** Resolved the authenticated user via `?Authenticatable` in plugin hook `authorize()` (PR #17).

### Changed
- **API Token Documentation:** Clarified that the **Read-Only API Token** is mandatory for all reads and Test Connection in the Settings UI and docs (PR #15).

### Upgrade
- No new database migrations (same schema as `v1.30.1`).
- Run `./lnms plugin:add community/librenms-nautobot 1.31.0` and `php artisan config:clear && php artisan view:clear && php artisan route:clear`.

## v1.30.1 (2027-01-02)

### Fixed
- **Old-Server Cache Validation:** Validated cached `baseUrl` via `NautobotDataService::cachedMatchesBaseUrl()` on fresh and `.stale` caches across device, fleet, overview widget, alert context, API Health, and all `forPort()` return paths (including non-success results, which now store `baseUrl`) (PR #13).
- **Same-Origin URL Cache Invalidation:** Triggered full cache invalidation (including `nautobot.version.*` / `nautobot.apps.*`) and `host_ver` bump on same-origin/path URL changes, not only origin changes (PR #13).
- **URL-Change & Blank-URL Token Guards:** Allowed `clear_token` on origin change; gave non-empty `token`/`write_token` precedence over `clear_token`/`clear_write_token` in `SettingsStore::save()`; closed blank-URL origin-change and two-save token-reuse bypasses (including when `.env` `NAUTOBOT_URL` is empty); and removed `required` from `#nb-url` so falling back to `.env` `NAUTOBOT_URL` works in the browser (PR #13).

### Changed
- **Settings URL & Token Messaging:** Clarified `"Settings were not saved."` error and save confirmation messages for `.env` `NAUTOBOT_TOKEN` / `NAUTOBOT_WRITE_TOKEN` behavior, and added an inline helper under the **Nautobot Base URL** field explaining `.env` fallback and origin-change token rules (PR #13).

### Upgrade
- No new database migrations (same schema as `v1.30.0`).
- Run `./lnms plugin:add community/librenms-nautobot 1.30.1` and `php artisan config:clear && php artisan view:clear && php artisan route:clear`.

## v1.30.0 (2027-01-02)

### Added
- **Shared Device Resolver (`LocalDeviceResolver`):** Unified matching order across sync commands, webhooks, and fleet audit (pinned UUID → device map → exact hostname → exact sysName → short name) with zero DB queries inside `buildFleetAudit()` (PR #6, PR #7).
- **Per-Command Run Health (`nautobot_task_runs`):** Dedicated table recording run status, counts, errors, and last success across scheduled commands for API Health (PR #9).
- **Scoped ID-Based Exceptions:** Accepted exceptions now store `target_type`/`target_id`, enforce strict server-side validation (`422` on invalid/incompatible/ambiguous targets), expire at end-of-day in the LibreNMS timezone, and show hidden counts linking to `#nb-exceptions` (PR #8).
- **DB-Backed Documentation & Compliance History:** Added tables `nautobot_doc_exceptions`, `nautobot_doc_monthly`, and `nautobot_compliance_trends` with transactional legacy JSON import and API Health warnings for missing migrations or damaged JSON files (PR #8).
- **Config Text Access Control Settings:** Added `config_text_access` (`NAUTOBOT_CONFIG_TEXT_ACCESS`, default `admin`) and `api_allow_config_text` (`NAUTOBOT_API_ALLOW_CONFIG_TEXT`, default `false`) to control raw config and Golden Config diff visibility (PR #8).
- **Optional KEV Custom Field:** Added `cve_exploited_custom_field` (`NAUTOBOT_CVE_EXPLOITED_CUSTOM_FIELD`, empty by default) to replace free-text CVE description guessing (PR #7).
- **Fleet Notice & Resilience States:** Added distinct UI notices for 15s time-limit exhaustion, dataset errors, and `stale_partial` refreshes, plus section-level fetch states and dynamic-group status messages (PR #9, PR #10, PR #11).

### Changed
- **Honest Documentation Scores & Unified Work Queue:** Unmeasured categories return `null` instead of `0`/`100`, removed `platform_software` fallbacks, inherited virtual chassis IP/rack across siblings, excluded passive/inactive/accepted devices from rack/IP denominators (returning `100` when all eligible devices are accepted and `null` when none are eligible), and unified the tile, queue, and `IssueHistoryStore` on `reconciliationQueue.items` with stable `issue_key`s, separate `total_items`/`device_count`, and `duplicate_serial`/`primary_ip_mismatch` categories (PR #8).
- **Nautobot 2/3 & Plugin API Requests:** Circuit maintenance now queries `/api/plugins/circuit-maintenance/maintenance/` and `circuitimpact/`; Nautobot 3 requests pass `exclude_m2m=false` via `NautobotV3Adapter::m2mQueryParams()` for CVEs, validated software, contracts, and interfaces; CVE and firmware campaigns match strictly by `software_version_id`; site contacts use `associated_object_type=dcim.location`; and photos include `dcim.rack` (PR #7).
- **15s Page Time Limits & Dynamic-Group Cache:** Added 15s page budgets to `fleetOverview()` and `overviewWidgetData()` (scheduled CLI runs remain uncapped). Fixed pagination caps stay in `truncatedDatasets` without marking fleet loads `partial`. `nautobot:sync-cache` builds the shared dynamic-group map outside the 15s per-device budget (cached 24h when complete, 5m when incomplete), while device pages only read the cache; updated `docs/commands.md` to note `--fleet-only` and `--device=<id>` do not rebuild it (PR #9, PR #10, PR #11).
- **Maintenance Renewals & Zero-Device Guards:** `nautobot:sync-maintenance` counts only new and ended windows against `--max-changes` (renewals always run and are reported separately). `sync-status` and `sync-locations` abort when Nautobot returns zero devices even with `--force` (PR #6, PR #7).

### Fixed
- **Duplicate Names, Wildcards & Ambiguity:** Sync commands skip ambiguous duplicate Nautobot-to-LibreNMS matches (pinned UUID wins) without altering `disable_notify` or active `[Nautobot Auto]` windows; SQL `LIKE` wildcards (`\`, `%`, `_`) are escaped across lookups and multi-match queries fail closed instead of returning the first row (PR #6).
- **Stack Member RMA, LLDP Cables, Audit & Alerts:** RMA updates target exact virtual chassis members with live serial verification (`409` on mismatch) and partial-failure reporting; LLDP cable creation requires `write_safe` on both ends, complete interface lists, and exact matches; `WriteAuditStore` sanitizes UTF-8, flags `audit_saved: false` on persistence failures, and records real `before` values; alert context reads `ui_url` and fixes double `U` prefixes (PR #6).
- **Slow/Down Nautobot Resilience & Partial Loads:** Circuit breaker opens on connection/DNS/TLS errors (skipping only shortened-budget timeouts), alert context checks `fresh → .stale → network`, rejected pagination `next` URLs fail safely, port cache is versioned with `interface_list_failed`, all 7 CLI commands check live `isEnabledFresh()`, topology peer sets are deduplicated/sorted and widened to `TEXT` (fixing false `Peer changed` events >255 chars), mid-list HTTP 404s are treated as partial, permanent first-page 400/5xx on optional endpoints during uncapped CLI runs do not pin cache at 30s, complete fleet snapshots are preserved on partial refreshes, and `nautobot:sync-cache` records `ok = false` on incomplete dynamic-group builds, stale fallbacks, or partial fleet loads (PR #9, PR #10, PR #11).
- **CVE, Stack Coverage & MCP:** Unlinked/missing-M2M CVEs are separated, missing CVSS stays `null`, `total_findings` is recorded before slicing to 50, matching any stack member covers the whole stack as one monitoring gap check, fleet audit uses a strict two-pass partition, and MCP `get_circuit_context` recalculates `active` live (PR #7, PR #8).

### Security
- **Write Redirect Protection:** `NautobotClient::patch()`, `post()`, `postMultipart()`, and `delete()` set `allow_redirects => false` and reject any 3xx response without leaking tokens; `testConnection()` rejects cross-scheme/host redirects (PR #6).
- **Default Config Text Redaction:** `NautobotDataService::redactConfigText()` strips `config_context`, `local_config_context_data`, and Golden Config `actual`/`intended`/`missing`/`extra`/`diff` at response time without mutating cache across device tab, JSON API, MCP, fleet overview, and site package; defaults are `config_text_access=admin` and `api_allow_config_text=false` (PR #8).
- **Origin-Change Token Clear:** Changing the Nautobot URL/origin requires re-entering the token, clears `write_token`, and rotates `host_ver` cache keys (PR #9).

### Upgrade
- **Back up your database and `storage/app/`** (especially legacy JSON state files and `storage/app/nautobot-audit/writes.jsonl`) before upgrading.
- Run `./lnms migrate` and clear Laravel caches (`php artisan config:clear && php artisan view:clear && php artisan route:clear`). This release adds 5 migrations since `v1.29.0`:
  - `2027_01_01_000004_create_doc_and_compliance_tables.php` (creates `nautobot_doc_exceptions`, `nautobot_doc_monthly`, `nautobot_compliance_trends`, and imports legacy `doc-score.json` / `trends.json`)
  - `2027_01_01_000005_add_history_version_and_accepted_columns.php` (adds `calc_version` and `measured_categories` to `nautobot_doc_monthly`, and `accepted` to `nautobot_issues`)
  - `2027_01_01_000006_add_exception_target_columns.php` (adds `target_type` and `target_id` to `nautobot_doc_exceptions`)
  - `2027_01_01_000007_create_nautobot_task_runs_table.php` (creates `nautobot_task_runs`)
  - `2027_01_01_000008_widen_topology_peer_columns.php` (widens `nautobot_topology_state.peer` and `nautobot_topology_events.remote` to `TEXT`)
- Run a **full** `php artisan nautobot:sync-cache` (without `--fleet-only` or `--device`) after upgrading so the shared dynamic-group map is populated; device pages only read this cache.
- Review `config_text_access` (now `admin` by default) and `api_allow_config_text` (now `false` by default) if non-admin users or API tokens need raw configuration text or Golden Config diffs.
- If you previously relied on free-text KEV detection for CVEs, configure `cve_exploited_custom_field` (`NAUTOBOT_CVE_EXPLOITED_CUSTOM_FIELD`) explicitly.
- After upgrading, the first `nautobot:record-changes` run re-baselines legacy issue keys (`0 new, 0 gone`).

## v1.29.0 (2026-12-30)

### Added
- Last 24 hours: the fleet overview shows which problems are new and which are no longer reported. Needs the new hourly command `nautobot:record-changes`.
- Impact box on the device tab: circuits, cables and connected devices affected if the device goes offline. It says so when Nautobot data could not be loaded.

### Changed
- The fleet overview no longer repeats the Firmware, CVE and Spare Planning tables. They stay on their own pages.

### Fixed
- The work queue showed empty device names for serial and firmware mismatches, and no link or IP address for monitoring gaps.

### Upgrade
- Run `./lnms migrate`. This version adds the table `nautobot_issues`.
- Add the hourly `nautobot:record-changes` line from `docs/commands.md` to your cron file. Without it, the card stays empty.
- The first run only saves the starting point, so nothing is shown as new at first.

## v1.28.0 (2026-12-29)

### Changed
- **UI Refresh (PR #3):** Consolidated all page styles into one shared stylesheet (`resources/views/partials/_styles.blade.php`) with light/dark color tokens, replacing the separate inline `<style>` blocks across the device tab, port tab, fleet pages, Settings, and API Health. Switched to underline tabs with synced `aria-selected`, quieter header with match-confidence pill, action-driven stat tile colors (zeros are no longer orange/red), soft labels and notices, neutral `code` chips, status stripe on device-tab table rows, and clearer empty/error states (with "Open Settings" for admins).

### Fixed
- **Spare Planning:** Fixed Spare Planning page and both counters reading a nonexistent key so regional plans, recommended spares, and shortages now display accurately.
- **API Health — Installed Nautobot Apps:** Read installed apps from `nautobot-apps` (the key Nautobot sends) instead of `installed_apps`.

## v1.27.6 (2026-12-29)

- New, shorter README. Details moved to `docs/`.
- Fixed `NAUTOBOT_STATUS_MATRIX`, which had no effect. Unknown values are now ignored and logged.

## v1.27.5 (2026-12-28)

### Fixed (Bug Fixes Only)
- **Lock Error Reporting:** `SuppressionStateStore::acquireLock()` now distinguishes `'busy'` locks from unopenable lock directories/files (`'io'`) and records the lock path (`lastLockErrorKind()`, `lastLockPath()`, `formatLockFailure()`). Unopenable locks now fail immediately with the lock path and an owner/permissions hint (exiting non-zero across `sync-status`, `sync-maintenance`, `sync-locations`, `sync-cache`, `record-topology`, and `withJsonLock()`), while busy locks continue to wait/timeout or skip as before.
- **Ambiguous Muted Devices:** `SyncStatusCommand::matchSingleDevice()` removes `limit(2)` and returns all `candidate_ids` when ambiguous. `sync-status` excludes ambiguous candidates from the `"Missing from Nautobot"` report and names any plugin-muted candidates in the ambiguous warning while leaving `disable_notify` unchanged.

## v1.27.4 (2026-12-28)

### Fixed (Bug Fixes Only)
- **`sync-locations` Override Ownership (`nautobot_synced_location`):** Stores the synced location name in LibreNMS's existing `devices_attribs` table so future moves/renames in Nautobot update automatically without `--force`, adopts matching 1.27.3 overrides without counting them as changes, skips engineer overrides, and does not fight engineers who turned `override_sysLocation` off. `--dry-run` never writes the attribute.
- **Persistent Legacy Uncertainty (`ownership_unknown`):** Removing `nautobot_maintenance` from a legacy row lacking `owned_by_status` (via `pruneExpiredMaintenance()` or `clearReason()`, in both SQL and JSON paths) now persists `ownership_unknown: true` inside `nautobot_status`. `recordMute()` preserves it, `computeClearOutcome()` refuses to unmute it, and it clears only when `disable_notify` is `0`.
- **Shared Alert Sync Lock & Row-Level Transactions:** `nautobot:sync-status` and `nautobot:sync-maintenance` now share the `sync-alerts` lock (waiting up to 60s before failing non-zero on timeout), wrap read-change-write paths in `DB::transaction()` with `lockForUpdate()`, protect the JSON fallback via the same lock, and save `nautobot_suppression_state` and `disable_notify` in the same transaction in `sync-status`.
- **Missing / Other-Status Muted Devices & Orphan Cleanup:** After a complete inventory (never truncated, even with `--force`), `nautobot:sync-status` warns per plugin-muted device not matched in Nautobot (deleted/renamed) and counts them in the summary without unmuting. Also warns and counts plugin-muted devices with statuses neither `Active` nor in the mute list, and deletes orphaned suppression rows whose LibreNMS device no longer exists.
- **MariaDB 10.11 Integration CI:** Added a `librenms-mariadb-integration` CI job running `tests/integration.php` against `mariadb:10.11` with a strict safety guard (`NAUTOBOT_CI_ALLOW_MYSQL=1` and exact DB name `librenms_nautobot_ci`, never under `/opt/librenms`).

## v1.27.3 (2026-12-28)

### Fixed (Bug Fixes Only)
- **Mute Ownership Semantics:** `nautobot_maintenance` tracks AlertSchedule windows only and no longer establishes `disable_notify` ownership or blocks unmuting. `manual_preexisting` is now decided when `nautobot_status` is first added (not from an existing maintenance-only row). Every `sync-status` run (with or without `--unmute-active`) drops `nautobot_status` whenever `disable_notify` is already `0` (for any status) and prunes expired `nautobot_maintenance` entries. Legacy 1.27.x rows containing both reasons without `owned_by_status` are preserved (never auto-unmuted) with a warning logged. `--dry-run` never writes to `nautobot_suppression_state`.
- **Non-Blocking Legacy Migration & Import Command:** Migration `2026_12_28_000002_import_legacy_json_state.php` now calls `StateTableHelper::resetCache()`, imports each file independently in a DB transaction with a SHA-256 marker (so repeat runs after failed renames never overwrite newer DB state), and logs rather than throws on unreadable/invalid/empty JSON or failed renames so `lnms migrate` cannot block LibreNMS core migrations. Added `php artisan nautobot:import-legacy-state` (exits non-zero if any file fails).
- **`sync-locations` Persistence & Safety Guards:** Assigns via `Device::setLocation($location, false, true)` and sets `override_sysLocation=1` (keeping `fixed_coordinates=1` only when Nautobot provides coordinates), skips conflicting `override_sysLocation=1` unless `--force`, reuses shared `SyncStatusCommand::matchSingleDevice()`, adds lock / truncation abort / `--max-changes` / `--force`, and counts only actual changes.
- **Topology `--limit` Count:** `RecordTopologyHistoryCommand` now counts only devices actually recorded against `--limit`, not devices skipped as unchanged.

## v1.27.2 (2026-12-28)

### Fixed (Bug Fixes & Security Hardening)
- **Bearer API Route Binding & Auth:** Added `Illuminate\Routing\Middleware\SubstituteBindings` after `NautobotApiAuth` on `/api/nautobot/v1/*` (fixing empty `{device}` model binding while preventing unauthenticated device ID probing) and removed the non-functional session fallback so `/api/nautobot/v1/*` is strictly Bearer-only (`401` on missing/invalid token or session-only calls).
- **Legacy Mute & Topology JSON Migration:** Added new migration `2026_12_28_000002_import_legacy_json_state.php` (without editing `2026_12_28_000001`) that idempotently imports `owned.json` (merging reasons and letting JSON's `manual_preexisting` win to repair 1.27.0/1.27.1 upgrades) and legacy `device-*.json` topology files, renaming each to `.migrated` only after a successful import. `SuppressionStateStore::recordMute()` / `clearReason()` / `evaluateClear()` no longer fall back to JSON on DB errors when the table exists; they log and fail safe so `SyncStatusCommand` leaves `disable_notify` unchanged.
- **Cable Termination `link_id` & Slot Validation:** `NautobotDataService::updateCableTermination()` now verifies `$linkId` belongs to `$cableId` via GET before any write request (returning `403` with zero writes on foreign `link_id`) and validates connector slot numbers against slots existing on the cable (`422` with zero writes).
- **`createCable` Side A Ownership:** `NautobotDataService::createCable()` now accepts `$lnmsDevice`, restricts Side A to `dcim.interface`, `dcim.frontport`, or `dcim.rearport`, and verifies Side A belongs to the matched Nautobot device (`403` with zero POSTs otherwise); Side B may remain on any peer device.
- **Image Proxy Object Check:** `GET /plugin/nautobot/image/{attachmentId}` now requires `SettingsStore::canViewFleet()` OR `?device=<id>` + `Gate::authorize('view', $device)` + verification that the attachment belongs to that device, its rack, or its location (`403` otherwise). Updated device tab photo URLs to pass `?device=<id>`.
- **Topology History False Disappearances:** Added `nautobot_topology_meta` storing `last_discovered` per device so `nautobot:record-topology` skips devices not re-discovered since the last snapshot. Removed exception swallowing in `collectLinksForDevice()` so DB errors skip and fail instead of reporting every neighbor missing. Changed `--limit` default to `0` (processes all enabled devices in `chunkById(200)` chunks).
- **MCP JSON-RPC 2.0 Conformance:** Defined explicit JSON Schemas for all 12 tools (`interface_id` string, `device_id` integer, `hostname`/`location` string, `required` set, empty `properties` encoded as `{}`), added `ping`, returned HTTP `202` with empty body for notifications (no `id`), returned HTTP `200` for JSON-RPC errors (`-32700`, `-32600`, `-32601`, `-32602`) and tool errors (`result.isError=true`), preserved HTTP `401` for auth errors, and read `serverInfo.version` from `NautobotServiceProvider::VERSION` (verified by `scripts/verify-release.php`).
- **Explicit Golden Config Remediation Job:** Removed regex job name guessing; added `golden_config_remediation_job` (`NAUTOBOT_GOLDEN_CONFIG_REMEDIATION_JOB`), showing the button only when explicitly configured AND in `allowed_jobs`, with a confirmation prompt naming the job and device.
- **Menu Authorization:** `NautobotMenu::authorize()` now checks `SettingsStore::canViewFleet($user)` instead of `auth()->user() !== null`.
- **Docs & Real Integration CI:** Updated `README.md` and `SECURITY.md` (Bearer-only warning, `./lnms migrate`, `nautobot:record-topology` schedule, expected `./lnms validate` extra-migrations message, tested LibreNMS versions). Added `tests/integration.php` exercising real HTTP kernel requests, SQLite migrations, `Http::fake()`, Artisan commands, and full admin/global-read/restricted page matrix across LibreNMS `26.9.0` (PHP `8.3`) and `master` (PHP `8.4`).

## v1.27.1 (2026-12-28)

### Fixed
- Fixed `NautobotDataService::overviewWidgetData()` calling `$this->matcher->match()` instead of `$this->matcher->find()` (caught by PHPStan CI).
- Fixed `librenms-integration` CI job creating `plugins/` directory before symlinking the plugin.

## v1.27.0 (2026-12-28)

### Added (Architectural Follow-ups)
- **Async Overview Widget:** Device → Overview widget now returns immediately from warm cache or renders a lightweight placeholder that lazy-loads `/device/{device}/nautobot/overview-widget` via AJAX with safe DOM rendering, preventing slow Nautobot responses from blocking LibreNMS page loads.
- **Scheduled Topology History Job:** Added `php artisan nautobot:record-topology` (`RecordTopologyHistoryCommand`) with concurrency locking, `--device=`, `--limit=`, and `--dry-run`. Web page views now call `TopologyHistoryStore::readOnly()` so refreshing during an outage never fabricates "Neighbor disappeared" events.
- **Stateless Bearer-Token API & JSON-RPC 2.0 MCP:** Added encrypted read-only `api_token` (`NAUTOBOT_PLUGIN_API_TOKEN` / Settings UI), `NautobotApiAuth` middleware (constant-time `hash_equals()` Bearer verification or session fallback), and stateless `/api/nautobot/v1/*` routes including a standard JSON-RPC 2.0 MCP endpoint (`POST /api/nautobot/v1/mcp` supporting `initialize`, `tools/list`, `tools/call`), `/api/nautobot/v1/devices/{device}/alert-context`, `/api/nautobot/v1/devices/{device}`, and `/api/nautobot/v1/health`.
- **Database State Migrations:** Added `database/migrations/2026_12_28_000001_create_nautobot_state_tables.php` (`nautobot_api_metrics`, `nautobot_api_samples`, `nautobot_suppression_state`, `nautobot_topology_state`, `nautobot_topology_events`) with `StateTableHelper`. `ApiMetricsStore`, `SuppressionStateStore`, and `TopologyHistoryStore` automatically use atomic SQL storage when migrated and fall back transparently to locked JSON files otherwise.
- **Dedicated Fleet Pages & UI Density Cleanup:** Split **Firmware Campaigns** (`/plugin/nautobot/firmware`), **CVE Exposure** (`/plugin/nautobot/security`), and **Spare Planning** (`/plugin/nautobot/spares`) into dedicated views with a shared `_subnav.blade.php` navigation bar, added a **Needs Action** executive summary at the top of Fleet Overview, and lifted `8–10px` micro-text across device and overview views to `≥ 11px`.
- **Real LibreNMS CI Job:** Added a `librenms-integration` GitHub Actions job that boots a real shallow-cloned LibreNMS instance, runs the SQLite migration, compiles all plugin Blade templates via Laravel's real Blade compiler, and verifies plugin routes register cleanly.

### Changed (Refactoring)
- **Domain Service Extraction:** Extracted `FiberDiagnosticsService`, `ResilienceService`, and `SecurityCampaignService` from `NautobotDataService` (delegating cleanly for full backwards compatibility).
- **Blade Partial Extraction:** Extracted device tab styles (`_styles.blade.php`) and scripts (`_scripts.blade.php`) from `resources/views/device/tabs/nautobot.blade.php` (3,191 → 1,792 lines).
- **Runtime v2/v3 Adapter Wiring:** Added `NautobotClient::detectVersion()` and `NautobotClient::adapter()` and wired `NautobotV2Adapter` / `NautobotV3Adapter` into `DeviceMatcher` (management IP fallback lookup) and `NautobotDataService` (cable termination patching and structured breakout checks). Exposed `adapter_major`, `api_token_enabled`, and `storage_backend` on the API Health payload.

### Tests
- Added Section 17 regression tests in `tests/unit.php` covering all architectural follow-ups and updated `tests/phpstan-stubs.php`.

## v1.26.0 (2026-12-28)

### Fixed (Critical Runtime Bugs)
- Added missing `NautobotDataService::buildDeviceContext()` and `buildFleetOverview()` aliases (and switched internal callers to `forDevice()` / `fleetOverview()`), fixing crashes in alert context, device JSON API, change impact, `nautobot:sync-cache`, and 11/12 read-only tool endpoints.
- Fixed mismatched context keys (`goldenConfig`, `circuits.maintenances`, `resilienceAudit`, `hardwareReplacement`, `lldpAudit`, `confidence`, `shadowDevices`, `ambiguousDevices`) across `formatAlertContext()`, `NautobotMcpController`, and the API Health Dashboard.
- Fixed `SyncMaintenanceCommand` timezone shift by passing explicit UTC ISO-8601 (`Z`) timestamps to LibreNMS `AlertSchedule::setStartAttribute()`/`setEndAttribute()`.
- Populated `devices` in `fleetOverview()` so offline Site Documentation Packages and `get_location_inventory` include full site inventories.
- Fixed `NautobotClient::resolveSameOriginNext()` doubling base URL path prefixes when Nautobot is hosted under a subpath (e.g. `/nautobot`).
- Excluded passive infrastructure roles (patch panels, PDUs, cabinets, racks, ODFs) from `monitoringGaps`.

### Security
- Enforced `enable_write_actions` and `checkWriteSafety()` on `runJob` (controller & service) and stopped the Golden Config button from blindly running `$allowedJobs[0]`.
- Added strict object-level device ownership verification across traces, cables, cable terminations, image attachments, contact associations, circuits, support contracts, VPN tunnels, and interface descriptions (returning HTTP 403 on cross-device UUID access).
- Restricted Fleet Overview, Site Documentation Packages, EoL CSV export, and fleet-wide tool endpoints to admin or LibreNMS `global-read` (`SettingsStore::canViewFleet()`).
- Closed all 9 missing write audit log entries (`update_cable_termination`, `upload_photo`, `delete_photo`, `assign_contact`, `remove_contact`, `update_circuit`, `update_fields`, `update_contract`, `update_vpn_tunnel`) and populated `before` snapshots.
- Encrypted `webhook_secret` at rest (`webhook_secret_encrypted`) and stopped echoing it into Settings HTML.
- Prevented Settings `testConnection` from sending saved tokens to a different origin URL.
- Escaped error messages in `port-cable.blade.php` using `textContent` (fixed XSS).
- Neutralized spreadsheet formula injection (`=`, `+`, `-`, `@`, `\t`, `\r`) across all PHP and JS CSV exports.
- Renamed queue "Approve" action to **Mark Reviewed** to reflect its actual audit-only behavior.

### Tests & CI
- Added `phpstan.neon` and a PHPStan CI job plus regression tests for every bug and security fix above.

## v1.25.0 (2026-12-12)

- Offline Site Packages, Spare Equipment Planning, Change Impact & Site Readiness.

## v1.24.0 (2026-12-12)

- Centralized Bulk Reconciliation Work Queue.

## v1.23.0 (2026-12-12)

- Configuration Ownership Matrix & Weighted Documentation Completeness Assessment.

## v1.22.0 (2026-12-12)

- Guided Hardware Replacement & Investigation Workflow.

## v1.21.1 (2026-12-12)

- Cable Documentation Confidence (Logical Adjacency vs Physically Verified) and Broken Binding State Machine & Virtual Chassis Member-Level Serial Reconciliation (`v1.21.0`).

## v1.20.1 (2026-12-10)

- Fix cable trace JS ReferenceError (`json is not defined`), following Fiber Optical Diagnostics, AI/MCP Read-Only API, Nautobot Adapters & 10k-Device Scale Tests (`v1.7.0`–`v1.20.0`).

## v1.6.4

- **Fixed Nautobot 3.2 Breakout Cable Branches (`cables-to-cable-terminations`):**
  - Queries Nautobot 3.2's exact through-model endpoint `/api/dcim/cables-to-cable-terminations/?cable=<uuid>&depth=1` and resolves `termination_type` + `termination_id` per connector (`B1..Bn`), fixing `Unconnected` placeholders on connected breakout lanes in both the Device **Cable Trace** fan-out diagram and the Per-Port **Nautobot Cable** Lane Mapping SVG.

## v1.6.3

- **Fixed `PortTabHook` Crash on LibreNMS 26.x (`IfOperStatus` BackedEnum):**
  - `NautobotDataService::detectPortDrift()` now safely unwraps PHP `BackedEnum` / `UnitEnum` values (e.g. `LibreNMS\Enum\IfOperStatus` on `Port->ifOperStatus` and `Port->ifAdminStatus`) instead of casting directly to `string`.

## v1.6.2

- **Clickable Local Interfaces (Left Side) in Cables & Circuits Tables:**
  - Local interface names (`1/1/1`, `1/1/5`, `1/2/1A`, etc.) on the left side of both **Cables & Patch Panel Traces** and **WAN / ISP Circuits** now link directly to that port's LibreNMS page (`/device/device=<id>/tab=port/port=<port_id>/`).

## v1.6.1

- **Separate Device & Port LibreNMS Links on Connected Endpoints:**
  - Clicking the peer **device name** (`switch0-1-primarie.bocsig`) now opens its LibreNMS **Device** page (`/device/device=<id>/`), while clicking the **port** (`2/49`) opens its LibreNMS **Port** page (`/device/device=<id>/tab=port/port=<port_id>/`) across the Cables table, vertical Cable Trace, and Breakout Fan-Out cards.

## v1.6.0

- **Nautobot-Style `+ Connect Cable` Form Directly in LibreNMS (Write Mode):**
  - Click **`+ Connect Cable`** in the **Cables & Patch Panel Traces** header to connect any uncabled local interface (Side A) to any remote Nautobot Device or Patch Panel (`Interface`, `Front Port`, or `Rear Port`, Side B), with Label, Cable Type, Color picker, Length/Unit, and Status — matching Nautobot's native Cable Connect workflow.
- **Resilient Cable `Edit` Button:**
  - Automatically falls back to extracting the Cable UUID from `cable_url` even if a cached device payload predates `cable_id`, ensuring the inline **Edit** button is always available on every cable row when Write Mode is enabled.

## v1.5.2

- **Clickable Local LibreNMS Peer Links in Cables Table & Cable Traces:**
  - Whenever a connected peer device/port exists in LibreNMS (e.g., `switch0-1-primarie.bocsig : 2/49`), it is now a direct clickable link straight to that peer's LibreNMS port (or device) page in **Cables & Patch Panel Traces**, in the vertical **Cable Trace** diagram, and in **Breakout Fan-Out** branch cards.

## v1.5.1

- **Nautobot 3.2 Breakout Fan-Out Cable Trace Diagram:**
  - `normalizeTrace()` and `traceInterface()` now preserve and resolve **all** Side B breakout branches (`B1..Bn`, including `Unconnected` slots) from Nautobot 3.2's `/trace/` and `/api/dcim/cables/` / `/api/dcim/cable-terminations/` responses, resolving missing peer device names automatically.
  - Renders Nautobot's visual **Breakout Fan-Out** diagram (trunk cable → angled SVG fan-out branches → side-by-side `B1..Bn` peer device cards + orange `Unconnected` slots + `Breakout fan-out — N branches` footer).
- **Fixed Missing `Edit` Button on Cable Rows in GraphQL Mode:**
  - Included `cable_id` in `normalizeGraphQlDeviceBundle()` so inline **Edit** buttons appear on cable rows when GraphQL Query Mode is enabled.

## v1.5.0

- **Per-Module Admin Write Controls (`Settings UI` & `.env`, always read-only for non-admin users):**
  - Under **Enable Write Actions (Admin Only)**, admins can now enable/disable write access independently per area: **Cables & Interface Descriptions**, **Device/Rack/Photos**, **Contacts**, **WAN/ISP Circuits**, **Notes/Custom Fields/Config Context**, and **Support Contracts & VPN Tunnels**.
- **Full Read-Write Support Across All Writable Modules:**
  - **Per-Port `Nautobot Cable` Tab:** Added inline **Edit Cable** panel directly inside the port tab.
  - **WAN / ISP Circuits:** Inline edit for Circuit Status, CIR (Kbps), and Description.
  - **Responsible & Contacts:** Remove (`×`) button to unassign Device-scoped contacts in Nautobot.
  - **Custom Fields & Local Config Context:** Inline edit for Device Custom Fields and `local_config_context_data` JSON.
  - **Support Contracts (DLM) & VPN Tunnels (Nautobot 3.x):** Inline edit for Contract number/end date and VPN Tunnel status/description.

## v1.4.0

- **Upload & Delete Photos Directly from LibreNMS (Write Mode):**
  - Upload photos (Device, Rack, or Location Image Attachments, up to 8 MB) directly from the **Rack Elevation & Photos** card via multipart `POST /api/extras/image-attachments/`, and delete photos with confirmation.
- **Edit Device & Rack Details Inline (Write Mode):**
  - Click **Edit Device / Rack** on the Device `Nautobot` tab header to modify **Rack** (auto-loaded from Nautobot Racks in that Location), **U-Position**, **Face** (`Front` / `Rear`), **Serial Number**, **Asset Tag**, and **Comments**.
- **Assign Support Contacts Inline (Write Mode):**
  - Click **+ Assign Contact** in **Responsible & Contacts** to assign any Nautobot Contact + Role directly to the device.
- **Job Picker in Settings UI:**
  - Click **Load Jobs from Nautobot** in `/plugin/nautobot/settings` to browse enabled Nautobot Jobs and add them to **Allowed Nautobot Jobs** with 1 click.

## v1.3.0

- **Opt-in Admin Write Mode (`enable_write_actions`, disabled by default):**
  - Enable via **Settings UI → Enable Write Actions (Admin Only)** or `NAUTOBOT_ENABLE_WRITE_ACTIONS=true` (requires a read-write Nautobot API token; every edit is logged in Nautobot's Change Log).
  - **Inline Cable & Interface Description Editor:** Edit a cable's Label, Interface Description, Cable Type, Color (hex picker), Length + Unit, and Status (`Connected` / `Planned` / `Decommissioning`) directly from **Cables & Patch Panel Traces**, disconnect/delete a cable with confirmation, or jump straight to Nautobot's termination editor.
  - **Quick Device Status Switcher:** Change a device's Nautobot status (`Active`, `Maintenance`, `Staged`, `Decommissioning`, `Failed`, `Offline`) right from the top **Status & Role** card.
  - **Add Nautobot Notes:** Post new device notes straight from LibreNMS into Nautobot's Notes & Change Log.

## v1.2.0

- **Filtered Patch List Export (`CSV`, `PNG`, `PDF / Print`) on Cables & Patch Panel Traces:**
  - Export either the full cable list or your **currently filtered view** with 1 click right next to the search box — built for sharing patch sheets with on-site / local hands.
  - **CSV:** Downloads `<device>-patch-list.csv` with Device, Location, Rack/U, Interface, Description, Cable, Color, Type/Length, and Connected Endpoint.
  - **PNG:** Renders a high-DPI patch sheet image (`<device>-patch-list.png`, 100% client-side via Canvas, zero external dependencies) with color dots and rack metadata — ready to paste into Teams/Slack/Email.
  - **PDF / Print:** Opens a clean printer-ready Patch Sheet (including any currently open Cable Trace diagram) and triggers Print / Save as PDF.

## v1.1.1

- **Fixed Sub-Tab URL Hash Under LibreNMS `<base href>`:**
  - `history.replaceState()` now preserves `window.location.pathname + window.location.search` before `#nb-<tab>` (e.g. `/device/42/nautobot#nb-connectivity`), so refreshing the page stays on the device & active sub-tab instead of jumping to `/`.

## v1.1.0

- **Redesigned Device `Nautobot` Tab Layout (Less White, Zero-Scroll Navigation):**
  - Added an instant **Sub-Tab Bar** (`Overview & Rack` · `Cables & Circuits` · `Compliance & Lifecycle` · `Automation & Activity` · `Show All`) with live count & failure badges (persisted in URL hash).
  - Replaced the flat all-white background with a subtle tinted canvas (`#eef2f7` light / `#22262b` dark), soft card shadows, accent KPI borders, and shaded card headers so every section stands out clearly.
  - Added a live **Search / Filter** box on **Cables & Patch Panel Traces** (`Filter interface, cable, or peer…`) to instantly locate patch-panel ports or connected devices.
- **GraphQL Circuit Cable Endpoint Fix:**
  - Enriches Nautobot 3 GraphQL cabled interfaces whose `connected_endpoint` is null (circuit terminations) from the already-fetched circuits list (zero extra API calls), so `1/1/1` and `1/1/2` display `ISP-A-DIA-0001 (A)` in GraphQL mode too.

## v1.0.1

- **Fixed Settings UI & 1-Click Add Device Admin Check on LibreNMS 26.x:**
  - Replaced legacy `$user->isAdmin()` (removed in LibreNMS 26.x) with `SettingsStore::isAdmin()` supporting Spatie `$user->hasRole('admin')`, `$user->can('plugin.admin')`, and legacy `$user->level >= 10`.
  - Added a direct **Settings** button right on the Device `Nautobot` tab header (next to **Fleet Overview**) in addition to the **Settings** button on **Overview → Plugins → Nautobot — Overview**.

## v1.0.0

- **Dynamic Groups & Config Context Viewer (`enable_config_context`, toggleable in Settings UI & `.env`):**
  - Displays Nautobot **Dynamic Group** memberships (with deep links) and a collapsible **Rendered Config Context (JSON)** viewer right on the Device `Nautobot` tab — ideal for troubleshooting Golden Config and Ansible playbook outputs.
- **Nautobot 3.x GraphQL Query Mode Support:**
  - Updated GraphQL device bundle queries to support both **Nautobot 3.x** and **Nautobot 2.x** automatically (falling back cleanly to REST on error).
- **Location & GPS Sync Command (`php artisan nautobot:sync-locations [--dry-run]`):**
  - Opt-in Artisan command that syncs Nautobot Location names and GPS latitude/longitude coordinates into LibreNMS `locations` and updates matched LibreNMS devices for the Geographic Map.
- **Public Release Polish:**
  - Added GitHub Actions CI workflow (`.github/workflows/ci.yml` on PHP 8.2 & 8.3) and embedded live screenshots in `README.md`.

## v0.7.0

- **Device Overview Summary Widget (`DeviceOverviewHook`, toggleable via `enable_overview_widget`):**
  - Displays a compact **Nautobot Source of Truth** card directly on the main LibreNMS **Device → Overview** page with Status, Role, Location/Rack, Primary Contact, Golden Config Compliance pill, Validated Software / Upgrade badge, Pending Approvals count, and quick links to the full `Nautobot` tab & Nautobot UI.
- **Software Validation & Firmware Image Files (`enable_software_images`, toggleable):**
  - Integrates Nautobot DLM **Validated Software** (`/api/plugins/nautobot-device-lifecycle-mgmt/validated-software/`) and DCIM **Software Image Files** (`/api/dcim/software-image-files/`).
  - Flags whether the switch is running a **Validated OS** or has a **Preferred Upgrade** available right in the Platform header & dedicated **Software Validation & Firmware Image Files** card, complete with firmware filename, size (MB), hash/checksum, and download link.
- **Nautobot 3 Pending Approvals Banner (`enable_approvals`, toggleable):**
  - Displays a warning banner when a Nautobot 3 Approval Workflow is pending for the device (auto-skipped on Nautobot 2.x).
- **Golden Config Quick Remediation / Re-Run Trigger:**
  - Shows a 1-click button right in the **Golden Config Compliance** header when a device is `Non-Compliant` and `NAUTOBOT_ALLOWED_JOBS` is configured.
- **Fleet Overview Filters:**
  - Filter `Overview → Plugins → Nautobot — Overview` by Nautobot **Location**, **Role**, or **Tag**.

## v0.6.1

- **Nautobot Jobs & Automation History (`enable_jobs`, toggleable in Settings UI & `.env`):**
  - Displays active (`STARTED` / `PENDING` with live spinner) and recent completed Nautobot Jobs (built-in Python Jobs, Golden Config Jobs, SSoT syncs, and Ansible Playbook Jobs) that targeted this device, with status badges, triggered-by user, timestamps, and a **View Log ↗** link straight to Nautobot's Job Result log.
- **Cable Trace Trailing-Segment Polish:**
  - Trailing unconnected segments (`[Termination Z, null, null]`) now render a clean `"Trace incomplete · End of path"` footer instead of a dangling `Pass-through → —` box.

## v0.6.0

- **VPN Tunnels Module (Opt-in, Nautobot 3.x):**
  - Added a **VPN Tunnels** card on the Device `Nautobot` tab displaying Tunnel Name (with Nautobot deep link), Status, Encapsulation / VPN Profile, Source Interface / IP, Tunnel Interface, and Role from `/api/vpn/vpn-tunnel-endpoints/`.
  - Disabled by default (`NAUTOBOT_ENABLE_VPN=false`) so users who don't use Nautobot VPN make zero extra API calls; can be enabled with 1 click in **Settings UI**.
- **Full Granular Module Enable/Disable Toggles:**
  - Every major feature can now be individually toggled on or off in **Overview → Plugins → Nautobot — Overview → Settings** (and via `.env`): Circuits, Cables & Patch Panel Traces, Per-Port `Nautobot Cable` Tab, Golden Config Compliance, Device Lifecycle, Rack Elevation & Photos, Responsible & Contacts, Power/PDU & OOB Console, Recent Notes & Change Log, and VPN Tunnels.
  - Disabled modules are hidden from the UI and skip their Nautobot API requests completely.

## v0.5.2

- **Fixed Nautobot 3 Image Attachment Viewing (No More Login HTML / Static Media Failure):**
  - `NautobotClient::getRaw()` no longer follows `302` login redirects or returns `text/html` from `/plugin/nautobot/image/{id}` when Nautobot protects `/media/` behind Django session auth.
  - Clicking a Device/Rack/Location photo now opens the direct Nautobot media URL using your active Nautobot browser session, and thumbnails automatically fall back from the LibreNMS proxy → direct Nautobot URL → clean `Open in Nautobot ↗` card.

## v0.5.1

- **Nautobot-Style Visual Cable Trace with Real Cable Colors:**
  - Upgraded the interactive **Trace** view on the Device `Nautobot` tab and the **Cable Trace** card on the Per-Port `Nautobot Cable` tab to render Nautobot's vertical node-and-cable diagram (green-bordered origin port card → colored vertical cable bar matching Nautobot's cable hex color, cable label, type/length, and status pill → patch panel / circuit termination / far-end device cards + total segment count).
- **Fixed Missing Peer Device Names on Patched Cables:**
  - When Nautobot's `depth=1` interface response returns `connected_endpoint.device` with only an `id` (causing `Gi0/1` / `eth0` to appear without the peer device name), the plugin now resolves and memoizes the peer device name so both Device and Port tabs show `peer-device : Gi0/1`.

## v0.5.0

- **Nautobot 3.x REST compatibility (with Nautobot 2.x fallbacks):**
  - Uses Nautobot 3 REST filter names (`device`, `devices`, `associated_object_type`, `changed_object_type`, `content_type`, `rack`, `virtual_chassis`) with automatic Nautobot 2.x fallbacks (`device_id`, `rack_id`, `virtual_chassis_id`, `device`).
  - Resolves WAN/ISP circuits from interface cable terminations when `connected_endpoint` is not populated (Nautobot 3 behavior), while preserving the Nautobot 2.x fallback.
  - Resolves cabled interfaces and patch-panel peers from cable terminations when `connected_endpoint` is empty (avoiding N+1 API calls on standard switch-to-switch links).
  - Handles Nautobot 3 plain-string choice fields (`type`, `length_unit`) across device cables, per-port cable details, and cable traces.
  - Fixes `Tenant` contact scope type (`tenancy.tenant`) in `fetchContacts()`.
  - GraphQL Query Mode remains Nautobot 2.x-only; REST is used automatically when GraphQL is unavailable.

## v0.4.0

- **In-Browser Admin Settings UI (`/plugin/nautobot/settings`):**
  - Configure Nautobot URL, API Token (encrypted at rest via Laravel `Crypt` inside LibreNMS's `plugins.settings` JSON column — zero migrations required, with `.env` fallback), TLS verification, HTTP timeout, Cache TTL, GraphQL Query Mode, Module Toggles, Device Map JSON, and Allowed Jobs directly from LibreNMS.
  - Includes a live **Test Connection** button reporting Nautobot version, response latency (ms), and GraphQL readiness.
- **GraphQL Query Mode (`NAUTOBOT_USE_GRAPHQL` / Settings UI toggle):**
  - Fetches Console Ports, Power Ports, and Cabled Interfaces in a single `/api/graphql/` request per device instead of multiple REST round-trips, with seamless automatic fallback to REST if GraphQL is unavailable.
- **1-Click "Add Missing Device to LibreNMS" (`Monitoring Gaps` table):**
  - Admin-only `+ Add` button on every **Monitoring Gap** row in Fleet Overview that calls LibreNMS's native `device:add` command and refreshes the audit cache immediately.

## v0.3.0

- **Device Tab (`Nautobot`):**
  - **Responsible & Contacts ("Who to Contact"):** Fetches Nautobot `contact-associations` from the Device, Location, and Tenant with Role, Scope, Team, and clickable `mailto:` / `tel:` links.
  - **Rack Elevation Visual & Photos:** Inline SVG mini-rack elevation highlighting the switch and its U-neighbors, plus a **Device / Rack / Location Photos** gallery securely proxied via `/plugin/nautobot/image/{id}` (same-origin SSRF-guarded, API token never exposed to the browser).
  - **Power & Redundancy (PSU → PDU):** Shows power port connections (`PSU → PDU / Power Outlet / Draw`) alongside OOB Console ports.
  - **Virtual Chassis / HA Peers:** Clickable stack peer pills linking straight to local LibreNMS device pages.
  - **Recent Notes & Change Log:** Displays recent Nautobot Notes and Object Changes on the device.
  - **Opt-in Nautobot Job Triggers:** Admin-allowlisted (`NAUTOBOT_ALLOWED_JOBS`) buttons to trigger Nautobot Jobs directly from the device tab.
- **Per-Port Tab (`Nautobot Cable`):**
  - **Port Intent vs. Live Drift:** Highlights mismatches between Nautobot `description`/`status`/`MTU` and live LibreNMS `ifAlias`/`ifOperStatus`/`ifMtu`.
  - **WAN / ISP Circuit Context:** Displays terminated circuit details (Circuit ID, ISP, CIR, NOC, Portal, Maintenances) directly on the port tab.
  - **Clickable Local LibreNMS Peer Links:** Side B endpoints automatically link to the peer's LibreNMS device/port page when monitored locally.
- **Fleet Overview (`Overview → Plugins → Nautobot — Overview`):**
  - **Sync & Drift Audit:** Side-by-side tables for **Monitoring Gaps** (Active in Nautobot, not in LibreNMS), **Shadow Devices** (in LibreNMS, missing in Nautobot), and **Live Drift** devices.
  - **Lifecycle & EoL Countdown + CSV Export:** Filterable by `All / ≤90d / ≤180d / ≤365d` with 1-click CSV export (`/plugin/nautobot/export-eol`).
  - **Config Compliance % Scorecard** and **Upcoming Circuit Maintenance Calendar**.
- **Automation:**
  - Added opt-in Artisan command `php artisan nautobot:sync-maintenance [--hours=4] [--dry-run]` to sync Nautobot `Maintenance`-status devices into LibreNMS alert maintenance windows.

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
