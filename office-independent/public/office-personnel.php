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



      if ($statusAction === 'save_role_definition') {
        require_once dirname(__DIR__).'/src/Inzet/OfficePersonnelRoleCatalogManagement.php';

        if (!\Brebo\Office\Inzet\OfficeInzetPersonnelProfileCsrf::verify(
            $_POST['csrf_token'] ?? null,
            $operator->sessionId,
            $secret
        )) {
          http_response_code(403);
          exit('Ongeldige aanvraag.');
        }

        $rawId = $_POST['role_id'] ?? '';
        $roleId = $rawId === '' ? null : filter_var(
          $rawId,
          FILTER_VALIDATE_INT,
          ['options'=>['min_range'=>1]]
        );

        $order = filter_var(
          $_POST['sort_order'] ?? null,
          FILTER_VALIDATE_INT,
          ['options'=>['min_range'=>0,'max_range'=>9999]]
        );

        if ($roleId === false || $order === false
            || !is_string($_POST['role_code'] ?? null)
            || !is_string($_POST['role_label'] ?? null)) {
          http_response_code(400);
          exit('Ongeldige roldefinitie.');
        }

        (new \Brebo\Office\Inzet\OfficePersonnelRoleCatalogManagement($db))
          ->save(
            $roleId,
            $operator->operatorId,
            $_POST['role_code'],
            $_POST['role_label'],
            $order,
            ($_POST['role_active'] ?? '') === '1'
          );

        header(
          'Location: /office-test/personeel/medewerkers?view=roles&saved=1',
          true,
          303
        );
        exit;
      }

      if ($statusAction === 'save_personnel_roles') {
        require_once dirname(__DIR__).'/src/Inzet/OfficePersonnelRoleAssignment.php';

        if (!\Brebo\Office\Inzet\OfficeInzetPersonnelProfileCsrf::verify(
            $_POST['csrf_token'] ?? null,
            $operator->sessionId,
            $secret
        )) {
          http_response_code(403);
          exit('Ongeldige aanvraag.');
        }

        $rolePersonId = filter_var(
          $_POST['person_id'] ?? null,
          FILTER_VALIDATE_INT,
          ['options'=>['min_range'=>1]]
        );

        $roleIds = $_POST['personnel_roles'] ?? [];

        if ($rolePersonId === false || !is_array($roleIds)) {
          http_response_code(400);
          exit('Ongeldige rolselectie.');
        }

        (new \Brebo\Office\Inzet\OfficePersonnelRoleAssignment($db))
          ->save($rolePersonId,$operator->operatorId,$roleIds);

        header(
          'Location: /office-test/personeel/medewerkers/detail?status=all&person_id='
          . $rolePersonId . '&saved=1',
          true,
          303
        );
        exit;
      }




if ($statusAction === 'change_account_lifecycle') {

    if (!\Brebo\Office\Inzet\OfficeInzetPersonnelProfileCsrf::verify(
        $_POST['csrf_token'] ?? null,
        $operator->sessionId,
        $secret
    )) {
        throw new \DomainException(
            'Ongeldige formulierbevestiging.'
        );
    }

    $personId = filter_var(
        $_POST['person_id'] ?? null,
        FILTER_VALIDATE_INT,
        ['options'=>['min_range'=>1]]
    );

    $action = $_POST['lifecycle_action'] ?? '';
    $reason = $_POST['reason'] ?? '';

    if (
        $personId === false
        || !is_string($action)
        || !is_string($reason)
    ) {
        throw new \DomainException('Ongeldige aanvraag.');
    }

    require_once dirname(__DIR__)
        .'/src/Inzet/OfficePersonnelAccountLifecycle.php';

    (new \Brebo\Office\Inzet\OfficePersonnelAccountLifecycle(
        $db
    ))->change(
        $personId,
        $operator->operatorId,
        $action,
        $reason
    );

    header(
        'Location: /office-test/personeel/medewerkers/detail'
        .'?status=all&person_id='.$personId.'&saved=1',
        true,
        303
    );

    exit;
}

if ($statusAction === 'save_module_permission') {

    if (!\Brebo\Office\Inzet\OfficeInzetPersonnelProfileCsrf::verify(
        $_POST['csrf_token'] ?? null,
        $operator->sessionId,
        $secret
    )) {
        throw new \DomainException('Ongeldige formulierbevestiging.');
    }

    $personId = filter_var(
        $_POST['person_id'] ?? null,
        FILTER_VALIDATE_INT,
        ['options'=>['min_range'=>1]]
    );

    $right = $_POST['module_permission'] ?? null;
    $action = $_POST['permission_action'] ?? null;
    $reason = $_POST['reason'] ?? null;

    if ($personId === false
        || !is_string($right)
        || !is_string($action)
        || !is_string($reason)) {
        throw new \DomainException('Ongeldige aanvraag.');
    }

    $parts = explode(':',$right);

    if (count($parts) !== 2) {
        throw new \DomainException('Ongeldige bevoegdheid.');
    }

    require_once dirname(__DIR__)
        .'/src/Inzet/OfficePersonnelPermissionAdmin.php';

    (new \Brebo\Office\Inzet\OfficePersonnelPermissionAdmin(
        $db
    ))->change(
        $operator->operatorId,
        (int)$personId,
        $parts[0],
        $parts[1],
        $action,
        $reason
    );

    header(
        'Location: /office-test/personeel/medewerkers/detail'
        .'?status=all&person_id='.$personId.'&saved=1',
        true,
        303
    );
    exit;
}

if ($statusAction === 'save_project_create_permission') {

    if (
        getenv('OFFICE_BASE_PATH') !== '/office-test'
        || $db->query('SELECT DATABASE()')->fetchColumn()
            !== 'brebo_office_test'
    ) {
        throw new \DomainException('Onjuiste omgeving.');
    }

    if (!\Brebo\Office\Inzet\OfficeInzetPersonnelProfileCsrf::verify(
        $_POST['csrf_token'] ?? null,
        $operator->sessionId,
        $secret
    )) {
        throw new \DomainException('Ongeldige formulierbevestiging.');
    }

    $personId = filter_var(
        $_POST['person_id'] ?? null,
        FILTER_VALIDATE_INT,
        ['options'=>['min_range'=>1]]
    );

    $action = $_POST['permission_action'] ?? '';
    $reason = $_POST['reason'] ?? '';

    if (
        $personId === false
        || !is_string($action)
        || !in_array($action,['grant','revoke'],true)
        || !is_string($reason)
    ) {
        throw new \DomainException('Ongeldige aanvraag.');
    }

    require_once dirname(__DIR__)
        .'/src/Approval/OfficeTestSiteAdministratorAccess.php';

    if (!(new \Brebo\Office\Approval\OfficeTestSiteAdministratorAccess(
        $db
    ))->isAuthorized($operator->operatorId,true)) {
        throw new \DomainException('Alleen sitebeheerder.');
    }

    $target = $db->prepare(
        'SELECT a.id
         FROM office_account_personnel_links l
         JOIN office_operator_accounts a ON a.id=l.operator_id
         JOIN office_inzet_people p ON p.id=l.person_id
         WHERE l.person_id=? AND p.active=1 AND a.active=1'
    );

    $target->execute([$personId]);

    $targetId = $target->fetchColumn();

    if ($targetId === false) {
        throw new \DomainException('Geen actief gebruikersaccount.');
    }

    require_once dirname(__DIR__)
        .'/src/Approval/OfficeTestProjectCreationPermissionAdmin.php';

    (new \Brebo\Office\Approval\OfficeTestProjectCreationPermissionAdmin(
        $db
    ))->change(
        $operator->operatorId,
        (string)$targetId,
        $action,
        $reason
    );

    header(
        'Location: /office-test/personeel/medewerkers/detail'
        .'?status=all&person_id='.$personId.'&saved=1',
        true,
        303
    );

    exit;
}

if ($statusAction === 'send_account_invitation') {

    if (!\Brebo\Office\Inzet\OfficeInzetPersonnelProfileCsrf::verify(
        $_POST['csrf_token'] ?? null,
        $operator->sessionId,
        $secret
    )) {
        throw new \DomainException('Ongeldige formulierbevestiging.');
    }

    $personId = filter_var(
        $_POST['person_id'] ?? null,
        FILTER_VALIDATE_INT,
        ['options'=>['min_range'=>1]]
    );

    if ($personId === false) {
        throw new \DomainException('Ongeldige medewerker.');
    }

    require_once dirname(__DIR__)
        .'/src/Inzet/OfficePersonnelInvitationDispatch.php';

    (new \Brebo\Office\Inzet\OfficePersonnelInvitationDispatch($db))
        ->dispatch($personId,$operator->operatorId);

    header(
        'Location: /office-test/personeel/medewerkers/detail'
        .'?status=all&person_id='.$personId.'&saved=1',
        true,
        303
    );

    exit;
}

if ($statusAction === 'register_account') {
        require_once dirname(__DIR__).'/src/Inzet/OfficePersonnelAccountRegistration.php';

        (new \Brebo\Office\Inzet\OfficePersonnelAccountRegistration($db))->register(
          $_POST,
          $operator->operatorId,
          $operator->sessionId,
          $secret
        );

        header('Location: /office-test/personeel/medewerkers/detail?status=all&person_id='
          . (int)$_POST['person_id'] . '&saved=1', true, 303);
        exit;
      }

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



if (($_GET['view'] ?? '') === 'roles') {
    if (!$personnelAdmin || !$detailsEnabled) {
        http_response_code(403);
        exit('Geen toegang tot rollenbeheer.');
    }

    require_once dirname(__DIR__).'/src/Inzet/OfficePersonnelRoles.php';

    $catalog = (
        new \Brebo\Office\Inzet\OfficePersonnelRoles($db)
    )->catalog();

    $escape = static fn($value): string => htmlspecialchars(
        (string)$value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );

    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: no-store');

    echo '<!doctype html><html lang="nl"><head>'
      . '<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
      . '<title>Personeelsrollen - CompanyControl</title></head><body>'
      . '<main><h1>Centrale personeelsrollen</h1>'
      . '<p><a href="/office-test/personeel/medewerkers">Terug naar medewerkers</a></p>'
      . '<p>Personeelsrollen verlenen geen automatische systeemrechten.</p>';

    $catalog[] = [
        'id'=>'',
        'code'=>'',
        'label'=>'',
        'sort_order'=>130,
        'active'=>1
    ];

    foreach ($catalog as $role) {
        $existing = $role['id'] !== '';

        echo '<fieldset><legend>'
          . ($existing ? $escape($role['label']) : 'Nieuwe rol')
          . '</legend><form method="post" action="/office-test/personeel/medewerkers">'
          . '<input type="hidden" name="personnel_action" value="save_role_definition">'
          . '<input type="hidden" name="csrf_token" value="'.$escape($csrf).'">'
          . '<input type="hidden" name="role_id" value="'.$escape($role['id']).'">'
          . '<label>Code <input name="role_code" required maxlength="40" value="'
          . $escape($role['code']).'"'
          . ($existing ? ' readonly' : '').'></label> '
          . '<label>Naam <input name="role_label" required maxlength="100" value="'
          . $escape($role['label']).'"></label> '
          . '<label>Volgorde <input type="number" name="sort_order" min="0" max="9999" required value="'
          . (int)$role['sort_order'].'"></label> '
          . '<label><input type="checkbox" name="role_active" value="1"'
          . ((int)$role['active'] === 1 ? ' checked' : '')
          . '> Actief</label> '
          . '<button type="submit">Opslaan</button></form></fieldset>';
    }

    echo '</main></body></html>';
    exit;
}

$creationRoleFields = '';

if ($personnelAdmin && $detailsEnabled) {
    try {
        require_once dirname(__DIR__).'/src/Inzet/OfficePersonnelRoles.php';

        $creationRoles = (
            new \Brebo\Office\Inzet\OfficePersonnelRoles($db)
        )->available();

        $creationRoleFields = '<fieldset><legend>Personeelsrollen</legend>';

        foreach ($creationRoles as $role) {
            $creationRoleFields .=
                '<div><label><input type="checkbox" name="personnel_roles[]" value="'
                . (int)$role['id'] . '"> '
                . htmlspecialchars(
                    $role['label'],
                    ENT_QUOTES | ENT_SUBSTITUTE,
                    'UTF-8'
                )
                . '</label></div>';
        }

        $creationRoleFields .=
            '<p>Meerdere rollen mogelijk. Systeemrechten worden afzonderlijk ingesteld.</p>'
            . '</fieldset>';

    } catch (\Throwable $error) {
        $creationRoleFields =
            '<p>Personeelsrollen tijdelijk niet beschikbaar.</p>';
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
      . '<label>Personeelsnummer <input value="Wordt automatisch toegekend" readonly></label> <label>Voornaam <input name="first_name" type="text" maxlength="100"></label> <label>Achternaam <input name="last_name" type="text" maxlength="150"></label> ' . $creationRoleFields . '<label>E-mailadres <input name="email" type="email" maxlength="190"></label> ' . ($personnelAdmin ? '<label><input type="checkbox" name="create_account" value="1"> Gebruikersaccount aanmaken</label> ' : '') . '<label>Telefoonnummer <input name="phone_number" type="tel" maxlength="30"></label> <label>Straat <input name="street" type="text" maxlength="190"></label> <label>Huisnummer <input name="house_number" type="text" maxlength="20"></label> <label>Postcode <input name="postal_code" type="text" maxlength="20"></label> <label>Woonplaats <input name="city" type="text" maxlength="120"></label> <label>Landcode <input name="country" type="text" maxlength="2"></label> <label>Functie <input name="job_title" type="text" maxlength="150"></label> <label>Afdeling <input name="department" type="text" maxlength="150"></label> <label>Datum in dienst <input name="employment_start" type="date" maxlength="10"></label> <label>Telefoonland <select name="phone_country"> <option value="NL">Nederland +31</option> <option value="BE">Belgie +32</option> <option value="DE">Duitsland +49</option> <option value="PL">Polen +48</option> <option value="RO">Roemenie +40</option> <option value="TR">Turkije +90</option> </select></label> <label>Dienstverband <select name="employment_type"> <option value="">Selecteren</option> <option value="employee">Eigen personeel</option> <option value="self_employed">ZZP</option> <option value="agency">Inleen</option> <option value="intern">Stagiair</option> <option value="other">Overig</option> </select></label> <label>Contracturen per week <input type="number" name="weekly_hours" min="0" max="60" step="0.25"></label> '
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
            require_once dirname(__DIR__).'/src/Inzet/OfficePersonnelAccountStatus.php';

            $linked = $db->prepare(
              'SELECT a.id,a.username,a.active,
                i.status AS invitation_status,i.expires_at
               FROM office_account_personnel_links l
               JOIN office_operator_accounts a ON a.id=l.operator_id
               LEFT JOIN office_personnel_account_invitations i
                 ON i.id=(
                   SELECT MAX(i2.id)
                   FROM office_personnel_account_invitations i2
                   WHERE i2.person_id=l.person_id
                     AND i2.operator_id=a.id
                 )
               WHERE l.person_id=?'
            );

            $linked->execute([$selected]);
            $linkedAccount = $linked->fetch(PDO::FETCH_ASSOC);

            $accountStatus = \Brebo\Office\Inzet\OfficePersonnelAccountStatus::label(
              is_array($linkedAccount),
              (int)($linkedAccount['active'] ?? 0) === 1,
              $linkedAccount['invitation_status'] ?? null,
              $linkedAccount['expires_at'] ?? null
            );


            require_once dirname(__DIR__).'/src/Inzet/OfficePersonnelRoles.php';

            $roleRepository = new \Brebo\Office\Inzet\OfficePersonnelRoles($db);
            $availableRoles = $roleRepository->available();
            $assignedRoles = $roleRepository->assigned($selected);

            $selectedRoleIds = array_map(
              'intval',
              array_column($assignedRoles,'id')
            );

            echo '<section><h2>Personeelsrollen</h2>';
            echo '<p><a href="/office-test/personeel/medewerkers?view=roles">Centrale rollenlijst beheren</a></p>';


            echo '<p>Functies binnen de organisatie. Systeemrechten worden afzonderlijk ingesteld.</p>';

            if ((int)$people[$selected]['active'] === 1) {

              echo '<form method="post" action="/office-test/personeel/medewerkers">'
                . '<input type="hidden" name="personnel_action" value="save_personnel_roles">'
                . '<input type="hidden" name="csrf_token" value="'.$e($csrf).'">'
                . '<input type="hidden" name="person_id" value="'.(int)$selected.'">';


              foreach ($assignedRoles as $historicalRole) {
                if ((int)$historicalRole['active'] === 0) {
                  echo '<p>'.$e($historicalRole['label'])
                    .' (gedeactiveerd - historische toewijzing)</p>';
                }
              }

              foreach ($availableRoles as $role) {
                $roleId = (int)$role['id'];

                echo '<div><label><input type="checkbox" name="personnel_roles[]" value="'
                  . $roleId . '"'
                  . (in_array($roleId,$selectedRoleIds,true) ? ' checked' : '')
                  . '> '.$e($role['label']).'</label></div>';
              }

              echo '<button type="submit">Rollen opslaan</button></form>';

            } else {
              foreach ($assignedRoles as $role) {
                echo '<p>'.$e($role['label']).'</p>';
              }
            }

            echo '</section>';

            echo '<section><h2>Gebruikersaccount</h2>';
            echo '<p><strong>Status:</strong> '.$e($accountStatus).'</p>';

            if (is_array($linkedAccount)) {
              echo '<p>Gebruikersnaam: '.$e($linkedAccount['username']).'</p>';

    $lifecycleQuery = $db->prepare(
        'SELECT a.active,
                CASE WHEN a.password_hash IS NULL
                     OR a.password_hash = ""
                     THEN 0 ELSE 1 END AS has_password,
                CASE WHEN EXISTS (
                    SELECT 1
                    FROM office_test_site_administrators admins
                    WHERE admins.operator_id=a.id
                ) THEN 1 ELSE 0 END AS is_admin
         FROM office_operator_accounts a
         JOIN office_account_personnel_links l
           ON l.operator_id=a.id
         WHERE l.person_id=?'
    );

    $lifecycleQuery->execute([(int)$selected]);

    $lifecycle = $lifecycleQuery->fetch(PDO::FETCH_ASSOC);

    if (
        $lifecycle
        && (int)$lifecycle['is_admin'] === 0
        && (string)$linkedAccount['id']
            !== (string)$operator->operatorId
    ) {
        $isActive = (int)$lifecycle['active'] === 1;

        $canReactivate =
            (int)$lifecycle['has_password'] === 1
            && (int)$people[$selected]['active'] === 1;

        if ($isActive || $canReactivate) {

            $lifecycleAction = $isActive
                ? 'block'
                : 'reactivate';

            $lifecycleLabel = $isActive
                ? 'Account blokkeren'
                : 'Account heractiveren';

            echo '<section><h3>Accountbeheer</h3>'
                .'<form method="post" '
                .'action="/office-test/personeel/medewerkers">'
                .'<input type="hidden" name="personnel_action" '
                .'value="change_account_lifecycle">'
                .'<input type="hidden" name="csrf_token" '
                .'value="'.$e($csrf).'">'
                .'<input type="hidden" name="person_id" '
                .'value="'.(int)$selected.'">'
                .'<input type="hidden" name="lifecycle_action" '
                .'value="'.$e($lifecycleAction).'">'
                .'<p>Bij blokkering vervalt de toegang. '
                .'Personeelsgegevens en rechten blijven behouden.</p>'
                .'<label>Reden '
                .'<input name="reason" maxlength="255" required>'
                .'</label>'
                .'<button type="submit">'
                .$e($lifecycleLabel)
                .'</button></form></section>';
        }
    }

    try {
        $historyQuery = $db->prepare(
            'SELECT h.created_at,h.new_active,h.reason,
                    h.revoked_sessions,
                    a.display_name AS actor_name
             FROM office_personnel_account_lifecycle_history h
             LEFT JOIN office_operator_accounts a
               ON a.id=h.actor_operator_id
             WHERE h.person_id=?
             ORDER BY h.id DESC LIMIT 50'
        );

        $historyQuery->execute([(int)$selected]);

        echo '<details><summary>Accountgeschiedenis</summary>';

        foreach ($historyQuery->fetchAll(PDO::FETCH_ASSOC) as $event) {
            echo '<p>'
                .$e($event['created_at']).' - '
                .$e((int)$event['new_active'] === 1
                    ? 'Geheractiveerd' : 'Geblokkeerd')
                .' - '.$e($event['actor_name'] ?? 'Onbekend')
                .' - '.$e($event['reason'])
                .' - Sessies ingetrokken: '
                .(int)$event['revoked_sessions']
                .'</p>';
        }

        echo '</details>';

    } catch (\Throwable $error) {
        echo '<p>Accountgeschiedenis tijdelijk niet beschikbaar.</p>';
    }



    require_once dirname(__DIR__)
        .'/src/Inzet/OfficePersonnelPermissionRead.php';

    echo '<section><h3>Individuele modulerechten</h3>';
    echo '<p>Expliciet toegekende modulerechten. '
        .'Projectrechten en overige bevoegdheden worden '
        .'afzonderlijk bepaald.</p>';

    try {
        $permissionMatrix = (
            new \Brebo\Office\Inzet\OfficePersonnelPermissionRead($db)
        )->read((int)$selected,$operator->operatorId);

        echo '<table><thead><tr>'
            .'<th>Module</th>'
            .'<th>Bevoegdheid</th>'
            .'<th>Toegekend</th>'
            .'</tr></thead><tbody>';

        foreach ($permissionMatrix as $module) {
            foreach ($module['permissions'] as $permission) {
                echo '<tr><td>'.$e($module['label']).'</td>'
                    .'<td>'.$e($permission['label']).'</td>'
                    .'<td>'.($permission['granted']?'Ja':'Nee')
                    .'</td></tr>';
            }
        }

        echo '</tbody></table>';

        if (
            (int)$linkedAccount['active'] === 1
            && (int)$people[$selected]['active'] === 1
        ) {
            echo '<h4>Individuele bevoegdheid wijzigen</h4>'
                .'<form method="post" '
                .'action="/office-test/personeel/medewerkers">'
                .'<input type="hidden" name="personnel_action" '
                .'value="save_module_permission">'
                .'<input type="hidden" name="csrf_token" '
                .'value="'.$e($csrf).'">'
                .'<input type="hidden" name="person_id" '
                .'value="'.(int)$selected.'">'
                .'<label>Bevoegdheid '
                .'<select name="module_permission" required>'
                .'<option value="">Selecteer bevoegdheid</option>';

            foreach ($permissionMatrix as $moduleKey=>$module) {
                foreach ($module['permissions'] as $permissionKey=>$permission) {
                    echo '<option value="'
                        .$e($module['module'].':'.$permission['code']).'">'
                        .$e($module['label'].' - '.$permission['label'])
                        .($permission['granted']?' (toegekend)':' (niet toegekend)')
                        .'</option>';
                }
            }

            echo '</select></label>'
                .'<label>Wijziging '
                .'<select name="permission_action" required>'
                .'<option value="">Maak een keuze</option>'
                .'<option value="grant">Toekennen</option>'
                .'<option value="revoke">Intrekken</option>'
                .'</select></label>'
                .'<label>Reden '
                .'<input name="reason" maxlength="255" required>'
                .'</label>'
                .'<button type="submit">Recht wijzigen</button>'
                .'</form>';
        }



    } catch (\Throwable $error) {
        echo '<p>Modulerechten tijdelijk niet beschikbaar.</p>';
    }

    echo '</section>';



    $invitationStatus = $linkedAccount['invitation_status'] ?? '';

    $expired = !empty($linkedAccount['expires_at'])
        && strtotime($linkedAccount['expires_at'].' UTC') <= time();

    $canSendInvitation =
        (int)$linkedAccount['active'] === 0
        && (int)$people[$selected]['active'] === 1
        && (
            in_array($invitationStatus,['pending','failed'],true)
            || ($invitationStatus === 'sent' && $expired)
        );

    if ($canSendInvitation) {

        if (
            getenv('OFFICE_TEST_PERSONNEL_INVITATION_MAIL_ENABLED')
            === 'enabled'
            && getenv('OFFICE_TEST_PERSONNEL_ACCOUNT_ACTIVATION_ENABLED')
                === 'enabled'
        ) {
            echo '<form method="post" '
                .'action="/office-test/personeel/medewerkers">'
                .'<input type="hidden" name="personnel_action" '
                .'value="send_account_invitation">'
                .'<input type="hidden" name="csrf_token" '
                .'value="'.$e($csrf).'">'
                .'<input type="hidden" name="person_id" '
                .'value="'.(int)$selected.'">'
                .'<button type="submit">'
                .'Activeringsuitnodiging versturen'
                .'</button></form>';
        } else {
            echo '<p>Uitnodigingsverzending nog niet vrijgegeven.</p>';
        }
    }

    if (in_array($invitationStatus,['sending','unknown'],true)) {
        echo '<p>Verzendstatus controleren voordat opnieuw '
            .'een uitnodiging wordt verstuurd.</p>';
    }


            }
            elseif ((int)$people[$selected]['active'] === 1) {
              $accountEmail = trim((string)($details['email'] ?? ''));

              if (filter_var($accountEmail, FILTER_VALIDATE_EMAIL)) {
                echo '<p>E-mailadres: '.$e($accountEmail).'</p>';
                echo '<form method="post" action="/office-test/personeel/medewerkers">'
                  . '<input type="hidden" name="personnel_action" value="register_account">'
                  . '<input type="hidden" name="csrf_token" value="'.$e($csrf).'">'
                  . '<input type="hidden" name="person_id" value="'.(int)$selected.'">'
                  . '<button type="submit">Gebruikersaccount aanmaken</button>'
                  . '</form>';
              } else {
                echo '<p>Vul eerst een geldig e-mailadres in bij de medewerkersgegevens en sla het dossier op.</p>';
              }

              echo '<h3>Bestaand account koppelen</h3>';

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
