<?php

declare(strict_types=1);

use Brebo\Office\Intake\OfficeProductionRuntime;

header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');

$release = realpath(dirname(__DIR__));

require_once dirname(__DIR__)
    . '/src/Intake/OfficeProductionRuntime.php';

if (!$release || !OfficeProductionRuntime::allows($release, $_SERVER)) {
    http_response_code(503);
    exit('Productieomgeving niet beschikbaar.');
}

if (!OfficeProductionRuntime::databaseIsolated()) {
    http_response_code(503);
    exit('Productiedatabase niet beschikbaar.');
}

if (!OfficeProductionRuntime::storageIsolated()) {
    http_response_code(503);
    exit('Productieopslag niet beschikbaar.');
}

putenv('OFFICE_PRIVATE_ROOT=' . $release);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);

if (in_array($path, ['/', '/office', '/office/', '/office/home'], true)) {
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', OfficeProductionRuntime::allowedMethods($path), true)) {
        header('Allow: GET');
        http_response_code(405);
        exit;
    }
    header('Location: /office/projecten', true, 302);
    exit;
}

$productionAssets = [
    'companycontrol-logo.png' => 'resources/companycontrol-logo.png',
    'companycontrol-mark.svg' => 'resources/companycontrol-mark.svg',
    'office-theme.css' => 'resources/office-theme.css',
    'office-navigation.css' => 'resources/office-navigation.css',
    'office-project.css' => 'resources/office-project.css',
    'office-buildings.css' => 'resources/office-buildings.css',
    'office-dashboard.css' => 'resources/office-dashboard.css',
    'office-forms.css' => 'resources/office-forms.css',
    'office-documents.css' => 'resources/office-documents.css',
    'office-theme.js' => 'resources/office-theme.js',
];

if (is_string($path) && str_starts_with($path, '/office/assets/')) {
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
        header('Allow: GET, HEAD');
        http_response_code(405);
        exit;
    }

    $asset = substr($path, strlen('/office/assets/'));

    if (!isset($productionAssets[$asset])) {
        http_response_code(404);
        exit;
    }

    $file = realpath($release . '/' . $productionAssets[$asset]);

    if ($file === false
        || !str_starts_with($file, $release . '/resources/')
        || !is_file($file)
        || !is_readable($file)) {
        http_response_code(404);
        exit;
    }

    $type = match (pathinfo($asset, PATHINFO_EXTENSION)) {
        'png' => 'image/png',
        'svg' => 'image/svg+xml',
        'js' => 'application/javascript; charset=utf-8',
        'css' => 'text/css; charset=utf-8',
    };

    header('Content-Type: ' . $type);

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        readfile($file);
    }

    exit;
}

$routes = OfficeProductionRuntime::routes();

if (!is_string($path) || !isset($routes[$path])) {
    http_response_code(404);
    exit('Pagina niet beschikbaar.');
}

$methods = OfficeProductionRuntime::allowedMethods($path);
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', $methods, true)) {
    header('Allow: ' . implode(', ', $methods));
    http_response_code(405);
    exit;
}

if (str_starts_with($path, '/office/projecten')
    && !OfficeProductionRuntime::projectsEnabled()) {
    http_response_code(503);
    exit('Projecten zijn nog niet vrijgegeven.');
}

$handler = $release . '/public/' . $routes[$path];

// A symlink or an escaped handler must not bridge to another release.
if (realpath($handler) !== $handler || !is_file($handler) || !is_readable($handler)) {
    http_response_code(503);
    exit('Module niet beschikbaar.');
}

if (!OfficeProductionRuntime::databaseConnectionVerified()) {
    http_response_code(503);
    exit('Productiedatabase niet beschikbaar.');
}

// This request-local marker is created only after all isolated runtime,
// method, storage, handler and authenticated DB checks above succeeded.
define('OFFICE_PRODUCTION_DISPATCH_HANDLER', $handler);
require $handler;
