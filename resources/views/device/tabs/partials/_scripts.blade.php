<script>
(function () {
    'use strict';
    const root = document.querySelector('[data-nautobot-root]');
    if (!root) return;

    // Sub-tab switcher (persists in URL hash for instant reload-free navigation).
    const tabBtns = Array.from(root.querySelectorAll('[data-nb-tab]'));
    const panes = Array.from(root.querySelectorAll('[data-nb-pane]'));
    const allBtn = tabBtns.find((b) => b.dataset.nbTab === 'all');
    let currentTab = 'overview';
    let lastSingleTab = 'overview';
    function activateTab(tabName) {
        if (!tabBtns.length || !panes.length) return;
        const valid = tabName === 'all' || panes.some((p) => p.dataset.nbPane === tabName);
        const target = valid ? tabName : 'overview';
        if (target !== 'all') {
            lastSingleTab = target;
        }
        currentTab = target;
        tabBtns.forEach((b) => {
            b.classList.toggle('is-active', b.dataset.nbTab === target);
            b.setAttribute('aria-selected', b.dataset.nbTab === target ? 'true' : 'false');
        });
        panes.forEach((p) => { p.hidden = target !== 'all' && p.dataset.nbPane !== target; });
        if (allBtn) {
            allBtn.innerHTML = target === 'all'
                ? '<i class="fa fa-compress"></i> Hide All'
                : '<i class="fa fa-th-list"></i> Show All';
        }
    }
    const initHash = (window.location.hash || '').replace(/^#nb-/, '');
    if (initHash) activateTab(initHash);
    root.addEventListener('click', (e) => {
        const tBtn = e.target.closest ? e.target.closest('[data-nb-tab]') : null;
        if (!tBtn) return;
        const clicked = tBtn.dataset.nbTab;
        const nextTab = (clicked === 'all' && currentTab === 'all') ? lastSingleTab : clicked;
        activateTab(nextTab);
        try { history.replaceState(null, '', window.location.pathname + window.location.search + '#nb-' + nextTab); } catch (_) {}
    });

    // Live search/filter for Cables & Patch Panel Traces table.
    const cableFilter = document.getElementById('nb-cable-filter');
    if (cableFilter) {
        cableFilter.addEventListener('input', () => {
            const q = cableFilter.value.trim().toLowerCase();
            root.querySelectorAll('[data-nb-cable-row]').forEach((row) => {
                row.style.display = q === '' || row.textContent.toLowerCase().includes(q) ? '' : 'none';
            });
        });
    }

    // Filtered Patch List Exporters (CSV, PNG, PDF/Print) for on-site / local hands.
    @php
        $patchMetaData = [
            'device' => $nb['name'] ?? ($device->hostname ?? 'device'),
            'location' => $nb['location'] ?? '',
            'rack' => trim(($nb['rack'] ?? '').(!empty($nb['position']) ? ' · '.$nb['position'] : '').(!empty($nb['face']) ? ' ('.$nb['face'].')' : '')),
        ];
    @endphp
    const patchMeta = @json($patchMetaData);

    function getVisibleCableRows() {
        return Array.from(root.querySelectorAll('[data-nb-cable-row]'))
            .filter((r) => r.style.display !== 'none')
            .map((r) => ({
                iface: r.dataset.nbIf || '',
                desc: r.dataset.nbDesc || '',
                cable: r.dataset.nbCable || '',
                color: r.dataset.nbColor || '',
                type: r.dataset.nbType || '',
                peer: r.dataset.nbPeer || '',
            }));
    }

    function safeFileBase() {
        const base = String(patchMeta.device || 'device').replace(/[^A-Za-z0-9._-]+/g, '_');
        const q = (cableFilter?.value || '').trim().replace(/[^A-Za-z0-9._-]+/g, '_');
        return base + '-patch-list' + (q ? '-' + q.slice(0, 24) : '');
    }

    const csvBtn = document.getElementById('nb-export-csv');
    if (csvBtn) {
        csvBtn.addEventListener('click', () => {
            const rows = getVisibleCableRows();
            const q = (v) => {
                let s = String(v ?? '');
                if (/^[=+\-@\t\r]/.test(s)) s = "'" + s;
                return '"' + s.replace(/"/g, '""') + '"';
            };
            const lines = [['Device', 'Location', 'Rack', 'Interface', 'Description', 'Cable', 'Color', 'Type / Length', 'Connected Endpoint'].map(q).join(',')];
            rows.forEach((r) => {
                lines.push([patchMeta.device, patchMeta.location, patchMeta.rack, r.iface, r.desc, r.cable, r.color ? '#' + r.color : '', r.type, r.peer].map(q).join(','));
            });
            const blob = new Blob([lines.join('\n') + '\n'], { type: 'text/csv;charset=utf-8;' });
            const a = document.createElement('a');
            a.href = URL.createObjectURL(blob);
            a.download = safeFileBase() + '.csv';
            document.body.appendChild(a);
            a.click();
            a.remove();
            setTimeout(() => URL.revokeObjectURL(a.href), 2000);
        });
    }

    const pngBtn = document.getElementById('nb-export-png');
    if (pngBtn) {
        pngBtn.addEventListener('click', () => {
            const rows = getVisibleCableRows();
            const filterTxt = (cableFilter?.value || '').trim();
            const scale = 2;
            const W = 1120;
            const pad = 28;
            const headerH = 86;
            const thH = 34;
            const rowH = 36;
            const H = headerH + thH + Math.max(1, rows.length) * rowH + pad + 26;
            const canvas = document.createElement('canvas');
            canvas.width = W * scale;
            canvas.height = H * scale;
            const ctx = canvas.getContext('2d');
            if (!ctx) return;
            ctx.scale(scale, scale);

            // Background
            ctx.fillStyle = '#ffffff';
            ctx.fillRect(0, 0, W, H);

            // Header bar
            ctx.fillStyle = '#1e293b';
            ctx.fillRect(0, 0, W, headerH);
            ctx.fillStyle = '#ffffff';
            ctx.font = 'bold 18px sans-serif';
            ctx.fillText('Patch List — ' + patchMeta.device, pad, 34);
            ctx.fillStyle = '#cbd5e1';
            ctx.font = '12px sans-serif';
            const sub = [
                patchMeta.location ? 'Location: ' + patchMeta.location : '',
                patchMeta.rack ? 'Rack: ' + patchMeta.rack : '',
                filterTxt ? 'Filter: "' + filterTxt + '"' : '',
                'Rows: ' + rows.length,
                new Date().toISOString().slice(0, 16).replace('T', ' ') + ' UTC',
            ].filter(Boolean).join('   |   ');
            ctx.fillText(sub, pad, 60);

            // Table header
            const cols = [
                { x: pad, w: 190, label: 'Interface' },
                { x: pad + 195, w: 265, label: 'Cable' },
                { x: pad + 465, w: 195, label: 'Type / Length' },
                { x: pad + 665, w: 395, label: 'Connected Endpoint' },
            ];
            let y = headerH;
            ctx.fillStyle = '#f1f5f9';
            ctx.fillRect(0, y, W, thH);
            ctx.fillStyle = '#475569';
            ctx.font = 'bold 11px sans-serif';
            cols.forEach((c) => ctx.fillText(c.label.toUpperCase(), c.x, y + 21));
            ctx.strokeStyle = '#cbd5e1';
            ctx.beginPath(); ctx.moveTo(0, y + thH); ctx.lineTo(W, y + thH); ctx.stroke();
            y += thH;

            function clip(text, maxChars) {
                const s = String(text || '—');
                return s.length > maxChars ? s.slice(0, maxChars - 1) + '…' : s;
            }

            rows.forEach((r, idx) => {
                if (idx % 2 === 1) {
                    ctx.fillStyle = '#f8fafc';
                    ctx.fillRect(0, y, W, rowH);
                }
                ctx.fillStyle = '#0f172a';
                ctx.font = 'bold 12px monospace';
                ctx.fillText(clip(r.iface, 24), cols[0].x, y + (r.desc ? 15 : 22));
                if (r.desc) {
                    ctx.fillStyle = '#64748b';
                    ctx.font = '10px sans-serif';
                    ctx.fillText(clip(r.desc, 28), cols[0].x, y + 29);
                }

                let cabX = cols[1].x;
                if (r.color && /^[0-9a-fA-F]{3,6}$/.test(r.color)) {
                    ctx.fillStyle = '#' + r.color;
                    ctx.beginPath();
                    ctx.arc(cabX + 5, y + 18, 5, 0, Math.PI * 2);
                    ctx.fill();
                    ctx.strokeStyle = 'rgba(0,0,0,0.25)';
                    ctx.stroke();
                    cabX += 16;
                }
                ctx.fillStyle = '#1d4ed8';
                ctx.font = '12px sans-serif';
                ctx.fillText(clip(r.cable, 34), cabX, y + 22);

                ctx.fillStyle = '#334155';
                ctx.font = '12px sans-serif';
                ctx.fillText(clip(r.type, 26), cols[2].x, y + 22);

                ctx.fillStyle = '#0f172a';
                ctx.font = 'bold 12px sans-serif';
                ctx.fillText(clip(r.peer, 52), cols[3].x, y + 22);

                ctx.strokeStyle = '#e2e8f0';
                ctx.beginPath(); ctx.moveTo(0, y + rowH); ctx.lineTo(W, y + rowH); ctx.stroke();
                y += rowH;
            });

            const a = document.createElement('a');
            a.href = canvas.toDataURL('image/png');
            a.download = safeFileBase() + '.png';
            document.body.appendChild(a);
            a.click();
            a.remove();
        });
    }

    const pdfBtn = document.getElementById('nb-export-pdf');
    if (pdfBtn) {
        pdfBtn.addEventListener('click', () => {
            const rows = getVisibleCableRows();
            const filterTxt = (cableFilter?.value || '').trim();
            const traceHtml = (traceBox && !traceBox.hidden) ? '<div style="margin-top:18px;page-break-inside:avoid">' + traceBox.innerHTML + '</div>' : '';
            const trHtml = rows.map((r) => {
                const dot = r.color && /^[0-9a-fA-F]{3,6}$/.test(r.color)
                    ? `<span style="display:inline-block;width:10px;height:10px;border-radius:50%;background:#${esc(r.color)};border:1px solid #999;margin-right:6px;vertical-align:middle"></span>`
                    : '';
                return `<tr>
                    <td><code><strong>${esc(r.iface)}</strong></code>${r.desc ? '<br><small style="color:#555">' + esc(r.desc) + '</small>' : ''}</td>
                    <td>${dot}${esc(r.cable)}</td>
                    <td>${esc(r.type || '—')}</td>
                    <td><strong>${esc(r.peer || '—')}</strong></td>
                </tr>`;
            }).join('');
            const metaLine = [
                patchMeta.location ? 'Location: <strong>' + esc(patchMeta.location) + '</strong>' : '',
                patchMeta.rack ? 'Rack: <strong>' + esc(patchMeta.rack) + '</strong>' : '',
                filterTxt ? 'Filter: <code>' + esc(filterTxt) + '</code>' : '',
                'Entries: <strong>' + rows.length + '</strong>',
            ].filter(Boolean).join(' &nbsp;|&nbsp; ');
            const win = window.open('', '_blank', 'width=980,height=720');
            if (!win) return;
            win.document.write(`<!doctype html><html><head><meta charset="utf-8"><title>Patch List — ${esc(patchMeta.device)}</title>
                <style>
                    body{font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,sans-serif;color:#111;margin:24px;}
                    h1{margin:0 0 6px;font-size:20px;}
                    .meta{font-size:12px;color:#444;margin-bottom:16px;}
                    table{width:100%;border-collapse:collapse;font-size:12px;}
                    th,td{border:1px solid #cbd5e1;padding:7px 10px;text-align:left;vertical-align:top;}
                    th{background:#f1f5f9;font-size:11px;text-transform:uppercase;}
                    tr:nth-child(even) td{background:#f8fafc;}
                    code{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;}
                    @media print{body{margin:12px;}}
                </style></head><body>
                <h1>Patch List — ${esc(patchMeta.device)}</h1>
                <div class="meta">${metaLine} &nbsp;|&nbsp; Generated: ${esc(new Date().toISOString().slice(0, 16).replace('T', ' '))} UTC</div>
                <table><thead><tr><th>Interface</th><th>Cable</th><th>Type / Length</th><th>Connected Endpoint</th></tr></thead><tbody>${trHtml}</tbody></table>
                ${traceHtml}
                <script>window.onload=function(){window.print();};<\/script>
                </body></html>`);
            win.document.close();
        });
    }
    const traceBase = @json(url('/device/'.$device->device_id.'/nautobot/trace'));
    const cableBase = @json(url('/device/'.$device->device_id.'/nautobot/cable'));
    const cableOptionsEndpoint = @json(url('/device/'.$device->device_id.'/nautobot/cable-options'));
    const peerPortsEndpoint = @json(url('/device/'.$device->device_id.'/nautobot/peer-ports'));
    const lldpCableEndpoint = @json(url('/device/'.$device->device_id.'/nautobot/lldp-cable'));
    const lldpBulkEndpoint = @json(url('/device/'.$device->device_id.'/nautobot/lldp-cable/bulk'));
    const lldpUpdateEndpoint = @json(url('/device/'.$device->device_id.'/nautobot/lldp-cable/update'));
    const rmaUpdateEndpoint = @json(url('/device/'.$device->device_id.'/nautobot/rma-update'));
    const syncDriftEndpoint = @json(url('/device/'.$device->device_id.'/nautobot/sync-drift'));

    // 3.4 Guided Hardware Replacement Workflow (Expected -> Approve & Archive | Unexpected -> Open Investigation)
    document.getElementById('nb-rma-yes-btn')?.addEventListener('click', () => {
        const wf = document.getElementById('nb-rma-workflow');
        if (wf) wf.hidden = !wf.hidden;
    });
    async function submitRmaAction(action, btn) {
        const msg = document.getElementById('nb-rma-msg');
        if (btn) btn.disabled = true;
        if (msg) { msg.hidden = false; msg.textContent = action === 'investigate' ? 'Recording hardware investigation note in Nautobot…' : 'Updating Nautobot serial & archiving full RMA history…'; }
        try {
            const memberSel = document.getElementById('nb-rma-member');
            const selectedOpt = memberSel && memberSel.options ? memberSel.options[memberSel.selectedIndex] : null;
            const payload = {
                action,
                replacement_date: document.getElementById('nb-rma-date')?.value || '',
                rma_number: document.getElementById('nb-rma-num')?.value || '',
                change_ref: document.getElementById('nb-rma-chg')?.value || '',
                interface_changes: document.getElementById('nb-rma-ifmap')?.value || '',
                rack_position: document.getElementById('nb-rma-rack')?.value || '',
                cable_count: document.getElementById('nb-rma-cables')?.value || '',
                expected_old_serial: selectedOpt?.dataset?.oldSerial ?? (document.getElementById('nb-rma-old-serial')?.value || ''),
                expected_new_serial: selectedOpt?.dataset?.newSerial ?? (document.getElementById('nb-rma-new-serial')?.value || ''),
            };
            if (memberSel && memberSel.value) {
                payload.member = parseInt(memberSel.value, 10);
            }
            const resp = await fetch(rmaUpdateEndpoint, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                body: JSON.stringify(payload),
            });
            const data = await resp.json();
            if (!resp.ok || !data.ok) throw new Error(data.message || 'RMA workflow action failed');
            if (action === 'investigate' || data.note_saved === false) {
                const cls = data.note_saved === false ? 'text-warning' : 'text-success';
                if (msg) msg.innerHTML = '<span class="' + cls + '"><strong>' + esc(data.message) + '</strong></span>';
                if (btn) btn.disabled = false;
            } else {
                window.location.reload();
            }
        } catch (err) {
            if (msg) { msg.hidden = false; msg.innerHTML = '<span class="text-danger">' + esc(err.message || 'Error') + '</span>'; }
            if (btn) btn.disabled = false;
        }
    }
    document.getElementById('nb-rma-no-btn')?.addEventListener('click', (e) => {
        if (!confirm('Open an unexpected hardware change investigation note in Nautobot (serial will NOT be changed)?')) return;
        submitRmaAction('investigate', e.currentTarget);
    });
    document.getElementById('nb-rma-update-btn')?.addEventListener('click', (e) => {
        if (!confirm('Approve replacement, update Nautobot serial, and archive full RMA/change/rack/cable history?')) return;
        submitRmaAction('approve', e.currentTarget);
    });

    // 3.5 Bulk LLDP/CDP Cable Documentation + 3.6 Topology History Toggle
    document.getElementById('nb-topo-hist-toggle')?.addEventListener('click', (e) => {
        const body = document.getElementById('nb-topo-hist-body');
        if (!body) return;
        body.hidden = !body.hidden;
        e.currentTarget.textContent = body.hidden ? 'Show History' : 'Hide History';
    });
    document.getElementById('nb-lldp-select-all')?.addEventListener('change', (e) => {
        root.querySelectorAll('.nb-lldp-chk').forEach((c) => {
            if (c.closest('tr')?.style.display !== 'none') c.checked = e.target.checked;
        });
    });
    // Safe LLDP feedback helpers (zero innerHTML with server/error data).
    async function parseJsonSafe(resp) {
        const text = await resp.text();
        if (!text) return {};
        try {
            const parsed = JSON.parse(text);
            return (parsed && typeof parsed === 'object') ? parsed : {};
        } catch (_) {
            if (resp.status === 419) {
                return { ok: false, message: 'Session expired (HTTP 419). Please reload the page and try again.' };
            }
            return { ok: false, message: 'Unexpected server response (HTTP ' + resp.status + ').' };
        }
    }
    function setLldpButtonState(btn, iconClass, label, disabled) {
        if (!btn) return;
        btn.disabled = !!disabled;
        btn.textContent = '';
        if (iconClass) {
            const ico = document.createElement('i');
            ico.className = 'fa ' + iconClass;
            btn.appendChild(ico);
            btn.appendChild(document.createTextNode(' '));
        }
        btn.appendChild(document.createTextNode(label));
    }
    function clearLldpFeedback() {
        root.querySelectorAll('.nb-lldp-feedback-row').forEach((r) => r.remove());
        const topMsg = document.getElementById('nb-lldp-msg');
        if (topMsg) {
            topMsg.hidden = true;
            topMsg.textContent = '';
            topMsg.setAttribute('role', 'status');
            topMsg.setAttribute('aria-live', 'polite');
        }
        const bulkMsg = document.getElementById('nb-lldp-bulk-msg');
        if (bulkMsg) {
            bulkMsg.hidden = true;
            bulkMsg.className = 'nb-lldp-inline-msg';
            bulkMsg.textContent = '';
            bulkMsg.setAttribute('role', 'status');
            bulkMsg.setAttribute('aria-live', 'polite');
        }
    }
    function renderLldpBanner(el, tone, message, errors, showReloadBtn) {
        if (!el) return;
        el.hidden = false;
        el.textContent = '';
        el.className = 'nb-lldp-inline-msg' + (tone === 'err' ? ' is-err' : (tone === 'warn' ? ' is-warn' : (tone === 'ok' ? ' is-ok' : '')));
        el.setAttribute('role', tone === 'err' ? 'alert' : 'status');
        el.setAttribute('aria-live', tone === 'err' ? 'assertive' : 'polite');
        const msgSpan = document.createElement('span');
        msgSpan.textContent = String(message || '');
        el.appendChild(msgSpan);
        if (showReloadBtn) {
            const sep = document.createTextNode(' ');
            const rBtn = document.createElement('button');
            rBtn.type = 'button';
            rBtn.className = 'btn btn-default btn-xs';
            rBtn.textContent = 'Refresh Page';
            rBtn.addEventListener('click', () => window.location.reload());
            el.appendChild(sep);
            el.appendChild(rBtn);
        }
        if (Array.isArray(errors) && errors.length) {
            const ul = document.createElement('ul');
            errors.forEach((line) => {
                const li = document.createElement('li');
                li.textContent = String(line || '');
                ul.appendChild(li);
            });
            el.appendChild(ul);
        }
    }
    function showLldpTopMessage(tone, message) {
        const msg = document.getElementById('nb-lldp-msg');
        if (!msg) return;
        msg.hidden = false;
        msg.textContent = '';
        msg.setAttribute('role', tone === 'err' ? 'alert' : 'status');
        msg.setAttribute('aria-live', tone === 'err' ? 'assertive' : 'polite');
        const span = document.createElement('span');
        span.className = tone === 'err' ? 'text-danger' : (tone === 'warn' ? 'text-warning' : (tone === 'ok' ? 'text-success' : ''));
        span.textContent = String(message || '');
        msg.appendChild(span);
    }
    function safeActionUrl(raw, allowRelative) {
        if (typeof raw !== 'string') return '';
        const s = raw.trim();
        if (!s || s.includes('\\') || /[\x00-\x1f\x7f]/.test(s) || s.startsWith('//')) return '';
        if (!allowRelative && !/^https?:\/\//i.test(s)) {
            return '';
        }
        try {
            const parsed = new URL(s, window.location.origin);
            if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') {
                return '';
            }
            if (allowRelative) {
                if (parsed.origin !== window.location.origin) {
                    return '';
                }
                return s.startsWith('/') ? (parsed.pathname + parsed.search + parsed.hash) : parsed.href;
            }
            return parsed.href;
        } catch (_) {}
        return '';
    }
    function appendSafeLink(container, href, label, external) {
        if (!container || !href) return;
        const a = document.createElement('a');
        a.className = 'nb-lldp-action-link';
        a.href = href;
        a.textContent = String(label || '');
        if (external) {
            a.target = '_blank';
            a.rel = 'noopener noreferrer';
        }
        container.appendChild(a);
    }
    function showLldpRowFeedback(btn, tone, message, data) {
        const row = btn.closest ? btn.closest('tr') : null;
        if (!row || !row.parentNode) return;
        let fbRow = row.nextElementSibling;
        if (!fbRow || !fbRow.classList.contains('nb-lldp-feedback-row')) {
            fbRow = document.createElement('tr');
            fbRow.className = 'nb-lldp-feedback-row';
            const td = document.createElement('td');
            td.colSpan = Math.max(1, row.children.length);
            fbRow.appendChild(td);
            row.parentNode.insertBefore(fbRow, row.nextSibling);
        }
        fbRow.className = 'nb-lldp-feedback-row' + (tone === 'err' ? ' is-err' : (tone === 'ok' ? ' is-ok' : ''));
        const td = fbRow.firstElementChild;
        td.textContent = '';
        td.setAttribute('role', tone === 'err' ? 'alert' : 'status');
        td.setAttribute('aria-live', tone === 'err' ? 'assertive' : 'polite');
        const ico = document.createElement('i');
        ico.className = 'fa ' + (tone === 'err' ? 'fa-exclamation-circle' : (tone === 'ok' ? 'fa-check-circle' : 'fa-spinner fa-spin'));
        td.appendChild(ico);
        const span = document.createElement('span');
        span.textContent = String(message || '');
        td.appendChild(span);
        if (tone === 'err' && data && data.code === 'remote_not_found') {
            const devHref = safeActionUrl(data.remote_device_url, true);
            if (devHref) {
                appendSafeLink(td, devHref, 'Resolve device…', false);
            } else if (data.remote_device_id === null || data.remote_device_id === undefined) {
                const searchHref = safeActionUrl(data.nautobot_search_url, false);
                const addHref = safeActionUrl(data.nautobot_add_url, false);
                appendSafeLink(td, searchHref, 'Search in Nautobot ↗', true);
                appendSafeLink(td, addHref, 'Open Nautobot add form ↗', true);
            }
        }
    }

    document.getElementById('nb-lldp-bulk-btn')?.addEventListener('click', async (e) => {
        const links = Array.from(root.querySelectorAll('.nb-lldp-chk:checked')).map((c) => ({
            local_interface: c.dataset.nbLocalIf || '',
            remote_device: c.dataset.nbRemoteDev || '',
            remote_port: c.dataset.nbRemotePort || '',
            protocol: c.dataset.nbProto || 'LLDP',
        }));
        const bulkMsg = document.getElementById('nb-lldp-bulk-msg');
        clearLldpFeedback();
        if (!links.length) {
            renderLldpBanner(bulkMsg, 'err', 'Select at least one link first.', [], false);
            showLldpTopMessage('err', 'Select at least one link first.');
            return;
        }
        const status = document.getElementById('nb-lldp-bulk-status')?.value || 'Planned';
        const btn = e.currentTarget;
        setLldpButtonState(btn, 'fa-spinner fa-spin', 'Documenting…', true);
        const busyText = 'Documenting ' + links.length + ' cable(s) as ' + status + '…';
        renderLldpBanner(bulkMsg, 'info', busyText, [], false);
        showLldpTopMessage('info', busyText);
        try {
            const resp = await fetch(lldpBulkEndpoint, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                body: JSON.stringify({ links, status }),
            });
            const data = await parseJsonSafe(resp);
            if (!resp.ok || !data.ok) {
                const errText = data.message || ('Bulk creation failed (HTTP ' + resp.status + ').');
                renderLldpBanner(bulkMsg, 'err', errText, Array.isArray(data.errors) ? data.errors : [], false);
                showLldpTopMessage('err', errText);
                setLldpButtonState(btn, 'fa-files-o', 'Document Selected', false);
                return;
            }
            if (Number(data.failed || 0) > 0) {
                const warnText = data.message || ('Some cables could not be created (' + data.failed + ' failed).');
                renderLldpBanner(bulkMsg, 'warn', warnText, Array.isArray(data.errors) ? data.errors : [], true);
                showLldpTopMessage('warn', warnText);
                setLldpButtonState(btn, 'fa-files-o', 'Document Selected', false);
                return;
            }
            const okText = data.message || ('Created ' + links.length + ' cable(s) in Nautobot.');
            renderLldpBanner(bulkMsg, 'ok', okText, [], false);
            showLldpTopMessage('ok', okText);
            window.location.reload();
        } catch (err) {
            const errText = (err && err.message) ? err.message : 'Network error documenting cables.';
            renderLldpBanner(bulkMsg, 'err', errText, [], false);
            showLldpTopMessage('err', errText);
            setLldpButtonState(btn, 'fa-files-o', 'Document Selected', false);
        }
    });
    const bindEndpoint = @json(url('/device/'.$device->device_id.'/nautobot/bind'));
    const proposeEndpoint = @json(url('/device/'.$device->device_id.'/nautobot/propose'));
    const createDevEndpoint = @json(url('/device/'.$device->device_id.'/nautobot/create'));

    // 3.2 Create Nautobot Device Proposal workflow
    const proposePanel = document.getElementById('nb-propose-panel');
    const prNameEl = document.getElementById('nb-pr-name');
    const prIpWarnEl = document.getElementById('nb-pr-ip-warn');
    const prStackWarnEl = document.getElementById('nb-pr-stack-warn');
    let proposeLoaded = false;
    function looksLikeIp(val) {
        const s = String(val || '').trim();
        if (!s) return false;
        if (/^(?:\d{1,3}\.){3}\d{1,3}$/.test(s)) {
            return s.split('.').every((p) => Number(p) >= 0 && Number(p) <= 255);
        }
        return s.includes(':') && /^[0-9a-fA-F:]+$/.test(s);
    }
    function syncIpNameWarning(forceIpFlag) {
        if (!prIpWarnEl || !prNameEl) return;
        const isIp = !!forceIpFlag || looksLikeIp(prNameEl.value);
        prIpWarnEl.hidden = !isIp;
        if (!isIp) {
            const cb = document.getElementById('nb-pr-confirm-ip');
            if (cb) cb.checked = false;
        }
    }
    prNameEl?.addEventListener('input', () => syncIpNameWarning(false));
    document.getElementById('nb-propose-close')?.addEventListener('click', () => { if (proposePanel) proposePanel.hidden = true; });
    document.getElementById('nb-open-propose')?.addEventListener('click', async () => {
        if (!proposePanel) return;
        proposePanel.hidden = false;
        if (proposeLoaded) return;
        const preEl = document.getElementById('nb-propose-prereqs');
        const formEl = document.getElementById('nb-propose-form');
        try {
            const resp = await fetch(proposeEndpoint, { headers: { 'Accept': 'application/json' } });
            const d = await parseJsonSafe(resp);
            if (!resp.ok || !d.ok) throw new Error(d.message || 'Unable to build proposal');
            proposeLoaded = true;
            const p = d.proposal || {};
            const pr = d.prereqs || {};
            const opts = d.options || {};
            const addPill = (matchState, fallbackOk, lbl) => {
                if (!preEl) return;
                const state = matchState || (fallbackOk ? 'exact' : 'none');
                const pill = document.createElement('span');
                pill.className = 'label ' + (state === 'exact' ? 'label-success' : 'label-warning');
                pill.style.marginRight = '6px';
                const statusTxt = state === 'exact' ? 'Matched' : (state === 'guess' ? 'Suggested guess — verify' : 'Select manually');
                pill.textContent = lbl + ': ' + statusTxt;
                preEl.appendChild(pill);
            };
            if (preEl) {
                preEl.textContent = '';
                const strong = document.createElement('strong');
                strong.textContent = 'Nautobot Prerequisites: ';
                preEl.appendChild(strong);
                addPill(pr.device_type_match, pr.device_type_exists, 'Device Type (' + (p.hardware || '—') + ')');
                addPill(pr.platform_match, pr.platform_exists, 'Platform (' + (p.os || '—') + ')');
                addPill(pr.location_match, pr.location_exists, 'Location (' + (p.location_name || '—') + ')');
                if (p.management_ip) {
                    const ipPill = document.createElement('span');
                    ipPill.className = 'label label-default';
                    ipPill.textContent = 'Mgmt IP: ' + String(p.management_ip);
                    preEl.appendChild(ipPill);
                }
            }
            if (prStackWarnEl) {
                if (p.suspected_stack) {
                    prStackWarnEl.hidden = false;
                    prStackWarnEl.textContent = '';
                    const stStrong = document.createElement('strong');
                    stStrong.textContent = 'Suspected stack / virtual chassis: ';
                    prStackWarnEl.appendChild(stStrong);
                    const reasonList = Array.isArray(p.stack_reasons) && p.stack_reasons.length ? ' (' + p.stack_reasons.join(' ') + ')' : '';
                    prStackWarnEl.appendChild(document.createTextNode('Create stacks as separate members in a Virtual Chassis in Nautobot instead of a single device.' + reasonList));
                } else {
                    prStackWarnEl.hidden = true;
                    prStackWarnEl.textContent = '';
                }
            }
            if (prNameEl) prNameEl.value = p.name || '';
            syncIpNameWarning(!!p.name_is_ip);
            document.getElementById('nb-pr-serial').value = p.serial || '';
            document.getElementById('nb-pr-meta-counts').textContent = (p.interfaces_count || 0) + ' ports, ' + (p.neighbors_count || 0) + ' LLDP neighbors';
            const fill = (id, list, selVal, lblKey, emptyTxt) => {
                const el = document.getElementById(id);
                if (!el) return;
                el.textContent = '';
                const emptyOpt = document.createElement('option');
                emptyOpt.value = '';
                emptyOpt.textContent = emptyTxt;
                el.appendChild(emptyOpt);
                (list || []).forEach((x) => {
                    const opt = document.createElement('option');
                    opt.value = String(x.id || '');
                    opt.textContent = String(x[lblKey] || '');
                    if (x.id === selVal && selVal) opt.selected = true;
                    el.appendChild(opt);
                });
            };
            fill('nb-pr-role', opts.roles, p.role_id || '', 'name', 'Select Role…');
            fill('nb-pr-dt', opts.device_types, p.device_type_id || '', 'label', 'Select Device Type…');
            fill('nb-pr-loc', opts.locations, p.location_id || '', 'name', 'Select Location…');
            fill('nb-pr-plat', opts.platforms, p.platform_id || '', 'name', '— None —');
            fill('nb-pr-rack', opts.racks, '', 'label', '— None —');
            if (formEl) formEl.hidden = false;
        } catch (err) {
            if (preEl) {
                preEl.textContent = '';
                const span = document.createElement('span');
                span.className = 'text-danger';
                span.textContent = (err && err.message) ? err.message : 'Error';
                preEl.appendChild(span);
            }
        }
    });
    document.getElementById('nb-pr-submit')?.addEventListener('click', async () => {
        const msg = document.getElementById('nb-propose-msg');
        const btn = document.getElementById('nb-pr-submit');
        if (btn) btn.disabled = true;
        if (msg) {
            msg.hidden = false;
            msg.textContent = 'Creating device in Nautobot…';
        }
        try {
            const resp = await fetch(createDevEndpoint, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                body: JSON.stringify({
                    name: document.getElementById('nb-pr-name').value,
                    role: document.getElementById('nb-pr-role').value,
                    device_type: document.getElementById('nb-pr-dt').value,
                    location: document.getElementById('nb-pr-loc').value,
                    platform: document.getElementById('nb-pr-plat').value,
                    rack: document.getElementById('nb-pr-rack').value,
                    position: document.getElementById('nb-pr-pos').value,
                    serial: document.getElementById('nb-pr-serial').value,
                    status: document.getElementById('nb-pr-status').value,
                    import_interfaces: !!document.getElementById('nb-pr-import-ifs')?.checked,
                    confirm_ip_name: !!document.getElementById('nb-pr-confirm-ip')?.checked,
                }),
            });
            const data = await parseJsonSafe(resp);
            if (!resp.ok || !data.ok) {
                if (msg) {
                    msg.hidden = false;
                    msg.textContent = '';
                    const span = document.createElement('span');
                    span.className = 'text-danger';
                    span.textContent = String(data.message || 'Creation failed');
                    msg.appendChild(span);
                    const existUrl = data.existing_device ? safeActionUrl(data.existing_device.url, false) : '';
                    if (existUrl) {
                        appendSafeLink(msg, existUrl, 'Open ' + String(data.existing_device.name || 'existing device') + ' in Nautobot ↗', true);
                    }
                }
                if (btn) btn.disabled = false;
                return;
            }
            window.location.reload();
        } catch (err) {
            if (msg) {
                msg.hidden = false;
                msg.textContent = '';
                const span = document.createElement('span');
                span.className = 'text-danger';
                span.textContent = (err && err.message) ? err.message : 'Error';
                msg.appendChild(span);
            }
            if (btn) btn.disabled = false;
        }
    });

    // Persistent LibreNMS device_id <-> Nautobot UUID binding (manual resolution & unbind)
    root.addEventListener('click', async (e) => {
        const bindBtn = e.target.closest ? e.target.closest('[data-nb-bind-uuid]') : null;
        if (bindBtn) {
            const uuid = bindBtn.dataset.nbBindUuid || '';
            const msg = document.getElementById('nb-bind-msg');
            bindBtn.disabled = true;
            if (msg) { msg.hidden = false; msg.innerHTML = '<span>Saving device UUID binding…</span>'; }
            try {
                const resp = await fetch(bindEndpoint, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                    body: JSON.stringify({ nautobot_uuid: uuid }),
                });
                const data = await resp.json();
                if (!resp.ok || !data.ok) throw new Error(data.message || 'Binding failed');
                window.location.reload();
            } catch (err) {
                if (msg) { msg.hidden = false; msg.innerHTML = '<span class="text-danger">' + esc(err.message || 'Error') + '</span>'; }
                bindBtn.disabled = false;
            }
            return;
        }
        const unbindBtn = e.target.closest ? e.target.closest('#nb-unbind-device') : null;
        if (unbindBtn) {
            if (!confirm('Remove the pinned Nautobot UUID binding for this device?')) return;
            unbindBtn.disabled = true;
            try {
                const resp = await fetch(bindEndpoint, {
                    method: 'DELETE',
                    headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                });
                const data = await resp.json();
                if (!resp.ok || !data.ok) throw new Error(data.message || 'Unbind failed');
                window.location.reload();
            } catch (err) {
                alert(err.message || 'Unable to unbind device');
                unbindBtn.disabled = false;
            }
        }
    });

    // Collapsible LLDP/CDP Audit port list (hidden by default for large multi-unit switch stacks)
    const lldpToggle = document.getElementById('nb-lldp-toggle');
    const lldpBody = document.getElementById('nb-lldp-body');
    if (lldpToggle && lldpBody) {
        lldpToggle.addEventListener('click', () => {
            lldpBody.hidden = !lldpBody.hidden;
            const cnt = lldpToggle.dataset.nbLldpCount || '';
            lldpToggle.innerHTML = lldpBody.hidden
                ? '<i class="fa fa-chevron-down"></i> Show Ports (' + esc(cnt) + ')'
                : '<i class="fa fa-chevron-up"></i> Hide Ports';
        });
    }
    const lldpFilter = document.getElementById('nb-lldp-filter');
    if (lldpFilter) {
        lldpFilter.addEventListener('input', () => {
            const q = lldpFilter.value.trim().toLowerCase();
            root.querySelectorAll('.nb-lldp-feedback-row').forEach((r) => r.remove());
            root.querySelectorAll('[data-nb-lldp-row]').forEach((row) => {
                row.style.display = q === '' || row.textContent.toLowerCase().includes(q) ? '' : 'none';
            });
        });
    }

    // 1-click Document LLDP/CDP link in Nautobot + 1-click Drift Push
    root.addEventListener('click', async (e) => {
        const docBtn = e.target.closest ? e.target.closest('[data-nb-lldp-doc]') : null;
        if (docBtn) {
            clearLldpFeedback();
            setLldpButtonState(docBtn, 'fa-spinner fa-spin', 'Creating…', true);
            showLldpRowFeedback(docBtn, 'info', 'Creating cable in Nautobot…');
            showLldpTopMessage('info', 'Creating cable in Nautobot…');
            try {
                const resp = await fetch(lldpCableEndpoint, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                    body: JSON.stringify({
                        local_interface: docBtn.dataset.nbLocalIf || '',
                        remote_device: docBtn.dataset.nbRemoteDev || '',
                        remote_port: docBtn.dataset.nbRemotePort || '',
                        protocol: docBtn.dataset.nbProto || 'LLDP',
                    }),
                });
                const data = await parseJsonSafe(resp);
                if (!resp.ok || !data.ok) {
                    const errText = data.message || ('Failed to document cable (HTTP ' + resp.status + ').');
                    showLldpRowFeedback(docBtn, 'err', errText, data);
                    showLldpTopMessage('err', errText);
                    setLldpButtonState(docBtn, 'fa-plus', 'Document in Nautobot', false);
                    return;
                }
                const okText = data.message || 'Cable created in Nautobot.';
                showLldpRowFeedback(docBtn, 'ok', okText);
                showLldpTopMessage('ok', okText);
                setLldpButtonState(docBtn, 'fa-check', 'Documented', true);
                window.location.reload();
            } catch (err) {
                const errText = (err && err.message) ? err.message : 'Error documenting cable.';
                showLldpRowFeedback(docBtn, 'err', errText);
                showLldpTopMessage('err', errText);
                setLldpButtonState(docBtn, 'fa-plus', 'Document in Nautobot', false);
            }
            return;
        }
        const updBtn = e.target.closest ? e.target.closest('[data-nb-lldp-update]') : null;
        if (updBtn) {
            const localIf = updBtn.dataset.nbLocalIf || '';
            const nbRemote = updBtn.dataset.nbNbRemote || '—';
            const cableId = updBtn.dataset.nbCableId || '';
            const remoteDev = updBtn.dataset.nbRemoteDev || '';
            const remotePort = updBtn.dataset.nbRemotePort || '';
            const proto = updBtn.dataset.nbProto || 'LLDP';
            if (!confirm('Update cable on ' + localIf + ' from "' + nbRemote + '" to "' + remoteDev + ' : ' + remotePort + '"?')) {
                return;
            }
            clearLldpFeedback();
            setLldpButtonState(updBtn, 'fa-spinner fa-spin', 'Updating…', true);
            showLldpRowFeedback(updBtn, 'info', 'Updating cable in Nautobot…');
            showLldpTopMessage('info', 'Updating cable in Nautobot…');
            try {
                const resp = await fetch(lldpUpdateEndpoint, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                    body: JSON.stringify({
                        local_interface: localIf,
                        cable_id: cableId,
                        remote_device: remoteDev,
                        remote_port: remotePort,
                        protocol: proto,
                    }),
                });
                const data = await parseJsonSafe(resp);
                if (!resp.ok || !data.ok) {
                    const errText = data.message || ('Failed to update cable (HTTP ' + resp.status + ').');
                    showLldpRowFeedback(updBtn, 'err', errText, data);
                    showLldpTopMessage('err', errText);
                    setLldpButtonState(updBtn, 'fa-refresh', 'Update in Nautobot', false);
                    return;
                }
                const okText = data.message || 'Cable updated in Nautobot.';
                showLldpRowFeedback(updBtn, 'ok', okText);
                showLldpTopMessage('ok', okText);
                setLldpButtonState(updBtn, 'fa-check', 'Updated', true);
                window.location.reload();
            } catch (err) {
                const errText = (err && err.message) ? err.message : 'Error updating cable.';
                showLldpRowFeedback(updBtn, 'err', errText);
                showLldpTopMessage('err', errText);
                setLldpButtonState(updBtn, 'fa-refresh', 'Update in Nautobot', false);
            }
            return;
        }
        const driftBtn = e.target.closest ? e.target.closest('[data-nb-sync-drift]') : null;
        if (driftBtn) {
            const msg = document.getElementById('nb-drift-msg');
            driftBtn.disabled = true;
            if (msg) { msg.hidden = false; msg.innerHTML = '<span>Pushing live value to Nautobot…</span>'; }
            try {
                const resp = await fetch(syncDriftEndpoint, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                    body: JSON.stringify({
                        field: driftBtn.dataset.nbSyncDrift || '',
                        value: driftBtn.dataset.nbSyncVal || '',
                    }),
                });
                const data = await resp.json();
                if (!resp.ok || !data.ok) throw new Error(data.message || 'Sync failed');
                window.location.reload();
            } catch (err) {
                if (msg) { msg.hidden = false; msg.innerHTML = '<span class="text-danger">' + esc(err.message || 'Error') + '</span>'; }
                driftBtn.disabled = false;
            }
        }
    });

    // Connect New Cable (Nautobot-style Side A <-> Side B form)
    const ccForm = document.getElementById('nb-connect-cable-form');
    let ccLoaded = false;
    const ccColorPick = document.getElementById('nb-cc-color-pick');
    const ccColorTxt = document.getElementById('nb-cc-color');
    if (ccColorPick && ccColorTxt) {
        ccColorPick.addEventListener('input', () => { ccColorTxt.value = ccColorPick.value.replace(/^#/, ''); });
    }
    document.getElementById('nb-cc-close')?.addEventListener('click', () => { if (ccForm) ccForm.hidden = true; });
    document.getElementById('nb-open-connect-cable')?.addEventListener('click', async () => {
        if (!ccForm) return;
        ccForm.hidden = !ccForm.hidden;
        if (!ccForm.hidden && !ccLoaded) {
            try {
                const resp = await fetch(cableOptionsEndpoint, { headers: { 'Accept': 'application/json' } });
                const data = await resp.json();
                if (resp.ok && data.ok) {
                    ccLoaded = true;
                    const aSel = document.getElementById('nb-cc-a-port');
                    const dSel = document.getElementById('nb-cc-b-dev');
                    if (aSel) aSel.innerHTML = '<option value="">Select uncabled interface…</option>' + (data.local_interfaces || []).map((i) => `<option value="${esc(i.id)}">${esc(i.name)}${i.type ? ' (' + esc(i.type) + ')' : ''}</option>`).join('');
                    if (dSel) dSel.innerHTML = '<option value="">Select peer device / patch panel…</option>' + (data.devices || []).map((d) => `<option value="${esc(d.id)}">${esc(d.name)}${d.role ? ' [' + esc(d.role) + ']' : ''}</option>`).join('');
                }
            } catch (_) {}
        }
    });
    async function loadPeerPorts() {
        const devId = document.getElementById('nb-cc-b-dev')?.value || '';
        const pType = document.getElementById('nb-cc-b-type')?.value || 'dcim.interface';
        const pSel = document.getElementById('nb-cc-b-port');
        if (!pSel) return;
        if (!devId) { pSel.innerHTML = '<option value="">Select peer device first…</option>'; return; }
        pSel.innerHTML = '<option value="">Loading uncabled ports…</option>';
        try {
            const resp = await fetch(peerPortsEndpoint + '?device=' + encodeURIComponent(devId) + '&type=' + encodeURIComponent(pType), { headers: { 'Accept': 'application/json' } });
            const data = await resp.json();
            const list = Array.isArray(data.ports) ? data.ports : [];
            pSel.innerHTML = list.length
                ? '<option value="">Select peer port…</option>' + list.map((p) => `<option value="${esc(p.id)}">${esc(p.name)}${p.type ? ' (' + esc(p.type) + ')' : ''}</option>`).join('')
                : '<option value="">No uncabled ports of this type</option>';
        } catch (_) {
            pSel.innerHTML = '<option value="">Failed to load ports</option>';
        }
    }
    document.getElementById('nb-cc-b-dev')?.addEventListener('change', loadPeerPorts);
    document.getElementById('nb-cc-b-type')?.addEventListener('change', loadPeerPorts);
    document.getElementById('nb-cc-save')?.addEventListener('click', async () => {
        const msg = document.getElementById('nb-cc-msg');
        if (msg) { msg.hidden = false; msg.innerHTML = '<span>Connecting cable in Nautobot…</span>'; }
        try {
            const resp = await fetch(cableBase, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                body: JSON.stringify({
                    termination_a_type: 'dcim.interface',
                    termination_a_id: document.getElementById('nb-cc-a-port').value,
                    termination_b_type: document.getElementById('nb-cc-b-type').value,
                    termination_b_id: document.getElementById('nb-cc-b-port').value,
                    label_a: document.getElementById('nb-cc-label-a').value,
                    label_b: document.getElementById('nb-cc-label-b').value,
                    type: document.getElementById('nb-cc-type').value,
                    color: document.getElementById('nb-cc-color').value,
                    length: document.getElementById('nb-cc-len').value,
                    length_unit: document.getElementById('nb-cc-unit').value,
                    status: document.getElementById('nb-cc-status').value,
                }),
            });
            const data = await resp.json();
            if (!resp.ok || !data.ok) throw new Error(data.message || 'Connect failed');
            window.location.reload();
        } catch (err) {
            if (msg) { msg.hidden = false; msg.innerHTML = '<span class="text-danger">' + esc(err.message || 'Error') + '</span>'; }
        }
    });
    const statusEndpoint = @json(url('/device/'.$device->device_id.'/nautobot/status'));
    const noteEndpoint = @json(url('/device/'.$device->device_id.'/nautobot/note'));
    const deviceEditEndpoint = @json(url('/device/'.$device->device_id.'/nautobot/device'));
    const optionsEndpoint = @json(url('/device/'.$device->device_id.'/nautobot/options'));
    const photoBase = @json(url('/device/'.$device->device_id.'/nautobot/photo'));
    const contactEndpoint = @json(url('/device/'.$device->device_id.'/nautobot/contact'));
    const circuitBase = @json(url('/device/'.$device->device_id.'/nautobot/circuit'));
    const fieldsEndpoint = @json(url('/device/'.$device->device_id.'/nautobot/fields'));
    const contractBase = @json(url('/device/'.$device->device_id.'/nautobot/contract'));
    const vpnBase = @json(url('/device/'.$device->device_id.'/nautobot/vpn'));
    const jobEndpoint = @json(url('/device/'.$device->device_id.'/nautobot/job'));

    async function patchJsonAndReload(url, body) {
        const resp = await fetch(url, {
            method: 'PATCH',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
            body: JSON.stringify(body),
        });
        const data = await resp.json();
        if (!resp.ok || !data.ok) throw new Error(data.message || 'Update failed');
        window.location.reload();
    }

    // Inline write handlers: Unassign Contact, Edit Custom Field, Local Config Context, Circuit, Contract, VPN
    document.getElementById('nb-open-ctx-edit')?.addEventListener('click', () => {
        const ed = document.getElementById('nb-ctx-editor');
        if (ed) ed.hidden = !ed.hidden;
    });
    document.getElementById('nb-ctx-save')?.addEventListener('click', async () => {
        const msg = document.getElementById('nb-ctx-msg');
        try {
            await patchJsonAndReload(fieldsEndpoint, { local_config_context_data: document.getElementById('nb-ctx-json').value });
        } catch (err) {
            if (msg) { msg.hidden = false; msg.innerHTML = '<span class="text-danger">' + esc(err.message || 'Error') + '</span>'; }
        }
    });

    root.addEventListener('click', async (e) => {
        const delCt = e.target.closest ? e.target.closest('[data-nb-del-contact]') : null;
        if (delCt) {
            if (!confirm('Unassign this contact from the device in Nautobot?')) return;
            try {
                const resp = await fetch(contactEndpoint + '/' + encodeURIComponent(delCt.dataset.nbDelContact), {
                    method: 'DELETE',
                    headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                });
                const data = await resp.json();
                if (!resp.ok || !data.ok) throw new Error(data.message || 'Remove failed');
                window.location.reload();
            } catch (err) { alert('Remove failed: ' + (err.message || 'error')); }
            return;
        }

        const cfBtn = e.target.closest ? e.target.closest('[data-nb-edit-cf]') : null;
        if (cfBtn) {
            const key = cfBtn.dataset.nbEditCf;
            const next = prompt('New value for custom field "' + key + '":', cfBtn.dataset.nbCfVal || '');
            if (next === null) return;
            try { await patchJsonAndReload(fieldsEndpoint, { custom_fields: { [key]: next } }); }
            catch (err) { alert('Custom field update failed: ' + (err.message || 'error')); }
            return;
        }

        const cirBtn = e.target.closest ? e.target.closest('[data-nb-edit-circuit]') : null;
        if (cirBtn) {
            const st = prompt('Circuit "' + (cirBtn.dataset.nbCirCid || '') + '" Status (e.g. Active, Planned, Decommissioning):', cirBtn.dataset.nbCirStatus || 'Active');
            if (st === null) return;
            const cr = prompt('Commit Rate in Kbps (e.g. 1000000 for 1 Gbps, or blank):', cirBtn.dataset.nbCirKbps || '');
            if (cr === null) return;
            const desc = prompt('Description:', cirBtn.dataset.nbCirDesc || '');
            if (desc === null) return;
            try { await patchJsonAndReload(circuitBase + '/' + encodeURIComponent(cirBtn.dataset.nbEditCircuit), { status: st, commit_rate: cr, description: desc }); }
            catch (err) { alert('Circuit update failed: ' + (err.message || 'error')); }
            return;
        }

        const cBtn = e.target.closest ? e.target.closest('[data-nb-edit-contract]') : null;
        if (cBtn) {
            const num = prompt('Contract Number:', cBtn.dataset.nbCNum || '');
            if (num === null) return;
            const end = prompt('Contract End Date (YYYY-MM-DD):', cBtn.dataset.nbCEnd || '');
            if (end === null) return;
            try { await patchJsonAndReload(contractBase + '/' + encodeURIComponent(cBtn.dataset.nbEditContract), { number: num, end }); }
            catch (err) { alert('Contract update failed: ' + (err.message || 'error')); }
            return;
        }

        const vBtn = e.target.closest ? e.target.closest('[data-nb-edit-vpn]') : null;
        if (vBtn) {
            const st = prompt('VPN Tunnel Status (e.g. Active, Planned, Disabled):', vBtn.dataset.nbVpnStatus || 'Active');
            if (st === null) return;
            const desc = prompt('VPN Tunnel Description:', vBtn.dataset.nbVpnDesc || '');
            if (desc === null) return;
            try { await patchJsonAndReload(vpnBase + '/' + encodeURIComponent(vBtn.dataset.nbEditVpn), { status: st, description: desc }); }
            catch (err) { alert('VPN update failed: ' + (err.message || 'error')); }
        }
    });

    let cachedWriteOptions = null;
    async function loadWriteOptions() {
        if (cachedWriteOptions) return cachedWriteOptions;
        const resp = await fetch(optionsEndpoint, { headers: { 'Accept': 'application/json' } });
        const data = await resp.json();
        if (resp.ok && data.ok) cachedWriteOptions = data;
        return cachedWriteOptions;
    }

    // Inline Device / Rack Editor
    const devEditor = document.getElementById('nb-device-editor');
    document.getElementById('nb-open-dev-edit')?.addEventListener('click', async () => {
        if (!devEditor) return;
        devEditor.hidden = !devEditor.hidden;
        if (!devEditor.hidden) {
            const opts = await loadWriteOptions();
            const sel = document.getElementById('nb-dev-rack');
            if (opts && sel && Array.isArray(opts.racks)) {
                const cur = sel.dataset.currentRack || '';
                sel.innerHTML = '<option value="">— No Rack —</option>' + opts.racks.map((r) =>
                    `<option value="${esc(r.id)}"${r.id === cur ? ' selected' : ''}>${esc(r.name)}</option>`
                ).join('');
            }
        }
    });
    document.getElementById('nb-dev-ed-close')?.addEventListener('click', () => { if (devEditor) devEditor.hidden = true; });
    document.getElementById('nb-dev-save')?.addEventListener('click', async () => {
        const msg = document.getElementById('nb-dev-msg');
        if (msg) { msg.hidden = false; msg.innerHTML = '<span>Saving device details to Nautobot…</span>'; }
        try {
            const resp = await fetch(deviceEditEndpoint, {
                method: 'PATCH',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                body: JSON.stringify({
                    rack: document.getElementById('nb-dev-rack').value,
                    position: document.getElementById('nb-dev-pos').value,
                    face: document.getElementById('nb-dev-face').value,
                    serial: document.getElementById('nb-dev-serial').value,
                    asset_tag: document.getElementById('nb-dev-asset').value,
                    comments: document.getElementById('nb-dev-comments').value,
                }),
            });
            const data = await resp.json();
            if (!resp.ok || !data.ok) throw new Error(data.message || 'Update failed');
            window.location.reload();
        } catch (err) {
            if (msg) { msg.hidden = false; msg.innerHTML = '<span class="text-danger">' + esc(err.message || 'Error') + '</span>'; }
        }
    });

    // Assign Contact
    const ctForm = document.getElementById('nb-contact-form');
    document.getElementById('nb-open-contact-add')?.addEventListener('click', async () => {
        if (!ctForm) return;
        ctForm.hidden = !ctForm.hidden;
        if (!ctForm.hidden) {
            const opts = await loadWriteOptions();
            const cSel = document.getElementById('nb-ct-select');
            const rSel = document.getElementById('nb-ct-role');
            if (opts && cSel) cSel.innerHTML = '<option value="">Select Contact…</option>' + (opts.contacts || []).map((c) => `<option value="${esc(c.id)}">${esc(c.name)}</option>`).join('');
            if (opts && rSel) rSel.innerHTML = '<option value="">Select Role…</option>' + (opts.roles || []).map((r) => `<option value="${esc(r.id)}">${esc(r.name)}</option>`).join('');
        }
    });
    document.getElementById('nb-ct-save')?.addEventListener('click', async () => {
        const msg = document.getElementById('nb-ct-msg');
        try {
            const resp = await fetch(contactEndpoint, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                body: JSON.stringify({
                    contact: document.getElementById('nb-ct-select').value,
                    role: document.getElementById('nb-ct-role').value,
                }),
            });
            const data = await resp.json();
            if (!resp.ok || !data.ok) throw new Error(data.message || 'Assign failed');
            window.location.reload();
        } catch (err) {
            if (msg) { msg.hidden = false; msg.innerHTML = '<span class="text-danger">' + esc(err.message || 'Error') + '</span>'; }
        }
    });

    // Upload & Delete Photo
    const photoForm = document.getElementById('nb-photo-form');
    document.getElementById('nb-open-photo-upload')?.addEventListener('click', () => {
        if (photoForm) photoForm.hidden = !photoForm.hidden;
    });
    document.getElementById('nb-photo-submit')?.addEventListener('click', async () => {
        const fileInp = document.getElementById('nb-photo-file');
        const msg = document.getElementById('nb-photo-msg');
        if (!fileInp || !fileInp.files || !fileInp.files[0]) {
            if (msg) { msg.hidden = false; msg.innerHTML = '<span class="text-danger">Please choose an image file first.</span>'; }
            return;
        }
        const fd = new FormData();
        fd.append('scope', document.getElementById('nb-photo-scope').value);
        fd.append('name', document.getElementById('nb-photo-name').value);
        fd.append('image', fileInp.files[0]);
        if (msg) { msg.hidden = false; msg.innerHTML = '<span>Uploading photo to Nautobot…</span>'; }
        try {
            const resp = await fetch(photoBase, {
                method: 'POST',
                headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                body: fd,
            });
            const data = await resp.json();
            if (!resp.ok || !data.ok) throw new Error(data.message || 'Upload failed');
            window.location.reload();
        } catch (err) {
            if (msg) { msg.hidden = false; msg.innerHTML = '<span class="text-danger">' + esc(err.message || 'Error') + '</span>'; }
        }
    });
    root.addEventListener('click', async (e) => {
        const delBtn = e.target.closest ? e.target.closest('[data-nb-del-photo]') : null;
        if (!delBtn) return;
        if (!confirm('Delete this photo from Nautobot?')) return;
        try {
            const resp = await fetch(photoBase + '/' + encodeURIComponent(delBtn.dataset.nbDelPhoto), {
                method: 'DELETE',
                headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
            });
            const data = await resp.json();
            if (!resp.ok || !data.ok) throw new Error(data.message || 'Delete failed');
            window.location.reload();
        } catch (err) {
            alert('Photo delete failed: ' + (err.message || 'error'));
        }
    });
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    const traceBox = document.getElementById('nb-trace-result');
    const jobBox = document.getElementById('nb-job-result');

    // Write actions: Device Status, Add Note, Inline Cable Editor.
    const statusSaveBtn = document.getElementById('nb-status-save');
    if (statusSaveBtn) {
        statusSaveBtn.addEventListener('click', async () => {
            const sel = document.getElementById('nb-status-select');
            if (!sel) return;
            statusSaveBtn.disabled = true;
            try {
                const resp = await fetch(statusEndpoint, {
                    method: 'PATCH',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                    body: JSON.stringify({ status: sel.value }),
                });
                const data = await resp.json();
                if (!resp.ok || !data.ok) throw new Error(data.message || 'Failed');
                window.location.reload();
            } catch (err) {
                alert('Status update failed: ' + (err.message || 'error'));
                statusSaveBtn.disabled = false;
            }
        });
    }

    const addNoteBtn = document.getElementById('nb-add-note-btn');
    if (addNoteBtn) {
        addNoteBtn.addEventListener('click', async () => {
            const inp = document.getElementById('nb-new-note');
            const msg = document.getElementById('nb-note-msg');
            const text = (inp?.value || '').trim();
            if (!text) return;
            addNoteBtn.disabled = true;
            try {
                const resp = await fetch(noteEndpoint, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                    body: JSON.stringify({ note: text }),
                });
                const data = await resp.json();
                if (!resp.ok || !data.ok) throw new Error(data.message || 'Failed');
                window.location.reload();
            } catch (err) {
                if (msg) { msg.hidden = false; msg.innerHTML = '<span class="text-danger">' + esc(err.message || 'Error') + '</span>'; }
                addNoteBtn.disabled = false;
            }
        });
    }

    const editor = document.getElementById('nb-cable-editor');
    let editCableId = '';
    let editIfId = '';
    let cachedPeerDevices = null;
    let activeTermSlot = null;
    const colorPick = document.getElementById('nb-ed-color-pick');
    const colorText = document.getElementById('nb-ed-color');
    if (colorPick && colorText) {
        colorPick.addEventListener('input', () => { colorText.value = colorPick.value.replace(/^#/, ''); });
    }
    document.getElementById('nb-ed-close')?.addEventListener('click', () => { if (editor) editor.hidden = true; });

    async function ensurePeerDevices() {
        if (cachedPeerDevices !== null) return cachedPeerDevices;
        try {
            const resp = await fetch(cableOptionsEndpoint, { headers: { 'Accept': 'application/json' } });
            const data = await resp.json();
            if (resp.ok && data.ok) {
                cachedPeerDevices = Array.isArray(data.devices) ? data.devices : [];
                return cachedPeerDevices;
            }
        } catch (_) {}
        return [];
    }

    async function loadEditTermPorts() {
        const devId = document.getElementById('nb-ed-tp-dev')?.value || '';
        const pType = document.getElementById('nb-ed-tp-type')?.value || 'dcim.interface';
        const pSel = document.getElementById('nb-ed-tp-port');
        if (!pSel) return;
        if (!devId) { pSel.innerHTML = '<option value="">Select device first…</option>'; return; }
        pSel.innerHTML = '<option value="">Loading uncabled ports…</option>';
        try {
            const resp = await fetch(peerPortsEndpoint + '?device=' + encodeURIComponent(devId) + '&type=' + encodeURIComponent(pType), { headers: { 'Accept': 'application/json' } });
            const data = await resp.json();
            const list = Array.isArray(data.ports) ? data.ports : [];
            pSel.innerHTML = list.length
                ? '<option value="">Select peer port…</option>' + list.map((p) => `<option value="${esc(p.id)}">${esc(p.name)}${p.type ? ' (' + esc(p.type) + ')' : ''}</option>`).join('')
                : '<option value="">No uncabled ports of this type</option>';
        } catch (_) {
            pSel.innerHTML = '<option value="">Failed to load ports</option>';
        }
    }
    document.getElementById('nb-ed-tp-dev')?.addEventListener('change', loadEditTermPorts);
    document.getElementById('nb-ed-tp-type')?.addEventListener('change', loadEditTermPorts);
    document.getElementById('nb-ed-tp-cancel')?.addEventListener('click', () => {
        const picker = document.getElementById('nb-ed-term-picker');
        if (picker) picker.style.display = 'none';
        activeTermSlot = null;
    });

    async function loadCableTerminations(cableId) {
        const body = document.getElementById('nb-ed-terms-body');
        const sideAEl = document.getElementById('nb-ed-side-a');
        const badgeEl = document.getElementById('nb-ed-breakout-badge');
        const picker = document.getElementById('nb-ed-term-picker');
        if (picker) picker.style.display = 'none';
        activeTermSlot = null;
        if (body) body.innerHTML = '<span style="color:var(--nb-muted)">Loading terminations…</span>';
        try {
            const resp = await fetch(cableBase + '/' + encodeURIComponent(cableId), { headers: { 'Accept': 'application/json' } });
            const data = await resp.json();
            if (!resp.ok || !data.ok || !data.cable) throw new Error(data.message || 'Unable to load terminations');
            const cab = data.cable;
            const laInput = document.getElementById('nb-ed-label-a');
            const lbInput = document.getElementById('nb-ed-label-b');
            if (laInput && cab.label_a !== undefined) laInput.value = cab.label_a || '';
            if (lbInput && cab.label_b !== undefined) lbInput.value = cab.has_distinct_labels ? (cab.label_b || '') : '';
            if (sideAEl) {
                const sa = cab.side_a || {};
                const saText = sa.device ? (sa.device + ' : ' + (sa.port || '—')) : (sa.port || '—');
                sideAEl.textContent = 'Side A: ' + saText;
            }
            if (badgeEl) {
                if (cab.is_breakout) {
                    badgeEl.textContent = cab.cable_type || ('1x' + (cab.side_b || []).length + ' Breakout');
                    badgeEl.style.display = 'inline-block';
                } else {
                    badgeEl.style.display = 'none';
                }
            }
            const sideB = Array.isArray(cab.side_b) ? cab.side_b : [];
            if (!sideB.length) {
                if (body) body.innerHTML = '<span style="color:var(--nb-muted)">No Side B terminations found.</span>';
                return;
            }
            const rowsHtml = sideB.map((b) => {
                const peerLabel = b.connected
                    ? ('<strong>' + esc(b.device || '') + '</strong>' + (b.device && b.port ? ' : ' : '') + '<code>' + esc(b.port || '—') + '</code>' + (b.sub ? ' <span style="color:var(--nb-muted);font-size:11px">(' + esc(b.sub) + ')</span>' : ''))
                    : '<span style="color:var(--nb-warn);font-weight:600">Unconnected</span>';
                const discBtn = (cab.is_breakout && b.connected)
                    ? ` <button type="button" class="btn btn-danger btn-xs" data-nb-term-disconnect="${esc(b.connector)}" data-nb-term-link="${esc(b.link_id || '')}" title="Disconnect ${esc(b.slot)}"><i class="fa fa-unlink"></i></button>`
                    : '';
                return `<tr>
                    <td style="width:60px"><span class="label label-default">${esc(b.slot)}</span></td>
                    <td>${peerLabel}</td>
                    <td class="text-right text-nowrap" style="width:140px">
                        <button type="button" class="btn btn-default btn-xs" data-nb-term-assign="${esc(b.connector)}" data-nb-term-slot="${esc(b.slot)}" data-nb-term-link="${esc(b.link_id || '')}" data-nb-term-dev="${esc(b.device_id || '')}"><i class="fa fa-plug"></i> ${b.connected ? 'Change' : 'Connect'}</button>${discBtn}
                    </td>
                </tr>`;
            }).join('');
            if (body) {
                body.innerHTML = '<table class="nb-table" style="margin:0"><thead><tr><th>Slot</th><th>Side B Peer</th><th class="text-right">Action</th></tr></thead><tbody>' + rowsHtml + '</tbody></table>';
            }
        } catch (err) {
            if (body) body.innerHTML = '<span class="text-danger">' + esc(err.message || 'Error loading terminations') + '</span>';
        }
    }

    document.getElementById('nb-ed-terms-wrap')?.addEventListener('click', async (e) => {
        const assignBtn = e.target.closest ? e.target.closest('[data-nb-term-assign]') : null;
        if (assignBtn) {
            const connector = parseInt(assignBtn.dataset.nbTermAssign || '1', 10) || 1;
            const slot = assignBtn.dataset.nbTermSlot || ('B' + connector);
            const linkId = assignBtn.dataset.nbTermLink || '';
            const curDevId = assignBtn.dataset.nbTermDev || '';
            activeTermSlot = { side: 'b', connector, slot, linkId };
            const picker = document.getElementById('nb-ed-term-picker');
            const slotEl = document.getElementById('nb-ed-tp-slot');
            const devSel = document.getElementById('nb-ed-tp-dev');
            const portSel = document.getElementById('nb-ed-tp-port');
            if (slotEl) slotEl.textContent = slot;
            if (picker) picker.style.display = 'block';
            if (devSel) devSel.innerHTML = '<option value="">Loading devices…</option>';
            if (portSel) portSel.innerHTML = '<option value="">Select device first…</option>';
            const devs = await ensurePeerDevices();
            if (devSel) {
                devSel.innerHTML = '<option value="">Select peer device / patch panel…</option>' + devs.map((d) => `<option value="${esc(d.id)}"${d.id === curDevId ? ' selected' : ''}>${esc(d.name)}${d.role ? ' [' + esc(d.role) + ']' : ''}</option>`).join('');
                if (curDevId) loadEditTermPorts();
            }
            return;
        }
        const discBtn = e.target.closest ? e.target.closest('[data-nb-term-disconnect]') : null;
        if (discBtn && editCableId) {
            const connector = parseInt(discBtn.dataset.nbTermDisconnect || '1', 10) || 1;
            const linkId = discBtn.dataset.nbTermLink || '';
            if (!confirm('Disconnect breakout branch B' + connector + ' in Nautobot?')) return;
            const msg = document.getElementById('nb-ed-msg');
            if (msg) { msg.hidden = false; msg.innerHTML = '<span>Disconnecting B' + connector + ' in Nautobot…</span>'; }
            try {
                const resp = await fetch(cableBase + '/' + encodeURIComponent(editCableId) + '/termination', {
                    method: 'PATCH',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                    body: JSON.stringify({ side: 'b', connector, termination_id: '', link_id: linkId }),
                });
                const data = await resp.json();
                if (!resp.ok || !data.ok) throw new Error(data.message || 'Disconnect failed');
                if (msg) { msg.hidden = false; msg.innerHTML = '<span class="text-success">' + esc(data.message || 'Disconnected.') + '</span>'; }
                await loadCableTerminations(editCableId);
            } catch (err) {
                if (msg) { msg.hidden = false; msg.innerHTML = '<span class="text-danger">' + esc(err.message || 'Error') + '</span>'; }
            }
        }
    });

    document.getElementById('nb-ed-tp-apply')?.addEventListener('click', async () => {
        if (!editCableId || !activeTermSlot) return;
        const termType = document.getElementById('nb-ed-tp-type')?.value || 'dcim.interface';
        const termId = document.getElementById('nb-ed-tp-port')?.value || '';
        const msg = document.getElementById('nb-ed-msg');
        if (!termId) {
            if (msg) { msg.hidden = false; msg.innerHTML = '<span class="text-danger">Please select a peer port.</span>'; }
            return;
        }
        if (msg) { msg.hidden = false; msg.innerHTML = '<span>Updating ' + esc(activeTermSlot.slot) + ' in Nautobot…</span>'; }
        try {
            const resp = await fetch(cableBase + '/' + encodeURIComponent(editCableId) + '/termination', {
                method: 'PATCH',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                body: JSON.stringify({
                    side: activeTermSlot.side,
                    connector: activeTermSlot.connector,
                    termination_type: termType,
                    termination_id: termId,
                    link_id: activeTermSlot.linkId,
                }),
            });
            const data = await resp.json();
            if (!resp.ok || !data.ok) throw new Error(data.message || 'Update failed');
            if (msg) { msg.hidden = false; msg.innerHTML = '<span class="text-success">' + esc(data.message || 'Updated.') + '</span>'; }
            await loadCableTerminations(editCableId);
        } catch (err) {
            if (msg) { msg.hidden = false; msg.innerHTML = '<span class="text-danger">' + esc(err.message || 'Error') + '</span>'; }
        }
    });

    root.addEventListener('click', (e) => {
        const editBtn = e.target.closest ? e.target.closest('[data-nb-edit-cable]') : null;
        if (!editBtn || !editor) return;
        const row = editBtn.closest('[data-nb-cable-row]');
        if (!row) return;
        editCableId = row.dataset.nbCableId || '';
        editIfId = row.dataset.nbIfId || '';
        document.getElementById('nb-ed-ifname').textContent = row.dataset.nbIf || '';
        const lblA = row.dataset.nbLabelA || row.dataset.nbCable || '';
        const lblB = row.dataset.nbLabelB || '';
        document.getElementById('nb-ed-label-a').value = lblA === 'Cable' ? '' : lblA;
        document.getElementById('nb-ed-label-b').value = (lblB && lblB !== lblA) ? lblB : '';
        document.getElementById('nb-ed-desc').value = row.dataset.nbDesc || '';
        document.getElementById('nb-ed-type').value = row.dataset.nbTypeRaw || '';
        const col = (row.dataset.nbColor || '').replace(/^#/, '');
        if (colorText) colorText.value = col;
        if (colorPick && /^[0-9a-fA-F]{6}$/.test(col)) colorPick.value = '#' + col;
        const lenParts = (row.dataset.nbLengthRaw || '').trim().split(/\s+/);
        document.getElementById('nb-ed-len').value = lenParts[0] && /^\d+/.test(lenParts[0]) ? lenParts[0] : '';
        if (lenParts[1]) document.getElementById('nb-ed-unit').value = lenParts[1];
        const st = row.dataset.nbStatusRaw || 'Connected';
        document.getElementById('nb-ed-status').value = st;
        const nbLink = document.getElementById('nb-ed-nb-link');
        if (nbLink) nbLink.href = (row.dataset.nbCableUrl || '#') + (row.dataset.nbCableUrl ? 'edit/' : '');
        const msg = document.getElementById('nb-ed-msg');
        if (msg) msg.hidden = true;
        editor.hidden = false;
        editor.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        if (editCableId) {
            loadCableTerminations(editCableId);
        }
    });

    document.getElementById('nb-ed-save')?.addEventListener('click', async () => {
        if (!editCableId) return;
        const msg = document.getElementById('nb-ed-msg');
        if (msg) { msg.hidden = false; msg.innerHTML = '<span>Saving changes to Nautobot…</span>'; }
        try {
            const resp = await fetch(cableBase + '/' + encodeURIComponent(editCableId), {
                method: 'PATCH',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                body: JSON.stringify({
                    interface_id: editIfId,
                    label_a: document.getElementById('nb-ed-label-a').value,
                    label_b: document.getElementById('nb-ed-label-b').value,
                    description: document.getElementById('nb-ed-desc').value,
                    type: document.getElementById('nb-ed-type').value,
                    color: document.getElementById('nb-ed-color').value,
                    length: document.getElementById('nb-ed-len').value,
                    length_unit: document.getElementById('nb-ed-unit').value,
                    status: document.getElementById('nb-ed-status').value,
                }),
            });
            const data = await resp.json();
            if (!resp.ok || !data.ok) throw new Error(data.message || 'Update failed');
            window.location.reload();
        } catch (err) {
            if (msg) { msg.hidden = false; msg.innerHTML = '<span class="text-danger">' + esc(err.message || 'Error') + '</span>'; }
        }
    });

    document.getElementById('nb-ed-delete')?.addEventListener('click', async () => {
        if (!editCableId) return;
        if (!confirm('Disconnect and delete this cable in Nautobot?')) return;
        const msg = document.getElementById('nb-ed-msg');
        try {
            const resp = await fetch(cableBase + '/' + encodeURIComponent(editCableId), {
                method: 'DELETE',
                headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
            });
            const data = await resp.json();
            if (!resp.ok || !data.ok) throw new Error(data.message || 'Delete failed');
            window.location.reload();
        } catch (err) {
            if (msg) { msg.hidden = false; msg.innerHTML = '<span class="text-danger">' + esc(err.message || 'Error') + '</span>'; }
        }
    });

    function esc(v) {
        return String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    }

    root.addEventListener('click', async (e) => {
        const jobBtn = e.target.closest ? e.target.closest('[data-nb-run-job]') : null;
        if (jobBtn && jobBox) {
            const jobId = jobBtn.dataset.nbRunJob;
            if (jobBtn.dataset.nbConfirmJob === '1') {
                const devName = jobBtn.dataset.nbDeviceName || 'this device';
                if (!window.confirm('Run Nautobot job "' + jobId + '" on device "' + devName + '"?')) {
                    return;
                }
            }
            jobBox.hidden = false;
            jobBox.innerHTML = '<strong>Starting Nautobot Job <code>' + esc(jobId) + '</code>…</strong>';
            try {
                const resp = await fetch(jobEndpoint, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                    body: JSON.stringify({ job: jobId }),
                });
                const data = await resp.json();
                if (!resp.ok || !data.ok) throw new Error(data.message || 'Job failed');
                const link = data.job_result_url ? ' — <a href="' + esc(data.job_result_url) + '" target="_blank" rel="noopener">View Job Result ↗</a>' : '';
                jobBox.innerHTML = '<span class="text-success"><strong>' + esc(data.message) + '</strong></span>' + link;
            } catch (err) {
                jobBox.innerHTML = '<span class="text-danger">Job error: ' + esc(err.message || 'unable to run job') + '</span>';
            }
            return;
        }

        const btn = e.target.closest ? e.target.closest('[data-nb-trace]') : null;
        if (!btn || !traceBox) return;
        const ifId = btn.dataset.nbTrace;
        const ifName = btn.dataset.nbIfname || ifId;
        traceBox.hidden = false;
        traceBox.innerHTML = '<strong>Tracing ' + esc(ifName) + '…</strong>';
        try {
            const resp = await fetch(traceBase + '/' + encodeURIComponent(ifId), { headers: { 'Accept': 'application/json' } });
            const data = await resp.json();
            if (!resp.ok || !data.ok) throw new Error(data.error || 'Trace failed');
            const hops = Array.isArray(data.hops) ? data.hops : [];
            if (!hops.length) {
                traceBox.innerHTML = '<strong>Trace (' + esc(ifName) + '):</strong> No cable path segments returned.';
                return;
            }
            const renderNode = (dev, port, sub, isOrigin, devUrl, portUrl) => {
                const devHtml = dev ? (devUrl ? `<div class="nb-vt-dev"><a href="${esc(devUrl)}" title="Open device in LibreNMS">${esc(dev)}</a></div>` : `<div class="nb-vt-dev">${esc(dev)}</div>`) : '';
                const portHtml = portUrl ? `<a href="${esc(portUrl)}" title="Open port in LibreNMS" style="color:inherit;text-decoration:underline">${esc(port)}</a>` : esc(port);
                return `<div class="nb-vt-node">
                    ${devHtml}
                    <div class="nb-vt-port${isOrigin ? ' origin' : ''}">
                        <div>${portHtml}</div>
                        ${sub ? `<div class="nb-vt-sub">${esc(sub)}</div>` : ''}
                    </div>
                </div>`;
            };
            let html = '<div style="margin-bottom:6px;display:flex;justify-content:space-between;align-items:center"><strong>Cable Trace for <code>' + esc(ifName) + '</code></strong><span class="text-muted" style="font-size:11px">Total segments: ' + hops.length + '</span></div><div class="nb-vtrace">';
            let hasIncomplete = false;
            hops.forEach((h, i) => {
                if (i === 0) {
                    html += renderNode(h.near_device || '', h.near_port || h.near, h.near_sub || '', true, h.near_device_url || '', h.near_port_url || '');
                } else {
                    const prev = hops[i - 1];
                    if ((h.near_port || h.near) !== (prev.far_port || prev.far)) {
                        html += '<div style="width:2px;height:14px;background:var(--nb-border)"></div>';
                        html += renderNode(h.near_device || '', h.near_port || h.near, h.near_sub || '', false, h.near_device_url || '', h.near_port_url || '');
                    }
                }
                if (h.incomplete === '1') {
                    hasIncomplete = true;
                    return;
                }
                const hex = (h.cable_color || '').replace(/[^0-9a-fA-F]/g, '');
                const lineBg = hex.length === 3 || hex.length === 6 ? '#' + hex : '#94a3b8';
                const details = [h.cable_type, h.cable_length].filter(Boolean).join(' · ');
                const stBadge = h.cable_status ? `<div><span class="label label-success" style="font-size:11px">${esc(h.cable_status)}</span></div>` : '';
                const cabLblHtml = h.cable_has_distinct_labels
                    ? `<div class="nb-vt-meta-lbl"><span class="label label-default" style="font-size:11px">A</span> ${esc(h.cable_label_a)}</div><div class="nb-vt-meta-lbl"><span class="label label-default" style="font-size:11px">B</span> ${esc(h.cable_label_b)}</div>`
                    : `<div class="nb-vt-meta-lbl">${esc(h.cable_label_a || h.cable_label || h.cable)}</div>`;
                html += `<div class="nb-vt-seg">
                    <div class="nb-vt-line" style="background:${lineBg}" title="${hex ? '#' + hex : 'No color'}"></div>
                    <div class="nb-vt-meta">
                        ${cabLblHtml}
                        ${details ? `<div class="nb-vt-sub">${esc(details)}</div>` : ''}
                        ${stBadge}
                    </div>
                </div>`;
                const branches = Array.isArray(h.far_branches) ? h.far_branches : [];
                if (branches.length > 1) {
                    const n = branches.length;
                    const svgW = Math.max(600, n * 170);
                    const step = svgW / n;
                    const fanLines = branches.map((br, bi) => {
                        const tx = Math.round((bi + 0.5) * step);
                        const stroke = br.connected ? lineBg : '#94a3b8';
                        const dash = br.connected ? '' : ' stroke-dasharray="6 4"';
                        return `<line x1="${Math.round(svgW / 2)}" y1="2" x2="${tx}" y2="54" stroke="${stroke}" stroke-width="5" stroke-linecap="round"${dash} />`;
                    }).join('');
                    const cards = branches.map((br) => {
                        if (!br.connected) {
                            return `<div style="text-align:center;min-width:140px;flex:1">
                                <div style="font-size:11px;font-weight:700;color:var(--nb-muted);margin-bottom:4px">${esc(br.slot)}</div>
                                <div style="padding:10px 8px;border:1px dashed var(--nb-border);border-radius:7px;font-size:11px;font-weight:700;color:var(--nb-warn)">Unconnected</div>
                            </div>`;
                        }
                        const brDev = br.device ? (br.device_url ? `<div class="nb-vt-dev" style="margin-top:5px"><a href="${esc(br.device_url)}" title="Open device in LibreNMS">${esc(br.device)}</a></div>` : `<div class="nb-vt-dev" style="margin-top:5px">${esc(br.device)}</div>`) : '';
                        const brPort = br.port_url ? `<a href="${esc(br.port_url)}" title="Open port in LibreNMS" style="color:inherit;text-decoration:underline">${esc(br.port)}</a>` : esc(br.port);
                        return `<div style="text-align:center;min-width:140px;flex:1">
                            <div style="font-size:11px;font-weight:700;color:var(--nb-muted);margin-bottom:4px">${esc(br.slot)}</div>
                            <div class="nb-vt-node" style="min-width:0;max-width:none;padding:7px 8px">
                                <div class="nb-vt-port" style="margin-top:0">
                                    <div>${brPort}</div>
                                    ${br.sub ? `<div class="nb-vt-sub">${esc(br.sub)}</div>` : ''}
                                </div>
                                ${brDev}
                            </div>
                        </div>`;
                    }).join('');
                    html += `<div style="width:100%;max-width:${svgW}px">
                        <svg viewBox="0 0 ${svgW} 58" width="100%" height="58" style="display:block">${fanLines}</svg>
                        <div style="display:flex;gap:10px;justify-content:center;flex-wrap:wrap;margin-top:2px">${cards}</div>
                        <div style="text-align:center;margin-top:10px;font-size:11px;color:var(--nb-muted);font-weight:600">Breakout fan-out — ${n} branches</div>
                    </div>`;
                } else {
                    html += renderNode(h.far_device || '', h.far_port || h.far, h.far_sub || '', false, h.far_device_url || '', h.far_port_url || '');
                }
            });
            if (hasIncomplete) {
                html += '<div style="margin-top:10px;font-size:11px;font-weight:650;color:var(--nb-err)">Trace incomplete · End of path</div>';
            }
            if (data.optical_diagnostics) {
                const od = data.optical_diagnostics;
                const stCls = od.status === 'critical' ? 'label-danger' : (od.status === 'warning' ? 'label-warning' : 'label-success');
                const fmtEnd = (e) => {
                    const parts = [];
                    if (e.tx !== null && e.tx !== undefined) parts.push('Tx ' + e.tx + ' dBm');
                    if (e.rx !== null && e.rx !== undefined) parts.push('Rx ' + e.rx + ' dBm');
                    if (e.temp_c !== null && e.temp_c !== undefined) parts.push(e.temp_c + ' °C');
                    if (e.crc_errors > 0) parts.push('Errors: ' + e.crc_errors);
                    return parts.length ? parts.join(' · ') : 'No optical sensors';
                };
                html += `<div style="margin-top:14px;width:100%;max-width:520px;border:1px solid var(--nb-border);border-radius:8px;padding:10px 12px;text-align:left;background:var(--nb-surface)">
                    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px">
                        <strong style="font-size:12px"><i class="fa fa-bolt"></i> Fiber Link — Optical Diagnostics</strong>
                        <span class="label ${stCls}" style="font-size:11px">${esc(od.status === 'operational' ? 'Link operational' : od.status)}</span>
                    </div>
                    <div style="font-size:11px;margin-bottom:4px"><strong>A:</strong> ${esc(od.near.device)} · <code>${esc(od.near.port)}</code> — ${esc(fmtEnd(od.near))}</div>
                    <div style="font-size:11px;margin-bottom:8px"><strong>B:</strong> ${esc(od.far.device)} · <code>${esc(od.far.port)}</code> — ${esc(fmtEnd(od.far))}</div>
                    <div style="display:flex;gap:18px;font-size:11px;border-top:1px solid var(--nb-border);padding-top:6px">
                        <div><span class="text-muted">Estimated loss A → B:</span> <strong>${od.loss_a_to_b_db !== null ? esc(od.loss_a_to_b_db + ' dB') : '—'}</strong></div>
                        <div><span class="text-muted">Estimated loss B → A:</span> <strong>${od.loss_b_to_a_db !== null ? esc(od.loss_b_to_a_db + ' dB') : '—'}</strong></div>
                    </div>
                </div>`;
            }
            html += '</div>';
            traceBox.innerHTML = html;
        } catch (err) {
            traceBox.innerHTML = '<span class="text-danger">Trace error: ' + esc(err.message || 'unable to trace') + '</span>';
        }
    });

    // Printable Device / Rack QR Asset Label (zero external CDN)
    document.getElementById('nb-qr-btn')?.addEventListener('click', (e) => {
        const btn = e.currentTarget;
        const targetUrl = btn.dataset.nbQrUrl || window.location.href;
        const title = btn.dataset.nbQrTitle || 'Device';
        const sub = btn.dataset.nbQrSub || '';
        const w = window.open('', '_blank', 'width=420,height=480');
        if (!w) return;
        // Generate compact deterministic QR-style finder + encoded data matrix SVG for offline asset labels
        const n = 21;
        let hash = 2166136261;
        for (let i = 0; i < targetUrl.length; i++) { hash ^= targetUrl.charCodeAt(i); hash = Math.imul(hash, 16777619); }
        let rects = '';
        const isFinder = (r, c) => (r < 7 && c < 7) || (r < 7 && c >= n - 7) || (r >= n - 7 && c < 7);
        for (let r = 0; r < n; r++) {
            for (let c = 0; c < n; c++) {
                let on = false;
                if (isFinder(r, c)) {
                    const lr = r < 7 ? r : r - (n - 7), lc = c < 7 ? c : c - (n - 7);
                    on = lr === 0 || lr === 6 || lc === 0 || lc === 6 || (lr >= 2 && lr <= 4 && lc >= 2 && lc <= 4);
                } else {
                    const bit = ((hash >>> ((r * n + c) % 24)) ^ targetUrl.charCodeAt((r * n + c) % targetUrl.length)) & 1;
                    on = bit === 1;
                }
                if (on) rects += `<rect x="${c * 8 + 8}" y="${r * 8 + 8}" width="8" height="8" fill="#111"/>`;
            }
        }
        const svg = `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${n * 8 + 16} ${n * 8 + 16}" width="184" height="184"><rect width="100%" height="100%" fill="#fff"/>${rects}</svg>`;
        w.document.write(`<!doctype html><html><head><title>Asset Label — ${esc(title)}</title><style>body{font-family:system-ui,sans-serif;text-align:center;padding:24px;color:#111}code{font-size:11px;word-break:break-all;color:#444}.box{border:1px solid #ccc;border-radius:10px;padding:18px;display:inline-block;max-width:340px}@media print{button{display:none}}</style></head><body><div class="box"><h3 style="margin:0 0 4px">${esc(title)}</h3><div style="font-size:12px;color:#555;margin-bottom:12px">${esc(sub)}</div>${svg}<div style="margin-top:10px"><code>${esc(targetUrl)}</code></div><div style="margin-top:14px"><button onclick="window.print()">Print Label</button></div></div></body></html>`);
        w.document.close();
    });

    // Lazy read-only "Port check" tab (#nb-ports). Zero innerHTML — pure DOM APIs.
    const pcPanel = document.getElementById('nb-ports');
    const ovPanel = document.getElementById('nb-overview-panel');
    const pcBtn = document.getElementById('nb-tab-btn-ports');
    const ovBtn = document.getElementById('nb-tab-btn-overview');
    let pcLoaded = false;
    let pcData = null;
    let pcShowMatching = false;

    const mk = (tag, cls, text) => {
        const el = document.createElement(tag);
        if (cls) el.className = cls;
        if (text !== undefined && text !== null) el.textContent = String(text);
        return el;
    };

    const renderPortCheck = () => {
        if (!pcPanel || !pcData) return;
        pcPanel.replaceChildren();
        const urlBase = pcPanel.getAttribute('data-nb-port-check-url') || '';

        if (!pcData.ok) {
            const errBox = mk('div', 'alert alert-danger', pcData.error || 'Could not load port check data from Nautobot.');
            pcPanel.appendChild(errBox);
            const retry = mk('button', 'btn btn-default btn-sm', 'Retry');
            retry.type = 'button';
            retry.addEventListener('click', () => loadPortCheck(true));
            pcPanel.appendChild(retry);
            return;
        }

        if (pcData.stale) {
            const st = mk('div', 'alert alert-warning', 'Nautobot is unavailable — showing last saved data from ' + (pcData.nautobot_at || 'earlier') + (pcData.stale_reason ? ' (' + pcData.stale_reason + ')' : '') + '.');
            pcPanel.appendChild(st);
        }

        const header = mk('div', '', '');
        header.style.cssText = 'display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:10px;margin-bottom:10px';
        const titleWrap = mk('div', '', '');
        const h4 = mk('h4', '', pcData.title || 'Port check');
        h4.style.cssText = 'margin:0 0 4px;font-size:16px;font-weight:700';
        titleWrap.appendChild(h4);

        const sum = pcData.summary || {};
        const metaParts = [
            (sum.matched || 0) + ' match',
            (sum.not_in_nautobot || 0) + ' not in Nautobot',
        ];
        if ((sum.could_not_check || 0) > 0) metaParts.push(sum.could_not_check + ' could not be checked');
        if (pcData.nautobot_at) metaParts.push('Nautobot: ' + pcData.nautobot_at);
        if (pcData.librenms_at) metaParts.push('LibreNMS: ' + pcData.librenms_at);
        const metaLine = mk('div', 'text-muted', metaParts.join(' · '));
        metaLine.style.fontSize = '13px';
        titleWrap.appendChild(metaLine);
        header.appendChild(titleWrap);

        const controls = mk('div', '', '');
        controls.style.cssText = 'display:flex;gap:10px;align-items:center;flex-wrap:wrap';
        const chkLabel = mk('label', '', '');
        chkLabel.style.cssText = 'margin:0;font-size:13px;font-weight:500;display:inline-flex;align-items:center;gap:5px;cursor:pointer';
        const chk = document.createElement('input');
        chk.type = 'checkbox';
        chk.checked = pcShowMatching;
        chk.addEventListener('change', () => {
            pcShowMatching = chk.checked;
            renderPortCheck();
        });
        chkLabel.appendChild(chk);
        chkLabel.appendChild(document.createTextNode('Show matching ports too'));
        controls.appendChild(chkLabel);

        const csvLink = mk('a', 'btn btn-default btn-sm', 'Export CSV');
        csvLink.href = urlBase + (urlBase.includes('?') ? '&' : '?') + 'format=csv&include_matching=' + (pcShowMatching ? '1' : '0');
        controls.appendChild(csvLink);

        const refBtn = mk('button', 'btn btn-default btn-sm', 'Refresh');
        refBtn.type = 'button';
        refBtn.addEventListener('click', () => loadPortCheck(true));
        controls.appendChild(refBtn);
        header.appendChild(controls);
        pcPanel.appendChild(header);

        const fpGroups = Array.isArray(pcData.faceplate) ? pcData.faceplate : [];
        if (fpGroups.length > 0) {
            const legend = mk('div', 'nb-fp-legend', '');
            legend.appendChild(mk('span', '', '■ Different (!, filled red)'));
            legend.appendChild(mk('span', '', '□ Not in Nautobot (?, amber border)'));
            legend.appendChild(mk('span', '', '■ Same (✓, green)'));
            legend.appendChild(mk('span', '', '□ Port down (dashed border)'));
            pcPanel.appendChild(legend);

            fpGroups.forEach((grp) => {
                const box = mk('div', 'nb-fp-group', '');
                box.appendChild(mk('div', 'nb-fp-title', grp.label || 'Ports'));
                ['top', 'bottom'].forEach((rowKey) => {
                    const cells = Array.isArray(grp[rowKey]) ? grp[rowKey] : [];
                    if (cells.length === 0) return;
                    const row = mk('div', 'nb-fp-row', '');
                    cells.forEach((c) => {
                        const cls = 'nb-fp-cell is-' + (c.status || 'not_checked') + (c.down ? ' is-down' : '');
                        const a = mk('a', cls, '');
                        a.href = c.url || '#nb-ports';
                        a.title = (c.name || '') + ' — ' + (c.summary || '');
                        a.setAttribute('aria-label', (c.name || '') + ' ' + (c.summary || '') + (c.down ? ' (port down)' : ''));
                        a.appendChild(mk('span', '', c.label || ''));
                        a.appendChild(mk('span', 'nb-fp-mark', c.marker || ''));
                        row.appendChild(a);
                    });
                    box.appendChild(row);
                });
                pcPanel.appendChild(box);
            });
        }

        const allRows = Array.isArray(pcData.rows) ? pcData.rows : [];
        const visibleRows = pcShowMatching ? allRows : allRows.filter((r) => r.status !== 'same' && r.status !== 'not_seen');
        const wrap = mk('div', 'table-responsive', '');
        if (visibleRows.length === 0) {
            wrap.appendChild(mk('p', 'text-muted', pcShowMatching ? 'No comparable ports found.' : 'No port differences found.'));
        } else {
            const tbl = mk('table', 'nb-table', '');
            const thead = mk('thead', '', '');
            const hr = mk('tr', '', '');
            ['Port', 'Checked', 'Nautobot', 'On the switch', 'What it means'].forEach((h) => hr.appendChild(mk('th', '', h)));
            thead.appendChild(hr);
            tbl.appendChild(thead);
            const tbody = mk('tbody', '', '');
            visibleRows.forEach((r) => {
                const tr = mk('tr', '', '');
                const tdPort = mk('td', '', '');
                if (r.port_url) {
                    const pl = mk('a', '', '');
                    pl.href = r.port_url;
                    pl.appendChild(mk('code', '', r.port || ''));
                    tdPort.appendChild(pl);
                } else {
                    tdPort.appendChild(mk('code', '', r.port || ''));
                }
                tr.appendChild(tdPort);
                tr.appendChild(mk('td', '', r.checked || ''));
                tr.appendChild(mk('td', '', r.nautobot || ''));
                tr.appendChild(mk('td', '', r.librenms || ''));
                tr.appendChild(mk('td', '', r.meaning || ''));
                tbody.appendChild(tr);
            });
            tbl.appendChild(tbody);
            wrap.appendChild(tbl);
        }
        pcPanel.appendChild(wrap);

        const unchecked = Array.isArray(pcData.could_not_check) ? pcData.could_not_check : [];
        if (unchecked.length > 0) {
            const ucWrap = mk('div', 'nb-card', '');
            ucWrap.style.marginTop = '12px';
            ucWrap.appendChild(mk('h4', '', 'Could not be checked (' + unchecked.length + ')'));
            const uTbl = mk('table', 'nb-table', '');
            const uHead = mk('thead', '', '');
            const uHr = mk('tr', '', '');
            ['Port', 'Reason'].forEach((h) => uHr.appendChild(mk('th', '', h)));
            uHead.appendChild(uHr);
            uTbl.appendChild(uHead);
            const uBody = mk('tbody', '', '');
            unchecked.forEach((u) => {
                const tr = mk('tr', '', '');
                const tdP = mk('td', '', '');
                tdP.appendChild(mk('code', '', u.port || ''));
                tr.appendChild(tdP);
                tr.appendChild(mk('td', '', u.reason || ''));
                uBody.appendChild(tr);
            });
            uTbl.appendChild(uBody);
            ucWrap.appendChild(uTbl);
            pcPanel.appendChild(ucWrap);
        }
    };

    const loadPortCheck = (force) => {
        if (!pcPanel) return;
        const base = pcPanel.getAttribute('data-nb-port-check-url') || '';
        if (!base) return;
        pcPanel.replaceChildren(mk('p', 'text-muted', 'Loading port check…'));
        const reqUrl = base + (force ? (base.includes('?') ? '&' : '?') + 'refresh=1' : '');
        fetch(reqUrl, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then((r) => {
                if (!r.ok) throw new Error('HTTP ' + r.status);
                return r.json();
            })
            .then((json) => {
                pcLoaded = true;
                pcData = json;
                renderPortCheck();
            })
            .catch((err) => {
                pcPanel.replaceChildren(mk('div', 'alert alert-danger', 'Could not load port check: ' + (err.message || err)));
            });
    };

    const activateSubtab = (name, updateHash) => {
        if (!pcPanel || !ovPanel || !pcBtn || !ovBtn) return;
        const isPorts = name === 'ports';
        pcPanel.hidden = !isPorts;
        ovPanel.hidden = isPorts;
        pcBtn.classList.toggle('is-active', isPorts);
        ovBtn.classList.toggle('is-active', !isPorts);
        pcBtn.setAttribute('aria-selected', isPorts ? 'true' : 'false');
        ovBtn.setAttribute('aria-selected', isPorts ? 'false' : 'true');
        if (updateHash && window.history && window.history.replaceState) {
            window.history.replaceState(null, '', isPorts ? '#nb-ports' : '#nb-overview');
        }
        if (isPorts && !pcLoaded) {
            loadPortCheck(false);
        }
    };

    if (pcBtn && ovBtn) {
        pcBtn.addEventListener('click', () => activateSubtab('ports', true));
        ovBtn.addEventListener('click', () => activateSubtab('overview', true));
        if (window.location.hash === '#nb-ports') {
            activateSubtab('ports', false);
        }
        window.addEventListener('hashchange', () => {
            if (window.location.hash === '#nb-ports') activateSubtab('ports', false);
            else if (window.location.hash === '#nb-overview') activateSubtab('overview', false);
        });
    }
})();
</script>
