<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Intake/OfficeProductionRuntime.php';
\Brebo\Office\Intake\OfficeProductionRuntime::requireDispatchedHandler(__FILE__, $_SERVER);


// Read-only native Office project portfolio, isolated from Drupal.
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
$liveClockNonce=base64_encode(random_bytes(18));
$liveClockCsp=getenv('OFFICE_BASE_PATH')==='/office-test'?" script-src 'nonce-{$liveClockNonce}'; connect-src 'self';":"";
$portfolioCssPolicy=getenv('OFFICE_BASE_PATH')==='/office-test' && ($_GET['view']??'')!=='inzet'?"style-src 'self';":"style-src 'unsafe-inline';";
header("Content-Security-Policy: default-src 'none'; ".$portfolioCssPolicy.$liveClockCsp." form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
  header('Allow: GET');
  http_response_code(405);
  exit;
}
if (getenv('OFFICE_NATIVE_PROJECTS_ENABLED') !== 'enabled'
  || getenv('OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED') !== 'enabled') {
  http_response_code(503);
  exit('Projecten zijn nog niet beschikbaar.');
}
$host = $_SERVER['HTTP_HOST'] ?? '';
$allowedHost = getenv('OFFICE_PUBLIC_HOST');
if (!is_string($allowedHost) || $allowedHost === '' || !hash_equals($allowedHost, (string) $host)
  || empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off') {
  http_response_code(403);
  exit;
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
  $db = new PDO(
    getenv('OFFICE_INTAKE_PDO_DSN') ?: '',
    getenv('OFFICE_INTAKE_DB_USER') ?: '',
    getenv('OFFICE_INTAKE_DB_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
  );
  $provider = new \Brebo\Office\Intake\WebsiteOfficeCrmCookieSessionProvider(
    new \Brebo\Office\Intake\WebsiteOfficeCrmSessionRepository($db),
    $_COOKIE,
    time()
  );
  $operator = $provider->currentOperator();
  if ($operator === null) {
    header('Location: ' . \Brebo\Office\Intake\OfficeMount::route('inloggen'), true, 302);
    exit;
  }
  // Default only on the test project landing page; retain existing list bookmarks.
  $requestedView = is_string($_GET['view'] ?? null) ? $_GET['view'] :
    (\Brebo\Office\Intake\OfficeMount::isTest() && $_GET === [] ? 'gantt' : 'list');
  $compactOverall = \Brebo\Office\Intake\OfficeMount::isTest() && $requestedView === 'gantt';
  $ganttDemoRequest = \Brebo\Office\Intake\OfficeMount::isTest()
    && ($_GET['view'] ?? '') === 'gantt' && ($_GET['demo'] ?? '') === '1';
  $demoSql = $ganttDemoRequest ? " AND (UPPER(p.code) LIKE 'DEMO-%' OR UPPER(p.code) LIKE 'TEST-%')" : '';
  $statement = $db->prepare(
    "SELECT p.id, p.code, p.title, p.status, COUNT(DISTINCT pb.building_id) AS building_count
     FROM office_projects p
     INNER JOIN office_project_memberships m ON m.project_id = p.id
     INNER JOIN office_operator_accounts a ON a.id = m.operator_id
     LEFT JOIN office_project_buildings pb ON pb.project_id = p.id
     WHERE m.operator_id = :operator_id AND m.permission IN ('read','manage') AND a.active = 1" . $demoSql . "
     GROUP BY p.id, p.code, p.title, p.status
     ORDER BY p.id DESC" . ($compactOverall ? '' : ' LIMIT 100')
  );
  $statement->execute([':operator_id' => $operator->operatorId]);
  $projects = $statement->fetchAll(PDO::FETCH_ASSOC);
  if (($_GET['live_clock']??'')==='1') {
    if(!\Brebo\Office\Intake\OfficeMount::isTest()||getenv('OFFICE_ONSITE_SCHEMA_VERIFIED')!=='enabled') {
      http_response_code(404);exit;
    }
    header('Content-Type: application/json; charset=utf-8');
    try {
      if(isset($_GET['live_project'])) {
        $liveId=filter_var($_GET['live_project'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        require_once dirname(__DIR__).'/src/Project/OfficeNativeProjectAccess.php';
        if(!is_int($liveId)||!(new \Brebo\Office\Project\OfficeNativeProjectAccess($db))->canRead((string)$operator->operatorId,$liveId)) {
          http_response_code(404);echo '{"error":"not_available"}';exit;
        }
        $liveProject=$db->prepare('SELECT id,title FROM office_projects WHERE id=? LIMIT 1');
        $liveProject->execute([$liveId]);
        $projects=$liveProject->fetchAll(PDO::FETCH_ASSOC);
      }
      require_once dirname(__DIR__).'/src/Inzet/OfficeInzetLiveClock.php';
      $authorizedOvertime=[];
      $clockNow=new \DateTimeImmutable('now',new \DateTimeZone('Europe/Brussels'));
      if(getenv('OFFICE_TEST_ONSITE_OVERTIME_ENABLED')==='enabled') {
        require_once dirname(__DIR__).'/src/Inzet/OfficeInzetOvertimeAction.php';
        if(!\Brebo\Office\Inzet\OfficeInzetOvertimeAction::enabled())throw new \RuntimeException('Overwerkschema niet geverifieerd');
        $authorizedOvertime=\Brebo\Office\Inzet\OfficeInzetOvertimeGrants::authorizedForDay(
          $db,$clockNow->format('Y-m-d'),array_map('intval',array_column($projects,'id'))
        );
      }
      echo json_encode(\Brebo\Office\Inzet\OfficeInzetLiveClock::read($db,(string)$operator->operatorId,$projects,$clockNow,$authorizedOvertime),JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
    } catch(Throwable $liveError) {
      http_response_code(503);echo '{"error":"clock_unavailable"}';
    }
    exit;
  }
  if (($_GET['view'] ?? '') !== 'inzet') {
    require_once dirname(__DIR__) . '/src/Project/OfficeProjectPlanReader.php';
    $projects = \Brebo\Office\Project\OfficeProjectPlanReader::enrich($db, $projects);
  }
} catch (Throwable $exception) {
  http_response_code(503);
  exit('Projectoverzicht tijdelijk niet beschikbaar.');
}
$escape = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$base = \Brebo\Office\Intake\OfficeMount::basePath();
$inzetView = \Brebo\Office\Intake\OfficeMount::isTest() && ($_GET['view'] ?? '') === 'inzet';
$ganttView = !$inzetView && $requestedView === 'gantt';
$kanbanView = !$inzetView && ($_GET['view'] ?? '') === 'kanban';
$externalPortfolio = !$inzetView && \Brebo\Office\Intake\OfficeMount::isTest();
require_once dirname(__DIR__) . '/src/Project/OfficeProjectPortfolioView.php';
header('Content-Type: text/html; charset=utf-8');
echo '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . ($inzetView ? 'Inzet' : 'Projecten') . ' · BREBO Office</title>' . (!$inzetView ? ($externalPortfolio ? '<link rel="stylesheet" href="/office-test/assets/office-project.css">' : '<style>body{margin:0;background:#f4f6f9;color:#1b2634;font:16px system-ui,sans-serif}main{max-width:1100px;margin:40px auto;padding:0 24px}section{background:#fff;border:1px solid #dbe1e8;border-radius:12px;padding:24px}table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:14px;border-bottom:1px solid #dbe1e8}a{color:#175a91}h1{margin-top:0}.inzet-kpis,.inzet-workflows{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:14px;margin:20px 0}.inzet-kpi,.inzet-workflow{border:1px solid #dbe1e8;border-radius:12px;padding:18px;background:#f8fafc}.inzet-kpi span,.inzet-kpi small,.inzet-workflow span{display:block;color:#57677b;font-size:13px}.inzet-kpi strong{display:block;font-size:25px;margin:8px 0}.inzet-workflow strong{display:block}.inzet-workflow span{margin:7px 0}.inzet-workflow p{font-size:14px;margin-bottom:0}@media(max-width:600px){table{display:block;overflow-x:auto}}.office-shell{display:grid;grid-template-columns:230px minmax(0,1fr);min-height:100vh}.office-sidebar{background:#162639;color:#fff;padding:24px 14px}.office-brand{font-size:20px;font-weight:750;margin:0 10px 25px}.office-side-item{display:block;padding:12px 14px;border-radius:8px;color:#e7edf5;text-decoration:none;margin:3px 0}.office-side-item[aria-current]{background:#30516d;color:#fff}.office-side-item.disabled{opacity:.55}.office-shell main{max-width:none;width:100%;margin:0;padding:28px clamp(18px,4vw,55px);min-width:0}.office-tabs{display:flex;gap:20px;border-bottom:1px solid #dbe1e8;margin:0 0 22px;overflow:auto}.office-tab{display:inline-block;padding:12px 2px;text-decoration:none;white-space:nowrap;color:#34465a}.office-tab[aria-current]{border-bottom:3px solid #2e688e;font-weight:700}.office-kpi-panel{background:#fff;border:1px solid #dbe1e8;border-radius:12px;padding:18px;margin:18px 0}.office-kpi-panel summary{cursor:pointer;font-weight:700}.office-kpi-panel strong{font-size:22px;display:block;margin-top:10px}@media(max-width:700px){.office-shell{grid-template-columns:1fr}.office-sidebar{padding:12px}.office-brand{margin:0 0 10px}.office-sidebar nav{display:flex;overflow:auto;gap:4px}.office-side-item{white-space:nowrap}.office-shell main{padding:18px}}

/* BREBO Office: responsive layout correction */
html,body {
  max-width:100%;
  overflow-x:hidden;
}
*,*::before,*::after {
  box-sizing:border-box;
}
.office-shell {
  width:100%;
  max-width:100%;
  min-width:0;
}
.office-shell > main {
  min-width:0;
  max-width:100%;
}
.office-shell section,
.office-shell article {
  min-width:0;
  max-width:100%;
}
.office-tabs {
  max-width:100%;
  flex-wrap:wrap;
}
@media(max-width:900px) {
  .office-shell {
    display:block;
  }
  .office-sidebar {
    width:100%;
    max-width:100%;
  }
}
' . \Brebo\Office\Project\OfficeProjectPortfolioView::styles() . '</style>') : '') . '</head><body'.($externalPortfolio?' class="office-portfolio-page"':'').'><div class="office-shell"><aside class="office-sidebar"><div class="office-brand">BREBO Office</div><nav aria-label="Hoofdnavigatie"><a class="office-side-item" href="' . $escape($base . '/') . '">Overzicht</a><a class="office-side-item' . ($inzetView ? '' : '') . '" ' . ($inzetView ? '' : 'aria-current="page"') . ' href="' . $escape($base . '/projecten') . '">Projecten</a><a class="office-side-item" ' . ($inzetView ? 'aria-current="page"' : '') . ' href="' . $escape($base . '/projecten?view=inzet') . '">Inzet</a></nav></aside><main>' . ($inzetView ? '<section class="inzet-workspace">' : '<section>') . '<h1>' . ($inzetView ? 'Arbeid &amp; Inzet' : 'Projecten') . '</h1><p>' . ($inzetView ? 'Arbeidsplanning, OnSite-registraties en urencontrole voor de projecten waarvoor je toegang hebt.' : 'Projecten waarvoor je toegang hebt.') . '</p>';
if ($inzetView) {
  require_once dirname(__DIR__) . '/src/Inzet/OfficeInzetDashboard.php';
  // Dashboard wordt na de tabselectie weergegeven.
  require_once dirname(__DIR__) . '/src/Inzet/OfficeInzetPlanningWorkbench.php';
  $projectTeams = [];
  if (getenv('OFFICE_TEST_INZET_SHIFT_FORM_PREVIEW') === 'enabled'
    || getenv('OFFICE_TEST_INZET_SHIFT_WRITE_ENABLED') === 'enabled'
    || (getenv('OFFICE_TEST_INZET_PERSONNEL_WRITE_ENABLED') === 'enabled'
      && getenv('OFFICE_TEST_INZET_PERSONNEL_SCHEMA_VERIFIED') === 'enabled')) {
    try {
      require_once dirname(__DIR__) . '/src/Inzet/OfficeInzetManageablePeopleRepository.php';
      $teamRepository = new \Brebo\Office\Inzet\OfficeInzetManageablePeopleRepository($db);
      $teamProjects = $db->prepare("SELECT m.project_id FROM office_project_memberships m
        INNER JOIN office_operator_accounts a ON a.id = m.operator_id
        WHERE m.operator_id = ? AND m.permission = 'manage' AND a.active = 1");
      $teamProjects->execute([$operator->operatorId]);
      $manageableIds = array_map('intval', $teamProjects->fetchAll(PDO::FETCH_COLUMN));
      foreach ($projects as $project) {
        $projectId = (int)$project['id'];
        if (in_array($projectId, $manageableIds, true)) {
          $projectTeams[$projectId] = $teamRepository->listForOperator($operator->operatorId, $projectId);
        }
      }
    } catch (Throwable $exception) {
      // Fail closed: never show partial or unverified personnel data.
      $projectTeams = [];
    }
  }

  // INZET_TABS_V1 - Navigatie, bestaande werkstromen blijven intact.
  $inzetTabs = [
    'overzicht' => 'Dashboard',
    'planning' => 'Arbeidsplanning',
    'medewerkers' => 'Medewerkers',
    'onsite' => 'OnSite',
    'controle' => 'Urencontrole',
    'leveranciers' => 'Leveranciers',
  ];
  $activeInzetTab = (string) ($_GET['tab'] ?? 'overzicht');
  if (!isset($inzetTabs[$activeInzetTab])) {
    $activeInzetTab = 'overzicht';
  }

  if (isset($_GET['profile_project'], $_GET['profile_person'])) {
    $activeInzetTab = 'medewerkers';
  } elseif (isset($_GET['shift_saved'])
    || isset($_GET['shift_updated'])
    || isset($_GET['shift_cancelled'])) {
    $activeInzetTab = 'planning';
  }

  echo '<nav aria-label="Inzet navigatie" class="inzet-tabs">';
  foreach ($inzetTabs as $tabKey => $tabLabel) {
    $tabUrl = $base . '/projecten?' . http_build_query([
      'view' => 'inzet',
      'tab' => $tabKey,
    ]);
    echo '<a href="' . $escape($tabUrl) . '"' . ($activeInzetTab === $tabKey ? ' aria-current="page"' : '') . '>'
      . $escape($tabLabel) . '</a>';
  }
  echo '</nav>';

  if ($activeInzetTab === 'overzicht') {
    require_once dirname(__DIR__).'/src/Inzet/OfficeInzetWeekSnapshot.php';
    require_once dirname(__DIR__).'/src/Inzet/OfficeInzetCalendar.php';
    $now=new DateTimeImmutable('now',new DateTimeZone('Europe/Brussels'));
    $dashboardYear=(int)$now->format('o');$dashboardWeek=(int)$now->format('W');
    $requestedYear=filter_var($_GET['year']??null,FILTER_VALIDATE_INT);
    $requestedWeek=filter_var($_GET['week']??null,FILTER_VALIDATE_INT);
    if(is_int($requestedYear)&&is_int($requestedWeek)) {
      try {
        \Brebo\Office\Inzet\OfficeInzetCalendar::monday($requestedYear,$requestedWeek);
        $dashboardYear=$requestedYear;$dashboardWeek=$requestedWeek;
      } catch (InvalidArgumentException $ignored) {}
    }
    $snapshot=\Brebo\Office\Inzet\OfficeInzetWeekSnapshot::read($db,(string)$operator->operatorId,$projects,$dashboardYear,$dashboardWeek);
    echo \Brebo\Office\Inzet\OfficeInzetDashboard::render($projects,null,$snapshot);
  }

  if($activeInzetTab==='overzicht'&&getenv('OFFICE_ONSITE_SCHEMA_VERIFIED')==='enabled') {
    require_once dirname(__DIR__).'/src/Inzet/OfficeInzetLiveClock.php';
    echo \Brebo\Office\Inzet\OfficeInzetLiveClock::render($liveClockNonce);
  }

  // INZET_TABS_V2 - tabinhoud.
  if ($activeInzetTab === 'controle') {
    echo '<section class="inzet-subpanel"><h2>Urencontrole · OnSite</h2><p>Weekoverzicht van OnSite-registraties. Goedkeuringen worden afzonderlijk gecontroleerd.</p>';
    try {
      require_once dirname(__DIR__) . '/src/Project/OfficeNativeProjectAccess.php';
      require_once dirname(__DIR__) . '/src/Inzet/OnSitePresenceProjector.php';
      require_once dirname(__DIR__) . '/src/Inzet/OfficeInzetHoursOverview.php';
      $overview = new \Brebo\Office\Inzet\OfficeInzetHoursOverview($db);
      require_once dirname(__DIR__) . '/src/Inzet/OfficeInzetWeekCalendar.php';
      $weekInput = (string)($_GET['week'] ?? '');
      $weekStart = new DateTimeImmutable('monday this week', new DateTimeZone('Europe/Brussels'));
      if (preg_match('/^([0-9]{4})-W(0[1-9]|[1-4][0-9]|5[0-3])$/D', $weekInput, $match)) {
        $candidate = (new DateTimeImmutable('now', new DateTimeZone('Europe/Brussels')))->setISODate((int)$match[1], (int)$match[2], 1)->setTime(0, 0);
        if ($candidate->format('o-\\WW') === $weekInput) $weekStart = $candidate;
      }
      $weekStart = $weekStart->setTime(0, 0);
      $weekKey = $weekStart->format('o-\\WW');
      $weekUrl = static fn(DateTimeImmutable $day): string => $base . '/projecten?' . http_build_query(['view'=>'inzet','tab'=>'controle','week'=>$day->format('o-\\WW')]);
      echo '<nav class="inzet-week-navigation" aria-label="Weeknavigatie"><a href="' . $escape($weekUrl($weekStart->modify('-7 days'))) . '">← Vorige week</a><strong>Week ' . $escape($weekStart->format('W / o')) . '</strong><a href="' . $escape($weekUrl($weekStart->modify('+7 days'))) . '">Volgende week →</a></nav>';
      $allProjectSessions = [];
      $projectCalendarRows = [];
      $netEvidence = [];
      foreach ($projects as $project) {
        $projectId = (int)$project['id'];
        try {
          $projectResult = $overview->forProject($operator->operatorId, $projectId);
        } catch (Throwable $projectError) {
          $incidentId = bin2hex(random_bytes(6));
          error_log('[Office Inzet project ' . $projectId . ' incident ' . $incidentId . '] ' . get_class($projectError) . ': ' . $projectError->getMessage());
          echo '<p role="status">Uren van project #' . $projectId . ' tijdelijk niet beschikbaar (meldcode ' . $escape($incidentId) . '). Andere projecten blijven zichtbaar.</p>';
          continue;
        }
        $projectCalendarRows[$projectId] = $projectResult;
        if (!$projectResult['available']) continue;
        if(array_key_exists('active',$projectResult))$netEvidence[$projectId]=$projectResult;
        foreach ($projectResult['sessions'] as $session) $allProjectSessions[] = $session;
      }
      $demoMode = \Brebo\Office\Intake\OfficeMount::isTest() && (string)($_GET['demo'] ?? '') === '1';
      if ($demoMode) {
        require_once dirname(__DIR__) . '/src/Inzet/OfficeInzetWeekDemo.php';
        $demoSessions = \Brebo\Office\Inzet\OfficeInzetWeekDemo::sessions($weekStart, array_column($projects, 'id'));
        $allProjectSessions = $demoSessions;
        echo '<p class="inzet-demo-notice"><strong>DEMONSTRATIEGEGEVENS</strong> — fictieve medewerkers #900001–#900003. Geen echte OnSite-uren of goedkeuringen.</p>';
      } else {
        echo '<p><a href="' . $escape($base . '/projecten?' . http_build_query(['view'=>'inzet','tab'=>'controle','week'=>$weekKey,'demo'=>'1'])) . '">Toon testvoorbeelden</a></p>';
      }
      $projectNames = [];
      foreach ($projects as $project) $projectNames[(int)$project['id']] = (string)$project['title'];
      $moneyDemo = $demoMode && (string)($_GET['mode'] ?? 'hours') === 'money';
      $switchBase = $base . '/projecten?';
      $switchArgs = ['view'=>'inzet','tab'=>'controle','week'=>$weekKey];
      if ($demoMode) $switchArgs['demo'] = '1';
      echo '<nav aria-label="Weekweergave" class="inzet-tabs">';
      foreach (['hours'=>'Uren','money'=>'Geld (€)'] as $mode=>$label) {
        $selectedMode = ($mode === 'money' && $moneyDemo) || ($mode === 'hours' && !$moneyDemo);
        $url = $switchBase . http_build_query($switchArgs + ['mode'=>$mode]);
        if ($mode === 'money' && !$demoMode) {
          echo '<span class="inzet-tab-disabled" aria-disabled="true" title="Financiële koppeling nog niet beschikbaar">Geld (€) · binnenkort</span>';
        } else {
          echo '<a href="' . $escape($url) . '"' . ($selectedMode ? ' aria-current="page"' : '') . '>' . $escape($label) . '</a>';
        }
      }
      echo '</nav>';
      if ($moneyDemo) {
        require_once dirname(__DIR__) . '/src/Inzet/OfficeInzetWeekMoneyDemo.php';
        echo \Brebo\Office\Inzet\OfficeInzetWeekMoneyDemo::render($allProjectSessions, $weekStart, $escape, $projectNames);
      } else {
        echo \Brebo\Office\Inzet\OfficeInzetWeekCalendar::renderKpis($allProjectSessions, $weekStart);
        if (!$demoMode && $base === '/office-test'
            && getenv('OFFICE_TEST_INZET_MANUAL_HOURS_ENABLED') === 'enabled'
            && getenv('OFFICE_TEST_INZET_MANUAL_HOURS_SCHEMA_VERIFIED') === 'enabled'
            && getenv('OFFICE_TEST_INZET_MANUAL_HOURS_WRITE_ENABLED') === 'enabled') {
          require_once dirname(__DIR__).'/src/Inzet/OfficeManualHoursForm.php';
          require_once dirname(__DIR__).'/src/Inzet/OfficeInzetSessionCsrf.php';
          require_once dirname(__DIR__).'/src/Inzet/OfficeInzetManageablePeopleRepository.php';
          try {
          $manualRepo = new \Brebo\Office\Inzet\OfficeInzetManageablePeopleRepository($db);
          $manualProjects = [];
          $manualPeople = [];
          foreach ($projects as $project) {
            $members = $manualRepo->listForOperator($operator->operatorId, (int)$project['id']);
            if (!$members) continue;
            $manualProjects[] = $project;
            foreach ($members as $member) {
              $id = (int)$member['id'];
              $manualPeople[$id] ??= $member;
              $manualPeople[$id]['project_ids'][] = (int)$project['id'];
            }
          }
          $manualSecret = getenv('OFFICE_TEST_INZET_CSRF_SECRET');
          if ($manualProjects && is_string($manualSecret) && strlen($manualSecret) >= 32) {
            echo \Brebo\Office\Inzet\OfficeManualHoursForm::render(
              $manualProjects, array_values($manualPeople), '/office-test/inzet/uren/nieuw',
              \Brebo\Office\Inzet\OfficeInzetSessionCsrf::token($operator->sessionId, $manualSecret),
              (new DateTimeImmutable('now', new DateTimeZone('Europe/Brussels')))->format('Y-m-d')
            );
            echo '<script nonce="'.$escape($liveClockNonce).'">';
            echo <<<'JS'
(() => {
  const project = document.getElementById('manual-project');
  const person = document.getElementById('manual-person');
  if (!project || !person) return;
  const form = project.form;
  const output = document.createElement('output');
  output.setAttribute('aria-live', 'polite');
  form.querySelector('button[type="submit"]').before(output);
  const minutes = value => {
    if (!/^\d{2}:\d{2}$/.test(value)) return NaN;
    const [h,m] = value.split(':').map(Number);
    return h*60+m;
  };
  const format = n => Math.floor(n/60)+' uur '+(n%60)+' min';
  const refresh = () => {
    const gross = minutes(form.elements.end_time.value)-minutes(form.elements.start_time.value);
    const pause = form.elements.pause_minutes.valueAsNumber;
    output.textContent = Number.isInteger(pause) && pause >= 0 && gross > pause
      ? 'Bruto: '+format(gross)+' | Pauze: '+format(pause)+' | Netto (indicatief): '+format(gross-pause)
      : 'Controleer begin, einde en pauze.';
  };
  const filter = () => {
    for (const option of person.options) {
      if (!option.value) continue;
      const allowed = (option.dataset.projects || '').split(',').includes(project.value);
      option.hidden = !allowed;
      option.disabled = !allowed;
      if (!allowed && option.selected) person.value = '';
    }
  };
  project.addEventListener('change', filter);
  form.addEventListener('input', refresh);
  filter();
  refresh();
})();
JS;
            echo '</script>';
          }
          } catch (Throwable $manualFormError) {
            error_log('[Office manual hours form] '.get_class($manualFormError));
            echo '<p role="status">Handmatige urenregistratie tijdelijk niet beschikbaar.</p>';
          }
        }
        echo '<h3>Medewerkers · weekoverzicht</h3>';
        $exactNet=null;
        if(!$demoMode&&count($netEvidence)===count($projects)&&$netEvidence!==[]) {
          try {
            require_once dirname(__DIR__).'/src/Inzet/OfficeInzetActualTime.php';
            $localMonday=new DateTimeImmutable($weekStart->format('Y-m-d').' 00:00:00',new DateTimeZone('Europe/Brussels'));
            $exactNet=\Brebo\Office\Inzet\OfficeInzetActualTime::closedWeekNetSeconds($netEvidence,$localMonday,time());
          } catch(Throwable $netError) {
            echo '<p role="status">Exacte netto daguren tijdelijk niet beschikbaar.</p>';
          }
        }
        echo \Brebo\Office\Inzet\OfficeInzetWeekCalendar::render($allProjectSessions, $weekStart, $escape, $projectNames,$exactNet);
        echo '<p>Open de projectverdeling onder een medewerker voor de uitsplitsing per werkdag.</p>';

        if (!$demoMode && $base === '/office-test'
            && getenv('OFFICE_TEST_INZET_MANUAL_HOURS_ENABLED') === 'enabled'
            && getenv('OFFICE_TEST_INZET_MANUAL_HOURS_SCHEMA_VERIFIED') === 'enabled') {
          echo '<h3 id="manual-hours">Handmatige uren · geselecteerde week</h3>';
          try {
            $manualQuery = $db->prepare("SELECT h.id,h.project_id,h.work_date,h.started_at_utc,
              h.ended_at_utc,h.pause_minutes,h.net_seconds,h.status,h.person_id,h.created_by,
              h.revision,h.reason,h.review_reason,h.reviewed_at,p.display_name
              FROM office_inzet_manual_hours h
              JOIN office_inzet_people p ON p.id=h.person_id
              WHERE h.work_date>=? AND h.work_date<?
              AND EXISTS (SELECT 1 FROM office_project_memberships m
                JOIN office_operator_accounts a ON a.id=m.operator_id
                WHERE m.project_id=h.project_id AND m.operator_id=?
                AND m.permission='manage' AND a.active=1)
              ORDER BY h.work_date,p.display_name,h.started_at_utc,h.id LIMIT 1001");
            $manualQuery->execute([$weekStart->format('Y-m-d'),
              $weekStart->modify('+7 days')->format('Y-m-d'),$operator->operatorId]);
            $manualRows=$manualQuery->fetchAll(PDO::FETCH_ASSOC);
            if (count($manualRows)>1000) {
              echo '<p role="status">Meer dan 1000 registraties; overzicht niet volledig beschikbaar.</p>';
            } elseif (!$manualRows) {
              echo '<p>Geen handmatige uren in deze week.</p>';
            } else {
              require_once dirname(__DIR__).'/src/Inzet/OfficeManualHoursApprovalService.php';
              require_once dirname(__DIR__).'/src/Inzet/OfficeManualHoursReviewForm.php';
              require_once dirname(__DIR__).'/src/Inzet/OfficeInzetSessionCsrf.php';
              $reviewSecret=getenv('OFFICE_TEST_INZET_CSRF_SECRET');
              $reviewEnabled=\Brebo\Office\Inzet\OfficeManualHoursApprovalService::reviewEnabled()
                && is_string($reviewSecret) && strlen($reviewSecret)>=32;
              $reviewToken=$reviewEnabled?\Brebo\Office\Inzet\OfficeInzetSessionCsrf::token($operator->sessionId,$reviewSecret):'';
              $approvalEnabled=\Brebo\Office\Inzet\OfficeManualHoursApprovalService::approvalEnabled();
              $labels=['pending'=>'Wacht op goedkeuring','approved'=>'Goedgekeurd',
                'rejected'=>'Afgekeurd','cancelled'=>'Geannuleerd'];
              $utc=new DateTimeZone('UTC');
              $local=new DateTimeZone('Europe/Brussels');
              echo '<table><thead><tr><th>Datum</th><th>Medewerker</th><th>Project</th>'
                 .'<th>Begin</th><th>Einde</th><th>Pauze</th><th>Netto</th><th>Toelichting</th><th>Status</th><th>Beoordeling</th></tr></thead><tbody>';
              foreach ($manualRows as $row) {
                $start=(new DateTimeImmutable($row['started_at_utc'],$utc))->setTimezone($local);
                $end=(new DateTimeImmutable($row['ended_at_utc'],$utc))->setTimezone($local);
                $seconds=(int)$row['net_seconds'];
                $values=[$row['work_date'],$row['display_name'],
                  $projectNames[(int)$row['project_id']] ?? ('Project '.$row['project_id']),
                  $start->format('H:i'),$end->format('H:i'),$row['pause_minutes'].' min',
                  sprintf('%d:%02d',intdiv($seconds,3600),intdiv($seconds%3600,60)),
                  $row['reason'],$labels[$row['status']] ?? 'Onbekend'];
                echo '<tr>';
                foreach ($values as $value) echo '<td>'.$escape((string)$value).'</td>';
                echo '<td>';
                if ($row['status']==='pending' && $reviewEnabled) {
                  try {
                    \Brebo\Office\Inzet\OfficeManualHoursReviewGuard::assertIndependent($db,(string)$operator->operatorId,(int)$row['person_id'],(string)$row['created_by']);
                    echo \Brebo\Office\Inzet\OfficeManualHoursReviewForm::render((int)$row['id'],(int)$row['revision'],$weekKey,$reviewToken,$approvalEnabled);
                  } catch (DomainException $denied) {
                    echo 'Onafhankelijke fiatteur vereist.';
                  }
                } elseif ($row['status']==='pending') {
                  echo 'Beoordeling niet vrijgegeven.';
                } elseif (in_array($row['status'],['approved','rejected'],true)) {
                  echo $escape((string)$row['review_reason']).'<br>'.$escape((string)$row['reviewed_at']).' UTC';
                } else echo '—';
                echo '</td></tr>';
              }
              echo '</tbody></table>';
              echo '<p>Handmatige uren staan afzonderlijk van OnSite-aanwezigheid. Alleen goedgekeurde uren worden financieel verwerkt.</p>';
            }
          } catch (Throwable $manualError) {
            error_log('[Office manual hours overview] '.get_class($manualError));
            echo '<p role="status">Handmatige uren tijdelijk niet beschikbaar.</p>';
          }
        }
      }
      // Never mix real attendance details into the demonstrative calendar.
      if (!$demoMode) {
      echo '<h3>Details en afwijkingen per project · week ' . $escape($weekStart->format('W / o')) . '</h3>';
      require_once dirname(__DIR__).'/src/Inzet/OfficeInzetCalendar.php';
      require_once dirname(__DIR__).'/src/Dashboard/OfficeLabourWeeks.php';
      $signalNow=new DateTimeImmutable('now',new DateTimeZone('Europe/Brussels'));
      $signalCount=static function(array $evidence)use($weekStart,$signalNow):?int {
        if (getenv('OFFICE_ONSITE_SCHEMA_VERIFIED')!=='enabled'||$evidence===[]) return null;
        try {
          return \Brebo\Office\Dashboard\OfficeLabourWeeks::clock($evidence,$weekStart,$signalNow)['anomalies'];
        } catch(Throwable) {
          return null;
        }
      };
      // The portfolio is bounded to 100 projects. Do not imply completeness at that limit.
      $totalSignals=count($projects)<100&&count($netEvidence)===count($projects)?$signalCount($netEvidence):null;
      echo '<p role="status">Kloksignalen (alle projecten): '.($totalSignals===null?'onbekend':$totalSignals).'</p>';
      echo '<p>Dezelfde klokcontrole als op het hoofddashboard. Bronmeldingen staan apart; projectaantallen zijn niet optelbaar bij projectoverstijgende afwijkingen.</p>';
      $weekFrom=$weekStart->getTimestamp(); $weekTo=$weekStart->modify('+7 days')->getTimestamp();
      $todayLocal=(new DateTimeImmutable('now',new DateTimeZone('Europe/Brussels')))->setTime(0,0)->getTimestamp();
      $stamp=static fn(string $at):int=>\Brebo\Office\Inzet\OfficeInzetCalendar::timestamp($at);
      foreach ($projects as $project) {
        $projectId=(int)$project['id'];
        $result=$projectCalendarRows[$projectId]??null;
        $detailUrl=$base.'/projecten/detail?'.http_build_query(['id'=>$projectId,'tab'=>'arbeid-inzet','year'=>$weekStart->format('o'),'week'=>$weekStart->format('W')]);
        echo '<section><h4>'.$escape((string)$project['title']).' · <a href="'.$escape($detailUrl).'">Open Arbeid / beoordelen ↗</a></h4>';
        if ($result===null||!$result['available']) {
          echo '<p>OnSite-weekgegevens niet beschikbaar. Kloksignalen: onbekend.</p></section>';
          continue;
        }
        $sessions=array_values(array_filter($result['sessions'],static fn(array $session):bool=>
          $stamp((string)$session['started_at'])<$weekTo&&$stamp((string)$session['ended_at'])>$weekFrom));
        $exceptions=array_values(array_filter($result['exceptions'],static function(array $x)use($stamp,$weekFrom,$weekTo,$todayLocal):bool{
          if(!isset($x['occurred_at']))return true;
          $at=$stamp((string)$x['occurred_at']);
          if(($x['reason']??'')==='open_session')return $at<$weekTo&&$at<$todayLocal&&time()>=$weekFrom;
          return $at>=$weekFrom&&$at<$weekTo;
        }));
        $projectSignals=isset($netEvidence[$projectId])?$signalCount([$projectId=>$netEvidence[$projectId]]):null;
        echo '<p>Sessies: '.count($sessions).' · Kloksignalen: '.($projectSignals===null?'onbekend':$projectSignals).' · Bronmeldingen: '.count($exceptions).'</p>';
        foreach($exceptions as $exception){
          echo '<p role="status">Afwijking: '.$escape((string)$exception['reason']).' · medewerker '.(int)$exception['person_id']
            .(!isset($exception['occurred_at'])?' · week niet vastgesteld':'').'</p>';
        }
        if($sessions===[]){echo '<p>Geen afgesloten sessies in deze week.</p></section>';continue;}
        echo '<table><thead><tr><th>Medewerker-ID</th><th>Start</th><th>Einde</th><th>Bruto uren in week</th><th>Actie</th></tr></thead><tbody>';
        foreach($sessions as $session){
          $startAt=$stamp((string)$session['started_at']);$endAt=$stamp((string)$session['ended_at']);
          $seconds=max(0,min($weekTo,$endAt)-max($weekFrom,$startAt));
          $action=($endAt<=$startAt||$endAt>$signalNow->getTimestamp()||$endAt-$startAt>86400)?'Ongeldige klokduur · beoordelen':'Controleren';
          echo '<tr><td>'.(int)$session['person_id'].'</td><td>'.$escape((string)$session['started_at']).'</td><td>'.$escape((string)$session['ended_at']).'</td><td>'.number_format($seconds/3600,2,',','.').'</td><td><a href="'.$escape($detailUrl).'">'.$escape($action).'</a></td></tr>';
        }
        echo '</tbody></table></section>';
      }
      }
    } catch (Throwable $error) {
      // Keep sensitive attendance details out of the browser, but log a
      // correlation token so the real server-side failure can be diagnosed.
      $incidentId = bin2hex(random_bytes(6));
      error_log('[Office Inzet week control ' . $incidentId . '] ' . get_class($error) . ': ' . $error->getMessage());
      echo '<p role="alert">Het weekoverzicht kon niet worden geladen. Meldcode: ' . $escape($incidentId) . '.</p>';
    }
    echo '</section>';
  }

  if ($activeInzetTab === 'medewerkers'
      && getenv('OFFICE_TEST_INZET_PERSONNEL_WRITE_ENABLED') !== 'enabled') {
    echo '<p>Personeelsbeheer is momenteel niet beschikbaar.</p>';
  }


  // Test-only personnel editor: select exclusively from the server-authorized
  // project team; never accept a client-supplied employee list.
  if ($activeInzetTab === 'medewerkers'
    && getenv('OFFICE_TEST_INZET_PERSONNEL_WRITE_ENABLED') === 'enabled'
    && getenv('OFFICE_TEST_INZET_PERSONNEL_SCHEMA_VERIFIED') === 'enabled') {
    $profileSecret = getenv('OFFICE_TEST_INZET_CSRF_SECRET');
    if (is_string($profileSecret) && strlen($profileSecret) >= 32) {
      try {
        require_once dirname(__DIR__) . '/src/Inzet/OfficeInzetPersonnelProfileCsrf.php';
        require_once dirname(__DIR__) . '/src/Inzet/OfficeInzetPersonnelNumberForm.php';
        $requestedProjectId = filter_var($_GET['profile_project'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        $requestedPersonId = filter_var($_GET['profile_person'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        // PERSONNEL_SELECTOR_V1
        echo '<section class="inzet-subpanel"><h2>Medewerkers en personeelsgegevens</h2>';
        $availablePeople = 0;
        foreach ($projectTeams as $teamProjectId => $teamPeople) {
          foreach ($teamPeople as $teamPerson) {
            $personId = (int)($teamPerson['id'] ?? 0);
            if ($personId < 1) continue;
            $availablePeople++;
            $profileUrl = $base . '/projecten?' . http_build_query([
              'view' => 'inzet',
              'tab' => 'medewerkers',
              'profile_project' => (int)$teamProjectId,
              'profile_person' => $personId
            ]);
            // PERSONNEL_CARD_V1
            echo '<article class="inzet-personnel-card">';
            echo '<h3>' . $escape($teamPerson['display_name'] ?? '') . '</h3>';
            echo '<p><strong>Personeelsnummer:</strong> '
              . $escape(($teamPerson['personnel_number'] ?? '') ?: 'Niet ingevuld') . '</p>';
            echo '<p><strong>Project:</strong> ';
            foreach ($projects as $linkedProject) {
              if ((int)$linkedProject['id'] === (int)$teamProjectId) {
                echo $escape($linkedProject['title']);
                break;
              }
            }
            echo '</p>';
            echo '<a href="' . $escape($profileUrl) . '">Personeelsgegevens bewerken</a>';
            echo '</article>';
          }
        }
        if ($availablePeople === 0) {
          echo '<p>Geen medewerkers beschikbaar voor beheer.</p>';
        }
        echo '</section>';
        if (is_int($requestedProjectId) && is_int($requestedPersonId)
          && isset($projectTeams[$requestedProjectId])) {
          foreach ($projectTeams[$requestedProjectId] as $person) {
            if ((int)($person['id'] ?? 0) !== $requestedPersonId) continue;
            $profileToken = \Brebo\Office\Inzet\OfficeInzetPersonnelProfileCsrf::token($operator->sessionId, $profileSecret);
            if (($_GET['profile_saved'] ?? '') === '1') {
              echo '<p role="status">Personeelsnummer opgeslagen.</p>';
            }
            require_once dirname(__DIR__) . '/src/Inzet/OfficePersonnelProfileForm.php';
            echo \Brebo\Office\Inzet\OfficePersonnelProfileForm::render($requestedPersonId, (string)$person['display_name']);
            echo \Brebo\Office\Inzet\OfficeInzetPersonnelNumberForm::render(
              $requestedProjectId, $requestedPersonId, (string)$person['display_name'],
              (string)($person['personnel_number'] ?? ''), $profileToken, $base
            );
            break;
          }
        }
      } catch (Throwable $exception) {
        // Fail closed: an unavailable editor never exposes employee data.
      }
    }
  }


  // Office-native OnSite invitation form. Only show employees from the
  // verified operator's manageable project team; POST rechecks authorization.
  if ($activeInzetTab === 'onsite'
    && getenv('OFFICE_TEST_ONSITE_INVITATION_ISSUE_ENABLED') === 'enabled'
    && getenv('OFFICE_ONSITE_SCHEMA_VERIFIED') === 'enabled'
    && getenv('OFFICE_CRM_SESSION_MODE') === 'enabled'
    && \Brebo\Office\Intake\OfficeMount::isTest()) {
    $invitationSecret = getenv('OFFICE_TEST_ONSITE_INVITATION_CSRF_SECRET');
    if (is_string($invitationSecret) && strlen($invitationSecret) >= 32) {
      try {
        require_once dirname(__DIR__) . '/src/Inzet/OnSiteOfficeInvitationCsrf.php';
        require_once dirname(__DIR__) . '/src/Inzet/OnSiteOfficeDeviceManagementRepository.php';
        require_once dirname(__DIR__) . '/src/Inzet/OfficeInzetManageablePeopleRepository.php';
        $invitationCsrf = \Brebo\Office\Inzet\OnSiteOfficeInvitationCsrf::token($operator->sessionId, $invitationSecret);
        $teamRepository = new \Brebo\Office\Inzet\OfficeInzetManageablePeopleRepository($db);
        $manageQuery = $db->prepare("SELECT m.project_id FROM office_project_memberships m
          INNER JOIN office_operator_accounts a ON a.id = m.operator_id
          WHERE m.operator_id = ? AND m.permission = 'manage' AND a.active = 1");
        $manageQuery->execute([$operator->operatorId]);
        $manageIds = array_map('intval', $manageQuery->fetchAll(PDO::FETCH_COLUMN));
        foreach ($projects as $project) {
          $projectId = (int)$project['id'];
          if (!in_array($projectId, $manageIds, true)) continue;
          $people = $teamRepository->listForOperator($operator->operatorId, $projectId);
          if ($people === []) continue;
          $devices = (new \Brebo\Office\Inzet\OnSiteOfficeDeviceManagementRepository($db))->listForManager($operator->operatorId, $projectId);
          echo '<section class="inzet-subpanel"><h2>OnSite · apparaten per medewerker</h2><p>Actieve apparaatkoppelingen:</p><ul>';
          foreach ($devices as $device) {
            echo '<li>' . $escape($device['display_name']) . ': ' . (int)$device['active_device_count'] . '</li>';
          }
          echo '</ul></section>';
          if (getenv('OFFICE_TEST_ONSITE_DEVICE_REVOKE_ENABLED') === 'enabled') {
            $deviceRecords = (new \Brebo\Office\Inzet\OnSiteOfficeDeviceManagementRepository($db))
              ->listDeviceCredentialsForManager($operator->operatorId, $projectId);
            echo '<section class="inzet-subpanel"><h2>OnSite · apparaat intrekken</h2>';
            foreach ($deviceRecords as $deviceRecord) {
              echo '<form method="post" action="' . $escape($base . '/inzet/onsite/apparaat-intrekken') . '">';
              echo '<input type="hidden" name="csrf_token" value="' . $escape($invitationCsrf) . '">';
              echo '<input type="hidden" name="project_id" value="' . $projectId . '">';
              echo '<input type="hidden" name="person_id" value="' . (int)$deviceRecord['person_id'] . '">';
              echo '<input type="hidden" name="token_hash" value="' . $escape($deviceRecord['token_hash']) . '">';
              echo '<span>' . $escape($deviceRecord['display_name']) . ' · apparaat ' . $escape(substr($deviceRecord['token_hash'], 0, 8)) . '</span> ';
              echo '<label><input type="checkbox" name="confirmation" value="REVOKE" required> Intrekking bevestigen</label> ';
              echo '<button type="submit">Apparaat intrekken</button></form>';
            }
            echo '</section>';
          }
          echo '<section class="inzet-subpanel"><h2>OnSite · medewerker activeren</h2><p>Project: '
            . $escape($project['title']) . '. Controleer de identiteit voordat je een code uitgeeft.</p>';
          echo '<form method="post" action="' . $escape($base . '/inzet/onsite/activatie-uitgeven') . '">';
          echo '<input type="hidden" name="csrf_token" value="' . $escape($invitationCsrf) . '">';
          echo '<input type="hidden" name="project_id" value="' . $projectId . '">';
          echo '<label>Medewerker <select name="person_id" required>';
          foreach ($people as $person) {
            echo '<option value="' . (int)$person['id'] . '">'
              . $escape($person['display_name']) . '</option>';
          }
          echo '</select></label> <label><input type="checkbox" name="confirmation" value="ISSUE" required>'
            . ' Identiteit gecontroleerd</label> <button type="submit">Activatiecode uitgeven</button></form></section>';
        }
      } catch (Throwable $exception) {
        // Fail closed; never expose unauthorized personnel or issuance controls.
      }
    }
  }

  // Read-only weekly planning is gated independently from the projects module.
  if ($activeInzetTab === 'planning'
    && getenv('OFFICE_TEST_INZET_SHIFTS_ENABLED') === 'enabled'
    && getenv('OFFICE_TEST_INZET_SHIFTS_SCHEMA_VERIFIED') === 'enabled') {
    try {
      require_once dirname(__DIR__) . '/src/Inzet/OfficeInzetWeekShiftReadRepository.php';
      $localNow=new DateTimeImmutable('now',new DateTimeZone('Europe/Brussels'));
      $year=(int)$localNow->format('o');$week=(int)$localNow->format('W');
      $requestedYear = filter_var($_GET['year'] ?? null, FILTER_VALIDATE_INT);
      $requestedWeek = filter_var($_GET['week'] ?? null, FILTER_VALIDATE_INT);
      if ($requestedYear !== false && $requestedWeek !== false && $requestedYear >= 2020 && $requestedYear <= 2100 && $requestedWeek >= 1 && $requestedWeek <= 53) {
        $date = (new DateTimeImmutable('now',new DateTimeZone('UTC')))->setISODate($requestedYear,$requestedWeek,1);
        if ((int)$date->format('o') === $requestedYear && (int)$date->format('W') === $requestedWeek) {
          $year = $requestedYear;
          $week = $requestedWeek;
        }
      }
      $ids = array_map(static fn(array $p): int => (int)$p['id'], $projects);
      $shifts = (new \Brebo\Office\Inzet\OfficeInzetWeekShiftReadRepository($db))
        ->listWeek($operator->operatorId, $ids, $year, $week);
      $projectNames = [];
      foreach ($projects as $project) $projectNames[(int)$project['id']] = (string)$project['title'];
      $cancelManageIds = [];
      $cancelToken = null;
      if (getenv('OFFICE_TEST_INZET_SHIFT_WRITE_ENABLED') === 'enabled'
        && getenv('OFFICE_TEST_INZET_SHIFT_CANCEL_ENABLED') === 'enabled') {
        $secret = getenv('OFFICE_TEST_INZET_CSRF_SECRET');
        if (is_string($secret) && strlen($secret) >= 32) {
          require_once dirname(__DIR__) . '/src/Inzet/OfficeInzetSessionCsrf.php';
          $cancelToken = \Brebo\Office\Inzet\OfficeInzetSessionCsrf::token($operator->sessionId,$secret);
          $cancelStmt = $db->prepare("SELECT m.project_id FROM office_project_memberships m
            INNER JOIN office_operator_accounts a ON a.id = m.operator_id
            WHERE m.operator_id = ? AND m.permission = 'manage' AND a.active = 1");
          $cancelStmt->execute([$operator->operatorId]);
          $cancelManageIds = array_map('intval',$cancelStmt->fetchAll(PDO::FETCH_COLUMN));
        }
      }
      // Shared snapshot owns OFFICE_TEST_INZET_ONSITE_WEEK_ACTUALS_ENABLED and OFFICE_ONSITE_SCHEMA_VERIFIED.
      require_once dirname(__DIR__).'/src/Inzet/OfficeInzetWeekSnapshot.php';
      $weekSnapshot=\Brebo\Office\Inzet\OfficeInzetWeekSnapshot::read($db,(string)$operator->operatorId,$projects,$year,$week,$shifts);
      if($weekSnapshot['warnings']!==[]) echo '<p role="status">'.$escape(implode(' ',$weekSnapshot['warnings'])).'</p>';
      echo \Brebo\Office\Inzet\OfficeInzetPlanningWorkbench::renderWeek(
        $shifts, $ids, $year, $week, $projectNames, $cancelManageIds, $cancelToken, getenv('OFFICE_TEST_INZET_SHIFT_RESCHEDULE_ENABLED') === 'enabled', $weekSnapshot['approved'], $weekSnapshot['registered'], $weekSnapshot['names'], $weekSnapshot
      );
      if(getenv('OFFICE_TEST_ONSITE_OVERTIME_ENABLED')==='enabled') {
        try {
          require_once dirname(__DIR__).'/src/Inzet/OfficeInzetOvertimePlanning.php';
          $overtimeSecret=getenv('OFFICE_TEST_INZET_CSRF_SECRET');
          if(!\Brebo\Office\Inzet\OfficeInzetOvertimeAction::enabled()||!is_string($overtimeSecret)||strlen($overtimeSecret)<32)throw new \RuntimeException('Overwerkvrijgave nog niet beschikbaar');
          echo \Brebo\Office\Inzet\OfficeInzetOvertimePlanning::render($db,(string)$operator->operatorId,$operator->sessionId,$overtimeSecret,$projects,$year,$week,$_GET);
        } catch(\Throwable $error) {
          echo '<p role="status">Overwerkvrijgave niet beschikbaar. Controleer de geverifieerde configuratie.</p>';
        }
      }
      $updatedShift = filter_var($_GET['shift_updated'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
      if (getenv('OFFICE_TEST_INZET_SHIFT_WRITE_ENABLED') === 'enabled'
        && getenv('OFFICE_TEST_INZET_SHIFT_RESCHEDULE_ENABLED') === 'enabled'
        && is_int($updatedShift)) {
        $updatedStmt = $db->prepare("SELECT s.id FROM office_inzet_shifts s
          INNER JOIN office_project_memberships m ON m.project_id = s.project_id
          INNER JOIN office_operator_accounts a ON a.id = m.operator_id
          WHERE s.id = ? AND s.status IN ('planned','confirmed') AND m.operator_id = ?
            AND m.permission IN ('read','manage') AND a.active = 1 LIMIT 1");
        $updatedStmt->execute([$updatedShift,$operator->operatorId]);
        if ($updatedStmt->fetchColumn()) {
          echo '<p role="status">Dienst #' . $updatedShift . ' is gewijzigd.</p>';
        }
      }
      $cancelledShift = filter_var($_GET['shift_cancelled'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
      if (getenv('OFFICE_TEST_INZET_SHIFT_WRITE_ENABLED') === 'enabled'
        && getenv('OFFICE_TEST_INZET_SHIFT_CANCEL_ENABLED') === 'enabled'
        && is_int($cancelledShift)) {
        $cancelledStmt = $db->prepare("SELECT s.id FROM office_inzet_shifts s
          INNER JOIN office_project_memberships m ON m.project_id = s.project_id
          INNER JOIN office_operator_accounts a ON a.id = m.operator_id
          WHERE s.id = ? AND s.status = 'cancelled' AND m.operator_id = ?
            AND m.permission IN ('read','manage') AND a.active = 1 LIMIT 1");
        $cancelledStmt->execute([$cancelledShift, $operator->operatorId]);
        if ($cancelledStmt->fetchColumn()) {
          echo '<p role="status">Dienst #' . $cancelledShift . ' is geannuleerd.</p>';
        }
      }
      $savedShift = filter_var($_GET['shift_saved'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
      if (getenv('OFFICE_TEST_INZET_SHIFT_WRITE_ENABLED') === 'enabled'
        && $savedShift !== false && is_int($savedShift)) {
        // Confirm only a shift visible to this operator; never trust the query ID.
        $savedStmt = $db->prepare("SELECT s.id FROM office_inzet_shifts s
          INNER JOIN office_project_memberships m ON m.project_id = s.project_id
          INNER JOIN office_operator_accounts a ON a.id = m.operator_id
          WHERE s.id = ? AND m.operator_id = ? AND m.permission IN ('read','manage') AND a.active = 1 LIMIT 1");
        $savedStmt->execute([$savedShift, $operator->operatorId]);
        if ($savedStmt->fetchColumn()) {
          echo '<p role="status">Dienst #' . $savedShift . ' is opgeslagen.</p>';
        }
      }
      // Test-only disabled preview. The manager's selectable employees are
      // obtained from Office ACL, not a browser-supplied project or user list.
      if (getenv('OFFICE_TEST_INZET_SHIFT_FORM_PREVIEW') === 'enabled'
        || getenv('OFFICE_TEST_INZET_SHIFT_WRITE_ENABLED') === 'enabled') {
        require_once dirname(__DIR__) . '/src/Inzet/OfficeInzetManageablePeopleRepository.php';
        require_once dirname(__DIR__) . '/src/Inzet/OfficeInzetShiftForm.php';
        $manageStmt = $db->prepare("SELECT p.id, p.title FROM office_projects p
          INNER JOIN office_project_memberships m ON m.project_id = p.id
          INNER JOIN office_operator_accounts a ON a.id = m.operator_id
          WHERE m.operator_id = ? AND m.permission = 'manage' AND a.active = 1
          ORDER BY p.title, p.id LIMIT 100");
        $manageStmt->execute([$operator->operatorId]);
        $manageableProjects = $manageStmt->fetchAll(PDO::FETCH_ASSOC);
        if ($manageableProjects !== []) {
          $requestedProject = filter_var($_GET['shift_project'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
          $selectedProject = $manageableProjects[0];
          foreach ($manageableProjects as $manageableProject) {
            if ($requestedProject !== false && (int)$manageableProject['id'] === $requestedProject) {
              $selectedProject = $manageableProject;
              break;
            }
          }
          echo '<form method="get" action="/office-test/projecten" class="inzet-shift-picker" aria-label="Project voor dienst kiezen">'
            . '<input type="hidden" name="view" value="inzet">'
            . '<input type="hidden" name="tab" value="planning">'
            . '<input type="hidden" name="year" value="' . (int)$year . '">'
            . '<input type="hidden" name="week" value="' . (int)$week . '">'
            . '<label for="shift-project-choice">Project voor nieuwe dienst</label>'
            . '<select id="shift-project-choice" name="shift_project">';
          foreach ($manageableProjects as $manageableProject) {
            $projectId = (int)$manageableProject['id'];
            echo '<option value="' . $projectId . '"' . ($projectId === (int)$selectedProject['id'] ? ' selected' : '') . '>'
              . htmlspecialchars((string)$manageableProject['title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
              . '</option>';
          }
          echo '</select><button type="submit">Project kiezen</button></form>';
          $manageablePeople = (new \Brebo\Office\Inzet\OfficeInzetManageablePeopleRepository($db))
            ->listForOperator($operator->operatorId, (int)$selectedProject['id']);
          if ($manageablePeople === []) {
              echo '<p>Geen actieve medewerkers gekoppeld.</p>';
            } elseif (getenv('OFFICE_TEST_INZET_SHIFT_WRITE_ENABLED') === 'enabled') {
            require_once dirname(__DIR__) . '/src/Inzet/OfficeInzetSessionCsrf.php';
            require_once dirname(__DIR__) . '/src/Inzet/OfficeInzetAuthenticatedShiftAction.php';
            $csrfSecret = getenv('OFFICE_TEST_INZET_CSRF_SECRET');
            if (!is_string($csrfSecret) || strlen($csrfSecret) < 32) {
              throw new RuntimeException('Shift form security configuration missing');
            }
            $csrfToken = \Brebo\Office\Inzet\OfficeInzetSessionCsrf::token($operator->sessionId, $csrfSecret);
            echo \Brebo\Office\Inzet\OfficeInzetShiftForm::renderEditable(
              $selectedProject, $manageablePeople, '/office-test/inzet/dienst/nieuw', $csrfToken
            );
          } else {
            echo \Brebo\Office\Inzet\OfficeInzetShiftForm::render([$selectedProject], $manageablePeople);
          }
        }
      }
    } catch (Throwable $exception) {
      echo '<p>Weekplanning tijdelijk niet beschikbaar.</p>';
    }
  }

  if($activeInzetTab==='planning') {
    // Primary work surface first; the live clock remains independent of shift readiness.
    if(getenv('OFFICE_ONSITE_SCHEMA_VERIFIED')==='enabled') {
      require_once dirname(__DIR__).'/src/Inzet/OfficeInzetLiveClock.php';
      echo \Brebo\Office\Inzet\OfficeInzetLiveClock::render($liveClockNonce);
    }
    echo \Brebo\Office\Inzet\OfficeInzetPlanningWorkbench::render($projects,$base,$projectTeams);
  }
}
if (!$inzetView) {
  if((($ganttView&&!$compactOverall)||$kanbanView)&&\Brebo\Office\Intake\OfficeMount::isTest()
    &&($_GET['demo']??'')!=='1'&&getenv('OFFICE_ONSITE_SCHEMA_VERIFIED')==='enabled') {
    require_once dirname(__DIR__).'/src/Inzet/OfficeInzetLiveClock.php';
    echo \Brebo\Office\Inzet\OfficeInzetLiveClock::render($liveClockNonce);
  }
if ($externalPortfolio) {
  echo '<nav aria-label="Projectweergaven" class="office-view-switch"><a href="' . $escape($base . '/projecten?view=gantt') . '"' . ($ganttView ? ' aria-current="page"' : '') . '>Overallplanning</a><a href="' . $escape($base . '/projecten?view=list') . '"' . (!$ganttView && !$kanbanView ? ' aria-current="page"' : '') . '>Lijst</a><a href="' . $escape($base . '/projecten?view=kanban') . '"' . ($kanbanView ? ' aria-current="page"' : '') . '>Planbord</a></nav>';
} else {
  echo '<nav aria-label="Projectweergaven" class="office-view-switch"><a href="' . $escape($base . '/projecten') . '">Lijst</a><a href="' . $escape($base . '/projecten?view=gantt') . '">Planschema</a><a href="' . $escape($base . '/projecten?view=kanban') . '">Planbord</a></nav>';
}
if ($kanbanView) {
  require_once dirname(__DIR__) . '/src/Project/OfficeProjectTrafficLight.php';
  require_once dirname(__DIR__) . '/src/Project/OfficeProjectPortfolioKanban.php';
  echo \Brebo\Office\Project\OfficeProjectPortfolioKanban::render($projects, $base);
} elseif ($ganttView) {
  if (\Brebo\Office\Intake\OfficeMount::isTest()) {
    echo '<p><a href="' . $escape($base . '/projecten?view=gantt&demo=1') . '">Toon echte testprojecten uit de Office-database</a></p>';
  }
  $demo = \Brebo\Office\Intake\OfficeMount::isTest() && ($_GET['demo'] ?? '') === '1';
  if ($demo) {
    // Only genuine Office database rows, already scoped by operator membership.
    $projects = array_values(array_filter($projects, static fn(array $project): bool =>
      preg_match('/^(DEMO|TEST)-/i', (string)($project['code'] ?? '')) === 1));
    echo '<p role="status" class="office-portfolio-test-notice"><strong>TESTPROJECTEN UIT OFFICE-DATABASE.</strong> Geen fictieve PHP-records. Alleen projecten met code DEMO- of TEST- en bestaande toegangsrechten.</p>';
  }
  if ($compactOverall) {
    require_once dirname(__DIR__) . '/src/Project/OfficeProjectPortfolioGantt.php';
    $windowQuery = $_GET;
    if ($demo && ($windowQuery['mode'] ?? '') === 'source') $windowQuery['mode'] = 'planning';
    if (!$demo && \Brebo\Office\Intake\OfficeMount::isTest()) {
      require_once dirname(__DIR__) . '/src/Project/OfficeProjectPortfolioSourceSnapshot.php';
      $historicalMode = ($windowQuery['mode'] ?? '') === 'source';
      try {
        // Read only already authorized project rows; retain the complete current portfolio.
        $historicalProjects = \Brebo\Office\Project\OfficeProjectPortfolioSourceSnapshot::read($db, $projects);
        if ($historicalMode) {
          $projects = $historicalProjects;
          if (empty($windowQuery['from']) && ($windowQuery['range'] ?? '4y') === '4y') {
            $dates = array_filter(array_map(static fn(array $p) => $p['source_snapshot']['start'], $projects));
            if ($dates !== []) $windowQuery['from'] = min($dates);
          }
        } else {
          $snapshots = array_column($historicalProjects, 'source_snapshot', 'id');
          foreach ($projects as &$project) {
            if (isset($snapshots[$project['id']])) $project['source_snapshot'] = $snapshots[$project['id']];
          }
          unset($project);
          // Overallplanning includes all accessible projects by default; filters remain available.
          if (!isset($windowQuery['scope'])) $windowQuery['scope'] = 'all';
        }
      } catch (Throwable $unavailable) {
        if ($historicalMode) $projects = [];
        echo '<p role="status" class="office-portfolio-test-notice">Historische datumreferenties tijdelijk niet beschikbaar.</p>';
      }
    }
    $window = \Brebo\Office\Project\OfficeProjectPortfolioGantt::window($windowQuery);
    $weekAssignments = [];
    $capacity = null;
    if ($window['mode'] === 'capacity' && !$demo
      && getenv('OFFICE_TEST_INZET_SHIFTS_ENABLED') === 'enabled'
      && getenv('OFFICE_TEST_INZET_SHIFTS_SCHEMA_VERIFIED') === 'enabled') {
      try {
        require_once dirname(__DIR__) . '/src/Project/OfficeProjectPortfolioPlannedHours.php';
        $capacity = [];
        for ($i=0; $i<$window['weeks']; $i++) {
          $weekStart = $window['from']->modify('+'.($i*7).' days');
          $assigned = \Brebo\Office\Project\OfficeProjectPortfolioPlannedHours::secondsByProject(
            $db, (string)$operator->operatorId, (int)$weekStart->format('o'), (int)$weekStart->format('W')
          );
          $weekAssignments[] = $assigned;
          $capacity[] = $assigned === null ? null : array_sum($assigned);
        }
      } catch (Throwable $unavailable) { $capacity = null; $weekAssignments = []; }
    }
    echo \Brebo\Office\Project\OfficeProjectPortfolioGantt::renderCompact($projects, $base, $window, $capacity, $demo, $liveClockNonce,
      getenv('OFFICE_TEST_PROJECT_PLANNING_ENABLED') === 'enabled', $weekAssignments);
    if (!$demo && getenv('OFFICE_ONSITE_SCHEMA_VERIFIED')==='enabled') {
      require_once dirname(__DIR__).'/src/Inzet/OfficeInzetLiveClock.php';
      echo \Brebo\Office\Inzet\OfficeInzetLiveClock::render($liveClockNonce);
    }
  } else {
  $criticalOnly = ($_GET['filter'] ?? '') === 'kritiek';
  $sortOptions = ['name_asc'=>'Naam A-Z','name_desc'=>'Naam Z-A','newest'=>'Nieuwste eerst','oldest'=>'Oudste eerst','status'=>'Status','buildings'=>'Meeste gebouwen'];
  $groupOptions = ['none'=>'Geen groepering','status'=>'Status','buildings'=>'Gebouwen gekoppeld'];
  $sort = (string)($_GET['sort'] ?? 'name_asc');
  $group = (string)($_GET['group'] ?? 'none');
  if (!isset($sortOptions[$sort])) $sort = 'name_asc';
  if (!isset($groupOptions[$group])) $group = 'none';
  $ganttUrl = static fn(bool $critical): string => $base . '/projecten?' . http_build_query(
    ['view'=>'gantt','sort'=>$sort,'group'=>$group] + ($demo ? ['demo'=>'1'] : []) + ($critical ? ['filter'=>'kritiek'] : [])
  );
  echo ($externalPortfolio?'<nav aria-label="Planschema filters" class="office-view-switch office-portfolio-filters">':'<nav aria-label="Planschema filters" style="display:flex;gap:12px;margin:12px 0">')
    . '<a href="' . $escape($ganttUrl(false)) . '"' . (!$criticalOnly ? ' aria-current="page"' : '') . '>Alle projecten</a>'
    . '<a href="' . $escape($ganttUrl(true)) . '"' . ($criticalOnly ? ' aria-current="page"' : '') . '>Alleen kritiek</a></nav>';
  $visibleProjects = $criticalOnly
    ? array_values(array_filter($projects, static fn(array $project): bool =>
        in_array(strtolower(trim((string)($project['status'] ?? ''))), ['kritiek', 'critical'], true)))
    : $projects;
  echo '<form method="get" action="' . $escape($base . '/projecten') . ($externalPortfolio?'" class="office-portfolio-filter-form">':'" style="display:flex;flex-wrap:wrap;gap:12px;align-items:end;margin:16px 0">')
    . '<input type="hidden" name="view" value="gantt">';
  if ($criticalOnly) echo '<input type="hidden" name="filter" value="kritiek">';
  if ($demo) echo '<input type="hidden" name="demo" value="1">';
  echo '<label>Sorteren <select name="sort">';
  foreach ($sortOptions as $key=>$label) echo '<option value="' . $escape($key) . '"' . ($sort === $key ? ' selected' : '') . '>' . $escape($label) . '</option>';
  echo '</select></label><label>Groeperen <select name="group">';
  foreach ($groupOptions as $key=>$label) echo '<option value="' . $escape($key) . '"' . ($group === $key ? ' selected' : '') . '>' . $escape($label) . '</option>';
  echo '</select></label><button type="submit">Toepassen</button></form>';
  usort($visibleProjects, static function(array $a,array $b) use ($sort): int {
    $name = static fn(array $p): string => (string)($p['title'] ?? '');
    return match($sort) {
      'name_desc' => strnatcasecmp($name($b),$name($a)),
      'newest' => (int)$b['id'] <=> (int)$a['id'],
      'oldest' => (int)$a['id'] <=> (int)$b['id'],
      'status' => (['kritiek'=>0,'critical'=>0,'in wacht'=>1,'on hold'=>1,'op schema'=>2,'in de pas'=>2,'gereed'=>3,'completed'=>3,'afgevoerd'=>4,'vervallen'=>5][strtolower(trim((string)$a['status']))] ?? 6) <=> (['kritiek'=>0,'critical'=>0,'in wacht'=>1,'on hold'=>1,'op schema'=>2,'in de pas'=>2,'gereed'=>3,'completed'=>3,'afgevoerd'=>4,'vervallen'=>5][strtolower(trim((string)$b['status']))] ?? 6) ?: strnatcasecmp($name($a),$name($b)),
      'buildings' => (int)$b['building_count'] <=> (int)$a['building_count'],
      default => strcmp($name($a),$name($b)),
    };
  });
  if ($visibleProjects === []) {
    echo '<p>Geen projecten gevonden voor dit filter.</p>';
  } else {
    require_once dirname(__DIR__) . '/src/Project/OfficeProjectPortfolioGantt.php';
    if ($group === 'none') {
      echo \Brebo\Office\Project\OfficeProjectPortfolioGantt::render($visibleProjects, $base);
    } else {
      $groups = [];
      foreach ($visibleProjects as $project) {
        if ($group === 'status') {
          $key = trim((string)($project['status'] ?? '')) ?: 'Onbekend';
        } else {
          $key = (int)($project['building_count'] ?? 0) > 0 ? 'Met gebouwen' : 'Zonder gebouwen';
        }
        $groups[$key][] = $project;
      }
      ksort($groups, SORT_NATURAL | SORT_FLAG_CASE);
      foreach ($groups as $label=>$groupProjects) {
        echo ($externalPortfolio?'<details open class="office-portfolio-group"><summary>':'<details open style="margin:14px 0"><summary style="font-weight:700;cursor:pointer">') . $escape($label) . ' (' . count($groupProjects) . ')</summary>';
        echo \Brebo\Office\Project\OfficeProjectPortfolioGantt::render($groupProjects, $base);
        echo '</details>';
      }
    }
  }
  }
} elseif (!$inzetView) {
  require_once dirname(__DIR__) . '/src/Project/OfficeProjectPageStructure.php';
  require_once dirname(__DIR__) . '/src/Project/OfficeProjectTrafficLight.php';
  require_once dirname(__DIR__) . '/src/Project/OfficeProjectPortfolioView.php';
  $portfolioTotals = [];
  try {
    require_once dirname(__DIR__) . '/src/Finance/OfficeFinanceAccess.php';
    $financeAccess = new \Brebo\Office\Finance\OfficeFinanceAccess($db, (string)$operator->operatorId);
    if ($financeAccess->allows('read')) {
      require_once dirname(__DIR__) . '/src/Project/OfficeProjectPortfolioTotals.php';
      // The visible project list is capped at 100; financial portfolio totals must
      // use the complete ACL-scoped set, never a truncated page.
      $portfolioScope = $db->prepare(
        "SELECT DISTINCT p.id
         FROM office_projects p
         INNER JOIN office_project_memberships m ON m.project_id = p.id
         INNER JOIN office_operator_accounts a ON a.id = m.operator_id
         WHERE m.operator_id = :operator_id
           AND m.permission IN ('read','manage') AND a.active = 1"
      );
      $portfolioScope->execute([':operator_id' => $operator->operatorId]);
      $authorizedPortfolio = $portfolioScope->fetchAll(PDO::FETCH_ASSOC);
      $portfolioTotals['accessible_project_count'] = count($authorizedPortfolio);
      try {
        require_once dirname(__DIR__) . '/src/Project/OfficeProjectPortfolioPlannedHours.php';
        $weekNow = new \DateTimeImmutable('now', new \DateTimeZone('Europe/Brussels'));
        $selectedWeek = isset($_GET['week']) && is_string($_GET['week']) ? $_GET['week'] : '';
        if ($selectedWeek !== '') {
          if (!preg_match('/^(20[2-9][0-9]|2100)-W(0[1-9]|[1-4][0-9]|5[0-3])$/D', $selectedWeek, $weekParts)) {
            throw new \InvalidArgumentException('Invalid planning week');
          }
          $year = (int)$weekParts[1];
          $week = (int)$weekParts[2];
        } else {
          $year = (int)$weekNow->format('o');
          $week = (int)$weekNow->format('W');
        }
        $portfolioTotals['planned_week_seconds'] = \Brebo\Office\Project\OfficeProjectPortfolioPlannedHours::forWeek(
          $db, (string)$operator->operatorId, $year, $week
        );
        $portfolioTotals['planned_week_label'] = sprintf('%04d-W%02d', $year, $week);
      } catch (\Throwable $exception) {
        // Planning is unavailable independently of financial KPI sources.
      }
      // Independent sources: a missing budget must not suppress a valid contract KPI.
      try {
        $budget = \Brebo\Office\Project\OfficeProjectPortfolioTotals::lockedProcurementBudgets($db, $authorizedPortfolio);
        $portfolioTotals['procurement_budget_cents'] = $budget['cents'];
        $portfolioTotals['procurement_covered'] = $budget['covered'];
        $portfolioTotals['procurement_total'] = $budget['total'];
      } catch (\Throwable $exception) {
        // Budget remains unknown.
      }
      try {
        $contracts = \Brebo\Office\Project\OfficeProjectPortfolioTotals::acceptedContractValues($db, $authorizedPortfolio);
        $portfolioTotals['contract_value_cents'] = $contracts['cents'];
        $portfolioTotals['contract_covered'] = $contracts['covered'];
        $portfolioTotals['contract_total'] = $contracts['total'];
      } catch (\Throwable $exception) {
        // Contract value remains unknown.
      }
    }
  } catch (\Throwable $exception) {
    // Missing permissions or unverified budget data must never become zero.
    $portfolioTotals = [];
  }
  // Portfolio labour KPI is cumulative; week-specific hours belong in Inzet.
  // Membership is checked by the repository independently of Finance access.
  try {
    require_once dirname(__DIR__) . '/src/Inzet/OfficeApprovedHoursWeekRepository.php';
    $portfolioTotals['approved_cumulative_seconds'] =
      (new \Brebo\Office\Inzet\OfficeApprovedHoursWeekRepository($db))
        ->forOperatorAllTime((string)$operator->operatorId);
  } catch (\Throwable $exception) {
    // Unavailable sources must not be presented as zero.
  }
  echo \Brebo\Office\Project\OfficeProjectPortfolioView::render($projects, $base, $portfolioTotals);
} elseif ($projects === []) {
  echo '<p>Er zijn nog geen toegankelijke projecten.</p>';
} else {
  require_once dirname(__DIR__) . '/src/Project/OfficeProjectTrafficLight.php';
  echo '<table><thead><tr><th>Projectcode</th><th>Project</th><th>Status</th><th>Stoplicht / risico</th><th>Gebouwen</th></tr></thead><tbody>';
  foreach ($projects as $project) {
    $url = $base . '/projecten/detail?id=' . (int) $project['id'] . ($inzetView ? '&tab=arbeid-inzet' : '');
    echo '<tr><td>' . $escape($project['code']) . '</td><td><a href="' . $escape($url) . '">' . $escape($project['title']) . '</a></td><td>' . $escape($project['status']) . '</td><td>' . \Brebo\Office\Project\OfficeProjectTrafficLight::render($project,\Brebo\Office\Intake\OfficeMount::isTest()) . '</td><td>' . (int) $project['building_count'] . '</td></tr>';
  }
  echo '</tbody></table>';
}
}
if ($inzetView && $activeInzetTab === 'leveranciers') {
  // Test-only, read-only supplier-week register. Never expose the register when
  // the schema, supplier/project links or operator permissions are unverified.
  if (getenv('OFFICE_TEST_SUPPLIER_WEEKS_ENABLED') === 'enabled'
    && getenv('OFFICE_TEST_SUPPLIER_WEEKS_SCHEMA_VERIFIED') === 'enabled') {
    try {
      require_once dirname(__DIR__) . '/src/Inzet/OnSiteSupplierWeekReadRepository.php';
      $authorizedProjectIds = array_map(
        static fn(array $project): int => (int)$project['id'], $projects
      );
      $weeks = (new \Brebo\Office\Inzet\OnSiteSupplierWeekReadRepository($db))
        ->listVisible((int)$operator->operatorId, $authorizedProjectIds);
      echo '<section class="office-inzet-supplier-weeks"><h2>Leveranciersweekstaten</h2>';
      if ($weeks === []) {
        echo '<p>Geen toegankelijke leveranciersweekstaten gevonden.</p>';
      } else {
        echo '<table><thead><tr><th>Leverancier</th><th>ISO-week</th><th>Bestand</th><th>Ontvangen</th></tr></thead><tbody>';
        foreach ($weeks as $week) {
          echo '<tr><td>' . (int)$week['supplier_id'] . '</td><td>'
            . (int)$week['iso_year'] . '-W' . str_pad((string)(int)$week['iso_week'], 2, '0', STR_PAD_LEFT)
            . '</td><td>' . $escape($week['source_filename']) . '</td><td>'
            . $escape($week['created_at']) . '</td></tr>';
        }
        echo '</tbody></table>';
      }
      echo '<p>Alleen ter inzage. Beoordeling en factuurvrijgave zijn nog niet beschikbaar.</p></section>';
    } catch (Throwable $exception) {
      // Do not reveal SQL errors, source files or unverified supplier data.
      echo '<section class="office-inzet-supplier-weeks"><h2>Leveranciersweekstaten</h2>'
        . '<p>Het overzicht is tijdelijk niet beschikbaar.</p></section>';
    }
  }
}
echo '</section></main></div></body></html>';
