<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/src/Intake/OfficeNavigation.php';
use Brebo\Office\Intake\OfficeNavigation;
foreach(['OFFICE_TEST_CRM_ENABLED','OFFICE_TEST_MARKETING_ENABLED','OFFICE_FINANCE_ENABLED',
  'OFFICE_TEST_REPORT_STUDIO_ENABLED','OFFICE_TEST_INSPECTION_UI_ENABLED',
  'OFFICE_TEST_GOVERNANCE_ENABLED','OFFICE_TEST_PROJECTMANAGER_ENABLED']as$flag)putenv($flag.'=disabled');
putenv('OFFICE_NATIVE_PROJECTS_ENABLED=enabled');
putenv('OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED=enabled');
$nav=OfficeNavigation::mainV2('/office-test/projecten');
foreach(['Mijn werkplek','Gebouwen','Projecten','Resources','Werkbanken','Documenten &amp; communicatie'] as $name) {
  if(!str_contains($nav,$name)){fwrite(STDERR,"Missing group: ".$name.PHP_EOL);exit(1);}
}
if(substr_count($nav,'<details class="office-nav-group"')!==6){fwrite(STDERR,"Expected only the six available navigation groups".PHP_EOL);exit(1);}
if (substr_count($nav, 'class="office-menu-disclosure" open') !== 1
  || !str_contains($nav, 'class="office-menu-disclosure-toggle"')
  || substr_count($nav, 'aria-label="Hoofdnavigatie"') !== 1
  || !str_contains($nav, '</nav></details>')) {
  throw new RuntimeException('Mobile menu disclosure must wrap exactly one original navigation');
}
if(substr_count($nav,'class="office-nav-icon"')!==6){throw new RuntimeException('Each available group must have a decorative icon');}
if(str_contains($nav,'office-nav-unavailable')||str_contains($nav,'Nog niet aangesloten'))throw new RuntimeException('Empty groups clutter the navigation');
preg_match_all('~<details class="office-nav-group".*?</details>~s',$nav,$availableGroups);
foreach($availableGroups[0]as$group)if(!str_contains($group,'<a'))throw new RuntimeException('Navigation group has no available destination');
if(substr_count($nav,'<details class="office-nav-group" open')!==1 || !str_contains($nav, 'class="office-menu-disclosure" open')){fwrite(STDERR,"Expected one open group".PHP_EOL);exit(1);}
if(!str_contains($nav,'/office-test/projecten?view=inzet')){fwrite(STDERR,"Missing Inzet link".PHP_EOL);exit(1);}
if(!str_contains($nav,'href="/office-test/gebouwen"')){fwrite(STDERR,"Buildings overview link missing".PHP_EOL);exit(1);}
if(!preg_match('~<summary aria-current="page"><svg[^>]*>.*?</svg> Gebouwen</summary>~sU',OfficeNavigation::mainV2('/office-test/gebouwen'))){fwrite(STDERR,"Buildings navigation not selected".PHP_EOL);exit(1);}
if (!str_contains($nav, 'Personeel') || !str_contains($nav, 'Arbeid &amp; Inzet')) { fwrite(STDERR, "Personnel and project Inzet links missing\n"); exit(1); }
if (!str_contains($nav, '/office-test/personeel/medewerkers') || !str_contains($nav, 'href="/office-test/projecten?view=inzet"')) { fwrite(STDERR, "Personnel or planning destination missing\n"); exit(1); }
if (str_contains($nav, 'tab=onsite') || str_contains($nav, 'tab=controle') || substr_count($nav, 'view=inzet') !== 1) { fwrite(STDERR, "Duplicate Inzet navigation entries\n"); exit(1); }
// MJOP owns one menu destination and stays selected while using its own tabs.
$_GET=['building_id'=>'17','tab'=>'inspection'];
$mjopNav=OfficeNavigation::mainV2('/office-test/onderhoud');
if (substr_count($mjopNav,'href="/office-test/onderhoud"')!==1
  || !str_contains($mjopNav,'aria-current="page" href="/office-test/onderhoud">MJOP')
  || !preg_match('~<summary aria-current="page"><svg[^>]*>.*?</svg> Werkbanken</summary>~sU',$mjopNav)) throw new RuntimeException('MJOP not selected in Werkbanken');
if (!str_contains($mjopNav,'target="_blank" rel="noopener" title="Open MJOP in een nieuw tabblad" aria-current="page" href="/office-test/onderhoud"')) throw new RuntimeException('MJOP menu must launch in its own tab');
$standalone='<html><head></head><body data-mjop-standalone="1"><main>MJOP</main></body></html>';
foreach([200,400,409,422] as $status) if(OfficeNavigation::decorate($standalone,'/office-test/onderhoud',['building_id'=>'17'],$status,'text/html')!==$standalone) throw new RuntimeException('Standalone MJOP must not acquire shared sidebar after validation');
$_GET=[];
$calcFixture='<html><head></head><body class="calc-standalone"><main><header class="office-app-bar calc-standalone-bar"><a class="calc-return" href="/office-test/crm/verkoopkansen/fase?id=7">Terug naar CompanyControl</a><!--calc-standalone-controls--></header><form method="post"><input name="csrf" value="preserved"></form></main></body></html>';
foreach(['/office-test/calculatie','/office-test/calculatie/samenwerken'] as $calcPath){
  foreach([200,400,409,422] as $status){
    $calcOut=OfficeNavigation::decorate($calcFixture,$calcPath,[],$status,'text/html');
    if(str_contains($calcOut,'class="office-shell"')||str_contains($calcOut,'class="office-sidebar"')||str_contains($calcOut,'aria-label="Hoofdnavigatie"')||str_contains($calcOut,'<!--calc-standalone-controls-->')||!str_contains($calcOut,'class="calc-standalone office-ui"')||!str_contains($calcOut,'data-office-theme="brebo-2026"')||!str_contains($calcOut,'href="/office-test/crm/verkoopkansen/fase?id=7"')||!str_contains($calcOut,'name="csrf" value="preserved"')||substr_count($calcOut,'class="office-app-bar')!==1)throw new RuntimeException('Standalone Calc shell regression');
  }
}
$printFixture='<html><head></head><body data-calc-print-page="1"><main>Intern concept</main></body></html>';
foreach(['/office-test/calculatie','/office-test/calculatie/samenwerken'] as $calcPath){
 if(OfficeNavigation::decorate($printFixture,$calcPath,['print_profile'=>'detail-v1'],200,'text/html')!==$printFixture)throw new RuntimeException('Print document must not acquire shared navigation');
}
$calcList=OfficeNavigation::decorate('<html><head></head><body class="calc-list-view"><main>Calculaties</main></body></html>','/office-test/calculatie',[],200,'text/html');
if(!str_contains($calcList,'class="office-shell"'))throw new RuntimeException('Calculation overview must retain Office navigation');
if (str_contains($nav,'view=projectmanager')) throw new RuntimeException('Disabled Projectmanager advertised');
putenv('OFFICE_TEST_PROJECTMANAGER_ENABLED=enabled');
$managerNav=OfficeNavigation::mainV2('/office-test/projecten/projectmanager');
if (!str_contains($managerNav,'aria-current="page" href="/office-test/documenten?view=projectmanager"')
  || !preg_match('~<summary aria-current="page"><svg[^>]*>.*?</svg> Werkbanken</summary>~sU',$managerNav)
  || str_contains($managerNav,'href="/office-test/projecten/projectmanager"')) throw new RuntimeException('Projectmanager needs an authorized project selector');
putenv('OFFICE_TEST_PROJECTMANAGER_ENABLED=disabled');
// Portfolio views remain in their own module and select the canonical menu entry.
foreach (['gantt','kanban'] as $view) {
  $_GET=['view'=>$view];
  $portfolioNav=OfficeNavigation::mainV2('/office-test/projecten');
  if (str_contains($portfolioNav,'href="/office-test/projecten?view='.$view.'"')
    || !str_contains($portfolioNav,'aria-current="page" href="/office-test/projecten"')) {
    throw new RuntimeException('Portfolio views must select the overview without a duplicate sidebar entry');
  }
}
$_GET=[];
$portfolioSource=file_get_contents(dirname(__DIR__).'/public/office-projects.php');
foreach (['Projectweergaven','/projecten?view=gantt','/projecten?view=kanban'] as $expected) {
  if (!is_string($portfolioSource) || !str_contains($portfolioSource,$expected)) throw new RuntimeException('Portfolio view navigation lost');
}
putenv('OFFICE_PERSONAL_DASHBOARD_ENABLED=enabled');
putenv('OFFICE_DASHBOARD_PREFERENCES_SCHEMA_VERIFIED=enabled');
foreach (['builder','wallboard'] as $view) {
  $_GET=['view'=>$view];
  $dashboardNav=OfficeNavigation::mainV2('/office-test/mijn-dashboard');
  if (str_contains($dashboardNav,'href="/office-test/mijn-dashboard?view='.$view.'"')
    || !str_contains($dashboardNav,'aria-current="page" href="/office-test/mijn-dashboard"')) {
    throw new RuntimeException('Dashboard tabs must select Mijn dashboard without a duplicate sidebar entry');
  }
}
$_GET=[];
putenv('OFFICE_PERSONAL_DASHBOARD_ENABLED=disabled');
putenv('OFFICE_DASHBOARD_PREFERENCES_SCHEMA_VERIFIED=disabled');
$dashboardSource=file_get_contents(dirname(__DIR__).'/public/office-personal-dashboard.php');
foreach (['aria-label="Dashboards"',"'builder'=>'Dashboardbouwer'","'wallboard'=>'KPI Wallboard'"] as $expected) {
  if (!is_string($dashboardSource) || !str_contains($dashboardSource,$expected)) throw new RuntimeException('Dashboard subnavigation lost');
}
$financeSource=file_get_contents(dirname(__DIR__).'/src/Finance/OfficeFinanceView.php');
if (!is_string($financeSource) || !str_contains($financeSource,"finance/nieuw") || !str_contains($financeSource,'Nieuwe inkoopfactuur')) {
  throw new RuntimeException('Legacy invoice creation must remain in Finance');
}
// A feature flag alone must not advertise a handler absent from the active release.
putenv('OFFICE_TEST_INSPECTION_UI_ENABLED=enabled');
putenv('OFFICE_TEST_INSPECTION_SCHEMA_VERIFIED=enabled');
foreach (['/office-test/inspecties','/office-test/inspectie'] as $url) {
  if (!OfficeNavigation::routeAvailable($url) && str_contains(OfficeNavigation::mainV2('/office-test/gebouwen'),'href="'.$url.'"')) {
    throw new RuntimeException('Navigation advertises a missing inspection handler');
  }
}
// Preserve verified legacy runtime routes as well as native VPS routes.
$originalPrivateRoot=getenv('OFFICE_PRIVATE_ROOT');
$runtimeFixture=sys_get_temp_dir().'/office-navigation-'.bin2hex(random_bytes(6));
$privateFixture=$runtimeFixture.'/office_calc_test/release-fixture/private';
mkdir($privateFixture.'/public',0700,true);
mkdir($runtimeFixture.'/public_html/office-test',0700,true);
file_put_contents($runtimeFixture.'/public_html/office-test/index.php', "<?php \$routes=['/office-test/inspectie'=>'inspection-form.php','/office-test/inspecties'=>'inspection-list.php'];");
file_put_contents($privateFixture.'/public/inspection-form.php', '<?php // navigation fixture');
file_put_contents($privateFixture.'/public/inspection-list.php', '<?php // navigation fixture');
try {
  putenv('OFFICE_PRIVATE_ROOT='.$privateFixture);
  $inspectionNav=OfficeNavigation::mainV2('/office-test/inspectie');
  if (substr_count($inspectionNav,'href="/office-test/inspecties"')!==1
    || str_contains($inspectionNav,'href="/office-test/inspectie"')
    || str_contains($inspectionNav,'Inspectierapporten')
    || !OfficeNavigation::routeAvailable('/office-test/inspectie')) {
    throw new RuntimeException('Inspection list must have one owner; contextual create handler remains available');
  }
  putenv('OFFICE_NATIVE_PROJECTS_ENABLED=disabled');
  $inspectionFallback=OfficeNavigation::mainV2('/office-test/inspecties');
  if (substr_count($inspectionFallback,'href="/office-test/inspecties"')!==1
    || !preg_match('~<summary aria-current="page"><svg[^>]*>.*?</svg> Werkbanken</summary>~sU',$inspectionFallback)) {
    throw new RuntimeException('Runtime inspection workspace lost when Buildings is disabled');
  }
  putenv('OFFICE_NATIVE_PROJECTS_ENABLED=enabled');
  unlink($privateFixture.'/public/inspection-form.php');
  if(OfficeNavigation::routeAvailable('/office-test/inspectie'))throw new RuntimeException('Router source cache must not cache target-file availability');
  file_put_contents($privateFixture.'/public/inspection-form.php','<?php // navigation fixture');
  if (!preg_match('~<summary aria-current="page">[^<]*(?:<svg[^>]*>.*?</svg> )?Werkbanken</summary>~s',$inspectionNav)) {
    throw new RuntimeException('Inspection must select Werkbanken navigation');
  }
  putenv('OFFICE_TEST_INSPECTION_UI_ENABLED=disabled');
  if (str_contains(OfficeNavigation::mainV2('/office-test/gebouwen'),'href="/office-test/inspecties"')) throw new RuntimeException('Inspection UI gate lost');
  putenv('OFFICE_TEST_INSPECTION_UI_ENABLED=enabled');
  putenv('OFFICE_TEST_INSPECTION_SCHEMA_VERIFIED=disabled');
  if (str_contains(OfficeNavigation::mainV2('/office-test/gebouwen'),'href="/office-test/inspecties"')) throw new RuntimeException('Inspection schema gate lost');
} finally {
  putenv($originalPrivateRoot===false?'OFFICE_PRIVATE_ROOT':'OFFICE_PRIVATE_ROOT='.$originalPrivateRoot);
  unlink($runtimeFixture.'/public_html/office-test/index.php');
  unlink($privateFixture.'/public/inspection-form.php');
  unlink($privateFixture.'/public/inspection-list.php');
  rmdir($privateFixture.'/public');rmdir($privateFixture);rmdir(dirname($privateFixture));rmdir(dirname($privateFixture,2));
  rmdir($runtimeFixture.'/public_html/office-test');rmdir($runtimeFixture.'/public_html');rmdir($runtimeFixture);
}
putenv('OFFICE_TEST_INSPECTION_UI_ENABLED=disabled');
putenv('OFFICE_NATIVE_PROJECTS_ENABLED=disabled');
$unavailable=OfficeNavigation::mainV2('/office-test/projecten');
if(str_contains($unavailable,'href="/office-test/projecten"')||str_contains($unavailable,'view=inzet')||str_contains($unavailable,'href="/office-test/gebouwen"')){fwrite(STDERR,"Disabled projects must not be linked".PHP_EOL);exit(1);}
putenv('OFFICE_TEST_CRM_ENABLED=enabled');
putenv('OFFICE_CRM_AUTH_MODE=session_only');
putenv('OFFICE_CRM_LEADS_SCHEMA_VERIFIED=enabled');

// Isolated authenticated navigation fixture.
putenv('OFFICE_BASE_PATH=/office-test');
putenv('OFFICE_CRM_SESSION_MODE=enabled');
putenv('OFFICE_LOGIN_ENABLED=enabled');

require_once dirname(__DIR__).'/src/Intake/OfficeMount.php';

$navDbPath = tempnam(sys_get_temp_dir(), 'cc-nav-');
register_shutdown_function(static function() use ($navDbPath): void {
    @unlink($navDbPath);
});

putenv('OFFICE_INTAKE_PDO_DSN=sqlite:'.$navDbPath);
putenv('OFFICE_INTAKE_DB_USER=');
putenv('OFFICE_INTAKE_DB_PASSWORD=');

$navDb = new PDO('sqlite:'.$navDbPath);
$navDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$navDb->exec("
CREATE TABLE office_operator_accounts(
    id INTEGER PRIMARY KEY,
    active INTEGER,
    can_edit_crm INTEGER
);
CREATE TABLE office_operator_sessions(
    token_hash TEXT PRIMARY KEY,
    operator_id TEXT,
    expires_at TEXT,
    revoked_at TEXT
);
CREATE TABLE office_module_permissions(
    operator_id INTEGER,
    module TEXT,
    permission TEXT
);
CREATE TABLE office_test_site_administrators(
    operator_id INTEGER PRIMARY KEY
);
INSERT INTO office_operator_accounts VALUES
    (17,1,1),(18,1,0);
INSERT INTO office_module_permissions VALUES
    (17,'crm','read_all'),(17,'crm','edit');
INSERT INTO office_test_site_administrators VALUES(17);
");

$navCookie = \Brebo\Office\Intake\OfficeMount::cookieName('session');
$navAdminToken = bin2hex(random_bytes(32));
$navEmployeeToken = bin2hex(random_bytes(32));

$navInsert = $navDb->prepare(
    'INSERT INTO office_operator_sessions VALUES(?,?,?,NULL)'
);

foreach ([17=>$navAdminToken,18=>$navEmployeeToken] as $id=>$token) {
    $navInsert->execute([
        hash('sha256',$token),
        (string)$id,
        gmdate('Y-m-d H:i:s',time()+3600)
    ]);
}


// Explicit permissions for the authorized navigation test account.
foreach ([
    'marketing',
    'procurement',
    'quality',
    'risk',
    'ai_knowledge'
] as $module) {
    $stmt = $navDb->prepare(
        'INSERT OR IGNORE INTO office_module_permissions
         (operator_id,module,permission) VALUES (?,?,?)'
    );
    $stmt->execute([17,$module,'read']);
}

unset($_COOKIE[$navCookie]);

if (str_contains(OfficeNavigation::mainV2('/office-test/crm/aanvragen'),
    'href="/office-test/crm/aanvragen"')) {
    throw new RuntimeException('Anonymous CRM navigation exposed');
}

$_COOKIE[$navCookie]=$navEmployeeToken;

if (str_contains(OfficeNavigation::mainV2('/office-test/crm/aanvragen'),
    'href="/office-test/crm/aanvragen"')) {
    throw new RuntimeException('Unauthorized CRM navigation exposed');
}

$_COOKIE[$navCookie]=$navAdminToken;

$leadsNav=OfficeNavigation::mainV2('/office-test/crm/aanvragen');
if (!str_contains($leadsNav, 'href="/office-test/crm/aanvragen"') || !str_contains($leadsNav, 'Leads') || !preg_match('~<summary aria-current="page"><svg[^>]*>.*?</svg> Sales</summary>~sU',$leadsNav)) { fwrite(STDERR, "CRM Leads link missing with schema enabled\\n"); exit(1); }
if (str_contains($leadsNav,'href="/office-test/crm/aanvragen/nieuw"') || str_contains($leadsNav,'Nieuwe lead')
  || !OfficeNavigation::routeAvailable('/office-test/crm/aanvragen/nieuw')) {
  throw new RuntimeException('Lead creation is an action inside the Leads overview, not a main navigation destination');
}
if (!str_contains(OfficeNavigation::mainV2('/office-test/crm/aanvragen/nieuw'),'aria-current="page" href="/office-test/crm/aanvragen"')) {
  throw new RuntimeException('Lead creation must select the Leads overview');
}
$leadOverview=file_get_contents(dirname(__DIR__).'/public/crm-new-requests.php');
if (!is_string($leadOverview) || !str_contains($leadOverview,'/crm/aanvragen/nieuw') || !str_contains($leadOverview,'+ Nieuwe lead')) {
  throw new RuntimeException('Removing the sidebar action must not remove lead creation from the overview');
}
putenv('OFFICE_CRM_LEADS_SCHEMA_VERIFIED=disabled');
if (str_contains(OfficeNavigation::mainV2('/office-test/crm/aanvragen'), 'href="/office-test/crm/aanvragen"')) { fwrite(STDERR, "CRM Leads link exposed with schema disabled\\n"); exit(1); }
putenv('OFFICE_TEST_CRM_ENABLED=disabled');
if(str_contains(OfficeNavigation::mainV2('/office-test/crm/aanvragen'),'href="/office-test/crm/aanvragen"')){fwrite(STDERR,"Disabled CRM must not be linked".PHP_EOL);exit(1);}
putenv('OFFICE_TEST_MARKETING_ENABLED=enabled');
// Marketing is a CRM projection and requires the same session/schema readiness.
putenv('OFFICE_BASE_PATH=/office-test');
putenv('OFFICE_TEST_CRM_ENABLED=enabled');
putenv('OFFICE_CRM_LEADS_SCHEMA_VERIFIED=enabled');
putenv('OFFICE_CRM_SESSION_MODE=enabled');
putenv('OFFICE_LOGIN_ENABLED=enabled');
$marketingNav=OfficeNavigation::mainV2('/office-test/marketing');
if (!str_contains($marketingNav, 'href="/office-test/marketing"') || !preg_match('~<summary aria-current="page"><svg[^>]*>.*?</svg> Marketing</summary>~sU',$marketingNav)) {
  fwrite(STDERR, "Marketing navigation missing or not selected".PHP_EOL); exit(1);
}
putenv('OFFICE_TEST_MARKETING_ENABLED=disabled');
if (str_contains(OfficeNavigation::mainV2('/office-test/marketing'), 'href="/office-test/marketing"')) {
  fwrite(STDERR, "Marketing link exposed when disabled".PHP_EOL); exit(1);
}
putenv('OFFICE_TEST_NAV_V2_ENABLED=enabled');
$html='<html><head></head><body><aside><nav aria-label="Hoofdnavigatie">Old</nav></aside><main><h1>Projecten</h1><nav aria-label="Module"><a href="/office-test/projecten?view=inzet">Inzet</a></nav></main></body></html>';
$html=str_replace('<body>','<body class="existing-page">',$html);
$html=str_replace('</main>','<form method="post"><input name="csrf_token" value="preserved"><button>Opslaan</button></form></main>',$html);
$out=OfficeNavigation::decorate($html,'/office-test/projecten',[],200,'text/html');
if(substr_count($out,'aria-label="Hoofdnavigatie"')!==1||!str_contains($out,'aria-label="Module"')){fwrite(STDERR,"Navigation regression".PHP_EOL);exit(1);}
if (!str_contains($out,'class="existing-page office-ui"') || !str_contains($out,'data-office-theme="brebo-2026"') || substr_count($out,'class="office-app-bar"')!==1 || !str_contains($out,'name="csrf_token" value="preserved"')) throw new RuntimeException('Theme must preserve body, forms and one app bar');
if (OfficeNavigation::decorate($out,'/office-test/projecten',[],200,'text/html')!==$out) throw new RuntimeException('Decoration must be idempotent');

$previewScript=file_get_contents(dirname(__DIR__).'/resources/office-theme.js');
if (!is_string($previewScript) || !str_contains($previewScript, "brebo-office-role-preview")
    || !str_contains($previewScript, "localStorage.setItem(key, picker.value)")
    || !str_contains($previewScript, "window.addEventListener('pageshow', restore)")
    || !str_contains($previewScript, "window.addEventListener('storage'")
    || !str_contains($previewScript, 'sessionStorage.getItem(key)')
    || !str_contains($previewScript, "picker.addEventListener('change'")
    || !str_contains($previewScript, 'Voorbeeld: ')
    || !str_contains($out, 'id="office-role-preview"')
    || !str_contains($out, 'id="office-role-preview-status"')
    || !str_contains($out, 'data-office-nav-area="werkplek"')
    || !str_contains($nav, 'data-office-nav-area="projecten"')
    || !str_contains($out, 'value="RL-007" data-office-preview-groups="werkplek,directie,projecten,bedrijfsvoering,informatie"')) {
    throw new RuntimeException('Role preview selection is not wired to visible Office-test UI');
}
if (str_contains($out, '<script>(function(){document.addEventListener("DOMContentLoaded",function(){var picker=')) {
    throw new RuntimeException('CSP-blocked inline role preview must not be injected');
}
require_once dirname(__DIR__).'/src/Intake/OfficeTheme.php';
$policy=\Brebo\Office\Intake\OfficeTheme::policy("default-src 'none'; script-src 'none'");
$hash="'sha256-".base64_encode(hash('sha256',$previewScript,true))."'";
if (!str_contains($policy,$hash)) throw new RuntimeException('CSP must authorize shared role preview script');
$bell=\Brebo\Office\Intake\OfficeTheme::notificationControl('17');
if(!str_contains($bell,'data-office-notifications="17"')||!str_contains($bell,'data-notification-count hidden')
  ||!str_contains($bell,'aria-pressed="false"')||\Brebo\Office\Intake\OfficeTheme::notificationControl('01')!=='')
    throw new RuntimeException('Notification control contract');
$bellPolicy=\Brebo\Office\Intake\OfficeTheme::policy("default-src 'none'; connect-src 'none'; form-action 'self'",false,true);
if(!str_contains($bellPolicy,'https://office-test.brebobv.nl/office-test/')||!str_contains($bellPolicy,"form-action 'self'")
  ||str_contains($policy,'connect-src'))throw new RuntimeException('Notification connection permission outside decorated bell pages');

if (OfficeNavigation::decorate($html,'/office-test/projecten',[],403,'text/html')!==$html) throw new RuntimeException('Error responses must be preserved');
$home='<html><head></head><body><nav aria-label="Hoofdnavigatie">Old</nav><main><h1>Goedemorgen, welkom in Office</h1><p>Mijn werkplek</p></main></body></html>';
$homeV2=OfficeNavigation::decorate($home,'/office-test/',[],200,'text/html');
if(!str_contains($homeV2,'<h1>Goedemorgen, welkom in Office</h1>')){fwrite(STDERR,"V2 workspace title lost".PHP_EOL);exit(1);}
putenv('OFFICE_TEST_NAV_V2_ENABLED=disabled');
$homeLegacy=OfficeNavigation::decorate($home,'/office-test/',[],200,'text/html');
if(!str_contains($homeLegacy,'<h1>Bedrijfsoverzicht</h1>')){fwrite(STDERR,"Legacy dashboard title changed".PHP_EOL);exit(1);}
$old=OfficeNavigation::decorate($html,'/office-test/projecten',[],200,'text/html');
if(str_contains($old,'<details class="office-nav-group"')){fwrite(STDERR,"Flag disabled but v2 active".PHP_EOL);exit(1);}

// Finance must never be advertised when the feature is disabled.
putenv('OFFICE_FINANCE_ENABLED=disabled');
putenv('OFFICE_FINANCE_SCHEMA_VERIFIED=disabled');

$financeNav = OfficeNavigation::mainV2('/office-test/finance');
foreach ([
  '/office-test/finance',
  '/office-test/finance/betaalcentrum',
  '/office-test/finance/nieuw',
] as $financeUrl) {
  if (str_contains($financeNav, 'href="' . $financeUrl . '"')) {
    fwrite(STDERR, "Disabled Finance link exposed: " . $financeUrl . PHP_EOL);
    exit(1);
  }
}

$scope = OfficeNavigation::scope(1);
if (str_contains($scope, 'href="/office-test/finance')) {
  fwrite(STDERR, "Finance link exposed in project navigation" . PHP_EOL);
  exit(1);
}

$steering = OfficeNavigation::steering(1);
if (str_contains($steering, 'href="/office-test/finance')) {
  fwrite(STDERR, "Finance link exposed in GOTIK" . PHP_EOL);
  exit(1);
}


// Finance enabled without an authenticated Office session must fail closed.
putenv('OFFICE_FINANCE_ENABLED=enabled');
putenv('OFFICE_FINANCE_SCHEMA_VERIFIED=enabled');
putenv('OFFICE_CRM_SESSION_MODE=enabled');

require_once dirname(__DIR__) . '/src/Intake/OfficeMount.php';
unset($_COOKIE[\Brebo\Office\Intake\OfficeMount::cookieName('session')]);

$unauthorizedNav = OfficeNavigation::mainV2('/office-test/finance');
if (str_contains($unauthorizedNav, 'href="/office-test/finance')) {
  fwrite(STDERR, "Finance exposed without authenticated session".PHP_EOL);
  exit(1);
}

if (str_contains(OfficeNavigation::scope(1), 'href="/office-test/finance')
  || str_contains(OfficeNavigation::steering(1), 'href="/office-test/finance')) {
  fwrite(STDERR, "Finance project links exposed without session".PHP_EOL);
  exit(1);
}

$_COOKIE[$navCookie]=$navAdminToken;

// The actual VPS entrypoint must dispatch Mail, not merely advertise it.
$vpsRouter = file_get_contents(dirname(__DIR__).'/public/index.php');
foreach ([
  "'/office-test/email' => 'office-email.php'",
  "'/office-test/mail/controle' => 'office-mail-review.php'",
] as $mapping) {
  if (!is_string($vpsRouter) || !str_contains($vpsRouter, $mapping)) {
    fwrite(STDERR, "VPS router missing Mail mapping: ".$mapping.PHP_EOL); exit(1);
  }
}
// Native Mail is a canonical VPS route and must not disappear from the menu.
putenv('OFFICE_PERSONAL_MAIL_REVIEW_IDENTITY_VERIFIED=disabled');
$mailNav = OfficeNavigation::mainV2('/office-test/email');
if (!str_contains($mailNav, 'href="/office-test/email"')) {
  fwrite(STDERR, "Native VPS Mail navigation missing".PHP_EOL); exit(1);
}
if (str_contains($mailNav, 'href="/office-test/mail/controle"')) {
  fwrite(STDERR, "Mail review link exposed while disabled".PHP_EOL); exit(1);
}
putenv('OFFICE_PERSONAL_MAIL_REVIEW_IDENTITY_VERIFIED=enabled');
if (!str_contains(OfficeNavigation::mainV2('/office-test/email'), 'href="/office-test/mail/controle"')) {
  fwrite(STDERR, "Verified Mail review navigation missing".PHP_EOL); exit(1);
}
putenv('OFFICE_PERSONAL_MAIL_REVIEW_IDENTITY_VERIFIED=disabled');

// Process-oriented navigation: restore project gates after the disabled-state regression test.
putenv('OFFICE_NATIVE_PROJECTS_ENABLED=enabled');
putenv('OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED=enabled');
putenv('OFFICE_CRM_OPPORTUNITIES_SCHEMA_VERIFIED=enabled');
putenv('OFFICE_CRM_RELATIONS_SCHEMA_VERIFIED=enabled');
putenv('OFFICE_TEST_CRM_ENABLED=enabled');
putenv('OFFICE_CRM_AUTH_MODE=session_only');
putenv('OFFICE_CALC_DRAFT_COLLABORATION_ENABLED=enabled');
putenv('OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED=enabled');
$calcNav=OfficeNavigation::mainV2('/office-test/calculatie/start');
if (!preg_match('~<summary aria-current="page"><svg[^>]*>.*?</svg> Werkbanken</summary>~sU',$calcNav)
  || substr_count($calcNav,'href="/office-test/calculatie"')!==1
  || !str_contains($calcNav,'aria-current="page" href="/office-test/calculatie">Calculatie')) throw new RuntimeException('Calculation must belong to Werkbanken');
putenv('OFFICE_CALC_DRAFT_COLLABORATION_ENABLED=disabled');
putenv('OFFICE_CALC_CRM_DRAFT_LAUNCH_ENABLED=disabled');
if (str_contains(OfficeNavigation::mainV2('/office-test/'),'href="/office-test/calculatie"')) throw new RuntimeException('Calculation gate lost');
putenv('OFFICE_CALC_DRAFT_COLLABORATION_ENABLED=enabled');
$dealNav=OfficeNavigation::mainV2('/office-test/crm/verkoopkansen');
if (!preg_match('~<summary aria-current="page"><svg[^>]*>.*?</svg> Sales</summary>~sU',$dealNav)
  || !str_contains($dealNav,'href="/office-test/crm/verkoopkansen"')) throw new RuntimeException('Deals must belong to Sales');
$relationNav=OfficeNavigation::mainV2('/office-test/crm/relaties');
if (!preg_match('~<summary aria-current="page"><svg[^>]*>.*?</svg> Relaties</summary>~sU',$relationNav)
  || !str_contains($relationNav,'Klanten')
  || !str_contains($relationNav,'Leveranciers')
  || !str_contains($relationNav,'/office-test/crm/relaties?role=customer')
  || !str_contains($relationNav,'/office-test/crm/relaties?role=supplier')) throw new RuntimeException('Relations must have dedicated group');
$projectNav=OfficeNavigation::mainV2('/office-test/projecten');
if (!str_contains($projectNav,'Arbeid &amp; Inzet')
  || !preg_match('~<summary aria-current="page"><svg[^>]*>.*?</svg> Projecten</summary>~sU',$projectNav)) throw new RuntimeException('Inzet must belong to Projecten');
$personnelPage=file_get_contents(dirname(__DIR__).'/public/office-personnel.php');
if (!str_contains($personnelPage,'href="/office-test/documenten">Documenten openen</a>')
    || !str_contains($personnelPage,'/office-test/documenten/nieuw?person_id=')) {
  throw new RuntimeException('Personnel document navigation regression');
}
$resourceNav=OfficeNavigation::mainV2('/office-test/personeel/medewerkers');
if (!preg_match('~<summary aria-current="page"><svg[^>]*>.*?</svg> Resources</summary>~sU',$resourceNav)) throw new RuntimeException('Personnel must belong to Resources');
if (str_contains($projectNav,'<summary>Personeel</summary>')
  || str_contains($projectNav,'<summary>Gebouwen</summary>')
  || str_contains($projectNav,'<summary>Bedrijfsvoering</summary>')) throw new RuntimeException('Legacy menu headings still present');
// Validation pages retain the same navigation and form payload; denied/API responses stay untouched.
putenv('OFFICE_TEST_NAV_V2_ENABLED=enabled');
foreach ([200,400,409,422] as $status) {
  $validation=OfficeNavigation::decorate($html,'/office-test/crm/relaties/nieuw',[],$status,'text/html; charset=utf-8');
  if (!str_contains($validation,'data-office-theme="brebo-2026"') || !str_contains($validation,'name="csrf_token" value="preserved"') || substr_count($validation,'aria-label="Hoofdnavigatie"')!==1) {
    throw new RuntimeException('Validation form lost shell or field payload: '.$status);
  }
  if (OfficeNavigation::decorate($validation,'/office-test/crm/relaties/nieuw',[],$status,'text/html')!==$validation) throw new RuntimeException('Validation shell duplicated');
}
foreach ([302,403,404,500,503] as $status) if (OfficeNavigation::decorate($html,'/office-test/projecten',[],$status,'text/html')!==$html) throw new RuntimeException('Protected status decorated');
if (OfficeNavigation::decorate($html,'/office-test/projecten',[],422,'application/json')!==$html) throw new RuntimeException('JSON response decorated');
if (OfficeNavigation::decorate($html,'/office-test/api/example',[],200,'text/html')!==$html) throw new RuntimeException('API response decorated');

// Active module selection and contextual links follow actual destinations.
putenv('OFFICE_BASE_PATH=/office-test');
putenv('OFFICE_TEST_GOVERNANCE_ENABLED=enabled');
putenv('OFFICE_TEST_GOVERNANCE_SCHEMA_VERIFIED=enabled');
if (!preg_match('~<summary aria-current="page"><svg[^>]*>.*?</svg> Kennis &amp; kwaliteit</summary>~sU',OfficeNavigation::mainV2('/office-test/kwaliteit'))) throw new RuntimeException('Quality opens wrong group');
putenv('OFFICE_TEST_REPORT_STUDIO_ENABLED=enabled');
putenv('OFFICE_TEST_REPORT_SCHEMA_VERIFIED=enabled');
$_GET=['view'=>'reports'];
$reportNav=OfficeNavigation::mainV2('/office-test/documenten');
if (!preg_match('~<summary aria-current="page"><svg[^>]*>.*?</svg> Werkbanken</summary>~sU',$reportNav)
  || substr_count($reportNav,'href="/office-test/documenten?view=reports"')!==1
  || !str_contains($reportNav,'>Rapportagestudio</a>')) throw new RuntimeException('Report studio opens wrong group');
if (str_contains($reportNav,'href="/office-test/rapportagestudio"')) throw new RuntimeException('Context-bound report endpoint advertised without context');
if (OfficeNavigation::reportStudioVisible() && !str_contains(OfficeNavigation::scope(17,'rapporten'),'/office-test/rapportagestudio?context=project&amp;id=17')) throw new RuntimeException('Report project context lost');
if (OfficeNavigation::projectId('/office-test/rapportagestudio',['context'=>'deal','id'=>'17'])!==null) throw new RuntimeException('Deal confused with project scope');
if (OfficeNavigation::projectId('/office-test/documenten',['project_id'=>'17'])!==17) throw new RuntimeException('Document project context lost');
$_GET=[];
foreach (['/office-test/crm/bedrijven','/office-test/calculatie-offertes','/office-test/informatie','/office-test/not-a-route','https://invalid.example/path','https://invalid.example/office-test/finance','/office-test/../../etc/passwd'] as $missing) {
  if (OfficeNavigation::routeAvailable($missing)) throw new RuntimeException('Guessed navigation destination accepted');
}
preg_match_all('~href="([^"]+)"~',OfficeNavigation::mainV2('/office-test/'),$navigationUrls);
foreach ($navigationUrls[1] as $url) if (!OfficeNavigation::routeAvailable(html_entity_decode($url,ENT_QUOTES,'UTF-8'))) throw new RuntimeException('Menu points to undeclared route');
if (count($navigationUrls[1])!==count(array_unique($navigationUrls[1]))) throw new RuntimeException('Duplicate main navigation destination');
foreach ($navigationUrls[1] as $url) {
  $url=html_entity_decode($url,ENT_QUOTES,'UTF-8');
  if (preg_match('~/(?:nieuw|bewerken|detail|fase|status)$~',(string)parse_url($url,PHP_URL_PATH))===1
    || $url==='/office-test/inspectie' || $url==='/office-test/mijn-dashboard?view=builder') throw new RuntimeException('Context action in main menu: '.$url);
}
echo "OfficeNavigationV2Test OK".PHP_EOL;

$portfolioPage=file_get_contents(dirname(__DIR__).'/public/office-projects.php');
if(str_contains($portfolioPage,'<nav class="office-tabs" aria-label="Module">')
  ||!str_contains($portfolioPage,'>Planschema</a>')||!str_contains($portfolioPage,'>Planbord</a>'))throw new RuntimeException('Duplicate Projecten/Inzet module tabs or old planning names');
echo "INZET_CANONICAL_MENU_AND_LABELS_PASS\n";
