<?php
declare(strict_types=1);
namespace Brebo\Office\Intake;
/** Central presentation assets shared by all Office pages. */
final class OfficeTheme {
  public static function styles(): string {
    return '<style data-office-theme="brebo-2026">body.office-ui{--office-ink:#14243c;--office-muted:#64748b;--office-line:#e2e8f0;--office-blue:#1769a6;--office-radius:16px;margin:0;color:var(--office-ink);background:radial-gradient(ellipse at 100% 0,#e7f2fc 0,transparent 42%),#f3f6fa;font:14px/1.55 Inter,ui-sans-serif,system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;-webkit-font-smoothing:antialiased}
.office-ui *{box-sizing:border-box}.office-ui .office-shell,.office-ui .shell{display:grid;grid-template-columns:256px minmax(0,1fr);min-height:100vh}.office-ui .office-shell>.office-sidebar,.office-ui .shell>aside{position:sticky;top:0;height:100vh;overflow-y:auto;padding:26px 16px;background:linear-gradient(165deg,#152942,#09172a);border-right:1px solid #213651;color:#dce8f6;scrollbar-width:thin;scrollbar-color:#34506d transparent}.office-ui .office-brand,.office-ui .shell>aside>strong,.office-ui .office-sidebar>a:first-child{font-size:23px;font-weight:850;letter-spacing:.015em;color:#fff;margin:0 12px 28px;text-decoration:none;display:block}.office-ui .office-global-nav-v2{display:block!important;margin:0}.office-ui .office-nav-group{border:1px solid transparent;border-radius:12px;margin:3px 0;overflow:hidden}.office-ui .office-nav-group[open]{background:#ffffff08;border-color:#ffffff10}.office-ui .office-nav-group summary{display:flex;align-items:center;justify-content:space-between;gap:10px;list-style:none;cursor:pointer;padding:12px 13px;color:#b9cbe0;font-size:13px;font-weight:650;border-radius:10px}.office-ui .office-nav-group summary::-webkit-details-marker{display:none}.office-ui .office-nav-group summary::after{content:"";width:6px;height:6px;border:solid #819ab6;border-width:0 1.5px 1.5px 0;transform:rotate(-45deg);transition:transform .15s}.office-ui .office-nav-group[open]>summary::after{transform:rotate(45deg)}.office-ui .office-nav-group summary[aria-current=page]{background:linear-gradient(100deg,#1c5c91,#23466f);color:#fff}.office-ui .office-nav-children{display:grid;gap:3px;padding:6px 7px 10px 16px}.office-ui aside .office-global-nav .office-nav-children a{margin:0;border-radius:8px;background:transparent;padding:8px 12px;color:#c2d2e4;font-size:12.5px;font-weight:500;line-height:1.45;text-decoration:none}.office-ui aside .office-global-nav .office-nav-children a:hover{background:#ffffff0d;color:#fff}.office-ui aside .office-global-nav .office-nav-children a[aria-current=page]{color:#fff;background:#ffffff13;box-shadow:inset 3px 0 #65b7f3;font-weight:700}.office-ui .office-nav-unavailable{padding:8px 12px;color:#91a7bf!important;font-size:12px}.office-ui .office-shell>main,.office-ui .shell>main{width:100%;min-width:0;max-width:1600px;margin:0 auto;padding:26px clamp(20px,3.2vw,52px) 54px}.office-ui .office-app-bar{display:flex;align-items:center;justify-content:space-between;gap:18px;min-height:56px;margin:0 0 25px;padding:0 0 19px;border-bottom:1px solid var(--office-line);background:transparent}.office-ui .office-app-bar a{color:#7b8ba0;text-decoration:none;font-size:12px;font-weight:600}.office-ui .office-app-bar strong{display:block;margin-top:3px;color:#1d3654;font-size:14px;letter-spacing:.01em}.office-ui .office-env-badge{display:inline-flex;align-items:center;gap:7px;padding:5px 11px;color:#536b85;background:#eaf0f6;border:1px solid #d6e1ec;border-radius:99px;font-size:10px;letter-spacing:.09em;font-weight:800;white-space:nowrap}.office-ui .office-env-badge::before{content:"";height:6px;width:6px;border-radius:50%;background:#3182bb}.office-ui h1{font-size:clamp(25px,2.7vw,36px);line-height:1.18;letter-spacing:-.035em;font-weight:800;margin:0 0 10px;color:#142b48}.office-ui h2{font-size:20px;letter-spacing:-.02em;color:#203a58}.office-ui h3{letter-spacing:-.015em}.office-ui p{line-height:1.6}.office-ui .muted,.office-ui .project-muted,.office-ui small{color:var(--office-muted)}.office-ui .card,.office-ui .project-metric,.office-ui .project-panel,.office-ui .module,.office-ui .project-buildings-panel{background:#fff;border:1px solid var(--office-line);border-radius:var(--office-radius);box-shadow:0 4px 18px #14243c04}.office-ui .cards,.office-ui .project-metrics{gap:16px;margin:22px 0}.office-ui .card strong,.office-ui .project-metric strong{font-variant-numeric:tabular-nums;letter-spacing:-.035em}.office-ui table{width:100%;border-collapse:separate;border-spacing:0;font-variant-numeric:tabular-nums}.office-ui th{font-size:11px;font-weight:750;color:#59708b;background:#f7f9fc;letter-spacing:.035em;white-space:nowrap}.office-ui th,.office-ui td{padding:12px 14px;border-bottom:1px solid #e8eef5;vertical-align:top}.office-ui tbody tr:last-child td{border-bottom:0}.office-ui tbody tr:hover td{background:#f8fbff}.office-ui .table{border:1px solid var(--office-line);border-radius:12px;overflow:auto;background:#fff}.office-ui input:not([type=hidden]):not([type=checkbox]):not([type=radio]),.office-ui select,.office-ui textarea{font:inherit;color:#1f3551;background:#fbfcfe;border:1px solid #d4dfeb;border-radius:9px;padding:10px 12px;max-width:100%;transition:border-color .15s,box-shadow .15s}.office-ui :is(input,select,textarea,button,a,summary):focus-visible{outline:3px solid #8cc9f5;outline-offset:3px}.office-ui button,.office-ui input[type=submit]{font:inherit;font-size:13px;font-weight:650;line-height:1.4;color:#fff;background:linear-gradient(160deg,#2275b6,#15578d);border:1px solid #175c93;border-radius:9px;padding:10px 16px;cursor:pointer;box-shadow:0 3px 7px #15578d16}.office-ui button:hover{filter:brightness(1.07)}.office-ui button:disabled{background:#e6edf4;color:#8393a6;border-color:#dae3ee;box-shadow:none;cursor:not-allowed}.office-ui a{color:#1769a6}.office-ui :is(.office-dossier-nav,.project-v3-tabs,.office-tabs){display:flex;flex-wrap:wrap;gap:6px;border-bottom:1px solid #dce5ee;padding:5px 0 14px;margin:0 0 24px}.office-ui :is(.office-dossier-nav,.project-v3-tabs,.office-tabs) a{padding:9px 13px;text-decoration:none;border:1px solid transparent;border-radius:9px;background:transparent;color:#5d7088;font-size:12px;font-weight:650;white-space:nowrap}.office-ui :is(.office-dossier-nav,.project-v3-tabs,.office-tabs) a:hover{background:#edf4fb;color:#14578b}.office-ui :is(.office-dossier-nav,.project-v3-tabs,.office-tabs) a[aria-current=page]{color:#185f96;background:#e5f1fb;border-color:#d2e6f7;box-shadow:none}.office-ui .project-identity{background:#f7faff;border-color:#e0e9f3;border-radius:12px}.office-ui .project-related-actions{gap:8px}.office-ui .project-related-actions a{padding:7px 11px;background:#f0f6fc;border:1px solid #dfe9f4;border-radius:8px;text-decoration:none;font-size:12px}.office-ui [role=alert]{border-radius:10px}.office-ui .office-work-budget__kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(185px,1fr));gap:12px;margin:20px 0}.office-ui .office-work-budget__kpi{border:1px solid #e0e9f3;border-radius:12px;padding:16px;background:#f9fbfe}.office-ui .office-work-budget__kpi strong{display:block;color:#637990;font-size:11px}.office-ui .office-work-budget__kpi span{display:block;font-size:20px;font-weight:750;margin-top:7px;color:#153b60}.office-ui .office-project-context{border-radius:12px;border:1px solid #dfe9f3;background:#f8fbfe;padding:12px 16px}.office-ui .office-steering-links{margin-top:24px;color:#6a7d93;font-size:12px}.office-ui .office-steering-links>summary{cursor:pointer}.office-ui .office-shell>main>section{border-radius:16px;border-color:#e0e7f0}.office-ui .office-global-nav a{transition:background .15s,color .15s}
@media(max-width:980px){.office-ui .office-shell,.office-ui .shell{grid-template-columns:218px minmax(0,1fr)}.office-ui .office-shell>main,.office-ui .shell>main{padding-inline:22px}.office-ui .office-nav-group summary{font-size:12px;padding:11px}}
@media(max-width:760px){.office-ui .office-shell,.office-ui .shell{display:block}.office-ui .office-shell>.office-sidebar,.office-ui .shell>aside{position:relative;height:auto;overflow:visible;padding:16px}.office-ui .office-brand,.office-ui .shell>aside>strong,.office-ui .office-sidebar>a:first-child{font-size:19px;margin:0 8px 14px}.office-ui .office-global-nav-v2{display:grid!important;grid-template-columns:repeat(2,minmax(0,1fr));gap:4px}.office-ui .office-nav-group{align-self:start}.office-ui .office-nav-group summary{min-height:42px}.office-ui .office-shell>main,.office-ui .shell>main{padding:20px 16px 34px}.office-ui .office-app-bar{margin-bottom:20px}.office-ui th,.office-ui td{padding:10px}.office-ui .office-dossier-nav{gap:3px}.office-ui .office-dossier-nav a{padding:8px 9px;font-size:11px}}
.office-ui :is(.office-shell>main,.shell>main) :is(.table,.table-responsive){max-width:100%;overflow-x:auto;overscroll-behavior-inline:contain}.office-ui :is(.office-shell>main,.shell>main) table{max-width:100%}.office-ui :is(.office-shell>main,.shell>main) :is(.table,.table-responsive) table{min-width:max-content}.office-ui :is(.office-shell>main,.shell>main) :is(.office-dossier-nav,.project-v3-tabs,.office-tabs){overflow-x:auto;flex-wrap:nowrap;scrollbar-width:thin}.office-ui .office-nav-group summary:focus-visible{outline:3px solid #8cc9f5;outline-offset:-3px}
.office-ui :is(.status,.badge,.pill,[data-status]){font-weight:700;letter-spacing:.01em}.office-ui :is(.status,.badge,.pill)[data-status="approved"],.office-ui [data-status="goedgekeurd"],.office-ui [data-status="gereed"]{color:#12613b;background:#e7f7ee;border-color:#b9e5cc}.office-ui :is(.status,.badge,.pill)[data-status="pending"],.office-ui [data-status="in-behandeling"],.office-ui [data-status="controle"]{color:#8b5600;background:#fff4d8;border-color:#f4dc9a}.office-ui :is(.status,.badge,.pill)[data-status="rejected"],.office-ui [data-status="afgekeurd"],.office-ui [data-status="afwijking"]{color:#9e2935;background:#fff0f1;border-color:#f1c4c9}.office-ui :is(.status,.badge,.pill)[data-status="draft"],.office-ui [data-status="concept"]{color:#504293;background:#f0edff;border-color:#d9d0fa}.office-ui :is(.status,.badge,.pill)[data-status="approved"],.office-ui :is(.status,.badge,.pill)[data-status="pending"],.office-ui :is(.status,.badge,.pill)[data-status="rejected"],.office-ui :is(.status,.badge,.pill)[data-status="draft"]{display:inline-flex;align-items:center;border:1px solid;border-radius:999px;padding:3px 9px}
@media(prefers-reduced-motion:reduce){.office-ui *{transition:none!important;scroll-behavior:auto!important}}
.office-app-controls{display:flex;align-items:center;gap:14px}.office-theme-picker{display:flex;gap:3px;padding:3px;border:1px solid var(--office-line);border-radius:10px}.office-ui .office-theme-picker button{background:transparent;border:0;box-shadow:none;color:var(--office-muted);font-size:22px;width:38px;height:36px;line-height:1;padding:5px}.office-ui .office-theme-picker button[aria-pressed=true]{background:#255da8;color:#fff}.office-ui{--office-surface:#fff;--office-ground:#f3f6fa;--office-raised:#f7f9fc;--office-purple:#7955cf}
html[data-office-theme=night]{color-scheme:dark}html[data-office-theme=day]{color-scheme:light}
html[data-office-theme=night] body.office-ui{--office-ink:#e7edf8;--office-muted:#a9b7cb;--office-line:#303747;--office-blue:#80b6ff;--office-surface:#1b202b;--office-ground:#0c1018;--office-raised:#232a38;background:var(--office-ground);color:var(--office-ink)}
html[data-office-theme=night] .office-ui :is(h1,h2,h3,h4,.office-app-bar strong,.fd,.fd-donut-values strong,.fd-bar-row strong){color:var(--office-ink)}
html[data-office-theme=night] .office-ui :is(.card,.panel,.project-metric,.project-panel,.module,.project-buildings-panel,.table,main>section,.office-portfolio-kpi,.office-kpi-panel,.inzet-kpi,.inzet-workflow,.office-personal-kpi,.fd .fd-panel,.fd-kpi,.fd-work-item){background:var(--office-surface);border-color:var(--office-line);color:var(--office-ink)}
html[data-office-theme=night] .office-ui :is(th,.fd-callout,.fd-empty,.fd-period,.fd-tag,.office-project-context,.office-work-budget__kpi,.project-identity){background:var(--office-raised);border-color:var(--office-line);color:var(--office-muted)}
html[data-office-theme=night] .office-ui :is(td,th){border-color:var(--office-line)}html[data-office-theme=night] .office-ui tbody tr:hover td{background:var(--office-raised)}
html[data-office-theme=night] .office-ui :is(input:not([type=hidden]),select,textarea){background:var(--office-ground);color:var(--office-ink);border-color:var(--office-line)}
html[data-office-theme=night] .office-ui :is(a,.fd-kpi a,.fd-link){color:var(--office-blue)}html[data-office-theme=night] .office-ui :is(.fd-note,.fd-kpi p,.fd-kpi-top,.fd-heading p,.fd-eyebrow,.fd-bar-row>div:first-child,.fd-work-item>span,.fd-work-item small,.fd-callout p){color:var(--office-muted)}
html[data-office-theme=night] .office-ui .fd-panel svg text{fill:var(--office-muted)}html[data-office-theme=night] .office-ui .fd-track{background:var(--office-raised)}
@media(max-width:500px){.office-app-controls .office-env-badge{display:none}}

.office-account-menu{position:relative;color:inherit}.office-account-menu summary{cursor:pointer;display:flex;align-items:center;list-style:none;padding:6px}.office-account-menu summary::-webkit-details-marker{display:none}.office-account-panel{position:absolute;right:0;top:100%;z-index:1000;min-width:180px;display:grid;gap:10px;padding:14px;border:1px solid #7890a8;border-radius:8px;background:var(--office-surface,#fff);color:var(--office-text,#18334c);box-shadow:0 6px 20px #0003}.office-account-panel form{margin:0}.office-account-panel button{cursor:pointer;width:100%}.office-app-controls>a[title="Instellingen"]{font-size:24px;text-decoration:none;color:inherit}

.office-ui .office-app-bar{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}.office-ui .office-app-controls{margin-left:auto;gap:8px;flex-wrap:wrap}.office-ui .office-role-preview{white-space:nowrap;gap:6px}.office-ui .office-role-preview select{width:auto;min-width:120px;max-width:180px;color:var(--office-ink,#18334c);background:var(--office-surface,#fff)}.office-ui .office-role-preview select option{color:var(--office-ink,#18334c);background:var(--office-surface,#fff)}.office-ui #office-role-preview-status{max-width:145px}.office-ui .office-account-panel{color:var(--office-ink,#18334c)}

/* Compact Inzet management dashboard */
.office-ui .inzet-dash-head{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap}
.office-ui .inzet-dash-head h2,.office-ui .inzet-dash-head p{margin:0}
.office-ui .inzet-dash-head p,.office-ui .inzet-source-note{font-size:12px;color:var(--office-muted)}
.office-ui .inzet-dashboard .inzet-kpis{grid-template-columns:repeat(auto-fit,minmax(min(100%,165px),1fr));gap:12px}
.office-ui .inzet-dashboard .inzet-kpi{padding:14px;border-top:3px solid var(--office-blue);background:var(--office-surface,#fff)}
.office-ui .inzet-dashboard .inzet-kpi strong{font-size:clamp(16px,2vw,24px)}
.office-ui .inzet-dash-grid,.office-ui .inzet-dash-charts{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;align-items:start}
.office-ui .inzet-dash-panel{border:1px solid var(--office-line);background:var(--office-surface,#fff);border-radius:12px;padding:14px;margin:12px 0;min-width:0}
.office-ui .inzet-dash-panel h3,.office-ui .inzet-chart h4{margin:0 0 10px;font-size:15px}
.office-ui .inzet-dash-action{display:block;border:1px solid var(--office-line);border-left:3px solid var(--office-blue);border-radius:6px;padding:9px 10px;margin:8px 0;text-decoration:none}
.office-ui .inzet-agenda-day{display:grid;grid-template-columns:52px minmax(0,1fr);gap:8px;border-bottom:1px solid var(--office-line);padding:8px 0}
.office-ui .inzet-chart{min-width:0;padding:10px;border:1px solid var(--office-line);border-radius:8px}
.office-ui .inzet-chart-row{display:grid;grid-template-columns:24px minmax(40px,1fr) 65px;align-items:center;gap:8px;margin:5px 0;font-size:12px}
.office-ui .inzet-chart-row meter{width:100%;accent-color:var(--office-blue)}
.office-ui .inzet-chart-row strong{text-align:right;font-variant-numeric:tabular-nums}
@media(min-width:1500px){.office-ui .inzet-dash-charts{grid-template-columns:repeat(3,minmax(0,1fr))}}
@media(max-width:700px){.office-ui .inzet-dash-grid,.office-ui .inzet-dash-charts{grid-template-columns:1fr}}
/* Inzet worklist layout: scoped to the roster, not the global table theme. */
.office-ui :is(.inzet-week,.inzet-planning,.inzet-new-shift,.inzet-live-panel,.inzet-shift-picker) { min-width:0;max-width:100%;margin:12px 0;padding:14px;border:1px solid var(--office-line,#dbe1e8);border-radius:10px;background:var(--office-surface,#fff);color:var(--office-ink,#14243c); }
.office-ui .inzet-tabs { display:flex;gap:6px;flex-wrap:wrap;margin:12px 0 16px; }
.office-ui .inzet-tabs a { display:inline-flex;align-items:center;padding:8px 12px;border:1px solid var(--office-line,#dbe1e8);border-radius:7px;background:var(--office-raised,#f7f9fc);color:var(--office-ink,#14243c);text-decoration:none;font-weight:600; }
.office-ui .inzet-tabs a[aria-current=page] { background:#1769a6;color:#fff;border-color:#1769a6; }
html[data-office-theme=night] .office-ui .inzet-tabs a[aria-current=page] { background:#23466f;color:#fff;border-color:#80b6ff; }
.office-ui :is(.inzet-week,.inzet-live-panel,.inzet-new-shift) :is(h2,h3) { margin:0 0 8px;font-size:17px; }
.office-ui :is(.inzet-week,.inzet-planning,.inzet-live-panel,.inzet-new-shift) p { margin:6px 0 10px;color:var(--office-muted,#64748b);font-size:13px; }
.office-ui .inzet-week .inzet-layout-1 { display:flex;gap:14px;flex-wrap:wrap;margin:8px 0 12px; }
.office-ui .inzet-week .inzet-layout-2,.office-ui .inzet-live-panel .project-table-scroll { max-width:100%;overflow-x:auto;overscroll-behavior-inline:contain; }
.office-ui .inzet-week .inzet-layout-3 { display:table;min-width:860px;width:100%;table-layout:fixed;border-collapse:collapse; }
.office-ui .inzet-week :is(th,td) { padding:8px;vertical-align:top;border:1px solid var(--office-line,#dbe1e8);font-size:12px;overflow-wrap:anywhere; }
.office-ui .inzet-week thead th:first-child { width:150px; }
.office-ui .inzet-week .inzet-layout-5 { text-align:left;white-space:normal; }
.office-ui .inzet-week :is(th,td[colspan]) { background:var(--office-raised,#f7f9fc);color:var(--office-ink,#14243c); }
.office-ui .inzet-week small { color:var(--office-muted,#64748b);font-size:11px;line-height:1.45; }
.office-ui .inzet-week .inzet-layout-4 { display:block;margin-top:3px; }
.office-ui .inzet-week .inzet-layout-4:empty { display:none; }
.office-ui .inzet-week .inzet-layout-6 { height:7px;background:var(--office-line,#e2e8f0);border-radius:5px;overflow:hidden;margin:6px 0; }
.office-ui .inzet-week .inzet-capacity-fill { height:100%;background:var(--inzet-status-bar); }
.office-ui .inzet-week td.inzet-status-neutral { --inzet-status-bg:var(--office-surface,#fff);--inzet-status-ink:var(--office-muted,#64748b);--inzet-status-bar:#2563eb; }
.office-ui .inzet-week td.inzet-status-green { --inzet-status-bg:#edf9f0;--inzet-status-ink:#146339;--inzet-status-bar:#15803d; }
.office-ui .inzet-week td.inzet-status-orange { --inzet-status-bg:#fff4e5;--inzet-status-ink:#92400e;--inzet-status-bar:#c2410c; }
.office-ui .inzet-week td.inzet-status-red { --inzet-status-bg:#fef2f2;--inzet-status-ink:#a21c1c;--inzet-status-bar:#b91c1c; }
html[data-office-theme=night] .office-ui .inzet-week td.inzet-status-neutral { --inzet-status-bar:#80b6ff; }
html[data-office-theme=night] .office-ui .inzet-week td.inzet-status-green { --inzet-status-bg:#182d25;--inzet-status-ink:#a0e9b9;--inzet-status-bar:#45b978; }
html[data-office-theme=night] .office-ui .inzet-week td.inzet-status-orange { --inzet-status-bg:#33291d;--inzet-status-ink:#ffd18e;--inzet-status-bar:#e9a23b; }
html[data-office-theme=night] .office-ui .inzet-week td.inzet-status-red { --inzet-status-bg:#382329;--inzet-status-ink:#ffb6bf;--inzet-status-bar:#f36d7d; }
.office-ui .inzet-week td[class*="inzet-status-"],html[data-office-theme=night] .office-ui .inzet-week tbody tr:hover td[class*="inzet-status-"] { background:var(--inzet-status-bg);color:var(--office-ink,#14243c); }
.office-ui .inzet-week .inzet-status-label { display:block;color:var(--inzet-status-ink);font-weight:600; }
.office-ui .inzet-week .inzet-layout-7 { padding:6px;margin:6px 0 0;border:1px solid var(--office-line,#dbe1e8);border-radius:6px;background:var(--office-raised,#f7f9fc);color:var(--office-ink,#14243c); }
.office-ui .inzet-week .inzet-layout-7 :is(button,input) { max-width:100%;min-width:0; }
.office-ui .inzet-planning > summary { cursor:pointer;font-weight:700;color:var(--office-ink,#14243c); }
.office-ui .inzet-planning > summary span { margin-left:8px;color:var(--office-muted,#64748b);font-weight:400;font-size:12px; }
.office-ui .inzet-planning .inzet-layout-8 { display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,260px),1fr));gap:10px;margin:10px 0 0;align-items:start; }
.office-ui .inzet-planning .inzet-layout-9 { border:1px solid var(--office-line,#dbe1e8);border-radius:8px;padding:12px;background:var(--office-raised,#f7f9fc);color:var(--office-ink,#14243c);overflow-wrap:anywhere; }
.office-ui .inzet-planning .inzet-layout-10 { display:block;color:var(--office-muted,#64748b); }
.office-ui .inzet-planning .inzet-layout-11 { margin:4px 0; }
.office-ui .inzet-planning .inzet-project-team { margin:10px 0 0;padding:10px 0 0;border:0;border-top:1px solid var(--office-line,#dbe1e8);border-radius:0;background:transparent;color:inherit; }
.office-ui .inzet-project-team h2 { font-size:14px;margin:0 0 4px; }
.office-ui .inzet-team-members { display:grid;gap:6px; }
.office-ui .inzet-team-member { display:flex;align-items:baseline;gap:6px 10px;flex-wrap:wrap;padding:6px 8px;border:1px solid var(--office-line,#dbe1e8);border-radius:6px;background:var(--office-surface,#fff);color:var(--office-ink,#14243c); }
.office-ui :is(.inzet-team-number,.inzet-team-warning,.inzet-team-edit) { font-size:12px;overflow-wrap:anywhere; }
.office-ui .inzet-team-number { color:var(--office-muted,#64748b); }
.office-ui .inzet-team-warning { color:#92400e; }
html[data-office-theme=night] .office-ui .inzet-team-warning { color:#ffd18e; }
.office-ui .inzet-shift-picker { display:flex;gap:8px;flex-wrap:wrap;align-items:center; }
.office-ui .inzet-shift-picker select { min-width:0;width:auto;max-width:100%;flex:1 1 200px; }
.office-ui .inzet-new-shift form { display:flex;gap:8px;align-items:end;flex-wrap:wrap; }
.office-ui .inzet-new-shift form :is(select,input:not([type=hidden])) { max-width:100%;min-width:0;width:auto; }
.office-ui .inzet-live-panel table { min-width:780px;display:table; }
@media(max-width:700px){.office-ui :is(.inzet-week,.inzet-planning,.inzet-new-shift,.inzet-live-panel,.inzet-shift-picker){padding:10px}.office-ui .inzet-new-shift form{display:grid}.office-ui .inzet-new-shift form :is(select,input:not([type=hidden])){width:100%}}
.inzet-review-summary { font-size: .875rem; margin: .5rem 0 1rem; }
</style>';
  }
  public static function script(): string { return (string)file_get_contents(__DIR__.'/../../resources/office-theme.js'); }
  public static function controls(): string {
    $html='<div class="office-theme-picker" role="group" aria-label="Weergave">';
    foreach (['day'=>['Dag','☀'], 'night'=>['Nacht','☾'], 'system'=>['Systeem','<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.6"><rect x="3" y="4" width="18" height="13" rx="2"/><path d="M12 17v4m-5 0h10"/></svg>']] as $key=>[$label,$icon]) {
      $html.='<button type="button" data-office-mode="'.$key.'" aria-label="'.$label.'" title="'.$label.'" aria-pressed="false"><span aria-hidden="true">'.$icon.'</span></button>';
    }
    return $html.'</div>';
  }
  public static function accountControls(): string {
    if (getenv('OFFICE_LOGIN_ENABLED') !== 'enabled') return '';
    $operator = null;
    $admin = false;
    try {
      foreach (['OfficeMount.php','WebsiteCrmOperatorContext.php','WebsiteCrmOperatorSessionProviderInterface.php','WebsiteOfficeCrmSessionRepository.php','WebsiteOfficeCrmCookieSessionProvider.php'] as $file) require_once __DIR__.'/'.$file;
      $dsn = getenv('OFFICE_INTAKE_PDO_DSN');
      if ($dsn && isset($_COOKIE[OfficeMount::cookieName('session')])) {
        $db = new \PDO($dsn,getenv('OFFICE_INTAKE_DB_USER')?:'',getenv('OFFICE_INTAKE_DB_PASSWORD')?:'',[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION]);
        $operator = (new WebsiteOfficeCrmCookieSessionProvider(new WebsiteOfficeCrmSessionRepository($db),$_COOKIE,time()))->currentOperator();
        if ($operator !== null) {
          require_once dirname(__DIR__).'/Approval/OfficeTestSiteAdministratorAccess.php';
          $admin = (new \Brebo\Office\Approval\OfficeTestSiteAdministratorAccess($db))->isAuthorized((string)$operator->operatorId,true);
        }
      }
    } catch (\Throwable $e) { $admin = false; }
    if ($operator === null) return '<a href="/office-test/inloggen">Inloggen</a>';
    $gear = $admin ? '<a href="/office-test/instellingen" aria-label="Instellingen" title="Instellingen">⚙</a>' : '';
    return $gear.'<details class="office-account-menu"><summary aria-label="Profiel" title="Profiel"><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><circle cx="12" cy="12" r="10"/><circle cx="12" cy="9" r="3"/><path d="M5 19c1-7 13-7 14 0"/></svg></summary><div class="office-account-panel"><a href="/office-test/mijn-account">Mijn account</a><span>Ingelogd</span><form method="post" action="/office-test/uitloggen"><button type="submit">Uitloggen</button></form></div></details>';
  }
  /** Add only the exact shared script hash; preserve all other CSP directives. */
  public static function policy(string $policy): string {
    // Allow same-origin assets on decorated Office pages without adding unsafe-inline.
    // Preserve explicit restrictions on all unrelated resource types.
    foreach (['style-src','style-src-elem','script-src','script-src-elem','img-src'] as $directive) {
      $pattern='/(?:^|;\s*)'.preg_quote($directive,'/').'\s+([^;]*)/';
      if (preg_match($pattern,$policy)) {
        $policy=preg_replace_callback($pattern,static function($m) {
          if (str_contains($m[1],"'self'")) return $m[0];
          return str_replace("'none'",'', $m[0])." 'self'";
        },$policy);
      } elseif (in_array($directive,['style-src','script-src','img-src'],true)) {
        $policy.='; '.$directive." 'self'";
      }
    }
    // Retain the exact shared-script hash for existing inline consumers.
    $hash="'sha256-".base64_encode(hash('sha256',self::script(),true))."'";
    foreach (['script-src','script-src-elem'] as $directive) {
      $pattern='/(?:^|;\s*)'.preg_quote($directive,'/').'\s+([^;]*)/';
      $policy=preg_replace_callback($pattern,static fn($m)=>str_contains($m[1],$hash)?$m[0]:$m[0].' '.$hash,$policy);
    }
    return $policy;
  }
}
