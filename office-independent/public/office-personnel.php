<?php

declare(strict_types=1);

// Project-scoped personnel administration; Office session and ACL are enforced.
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
if (!in_array(($_SERVER['REQUEST_METHOD'] ?? ''), ['GET', 'POST'], true)) {
  header('Allow: GET, POST');
  http_response_code(405);
  exit;
}
if (getenv('OFFICE_NATIVE_PROJECTS_ENABLED') !== 'enabled'
  || getenv('OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED') !== 'enabled'
  || getenv('OFFICE_TEST_INZET_PERSONNEL_WRITE_ENABLED') !== 'enabled'
  || getenv('OFFICE_TEST_INZET_PERSONNEL_SCHEMA_VERIFIED') !== 'enabled') {
  http_response_code(503);
  exit('Medewerkers zijn nog niet beschikbaar.');
}
$host = $_SERVER['HTTP_HOST'] ?? '';
if (!is_string($host) || !hash_equals((string)getenv('OFFICE_PUBLIC_HOST'), $host)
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
  ] as $file) require_once dirname(__DIR__) . '/src/Intake/' . $file;
  $db = new PDO(
    getenv('OFFICE_INTAKE_PDO_DSN') ?: '',
    getenv('OFFICE_INTAKE_DB_USER') ?: '',
    getenv('OFFICE_INTAKE_DB_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
  );
  $provider = new \Brebo\Office\Intake\WebsiteOfficeCrmCookieSessionProvider(
    new \Brebo\Office\Intake\WebsiteOfficeCrmSessionRepository($db), $_COOKIE, time()
  );
  $operator = $provider->currentOperator();
  if ($operator === null) {
    header('Location: ' . \Brebo\Office\Intake\OfficeMount::route('inloggen'), true, 302);
    exit;
  }
  require_once dirname(__DIR__) . '/src/Inzet/OfficeInzetManageablePeopleRepository.php';
  require_once dirname(__DIR__) . '/src/Inzet/OfficePersonnelProfileForm.php';
  $detailsEnabled = getenv('OFFICE_TEST_PERSONNEL_DETAILS_SCHEMA_VERIFIED') === 'enabled';

require_once dirname(__DIR__).'/src/Inzet/OfficePersonnelIndependentReadiness.php';

if ($detailsEnabled) {
    try {
        $personnelSchema =
            \Brebo\Office\Inzet\OfficePersonnelIndependentReadiness::verify($db);

        $detailsEnabled = $personnelSchema['ready'] === true;
    } catch (\Throwable $error) {
        $detailsEnabled = false;
        error_log('Personnel schema readiness failed');
    }
}

  if ($detailsEnabled) {
    foreach (['OfficePersonnelDetailsRepository.php','OfficePersonnelDetailsAction.php',
      'OfficePersonnelDetailsReadForm.php','OfficePersonnelCreateAction.php','OfficePersonnelStatusAction.php','OfficeInzetPersonnelProfileCsrf.php'] as $file) {
      require_once dirname(__DIR__) . '/src/Inzet/' . $file;
    }
  }
  if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!$detailsEnabled || getenv('OFFICE_BASE_PATH') !== '/office-test') {
      http_response_code(503);
      exit('Dossieropslag niet beschikbaar.');
    }
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    $allowedHost = getenv('OFFICE_PUBLIC_HOST');
    if (!is_string($origin) || !is_string($allowedHost) || !hash_equals('https://' . $allowedHost, $origin)) {
      http_response_code(403);
      exit('Ongeldige herkomst.');
    }
    $secret = getenv('OFFICE_TEST_INZET_CSRF_SECRET');
    if (!is_string($secret) || strlen($secret) < 32) {
      http_response_code(503);
      exit('Beveiligingsconfiguratie ontbreekt.');
    }
    try {
      $statusAction = $_POST['personnel_action'] ?? null;
      if ($statusAction === 'link_account') {
        require_once dirname(__DIR__).'/src/Inzet/OfficePersonnelAccountLink.php';
        if (!(new \Brebo\Office\Inzet\OfficePersonnelAccountLink($db))->link($operator->operatorId, $operator->sessionId, $secret, $_POST, getenv('OFFICE_BASE_PATH') === '/office-test')) {
          http_response_code(403); exit('Koppeling niet toegestaan of reeds aanwezig.');
        }
        header('Location: /office-test/personeel/medewerkers/detail?status=all&person_id=' . (int)$_POST['person_id'] . '&saved=1', true, 303);
        exit;
      }
      if ($statusAction === 'create') {
        $createdId = (new \Brebo\Office\Inzet\OfficePersonnelCreateAction($db))->create($_POST, $operator->operatorId, $operator->sessionId, $secret);
        if ($createdId === null) { http_response_code(403); exit('Geen wijzigingsrechten.'); }
        header('Location: /office-test/personeel/medewerkers/detail?status=all&person_id=' . $createdId . '&saved=1', true, 303);
        exit;
      }
      if ($statusAction === 'archive' || $statusAction === 'reactivate') {
        $changed = (new \Brebo\Office\Inzet\OfficePersonnelStatusAction($db))->apply($_POST, $operator->operatorId, $operator->sessionId, $secret);
        if (!$changed) { http_response_code(403); exit('Geen wijzigingsrechten.'); }
        $savedPersonId = filter_var($_POST['person_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        header('Location: /office-test/personeel/medewerkers/detail?status=all&person_id=' . $savedPersonId . '&saved=1', true, 303);
        exit;
      }
      $action = new \Brebo\Office\Inzet\OfficePersonnelDetailsAction(
        new \Brebo\Office\Inzet\OfficePersonnelDetailsRepository($db));
      if (!$action->update($_POST, $operator->operatorId, $operator->sessionId, $secret)) {
        http_response_code(403);
        exit('Geen wijzigingsrechten.');
      }
      $savedPersonId = filter_var($_POST['person_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
      header('Location: /office-test/personeel/medewerkers/detail?status=all&person_id=' . $savedPersonId . '&saved=1', true, 303);
      exit;
    } catch (InvalidArgumentException|DomainException $exception) {
      http_response_code(422);
      exit('Ongeldige dossierwijziging.');
    }
  }
  $statement = $db->prepare("SELECT DISTINCT p.id, p.title FROM office_projects p
    INNER JOIN office_project_memberships m ON m.project_id = p.id
    INNER JOIN office_operator_accounts a ON a.id = m.operator_id
    WHERE m.operator_id = ? AND m.permission = 'manage' AND a.active = 1
    ORDER BY p.id DESC LIMIT 100");
  $statement->execute([$operator->operatorId]);
  $projects = $statement->fetchAll(PDO::FETCH_ASSOC);
  $repo = new \Brebo\Office\Inzet\OfficeInzetManageablePeopleRepository($db);
  $status = $_GET['status'] ?? 'active';
  if (!is_string($status) || !in_array($status, ['active', 'inactive', 'all'], true)) {
    $status = 'active';
  }
  $people = [];
  foreach ($projects as $project) {
    foreach ($repo->listForOperatorByStatus($operator->operatorId, (int)$project['id'], $status) as $person) {
      $id = (int)$person['id'];
      if ($id > 0) {
        if (!isset($people[$id])) $people[$id] = $person + ['projects' => []];
        $people[$id]['projects'][] = (string)$project['title'];
        if (!isset($people[$id]['project_id'])) $people[$id]['project_id'] = (int)$project['id'];
      }
    }
  }
} catch (Throwable $exception) {
  http_response_code(503);
  exit('Medewerkers tijdelijk niet beschikbaar.');
}
$detailPage = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) === '/office-test/personeel/medewerkers/detail';
$e = static fn(mixed $value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$selected = filter_input(INPUT_GET, 'person_id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
require_once dirname(__DIR__).'/src/Approval/OfficeTestSiteAdministratorAccess.php';

$personnelAdmin = (new \Brebo\Office\Approval\OfficeTestSiteAdministratorAccess($db))->isAuthorized(
    $operator->operatorId,
    getenv('OFFICE_BASE_PATH') === '/office-test'
);

// Central personnel overview, independent of project assignment.
if ($personnelAdmin) {
    $centralPeople = $db->query(
        "SELECT id, display_name, personnel_number, active
         FROM office_inzet_people
         ORDER BY display_name, id"
    )->fetchAll(\PDO::FETCH_ASSOC);

    foreach ($centralPeople as $centralPerson) {
        $centralId = (int)$centralPerson['id'];

        if (isset($people[$centralId])) continue;

        $active = (int)$centralPerson['active'] === 1;

        if ($status === 'active' && !$active) continue;
        if ($status === 'inactive' && $active) continue;
        if ($status === 'archived' && $active) continue;

        $centralPerson['projects'] = [];
        $centralPerson['project_id'] = 0;

        $people[$centralId] = $centralPerson;
    }
}

$creating = ($_GET['view'] ?? '') === 'new'
    && $detailsEnabled
    && ($personnelAdmin || $projects !== []);
header('Content-Type: text/html; charset=utf-8');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
echo '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Medewerkers · BREBO Office</title></head><body class="office-personnel-page"><main><div class="office-personnel-head"><div><h1>Personeel · Medewerkers</h1><p>Centraal medewerkersoverzicht. Zichtbaarheid volgens je personeels- en projectrechten.</p></div></div>';
require_once dirname(__DIR__).'/src/Intake/OfficeRecordActions.php';
$personnelActions = ['new'=>'/office-test/personeel/medewerkers?view=new'];
$personnelAllowed = ['new'=>true, 'edit'=>false, 'archive'=>false, 'delete'=>false];
if ($detailPage && !$creating && is_int($selected) && isset($people[$selected])) {
  $personnelActions['edit']='/office-test/personeel/medewerkers/detail?status='.rawurlencode($status).'&person_id='.$selected.'#medewerker-detail';
  $personnelAllowed['edit']=true;
}
echo \Brebo\Office\Intake\OfficeRecordActions::render($personnelActions, $personnelAllowed);
if (!$creating && !$detailPage) {
echo '<section><h2>Medewerkers</h2>';
echo '<form method="get" action="/office-test/personeel/medewerkers"><label for="status">Status </label><select id="status" name="status"><option value="active"' . ($status === 'active' ? ' selected' : '') . '>Actief</option><option value="inactive"' . ($status === 'inactive' ? ' selected' : '') . '>Inactief</option><option value="all"' . ($status === 'all' ? ' selected' : '') . '>Alle</option></select> <button type="submit">Filteren</button></form>';
foreach ($people as $person) {
  echo '<a class="office-personnel-row" href="/office-test/personeel/medewerkers/detail?status=' . $e($status) . '&amp;person_id=' . (int)$person['id'] . '"><strong>' . $e($person['display_name']) . '</strong> · ' . $e(($person['personnel_number'] ?? '') ?: 'Geen personeelsnummer') . ' · <strong>' . ((int)$person['active'] === 1 ? 'Actief' : 'Inactief') . '</strong><br><small>' . $e(implode(', ', $person['projects'])) . '</small></a>';
}
if ($people === []) echo '<p>Geen medewerkers beschikbaar.</p>';
echo '</section>';
}
if ($detailPage && (!is_int($selected) || !isset($people[$selected]))) { http_response_code(404); echo '<p>Medewerker niet gevonden of niet toegankelijk.</p>'; }
if ($creating && !$detailPage) {
  $secret = getenv('OFFICE_TEST_INZET_CSRF_SECRET');
  if (is_string($secret) && strlen($secret) >= 32) {
    $csrf = \Brebo\Office\Inzet\OfficeInzetPersonnelProfileCsrf::token($operator->sessionId, $secret);
    echo '<section id="nieuwe-medewerker"><h2>Nieuwe medewerker</h2><p><a href="/office-test/personeel/medewerkers">Terug naar overzicht</a></p><form method="post" action="/office-test/personeel/medewerkers">'
      . '<input type="hidden" name="csrf_token" value="' . $e($csrf) . '">'
      . '<input type="hidden" name="personnel_action" value="create">'
      . '<label>Naam <input name="display_name" required maxlength="200"></label> '
      . '<label>Personeelsnummer <input value="Wordt automatisch toegekend" readonly></label> <label>Voornaam <input name="first_name" type="text" maxlength="100"></label> <label>Achternaam <input name="last_name" type="text" maxlength="150"></label> <label>E-mailadres <input name="email" type="email" maxlength="190"></label> ' . ($personnelAdmin ? '<label><input type="checkbox" name="create_account" value="1"> Gebruikersaccount aanmaken</label> ' : '') . '<label>Telefoonnummer <input name="phone_number" type="tel" maxlength="30"></label> <label>Straat <input name="street" type="text" maxlength="190"></label> <label>Huisnummer <input name="house_number" type="text" maxlength="20"></label> <label>Postcode <input name="postal_code" type="text" maxlength="20"></label> <label>Woonplaats <input name="city" type="text" maxlength="120"></label> <label>Landcode <input name="country" type="text" maxlength="2"></label> <label>Functie <input name="job_title" type="text" maxlength="150"></label> <label>Afdeling <input name="department" type="text" maxlength="150"></label> <label>Datum in dienst <input name="employment_start" type="date" maxlength="10"></label> <label>Telefoonland <select name="phone_country"> <option value="NL">Nederland +31</option> <option value="BE">Belgie +32</option> <option value="DE">Duitsland +49</option> <option value="PL">Polen +48</option> <option value="RO">Roemenie +40</option> <option value="TR">Turkije +90</option> </select></label> <label>Dienstverband <select name="employment_type"> <option value="">Selecteren</option> <option value="employee">Eigen personeel</option> <option value="self_employed">ZZP</option> <option value="agency">Inleen</option> <option value="intern">Stagiair</option> <option value="other">Overig</option> </select></label> <label>Contracturen per week <input type="number" name="weekly_hours" min="0" max="60" step="0.25"></label> '
      . '<label>Project <select name="project_id"' . ($personnelAdmin ? '' : ' required') . '>'
      . ($personnelAdmin ? '<option value="">Geen project - later toewijzen</option>' : '');
    foreach ($projects as $project) echo '<option value="' . (int)$project['id'] . '">' . $e($project['title']) . '</option>';
    echo '</select></label> <button type="submit">Medewerker aanmaken</button></form></section>';
  }
}
if ($detailPage && !$creating && is_int($selected) && isset($people[$selected])) {
  echo '<p><a href="/office-test/personeel/medewerkers">← Terug naar medewerkers</a></p><p><a href="/office-test/documenten">Documenten openen</a> · <a href="/office-test/documenten/nieuw?person_id=' . (int)$selected . '">Nieuw document voor medewerker</a></p><div id="medewerker-detail"></div>';
  if (!$detailsEnabled) echo \Brebo\Office\Inzet\OfficePersonnelProfileForm::render($selected, (string)$people[$selected]['display_name'], (string)($people[$selected]['personnel_number'] ?? ''), (bool)$people[$selected]['active']);
  if ($detailsEnabled) {
    try {
      $projectId = (int)$people[$selected]['project_id'];
      $detailsRepo = new \Brebo\Office\Inzet\OfficePersonnelDetailsRepository($db);
      $details = $detailsRepo->find($operator->operatorId, $projectId, $selected);
      $secret = getenv('OFFICE_TEST_INZET_CSRF_SECRET');
      if (is_array($details) && is_string($secret) && strlen($secret) >= 32) {
        $csrf = \Brebo\Office\Inzet\OfficeInzetPersonnelProfileCsrf::token($operator->sessionId, $secret);
        if (($_GET['saved'] ?? '') === '1') echo '<p role="status">Medewerkersgegevens opgeslagen.</p>';
        echo '<section><h2>Medewerkersdossier · ' . $e($people[$selected]['display_name']) . '</h2><p>Personeelsnummer: ' . $e($people[$selected]['personnel_number'] ?? 'Niet opgegeven') . ' · ' . ((int)$people[$selected]['active'] === 1 ? 'Actief' : 'Gearchiveerd') . '</p><p>Projecten: ' . $e(implode(', ', $people[$selected]['projects'])) . '</p></section>';
        echo \Brebo\Office\Inzet\OfficePersonnelDetailsReadForm::render($details, $selected, $projectId, $csrf);

        require_once dirname(__DIR__).'/src/Approval/OfficeTestSiteAdministratorAccess.php';
        if ((new \Brebo\Office\Approval\OfficeTestSiteAdministratorAccess($db))->isAuthorized($operator->operatorId, getenv('OFFICE_BASE_PATH') === '/office-test')) {
          try {
            $linked = $db->prepare('SELECT a.username FROM office_account_personnel_links l JOIN office_operator_accounts a ON a.id=l.operator_id WHERE l.person_id=?');
            $linked->execute([$selected]);
            $username = $linked->fetchColumn();
            echo '<section><h2>Gebruikersaccount</h2>';
            if ($username !== false) echo '<p>Gekoppeld: '.$e($username).'</p>';
            elseif ((int)$people[$selected]['active'] === 1) {
              $accounts = $db->query('SELECT a.id,a.username FROM office_operator_accounts a WHERE a.active=1 AND NOT EXISTS (SELECT 1 FROM office_account_personnel_links l WHERE l.operator_id=a.id) ORDER BY a.username')->fetchAll(PDO::FETCH_ASSOC);
              if ($accounts === []) echo '<p>Geen beschikbare accounts.</p>';
              else {
                echo '<form method="post" action="/office-test/personeel/medewerkers"><input type="hidden" name="personnel_action" value="link_account"><input type="hidden" name="csrf_token" value="'.$e($csrf).'"><input type="hidden" name="person_id" value="'.$selected.'"><input type="hidden" name="project_id" value="'.$projectId.'"><label>Account <select name="account_id" required><option value="">Selecteer account</option>';
                foreach ($accounts as $account) echo '<option value="'.(int)$account['id'].'">'.$e($account['username']).'</option>';
                echo '</select></label><button type="submit">Account koppelen</button></form>';
              }
            } else echo '<p>Medewerker is inactief.</p>';
            echo '</section>';
          } catch (Throwable $linkError) {
            echo '<p>Accountkoppeling tijdelijk niet beschikbaar.</p>';
          }
        }

        // Reuse Office-native OnSite routes; all POST actions recheck manager rights.
        if ($projectId > 0 && getenv('OFFICE_ONSITE_SCHEMA_VERIFIED') === 'enabled'
          && getenv('OFFICE_CRM_SESSION_MODE') === 'enabled') {
          try {
            require_once dirname(__DIR__) . '/src/Inzet/OnSiteOfficeDeviceManagementRepository.php';
            $deviceRepo = new \Brebo\Office\Inzet\OnSiteOfficeDeviceManagementRepository($db);
            $deviceList = $deviceRepo->listDeviceCredentialsForManager($operator->operatorId, $projectId);
            $mine = array_values(array_filter($deviceList, static fn(array $row): bool => (int)$row['person_id'] === $selected));
            echo '<section id="medewerker-onsite"><h2>OnSite · ' . $e($people[$selected]['display_name']) . '</h2>';
            echo '<p>Actieve apparaten: ' . count($mine) . '</p>';
            $onsiteSecret = getenv('OFFICE_TEST_ONSITE_INVITATION_CSRF_SECRET');
            if (is_string($onsiteSecret) && strlen($onsiteSecret) >= 32) {
              require_once dirname(__DIR__) . '/src/Inzet/OnSiteOfficeInvitationCsrf.php';
              $onsiteCsrf = \Brebo\Office\Inzet\OnSiteOfficeInvitationCsrf::token($operator->sessionId, $onsiteSecret);
              if (getenv('OFFICE_TEST_ONSITE_INVITATION_ISSUE_ENABLED') === 'enabled') {
                echo '<h3>Activatie</h3><form method="post" action="/office-test/inzet/onsite/activatie-uitgeven">'
                  . '<input type="hidden" name="csrf_token" value="' . $e($onsiteCsrf) . '">'
                  . '<input type="hidden" name="project_id" value="' . $projectId . '">'
                  . '<input type="hidden" name="person_id" value="' . $selected . '">'
                  . '<label><input type="checkbox" name="confirmation" value="ISSUE" required> Identiteit gecontroleerd</label> '
                  . '<button type="submit">Activatielink via WhatsApp maken</button></form>';
              }
              if (getenv('OFFICE_TEST_ONSITE_DEVICE_REVOKE_ENABLED') === 'enabled') {
                foreach ($mine as $device) {
                  echo '<form method="post" action="/office-test/inzet/onsite/apparaat-intrekken">'
                    . '<input type="hidden" name="csrf_token" value="' . $e($onsiteCsrf) . '">'
                    . '<input type="hidden" name="project_id" value="' . $projectId . '">'
                    . '<input type="hidden" name="person_id" value="' . $selected . '">'
                    . '<input type="hidden" name="token_hash" value="' . $e($device['token_hash']) . '">'
                    . '<span>Apparaat ' . $e(substr((string)$device['token_hash'], 0, 8)) . '</span> '
                    . '<label><input type="checkbox" name="confirmation" value="REVOKE" required> Intrekking bevestigen</label> '
                    . '<button type="submit">Apparaat intrekken</button></form>';
                }
              }
            }
            echo '<p><a href="/office-test/projecten?view=inzet&amp;tab=onsite">Algemeen OnSite-beheer</a></p></section>';
          } catch (Throwable $onsiteError) {
            echo '<section><h2>OnSite</h2><p>Apparaatgegevens tijdelijk niet beschikbaar.</p></section>';
          }
        }

        echo '<form method="post" action="/office-test/personeel/medewerkers" class="office-personnel-archive">'
          . '<input type="hidden" name="csrf_token" value="' . $e($csrf) . '">'
          . '<input type="hidden" name="person_id" value="' . $selected . '">'
          . '<input type="hidden" name="project_id" value="' . $projectId . '">'
          . '<button type="submit" name="personnel_action" value="' . ((int)$people[$selected]['active'] === 1 ? 'archive' : 'reactivate') . '">'
          . ((int)$people[$selected]['active'] === 1 ? 'Archiveren' : 'Heractiveren') . '</button>'
          . '<small>Archiveren bewaart de medewerker en bestaande registraties.</small></form>';
      }
    } catch (Throwable $exception) {
      echo '<p>Medewerkersgegevens tijdelijk niet beschikbaar.</p>';
    }
  }
}
echo '</main></body></html>';
