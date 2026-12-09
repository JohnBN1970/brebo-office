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

@media(prefers-color-scheme:dark){body{background:#0d1420;color:#e9f1fa}section{background:#182334;color:#e9f1fa;border-color:#35465d}a{color:#83baff}th,td{border-color:#35465d}}
body:has(.lead-worklist) main{max-width:none;margin:0;padding:16px;font-size:14px}
.lead-worklist{min-width:0;overflow-x:auto}
@media(max-width:640px){main{padding:12px;margin:12px auto}section{padding:14px}}
