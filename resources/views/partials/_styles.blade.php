{{-- Shared Nautobot plugin stylesheet. Included once by the device tab, port tab, fleet pages, settings and health. --}}
<style>
/* ---- Design tokens -------------------------------------------------
   One place for colour and radius. Status colours follow the
   LibreNMS / Bootstrap meaning (success, info, warning, danger). */
.nb-ui {
    --nb-border:#e3e8ef; --nb-card:#fff; --nb-muted:#6b7785; --nb-ink:#1f2d3d; --nb-stripe:#f7f9fb;
    --nb-hover:#eef4fb; --nb-rule:#edf0f4; --nb-chip-bg:#eef3f9; --nb-chip-ink:#2c4a6b;
    --nb-accent:#337ab7; --nb-accent-soft:rgba(51,122,183,.12);
    --nb-ok:#3c873c; --nb-info:#2f7fc1; --nb-warn:#b26a00; --nb-err:#c9302c; --nb-idle:#9aa5b1;
    --nb-ok-bg:#e9f5ea; --nb-info-bg:#e5f0fb; --nb-warn-bg:#fdf1df; --nb-err-bg:#fbe9e8;
    --nb-code-bg:#f1f4f8; --nb-code-ink:#34495e;
    --nb-radius:8px; --nb-radius-sm:6px;
    color:var(--nb-ink);
}
.dark .nb-ui {
    --nb-border:#3e444c; --nb-card:#2e3338; --nb-muted:#98a1aa; --nb-ink:#d0d3d6; --nb-stripe:#33383e;
    --nb-hover:#3a414a; --nb-rule:#3e444c; --nb-chip-bg:#3a4048; --nb-chip-ink:#cfd6dd;
    --nb-accent:#5fa2dd; --nb-accent-soft:rgba(95,162,221,.16);
    --nb-ok:#62c462; --nb-info:#7cc0ff; --nb-warn:#f0b35a; --nb-err:#f98e8b; --nb-idle:#6f7780;
    --nb-ok-bg:#243c2b; --nb-info-bg:#23384d; --nb-warn-bg:#42341e; --nb-err-bg:#452325;
    --nb-code-bg:#262a2f; --nb-code-ink:#d0d3d6;
}
.nb-ui .text-muted, .nb-ui .help-block { color:var(--nb-muted); }
.nb-ui [hidden] { display:none !important; }
.nb-ui code { color:var(--nb-code-ink); background:var(--nb-code-bg); border:1px solid var(--nb-border); border-radius:4px; padding:0 5px; font-size:.92em; }
.nb-ui .btn:focus-visible, .nb-ui button:focus-visible, .nb-ui summary:focus-visible, .nb-ui a:focus-visible { outline:2px solid var(--nb-accent); outline-offset:2px; }

/* ---- Page frame & header --------------------------------------------- */
.nb-ui.panel { border:1px solid var(--nb-border); border-radius:var(--nb-radius); background:var(--nb-card); box-shadow:none; }
.nb-ui.panel > .panel-heading { padding:14px 18px 0; background:transparent; border:0; color:var(--nb-ink); }
.nb-ui.panel > .panel-body { padding:14px 18px 18px; }
.nb-ui .panel .panel-heading, .nb-ui .panel .panel-footer { background:var(--nb-stripe); border-color:var(--nb-border); color:var(--nb-ink); }
.nb-ui.panel .panel { border:1px solid var(--nb-border); border-radius:var(--nb-radius-sm); box-shadow:none; overflow:hidden; }
.nb-wrap { margin-top:12px; }
.nb-head { display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; }
.nb-title { margin:0; font-size:16px; font-weight:600; letter-spacing:.1px; color:var(--nb-ink); }
.nb-title .fa { color:var(--nb-accent); margin-right:6px; font-size:15px; }
.nb-meta { display:flex; align-items:center; gap:6px; flex-wrap:wrap; color:var(--nb-muted); font-size:12px; margin-top:3px; }
.nb-head-actions { display:flex; align-items:center; gap:6px; flex-wrap:wrap; }
.nb-section-title { font-size:13px; font-weight:650; margin:0 0 10px; color:var(--nb-ink); }

/* ---- Status pills & dots ----------------------------------------------- */
.nb-status { display:inline-flex; align-items:center; gap:6px; border-radius:999px; padding:3px 10px; font-size:12px; font-weight:600; background:var(--nb-ok-bg); color:var(--nb-ok); }
.nb-status.is-warn { background:var(--nb-warn-bg); color:var(--nb-warn); }
.nb-status.is-err { background:var(--nb-err-bg); color:var(--nb-err); }
.nb-dot { width:7px; height:7px; border-radius:50%; background:currentColor; display:inline-block; flex:0 0 auto; }

/* ---- Labels & pills ---------------------------------------------------- */
.nb-ui .label { display:inline-block; padding:2px 8px; border-radius:999px; font-size:11px; font-weight:600; line-height:1.5; text-shadow:none; }
.nb-ui .label-success { background:var(--nb-ok-bg); color:var(--nb-ok); }
.nb-ui .label-info, .nb-ui .label-primary { background:var(--nb-info-bg); color:var(--nb-info); }
.nb-ui .label-warning { background:var(--nb-warn-bg); color:var(--nb-warn); }
.nb-ui .label-danger { background:var(--nb-err-bg); color:var(--nb-err); }
.nb-ui .label-default { background:var(--nb-chip-bg); color:var(--nb-chip-ink); }
.nb-pill { display:inline-block; padding:2px 8px; border-radius:999px; font-size:11px; font-weight:600; }

/* ---- Notices ------------------------------------------------------------ */
.nb-ui .alert { border-radius:var(--nb-radius-sm); border:1px solid transparent; text-shadow:none; background-image:none; box-shadow:none; color:var(--nb-ink); }
.nb-ui .alert-info { background:var(--nb-info-bg); border-color:color-mix(in srgb, var(--nb-info) 25%, transparent); }
.nb-ui .alert-success { background:var(--nb-ok-bg); border-color:color-mix(in srgb, var(--nb-ok) 25%, transparent); }
.nb-ui .alert-warning { background:var(--nb-warn-bg); border-color:color-mix(in srgb, var(--nb-warn) 30%, transparent); }
.nb-ui .alert-danger { background:var(--nb-err-bg); border-color:color-mix(in srgb, var(--nb-err) 30%, transparent); }
.nb-ui .alert-info > .fa, .nb-ui .alert-info > strong > .fa { color:var(--nb-info); }
.nb-ui .alert-warning > .fa, .nb-ui .alert-warning > strong > .fa { color:var(--nb-warn); }
.nb-ui .alert-danger > .fa, .nb-ui .alert-danger > strong > .fa { color:var(--nb-err); }

/* ---- Empty states -------------------------------------------------------- */
.nb-empty { display:flex; gap:14px; align-items:flex-start; padding:18px; border:1px dashed var(--nb-border); border-radius:var(--nb-radius); background:var(--nb-stripe); }
.nb-empty-icon { width:36px; height:36px; border-radius:50%; background:var(--nb-accent-soft); color:var(--nb-accent); display:flex; align-items:center; justify-content:center; font-size:16px; flex:0 0 auto; }
.nb-empty.is-err .nb-empty-icon { background:var(--nb-err-bg); color:var(--nb-err); }
.nb-empty.is-ok .nb-empty-icon { background:var(--nb-ok-bg); color:var(--nb-ok); }
.nb-empty-title { font-weight:650; font-size:13px; margin-bottom:3px; }
.nb-empty-body { color:var(--nb-muted); font-size:12px; line-height:1.5; }
.nb-empty-body ul { margin:4px 0 0; padding-left:18px; }
.nb-empty-action { margin-top:10px; display:flex; gap:6px; flex-wrap:wrap; }

/* ---- Section navigation: underline tabs like the LibreNMS device tab bar --- */
.nb-subtabs, .nb-subnav { display:flex; flex-wrap:wrap; gap:2px; align-items:flex-end; margin:0 0 14px; border-bottom:1px solid var(--nb-border); }
.nb-subtab, .nb-subnav a { display:inline-flex; align-items:center; gap:6px; margin-bottom:-1px; padding:7px 12px 8px; border:0; border-bottom:2px solid transparent; background:transparent; color:var(--nb-muted); font-size:12.5px; font-weight:600; text-decoration:none; cursor:pointer; }
.nb-subtab:hover, .nb-subnav a:hover { color:var(--nb-ink); border-bottom-color:var(--nb-border); text-decoration:none; }
.nb-subtab.is-active, .nb-subnav a.is-active { color:var(--nb-accent); border-bottom-color:var(--nb-accent); }
.nb-cnt, .nb-sbadge { font-size:11px; line-height:1.5; padding:0 6px; border-radius:999px; background:var(--nb-chip-bg); color:var(--nb-chip-ink); }
.nb-cnt.is-err { background:var(--nb-err-bg); color:var(--nb-err); }
.nb-pane[hidden] { display:none !important; }

/* ---- Stat tiles (KPIs, needs-action cards, device summary) ------------------ */
.nb-kpi-grid, .nb-rec-grid, .nb-action-strip, .nb-grid { display:grid; grid-template-columns:repeat(auto-fit, minmax(170px, 1fr)); gap:10px; margin-bottom:14px; }
.nb-action-strip, .nb-grid { grid-template-columns:repeat(auto-fit, minmax(220px, 1fr)); }
.nb-kpi, .nb-action-card, .nb-kv { position:relative; overflow:hidden; border:1px solid var(--nb-border); border-radius:var(--nb-radius-sm); padding:9px 12px; background:var(--nb-card); color:var(--nb-ink); }
.nb-kpi::before, .nb-action-card::before { content:""; position:absolute; left:0; top:0; bottom:0; width:3px; background:transparent; }
.nb-kpi.is-ok::before, .nb-action-card.is-ok::before { background:var(--nb-ok); }
.nb-kpi.is-warn::before, .nb-action-card.is-warn::before { background:var(--nb-warn); }
.nb-kpi.is-err::before, .nb-action-card.is-danger::before { background:var(--nb-err); }
.nb-kpi-lbl, .nb-action-title, .nb-kv-label { color:var(--nb-muted); font-size:11px; font-weight:600; text-transform:uppercase; letter-spacing:.4px; }
.nb-kpi-num, .nb-action-val { font-size:20px; font-weight:650; line-height:1.3; font-variant-numeric:tabular-nums; }
.nb-kpi.is-warn .nb-kpi-num, .nb-action-card.is-warn .nb-action-val { color:var(--nb-warn); }
.nb-kpi.is-err .nb-kpi-num, .nb-action-card.is-danger .nb-action-val { color:var(--nb-err); }
.nb-kpi-unit { color:var(--nb-muted); font-size:12px; font-weight:500; }
.nb-kpi-sub, .nb-action-sub { color:var(--nb-muted); font-size:12px; }
.nb-action-card { display:flex; flex-direction:column; gap:1px; text-decoration:none; }
a.nb-action-card:hover { background:var(--nb-hover); color:var(--nb-ink); text-decoration:none; }
.nb-kv-label { margin-bottom:4px; }
.nb-kv-val { font-size:13px; font-weight:600; word-break:break-word; }
.nb-q-bar-wrap { height:6px; border-radius:999px; background:var(--nb-chip-bg); overflow:hidden; margin-top:4px; }
.nb-q-bar { height:100%; border-radius:999px; transition:width .25s ease; }

/* ---- Cards ------------------------------------------------------------------ */
.nb-card { border:1px solid var(--nb-border); border-radius:var(--nb-radius); padding:14px 16px; margin-bottom:14px; background:var(--nb-card); }
.nb-card h4 { margin:0 0 12px; font-size:13px; font-weight:650; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; color:var(--nb-ink); }
.nb-card > .nb-section-title { justify-content:flex-start; }
.nb-ui h4 .fa:first-child { color:var(--nb-muted); }
.nb-ui h4 .btn .fa:first-child { color:inherit; }
.nb-links { display:flex; align-items:center; flex-wrap:wrap; gap:6px; margin:0 0 12px; color:var(--nb-muted); font-size:12px; }
.nb-links .btn { display:inline-flex; align-items:center; gap:5px; border-radius:999px; padding:2px 9px; }
.nb-search { max-width:260px; height:26px; padding:2px 8px; font-size:12px; border:1px solid var(--nb-border); border-radius:5px; background:var(--nb-card); color:var(--nb-ink); }
.nb-filter-grid { display:grid; grid-template-columns:repeat(auto-fill, minmax(165px, 1fr)); gap:8px; margin-bottom:14px; padding:10px 12px; border:1px solid var(--nb-border); border-radius:var(--nb-radius-sm); background:var(--nb-stripe); }
.nb-filter-grid label { font-size:11px; font-weight:600; color:var(--nb-muted); margin-bottom:2px; display:block; }

/* ---- Tables: left stripe shows the row's status ------------------------------ */
.nb-table { width:100%; font-size:12px; border-collapse:separate; border-spacing:0; }
.nb-table th, .nb-ui .table > thead > tr > th { padding:8px 10px; border:0; border-bottom:1px solid var(--nb-border); text-align:left; color:var(--nb-muted); font-size:11px; font-weight:600; text-transform:uppercase; letter-spacing:.4px; }
.nb-table th.text-right, .nb-ui .table > thead > tr > th.text-right { text-align:right; }
.nb-table td { padding:8px 10px; border:0; border-bottom:1px solid var(--nb-rule); vertical-align:middle; }
.nb-ui .table > tbody > tr > td, .nb-ui .table > tbody > tr > th { padding:7px 10px; border:0; border-bottom:1px solid var(--nb-rule); vertical-align:middle; background:transparent; }
.nb-table tbody tr:last-child td, .nb-ui .table > tbody > tr:last-child > td, .nb-ui .table > tbody > tr:last-child > th { border-bottom:0; }
.nb-table tbody tr:hover td, .nb-ui .table > tbody > tr:hover > td, .nb-ui .table > tbody > tr:hover > th { background:var(--nb-hover); }
.nb-table td code, .nb-ui .table td code { border-color:transparent; }
.nb-table tbody tr:has(.label-success) td:first-child { box-shadow:inset 3px 0 0 var(--nb-ok); }
.nb-table tbody tr:has(.label-warning) td:first-child { box-shadow:inset 3px 0 0 var(--nb-warn); }
.nb-table tbody tr:has(.label-danger) td:first-child { box-shadow:inset 3px 0 0 var(--nb-err); }

.nb-ui .table-responsive { border:0; }
.nb-search { font-weight:400; }

/* ---- Device tab: cable trace, diffs ------------------------------------------- */
.nb-vtrace { display:flex; flex-direction:column; align-items:center; padding:14px 10px; gap:0; }
.nb-vt-node { min-width:250px; max-width:340px; width:100%; border:1px solid var(--nb-border); border-radius:var(--nb-radius-sm); background:var(--nb-card); padding:9px 12px; text-align:center; }
.nb-vt-dev { font-size:12px; font-weight:700; color:var(--nb-accent); }
.nb-vt-sub { font-size:11px; color:var(--nb-muted); }
.nb-vt-port { margin-top:6px; padding:5px 8px; border-radius:5px; border:1px solid var(--nb-border); background:var(--nb-stripe); font-size:11px; font-weight:650; }
.nb-vt-port.origin { border:2px solid var(--nb-ok); }
.nb-vt-seg { display:flex; align-items:center; justify-content:center; width:100%; max-width:560px; min-height:66px; position:relative; }
.nb-vt-line { width:6px; min-height:66px; border-radius:3px; flex-shrink:0; border:1px solid rgba(0,0,0,.18); }
.nb-vt-meta { position:absolute; left:calc(50% + 14px); text-align:left; font-size:11px; line-height:1.35; max-width:250px; }
.nb-vt-meta-lbl { font-weight:700; color:var(--nb-accent); }
.nb-diff { margin:6px 0 0; padding:8px 10px; border:0; border-radius:5px; background:#11161d; color:#e5ecf4; font-size:11px; max-height:240px; overflow:auto; white-space:pre-wrap; }
.nb-trace-box { margin-top:8px; padding:10px 12px; border:1px solid var(--nb-border); border-radius:var(--nb-radius-sm); background:var(--nb-stripe); font-size:12px; }
.nb-lldp-inline-msg { margin:6px 0 8px; padding:7px 10px; border-radius:var(--nb-radius-sm); border-left:3px solid var(--nb-info); background:var(--nb-info-bg); font-size:12px; color:var(--nb-ink); white-space:normal; word-break:break-word; }
.nb-lldp-inline-msg.is-ok { border-left-color:var(--nb-ok); background:var(--nb-ok-bg); }
.nb-lldp-inline-msg.is-warn { border-left-color:var(--nb-warn); background:var(--nb-warn-bg); }
.nb-lldp-inline-msg.is-err { border-left-color:var(--nb-err); background:var(--nb-err-bg); }
.nb-lldp-inline-msg ul { margin:4px 0 0; padding-left:18px; }
.nb-lldp-feedback-row > td { padding:6px 10px !important; border-left:3px solid var(--nb-info); background:var(--nb-info-bg) !important; font-size:12px; color:var(--nb-ink); white-space:normal; word-break:break-word; }
.nb-lldp-feedback-row.is-ok > td { border-left-color:var(--nb-ok); background:var(--nb-ok-bg) !important; }
.nb-lldp-feedback-row.is-err > td { border-left-color:var(--nb-err); background:var(--nb-err-bg) !important; }
.nb-lldp-feedback-row > td .fa { margin-right:5px; }
.nb-lldp-feedback-row.is-ok > td .fa { color:var(--nb-ok); }
.nb-lldp-feedback-row.is-err > td .fa { color:var(--nb-err); }
.nb-lldp-feedback-row > td .fa-spinner { color:var(--nb-info); }
.nb-lldp-action-link { margin-left:8px; font-weight:600; white-space:nowrap; text-decoration:underline; }
.nb-hop { display:inline-flex; align-items:center; gap:6px; padding:3px 8px; border-radius:var(--nb-radius-sm); background:var(--nb-stripe); border:1px solid var(--nb-border); margin:3px 2px; }
.nb-cable-dot { display:inline-block; width:9px; height:9px; border-radius:50%; margin-right:4px; vertical-align:middle; border:1px solid rgba(0,0,0,.2); }

/* ---- Port page ------------------------------------------------------------------ */
.nb-port-wrap { --nbp-border:var(--nb-border); --nbp-card:var(--nb-card); --nbp-sub:var(--nb-stripe); --nbp-muted:var(--nb-muted); --nbp-ink:var(--nb-ink); --nbp-accent:var(--nb-accent); margin:12px 0; }
.nbp-grid { display:grid; grid-template-columns:1fr 1.15fr; gap:14px; }
@media (max-width: 960px) { .nbp-grid { grid-template-columns:1fr; } }
.nbp-card { border:1px solid var(--nb-border); border-radius:var(--nb-radius); background:var(--nb-card); overflow:hidden; margin-bottom:14px; }
.nbp-card-head { display:flex; justify-content:space-between; align-items:center; padding:9px 14px; border-bottom:1px solid var(--nb-border); font-size:11px; font-weight:600; letter-spacing:.4px; text-transform:uppercase; color:var(--nb-muted); }
.nbp-kv-table { width:100%; border-collapse:collapse; font-size:12px; }
.nbp-kv-table td { padding:8px 14px; border-bottom:1px solid var(--nb-rule); color:var(--nb-ink); }
.nbp-kv-table tr:last-child td { border-bottom:0; }
.nbp-kv-table td:first-child { width:34%; color:var(--nb-muted); font-weight:600; }
.nbp-conn-grid { display:grid; grid-template-columns:1fr 1fr; }
.nbp-conn-col { padding:10px 14px; border-right:1px solid var(--nb-border); }
.nbp-conn-col:last-child { border-right:0; }
.nbp-conn-sub { font-size:11px; color:var(--nb-muted); margin-bottom:8px; font-weight:600; }
.nbp-lane-row { padding:8px 0; border-bottom:1px solid var(--nb-rule); font-size:12px; }
.nbp-lane-row:last-child { border-bottom:0; }
.nbp-pill { display:inline-block; padding:2px 8px; border-radius:999px; font-size:11px; font-weight:600; }
.nbp-svg-box { padding:14px; background:var(--nb-stripe); overflow-x:auto; }
.nbp-hop { display:inline-flex; align-items:center; gap:6px; padding:4px 9px; border-radius:5px; background:var(--nb-card); border:1px solid var(--nb-border); margin:3px 3px 3px 0; font-size:12px; }
.nbp-vtrace { display:flex; flex-direction:column; align-items:center; padding:12px 10px; background:var(--nb-stripe); }
.nbp-vt-node { min-width:240px; max-width:320px; width:100%; border:1px solid var(--nb-border); border-radius:var(--nb-radius-sm); background:var(--nb-card); padding:8px 12px; text-align:center; }
.nbp-vt-dev { font-size:12px; font-weight:700; color:var(--nb-accent); }
.nbp-vt-sub { font-size:11px; color:var(--nb-muted); }
.nbp-vt-port { margin-top:5px; padding:4px 8px; border-radius:5px; border:1px solid var(--nb-border); background:var(--nb-stripe); font-size:11px; font-weight:650; color:var(--nb-ink); }
.nbp-vt-port.origin { border:2px solid var(--nb-ok); }
.nbp-vt-seg { display:flex; align-items:center; justify-content:center; width:100%; max-width:540px; min-height:64px; position:relative; }
.nbp-vt-line { width:6px; min-height:64px; border-radius:3px; border:1px solid rgba(0,0,0,.2); }
.nbp-vt-meta { position:absolute; left:calc(50% + 14px); text-align:left; font-size:11px; line-height:1.35; max-width:230px; }
.nb-subtabs { display:flex; gap:6px; border-bottom:1px solid var(--nb-border); margin-bottom:14px; padding-bottom:0; flex-wrap:wrap; }
.nb-subtab { border:1px solid transparent; border-bottom:0; background:transparent; color:var(--nb-muted); padding:7px 12px; font-size:13px; font-weight:600; border-radius:6px 6px 0 0; cursor:pointer; }
.nb-subtab:hover { color:var(--nb-ink); }
.nb-subtab.is-active { background:var(--nb-card); color:var(--nb-ink); border-color:var(--nb-border); margin-bottom:-1px; padding-bottom:8px; }
.nb-fp-group { border:1px solid var(--nb-border); border-radius:6px; padding:10px; margin-bottom:10px; background:var(--nb-stripe); overflow-x:auto; }
.nb-fp-title { font-size:12px; font-weight:600; color:var(--nb-muted); margin-bottom:6px; }
.nb-fp-row { display:flex; gap:4px; margin-bottom:4px; }
.nb-fp-cell { display:inline-flex; flex-direction:column; align-items:center; justify-content:center; min-width:34px; height:34px; padding:2px 4px; border-radius:4px; border:2px solid var(--nb-border); font-size:11px; font-weight:700; line-height:1; text-decoration:none; color:var(--nb-ink); background:var(--nb-card); }
.nb-fp-cell:hover { text-decoration:none; opacity:.9; }
.nb-fp-cell.is-different { background:#dc2626; border-color:#991b1b; color:#fff; }
.nb-fp-cell.is-not_in_nautobot { background:var(--nb-card); border-color:#d97706; color:#b45309; }
.nb-fp-cell.is-same { background:#dcfce7; border-color:#15803d; color:#14532d; }
.nb-fp-cell.is-not_checked { background:var(--nb-stripe); border-color:#64748b; color:#475569; }
.nb-fp-cell.is-down { border-style:dashed; }
.nb-fp-mark { font-size:9px; font-weight:700; margin-top:2px; }
.nb-fp-legend { display:flex; gap:12px; flex-wrap:wrap; font-size:12px; color:var(--nb-muted); margin:6px 0 12px; }
</style>
