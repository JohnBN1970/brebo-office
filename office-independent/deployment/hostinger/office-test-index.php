<?php

declare(strict_types=1);

/**
 * Isolated Hostinger test-only entrypoint. Install as public_html/office-test/index.php.
 * Never reuse the production Office router or its configuration file.
 * Requires a separate HTTP authentication gate before browser exposure.
 */
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');

$configFile = '/home/u213420663/domains/brebobv.nl/office_calc_test/config/config.php';
if (!is_file($configFile)) {
  http_response_code(503);
  exit('Testconfiguratie ontbreekt.');
}
$config = require $configFile;
if (!is_array($config)) {
  http_response_code(503);
  exit('Ongeldige testconfiguratie.');
}
foreach ($config as $key => $value) {
  if (!is_string($key) || !is_string($value)) {
    http_response_code(503);
    exit('Ongeldige testinstelling.');
  }
  putenv($key . '=' . $value);
}
$base = '/home/u213420663/domains/brebobv.nl/office_calc_test';
$root = getenv('OFFICE_PRIVATE_ROOT');
$private = is_string($root) && $root !== '' ? realpath($root) : false;
$baseReal = realpath($base);
if (!is_string($root) || $private === false || $baseReal === false
  || !str_starts_with($private, $baseReal . DIRECTORY_SEPARATOR)
  || !preg_match('~/release-[^/]+/private$~D', $private)) {
  http_response_code(503);
  exit('Testomgeving niet beschikbaar.');
}
$dsn = getenv('OFFICE_INTAKE_PDO_DSN');
$host = $_SERVER['HTTP_HOST'] ?? '';
$allowedHost = getenv('OFFICE_PUBLIC_HOST');
if (getenv('OFFICE_BASE_PATH') !== '/office-test'
  || getenv('OFFICE_PRIVATE_ROOT') !== $root
  || $private === false || !is_dir($private . '/public')
  || !is_dir($private . '/src')
  || !is_string($dsn) || !preg_match('/^mysql:host=(?:localhost|127\\.0\\.0\\.1);dbname=u213420663_office_test;charset=utf8mb4$/D', $dsn)
  || getenv('OFFICE_INTAKE_DB_USER') !== 'u213420663_office_test'
  || !is_string($allowedHost) || $allowedHost === ''
  || !is_string($host) || !hash_equals($allowedHost, $host)
  || in_array(strtolower($host), ['office.brebobv.nl', 'www.office.brebobv.nl'], true)
  || empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off'
  || (getenv('OFFICE_NATIVE_PROJECTS_ENABLED') === 'enabled' && getenv('OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED') !== 'enabled')
  || (getenv('OFFICE_CALC_LAUNCH_ENABLED') === 'enabled'
      && (getenv('OFFICE_CALC_ENABLED') !== 'enabled'
          || getenv('OFFICE_CALC_BROWSER_HANDOFF_ENABLED') !== 'enabled'
          || getenv('OFFICE_CALC_SAME_ORIGIN_PROXY_VERIFIED') !== 'enabled'
          || getenv('OFFICE_CALC_SESSION_GRANTS_ENABLED') !== 'enabled'
          || getenv('OFFICE_CALC_GRANT_VALIDATION_ENABLED') !== 'enabled'
          || strlen((string)getenv('OFFICE_CALC_SHARED_SECRET')) < 32))) {
  http_response_code(503);
  exit('Testomgeving niet beschikbaar.');
}

// Office 2.0 rollout: require the isolated test router and an explicit allow flag.
// Deny by default even if a feature flag was accidentally enabled in shared config.
if (getenv('OFFICE_BASE_PATH') !== '/office-test'
  || getenv('OFFICE_TEST_UI_V2_ROLLOUT_ALLOWED') !== 'enabled') {
  putenv('OFFICE_TEST_NAV_V2_ENABLED=disabled');
  putenv('OFFICE_TEST_WORKSPACE_V2_ENABLED=disabled');
}
$path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
$maintenanceAssets = [
  '/office-test/assets/office-maintenance.css' => ['office-maintenance.css','text/css'],
  '/office-test/assets/office-project.css' => ['office-project.css','text/css'],
  '/office-test/assets/office-stock.css' => ['office-stock.css','text/css'],
  '/office-test/assets/office-maintenance.js' => ['office-maintenance.js','application/javascript'],
];
if (is_string($path) && isset($maintenanceAssets[$path])) {
  if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET','HEAD'], true)) {http_response_code(405);exit;}
  [$asset,$type] = $maintenanceAssets[$path];
  $file = $private.'/resources/'.$asset;
  if (!is_file($file)) {http_response_code(404);exit;}
  header('Content-Type: '.$type.'; charset=utf-8');
  if ($_SERVER['REQUEST_METHOD'] === 'GET') readfile($file);
  exit;
}
$calculationAssets = [
  '/office-test/assets/office-calculation.css' => ['resources/office-calculation.css','text/css'],
  '/office-test/assets/office-forms.css' => ['resources/office-forms.css','text/css'],
  '/office-test/assets/office-calc-workbench.js' => ['public/office-calc-workbench.js','application/javascript'],
  '/office-test/assets/office-calc-grid.js' => ['public/office-calc-grid.js','application/javascript'],
];
if (isset($calculationAssets[$path]) && in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET','HEAD'], true)) {
  [$relativeAsset,$assetType] = $calculationAssets[$path];
  $assetFile = $private . '/' . $relativeAsset;
  if (!is_file($assetFile) || !is_readable($assetFile)) { http_response_code(404); exit; }
  header('Content-Type: '.$assetType.'; charset=utf-8');
  if ($_SERVER['REQUEST_METHOD'] === 'GET') readfile($assetFile);
  exit;
}

// Explicit test-only route; handler repeats host, DB and feature gates.
if ($path === '/office-test/api/customer-intake/v1/request') {
  require $private . '/public/office-deal-customer-intake-api.php';
  exit;
}
$routes = [
  '/office-test/materialen' => 'office-materials.php',
  '/office-test/resources/voorraad' => 'office-stock.php',
  '/office-test/instellingen/voorraad' => 'office-stock.php',
  '/office-test/onderhoud' => 'office-maintenance.php',
  '/office-test/beheer/ai-kennis' => 'office-ai-knowledge.php',
  '/office-test/beheer/marktmonitor' => 'office-market-monitor.php',
  '/office-test/calculatie' => 'office-calc-crm-workbench.php',
  '/office-test/calculatie/samenwerken' => 'office-calc-crm-workbench.php',
  '/office-test/calculatie/start' => 'office-calc-crm-start.php',
  '/office-test' => 'office-home.php',
  '/office-test/' => 'office-home.php',
  '/office-test/inloggen' => 'office-login.php',
  '/office-test/account-activeren' => 'office-personnel-activation.php',
  '/office-test/uitloggen' => 'office-logout.php',
  '/office-test/directie' => 'office-strategy.php',
  '/office-test/mijn-dashboard' => 'office-personal-dashboard.php',
  '/office-test/email' => 'office-email.php',
  '/office-test/mail/controle' => 'office-mail-review.php',
  '/office-test/crm/relaties' => 'office-crm-relations.php',
  '/office-test/crm/relaties/nieuw' => 'office-crm-relation-create.php',
  '/office-test/crm/relaties/detail' => 'office-crm-relation-detail.php',
  '/office-test/crm/relaties/beheren' => 'office-crm-relation-manage.php',
  '/office-test/crm/verkoopkansen' => 'office-crm-opportunities.php',
  '/office-test/crm/verkoopkansen/nieuw' => 'office-crm-opportunity-create.php',
  '/office-test/crm/verkoopkansen/fase' => 'office-crm-opportunity-transition.php',
  '/office-test/crm/verkoopkansen/drag.js' => 'office-crm-kanban-drag.php',
  '/office-test/crm/verkoopkansen/deal.js' => 'office-deal-ajax-asset.php',
  '/office-test/crm/board.css' => 'office-crm-shared-board-style.php',
  '/office-test/crm/aanvragen/stijl.css' => 'office-leads-styles.php',
  '/office-test/crm/aanvragen/board.js' => 'office-crm-kanban-drag.php',
  '/office-test/crm/aanvragen/fase' => 'office-crm-lead-board-transition.php',
  '/office-test/crm/aanvragen' => 'crm-new-requests.php',
  '/office-test/crm/aanvragen/detail' => 'crm-new-requests.php',
  '/office-test/projecten' => 'office-projects.php',
  '/office-test/gebouwen' => 'office-buildings.php',
  '/office-test/kwaliteit' => 'office-governance.php',
  '/office-test/risicos' => 'office-governance.php',
  '/office-test/inkoop' => 'office-governance.php',
  '/office-test/personeel/medewerkers' => 'office-personnel.php',
  '/office-test/personeel/medewerkers/detail' => 'office-personnel.php',
  '/office-test/finance' => 'office-finance.php',
  '/office-test/finance/verkoop' => 'office-sales.php',
  '/office-test/finance/administratie' => 'office-finance-center.php',
  '/office-test/finance/betaalcentrum' => 'office-finance-payments.php',
  '/office-test/finance/factuur' => 'office-finance-invoice.php',
  '/office-test/finance/dossier' => 'office-finance-dossier.php',
  '/office-test/finance/nieuw' => 'office-finance-new.php',
  '/office-test/finance/concept' => 'office-finance-draft.php',
  '/office-test/inzet/dienst/nieuw' => 'office-inzet-shift-create.php',
  '/office-test/inzet/uren/nieuw' => 'office-inzet-manual-hours-create.php',
  '/office-test/inzet/uren/beoordelen' => 'office-inzet-manual-hours-review.php',
  '/office-test/inzet/overwerk' => 'office-inzet-overtime.php',
  '/office-test/inzet/importcontrole' => 'office-inzet-import-review.php',
  '/office-test/instellingen/integraties/ftd' => 'office-ftd-project-import.php',
  '/office-test/inzet/dienst/annuleren' => 'office-inzet-shift-cancel.php',
  '/office-test/inzet/dienst/verplaatsen' => 'office-inzet-shift-reschedule.php',
  '/office-test/inzet/aanwezigheid' => 'office-onsite-presence-review.php',
  '/office-test/inzet/onsite/aanwezigheid' => 'office-onsite-presence-review.php',
  '/office-test/inzet/onsite/uren-beoordelen' => 'office-onsite-presence-review.php',
  '/office-test/inzet/zone/bijwerken' => 'office-onsite-zone-update.php',
  '/office-test/inzet/medewerker/personeelsnummer' => 'office-inzet-personnel-number.php',
  '/office-test/inzet/onsite/activatie-uitgeven' => 'office-onsite-invitation.php',
  '/office-test/inzet/onsite/apparaat-intrekken' => 'office-onsite-device-revoke.php',
  '/office-test/projecten/detail' => 'office-project.php',
  '/office-test/inzet/projectkaart' => 'office-onsite-project-map.php',
  '/office-test/inzet/zone/aanmaken' => 'office-onsite-zone-create.php',
];
// Browser handoff never puts signed credentials in query strings.
if ($path === '/office-test/calc-werkbank') {
  require $private . '/public/office-calc-browser-handoff.php';
  exit;
}
// Launch endpoint is POST-only and remains disabled unless every flag is enabled.
if ($path === '/office-test/calc/start') {
  require $private . '/public/office-calc-launch.php';
  exit;
}
// Calc grant validation is an opt-in, signed machine-to-machine endpoint.
// The /api/... alias only works if the webserver rewrites it to this test router.
if ($path === '/office-test/api/workbench/v1/calculation-grants/validate'
  || $path === '/api/workbench/v1/calculation-grants/validate') {
  require $private . '/public/office-calc-grant-validate.php';
  exit;
}
// Calc uses a signed GET path for Office-owned project context.
// The /api alias requires an explicit webserver rewrite to this isolated router.
if (is_string($path)
  && preg_match('~^/api/workbench/v1/projects/[1-9][0-9]*/calculation-context$~D', $path)) {
  require $private . '/public/office-calc-project-context.php';
  exit;
}
// Personal mail receiver is opt-in and isolated to Office-test.
if ($path === '/office-test/api/mail/v1/personal-push') {
  if (getenv('OFFICE_PERSONAL_MAIL_PUSH_RECEIVER_ENABLED') !== 'enabled') {
    http_response_code(404);
    exit('Testpagina niet gevonden.');
  }
  require $private . '/public/office-personal-mail-push-receive.php';
  exit;
}
// Machine-to-machine intake is opt-in and never exposed by default.
if ($path === '/office-test/api/intake/v1/receive') {
  if (getenv('OFFICE_INTAKE_RECEIVER_ENABLED') !== 'enabled') {
    http_response_code(404);
    exit('Testpagina niet gevonden.');
  }
  require $private . '/public/office-intake-receive.php';
  exit;
}
if ($path === '/office-test/inzet/apparaten') {
  require $private . '/public/onsite-devices.php';
  exit;
}
if ($path === '/office-test/api/onsite/v1/activate') {
  require $private . '/public/onsite-activate.php';
  exit;
}
if ($path === '/office-test/api/onsite/v1/bootstrap') {
  require $private . '/public/onsite-bootstrap.php';
  exit;
}
if ($path === '/office-test/api/onsite/v1/presence') {
  // Isolated test environment: no production token or assignment fallback.
  require $private . '/public/onsite-presence.php';
  exit;
}
if (!is_string($path) || !isset($routes[$path])) {
  http_response_code(404);
  exit('Testpagina niet gevonden.');
}
// Decorate HTML pages with the shared Office navigation while preserving page-owned module tabs.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && !in_array($path, ['/office-test/inloggen', '/office-test/uitloggen', '/office-test/inzet/onsite/activatie-uitgeven'], true)
    && !($path === '/office-test/onderhoud' && (isset($_GET['report']) || ($_GET['view'] ?? '') === 'report'))) {
  require_once $private . '/src/Intake/OfficeNavigation.php';
  \Brebo\Office\Intake\OfficeNavigation::register();
}
require $private . '/public/' . $routes[$path];
