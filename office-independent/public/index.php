<?php
declare(strict_types=1);
/** VPS Office-test only. Existing module routing, isolated from production. */
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
$release=realpath(dirname(__DIR__));
$root=realpath('/srv/brebo/office-test');
$expectedHost='office-test.brebobv.nl';
$host=$_SERVER['HTTP_HOST']??'';
$https=($_SERVER['HTTPS']??'')==='on';
if (!$release || !$root || !str_starts_with($release,$root.'/releases/')
    || !is_file($release.'/.office-source-sha')
    || !hash_equals($expectedHost,(string)$host)
    || !$https || getenv('OFFICE_VPS_TEST_ROUTER_ENABLED')!=='enabled') {
  http_response_code(503); exit('Testomgeving niet beschikbaar.');
}
if (getenv('OFFICE_NATIVE_PROJECTS_ENABLED')==='enabled'
    && getenv('OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED')!=='enabled') {
  http_response_code(503); exit('Testomgeving niet beschikbaar.');
}
putenv('OFFICE_PUBLIC_HOST='.$expectedHost);
putenv('OFFICE_BASE_PATH=/office-test');
putenv('OFFICE_PRIVATE_ROOT='.$release);
// Connect the read-only Marketing workspace to the already verified CRM.
// The exact VPS test boundary above and an explicit disabled switch remain authoritative.
require_once $release.'/src/Marketing/OfficeMarketingAvailability.php';
\Brebo\Office\Marketing\OfficeMarketingAvailability::activateForVpsTestRouter();
// The VPS deployment archives office-independent only; the shared-host
// activation script does not run here. Enable CRM writes for the isolated
// test router only after the existing CRM and schema gates are verified.
if (getenv('OFFICE_TEST_CRM_ENABLED')==='enabled'
    && getenv('OFFICE_CRM_AUTH_MODE')==='session_only'
    && getenv('OFFICE_CRM_RELATIONS_SCHEMA_VERIFIED')==='enabled') {
  putenv('OFFICE_CRM_RELATIONS_WRITE_ENABLED=enabled');
}
$private = $release; // Existing isolated module handlers use this root.
$path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
// Explicit Office asset allowlist; never resolve arbitrary request paths.
$cssAssets = [
  'companycontrol-logo.png' => 'resources/companycontrol-logo.png',
  'companycontrol-mark.svg' => 'resources/companycontrol-mark.svg',
  'companycontrol-login-globe.svg' => 'resources/companycontrol-login-globe.svg',
  'companycontrol-login-motion.svg' => 'resources/companycontrol-login-motion.svg',
  'office-theme.js' => 'resources/office-theme.js',
  'office-development-panel.css' => 'resources/office-development-panel.css',
  'office-calculation.css' => 'resources/office-calculation.css',
  'office-calc-workbench.js' => 'public/office-calc-workbench.js',
  'office-calc-grid.js' => 'public/office-calc-grid.js',
  'office-navigation.css' => 'resources/office-navigation.css',
  'office-stock.css' => 'resources/office-stock.css',
  'office-theme.css' => 'resources/office-theme.css',
  'office-dashboard.css' => 'resources/office-dashboard.css',
  'office-finance-dashboard.css' => 'resources/office-finance-dashboard.css',
  'office-finance.css' => 'resources/office-finance.css',
  'office-buildings.css' => 'resources/office-buildings.css',
  'office-building-header-map.js' => 'resources/office-building-header-map.js',
  'office-building-model.js' => 'resources/office-building-model.js',
  'office-maintenance.css' => 'resources/office-maintenance.css',
  'office-maintenance.js' => 'resources/office-maintenance.js',
  'office-home.css' => 'resources/office-home.css',
  'office-forms.css' => 'resources/office-forms.css',
  'office-project.css' => 'resources/office-project.css',
  'office-documents.css' => 'resources/office-documents.css',
  'office-marketing.css' => 'resources/office-marketing.css',
  'office-marketing-editor.js' => 'resources/office-marketing-editor.js',
  'office-finance-center.css' => 'resources/office-finance-center.css',
  'office-sales.css' => 'resources/office-sales.css',
  'office-crm-shared-board.css' => 'public/office-crm-shared-board.css',
  'report-studio.css' => 'public/report-studio.css',
];
if (in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET','HEAD'], true) && is_string($path) && str_starts_with($path, '/office-test/assets/')) {
  $asset = substr($path, strlen('/office-test/assets/'));
  if (!isset($cssAssets[$asset])) { http_response_code(404); exit; }
  $file = $private . '/' . $cssAssets[$asset];
  if (!is_file($file) || !is_readable($file) || filesize($file) === 0) { http_response_code(404); exit; }
  $contentType=match(pathinfo($asset, PATHINFO_EXTENSION)) {
    'png' => 'image/png',
    'svg' => 'image/svg+xml',
    'js' => 'application/javascript; charset=utf-8',
    default => 'text/css; charset=utf-8',
  };
  header('Content-Type: '.$contentType);
  if (in_array($asset,['companycontrol-logo.png','companycontrol-mark.svg','companycontrol-login-globe.svg','companycontrol-login-motion.svg'],true)) {
    header('Cache-Control: public, max-age=86400');
  }
  if ($_SERVER['REQUEST_METHOD'] === 'GET') readfile($file);
  exit;
}
// Preserve the existing /office-test URL and cookie namespace on the new subdomain.
if ($path === '/') {
  header('Location: /office-test/', true, 302);
  exit;
}
// Explicit test-only route; handler repeats host, DB and feature gates.
if ($path === '/office-test/api/customer-intake/v1/request') {
  require $private . '/public/office-deal-customer-intake-api.php';
  exit;
}
$routes = [
  '/office-test/procesformulieren' => 'office-process-forms.php',
  '/office-test/instellingen/organisatie/projectrechten' => 'office-project-permission-settings.php',
  '/office-test/instellingen/blauwdrukken' => 'office-blueprint-approval-settings.php',
  '/office-test/instellingen/systeemdiagnostiek' => 'office-system-diagnostics.php',
  '/office-test/instellingen/acceptatie' => 'office-test-module-acceptance.php',
  '/office-test/instellingen/ontwikkelen' => 'office-development-center.php',
  '/office-test/instellingen/ontwikkelen/opdracht' => 'office-development-request.php',
  '/office-test/ideeenbus' => 'office-innovation-ideas.php',
  '/office-test/instellingen' => 'office-settings.php',
  '/office-test/instellingen/email' => 'office-settings.php',
  '/office-test/instellingen/integraties' => 'office-archive-import.php',
  '/office-test/instellingen/integraties/ftd' => 'office-ftd-project-import.php',
  '/office-test/instellingen/organisatie/financieel' => 'office-financial-settings.php',
  '/office-test/email' => 'office-email.php',
  '/office-test/mail/controle' => 'office-mail-review.php',
  '/office-test/materialen' => 'office-materials.php',
  '/office-test/resources/voorraad' => 'office-stock.php',
  '/office-test/instellingen/voorraad' => 'office-stock.php',
  '/office-test/marketing' => 'office-marketing.php',
  '/office-test/marketing/content' => 'office-marketing-workspace.php',
  '/office-test/marketing/content/nieuw' => 'office-marketing-workspace.php',
  '/office-test/marketing/content/bewerken' => 'office-marketing-workspace.php',
  '/office-test/marketing/campagnes' => 'office-marketing-workspace.php',
  '/office-test/marketing/websiteprojecten' => 'office-marketing-workspace.php',
  '/office-test/marketing/12build' => 'office-marketing-workspace.php',
  '/office-test/marketing/monitoring' => 'office-marketing-workspace.php',
  '/office-test/calculatie' => 'office-calc-crm-workbench.php',
  '/office-test/calculatie/samenwerken' => 'office-calc-crm-workbench.php',
  '/office-test/calculatie/start' => 'office-calc-crm-start.php',
  '/office-test' => 'office-home.php',
  '/office-test/' => 'office-home.php',
  '/office-test/inloggen' => 'office-login.php',
  '/office-test/account-activeren' => 'office-personnel-activation.php',
  '/office-test/uitloggen' => 'office-logout.php',
  '/office-test/mijn-account' => 'office-account.php',
  '/office-test/directie' => 'office-strategy.php',
  '/office-test/mijn-dashboard' => 'office-personal-dashboard.php',
  '/office-test/documenten' => 'office-documents.php',
  '/office-test/documenten/nieuw' => 'office-documents.php',
  '/office-test/documenten/crm-overeenkomst' => 'office-crm-agreement-document.php',
  '/office-test/instellingen/organisatie/relatietypen' => 'office-crm-relation-type-settings.php',
  '/office-test/crm/relaties' => 'office-crm-relations.php',
  '/office-test/crm/relaties/nieuw' => 'office-crm-relation-create.php',
  '/office-test/crm/relaties/detail' => 'office-crm-relation-detail.php',
  '/office-test/crm/relaties/contactpersoon/nieuw' => 'office-crm-relation-contact-create.php',
  '/office-test/crm/relaties/contactpersoon/beheren' => 'office-crm-relation-contact-manage.php',
  '/office-test/crm/relaties/bedrijfsstructuur' => 'office-crm-relation-hierarchy.php',
  '/office-test/crm/relaties/beheren' => 'office-crm-relation-manage.php',
  '/office-test/crm/verkoopkansen' => 'office-crm-opportunities.php',
  '/office-test/crm/verkoopkansen/nieuw' => 'office-crm-opportunity-create.php',
  '/office-test/crm/verkoopkansen/fase' => 'office-crm-opportunity-transition.php',
  '/office-test/crm/verkoopkansen/drag.js' => 'office-crm-kanban-drag.php',
  '/office-test/crm/verkoopkansen/deal.js' => 'office-deal-ajax-asset.php',
  '/office-test/crm/aanvragen/stijl.css' => 'office-leads-styles.php',
  '/office-test/crm/aanvragen/board.js' => 'office-crm-kanban-drag.php',
  '/office-test/crm/board.css' => 'office-crm-shared-board-style.php',
  '/office-test/crm/aanvragen' => 'crm-new-requests.php',
  '/office-test/crm/aanvragen/detail' => 'crm-new-requests.php',
  '/office-test/crm/aanvragen/bewerken' => 'office-crm-lead-edit.php',
  '/office-test/crm/aanvragen/intake-koppelen' => 'office-crm-intake-lead-link.php',
  '/office-test/crm/aanvragen/status' => 'office-crm-lead-status.php',
  '/office-test/crm/aanvragen/nieuw' => 'office-crm-lead-create.php',
  '/office-test/crm/aanvragen/fase' => 'office-crm-lead-board-transition.php',
  '/office-test/projecten' => 'office-projects.php',
  '/office-test/projecten/projectmanager' => 'office-projectmanager.php',
  '/office-test/projecten/werkpakketten' => 'office-onsite-work-package-management.php',
  '/office-test/projecten/onsite-meldingen' => 'office-onsite-project-reports.php',
  '/office-test/gebouwen' => 'office-buildings.php',
  '/office-test/onderhoud' => 'office-maintenance.php',
  '/office-test/beheer/ai-kennis' => 'office-ai-knowledge.php',
  '/office-test/beheer/marktmonitor' => 'office-market-monitor.php',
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
  '/office-test/inzet/importcontrole' => 'office-inzet-import-review.php',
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
if ($path === '/office-test/ideeenbus' && getenv('OFFICE_TEST_INNOVATION_IDEAS_ENABLED') !== 'enabled') {
  http_response_code(404); exit;
}
// Report studio remains opt-in and uses the existing test router boundary.
if (in_array($path, ['/office-test/rapportagestudio', '/office-test/rapportagestudio/editor.js', '/office-test/rapportagestudio/autosave.js', '/office-test/rapportagestudio/style.css'], true)) {
  if (getenv('OFFICE_TEST_REPORT_STUDIO_ENABLED') !== 'enabled' || getenv('OFFICE_TEST_REPORT_SCHEMA_VERIFIED') !== 'enabled') {
    http_response_code(404); exit;
  }
  if ($path === '/office-test/rapportagestudio') {
    // The studio keeps its own context authorization; decorate HTML only.
    if (($_GET['view'] ?? '') !== 'print') {
      require_once $private . '/src/Intake/OfficeNavigation.php';
      \Brebo\Office\Intake\OfficeNavigation::register();
    }
    require $private . '/public/office-report-studio.php';
    exit;
  }
  if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET'); http_response_code(405); exit;
  }
  if ($path === '/office-test/rapportagestudio/style.css') {
    header('Content-Type: text/css; charset=UTF-8');
    readfile($private . '/public/report-studio.css');
    exit;
  }
  header('Content-Type: application/javascript; charset=UTF-8');
  readfile($private . '/public/' . ($path === '/office-test/rapportagestudio/editor.js' ? 'report-studio.js' : 'report-studio-autosave.js'));
  exit;
}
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
// Measure uses existing Office operator sessions and CL-204 permissions.
if ($path === '/office-test/measure/kozijnopname') {
    require $private . '/public/office-measure-kozijn-mobile.php';
    exit;
}

if ($path === '/office-test/api/measure/v1/kozijnopname') {
  require $private . '/public/office-measure-kozijnopname.php';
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
if ($path === '/office-test/api/onsite/v1/language') {
  require $private . '/public/onsite-employee-language.php';
  exit;
}
// Dedicated loopback-only worker bridge; handler repeats host, HMAC, test DB and policy checks.
if ($path === '/office-test/api/onsite/v1/language-voice') {
  require $private . '/public/onsite-language-voice.php';
  exit;
}
if ($path === '/office-test/api/onsite/v1/reports') {
  require $private . '/public/onsite-project-reports.php';
  exit;
}
if ($path === '/office-test/api/onsite/v1/work-packages') {
  require $private . '/public/onsite-work-packages.php';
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
if (in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'POST'], true) && !in_array($path, ['/office-test/inloggen', '/office-test/uitloggen', '/office-test/crm/aanvragen/stijl.css', '/office-test/inzet/onsite/activatie-uitgeven', '/office-test/instellingen/ontwikkelen/opdracht'], true)
    && !($path === '/office-test/onderhoud' && (isset($_GET['report']) || ($_GET['view'] ?? '') === 'report'))) {
  require_once $private . '/src/Intake/OfficeNavigation.php';
  \Brebo\Office\Intake\OfficeNavigation::register();
}
require $release . '/public/' . $routes[$path];
