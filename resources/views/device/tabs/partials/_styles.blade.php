        <style>
            .nb-wrap { --nb-canvas:#eef2f7; --nb-border:#dde4ee; --nb-card:#fff; --nb-card-head:#f7f9fc; --nb-muted:#64748b; --nb-ink:#1e293b; --nb-stripe:#f8fafc; --nb-hover:#edf4fd; margin-top:12px; }
            .dark .nb-wrap { --nb-canvas:#22262b; --nb-border:#3b424b; --nb-card:#2c3137; --nb-card-head:#262b30; --nb-muted:#8e98a4; --nb-ink:#d8dde3; --nb-stripe:#323840; --nb-hover:#394350; }
            .nb-wrap > .panel-body { background:var(--nb-canvas); padding:14px 16px; }
            .nb-head { display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; }
            .nb-grid { display:grid; grid-template-columns:repeat(auto-fit, minmax(220px, 1fr)); gap:10px; margin-bottom:12px; }
            .nb-kv { border:1px solid var(--nb-border); border-left:3px solid #3b82f6; border-radius:7px; padding:10px 12px; background:var(--nb-card); box-shadow:0 1px 2px rgba(15,23,42,.04); }
            .nb-kv-label { font-size:11px; font-weight:700; color:var(--nb-muted); text-transform:uppercase; letter-spacing:.04em; margin-bottom:3px; }
            .nb-kv-val { font-size:13px; font-weight:600; color:var(--nb-ink); word-break:break-word; }
            .nb-subtabs { display:flex; flex-wrap:wrap; gap:6px; margin:0 0 14px; padding:6px; border:1px solid var(--nb-border); border-radius:8px; background:var(--nb-card); box-shadow:0 1px 2px rgba(15,23,42,.04); }
            .nb-subtab { border:1px solid transparent; background:transparent; color:var(--nb-muted); padding:6px 12px; border-radius:6px; font-size:12px; font-weight:600; cursor:pointer; display:inline-flex; align-items:center; gap:6px; transition:all .12s; }
            .nb-subtab:hover { background:var(--nb-hover); color:var(--nb-ink); }
            .nb-subtab.is-active { background:#2563eb; color:#fff; border-color:#2563eb; }
            .nb-subtab .nb-cnt { font-size:11px; padding:1px 6px; border-radius:999px; background:rgba(128,128,128,.18); }
            .nb-subtab.is-active .nb-cnt { background:rgba(255,255,255,.25); color:#fff; }
            .nb-subtab .nb-cnt.is-err { background:#dc2626; color:#fff; }
            .nb-pane[hidden] { display:none !important; }
            .nb-card { border:1px solid var(--nb-border); border-radius:8px; padding:14px 16px; margin-bottom:14px; background:var(--nb-card); box-shadow:0 1px 3px rgba(15,23,42,.05); }
            .nb-card h4 { margin:-14px -16px 12px; padding:10px 16px; border-bottom:1px solid var(--nb-border); border-radius:8px 8px 0 0; background:var(--nb-card-head); font-size:13px; font-weight:700; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; color:var(--nb-ink); }
            .nb-search { max-width:260px; height:26px; padding:2px 8px; font-size:12px; border:1px solid var(--nb-border); border-radius:5px; background:var(--nb-card); color:var(--nb-ink); }
            .nb-table { width:100%; font-size:12px; border-collapse:separate; border-spacing:0; }
            .nb-table th { padding:7px 10px; border-bottom:1px solid var(--nb-border); color:var(--nb-muted); font-size:11px; text-align:left; }
            .nb-table th.text-right { text-align:right; }
            .nb-table td { padding:7px 10px; border:0; vertical-align:top; }
            .nb-table tbody tr:nth-child(even) td { background:var(--nb-stripe); }
            .nb-table tbody tr:hover td { background:var(--nb-hover); }
            .nb-pill { display:inline-block; padding:2px 8px; border-radius:999px; font-size:11px; font-weight:600; }
            .nb-vtrace { display:flex; flex-direction:column; align-items:center; padding:14px 10px; gap:0; }
            .nb-vt-node { min-width:250px; max-width:340px; width:100%; border:1px solid var(--nb-border); border-radius:7px; background:var(--nb-card); padding:9px 12px; text-align:center; }
            .nb-vt-dev { font-size:12px; font-weight:700; color:#2563eb; }
            .dark .nb-vt-dev { color:#58a6ff; }
            .nb-vt-sub { font-size:11px; color:var(--nb-muted); }
            .nb-vt-port { margin-top:6px; padding:5px 8px; border-radius:5px; border:1px solid var(--nb-border); background:var(--nb-stripe); font-size:11px; font-weight:650; }
            .nb-vt-port.origin { border:2px solid #22c55e; }
            .nb-vt-seg { display:flex; align-items:center; justify-content:center; width:100%; max-width:560px; min-height:66px; position:relative; }
            .nb-vt-line { width:6px; min-height:66px; border-radius:3px; flex-shrink:0; border:1px solid rgba(0,0,0,.18); }
            .nb-vt-meta { position:absolute; left:calc(50% + 14px); text-align:left; font-size:11px; line-height:1.35; max-width:250px; }
            .nb-vt-meta-lbl { font-weight:700; color:#2563eb; }
            .dark .nb-vt-meta-lbl { color:#58a6ff; }
            .nb-diff { margin:6px 0 0; padding:8px 10px; border-radius:5px; background:#15191f; color:#dcdcdc; font-size:11px; max-height:240px; overflow:auto; white-space:pre-wrap; }
            .nb-trace-box { margin-top:8px; padding:10px 12px; border:1px solid var(--nb-border); border-radius:6px; background:var(--nb-stripe); font-size:12px; }
            .nb-hop { display:inline-flex; align-items:center; gap:6px; padding:3px 8px; border-radius:4px; background:var(--nb-card); border:1px solid var(--nb-border); margin:3px 2px; }
            .nb-cable-dot { display:inline-block; width:9px; height:9px; border-radius:50%; margin-right:4px; vertical-align:middle; border:1px solid rgba(0,0,0,.2); }
        </style>
