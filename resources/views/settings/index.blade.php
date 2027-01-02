@extends('layouts.librenmsv1')

@section('content')
<div class="container-fluid" style="max-width:980px;margin:22px auto" data-nautobot-settings>
    @include('nautobot::partials._styles')
    <div class="panel panel-default nb-ui">
        <div class="panel-heading nb-head">
            <h3 class="nb-title"><i class="fa fa-cog"></i>Nautobot settings</h3>
            <div style="display:flex;gap:8px">
                <a href="{{ route('nautobot.health') }}" class="btn btn-default btn-xs"><i class="fa fa-heartbeat"></i> API Health</a>
                <a href="{{ route('nautobot.overview') }}" class="btn btn-default btn-xs"><i class="fa fa-arrow-left"></i> Back to Overview</a>
            </div>
        </div>
        <div class="panel-body">
            @if(session('nb_ok'))
                <div class="alert alert-success">{{ session('nb_ok') }}</div>
            @endif
            @if(session('nb_err'))
                <div class="alert alert-danger">{{ session('nb_err') }}</div>
            @endif

            <form method="POST" action="{{ route('nautobot.settings.save') }}" id="nb-settings-form">
                @csrf
                <div class="row">
                    <div class="col-md-4">
                        <div class="form-group">
                            <label for="nb-url">Nautobot Base URL</label>
                            <input type="url" class="form-control" id="nb-url" name="url" value="{{ $settings['url'] ?? '' }}" placeholder="https://nautobot.example.com">
                            <small class="text-muted">Leave blank to use <code>NAUTOBOT_URL</code> from <code>.env</code>. Changing host/scheme/port requires entering an API token (or clearing the saved DB token). Saved DB values override <code>.env</code>.</small>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="form-group">
                            <label for="nb-token">Read-Only API Token <small class="text-muted">(required, encrypted at rest)</small></label>
                            <input type="password" class="form-control" id="nb-token" name="token" value="" autocomplete="new-password" placeholder="{{ !empty($settings['has_db_token']) ? '•••••••• (saved in DB — leave blank to keep)' : (!empty($settings['token']) ? 'Using NAUTOBOT_TOKEN from .env' : 'Paste Nautobot API token') }}">
                            <small class="text-muted">Required for all reads and Test Connection. If you only have one read-write token, paste it here (writes fall back to this token when Write API Token is blank).</small>
                            @if(!empty($settings['has_db_token']))
                                <label style="font-weight:normal;font-size:11px;margin-top:4px;display:block"><input type="checkbox" name="clear_token" value="1"> Clear saved DB token (fall back to .env)</label>
                            @endif
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="form-group">
                            <label for="nb-write-token">Write API Token <small class="text-muted">(optional, encrypted)</small></label>
                            <input type="password" class="form-control" id="nb-write-token" name="write_token" value="" autocomplete="new-password" placeholder="{{ !empty($settings['has_db_write_token']) ? '•••••••• (dedicated write token saved)' : (!empty($settings['write_token']) ? 'Using NAUTOBOT_WRITE_TOKEN from .env' : 'Optional — falls back to Read token') }}">
                            <small class="text-muted">Optional — does not replace Read-Only API Token. Only use this for a separate least-privilege write token (<code>POST</code>/<code>PATCH</code>/<code>DELETE</code>).</small>
                            @if(!empty($settings['has_db_write_token']))
                                <label style="font-weight:normal;font-size:11px;margin-top:4px;display:block"><input type="checkbox" name="clear_write_token" value="1"> Clear saved write token</label>
                            @endif
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-2">
                        <div class="form-group">
                            <label for="nb-timeout">HTTP Timeout (s)</label>
                            <input type="number" class="form-control" id="nb-timeout" name="timeout" min="2" max="30" value="{{ $settings['timeout'] ?? 8 }}">
                        </div>
                    </div>
                    <div class="col-md-2">
                        <div class="form-group">
                            <label for="nb-ttl">Cache TTL (s)</label>
                            <input type="number" class="form-control" id="nb-ttl" name="cache_ttl" min="0" max="3600" value="{{ $settings['cache_ttl'] ?? 60 }}">
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="form-group">
                            <label for="nb-ca-bundle">Custom CA Bundle Path <small class="text-muted">(PEM, optional)</small></label>
                            <input type="text" class="form-control" id="nb-ca-bundle" name="ca_bundle" value="{{ $settings['ca_bundle'] ?? '' }}" placeholder="/etc/ssl/certs/internal-ca.pem">
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="form-group">
                            <label for="nb-webhook-secret">Webhook HMAC-SHA512 Secret <small class="text-muted">(encrypted at rest)</small></label>
                            <input type="password" class="form-control" id="nb-webhook-secret" name="webhook_secret" value="" autocomplete="new-password" placeholder="{{ !empty($settings['has_db_webhook_secret']) ? '•••••••• (saved in DB — leave blank to keep)' : (!empty($settings['webhook_secret']) ? 'Using NAUTOBOT_WEBHOOK_SECRET from .env' : 'Optional — enables /plugin/nautobot/webhook') }}">
                            @if(!empty($settings['has_db_webhook_secret']))
                                <label style="font-weight:normal;font-size:11px;margin-top:4px"><input type="checkbox" name="clear_webhook_secret" value="1"> Clear saved webhook secret</label>
                            @endif
                        </div>
                    </div>
                </div>
                <div class="row">
                    <div class="col-md-6">
                        <div class="form-group">
                            <label for="nb-api-token">Plugin Read-Only Bearer API Token <small class="text-muted">(encrypted at rest, for MCP &amp; alerts)</small></label>
                            <input type="password" class="form-control" id="nb-api-token" name="api_token" value="" autocomplete="new-password" placeholder="{{ !empty($settings['has_db_api_token']) ? '•••••••• (saved in DB — leave blank to keep)' : (!empty($settings['api_token']) ? 'Using NAUTOBOT_PLUGIN_API_TOKEN from .env' : 'Optional — enables Bearer auth on /api/nautobot/v1/*') }}">
                            @if(!empty($settings['has_db_api_token']))
                                <label style="font-weight:normal;font-size:11px;margin-top:4px"><input type="checkbox" name="clear_api_token" value="1"> Clear saved API token</label>
                            @endif
                            <p class="help-block" style="font-size:11px;margin-bottom:0">Bearer-only token granting read-only access to the entire fleet via <code>/api/nautobot/v1/mcp</code> (JSON-RPC 2.0), <code>/api/nautobot/v1/devices/{id}</code>, <code>/api/nautobot/v1/devices/{id}/alert-context</code>, and <code>/api/nautobot/v1/health</code> (bypasses per-device permissions).</p>
                        </div>
                    </div>
                </div>
                <div class="row">
                    <div class="col-md-12">
                        <div class="form-group" style="margin-top:0">
                            <label style="margin-right:16px"><input type="checkbox" id="nb-verify-ssl" name="verify_ssl" value="1" {{ !empty($settings['verify_ssl']) ? 'checked' : '' }}> Verify TLS Certificate</label>
                            <label style="margin-right:16px"><input type="checkbox" id="nb-use-graphql" name="use_graphql" value="1" {{ !empty($settings['use_graphql']) ? 'checked' : '' }}> Use GraphQL Query Mode (Nautobot 2.x &amp; 3.x, auto-fallback to REST)</label>
                            <label style="margin-right:16px">Config text access:
                                <select name="config_text_access" class="form-control input-sm" style="display:inline-block;width:auto;margin-left:4px">
                                    <option value="admin" {{ ($settings['config_text_access'] ?? 'admin') === 'admin' ? 'selected' : '' }}>Admins only (default)</option>
                                    <option value="global_read" {{ ($settings['config_text_access'] ?? 'admin') === 'global_read' ? 'selected' : '' }}>Admins &amp; global read</option>
                                    <option value="all_viewers" {{ ($settings['config_text_access'] ?? 'admin') === 'all_viewers' ? 'selected' : '' }}>All device viewers</option>
                                </select>
                            </label>
                            <label><input type="hidden" name="api_allow_config_text" value="0"><input type="checkbox" name="api_allow_config_text" value="1" {{ !empty($settings['api_allow_config_text']) ? 'checked' : '' }}> Allow API tokens (no user) to read config text</label>
                        </div>
                    </div>
                </div>

                <div class="form-group">
                    <label>Enabled Modules <small class="text-muted" style="font-weight:normal">(disabled modules are hidden and make zero Nautobot API calls)</small></label>
                    <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(240px, 1fr));gap:6px 16px;margin-top:6px;padding:10px 12px;border:1px solid rgba(128,128,128,.25);border-radius:6px">
                        <label style="font-weight:normal;margin:0"><input type="checkbox" name="enable_circuits" value="1" {{ !empty($settings['enable_circuits']) ? 'checked' : '' }}> WAN / ISP Circuits &amp; Maintenances</label>
                        <label style="font-weight:normal;margin:0"><input type="checkbox" name="enable_cables" value="1" {{ !empty($settings['enable_cables']) ? 'checked' : '' }}> Cables &amp; Patch Panel Traces</label>
                        <label style="font-weight:normal;margin:0"><input type="checkbox" name="enable_port_tab" value="1" {{ !empty($settings['enable_port_tab']) ? 'checked' : '' }}> Per-Port "Nautobot Cable" Tab</label>
                        <label style="font-weight:normal;margin:0"><input type="checkbox" name="enable_golden_config" value="1" {{ !empty($settings['enable_golden_config']) ? 'checked' : '' }}> Golden Config Compliance</label>
                        <label style="font-weight:normal;margin:0"><input type="checkbox" name="enable_lifecycle" value="1" {{ !empty($settings['enable_lifecycle']) ? 'checked' : '' }}> Device Lifecycle (EoL / Contracts / CVEs)</label>
                        <label style="font-weight:normal;margin:0"><input type="checkbox" name="enable_rack_photos" value="1" {{ !empty($settings['enable_rack_photos']) ? 'checked' : '' }}> Rack Elevation &amp; Photos</label>
                        <label style="font-weight:normal;margin:0"><input type="checkbox" name="enable_contacts" value="1" {{ !empty($settings['enable_contacts']) ? 'checked' : '' }}> Responsible &amp; Contacts</label>
                        <label style="font-weight:normal;margin:0"><input type="checkbox" name="enable_power_console" value="1" {{ !empty($settings['enable_power_console']) ? 'checked' : '' }}> Power / PDU &amp; OOB Console</label>
                        <label style="font-weight:normal;margin:0"><input type="checkbox" name="enable_notes_changes" value="1" {{ !empty($settings['enable_notes_changes']) ? 'checked' : '' }}> Recent Notes &amp; Change Log</label>
                        <label style="font-weight:normal;margin:0"><input type="checkbox" name="enable_jobs" value="1" {{ !empty($settings['enable_jobs']) ? 'checked' : '' }}> Nautobot Jobs &amp; Playbook History</label>
                        <label style="font-weight:normal;margin:0"><input type="checkbox" name="enable_software_images" value="1" {{ !empty($settings['enable_software_images']) ? 'checked' : '' }}> Software Validation &amp; Firmware Image Files</label>
                        <label style="font-weight:normal;margin:0"><input type="checkbox" name="enable_approvals" value="1" {{ !empty($settings['enable_approvals']) ? 'checked' : '' }}> Pending Approvals Banner (Nautobot 3.x)</label>
                        <label style="font-weight:normal;margin:0"><input type="checkbox" name="enable_overview_widget" value="1" {{ !empty($settings['enable_overview_widget']) ? 'checked' : '' }}> Device Overview Summary Widget</label>
                        <label style="font-weight:normal;margin:0"><input type="checkbox" name="enable_config_context" value="1" {{ !empty($settings['enable_config_context']) ? 'checked' : '' }}> Dynamic Groups &amp; Config Context (JSON)</label>
                        <label style="font-weight:normal;margin:0"><input type="checkbox" name="enable_vpn" value="1" {{ !empty($settings['enable_vpn']) ? 'checked' : '' }}> VPN Tunnels (Nautobot 3.x)</label>
                    </div>
                </div>

                <div class="form-group">
                    <div style="padding:10px 12px;border:1px solid rgba(217,119,6,.45);border-radius:6px;background:rgba(217,119,6,.06)">
                        <label style="margin:0"><input type="checkbox" name="enable_write_actions" value="1" {{ !empty($settings['enable_write_actions']) ? 'checked' : '' }}> <strong>Enable Write Actions (Admin Only)</strong> — Always read-only for non-admin LibreNMS users</label>
                        <div class="text-muted" style="font-size:11px;margin:3px 0 8px">Requires a read-write Nautobot API token. Choose which areas admins may modify directly from LibreNMS:</div>
                        <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(220px, 1fr));gap:5px 14px;font-size:12px">
                            <label style="font-weight:normal;margin:0"><input type="checkbox" name="write_cables" value="1" {{ !empty($settings['write_cables']) ? 'checked' : '' }}> Cables &amp; Interface Descriptions (Device &amp; Port tabs)</label>
                            <label style="font-weight:normal;margin:0"><input type="checkbox" name="write_device_rack" value="1" {{ !empty($settings['write_device_rack']) ? 'checked' : '' }}> Device Status, Rack/U, Serial, Asset &amp; Photos</label>
                            <label style="font-weight:normal;margin:0"><input type="checkbox" name="write_contacts" value="1" {{ !empty($settings['write_contacts']) ? 'checked' : '' }}> Responsible &amp; Contacts (Assign / Remove)</label>
                            <label style="font-weight:normal;margin:0"><input type="checkbox" name="write_circuits" value="1" {{ !empty($settings['write_circuits']) ? 'checked' : '' }}> WAN / ISP Circuits (Status, CIR, Description)</label>
                            <label style="font-weight:normal;margin:0"><input type="checkbox" name="write_notes_fields" value="1" {{ !empty($settings['write_notes_fields']) ? 'checked' : '' }}> Notes, Custom Fields &amp; Local Config Context</label>
                            <label style="font-weight:normal;margin:0"><input type="checkbox" name="write_contracts_vpn" value="1" {{ !empty($settings['write_contracts_vpn']) ? 'checked' : '' }}> Support Contracts &amp; VPN Tunnels</label>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6">
                        <div class="form-group">
                            <label for="nb-device-map">Device Map Overrides (JSON)</label>
                            <textarea class="form-control" id="nb-device-map" name="device_map" rows="3" placeholder='{"42":"core-sw01"}'>{{ $settings['device_map'] ?? '{}' }}</textarea>
                            <small class="text-muted">Map LibreNMS <code>device_id</code> or <code>hostname</code> → Nautobot device name or UUID.</small>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="form-group">
                            <label for="nb-allowed-jobs" style="display:flex;justify-content:space-between;align-items:center">
                                <span>Allowed Nautobot Jobs (comma-separated, optional)</span>
                                <button type="button" class="btn btn-default btn-xs" id="nb-load-jobs-btn"><i class="fa fa-download"></i> Load Jobs from Nautobot</button>
                            </label>
                            <textarea class="form-control" id="nb-allowed-jobs" name="allowed_jobs" rows="3" placeholder="golden-config-backup, compliance-check">{{ $settings['allowed_jobs'] ?? '' }}</textarea>
                            <div id="nb-jobs-picker" style="margin-top:6px;display:flex;flex-wrap:wrap;gap:4px" hidden></div>
                            <small class="text-muted">Leave blank to keep LibreNMS read-only (no Job trigger buttons).</small>
                        </div>
                        <div class="form-group">
                            <label for="nb-gc-remediation-job">Golden Config Remediation Job <small class="text-muted">(explicit name or UUID, must also be in Allowed Jobs)</small></label>
                            <input type="text" class="form-control input-sm" id="nb-gc-remediation-job" name="golden_config_remediation_job" value="{{ $settings['golden_config_remediation_job'] ?? '' }}" placeholder="Optional — leave blank to hide the Golden Config remediation button">
                        </div>
                        <div class="form-group">
                            <label for="nb-cve-exploited-cf">CVE Exploited Custom Field <small class="text-muted">(boolean custom field name in Nautobot, optional)</small></label>
                            <input type="text" class="form-control input-sm" id="nb-cve-exploited-cf" name="cve_exploited_custom_field" value="{{ $settings['cve_exploited_custom_field'] ?? '' }}" placeholder="Optional — e.g. known_exploited">
                        </div>
                    </div>
                </div>

                <div class="row" style="margin-top:6px">
                    <div class="col-md-6">
                        <div class="form-group">
                            <label for="nb-snow-url">Device 360° — ServiceNow URL Template (optional)</label>
                            <input type="text" class="form-control input-sm" id="nb-snow-url" name="servicenow_url" value="{{ $settings['servicenow_url'] ?? '' }}" placeholder="https://instance.service-now.com/nav_to.do?uri=task_list.do?sysparm_query=cmdb_ci.name={hostname}">
                            <small class="text-muted">Placeholders: <code>{hostname}</code>, <code>{short_hostname}</code>, <code>{ip}</code>, <code>{serial}</code>, <code>{device_id}</code>, <code>{nautobot_id}</code>.</small>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="form-group">
                            <label for="nb-ai-url">Device 360° — LibreNMS AI / Investigation URL Template (optional)</label>
                            <input type="text" class="form-control input-sm" id="nb-ai-url" name="ai_url" value="{{ $settings['ai_url'] ?? '' }}" placeholder="/plugin/ai?device={device_id}">
                            <small class="text-muted">Installed LibreNMS tabs (Oxidized, Graylog, Akvorado, WebSSH, Semaphore, Latency/MTR, NAC) are detected automatically.</small>
                        </div>
                    </div>
                </div>

                <div class="row" style="margin-top:6px">
                    <div class="col-md-6">
                        <div class="form-group">
                            <label for="nb-ownership-matrix">Configuration Ownership Matrix (JSON overrides, optional)</label>
                            <textarea class="form-control" id="nb-ownership-matrix" name="ownership_matrix" rows="2" placeholder='{"device_role":"Nautobot","operational_status":"LibreNMS","configuration_history":"Oxidized"}'>{{ $settings['ownership_matrix'] ?? '' }}</textarea>
                            <small class="text-muted">Defines authoritative source per attribute (prevents sync from overwriting intentional differences).</small>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="form-group">
                            <label for="nb-doc-weights">Documentation Completeness Weights (JSON, optional)</label>
                            <textarea class="form-control" id="nb-doc-weights" name="doc_weights" rows="2" placeholder='{"device_identity":20,"rack_placement":15,"cable_documentation":25,"device_ownership":10,"lifecycle":10,"management_addressing":10,"compliance_information":10}'>{{ $settings['doc_weights'] ?? '' }}</textarea>
                            <small class="text-muted">Custom category weights for Fleet &amp; Site Documentation Completeness Score.</small>
                        </div>
                    </div>
                </div>

                <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
                    <button type="submit" class="btn btn-primary"><i class="fa fa-save"></i> Save Settings</button>
                    <button type="button" class="btn btn-default" id="nb-test-btn"><i class="fa fa-plug"></i> Test Connection</button>
                </div>
                <div id="nb-test-output" style="margin-top:12px" hidden></div>
            </form>
        </div>
    </div>
</div>

<script>
(function () {
    'use strict';
    const btn = document.getElementById('nb-test-btn');
    const out = document.getElementById('nb-test-output');
    if (!btn || !out) return;
    const endpoint = @json(route('nautobot.settings.test'));
    const jobsEndpoint = @json(route('nautobot.settings.jobs'));
    const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

    const loadJobsBtn = document.getElementById('nb-load-jobs-btn');
    const jobsPicker = document.getElementById('nb-jobs-picker');
    const jobsTextarea = document.getElementById('nb-allowed-jobs');
    if (loadJobsBtn && jobsPicker && jobsTextarea) {
        loadJobsBtn.addEventListener('click', async () => {
            jobsPicker.hidden = false;
            jobsPicker.innerHTML = '<small class="text-muted">Loading enabled Jobs from Nautobot…</small>';
            try {
                const resp = await fetch(jobsEndpoint, { headers: { 'Accept': 'application/json' } });
                const data = await resp.json();
                if (!resp.ok || !data.ok) throw new Error(data.error || 'Unable to load jobs');
                if (!data.jobs.length) {
                    jobsPicker.innerHTML = '<small class="text-muted">No enabled Jobs returned by Nautobot.</small>';
                    return;
                }
                jobsPicker.innerHTML = data.jobs.map((j) =>
                    `<button type="button" class="btn btn-default btn-xs" data-nb-pick-job="${esc(j.id)}" title="${esc(j.grouping)} (${esc(j.id)})">+ ${esc(j.name)}</button>`
                ).join('');
            } catch (err) {
                jobsPicker.innerHTML = '<small class="text-danger">' + esc(err.message || 'Error loading jobs') + '</small>';
            }
        });
        jobsPicker.addEventListener('click', (e) => {
            const b = e.target.closest ? e.target.closest('[data-nb-pick-job]') : null;
            if (!b) return;
            const id = b.dataset.nbPickJob;
            const existing = jobsTextarea.value.split(',').map((s) => s.trim()).filter(Boolean);
            if (!existing.includes(id)) {
                existing.push(id);
                jobsTextarea.value = existing.join(', ');
            }
        });
    }

    function esc(v) {
        return String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    }

    btn.addEventListener('click', async () => {
        out.hidden = false;
        out.innerHTML = '<div class="alert alert-info" style="margin:0">Testing connection to Nautobot…</div>';
        try {
            const resp = await fetch(endpoint, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
                body: JSON.stringify({
                    url: document.getElementById('nb-url').value,
                    token: document.getElementById('nb-token').value,
                    verify_ssl: document.getElementById('nb-verify-ssl').checked,
                    timeout: parseInt(document.getElementById('nb-timeout').value, 10) || 8,
                }),
            });
            const data = await resp.json();
            if (!resp.ok || !data.ok) {
                throw new Error(data.error || ('HTTP ' + resp.status));
            }
            const gqlBadge = data.graphql_ok
                ? '<span class="label label-success">GraphQL Ready</span>'
                : '<span class="label label-warning">GraphQL Unavailable (REST only)</span>';
            out.innerHTML = `<div class="alert alert-success" style="margin:0"><strong>Connected!</strong> Nautobot <code>${esc(data.version)}</code> (${esc(data.latency_ms)} ms) ${gqlBadge}</div>`;
        } catch (err) {
            out.innerHTML = `<div class="alert alert-danger" style="margin:0"><strong>Connection failed:</strong> ${esc(err.message || 'Unable to connect')}</div>`;
        }
    });
})();
</script>
@endsection
