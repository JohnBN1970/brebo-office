<?php
declare(strict_types=1);

if (
    getenv('OFFICE_BASE_PATH') !== '/office-test'
    || getenv('OFFICE_TEST_MEASURE_KOZIJN_API_ENABLED') !== 'enabled'
) {
    http_response_code(404);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    exit;
}

header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

header(
    "Content-Security-Policy: default-src 'none'; "
    ."script-src 'self'; style-src 'self'; "
    ."connect-src 'self'; img-src 'self' blob: data:; "
    ."base-uri 'none'; frame-ancestors 'none'; "
    ."form-action 'self'"
);
?>
<!doctype html>
<html lang="nl">
<head>
<meta charset="utf-8">
<meta name="viewport"
      content="width=device-width, initial-scale=1">
<title>BREBO Measure - Kozijnopname</title>
<link rel="stylesheet"
      href="/office-test/assets/office-measure-kozijn-form.css">
<script type="module"
        src="/office-test/assets/office-measure-kozijn-start.mjs">
</script>
</head>
<body>
<header class="measure-mobile-header">
    <strong>BREBO | Measure</strong>
    <a href="/office-test/gebouwen">Gebouwen</a>
</header>
<main data-measure-kozijn-root>
    Opname laden...
</main>
<noscript>
    JavaScript is vereist voor het mobiele opnameformulier.
</noscript>
</body>
</html>
