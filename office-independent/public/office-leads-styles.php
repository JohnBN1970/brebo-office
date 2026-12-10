<?php
declare(strict_types=1);
header('Content-Type: text/css; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: public, max-age=300');
?>
:root{color-scheme:light dark}
body{font:16px system-ui,sans-serif;background:#f4f6f9;color:#19293a;margin:0}
main{max-width:1200px;margin:32px auto;padding:20px}
section{background:#fff;color:#19293a;padding:24px;border-radius:12px;border:1px solid #dbe1e8}
section h2,section h3,section p,section small,section strong{color:inherit}
table{width:100%;border-collapse:collapse}
th,td{padding:12px;text-align:left;border-bottom:1px solid #dbe1e8}
a{color:#175a91}

/* CompanyControl's selected theme takes precedence over the OS preference. */
html[data-office-theme=night] body,
html[data-office-theme=night] section{background:var(--office-surface,#182334);color:var(--office-ink,#e9f1fa);border-color:var(--office-line,#35465d)}
html[data-office-theme=night] a{color:var(--office-blue,#83baff)}
html[data-office-theme=night] :is(th,td){border-color:var(--office-line,#35465d)}
@media(prefers-color-scheme:dark){
 html:not([data-office-theme]) body{background:#0d1420;color:#e9f1fa}
 html:not([data-office-theme]) section{background:#182334;color:#e9f1fa;border-color:#35465d}
 html:not([data-office-theme]) a{color:#83baff}
 html:not([data-office-theme]) :is(th,td){border-color:#35465d}
}
html[data-office-theme=day] :is(.lead-detail-buildings,.lead-detail-summary,.lead-detail-readiness,.office-fr201),
html[data-office-theme=night] :is(.lead-detail-buildings,.lead-detail-summary,.lead-detail-readiness,.office-fr201){
 background:var(--office-surface,#fff);color:var(--office-ink,#19293a);border-color:var(--office-line,#dbe1e8)
}
html[data-office-theme=night] :is(.lead-detail-buildings,.lead-detail-summary,.lead-detail-readiness,.office-fr201){background:var(--office-surface,#182334);color:var(--office-ink,#e9f1fa);border-color:var(--office-line,#35465d)}
/* Lead dossier forms and summary, scoped to native detail panels. */
:is(.lead-detail-buildings,.lead-detail-summary,.lead-detail-readiness,.office-fr201){min-width:0;margin:0 0 16px;padding:clamp(16px,2vw,24px);overflow-wrap:anywhere}
:is(.lead-detail-buildings,.lead-detail-readiness,.office-fr201) :is(h2,h3){margin:0 0 12px;color:inherit}
.lead-detail-buildings{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,320px),1fr));gap:16px;align-items:start}
.lead-detail-buildings> :is(h2,p){grid-column:1/-1;margin:0}
:is(.lead-detail-buildings,.office-fr201) form{display:grid;gap:14px;min-width:0;margin:0}
:is(.lead-detail-buildings,.office-fr201) fieldset{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,230px),1fr));gap:14px;min-width:0;margin:0;padding:16px;border:1px solid var(--office-line,#dbe1e8);border-radius:10px}
:is(.lead-detail-buildings,.office-fr201) legend{font-weight:700;padding:0 6px}
:is(.lead-detail-buildings,.office-fr201) label{display:flex;flex-direction:column;gap:6px;min-width:0;font-weight:600;line-height:1.45}
:is(.lead-detail-buildings,.office-fr201) label:has(input[type=radio]){flex-direction:row;align-items:center;font-weight:400}
.lead-detail-buildings fieldset>p{margin:0}
.lead-detail-buildings fieldset>p:has(button),.lead-detail-buildings fieldset>p:not(:has(label)),.lead-detail-buildings fieldset>label:has(input[type=radio]){grid-column:1/-1}
:is(.lead-detail-buildings,.office-fr201) :is(input:not([type=hidden]):not([type=radio]):not([type=checkbox]),select,textarea){display:block;width:100%;min-width:0;box-sizing:border-box;font:inherit}
.office-fr201 textarea{min-height:84px;resize:vertical}
.lead-detail-buildings select[multiple]{min-height:150px}
:is(.lead-detail-buildings,.office-fr201) button{justify-self:start;max-width:100%;white-space:normal}
.lead-detail-summary{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,240px),1fr));gap:12px 24px}
.lead-detail-summary>p{margin:0}
.lead-detail-summary>p>strong{display:block;color:var(--office-muted,inherit);font-size:.875em}
.lead-detail-readiness ul{columns:2;column-gap:32px;padding-inline-start:22px}
.lead-detail-readiness li{break-inside:avoid}
@media(max-width:760px){.lead-detail-buildings,.lead-detail-summary,:is(.lead-detail-buildings,.office-fr201) fieldset{grid-template-columns:minmax(0,1fr)}.lead-detail-readiness ul{columns:1}}
body:has(.lead-worklist) main{max-width:none;margin:0;padding:16px;font-size:14px}
.lead-worklist{min-width:0;overflow-x:auto}
@media(max-width:640px){main{padding:12px;margin:12px auto}section{padding:14px}}
