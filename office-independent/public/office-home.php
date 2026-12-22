<?php

declare(strict_types=1);

// Minimal independent Office home. Never display operational data before session validation.
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
$notificationRequest=($_GET['onsite_notifications']??null)==='1'
  && getenv('OFFICE_BASE_PATH')==='/office-test'
  && in_array(parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH),['/office-test','/office-test/'],true);
$homeClockNonce=base64_encode(random_bytes(18));
$homeClockCsp=getenv('OFFICE_BASE_PATH')==='/office-test'&&getenv('OFFICE_ONSITE_SCHEMA_VERIFIED')==='enabled'
  ?" script-src 'nonce-{$homeClockNonce}'; connect-src 'self';":"";
header("Content-Security-Policy: default-src 'none'; style-src 'self';".$homeClockCsp." form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
$agendaPost=($_SERVER['REQUEST_METHOD']??'')==='POST' && ($_GET['agenda_save']??null)==='1'
  && getenv('OFFICE_BASE_PATH')==='/office-test' && ($_SERVER['REQUEST_URI']??'')==='/office-test/?agenda_save=1';
if (!$agendaPost && ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
  header('Allow: GET');
  http_response_code(405);
  exit;
}
if (getenv('OFFICE_CRM_SESSION_MODE') !== 'enabled' || empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off') {
  http_response_code(503);
  exit('Office is nog niet beschikbaar.');
}
try {
  foreach ([
    'OfficeMount.php',
    'WebsiteCrmOperatorContext.php',
    'WebsiteCrmOperatorSessionProviderInterface.php',
    'WebsiteOfficeCrmSessionRepository.php',
    'WebsiteOfficeCrmCookieSessionProvider.php',
  ] as $file) {
    require_once dirname(__DIR__) . '/src/Intake/' . $file;
  }
  $dsn = getenv('OFFICE_INTAKE_PDO_DSN');
  if (!is_string($dsn) || $dsn === '') {
    throw new RuntimeException('Office database unavailable');
  }
  $db = new PDO($dsn, getenv('OFFICE_INTAKE_DB_USER') ?: '', getenv('OFFICE_INTAKE_DB_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
  ]);
  $sessions = new \Brebo\Office\Intake\WebsiteOfficeCrmCookieSessionProvider(
    new \Brebo\Office\Intake\WebsiteOfficeCrmSessionRepository($db), $_COOKIE, time()
  );
  $operator = $sessions->currentOperator();
  if ($operator === null) {
    if($notificationRequest){header('Content-Type: application/json; charset=utf-8');http_response_code(401);exit('{"available":false}');}
    $queryRouter = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) === '/index.php';
    header('Location: ' . (\Brebo\Office\Intake\OfficeMount::isTest() ? \Brebo\Office\Intake\OfficeMount::route('inloggen') : ($queryRouter ? '/index.php?office_route=inloggen' : '/office/inloggen')), true, 302);
    exit;
  }
} catch (Throwable $e) {
  http_response_code(503);
  if($notificationRequest){header('Content-Type: application/json; charset=utf-8');exit('{"available":false}');}
  exit('Office is tijdelijk niet beschikbaar.');
}
$agenda=null;
if(getenv('OFFICE_BASE_PATH')==='/office-test'){
  try {
    require_once dirname(__DIR__).'/src/Dashboard/OfficeAgenda.php';
    if(\Brebo\Office\Dashboard\OfficeAgenda::enabled($db))$agenda=new \Brebo\Office\Dashboard\OfficeAgenda($db,$operator);
  }catch(Throwable $error){$agenda=null;}
}
if($agendaPost){
  if(!$agenda){http_response_code(503);exit('Agenda niet beschikbaar.');}
  try {header('Location: '.$agenda->save($_POST),true,303);exit;}
  catch(DomainException $ex){http_response_code(422);exit(htmlspecialchars($ex->getMessage(),ENT_QUOTES,'UTF-8'));}
  catch(Throwable $ex){http_response_code(409);exit('Opslaan mislukt. Ververs de agenda.');}
}
if($notificationRequest){
  header('Content-Type: application/json; charset=utf-8');
  try{
    require_once dirname(__DIR__).'/src/Inzet/OnSiteProjectReportRuntime.php';
    require_once dirname(__DIR__).'/src/Dashboard/OfficeProjectActivity.php';
    $runtime=\Brebo\Office\Inzet\OnSiteProjectReportRuntime::class;
    if(!$runtime::enabled()||!$runtime::correctHost()
      ||$db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'
      ||$db->query('SELECT DATABASE()')->fetchColumn()!=='brebo_office_test')
        throw new RuntimeException('notification_source_unavailable');
    $db->exec("SET time_zone = '+00:00'");
    $feed=\Brebo\Office\Dashboard\OfficeProjectActivity::notificationFeed($db,(string)$operator->operatorId);
    if($agenda){try{$feed['agenda']=$agenda->reminders();}catch(Throwable $ex){}}
    echo json_encode($feed,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
  }catch(Throwable $e){http_response_code(503);echo '{"available":false}';}
  exit;
}
// Read-only recent-work panel: disabled until the test-database schema and ACL checks are verified.
$recentWork = [];
if (getenv('OFFICE_RECENT_WORK_ENABLED') === 'enabled'
  && getenv('OFFICE_RECENT_WORK_ACL_VERIFIED') === 'enabled') {
  try {
    require_once dirname(__DIR__) . '/src/RecentWork/PdoRecentWorkRepository.php';
    // No live module resolvers have been registered yet: fail closed, even if
    // flags are accidentally enabled. Never expose raw persisted work rows.
    require_once dirname(__DIR__) . '/src/RecentWork/RecentWorkEvent.php';
    require_once dirname(__DIR__) . '/src/RecentWork/RecentWorkAccess.php';
    require_once dirname(__DIR__) . '/src/RecentWork/RecentWorkVisibleItems.php';
    require_once dirname(__DIR__) . '/src/Calculation/PdoOfficeCalculationPermissionRepository.php';
    require_once dirname(__DIR__) . '/src/Calculation/OfficeCalcProjectScopeRepository.php';
    require_once dirname(__DIR__) . '/src/RecentWork/RecentWorkCalculationAccess.php';
    $rows = (new \Brebo\Office\RecentWork\PdoRecentWorkRepository($db))
      ->listForOperator($operator->operatorId);
    $recentWork = (new \Brebo\Office\RecentWork\RecentWorkVisibleItems(
      new \Brebo\Office\RecentWork\RecentWorkAccess([
        'calculation' => [new \Brebo\Office\RecentWork\RecentWorkCalculationAccess($db), 'canAccess'],
      ])
    ))->filter($operator->operatorId, $rows);
  } catch (Throwable $e) {
    // Optional dashboard panel must never break Office login or navigation.
    $recentWork = [];
  }
}
$calcEnabled = getenv('OFFICE_CALC_ENABLED') === 'enabled'
  && getenv('OFFICE_CALC_BROWSER_HANDOFF_ENABLED') === 'enabled'
  && getenv('OFFICE_CALC_SAME_ORIGIN_PROXY_VERIFIED') === 'enabled';
$queryRouter = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) === '/index.php';
$crmUrl = \Brebo\Office\Intake\OfficeMount::isTest() ? \Brebo\Office\Intake\OfficeMount::basePath() . '/crm/relaties' : ($queryRouter ? '/index.php?office_route=crm/aanvragen' : '/office/crm/aanvragen');
$calcUrl = \Brebo\Office\Intake\OfficeMount::isTest() ? '/office-test/calculatie' : ($queryRouter ? '/index.php?office_route=calc-werkbank' : '/office/calc-werkbank');
$projectsEnabled = \Brebo\Office\Intake\OfficeMount::isTest()
  && getenv('OFFICE_NATIVE_PROJECTS_ENABLED') === 'enabled'
  && getenv('OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED') === 'enabled';
$projectsUrl = $projectsEnabled ? \Brebo\Office\Intake\OfficeMount::basePath() . '/projecten' : null;
$nativeProjectsAvailable = $projectsEnabled;
$myProjectCount = null;
$myRecentProjects = [];
$recentProjectsUnavailable = false;
if ($projectsEnabled) {
  // The portfolio's active-membership rule is the only source for project access.
  // Count first: a failed query must disable the project navigation, not expose a stale link.
  try {
    $countStatement = $db->prepare(
      "SELECT COUNT(DISTINCT p.id) FROM office_projects p
       INNER JOIN office_project_memberships m ON m.project_id=p.id
       INNER JOIN office_operator_accounts a ON a.id=m.operator_id
       WHERE m.operator_id=:operator_id AND m.permission IN ('read','manage') AND a.active=1"
    );
    $countStatement->execute([':operator_id' => $operator->operatorId]);
    $rawCount = $countStatement->fetchColumn();
    if (!is_int($rawCount) && (!is_string($rawCount) || !ctype_digit($rawCount))) {
      throw new RuntimeException('Project count unavailable');
    }
    $myProjectCount = (int)$rawCount;
    $projectsEnabled = $myProjectCount > 0;
  } catch (Throwable $e) {
    $projectsEnabled = false;
    $myProjectCount = null;
  }
}
if (!$projectsEnabled) {
  $projectsUrl = null;
}
if ($projectsEnabled) {
  try {
    $recentProjectsStatement = $db->prepare(
      "SELECT DISTINCT p.id, p.code, p.title, p.status FROM office_projects p
       INNER JOIN office_project_memberships m ON m.project_id=p.id
       INNER JOIN office_operator_accounts a ON a.id=m.operator_id
       WHERE m.operator_id=:operator_id AND m.permission IN ('read','manage') AND a.active=1
       ORDER BY p.id DESC LIMIT 5"
    );
    $recentProjectsStatement->execute([':operator_id' => $operator->operatorId]);
    $myRecentProjects = $recentProjectsStatement->fetchAll(PDO::FETCH_ASSOC);
  } catch (Throwable $e) {
    // A failed optional preview must not expose unverified project names.
    $myRecentProjects = [];
    $recentProjectsUnavailable = true;
  }
}

$crmEnabled = !\Brebo\Office\Intake\OfficeMount::isTest()
  || (getenv('OFFICE_TEST_CRM_ENABLED') === 'enabled' && getenv('OFFICE_CRM_AUTH_MODE') === 'session_only');
// canEditCrm controls edit actions, not whether the operator may view CRM.
// Do not infer finance, project or organization permissions from this CRM-only flag.
// Navigation groups are presentation-only. Server-side route authorization remains authoritative.
require_once dirname(__DIR__) . '/src/Intake/OfficeNavigation.php';
$financeVisible = \Brebo\Office\Intake\OfficeNavigation::financeVisible();

// Module entrypoints mirror the shared menu; each destination retains its own authorization.
if (\Brebo\Office\Intake\OfficeMount::isTest()) {
  $calcEnabled = \Brebo\Office\Intake\OfficeNavigation::calculationVisible();
  $reportsEnabled = \Brebo\Office\Intake\OfficeNavigation::reportStudioVisible();
  $modules = [
    ['Sales', 'Lead, Deal, calculatie en offerte', [
      ['Leads', '/office-test/crm/aanvragen', $crmEnabled && getenv('OFFICE_CRM_LEADS_SCHEMA_VERIFIED') === 'enabled'],
      ['Deals', '/office-test/crm/verkoopkansen', $crmEnabled && getenv('OFFICE_CRM_OPPORTUNITIES_SCHEMA_VERIFIED') === 'enabled'],
      ['Calculaties', $calcUrl, $calcEnabled],
    ]],
    ['Relaties', 'Klanten, leveranciers en hun contactpersonen', [
      ['Relatieoverzicht', $crmUrl, $crmEnabled && getenv('OFFICE_CRM_RELATIONS_SCHEMA_VERIFIED') === 'enabled'],
    ]],
    ['Gebouwen', 'Gebouwdossier, woningen, bouwdelen en opnames', [
      ['Gebouwen', '/office-test/gebouwen', $nativeProjectsAvailable],
    ]],
    ['Projecten & inzet', 'Voorbereiding, planning, uitvoering en uren', [
      ['Projecten', $projectsUrl, $projectsEnabled],
      ['Inzet en planning', '/office-test/projecten?view=inzet&tab=planning', $projectsEnabled],
      ['Urencontrole', '/office-test/projecten?view=inzet&tab=controle', $projectsEnabled],
      ['Personeel', '/office-test/personeel/medewerkers', $nativeProjectsAvailable],
    ]],
    ['Finance', 'Overzicht, facturen en bank', [
      ['Finance overzicht', '/office-test/finance', $financeVisible],
      ['Inkoopfacturen', '/office-test/finance/administratie?tab=purchases', $financeVisible && getenv('OFFICE_FINANCE_CENTER_ENABLED') === 'enabled'],
      ['Verkoopfacturen', '/office-test/finance/verkoop', $financeVisible && getenv('OFFICE_SALES_ENABLED') === 'enabled'],
    ]],
    ['Documenten & rapporten', 'Documenten, rapportages en communicatie', [
      ['Documenten', '/office-test/documenten', true],
      ['Rapportages', '/office-test/documenten?view=reports', $reportsEnabled],
      ['E-mail', '/office-test/email', true],
    ]],
    ['Kwaliteit & inkoop', 'Controles, risico’s en inkoopverplichtingen', [
      ['Kwaliteit', '/office-test/kwaliteit', \Brebo\Office\Intake\OfficeNavigation::governanceVisible()],
      ['Risico’s', '/office-test/risicos', \Brebo\Office\Intake\OfficeNavigation::governanceVisible()],
      ['Inkoop', '/office-test/inkoop', \Brebo\Office\Intake\OfficeNavigation::governanceVisible()],
    ]],
    ['Marketing', 'Bronnen, campagnes en opvolging', [
      ['Marketingoverzicht', '/office-test/marketing', \Brebo\Office\Intake\OfficeNavigation::marketingVisible()],
    ]],
  ];
} else {
$modules = [
  ['Relaties & CRM', 'Aanvragen, klanten en kansen', [['CRM', $crmUrl, $crmEnabled]]],
  ['Projecten', 'Van voorbereiding tot uitvoering', [
    ['Projecten', $projectsUrl, $projectsEnabled],
    ['Inzet', $projectsEnabled ? \Brebo\Office\Intake\OfficeMount::basePath() . '/projecten?view=inzet' : null, $projectsEnabled],
    ['Gebouwen', null, false],
    ['Documenten', null, false],
    ['Inkoop', null, false],
    ['Overleg', null, false],
  ]],
  ['Calculatie & offertes', 'Berekenen en offreren', [['Calculatie via projecten', $calcUrl, $calcEnabled]]],
  ['Financiën', 'Facturen en betalingen', [['Financiën',
    $financeVisible ? \Brebo\Office\Intake\OfficeMount::basePath() . '/finance' : null,
    $financeVisible]]],
  ['Organisatie', 'Medewerkers en bedrijfsvoering', [['Organisatie', null, false]]],
  ['Communicatie', 'Berichten en correspondentie', [['Mail', null, false]]],
];
}
// Only the explicitly authorized test reviewer may see source-import KPIs.
$importReviewEnabled = \Brebo\Office\Intake\OfficeMount::isTest()
  && getenv('OFFICE_TEST_INZET_IMPORT_REVIEW_ENABLED') === 'enabled'
  && filter_var(getenv('OFFICE_TEST_INZET_IMPORT_REVIEWER_ID'), FILTER_VALIDATE_INT) === (int)$operator->operatorId;
$importIssueCount = null;
$importRowCount = null;
if ($importReviewEnabled) {
  try {
    $sourcePath = getenv('OFFICE_TEST_INZET_SQLITE_PATH');
    $realSource = is_string($sourcePath) ? realpath($sourcePath) : false;
    $root = realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? ''));
    if ($realSource === false || $root === false || !is_readable($realSource)
      || str_starts_with($realSource, rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR)) {
      throw new RuntimeException('Private review source unavailable');
    }
    $sourceDb = new PDO('sqlite:file:'.str_replace('%2F', '/', rawurlencode($realSource)).'?mode=ro', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $importIssueCount = (int)$sourceDb->query('SELECT COUNT(*) FROM review_issues')->fetchColumn();
    $importRowCount = (int)$sourceDb->query('SELECT COUNT(*) FROM inzet_source_workbench')->fetchColumn();
  } catch (Throwable $e) {
    // Unknown is not zero; never present a false clean bill of health.
    $importIssueCount = null;
    $importRowCount = null;
  }
}
header('Content-Type: text/html; charset=utf-8');
$isTestEnvironment = \Brebo\Office\Intake\OfficeMount::isTest();
$logoutUrl = \Brebo\Office\Intake\OfficeMount::isTest() ? \Brebo\Office\Intake\OfficeMount::route('uitloggen') : ($queryRouter ? '/index.php?office_route=uitloggen' : '/office/uitloggen');
$navItems = [];
foreach ($modules as [$groupName, $description, $entries]) {
  $links = [];
  foreach ($entries as [$name, $url, $active]) {
    if ($active && is_string($url) && $url !== ''
      && (!$isTestEnvironment || \Brebo\Office\Intake\OfficeNavigation::routeAvailable($url))) {
      $links[] = [$name, $url];
    }
  }
  $navItems[] = [$groupName, $description, $links];
}
// Personalize only with the authenticated account's active personnel link.
// The current profile stores a display name rather than a separate given name.
$greeting = 'Welkom in CompanyControl';
try {
  $nameStatement = $db->prepare('SELECT p.display_name FROM office_account_personnel_links l
    INNER JOIN office_inzet_people p ON p.id = l.person_id AND p.active = 1
    WHERE l.operator_id = :operator_id LIMIT 2');
  $nameStatement->execute([':operator_id' => $operator->operatorId]);
  $names = $nameStatement->fetchAll(PDO::FETCH_COLUMN);
  if (count($names) === 1 && is_string($names[0])) {
    $parts = preg_split('/\s+/u', trim($names[0]), 2, PREG_SPLIT_NO_EMPTY);
    if (is_array($parts) && isset($parts[0])) {
      $greeting .= ', ' . $parts[0];
    }
  }
} catch (PDOException $exception) {
  // A missing/unavailable optional profile must not prevent the home from loading.
}
$e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
echo '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Mijn werkplek · CompanyControl</title><link rel="stylesheet" href="/office-test/assets/office-home.css"><link rel="stylesheet" href="/office-test/assets/office-dashboard.css"></head><body class="office-home"><div class="shell"><aside class="sidebar"><div class="brand">CompanyControl</div><nav id="office-navigation" aria-label="Hoofdnavigatie"><a class="current" href="' . $e(\Brebo\Office\Intake\OfficeMount::basePath()) . '">Mijn werkplek</a>';
foreach ($navItems as [$groupName, $description, $links]) {
  echo '<h2>' . $e($groupName) . '</h2>';
  if ($links === []) {
    echo '<span class="muted">Nog niet aangesloten</span>';
  }
  foreach ($links as [$name, $url]) {
    echo '<a href="' . $e($url) . '">' . $e($name) . '</a>';
  }
}
if (\Brebo\Office\Intake\OfficeMount::isTest()
  && getenv('OFFICE_PERSONAL_DASHBOARD_ENABLED') === 'enabled'
  && getenv('OFFICE_DASHBOARD_PREFERENCES_SCHEMA_VERIFIED') === 'enabled') {
  echo '<h2>Persoonlijk</h2><a href="/office-test/mijn-dashboard">Mijn dashboard</a>';
}
echo '</nav></aside><div class="workspace">';
if ($isTestEnvironment) {
  echo '<div class="testbanner" role="status">TESTOMGEVING — geen productiegegevens</div>';
}
if (\Brebo\Office\Intake\OfficeMount::isTest()
  && getenv('OFFICE_PERSONAL_DASHBOARD_ENABLED') === 'enabled'
  && getenv('OFFICE_DASHBOARD_PREFERENCES_SCHEMA_VERIFIED') === 'enabled') {
  $navItems[] = ['Mijn dashboard', 'Persoonlijke KPI-indeling',
    [['Mijn dashboard', \Brebo\Office\Intake\OfficeMount::basePath() . '/mijn-dashboard']]];
}
echo '<header class="topbar"><strong>Mijn werkplek</strong><form method="post" action="' . $e($logoutUrl) . '"><button type="submit">Uitloggen</button></form></header><main class="content"><nav class="office-home-tabs" aria-label="Werkplek tabbladen"><a class="office-home-tab" aria-current="page" href="' . $e(\Brebo\Office\Intake\OfficeMount::basePath() . '/') . '">Overzicht</a></nav><h1>' . $e($greeting) . '</h1><p class="intro">Jouw projecten, aandachtspunten en beschikbare werkzaamheden.</p>';
if($agenda){
  try{echo $agenda->render($_GET);}catch(Throwable $ex){echo '<p>Agenda tijdelijk niet beschikbaar.</p>';}
}
echo '<div class="cards office-home-top-kpis">';
if ($isTestEnvironment && $crmEnabled) {
  require_once dirname(__DIR__).'/src/Dashboard/OfficeCommercialKpis.php';
  foreach (\Brebo\Office\Dashboard\OfficeCommercialKpis::cards($db,(string)$operator->operatorId,$calcEnabled) as $card) {
    $value=$card['value'];
    echo '<section class="panel office-home-commercial-kpi" data-commercial-kpi="'.$e($card['id']).'" data-data-state="'.($value===null?'unavailable':($value===0?'zero':'available')).'"><h2>'.$e($card['label']).'</h2><div class="number">'.($value===null?'—':$e((string)$value)).'</div><p class="muted-text">'.($value===null?'Niet beschikbaar':$e($card['note'])).'</p>';
    if ($card['url']!==null) {
      $linkLabel=['leads'=>'Open leads','deals'=>'Open deals','calculations'=>'Open calculaties','quotations'=>'Open offertes'][$card['id']];
      echo '<a href="'.$e($card['url']).'">'.$e($linkLabel).' →</a>';
    }
    echo '</section>';
  }
}
if ($projectsEnabled && $myProjectCount !== null) {
  echo '<section class="panel"><h2>Mijn projecten</h2><div class="number">' . $myProjectCount . '</div><p class="muted-text">Projecten waartoe je toegang hebt</p><a href="' . $e((string)$projectsUrl) . '">Open projecten →</a></section>';
}
if ($importReviewEnabled) {
  echo '<section class="panel"><h2>Urenverantwoording</h2><div class="number">' . ($importIssueCount === null ? '—' : (string)$importIssueCount) . '</div><p class="muted-text">Afwijkingen ter controle</p><a href="' . $e(\Brebo\Office\Intake\OfficeMount::route('inzet/importcontrole')) . '#afwijkingen">Bekijk afwijkingen →</a></section>';
}
echo '</div>';
if ($projectsEnabled && $isTestEnvironment) {
  require_once dirname(__DIR__).'/src/Dashboard/OfficeMainKpiView.php';
  echo \Brebo\Office\Dashboard\OfficeMainKpiView::dashboard($db,(string)$operator->operatorId,$financeVisible,$homeClockNonce);
}
require_once dirname(__DIR__).'/src/Dashboard/OfficeProjectActivity.php';
echo \Brebo\Office\Dashboard\OfficeProjectActivity::panel($db,(string)$operator->operatorId,'panel');
if ($recentProjectsUnavailable) {
  echo '<section class="panel"><h2>Mijn recente projecten</h2><p>Het overzicht is tijdelijk niet beschikbaar.</p></section>';
} elseif ($myRecentProjects !== []) {
  echo '<section class="panel"><h2>Mijn recente projecten</h2><ul class="office-home-projects">';
  foreach ($myRecentProjects as $project) {
    $id = filter_var($project['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!is_int($id)) { continue; }
    $name = trim((string)($project['code'] ?? '') . ' · ' . (string)($project['title'] ?? ''), ' ·');
    echo '<li><a href="' . $e(\Brebo\Office\Intake\OfficeMount::basePath() . '/projecten/detail?id=' . $id) . '">' . $e($name !== '' ? $name : 'Project #' . $id) . '</a></li>';
  }
  echo '</ul></section>';
}
if ($recentWork !== []) {
  echo '<section class="panel"><h2>Mijn laatste werkzaamheden</h2><ul>';
  foreach ($recentWork as $item) {
    echo '<li>' . $e(($item->module === 'calculation' ? 'Calculatie' : 'Werkzaamheid') . ' #' . $item->resourceId) . ' — Hervatten nog niet beschikbaar</li>';
  }
  echo '</ul></section>';
}
echo '<section class="panel office-home-modules" aria-label="Onderdelen"><h2>Snel naar</h2><div class="office-home-module-grid">';
$quickCount = 0;
foreach ($navItems as [$groupName, $description, $links]) {
  if ($links === []) continue;
  echo '<article class="office-home-module"><h3>' . $e($groupName) . '</h3><p class="muted-text">' . $e($description) . '</p><nav class="quicklinks" aria-label="' . $e($groupName) . '">';
  foreach ($links as [$name, $url]) {
    echo '<a href="' . $e($url) . '">' . $e($name) . ' →</a>';
    $quickCount++;
  }
  echo '</nav></article>';
}
if ($quickCount === 0) { echo '<p>Er zijn nog geen onderdelen beschikbaar voor jouw account.</p>'; }
echo '</div></section><p class="muted-text">Open een project voor de gekoppelde gebouwen, werkvoorbereiding, uitvoering en documenten.</p></main></div></div></body></html>';
